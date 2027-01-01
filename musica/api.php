<?php
/**
 * Adiviná la Canción - backend de salas (PHP + archivos JSON, igual que Impostores).
 * Las canciones NO pasan por el servidor: acá solo se elige el tema (vista previa de 30 s
 * de Deezer, o de iTunes si Deezer falla) y se coordina cuándo suena y cuándo se pausa.
 * Cada celular baja el audio directo desde Deezer/iTunes.
 */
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
set_exception_handler(function ($e) {
    if (!headers_sent()) { http_response_code($e instanceof ErrorException ? 500 : 400); header('Content-Type: application/json; charset=utf-8'); }
    echo json_encode(['error' => $e instanceof ErrorException ? 'Error del servidor, probá de nuevo' : $e->getMessage()], JSON_UNESCAPED_UNICODE);
});
$dir = __DIR__ . '/salas';
$cacheDir = __DIR__ . '/cache';
if (!is_dir($dir)) mkdir($dir, 0777, true);
if (!is_dir($cacheDir)) @mkdir($cacheDir, 0777, true);

function out($d, $c = 200) { http_response_code($c); echo json_encode($d, JSON_UNESCAPED_UNICODE); exit; }
$in = json_decode(file_get_contents('php://input'), true) ?: [];
$a = $_GET['a'] ?? '';

const MAX_JUG    = 12;
const MIN_JUG    = 1;     // se puede probar solo
const PREVIA     = 4.0;   // segundos de cuenta regresiva antes de que arranque cada tema (para que carguen todos)
const REANUDA    = 2.5;   // segundos de aviso antes de que vuelva a sonar tras una respuesta mal
const ADIVINAR   = 20;    // segundos para responder después de tocar "¡La sé!"
const CLIP       = 30.0;  // las vistas previas duran 30 segundos
const PTS_TEMA   = 2;
const PTS_ARTIS  = 1;
const CANTIDADES = [5, 10, 15, 20];
const DIFICULTAD = ['facil' => 10, 'normal' => 25, 'dificil' => 50];   // de los N temas más escuchados de cada artista

/* ---------- utilidades (iguales a Impostores) ---------- */

function codigo_ruta($code) {
    global $dir;
    $code = strtoupper(preg_replace('/[^A-Za-z]/', '', (string)$code));
    if (strlen($code) !== 4) out(['error' => 'Código inválido'], 400);
    return [$code, "$dir/$code.json"];
}

function con_sala($in, $fn, $necesitaJugador = true) {
    list($code, $f) = codigo_ruta($in['code'] ?? '');
    if (!file_exists($f)) out(['error' => 'La sala no existe'], 404);
    $h = fopen($f, 'c+'); flock($h, LOCK_EX);
    $s = json_decode(stream_get_contents($h), true);
    $yo = null;
    if ($necesitaJugador) {
        $yo = buscar_jugador($s, $in);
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
function buscar_jugador($s, $in) {
    foreach ($s['players'] as $i => $p)
        if ($p['id'] === ($in['pid'] ?? '') && hash_equals($p['token'], (string)($in['token'] ?? ''))) return $i;
    return null;
}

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
// Para comparar nombres: sin tildes, sin mayúsculas, sin signos
function norm($s) {
    $s = texto_minus((string)$s);
    $s = strtr($s, ['á'=>'a','é'=>'e','í'=>'i','ó'=>'o','ú'=>'u','ü'=>'u','ñ'=>'n','à'=>'a','è'=>'e','ì'=>'i','ò'=>'o','ù'=>'u','ç'=>'c','&'=>' y ']);
    $s = preg_replace('/[^a-z0-9]+/', ' ', $s);
    return trim(preg_replace('/\s+/', ' ', $s));
}
function solo_anfitrion($s, $yo) { if ($s['players'][$yo]['id'] !== $s['host']) throw new Exception('Solo el anfitrión puede hacer eso'); }
function ahora() { return microtime(true); }

/* ---------- categorías ---------- */

function categorias() {
    static $c = null;
    if ($c === null) {
        $c = json_decode((string)@file_get_contents(__DIR__ . '/categorias.json'), true);
        if (!is_array($c)) $c = [];
        $c = array_values(array_filter($c, fn($x) => is_array($x) && !empty($x['id']) && !empty($x['artistas'])));
    }
    return $c;
}
function cats_validas($ids) {
    $todas = array_map(fn($c) => $c['id'], categorias());
    $ok = array_values(array_intersect($todas, array_map('strval', (array)$ids)));
    return $ok ?: array_slice($todas, 0, 1);
}
function artistas_de($ids) {
    $vistos = []; $lista = [];
    foreach (categorias() as $c) {
        if ($ids !== null && !in_array($c['id'], $ids, true)) continue;
        foreach ($c['artistas'] as $n) { $k = norm($n); if ($k !== '' && !isset($vistos[$k])) { $vistos[$k] = 1; $lista[] = (string)$n; } }
    }
    return $lista;
}

/* ---------- canciones (Deezer, con iTunes de respaldo) ---------- */

if (!function_exists('http_json')) {
    function http_json($url) {
        $ctx = stream_context_create(['http' => ['timeout' => 6, 'ignore_errors' => true,
            'header' => "User-Agent: JuegosConAmigos/1.0\r\nAccept: application/json\r\n"]]);
        $txt = @file_get_contents($url, false, $ctx);
        if (($txt === false || $txt === '') && function_exists('curl_init')) {
            $ch = curl_init($url);
            curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 6, CURLOPT_FOLLOWLOCATION => true,
                CURLOPT_USERAGENT => 'JuegosConAmigos/1.0']);
            $txt = curl_exec($ch); curl_close($ch);
        }
        if ($txt === false || $txt === '') throw new RuntimeException('sin conexión');
        $j = json_decode($txt, true);
        if (!is_array($j)) throw new RuntimeException('respuesta rara');
        return $j;
    }
}

