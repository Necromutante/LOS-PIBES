<?php
// Un solo servidor para los tres juegos: / (menú), /trivia/, /impostores/ y /musica/
$p = rawurldecode(parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH));
// No exponer las salas guardadas
if (preg_match('#/(salas|rooms|data|preguntas|php|cache)(/|$)#i', $p) || preg_match('#/jugadores\.json$#i', $p)) { http_response_code(404); echo 'No encontrado'; return true; }
// /trivia -> /trivia/
if (preg_match('#^/(trivia|impostores|musica)$#', $p)) { header('Location: ' . $p . '/'); return true; }
// Si algún juego llama a /api.php con ruta absoluta, se lo manda al juego correcto según de dónde viene
if ($p === '/api.php' || $p === '/api') {
    $ref = $_SERVER['HTTP_REFERER'] ?? '';
    $dest = (strpos($ref, '/impostores') !== false) ? 'impostores' : ((strpos($ref, '/musica') !== false) ? 'musica' : 'trivia');
    chdir(__DIR__ . "/$dest");
    require __DIR__ . "/$dest/api.php";
    return true;
}
// Páginas y scripts sin caché: así los celulares siempre ven la última versión
$f = __DIR__ . $p;
if (substr($p, -1) === '/') $f .= 'index.html';
if (strpos($p, '..') === false && preg_match('#\.(html|js)$#', $f) && is_file($f)) {
    header('Cache-Control: no-store');
    header('Content-Type: ' . (substr($f, -3) === '.js' ? 'application/javascript' : 'text/html') . '; charset=utf-8');
    readfile($f);
    return true;
}
return false;
