<?php
/**
 * Trivia entre Amigos - backend de salas (PHP + archivos JSON).
 * Funciona en hosting compartido (Hostinger): no necesita base de datos ni WebSockets.
 */
declare(strict_types=1);
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

const DATA_DIR    = __DIR__ . '/data';
const Q_DIR       = __DIR__ . '/preguntas';
const Q_TIME      = 30;      // segundos por ronda
const ROUND_OPTS  = [10, 15, 20];   // cantidades de rondas que se pueden elegir
const MAX_ROUNDS  = 20;      // tope de rondas por partida
const SPIN_TIME   = 4.0;     // segundos de ruleta (con musiquita) antes de cada pregunta
const DUEL_TIME   = 30;      // segundos para responder un duelo
const DUEL_INTRO  = 3.5;     // segundos de presentación del duelo
const DUEL_REVEAL = 7;       // segundos mostrando quién ganó el duelo
const PTS_FIRST   = 5;       // primero en acertar
const PTS_OK      = 3;       // los demás que aciertan
const PTS_BAD     = -1;      // el que se equivoca
const REVEAL_TIME = 6;       // segundos mostrando la respuesta correcta
const MAX_PLAYERS = 12;
const ROOM_TTL    = 43200;   // las salas se borran a las 12 h sin uso

const CATS = [
    'general'  => ['label' => 'General',           'icon' => '🧠'],
    'futbol'   => ['label' => 'Fútbol',            'icon' => '⚽'],
    'banderas' => ['label' => 'Banderas',          'icon' => '🚩'],
    'uruguay'  => ['label' => 'Uruguay',           'icon' => '🧉'],
    'campeon'  => ['label' => 'Campeón del mundo', 'icon' => '🏆'],
    'futuy'    => ['label' => 'Fútbol uruguayo',   'icon' => '🏟️'],
    'animales' => ['label' => 'Animales',          'icon' => '🦁'],
    'ciencia'  => ['label' => 'Ciencia',           'icon' => '🔬'],
    'historia' => ['label' => 'Historia',          'icon' => '📜'],
];

/* ---------- utilidades ---------- */

function out(array $a): void { echo json_encode($a, JSON_UNESCAPED_UNICODE); exit; }
function fail(string $msg, int $code = 200, array $extra = []): void {
    if ($code !== 200) http_response_code($code);
    out(array_merge(['ok' => false, 'error' => $msg], $extra));
}
function clean_name($s): string {
    $s = trim(strip_tags((string)$s));
    $s = preg_replace('/\s+/u', ' ', $s) ?? '';
    return function_exists('mb_substr') ? mb_substr($s, 0, 16) : substr($s, 0, 16);
}
function load_bank(string $cat): array {
    if (!isset(CATS[$cat])) return [];
    $f = Q_DIR . "/$cat.json";
    if (!is_file($f)) return [];
    $d = json_decode((string)file_get_contents($f), true);
    if (!is_array($d)) return [];
    return array_values(array_filter($d, function ($q) {
        return is_array($q) && isset($q['q'], $q['o'], $q['a']) && is_array($q['o'])
            && count($q['o']) === 4 && is_int($q['a']) && $q['a'] >= 0 && $q['a'] <= 3;
    }));
}
function new_token(): string { return bin2hex(random_bytes(12)); }
function room_file(string $code): string { return DATA_DIR . "/room_$code.json"; }

function cleanup(): void {
    foreach (glob(DATA_DIR . '/room_*.json') ?: [] as $f) {
        if (@filemtime($f) < time() - ROOM_TTL) @unlink($f);
    }
}

/** Abre la sala con bloqueo exclusivo, ejecuta $fn(&$room) -> [respuesta, sucio] y guarda si cambió. */
function with_room(string $code, callable $fn): array {
    $code = strtoupper(trim($code));
    if (!preg_match('/^[A-Z]{4}$/', $code)) fail('Código inválido');
    $f = room_file($code);
    if (!is_file($f)) fail('Esa sala no existe (revisá el código)', 200, ['gone' => true]);
    $h = fopen($f, 'c+');
    if (!$h) fail('No se pudo abrir la sala', 500);
    flock($h, LOCK_EX);
    rewind($h);
    $room = json_decode((string)stream_get_contents($h), true);
    if (!is_array($room)) { flock($h, LOCK_UN); fclose($h); fail('Sala dañada', 500, ['gone' => true]); }
    [$res, $dirty] = $fn($room);
    if ($dirty) {
        $room['upd'] = time();
        ftruncate($h, 0); rewind($h);
        fwrite($h, json_encode($room, JSON_UNESCAPED_UNICODE));
        fflush($h);
    }
    flock($h, LOCK_UN);
    fclose($h);
    return $res;
}