// Saca "(Remastered 2011)", "- En Vivo", "(feat. X)" y parecidos del nombre del tema
function limpiar_titulo($orig) {
    $t = trim((string)$orig);
    $extra = 'remaster|remasteriz|feat\.?|ft\.|with |live|en vivo|vivo|version|versi[oó]n|edit|mono|stereo|deluxe|mix|demo|bonus|from |de la pel';
    $t = preg_replace('/\s*[\(\[][^\)\]]*(' . $extra . ')[^\)\]]*[\)\]]/iu', '', $t);
    $t = preg_replace('/\s+-\s+.*(' . $extra . ').*$/iu', '', $t);
    return trim($t) !== '' ? trim($t) : trim((string)$orig);
}
// Versiones en vivo, remixes, etc. (se mira solo lo que va entre paréntesis o después de " - ",
// para no descartar temas que se llaman así, como "Live Forever")
function tema_descartable($titulo, $version = '') {
    preg_match_all('/[\(\[]([^\)\]]*)[\)\]]|\s-\s(.*)$/u', (string)$titulo, $m);
    $extra = implode(' ', array_merge($m[1], $m[2])) . ' ' . $version;
    if (preg_match('/^\s*(intro|interlude|skit|medley)\b/iu', (string)$titulo)) return true;
    return (bool)preg_match('/\b(en vivo|live|remix|karaoke|instrumental|acapella|a capella|ac[uú]stic[oa]?|acoustic|unplugged|medley)\b/iu', $extra);
}

function cache_leer($k, $ttl) {
    global $cacheDir;
    $f = "$cacheDir/" . md5($k) . '.json';
    if (is_file($f) && filemtime($f) > time() - $ttl) { $d = json_decode((string)@file_get_contents($f), true); if (is_array($d)) return $d; }
    return null;
}
function cache_guardar($k, $d) { global $cacheDir; @file_put_contents("$cacheDir/" . md5($k) . '.json', json_encode($d, JSON_UNESCAPED_UNICODE)); }

