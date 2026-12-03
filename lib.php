<?php
// ─────────────────────────────────────────────────────────────────
// WebTick shared library: global config, field registry, ticket
// types, token substitution and command building.
// Used by index.php, print.php and asset.php.
// ─────────────────────────────────────────────────────────────────

// Whitelisted TTF font paths — no arbitrary user-supplied paths
const FONT_MAP = [
    ''                      => '',
    'liberation-sans'       => '/usr/share/fonts/truetype/liberation/LiberationSans-Regular.ttf',
    'liberation-sans-bold'  => '/usr/share/fonts/truetype/liberation/LiberationSans-Bold.ttf',
    'liberation-sans-italic'=> '/usr/share/fonts/truetype/liberation/LiberationSans-Italic.ttf',
    'liberation-mono'       => '/usr/share/fonts/truetype/liberation/LiberationMono-Regular.ttf',
    'liberation-mono-bold'  => '/usr/share/fonts/truetype/liberation/LiberationMono-Bold.ttf',
    'liberation-serif'      => '/usr/share/fonts/truetype/liberation/LiberationSerif-Regular.ttf',
    'liberation-serif-bold' => '/usr/share/fonts/truetype/liberation/LiberationSerif-Bold.ttf',
    'ubuntu'                => '/usr/share/fonts/truetype/ubuntu/Ubuntu-R.ttf',
    'ubuntu-bold'           => '/usr/share/fonts/truetype/ubuntu/Ubuntu-B.ttf',
    'ubuntu-mono'           => '/usr/share/fonts/truetype/ubuntu/UbuntuMono-R.ttf',
];

const FONT_LABELS = [
    ''                      => '— Native ESC/POS —',
    'liberation-sans'       => 'Liberation Sans',
    'liberation-sans-bold'  => 'Liberation Sans Bold',
    'liberation-sans-italic'=> 'Liberation Sans Italic',
    'liberation-mono'       => 'Liberation Mono',
    'liberation-mono-bold'  => 'Liberation Mono Bold',
    'liberation-serif'      => 'Liberation Serif',
    'liberation-serif-bold' => 'Liberation Serif Bold',
    'ubuntu'                => 'Ubuntu',
    'ubuntu-bold'           => 'Ubuntu Bold',
    'ubuntu-mono'           => 'Ubuntu Mono',
];

const PIXWIDTH_LABELS = [
    576 => '576 px (CT-S310 / 80 mm)',
    384 => '384 px (58 mm generic)',
    832 => '832 px (4-inch)',
];

const ALLOWED_IMPLS = ['bitImageRaster', 'graphics', 'bitImageColumn'];

const MODES = ['editable', 'locked', 'hidden'];

const ALLOWED_IMAGE_EXT = ['png', 'jpg', 'jpeg', 'gif', 'bmp', 'webp'];