function me_idx(array $r, string $token): int {
    if ($token === '') return -1;
    foreach ($r['players'] as $i => $p) {
        if ($p['token'] !== '' && hash_equals($p['token'], $token)) return $i;
    }
    return -1;
}
function joined_count(array $r): int {
    $n = 0; foreach ($r['players'] as $p) if ($p['joined']) $n++;
    return $n;
}

/* ---------- lógica del juego ---------- */

function start_question(array &$r): void {
    $r['phase']   = 'spin';
    $r['spinEnd'] = microtime(true) + SPIN_TIME;
    $r['qstart']  = 0; $r['qend'] = 0;
    $r['answers'] = [];
    $r['gains']   = [];
    $r['hide']    = [];
    $r['v']++;
}

function new_player(string $name): array {
    return ['name' => $name, 'token' => '', 'joined' => false, 'host' => false, 'score' => 0, 'correct' => 0, 'fifty' => false, 'duel' => false];
}
function reset_scores(array &$r): void {
    foreach ($r['players'] as &$p) { $p['score'] = 0; $p['correct'] = 0; $p['fifty'] = false; $p['duel'] = false; }
    unset($p);
    $r['duels'] = []; $r['duel'] = null; $r['dq'] = []; $r['hide'] = [];
}

/** Pregunta que se está respondiendo ahora (ronda o duelo). */
function cur_q(array $r): ?array {
    if (in_array($r['phase'], ['duelintro', 'duel', 'duelreveal'], true)) return $r['duel']['q'] ?? null;
    return $r['qs'][$r['qi']] ?? null;
}

/** Empieza el siguiente duelo de la cola. */
function start_duel(array &$r): void {
    $d = array_shift($r['duels']);
    $q = array_shift($r['dq']);
    if (!$q) {                                   // sin preguntas de reserva: reciclar una ya jugada
        $q = $r['qs'][array_rand($r['qs'])];
    }
    $r['duel'] = ['a' => $d['a'], 'b' => $d['b'], 'q' => $q, 'ans' => [], 'res' => null];
    $r['phase'] = 'duelintro';
    $r['duelEnd'] = microtime(true) + DUEL_INTRO;
    $r['hide'] = [];
    $r['v']++;
}

function do_duel_reveal(array &$r): void {
    $d = &$r['duel'];
    $q = $d['q'];
    $ok = [];
    foreach (['a', 'b'] as $k) {
        $an = $d['ans'][$k] ?? null;
        $ok[$k] = $an !== null && (int)$an['c'] === (int)$q['a'];
    }
    $win = null;
    if ($ok['a'] && !$ok['b']) $win = 'a';
    elseif ($ok['b'] && !$ok['a']) $win = 'b';
    elseif ($ok['a'] && $ok['b']) $win = ($d['ans']['a']['t'] <= $d['ans']['b']['t']) ? 'a' : 'b';   // ambos aciertan: gana el más rápido
    $amount = 0; $winner = -1; $loser = -1;
    if ($win !== null) {
        $winner = $d[$win]; $loser = $d[$win === 'a' ? 'b' : 'a'];
        $amount = intdiv(max(0, (int)$r['players'][$loser]['score']), 2);
        $r['players'][$winner]['score'] += $amount;
        $r['players'][$loser]['score']  -= $amount;
    }
    $d['res'] = ['winner' => $winner, 'loser' => $loser, 'amount' => $amount, 'both' => $ok['a'] && $ok['b']];
    unset($d);
    $r['phase'] = 'duelreveal';
    $r['duelEnd'] = microtime(true) + DUEL_REVEAL;
    $r['v']++;
}

/** Después de una ronda o de un duelo: otro duelo pendiente, la próxima ronda o el final. */
function after_round(array &$r): void {
    if (!empty($r['duels'])) { start_duel($r); return; }
    $r['duel'] = null;
    if ($r['qi'] + 1 >= count($r['qs'])) { $r['phase'] = 'final'; $r['v']++; }
    else { $r['qi']++; start_question($r); }
}