function temas_deezer($nombre, $limite) {
    $id = cache_leer("dz-artista:$nombre", 30 * 86400)['id'] ?? null;
    if (!$id) {
        $r = http_json('https://api.deezer.com/search/artist?limit=5&q=' . rawurlencode($nombre));
        if (isset($r['error'])) throw new RuntimeException('deezer: ' . ($r['error']['message'] ?? 'error'));
        $lista = $r['data'] ?? [];
        if (!$lista) return [];
        $elegido = $lista[0];
        foreach ($lista as $x) if (norm($x['name'] ?? '') === norm($nombre)) { $elegido = $x; break; }
        $id = (int)$elegido['id'];
        cache_guardar("dz-artista:$nombre", ['id' => $id]);
    }
    $r = http_json("https://api.deezer.com/artist/$id/top?limit=$limite");
    if (isset($r['error'])) throw new RuntimeException('deezer: ' . ($r['error']['message'] ?? 'error'));
    $temas = []; $vistos = [];
    foreach ($r['data'] ?? [] as $t) {
        if (empty($t['preview']) || (int)($t['artist']['id'] ?? 0) !== $id) continue;
        if (tema_descartable($t['title'] ?? '', $t['title_version'] ?? '')) continue;
        $titulo = limpiar_titulo($t['title_short'] ?? $t['title'] ?? '');
        $k = norm($titulo);
        if ($k === '' || isset($vistos[$k])) continue;
        $vistos[$k] = 1;
        $temas[] = ['key' => 'dz' . $t['id'], 'title' => $titulo, 'preview' => $t['preview'],
            'cover' => $t['album']['cover_medium'] ?? ($t['album']['cover'] ?? ''), 'album' => $t['album']['title'] ?? ''];
    }
    return $temas;
}
function temas_itunes($nombre, $limite) {
    $r = http_json('https://itunes.apple.com/search?entity=song&attribute=artistTerm&country=UY&limit=60&term=' . rawurlencode($nombre));
    $temas = []; $vistos = []; $n = norm($nombre);
    foreach ($r['results'] ?? [] as $t) {
        if (empty($t['previewUrl']) || norm($t['artistName'] ?? '') !== $n) continue;
        if (tema_descartable($t['trackName'] ?? '')) continue;
        $titulo = limpiar_titulo($t['trackName'] ?? '');
        $k = norm($titulo);
        if ($k === '' || isset($vistos[$k])) continue;
        $vistos[$k] = 1;
        $temas[] = ['key' => 'it' . $t['trackId'], 'title' => $titulo, 'preview' => $t['previewUrl'],
            'cover' => str_replace('100x100bb', '300x300bb', $t['artworkUrl100'] ?? ''), 'album' => $t['collectionName'] ?? ''];
        if (count($temas) >= $limite) break;
    }
    return $temas;
}
function temas_de($nombre, $limite) {
    try { $t = temas_deezer($nombre, $limite); if ($t) return $t; }
    catch (RuntimeException $e) { /* probamos con iTunes */ }
    return temas_itunes($nombre, $limite);
}

// Elige el próximo tema con sus 4 opciones de título y 4 de artista. Se llama FUERA del candado de la sala.
function elegir_tema($settings, $usados) {
    $cats = cats_validas($settings['cats'] ?? []);
    $pool = artistas_de($cats);
    $limite = DIFICULTAD[$settings['dif'] ?? 'normal'] ?? 25;
    shuffle($pool);
    $fallas = 0; $probados = 0;
    foreach ($pool as $artista) {
        if ($probados >= 5 || $fallas >= 2) break;
        $probados++;
        try { $temas = temas_de($artista, $limite); }
        catch (RuntimeException $e) { $fallas++; continue; }
        $libres = array_values(array_filter($temas, fn($t) => !in_array($t['key'], $usados, true)));
        if (!$libres) continue;
        $tema = $libres[array_rand($libres)];

        // Opciones de título: otros temas del mismo artista (así no se adivina por el estilo)
        $otros = array_values(array_filter(array_map(fn($t) => $t['title'], $temas), fn($x) => norm($x) !== norm($tema['title'])));
        shuffle($otros);
        $titulos = array_slice($otros, 0, 3);
        if (count($titulos) < 3) {   // artista con pocos temas: se completa con temas de otro
            foreach ($pool as $otro) {
                if ($otro === $artista) continue;
                try { foreach (temas_de($otro, 10) as $t) if (count($titulos) < 3 && norm($t['title']) !== norm($tema['title'])) $titulos[] = $t['title']; }
                catch (RuntimeException $e) {}
                break;
            }
        }
        if (count($titulos) < 3) continue;
        $titulos[] = $tema['title']; shuffle($titulos);

        // Opciones de artista: otros de las categorías elegidas (o de todas si son pocos)
        $nombres = array_values(array_filter($pool, fn($x) => norm($x) !== norm($artista)));
        if (count($nombres) < 3) $nombres = array_values(array_filter(artistas_de(null), fn($x) => norm($x) !== norm($artista)));
        shuffle($nombres);
        $artistas = array_slice($nombres, 0, 3); $artistas[] = $artista; shuffle($artistas);

        return ['key' => $tema['key'], 'title' => $tema['title'], 'artist' => $artista, 'preview' => $tema['preview'],
            'cover' => $tema['cover'], 'album' => $tema['album'], 'dur' => CLIP,
            'topts' => $titulos, 'aopts' => $artistas,
            'tok' => array_search($tema['title'], $titulos, true), 'aok' => array_search($artista, $artistas, true)];
    }
    if ($fallas > 0) throw new Exception('No pude traer canciones de Deezer ahora. Probá de nuevo en un ratito.');
    throw new Exception('No encontré canciones nuevas en esas categorías. Elegí otras o probá de nuevo.');
}

