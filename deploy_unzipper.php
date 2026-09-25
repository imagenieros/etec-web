<?php
/*
 * Unzipper de UN SOLO USO. No se deploya como parte del sitio: upload.py lo
 * genera en cada deploy con un nombre y un token aleatorios, lo sube junto al
 * zip, lo llama por POST y este archivo se borra solo (con el zip) al terminar.
 */
const TOKEN_HASH = '__TOKEN_HASH__';
const ZIP_NAME   = '__ZIP_NAME__';

header('Content-Type: text/plain; charset=utf-8');
header('Cache-Control: no-store');

function finish($code, $msg) {
    // Pase lo que pase, este script y el zip no quedan en el server.
    @unlink(__DIR__ . '/' . ZIP_NAME);
    @unlink(__FILE__);
    http_response_code($code);
    exit($msg);
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST'
    || !hash_equals(TOKEN_HASH, hash('sha256', (string)($_POST['token'] ?? '')))) {
    // Sin borrar nada: una visita ajena no debe poder cortar un deploy en curso.
    http_response_code(403);
    exit('Forbidden');
}

if (!class_exists('ZipArchive')) {
    finish(500, 'ERROR: PHP sin soporte ZipArchive');
}

$zip = new ZipArchive;
if ($zip->open(__DIR__ . '/' . ZIP_NAME) !== true) {
    finish(500, 'ERROR: no se pudo abrir el zip');
}

// Rechaza rutas absolutas o que intenten salir de la carpeta (zip slip).
for ($i = 0; $i < $zip->numFiles; $i++) {
    $name = $zip->getNameIndex($i);
    if ($name === false || $name[0] === '/' || $name[0] === '\\'
        || preg_match('#(^|[/\\\\])\.\.([/\\\\]|$)#', $name) || strpos($name, ':') !== false) {
        $zip->close();
        finish(400, 'ERROR: ruta invalida en el zip: ' . $name);
    }
}

$ok = $zip->extractTo(__DIR__);
$count = $zip->numFiles;
$zip->close();

if (!$ok) {
    finish(500, 'ERROR: fallo la extraccion (permisos de escritura?)');
}
finish(200, "OK: $count archivos extraidos");
