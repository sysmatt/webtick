<?php
// Serves a logo/image that a ticket type's config names, for the live preview.
// Only files referenced by a locked/hidden logo or images field are served.
require __DIR__ . '/lib/webtick.php';

$config = webtick_load_config();
if ($config['auth']['enabled']) {
    require $config['auth']['simplewebauth_dir'] . '/auth.php';
}

try {
    wt_config();
    $type = load_type((string)($_GET['type'] ?? ''));
} catch (ConfigError $e) {
    http_response_code(404);
    exit;
}

$field = $_GET['field'] ?? '';
$asset = null;
if ($field === 'logo') {
    $asset = $type['assets']['logo'];
} elseif ($field === 'images') {
    $asset = $type['assets']['images'][(int)($_GET['i'] ?? -1)] ?? null;
}
if (!$asset) {
    http_response_code(404);
    exit;
}

$info = @getimagesize($asset['path']);
header('Content-Type: ' . ($info['mime'] ?? 'application/octet-stream'));
header('Content-Length: ' . filesize($asset['path']));
header('Cache-Control: private, max-age=300');
readfile($asset['path']);