// Field registry. Keys are the form/POST names.
// kind: text | textarea | range | font | select | check | dest | file | files
const FIELDS = [
    'header'          => ['kind' => 'text',     'default' => '',  'label' => 'Header', 'placeholder' => 'Optional — e.g. ACME CORP'],
    'hsize'           => ['kind' => 'range',    'default' => 4,   'min' => 1,  'max' => 60],
    'headerttf'       => ['kind' => 'font',     'default' => ''],
    'title'           => ['kind' => 'text',     'default' => '',  'label' => 'Title', 'placeholder' => 'Ticket'],
    'tsize'           => ['kind' => 'range',    'default' => 2,   'min' => 1,  'max' => 60],
    'titlettf'        => ['kind' => 'font',     'default' => ''],
    'body'            => ['kind' => 'textarea', 'default' => '',  'label' => 'Body', 'placeholder' => 'Body text (each line printed separately)…'],
    'size'            => ['kind' => 'range',    'default' => 1,   'min' => 1,  'max' => 60],
    'bodyttf'         => ['kind' => 'font',     'default' => ''],
    'trailer'         => ['kind' => 'text',     'default' => '',  'label' => 'Trailer', 'placeholder' => 'Footer note'],
    'qrdata'          => ['kind' => 'text',     'default' => '',  'label' => 'QR Code Data', 'placeholder' => 'URL or text'],
    'qrsize'          => ['kind' => 'range',    'default' => 6,   'min' => 1,  'max' => 16],
    'logo'            => ['kind' => 'file',     'default' => '',  'label' => 'Logo Image'],
    'logosize'        => ['kind' => 'range',    'default' => 300, 'min' => 16, 'max' => 832],
    'images'          => ['kind' => 'files',    'default' => [],  'label' => 'Images (--image)'],
    'imagesep'        => ['kind' => 'check',    'default' => false, 'label' => '--imagesep'],
    'imagename'       => ['kind' => 'check',    'default' => false, 'label' => '--imagename'],
    'center'          => ['kind' => 'check',    'default' => false, 'label' => 'Center-align text'],
    'new_text_render' => ['kind' => 'check',    'default' => false, 'label' => 'Use new TTF renderer (Pillow textbbox)'],
    'dest'            => ['kind' => 'dest',     'default' => '',  'label' => 'Printer Destination'],
    'pixwidth'        => ['kind' => 'select',   'default' => 576, 'label' => 'Pixel Width', 'choices' => [576, 384, 832]],
    'impl'            => ['kind' => 'select',   'default' => 'bitImageRaster', 'label' => 'Graphics Impl', 'choices' => ALLOWED_IMPLS],
    'landscape'       => ['kind' => 'check',    'default' => false, 'label' => 'Landscape / banner mode (alpha)'],
    'cut'             => ['kind' => 'check',    'default' => true,  'label' => 'Cut paper'],
    'beep'            => ['kind' => 'check',    'default' => false, 'label' => 'Beep'],
    'eject'           => ['kind' => 'range',    'default' => 3,   'min' => 0,  'max' => 20, 'label' => 'Eject Lines (paper advance after cut)'],
];

// Text fields that get %DATE% / %TIME% / %TIMESTAMP% substitution
const TOKEN_FIELDS = ['header', 'title', 'body', 'trailer', 'qrdata'];

class ConfigError extends Exception {}

// ── Global config ────────────────────────────────────────────────

function config_dir(): string {
    static $dir = null;
    if ($dir !== null) return $dir;
    $env = getenv('WEBTICK_CONFIG');
    if ($env !== false && $env !== '') {
        $dir = rtrim($env, '/');
    } elseif (is_dir('/etc/webtick')) {
        $dir = '/etc/webtick';
    } else {
        $dir = __DIR__ . '/config';
    }
    return $dir;
}

function read_json_file(string $path): array {
    $raw = @file_get_contents($path);
    if ($raw === false) throw new ConfigError("Cannot read $path");
    $data = json_decode($raw, true);
    if (!is_array($data)) {
        throw new ConfigError("Invalid JSON in $path: " . json_last_error_msg());
    }
    return $data;
}

function global_config(): array {
    static $cfg = null;
    if ($cfg !== null) return $cfg;
    $cfg = [
        'tool_python'      => '/usr/bin/python3',
        'tool_script'      => '/opt/sage/local/platform/scripts/sysmatt.escpos.ticket.print',
        'default_type'     => '',
        'default_printer'  => '',
        'timezone'         => '',
        'date_format'      => 'Y-m-d',
        'time_format'      => 'H:i:s',
        'timestamp_format' => 'Y-m-d H:i:s',
    ];
    $path = config_dir() . '/webtick.json';
    if (is_file($path)) {
        foreach (read_json_file($path) as $k => $v) {
            if (!array_key_exists($k, $cfg)) throw new ConfigError("Unknown key '$k' in $path");
            if (!is_string($v)) throw new ConfigError("Key '$k' in $path must be a string");
            $cfg[$k] = $v;
        }
    }
    if ($cfg['timezone'] !== '') {
        if (!@date_default_timezone_set($cfg['timezone'])) {
            throw new ConfigError("Invalid timezone '{$cfg['timezone']}' in $path");
        }
    } else {
        // Use the system timezone (PHP itself usually defaults to UTC)
        $tz = trim((string)@file_get_contents('/etc/timezone'));
        if ($tz === '' && is_link('/etc/localtime')) {
            $tz = preg_replace('#^.*/zoneinfo/#', '', (string)readlink('/etc/localtime'));
        }
        if ($tz !== '') @date_default_timezone_set($tz);
    }
    return $cfg;
}