/** Segundos que le quedan a la fase actual (ruleta, pregunta o respuesta). */
function phase_left(array $r): float {
    $now = microtime(true);
    if ($r['phase'] === 'spin')     return max(0.0, $r['spinEnd'] - $now);
    if ($r['phase'] === 'question') return max(0.0, $r['qend'] - $now);
    if ($r['phase'] === 'reveal')   return max(0.0, $r['revealEnd'] - $now);
    if (in_array($r['phase'], ['duelintro', 'duel', 'duelreveal'], true)) return max(0.0, $r['duelEnd'] - $now);
    return 0.0;
}

function do_reveal(array &$r): void {
    $q = $r['qs'][$r['qi']];
    // el primero en acertar (el que respondió antes) suma 5; los demás que aciertan, 3; el que erra, -1
    $first = -1; $bestT = INF;
    foreach ($r['answers'] as $i => $a) {
        if ((int)$a['c'] === (int)$q['a'] && $a['t'] < $bestT) { $bestT = $a['t']; $first = (int)$i; }
    }
    $gains = [];
    foreach ($r['players'] as $i => &$p) {
        $a = $r['answers'][$i] ?? null;
        $g = 0;
        if ($a !== null) {
            if ((int)$a['c'] === (int)$q['a']) {
                $g = $i === $first ? PTS_FIRST : PTS_OK;
                $p['correct'] = ($p['correct'] ?? 0) + 1;
            } else $g = PTS_BAD;
        }
        $gains[$i] = $g;
        $p['score'] += $g;
    }
    unset($p);
    $r['gains']     = $gains;
    $r['first']     = $first;
    $r['phase']     = 'reveal';
    $r['revealEnd'] = microtime(true) + REVEAL_TIME;
    $r['v']++;
}

/** Avanza el estado según el reloj. Devuelve true si cambió algo. */
function tick(array &$r): bool {
    $now = microtime(true);
    $changed = false;
    if ($r['phase'] === 'spin') {
        if ($now >= $r['spinEnd']) {
            $r['phase'] = 'question'; $r['qstart'] = $now; $r['qend'] = $now + Q_TIME; $r['v']++;
            $changed = true;
        }
    } elseif ($r['phase'] === 'question') {
        $all = count($r['answers']) >= count($r['players']);
        if ($now >= $r['qend'] || $all) { do_reveal($r); $changed = true; }
    } elseif ($r['phase'] === 'reveal' && $now >= $r['revealEnd']) {
        after_round($r);
        $changed = true;
    } elseif ($r['phase'] === 'duelintro' && $now >= $r['duelEnd']) {
        $r['phase'] = 'duel'; $r['duelEnd'] = $now + DUEL_TIME; $r['v']++;
        $changed = true;
    } elseif ($r['phase'] === 'duel') {
        if ($now >= $r['duelEnd'] || count($r['duel']['ans']) >= 2) { do_duel_reveal($r); $changed = true; }
    } elseif ($r['phase'] === 'duelreveal' && $now >= $r['duelEnd']) {
        after_round($r);
        $changed = true;
    }
    return $changed;
}

function build_questions(array $cats, int $total): array {
    $pools = [];
    foreach ($cats as $c) {
        $bank = load_bank($c);
        shuffle($bank);
        foreach ($bank as &$q) $q['cat'] = $c;
        unset($q);
        if ($bank) $pools[$c] = $bank;
    }
    $qs = [];
    while (count($qs) < $total && $pools) {            // reparto parejo entre categorías
        foreach ($pools as $c => &$pool) {
            if (count($qs) >= $total) break;
            $qs[] = array_shift($pool);
            if (!$pool) unset($pools[$c]);
        }
        unset($pool);
    }
    shuffle($qs);
    foreach ($qs as &$q) {                              // mezclar opciones
        $idx = [0, 1, 2, 3]; shuffle($idx);
        $o = []; $a = 0;
        foreach ($idx as $new => $old) { $o[$new] = (string)$q['o'][$old]; if ($old === $q['a']) $a = $new; }
        $q['o'] = $o; $q['a'] = $a;
    }
    unset($q);
    return $qs;
}