/* ---------- reloj de la canción ---------- */
// clip = {pos, at, on}: si on, la canción va por pos + (ahora - at); si no, está pausada en pos.
function pos_actual($s, $t = null) {
    $c = $s['clip'] ?? null; if (!$c) return 0.0;
    $t = $t ?? ahora();
    return $c['on'] ? $c['pos'] + max(0.0, $t - $c['at']) : $c['pos'];
}
function tick(&$s) {
    $t = ahora();
    if ($s['phase'] === 'play' && pos_actual($s, $t) >= ($s['song']['dur'] ?? CLIP) - 0.3) revelar($s);
    if ($s['phase'] === 'guess' && $t >= ($s['guessEnd'] ?? PHP_INT_MAX)) responder($s, $s['guesser'], -1, -1);
}
function revelar(&$s) {
    $s['phase'] = 'reveal'; $s['guesser'] = null;
    $p = min(pos_actual($s), $s['song']['dur'] ?? CLIP);
    // mientras se ve la respuesta, el tema sigue sonando hasta el final
    $s['clip'] = $p < ($s['song']['dur'] ?? CLIP) - 1 ? ['pos' => $p, 'at' => ahora() + 0.6, 'on' => true] : ['pos' => $p, 'at' => ahora(), 'on' => false];
}
function responder(&$s, $id, $t, $a) {
    $song = $s['song'];
    $tOk = $t === $song['tok']; $aOk = $a === $song['aok'];
    $pts = ($tOk ? PTS_TEMA : 0) + ($aOk ? PTS_ARTIS : 0);
    foreach ($s['players'] as &$p) if ($p['id'] === $id) $p['score'] += $pts;
    unset($p);
    $s['answers'][] = ['id' => $id, 't' => $t >= 0 ? $song['topts'][$t] : null, 'a' => $a >= 0 ? $song['aopts'][$a] : null,
        'tOk' => $tOk, 'aOk' => $aOk, 'pts' => $pts];
    $s['tried'][] = $id; $s['guesser'] = null;
    if ($tOk || count($s['tried']) >= count($s['players'])) { revelar($s); return; }
    // le erró al tema: vuelve a sonar para los que quedan
    $s['phase'] = 'play';
    $s['clip'] = ['pos' => pos_actual($s), 'at' => ahora() + REANUDA, 'on' => true];
}
function poner_tema(&$s, $tema) {
    $s['n']++; $s['song'] = $tema;
    $s['usados'][] = $tema['key']; $s['usados'] = array_slice($s['usados'], -400);
    $s['clip'] = ['pos' => 0.0, 'at' => ahora() + PREVIA, 'on' => true];
    $s['tried'] = []; $s['answers'] = []; $s['guesser'] = null; $s['guessEnd'] = null;
    $s['phase'] = 'play';
}

