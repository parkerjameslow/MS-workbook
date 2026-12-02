<?php
// TEMP standalone upload probe (no auth, saves nothing). Reports what PHP
// received so we can tell whether an upstream limit rejects a big body and
// whether a per-dir .htaccess LimitRequestBody raises it. Delete after use.
header('Content-Type: application/json');
$f = $_FILES['file'] ?? null;
echo json_encode([
    'reached_php'         => true,
    'content_length'      => (int)($_SERVER['CONTENT_LENGTH'] ?? 0),
    'post_max_size'       => ini_get('post_max_size'),
    'upload_max_filesize' => ini_get('upload_max_filesize'),
    'has_file'            => $f !== null,
    'file_size'           => $f['size'] ?? null,
    'file_error'          => $f['error'] ?? null,
]);