// ── Printers ─────────────────────────────────────────────────────

function list_printers(): array {
    static $printers = null;
    if ($printers !== null) return $printers;
    $printers = [];
    exec('lpstat -a 2>/dev/null', $lp_out);
    foreach ($lp_out as $line) {
        if (preg_match('/^(\S+)\s+accepting/', $line, $m)) $printers[] = $m[1];
    }
    return $printers;
}

function default_printer(): string {
    $cfg = global_config();
    if ($cfg['default_printer'] !== '') return $cfg['default_printer'];
    $printers = list_printers();
    foreach ($printers as $p) {
        if (stripos($p, 'citizen') !== false) return $p;
    }
    return $printers[0] ?? 'citizen-raw';
}

function valid_dest(string $d): bool {
    return (bool)preg_match('/^[a-zA-Z0-9_\-.]+$/', $d);
}

// ── Value sanitizing ─────────────────────────────────────────────

// Normalize a scalar field value (from config or POST) to its canonical form.
// Returns null if the value is not acceptable.
function sanitize_value(string $key, $raw) {
    $f = FIELDS[$key];
    switch ($f['kind']) {
        case 'text':
            return is_scalar($raw) ? trim((string)$raw) : null;
        case 'textarea':
            return is_scalar($raw) ? str_replace("\r\n", "\n", (string)$raw) : null;
        case 'range':
            if (!is_numeric($raw)) return null;
            return max($f['min'], min($f['max'], (int)$raw));
        case 'font':
            return (is_string($raw) && array_key_exists($raw, FONT_MAP)) ? $raw : null;
        case 'select':
            foreach ($f['choices'] as $c) {
                if ((string)$c === (string)$raw) return $c;
            }
            return null;
        case 'check':
            if (is_bool($raw)) return $raw;
            return in_array($raw, [1, '1', 'true', 'on', 'yes'], true);
        case 'dest':
            return (is_string($raw) && valid_dest($raw)) ? $raw : null;
    }
    return null;
}

// Resolve a config-supplied asset path (absolute, or relative to the config dir).
function resolve_asset(string $path, string $where): array {
    $full = ($path !== '' && $path[0] === '/') ? $path : config_dir() . '/' . $path;
    $real = realpath($full);
    if ($real === false || !is_file($real)) {
        throw new ConfigError("$where: asset not found: $path");
    }
    $ext = strtolower(pathinfo($real, PATHINFO_EXTENSION));
    if (!in_array($ext, ALLOWED_IMAGE_EXT, true) || !@getimagesize($real)) {
        throw new ConfigError("$where: asset is not a supported image: $path");
    }
    return ['path' => $real, 'name' => basename($real)];
}

// ── Ticket types ─────────────────────────────────────────────────

function valid_type_id(string $id): bool {
    return (bool)preg_match('/^[a-z0-9_-]+$/', $id);
}

// Returns [id => label] for every type, sorted by label.
function list_types(): array {
    $types = [];
    foreach (glob(config_dir() . '/types/*.json') ?: [] as $file) {
        $id = basename($file, '.json');
        if (!valid_type_id($id)) continue;
        try {
            $data = read_json_file($file);
            $types[$id] = is_string($data['label'] ?? null) ? $data['label'] : $id;
        } catch (ConfigError $e) {
            $types[$id] = "$id (invalid)";
        }
    }
    if (!$types) $types['custom'] = 'Custom';   // built-in fallback
    asort($types, SORT_NATURAL | SORT_FLAG_CASE);
    return $types;
}