function vista($s, $yo) {
    $me = $s['players'][$yo];
    $v = [
        'code' => $s['code'], 'phase' => $s['phase'], 'v' => $s['v'], 'now' => ahora(),
        'isHost' => $me['id'] === $s['host'], 'meId' => $me['id'],
        'settings' => $s['settings'], 'n' => $s['n'], 'total' => $s['settings']['songs'],
        'players' => array_map(fn($p) => ['id' => $p['id'], 'name' => $p['name'], 'score' => $p['score'],
            'host' => $p['id'] === $s['host'], 'tried' => in_array($p['id'], $s['tried'] ?? [], true)], $s['players']),
    ];
    if (in_array($s['phase'], ['lobby'], true) || empty($s['song'])) return $v;
    $song = $s['song'];
    $v['clip'] = $s['clip']; $v['preview'] = $song['preview']; $v['dur'] = $song['dur'];
    $v['guesser'] = $s['guesser'] ?? null;
    $v['guessEnd'] = $s['phase'] === 'guess' ? $s['guessEnd'] : null;
    if ($s['phase'] === 'guess' && $s['guesser'] === $me['id']) $v['opts'] = ['t' => $song['topts'], 'a' => $song['aopts']];
    $v['answers'] = $s['answers'] ?? [];
    if (in_array($s['phase'], ['reveal', 'end'], true)) {
        $v['song'] = ['title' => $song['title'], 'artist' => $song['artist'], 'cover' => $song['cover'], 'album' => $song['album']];
    }
    return $v;
}

// Lee la sala sin candado (para buscar el tema en internet sin trabar a los demás)
function sala_sin_candado($in) {
    list($code, $f) = codigo_ruta($in['code'] ?? '');
    if (!file_exists($f)) out(['error' => 'La sala no existe'], 404);
    $s = json_decode((string)file_get_contents($f), true);
    $yo = buscar_jugador($s, $in);
    if ($yo === null) out(['error' => 'No autorizado'], 403);
    if ($s['players'][$yo]['id'] !== $s['host']) out(['error' => 'Solo el anfitrión puede hacer eso'], 400);
    return $s;
}

