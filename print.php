<?php
require __DIR__ . '/lib/webtick.php';

$config = webtick_load_config();
if ($config['auth']['enabled']) {
    require $config['auth']['simplewebauth_dir'] . '/auth.php';
}

header('Content-Type: application/json');

function fail(string $msg, int $code = 200): void {
    http_response_code($code);
    echo json_encode(['success' => false, 'error' => $msg]);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') fail('Method not allowed', 405);

// ── Load ticket type ─────────────────────────────────────────────
try {
    wt_config();
    $type = load_type((string)($_POST['type'] ?? ''));
} catch (ConfigError $e) {
    fail($e->getMessage());
}

// ── Resolve values: locked/hidden come from config, editable from POST ──
$v = [];
foreach (fields() as $key => $def) {
    $f = $type['fields'][$key];
    if ($def['kind'] === 'file' || $def['kind'] === 'files') continue;   // handled below
    if ($f['mode'] !== 'editable') {
        $v[$key] = $f['value'];
        continue;
    }
    if ($def['kind'] === 'check') {
        $v[$key] = !empty($_POST[$key]);
        continue;
    }
    if (!isset($_POST[$key])) {
        $v[$key] = $f['value'];
        continue;
    }
    $val = sanitize_value($key, $_POST[$key]);
    if ($val === null) {
        if ($key === 'dest') fail('Invalid printer destination name');
        $val = $def['default'];
    }
    $v[$key] = $val;
}

foreach (TOKEN_FIELDS as $key) $v[$key] = apply_tokens($v[$key]);

// ── Files: uploads for editable, config assets otherwise ─────────
// Uploads are saved under their original (sanitized) names inside a private
// per-request temp directory, so --imagename prints the name the user chose.
$tmp_files = [];
$tmp_dir   = '';

function upload_dir(): string {
    global $tmp_dir;
    if ($tmp_dir === '') {
        $d = sys_get_temp_dir() . '/webtick_' . bin2hex(random_bytes(8));
        if (!@mkdir($d, 0700)) return '';
        $tmp_dir = $d;
    }
    return $tmp_dir;
}

function save_upload(array $file): string {
    if ($file['error'] !== UPLOAD_ERR_OK || empty($file['tmp_name'])) return '';
    if (!getimagesize($file['tmp_name'])) return '';
    $ext = strtolower(pathinfo($file['name'], PATHINFO_EXTENSION));
    if (!in_array($ext, ALLOWED_IMAGE_EXT, true)) return '';
    $dir = upload_dir();
    if ($dir === '') return '';

    $stem = pathinfo(basename($file['name']), PATHINFO_FILENAME);
    $stem = substr(trim(preg_replace('/[^A-Za-z0-9._-]+/', '_', $stem), '._-'), 0, 100);
    if ($stem === '') $stem = 'image';
    $path = "$dir/$stem.$ext";
    for ($n = 2; file_exists($path); $n++) $path = "$dir/$stem-$n.$ext";   // same name twice

    return move_uploaded_file($file['tmp_name'], $path) ? $path : '';
}

function cleanup_uploads(): void {
    global $tmp_files, $tmp_dir;
    foreach ($tmp_files as $f) @unlink($f);
    if ($tmp_dir !== '') @rmdir($tmp_dir);
}

if ($type['fields']['logo']['mode'] === 'editable') {
    $v['logo'] = '';
    if (!empty($_FILES['logo']['tmp_name'])) {
        $v['logo'] = save_upload($_FILES['logo']);
        if ($v['logo'] !== '') $tmp_files[] = $v['logo'];
    }
} else {
    $v['logo'] = $type['fields']['logo']['value'];    // config asset; never deleted
}

if ($type['fields']['images']['mode'] === 'editable') {
    $v['images'] = [];
    if (!empty($_FILES['images']['tmp_name']) && is_array($_FILES['images']['tmp_name'])) {
        foreach ($_FILES['images']['tmp_name'] as $i => $tmp_name) {
            $p = save_upload([
                'name'     => $_FILES['images']['name'][$i],
                'tmp_name' => $tmp_name,
                'error'    => $_FILES['images']['error'][$i],
            ]);
            if ($p !== '') { $v['images'][] = $p; $tmp_files[] = $p; }
        }
    }
} else {
    $v['images'] = $type['fields']['images']['value'];
}

// ── Execute ──────────────────────────────────────────────────────
$cmd = build_command($v);

$descriptorspec = [
    0 => ['pipe', 'r'],  // stdin  → body text
    1 => ['pipe', 'w'],  // stdout
    2 => ['pipe', 'w'],  // stderr
];

$process = proc_open($cmd, $descriptorspec, $pipes);

if (!is_resource($process)) {
    cleanup_uploads();
    fail('Failed to start print process');
}

fwrite($pipes[0], $v['body']);
fclose($pipes[0]);

$stdout = stream_get_contents($pipes[1]);
$stderr = stream_get_contents($pipes[2]);
fclose($pipes[1]);
fclose($pipes[2]);

$exit_code = proc_close($process);

cleanup_uploads();

// ── Respond ──────────────────────────────────────────────────────
$resp = [
    'success'   => $exit_code === 0,
    'exit_code' => $exit_code,
    'stdout'    => $stdout,
    'stderr'    => $stderr,
];

if ($exit_code !== 0) {
    $resp['error'] = trim($stderr ?: $stdout ?: 'Process exited with code ' . $exit_code);
}

echo json_encode($resp);