function default_type_id(): string {
    $cfg = global_config();
    $types = list_types();
    if ($cfg['default_type'] !== '' && isset($types[$cfg['default_type']])) return $cfg['default_type'];
    if (isset($types['custom'])) return 'custom';
    return array_key_first($types);
}

// Load a ticket type and merge it over the field registry.
// Result: ['id','label','ui'=>['output_log'=>bool],
//          'fields'=>[key=>['mode','value','label','placeholder']],
//          'assets'=>['logo'=>?{path,name}, 'images'=>[{path,name},...]]]
function load_type(string $id): array {
    if (!valid_type_id($id)) throw new ConfigError("Invalid ticket type name");
    $file = config_dir() . "/types/$id.json";
    if (is_file($file)) {
        $data = read_json_file($file);
    } elseif ($id === 'custom' && !glob(config_dir() . '/types/*.json')) {
        $data = ['label' => 'Custom'];          // built-in fallback
    } else {
        throw new ConfigError("Unknown ticket type '$id'");
    }

    $where = "Ticket type '$id'";
    foreach (array_keys($data) as $k) {
        if (!in_array($k, ['label', 'ui', 'fields'], true)) throw new ConfigError("$where: unknown key '$k'");
    }

    $type = [
        'id'     => $id,
        'label'  => is_string($data['label'] ?? null) ? $data['label'] : $id,
        'ui'     => ['output_log' => true],
        'fields' => [],
        'assets' => ['logo' => null, 'images' => []],
    ];

    foreach (($data['ui'] ?? []) as $k => $v) {
        if (!array_key_exists($k, $type['ui'])) throw new ConfigError("$where: unknown ui option '$k'");
        if (!is_bool($v)) throw new ConfigError("$where: ui option '$k' must be true or false");
        $type['ui'][$k] = $v;
    }

    $cfg_fields = $data['fields'] ?? [];
    if (!is_array($cfg_fields)) throw new ConfigError("$where: 'fields' must be an object");
    foreach (array_keys($cfg_fields) as $k) {
        if (!isset(FIELDS[$k])) throw new ConfigError("$where: unknown field '$k'");
    }

    foreach (FIELDS as $key => $def) {
        $c = $cfg_fields[$key] ?? [];
        if (!is_array($c)) throw new ConfigError("$where: field '$key' must be an object");
        foreach (array_keys($c) as $ck) {
            if (!in_array($ck, ['mode', 'value', 'label', 'placeholder'], true)) {
                throw new ConfigError("$where: field '$key' has unknown setting '$ck'");
            }
        }
        $mode = $c['mode'] ?? 'editable';
        if (!in_array($mode, MODES, true)) throw new ConfigError("$where: field '$key' has invalid mode '$mode'");

        $fw = "$where, field '$key'";
        $value = $def['default'];
        if ($def['kind'] === 'file') {
            $value = '';
            if (array_key_exists('value', $c)) {
                if (!is_string($c['value'])) throw new ConfigError("$fw: value must be a file path");
                if ($mode !== 'editable' && $c['value'] !== '') {
                    $type['assets']['logo'] = resolve_asset($c['value'], $fw);
                    $value = $type['assets']['logo']['path'];
                }
            }
        } elseif ($def['kind'] === 'files') {
            $value = [];
            if (array_key_exists('value', $c)) {
                if (!is_array($c['value'])) throw new ConfigError("$fw: value must be a list of file paths");
                if ($mode !== 'editable') {
                    foreach ($c['value'] as $p) {
                        if (!is_string($p)) throw new ConfigError("$fw: value must be a list of file paths");
                        $a = resolve_asset($p, $fw);
                        $type['assets']['images'][] = $a;
                        $value[] = $a['path'];
                    }
                }
            }
        } elseif (array_key_exists('value', $c)) {
            $value = sanitize_value($key, $c['value']);
            if ($value === null) throw new ConfigError("$fw: invalid value " . json_encode($c['value']));
        }
        if ($key === 'dest' && $value === '') $value = default_printer();

        $type['fields'][$key] = [
            'mode'        => $mode,
            'value'       => $value,
            'label'       => is_string($c['label'] ?? null) ? $c['label'] : ($def['label'] ?? $key),
            'placeholder' => is_string($c['placeholder'] ?? null) ? $c['placeholder'] : ($def['placeholder'] ?? ''),
        ];
    }
    return $type;
}