switch ($a) {
case 'config':
    out(['lan' => (getenv('TRIVIA_URL') ?: null),
        'cats' => array_map(fn($c) => ['id' => $c['id'], 'nombre' => $c['nombre'] ?? $c['id'], 'emoji' => $c['emoji'] ?? '🎵',
            'cant' => count($c['artistas'])], categorias())]);

case 'create':
    $name = nombre_limpio($in['name'] ?? '');
    foreach (glob("$dir/*.json") as $f) if (filemtime($f) < time() - 6 * 3600) @unlink($f);
    $letras = 'ABCDEFGHJKLMNPQRSTUVWXYZ';
    do { $code = ''; for ($i = 0; $i < 4; $i++) $code .= $letras[random_int(0, strlen($letras) - 1)]; } while (file_exists("$dir/$code.json"));
    $tok = bin2hex(random_bytes(8));
    $s = ['code' => $code, 'v' => 1, 'phase' => 'lobby', 'host' => 'p1', 'n' => 0, 'usados' => [],
        'settings' => ['cats' => cats_validas([]), 'songs' => 10, 'dif' => 'normal'],
        'players' => [['id' => 'p1', 'name' => $name, 'token' => $tok, 'score' => 0]],
        'song' => null, 'clip' => null, 'tried' => [], 'answers' => [], 'guesser' => null];
    file_put_contents("$dir/$code.json", json_encode($s, JSON_UNESCAPED_UNICODE));
    out(['code' => $code, 'pid' => 'p1', 'token' => $tok]);

case 'join':
    $name = nombre_limpio($in['name'] ?? '');
    list($code, $f) = codigo_ruta($in['code'] ?? '');
    $res = con_sala(['code' => $code], function (&$s) use ($name) {
        if (!in_array($s['phase'], ['lobby', 'end'], true)) throw new Exception('La partida ya empezó, esperá a que termine');
        if (count($s['players']) >= MAX_JUG) throw new Exception('Sala llena (máx. ' . MAX_JUG . ')');
        foreach ($s['players'] as $p) if (texto_minus($p['name']) === texto_minus($name)) throw new Exception('Ese nombre ya está usado');
        $id = 'p' . (count($s['players']) + 1) . substr(bin2hex(random_bytes(1)), 0, 2);
        $tok = bin2hex(random_bytes(8));
        $s['players'][] = ['id' => $id, 'name' => $name, 'token' => $tok, 'score' => 0];
        return ['pid' => $id, 'token' => $tok];
    }, false);
    out(['code' => $code] + $res);

case 'state':
    out(con_sala($in, fn(&$s, $yo) => vista($s, $yo)));

case 'settings':
    con_sala($in, function (&$s, $yo) use ($in) {
        solo_anfitrion($s, $yo);
        if (!in_array($s['phase'], ['lobby', 'end'], true)) throw new Exception('Ya empezó');
        $n = (int)($in['songs'] ?? 10); if (!in_array($n, CANTIDADES, true)) $n = 10;
        $d = (string)($in['dif'] ?? 'normal'); if (!isset(DIFICULTAD[$d])) $d = 'normal';
        $s['settings'] = ['cats' => cats_validas($in['cats'] ?? []), 'songs' => $n, 'dif' => $d];
    });
    out(['ok' => true]);

case 'start':   // anfitrión: arranca la partida (desde la sala de espera o al final)
case 'next':    // anfitrión: pasa al próximo tema
    $s0 = sala_sin_candado($in);
    $fin = $a === 'next' && $s0['n'] >= $s0['settings']['songs'];
    $tema = $fin ? null : elegir_tema($s0['settings'], $s0['usados'] ?? []);
    con_sala($in, function (&$s, $yo) use ($a, $s0, $tema) {
        solo_anfitrion($s, $yo);
        if ($a === 'start') {
            if (!in_array($s['phase'], ['lobby', 'end'], true)) throw new Exception('Ya empezó');
            if (count($s['players']) < MIN_JUG) throw new Exception('Faltan jugadores');
            foreach ($s['players'] as &$p) $p['score'] = 0;
            unset($p);
            $s['n'] = 0;
        } else {
            if ($s['phase'] !== 'reveal' || $s['n'] !== $s0['n']) throw new Exception('Ya se pasó al siguiente tema');
        }
        if ($tema === null) { $s['phase'] = 'end'; $s['clip'] = ['pos' => pos_actual($s), 'at' => ahora(), 'on' => false]; return; }
        poner_tema($s, $tema);
    });
    out(['ok' => true]);

case 'buzz':    // "¡La sé!": pausa la música para todos y le toca adivinar
    $r = con_sala($in, function (&$s, $yo) {
        $me = $s['players'][$yo]['id'];
        if ($s['phase'] === 'guess') throw new Exception($s['guesser'] === $me ? 'Ya es tu turno' : 'Se te adelantaron');
        if ($s['phase'] !== 'play') throw new Exception('Ahora no se puede');
        if (in_array($me, $s['tried'], true)) throw new Exception('Ya respondiste este tema');
        if (ahora() < $s['clip']['at'] - 0.2) throw new Exception('Esperá a que empiece a sonar');
        $s['clip'] = ['pos' => pos_actual($s), 'at' => ahora(), 'on' => false];
        $s['phase'] = 'guess'; $s['guesser'] = $me; $s['guessEnd'] = ahora() + ADIVINAR;
        return ['ok' => true];
    });
    out($r);

case 'answer':
    con_sala($in, function (&$s, $yo) use ($in) {
        $me = $s['players'][$yo]['id'];
        if ($s['phase'] !== 'guess' || $s['guesser'] !== $me) throw new Exception('Se terminó tu tiempo');
        $t = (int)($in['t'] ?? -1); $a = (int)($in['a'] ?? -1);
        if ($t < -1 || $t > 3) $t = -1;
        if ($a < -1 || $a > 3) $a = -1;
        responder($s, $me, $t, $a);
    });
    out(['ok' => true]);

case 'again':   // anfitrión: vuelve a la sala de espera (para cambiar categorías)
    con_sala($in, function (&$s, $yo) {
        solo_anfitrion($s, $yo);
        if ($s['phase'] !== 'end') throw new Exception('Fase incorrecta');
        $s['phase'] = 'lobby'; $s['song'] = null; $s['clip'] = null; $s['n'] = 0;
        foreach ($s['players'] as &$p) $p['score'] = 0;
        unset($p);
    });
    out(['ok' => true]);

default:
    out(['error' => 'Acción desconocida'], 400);
}