/** Vista pública (sin respuestas ni tokens) para el jugador $me. */
function view(array $r, int $me): array {
    $now = microtime(true);
    $ph = $r['phase'];
    $v = [
        'ok' => true, 'v' => $r['v'], 'code' => $r['code'], 'phase' => $ph,
        'me' => $me, 'cats' => $r['cats'], 'total' => $r['total'], 'played' => count($r['qs']), 'n' => count($r['players']),
        'players' => [],
    ];
    $inRound = in_array($ph, ['spin', 'question', 'reveal'], true);
    $inDuel  = in_array($ph, ['duelintro', 'duel', 'duelreveal'], true);
    foreach ($r['players'] as $i => $p) {
        $answered = false;
        if ($inRound) $answered = isset($r['answers'][$i]);
        if ($inDuel && $r['duel']) {
            foreach (['a', 'b'] as $k) if ($r['duel'][$k] === $i && isset($r['duel']['ans'][$k])) $answered = true;
        }
        $v['players'][] = [
            'name' => $p['name'], 'joined' => $p['joined'], 'host' => $p['host'],
            'score' => $p['score'], 'correct' => $p['correct'] ?? 0,
            'answered' => $answered, 'fifty' => !empty($p['fifty']), 'duel' => !empty($p['duel']),
        ];
    }
    $v['duels'] = array_values(array_map(fn($d) => ['a' => $d['a'], 'b' => $d['b']], $r['duels'] ?? []));
    $hide = ($me >= 0 && isset($r['hide'][$me])) ? $r['hide'][$me] : [];

    if ($inRound) {
        $q = $r['qs'][$r['qi']];
        if ($ph === 'spin') {
            // durante la ruleta solo se muestra la categoría: nunca la pregunta ni la respuesta
            $v['question'] = ['k' => 'r' . ($r['qi'] + 1), 'n' => $r['qi'] + 1, 'of' => count($r['qs']), 'cat' => $q['cat']];
            $v['tleft'] = phase_left($r);
        } else {
            $v['question'] = [
                'k' => 'r' . ($r['qi'] + 1), 'n' => $r['qi'] + 1, 'of' => count($r['qs']), 'cat' => $q['cat'],
                'q' => $q['q'], 'o' => $q['o'], 'i' => $q['i'] ?? null,
            ];
            if ($ph === 'question') {
                $v['tleft'] = max(0.0, $r['qend'] - $now);
                $v['qtime'] = Q_TIME;
                $v['hide']  = $hide;
                if ($me >= 0 && isset($r['answers'][$me])) $v['myPick'] = (int)$r['answers'][$me]['c'];
            } else {
                $v['tleft'] = max(0.0, $r['revealEnd'] - $now);
                $v['hide']  = $hide;
                $picks = []; $gains = [];
                foreach ($r['players'] as $i => $p) {
                    $picks[] = isset($r['answers'][$i]) ? (int)$r['answers'][$i]['c'] : -1;
                    $gains[] = (int)($r['gains'][$i] ?? 0);
                }
                $v['reveal'] = ['a' => (int)$q['a'], 'picks' => $picks, 'gains' => $gains, 'first' => (int)($r['first'] ?? -1)];
            }
        }
    } elseif ($inDuel && $r['duel']) {
        $d = $r['duel']; $q = $d['q'];
        $v['duel'] = ['a' => $d['a'], 'b' => $d['b'], 'res' => $d['res']];
        $v['tleft'] = phase_left($r);
        if ($ph !== 'duelintro') {
            $v['question'] = [
                'k' => 'd' . ($r['qi'] + 1) . '-' . $d['a'] . '-' . $d['b'], 'n' => $r['qi'] + 1, 'of' => count($r['qs']), 'cat' => $q['cat'],
                'q' => $q['q'], 'o' => $q['o'], 'i' => $q['i'] ?? null,
            ];
            $v['hide'] = $hide;
            $mine = $me === $d['a'] ? 'a' : ($me === $d['b'] ? 'b' : null);
            if ($ph === 'duel') {
                $v['qtime'] = DUEL_TIME;
                if ($mine && isset($d['ans'][$mine])) $v['myPick'] = (int)$d['ans'][$mine]['c'];
            } else {
                $v['reveal'] = [
                    'a' => (int)$q['a'],
                    'pa' => isset($d['ans']['a']) ? (int)$d['ans']['a']['c'] : -1,
                    'pb' => isset($d['ans']['b']) ? (int)$d['ans']['b']['c'] : -1,
                ];
            }
        }
    }
    return $v;
}

