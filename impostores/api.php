<?php
ini_set('display_errors', '0');
header('Content-Type: application/json; charset=utf-8');
set_error_handler(function ($no, $msg, $file, $line) { if (!(error_reporting() & $no)) return false; throw new ErrorException($msg, 0, $no, $file, $line); });
register_shutdown_function(function () {
    $e = error_get_last();
    if ($e && in_array($e['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR], true)) {
        if (!headers_sent()) { http_response_code(500); header('Content-Type: application/json; charset=utf-8'); }
        echo json_encode(['error' => 'Error del servidor: ' . $e['message']], JSON_UNESCAPED_UNICODE);
    }
});
header('Cache-Control: no-store');
// Cualquier error de validación sin atrapar llega al jugador como un mensaje corto, no como un error técnico
set_exception_handler(function ($e) {
    if (!headers_sent()) { http_response_code($e instanceof ErrorException ? 500 : 400); header('Content-Type: application/json; charset=utf-8'); }
    echo json_encode(['error' => $e instanceof ErrorException ? 'Error del servidor, probá de nuevo' : $e->getMessage()], JSON_UNESCAPED_UNICODE);
});
$dir = __DIR__ . '/salas';
if (!is_dir($dir)) mkdir($dir, 0777, true);

function out($d, $c = 200) { http_response_code($c); echo json_encode($d, JSON_UNESCAPED_UNICODE); exit; }
$in = json_decode(file_get_contents('php://input'), true) ?: [];
$a = $_GET['a'] ?? '';
const MAX_JUG = 20;
const MIN_JUG = 3;
const MAX_PISTA = 120;   // caracteres por pista en el chat en vivo

function codigo_ruta($code) {
    global $dir;
    $code = strtoupper(preg_replace('/[^A-Za-z]/', '', (string)$code));
    if (strlen($code) !== 4) out(['error' => 'Código inválido'], 400);
    return [$code, "$dir/$code.json"];
}

// Abre la sala bloqueada, aplica $fn($s, $yo) y guarda.
function con_sala($in, $fn, $necesitaJugador = true) {
    list($code, $f) = codigo_ruta($in['code'] ?? '');
    if (!file_exists($f)) out(['error' => 'La sala no existe'], 404);
    $h = fopen($f, 'c+'); flock($h, LOCK_EX);
    $s = json_decode(stream_get_contents($h), true);
    $yo = null;
    if ($necesitaJugador) {
        foreach ($s['players'] as $i => $p) {
            if ($p['id'] === ($in['pid'] ?? '') && hash_equals($p['token'], (string)($in['token'] ?? ''))) $yo = $i;
        }
        if ($yo === null) { flock($h, LOCK_UN); fclose($h); out(['error' => 'No autorizado'], 403); }
    }
    $antes = json_encode($s, JSON_UNESCAPED_UNICODE);
    tick($s);
    try { $r = $fn($s, $yo); }
    catch (Exception $e) { flock($h, LOCK_UN); fclose($h); out(['error' => $e->getMessage()], 400); }
    $nuevo = json_encode($s, JSON_UNESCAPED_UNICODE);
    if ($nuevo !== $antes) { $s['v'] = ($s['v'] ?? 0) + 1; $nuevo = json_encode($s, JSON_UNESCAPED_UNICODE); }
    ftruncate($h, 0); rewind($h);
    fwrite($h, $nuevo);
    fflush($h); flock($h, LOCK_UN); fclose($h);
    return $r;
}

// Sin depender de la extensión mbstring (el PHP de Windows no la trae activada)
function texto_corto($s, $n) {
    $c = preg_split('//u', $s, -1, PREG_SPLIT_NO_EMPTY);
    return $c === false ? substr($s, 0, $n) : implode('', array_slice($c, 0, $n));
}
function texto_minus($s) { return function_exists('mb_strtolower') ? mb_strtolower($s) : strtolower($s); }

function nombre_limpio($n) {
    $n = trim(preg_replace('/\s+/', ' ', strip_tags((string)$n)));
    if ($n === '') throw new Exception('Te olvidaste de poner tu nombre');
    return texto_corto($n, 14);
}

function cant_auto($n) { return max(1, (int)round($n / 6.5)); }   // ~1 impostor cada 6-7 jugadores
function cant_max($n)  { return max(1, min(4, (int)floor(($n - 1) / 2))); }

// Cuando se acaba el reloj de la ronda se cuentan los votos que haya
function tick(&$s) {
    if ($s['phase'] === 'pistas' && time() >= ($s['phaseEnd'] ?? PHP_INT_MAX)) a_votar($s);
    if ($s['phase'] === 'round' && time() >= ($s['phaseEnd'] ?? PHP_INT_MAX)) cerrar_votacion($s);
}
// Arranca una ronda: con chat en vivo primero van las pistas escritas, si no directo a votar
function nueva_ronda(&$s) {
    $s['votes'] = []; armar_orden($s);
    if (!empty($s['settings']['chat'])) {
        $s['sub'] = ($s['sub'] ?? 0) + 1;
        $s['phase'] = 'pistas'; $s['phaseEnd'] = time() + $s['settings']['roundSecs'];
    } else {
        $s['phase'] = 'round'; $s['phaseEnd'] = time() + $s['settings']['roundSecs'];
    }
}
function a_votar(&$s) { $s['votes'] = []; $s['phase'] = 'round'; $s['phaseEnd'] = time() + $s['settings']['roundSecs']; }
function ya_mando($s, $id) {
    foreach ($s['chat'] ?? [] as $m) if ($m['r'] === ($s['sub'] ?? 0) && $m['id'] === $id) return true;
    return false;
}
function vivos($s) { return array_values(array_filter($s['players'], fn($p) => $p['alive'])); }

function chequear_fin(&$s) {
    $imp = 0; $tri = 0;
    foreach ($s['players'] as $p) if ($p['alive']) { if ($p['role'] === 'impostor') $imp++; else $tri++; }
    if ($imp === 0) { $s['phase'] = 'end'; $s['winner'] = 'jugadores'; return true; }
    if ($imp >= $tri) { $s['phase'] = 'end'; $s['winner'] = 'impostores'; return true; }
    return false;
}

function armar_orden(&$s) {
    $ids = array_map(fn($p) => $p['id'], vivos($s));
    shuffle($ids);
    $s['order'] = $ids; $s['turn'] = 0;
}

function cerrar_votacion(&$s) {
    $cuenta = [];
    foreach (vivos($s) as $p) $cuenta[$p['id']] = 0;
    foreach ($s['votes'] as $v) if (isset($cuenta[$v])) $cuenta[$v]++;
    arsort($cuenta);
    $ids = array_keys($cuenta); $max = $cuenta[$ids[0]] ?? 0;
    $tops = array_keys(array_filter($cuenta, fn($c) => $c === $max));
    $fuera = null; $era = null;
    if ($max > 0 && count($tops) === 1) {
        $fuera = $tops[0];
        foreach ($s['players'] as &$p) if ($p['id'] === $fuera) { $p['alive'] = false; $era = $p['role'] === 'impostor'; }
        unset($p);
    }
    $s['result'] = ['out' => $fuera, 'wasImpostor' => $era, 'counts' => $cuenta, 'tie' => ($fuera === null)];
    $s['phase'] = 'result';
    chequear_fin($s);
}

function vista($s, $yo) {
    $me = $s['players'][$yo];
    $v = [
        'code' => $s['code'], 'phase' => $s['phase'], 'v' => $s['v'], 'round' => $s['round'] ?? 0,
        'isHost' => $me['id'] === $s['host'], 'meId' => $me['id'],
        'settings' => $s['settings'] + ['chat' => false], 'deadline' => in_array($s['phase'], ['round', 'pistas'], true) ? ($s['phaseEnd'] ?? null) : null, 'now' => time(),
        'sub' => $s['sub'] ?? 0,
        'autoCount' => cant_auto(count($s['players'])),
        'maxCount' => cant_max(count($s['players'])),
        'players' => array_map(fn($p) => [
            'id' => $p['id'], 'name' => $p['name'], 'alive' => $p['alive'], 'seen' => $p['seen'] ?? false,
            'voted' => isset($s['votes'][$p['id']]), 'host' => $p['id'] === $s['host'], 'sent' => ya_mando($s, $p['id']),
        ], $s['players']),
    ];
    if ($s['phase'] === 'lobby') return $v;
    $v['me'] = ['role' => $me['role'], 'word' => $me['role'] === 'impostor' ? null : $s['word'], 'alive' => $me['alive']];
    $v['impostorCountShown'] = $s['settings']['mode'] === 'sorpresa' ? null : $s['impCount'];
    if ($me['role'] === 'impostor' && !empty($s['settings']['know'])) {
        $v['mates'] = array_values(array_map(fn($p) => $p['name'],
            array_filter($s['players'], fn($p) => $p['role'] === 'impostor' && $p['id'] !== $me['id'])));
    }
    $v['order'] = $s['order'] ?? []; $v['turn'] = $s['turn'] ?? 0;
    $v['myVote'] = $s['votes'][$me['id']] ?? null;
    $v['chat'] = $s['chat'] ?? [];
    if ($s['phase'] === 'result' || $s['phase'] === 'end') $v['result'] = $s['result'] ?? null;
    if ($s['phase'] === 'end') {
        $v['winner'] = $s['winner']; $v['word'] = $s['word'];
        $v['impostors'] = array_values(array_map(fn($p) => $p['name'],
            array_filter($s['players'], fn($p) => $p['role'] === 'impostor')));
    }
    return $v;
}

function solo_anfitrion($s, $yo) { if ($s['players'][$yo]['id'] !== $s['host']) throw new Exception('Solo el anfitrión puede hacer eso'); }

switch ($a) {
case 'config':  // dirección de red para armar el enlace y el QR de la sala
    out(['lan' => (getenv('TRIVIA_URL') ?: null)]);

case 'create':
    $name = nombre_limpio($in['name'] ?? '');
    foreach (glob("$dir/*.json") as $f) if (filemtime($f) < time() - 6 * 3600) @unlink($f);
    $letras = 'ABCDEFGHJKLMNPQRSTUVWXYZ';
    do { $code = ''; for ($i = 0; $i < 4; $i++) $code .= $letras[random_int(0, strlen($letras) - 1)]; } while (file_exists("$dir/$code.json"));
    $tok = bin2hex(random_bytes(8));
    $s = ['code' => $code, 'v' => 1, 'phase' => 'lobby', 'host' => 'p1', 'round' => 0, 'usados' => [],
        'settings' => ['mode' => 'auto', 'know' => false, 'roundSecs' => 180, 'chat' => !empty($in['chat'])],
        'players' => [['id' => 'p1', 'name' => $name, 'token' => $tok, 'alive' => true, 'role' => 'jugador']], 'votes' => []];
    file_put_contents("$dir/$code.json", json_encode($s, JSON_UNESCAPED_UNICODE));
    out(['code' => $code, 'pid' => 'p1', 'token' => $tok]);

case 'join':
    $name = nombre_limpio($in['name'] ?? '');
    list($code, $f) = codigo_ruta($in['code'] ?? '');
    $res = con_sala(['code' => $code], function (&$s) use ($name) {
        if ($s['phase'] !== 'lobby') throw new Exception('La partida ya empezó');
        if (count($s['players']) >= MAX_JUG) throw new Exception('Sala llena (máx. ' . MAX_JUG . ')');
        foreach ($s['players'] as $p) if (texto_minus($p['name']) === texto_minus($name)) throw new Exception('Ese nombre ya está usado');
        $id = 'p' . (count($s['players']) + 1) . substr(bin2hex(random_bytes(1)), 0, 2);
        $tok = bin2hex(random_bytes(8));
        $s['players'][] = ['id' => $id, 'name' => $name, 'token' => $tok, 'alive' => true, 'role' => 'jugador'];
        return ['pid' => $id, 'token' => $tok];
    }, false);
    out(['code' => $code] + $res);

case 'state':
    $r = con_sala($in, fn(&$s, $yo) => vista($s, $yo));
    out($r);

case 'settings':
    con_sala($in, function (&$s, $yo) use ($in) {
        solo_anfitrion($s, $yo);
        if ($s['phase'] !== 'lobby') throw new Exception('Ya empezó');
        $m = (string)($in['mode'] ?? 'auto');
        if (!in_array($m, ['auto', 'sorpresa', '1', '2', '3', '4'], true)) throw new Exception('Modo inválido');
        $r = (int)($in['roundSecs'] ?? 180);
        if (!in_array($r, [90, 120, 180, 240, 300], true)) $r = 180;
        $s['settings'] = ['mode' => $m, 'know' => !empty($in['know']), 'roundSecs' => $r, 'chat' => !empty($in['chat'])];
    });
    out(['ok' => true]);

case 'start':
    con_sala($in, function (&$s, $yo) {
        solo_anfitrion($s, $yo);
        if (!in_array($s['phase'], ['lobby', 'end'], true)) throw new Exception('Ya empezó');
        $n = count($s['players']);
        if ($n < MIN_JUG) throw new Exception('Se necesitan al menos ' . MIN_JUG . ' jugadores');
        $lista = json_decode(file_get_contents(__DIR__ . '/jugadores.json'), true);
        $libres = array_values(array_diff($lista, $s['usados']));
        if (!$libres) { $s['usados'] = []; $libres = $lista; }
        $s['word'] = $libres[array_rand($libres)];
        $s['usados'][] = $s['word'];
        $m = $s['settings']['mode']; $max = cant_max($n);
        if ($m === 'auto') $k = cant_auto($n);
        elseif ($m === 'sorpresa') $k = random_int(1, $max);
        else $k = (int)$m;
        $k = max(1, min($k, $max));
        $s['impCount'] = $k;
        $idx = range(0, $n - 1); shuffle($idx); $imps = array_slice($idx, 0, $k);
        foreach ($s['players'] as $i => &$p) { $p['role'] = in_array($i, $imps) ? 'impostor' : 'jugador'; $p['alive'] = true; $p['seen'] = false; }
        unset($p);
        $s['votes'] = []; $s['result'] = null; $s['winner'] = null; $s['round']++; $s['chat'] = []; $s['sub'] = 0;
        armar_orden($s); $s['phase'] = 'reveal';
    });
    out(['ok' => true]);

case 'seen':
    con_sala($in, function (&$s, $yo) { $s['players'][$yo]['seen'] = true; });
    out(['ok' => true]);

case 'clues':   // anfitrión: pasa de ver la carta a las pistas
    con_sala($in, function (&$s, $yo) {
        solo_anfitrion($s, $yo);
        if ($s['phase'] !== 'reveal') throw new Exception('Fase incorrecta');
        nueva_ronda($s);
    });
    out(['ok' => true]);

case 'pista':   // chat en vivo: una frase por jugador y por ronda
    con_sala($in, function (&$s, $yo) use ($in) {
        if ($s['phase'] !== 'pistas') throw new Exception('Ahora no se mandan pistas');
        $me = $s['players'][$yo];
        if (!$me['alive']) throw new Exception('Estás eliminado');
        if (ya_mando($s, $me['id'])) throw new Exception('Ya mandaste tu pista en esta ronda');
        $t = trim(preg_replace('/\s+/u', ' ', (string)($in['text'] ?? '')));
        if ($t === '') throw new Exception('Escribí tu pista');
        $s['chat'][] = ['r' => $s['sub'], 'id' => $me['id'], 'text' => texto_corto($t, MAX_PISTA)];
        $faltan = array_filter(vivos($s), fn($p) => !ya_mando($s, $p['id']));
        if (!$faltan) a_votar($s);
    });
    out(['ok' => true]);

case 'avotar':  // anfitrión: corta las pistas y pasa a votar
    con_sala($in, function (&$s, $yo) {
        solo_anfitrion($s, $yo);
        if ($s['phase'] !== 'pistas') throw new Exception('Fase incorrecta');
        a_votar($s);
    });
    out(['ok' => true]);

case 'vote':
    con_sala($in, function (&$s, $yo) use ($in) {
        if ($s['phase'] !== 'round') throw new Exception('No se está votando');
        $me = $s['players'][$yo];
        if (!$me['alive']) throw new Exception('Estás eliminado');
        $t = (string)($in['target'] ?? '');
        $ok = false; foreach ($s['players'] as $p) if ($p['id'] === $t && $p['alive'] && $p['id'] !== $me['id']) $ok = true;
        if (!$ok) throw new Exception('Voto inválido');
        $s['votes'][$me['id']] = $t;
        if (count($s['votes']) >= count(vivos($s))) cerrar_votacion($s);
    });
    out(['ok' => true]);

case 'close':   // anfitrión cierra la votación aunque falten votos
    con_sala($in, function (&$s, $yo) {
        solo_anfitrion($s, $yo);
        if ($s['phase'] !== 'round') throw new Exception('Fase incorrecta');
        cerrar_votacion($s);
    });
    out(['ok' => true]);

case 'continue': // tras una eliminación sin fin de partida, otra ronda de pistas
    con_sala($in, function (&$s, $yo) {
        solo_anfitrion($s, $yo);
        if ($s['phase'] !== 'result') throw new Exception('Fase incorrecta');
        nueva_ronda($s);
    });
    out(['ok' => true]);

case 'again':   // nueva partida con otro jugador
    con_sala($in, function (&$s, $yo) {
        solo_anfitrion($s, $yo);
        if ($s['phase'] !== 'end') throw new Exception('Fase incorrecta');
        $s['phase'] = 'lobby'; $s['votes'] = [];
        foreach ($s['players'] as &$p) { $p['alive'] = true; $p['role'] = 'jugador'; }
        unset($p);
    });
    out(['ok' => true]);

default:
    out(['error' => 'Acción desconocida'], 400);
}