// ── Tokens ───────────────────────────────────────────────────────

// %DATE% %TIME% %TIMESTAMP% are replaced; %% gives a literal %.
function apply_tokens(string $s, ?int $now = null): string {
    $cfg = global_config();
    $now = $now ?? time();
    return preg_replace_callback('/%(DATE|TIME|TIMESTAMP|)%/', function ($m) use ($cfg, $now) {
        switch ($m[1]) {
            case 'DATE':      return date($cfg['date_format'], $now);
            case 'TIME':      return date($cfg['time_format'], $now);
            case 'TIMESTAMP': return date($cfg['timestamp_format'], $now);
            default:          return '%';
        }
    }, $s);
}

// ── Command building ─────────────────────────────────────────────

// $v: field key => final value (logo = path or '', images = list of paths)
function build_command(array $v): string {
    $cfg = global_config();
    $bodyttf   = FONT_MAP[$v['bodyttf']];
    $headerttf = FONT_MAP[$v['headerttf']];
    $titlettf  = FONT_MAP[$v['titlettf']];
    $title     = $v['title'] !== '' ? $v['title'] : 'Ticket';

    $cmd  = escapeshellarg($cfg['tool_python']) . ' ' . escapeshellarg($cfg['tool_script']);
    $cmd .= ' -d ' . escapeshellarg($v['dest']);
    if ($bodyttf   !== '') $cmd .= ' -S '      . (int)$v['size'];
    if ($titlettf  !== '') $cmd .= ' -T '      . (int)$v['tsize'];
    if ($headerttf !== '') $cmd .= ' --hsize ' . (int)$v['hsize'];
    $cmd .= ' -e ' . (int)$v['eject'];
    $cmd .= ' -P ' . (int)$v['pixwidth'];
    $cmd .= ' --impl ' . escapeshellarg($v['impl']);

    if ($v['header']  !== '') $cmd .= ' --header '  . escapeshellarg($v['header']);
    if ($v['trailer'] !== '') $cmd .= ' --trailer ' . escapeshellarg($v['trailer']);
    if ($v['qrdata']  !== '') $cmd .= ' --qrdata '  . escapeshellarg($v['qrdata']) . ' --qrsize ' . (int)$v['qrsize'];

    if ($v['logo'] !== '') $cmd .= ' --logo ' . escapeshellarg($v['logo']) . ' --logomax ' . (int)$v['logosize'];
    foreach ($v['images'] as $p) $cmd .= ' --image ' . escapeshellarg($p);
    if ($v['imagesep'])  $cmd .= ' --imagesep';
    if ($v['imagename']) $cmd .= ' --imagename';

    if ($bodyttf   !== '') $cmd .= ' --bodyttf '   . escapeshellarg($bodyttf);
    if ($headerttf !== '') $cmd .= ' --headerttf ' . escapeshellarg($headerttf);
    if ($titlettf  !== '') $cmd .= ' --titlettf '  . escapeshellarg($titlettf);

    if ($v['cut'])             $cmd .= ' --cut';
    if ($v['beep'])            $cmd .= ' --beep';
    if ($v['center'])          $cmd .= ' -C';
    if ($v['landscape'])       $cmd .= ' --landscape';
    if ($v['new_text_render']) $cmd .= ' --new-text-render';

    $cmd .= ' ' . escapeshellarg($title);
    return $cmd;
}