/** Índice del duelista ('a' o 'b') que es $me en el duelo actual, o null. */
function duel_side(array $r, int $me): ?string {
    if (empty($r['duel'])) return null;
    if ($r['duel']['a'] === $me) return 'a';
    if ($r['duel']['b'] === $me) return 'b';
    return null;
}

/* ---------- entrada ---------- */

$in = json_decode((string)file_get_contents('php://input'), true);
if (!is_array($in)) $in = $_POST;
$action = (string)($in['action'] ?? '');
$code   = (string)($in['code'] ?? '');
$token  = (string)($in['token'] ?? '');

if (!is_dir(DATA_DIR)) @mkdir(DATA_DIR, 0755, true);
if (!is_file(DATA_DIR . '/.htaccess')) {
    @file_put_contents(DATA_DIR . '/.htaccess', "<IfModule mod_authz_core.c>\nRequire all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\nDeny from all\n</IfModule>\n");
}

switch ($action) {

    case 'config': {
        $cats = [];
        foreach (CATS as $k => $c) $cats[] = ['id' => $k, 'label' => $c['label'], 'icon' => $c['icon'], 'count' => count(load_bank($k))];
        out(['ok' => true, 'cats' => $cats, 'qtime' => Q_TIME, 'rounds' => ROUND_OPTS, 'max' => MAX_PLAYERS, 'lan' => (getenv('TRIVIA_URL') ?: null)]);
    }

    case 'create': {
        cleanup();
        $n = max(2, min(MAX_PLAYERS, (int)($in['n'] ?? 2)));
        $names = is_array($in['names'] ?? null) ? $in['names'] : [];
        $players = [];
        for ($i = 0; $i < $n; $i++) {
            $nm = clean_name($names[$i] ?? '');
            if ($nm === '') $nm = $i === 0 ? 'Anfitrión' : 'Jugador ' . ($i + 1);
            $players[] = new_player($nm);
        }
        $tok = new_token();
        $players[0]['token'] = $tok; $players[0]['joined'] = true; $players[0]['host'] = true;

        $letters = 'ABCDEFGHJKLMNPQRSTUVWXYZ';
        $cats = array_values(array_filter(array_keys(CATS), fn($c) => count(load_bank($c)) > 0));
        for ($try = 0; $try < 50; $try++) {
            $c = '';
            for ($k = 0; $k < 4; $k++) $c .= $letters[random_int(0, strlen($letters) - 1)];
            $f = room_file($c);
            $h = @fopen($f, 'x');
            if (!$h) continue;
            $room = [
                'code' => $c, 'created' => time(), 'upd' => time(), 'v' => 1, 'phase' => 'lobby',
                'players' => $players, 'cats' => $cats, 'total' => ROUND_OPTS[0],
                'qs' => [], 'qi' => 0, 'answers' => [], 'gains' => [], 'qstart' => 0, 'qend' => 0, 'revealEnd' => 0,
                'hide' => [], 'duels' => [], 'duel' => null, 'dq' => [], 'duelEnd' => 0, 'first' => -1,
            ];
            fwrite($h, json_encode($room, JSON_UNESCAPED_UNICODE)); fclose($h);
            out(['ok' => true, 'code' => $c, 'token' => $tok, 'me' => 0]);
        }
        fail('No se pudo crear la sala, probá de nuevo', 500);
    }

    case 'peek': {   // para la pantalla "unirme"
        out(with_room($code, function (array &$r) {
            if ($r['phase'] === 'closed') fail('La sala se cerró', 200, ['gone' => true]);
            $ps = [];
            foreach ($r['players'] as $i => $p) $ps[] = ['slot' => $i, 'name' => $p['name'], 'joined' => $p['joined'], 'host' => $p['host']];
            return [['ok' => true, 'code' => $r['code'], 'phase' => $r['phase'], 'players' => $ps], false];
        }));
    }

    case 'join': {
        $slot = (int)($in['slot'] ?? -1);
        $name = clean_name($in['name'] ?? '');
        out(with_room($code, function (array &$r) use ($slot, $name, $token) {
            if ($r['phase'] === 'closed') fail('La sala se cerró', 200, ['gone' => true]);
            if (!isset($r['players'][$slot])) fail('Elegí un jugador de la lista');
            $p = &$r['players'][$slot];
            if ($p['joined']) {
                if ($token !== '' && hash_equals($p['token'], $token)) return [['ok' => true, 'code' => $r['code'], 'token' => $token, 'me' => $slot], false];
                fail('Ese lugar ya está ocupado');
            }
            if ($r['phase'] !== 'lobby') fail('La partida ya empezó');
            $p['token'] = new_token(); $p['joined'] = true;
            if ($name !== '') $p['name'] = $name;
            $r['v']++;
            return [['ok' => true, 'code' => $r['code'], 'token' => $p['token'], 'me' => $slot], true];
        }));
    }

    case 'state': {
        $cv = (int)($in['v'] ?? -1);
        out(with_room($code, function (array &$r) use ($token, $cv) {
            if ($r['phase'] === 'closed') fail('El anfitrión cerró la sala', 200, ['gone' => true]);
            $me = me_idx($r, $token);
            if ($me < 0) fail('Ya no estás en esta sala', 200, ['gone' => true]);
            $dirty = tick($r);
            if ($cv === $r['v'] && !$dirty) {
                return [['ok' => true, 'same' => true, 'phase' => $r['phase'], 'tleft' => phase_left($r)], false];
            }
            return [view($r, $me), $dirty];
        }));
    }

    case 'setup': {
        out(with_room($code, function (array &$r) use ($token, $in) {
            $me = me_idx($r, $token);
            if ($me < 0 || !$r['players'][$me]['host']) fail('Solo el anfitrión puede cambiar esto');
            if ($r['phase'] !== 'lobby') fail('La partida ya empezó');
            if (isset($in['n'])) {
                $n = max(2, min(MAX_PLAYERS, (int)$in['n']));
                while (count($r['players']) < $n) {
                    $r['players'][] = new_player('Jugador ' . (count($r['players']) + 1));
                }
                while (count($r['players']) > $n && !end($r['players'])['joined']) array_pop($r['players']);
            }
            if (is_array($in['names'] ?? null)) {
                foreach ($in['names'] as $i => $nm) {
                    $i = (int)$i;
                    if (!isset($r['players'][$i])) continue;
                    if ($r['players'][$i]['joined'] && $i !== $me) continue;
                    $c = clean_name($nm);
                    if ($c !== '') $r['players'][$i]['name'] = $c;
                }
            }
            if (is_array($in['cats'] ?? null)) {
                $cats = array_values(array_filter($in['cats'], fn($c) => is_string($c) && isset(CATS[$c]) && count(load_bank($c)) > 0));
                if (!$cats) fail('Elegí al menos una categoría');
                $r['cats'] = $cats;
            }
            if (isset($in['total'])) {
                $t = (int)$in['total'];
                if (!in_array($t, ROUND_OPTS, true)) fail('Elegí 10, 15 o 20 rondas');
                $r['total'] = $t;
            }
            $r['v']++;
            return [view($r, $me), true];
        }));
    }

    case 'start': {
        out(with_room($code, function (array &$r) use ($token) {
            $me = me_idx($r, $token);
            if ($me < 0 || !$r['players'][$me]['host']) fail('Solo el anfitrión puede empezar');
            if ($r['phase'] !== 'lobby') fail('La partida ya empezó');
            if (joined_count($r) < 1) fail('Falta gente');
            $r['players'] = array_values(array_filter($r['players'], fn($p) => $p['joined']));
            // preguntas de las rondas + reserva para los duelos (uno por jugador como máximo)
            $all = build_questions($r['cats'], $r['total'] + count($r['players']));
            if (!$all) fail('No hay preguntas cargadas en esas categorías');
            $qs = array_slice($all, 0, $r['total']);
            reset_scores($r);
            $r['dq'] = array_slice($all, count($qs));
            $r['qs'] = $qs; $r['qi'] = 0;
            start_question($r);
            return [view($r, me_idx($r, $token)), true];
        }));
    }

    case 'answer': {
        $c = (int)($in['c'] ?? -1);
        out(with_room($code, function (array &$r) use ($token, $c) {
            $me = me_idx($r, $token);
            if ($me < 0) fail('Ya no estás en esta sala', 200, ['gone' => true]);
            $dirty = false;
            $now = microtime(true);
            if ($r['phase'] === 'question' && $c >= 0 && $c <= 3 && !isset($r['answers'][$me]) && $now <= $r['qend'] + 1.5
                && !in_array($c, $r['hide'][$me] ?? [], true)) {
                $r['answers'][$me] = ['c' => $c, 't' => min($now, $r['qend'])];
                $r['v']++; $dirty = true;
            }
            $side = duel_side($r, $me);
            if ($r['phase'] === 'duel' && $side && $c >= 0 && $c <= 3 && !isset($r['duel']['ans'][$side]) && $now <= $r['duelEnd'] + 1.5
                && !in_array($c, $r['hide'][$me] ?? [], true)) {
                $r['duel']['ans'][$side] = ['c' => $c, 't' => min($now, $r['duelEnd'])];
                $r['v']++; $dirty = true;
            }
            if (tick($r)) $dirty = true;
            return [view($r, $me), $dirty];
        }));
    }

    case 'fifty': {   // comodín 50-50: una vez por partida, borra 2 opciones incorrectas
        out(with_room($code, function (array &$r) use ($token) {
            $me = me_idx($r, $token);
            if ($me < 0) fail('Ya no estás en esta sala', 200, ['gone' => true]);
            tick($r);
            $p = &$r['players'][$me];
            if (!empty($p['fifty'])) fail('Ya usaste el 50-50 en esta partida');
            if ($r['phase'] === 'question') {
                if (isset($r['answers'][$me])) fail('Ya respondiste esta pregunta');
            } elseif ($r['phase'] === 'duel') {
                $side = duel_side($r, $me);
                if (!$side) fail('Solo los duelistas responden el duelo');
                if (isset($r['duel']['ans'][$side])) fail('Ya respondiste el duelo');
            } else fail('El 50-50 se usa mientras hay una pregunta en pantalla');
            $q = cur_q($r);
            $wrong = array_values(array_diff([0, 1, 2, 3], [(int)$q['a']]));
            shuffle($wrong);
            $r['hide'][$me] = array_slice($wrong, 0, 2);
            $p['fifty'] = true;
            unset($p);
            $r['v']++;
            return [view($r, $me), true];
        }));
    }

    case 'duel': {   // comodín duelo: una vez por partida, se juega después de la ronda actual
        $target = (int)($in['target'] ?? -1);
        out(with_room($code, function (array &$r) use ($token, $target) {
            $me = me_idx($r, $token);
            if ($me < 0) fail('Ya no estás en esta sala', 200, ['gone' => true]);
            tick($r);
            if (!in_array($r['phase'], ['spin', 'question', 'reveal', 'duelintro', 'duel', 'duelreveal'], true)) fail('El duelo se usa durante la partida');
            if (!empty($r['players'][$me]['duel'])) fail('Ya usaste tu duelo en esta partida');
            if ($target === $me || !isset($r['players'][$target])) fail('Elegí a otro jugador para retar');
            $r['players'][$me]['duel'] = true;
            $r['duels'][] = ['a' => $me, 'b' => $target];
            $r['v']++;
            return [view($r, $me), true];
        }));
    }

    case 'rematch': {
        out(with_room($code, function (array &$r) use ($token) {
            $me = me_idx($r, $token);
            if ($me < 0 || !$r['players'][$me]['host']) fail('Solo el anfitrión puede reiniciar');
            $r['phase'] = 'lobby'; $r['qs'] = []; $r['qi'] = 0; $r['answers'] = []; $r['gains'] = [];
            reset_scores($r);
            $r['v']++;
            return [view($r, $me), true];
        }));
    }

    case 'leave': {
        out(with_room($code, function (array &$r) use ($token) {
            $me = me_idx($r, $token);
            if ($me < 0) return [['ok' => true], false];
            if ($r['phase'] === 'lobby') {
                if ($r['players'][$me]['host']) { $r['phase'] = 'closed'; }
                else { $r['players'][$me]['joined'] = false; $r['players'][$me]['token'] = ''; }
                $r['v']++;
                return [['ok' => true], true];
            }
            return [['ok' => true], false];
        }));
    }

    default:
        fail('Acción desconocida', 400);
}
