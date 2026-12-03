<?php
// ─────────────────────────────────────────────────────────────────
// WebTick shared library: field registry, ticket types, token
// substitution and command building. Install-wide settings come from
// webtick.ini via lib/config.php.
// Used by index.php, print.php and asset.php.
// ─────────────────────────────────────────────────────────────────

require_once __DIR__ . '/config.php';

const PIXWIDTH_LABELS = [
    384 => '384 px (58 mm generic)',
    576 => '576 px (CT-S310 / 80 mm)',
    832 => '832 px (4-inch)',
];

const MODES = ['editable', 'locked', 'hidden'];

const ALLOWED_IMAGE_EXT = ['png', 'jpg', 'jpeg', 'gif', 'bmp', 'webp'];

// Text fields that get %DATE% / %TIME% / %TIMESTAMP% / %UTCTIMESTAMP% substitution
const TOKEN_FIELDS = ['header', 'title', 'body', 'trailer', 'qrdata'];

class ConfigError extends Exception {}

// ── Global config (webtick.ini) ──────────────────────────────────

function wt_config(): array {
    static $cfg = null;
    if ($cfg !== null) return $cfg;
    $c = webtick_load_config();
    $tz = $c['tokens']['timezone'];
    if ($tz !== '') {
        if (!@date_default_timezone_set($tz)) {
            throw new ConfigError("Invalid [tokens] timezone '$tz' in webtick.ini");
        }
    } else {
        // Use the system timezone (PHP itself usually defaults to UTC)
        $tz = trim((string)@file_get_contents('/etc/timezone'));
        if ($tz === '' && is_link('/etc/localtime')) {
            $tz = preg_replace('#^.*/zoneinfo/#', '', (string)readlink('/etc/localtime'));
        }
        if ($tz !== '') @date_default_timezone_set($tz);
    }
    return $cfg = $c;
}

// Directory holding types/<id>.json and assets ([types] config_dir)
function config_dir(): string {
    return rtrim(wt_config()['types']['config_dir'], '/');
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

// ── Fonts ([fonts] in webtick.ini; '' = native ESC/POS) ──────────

function font_map(): array {
    return ['' => ''] + wt_config()['fonts'];
}

function font_labels(): array {
    $labels = ['' => '— Native ESC/POS —'];
    foreach (wt_config()['fonts'] as $k => $path) {
        $labels[$k] = ucwords(str_replace('-', ' ', $k));
    }
    return $labels;
}

// ── Field registry ───────────────────────────────────────────────
// Keys are the form/POST names. Defaults, limits and choices come from
// webtick.ini where it has a setting for them.
// kind: text | textarea | range | font | select | check | dest | file | files

function fields(): array {
    static $f = null;
    if ($f !== null) return $f;
    $c  = wt_config();
    $fs = $c['font_sizes'];
    $pr = $c['printer'];

    $font_default = function (string $k) use ($c): string {
        $v = (string)($c['font_defaults'][$k] ?? '');
        return array_key_exists($v, font_map()) ? $v : '';
    };
    $size = function (string $k) use ($fs): array {
        $min = (int)$fs[$k]['min'];
        $max = max($min, (int)$fs[$k]['max']);
        return ['kind' => 'range', 'min' => $min, 'max' => $max,
                'default' => max($min, min($max, (int)$fs[$k]['default']))];
    };
    $widths = array_values(array_map('intval', (array)$pr['widths'])) ?: [576];
    $impls  = array_values(array_map('strval', (array)$pr['impls'])) ?: ['bitImageRaster'];
    $width_default = in_array((int)$pr['default_width'], $widths, true) ? (int)$pr['default_width'] : $widths[0];
    $impl_default  = in_array((string)$pr['default_impl'], $impls, true) ? (string)$pr['default_impl'] : $impls[0];

    return $f = [
        'header'          => ['kind' => 'text',     'default' => '',  'label' => 'Header', 'placeholder' => 'Optional — e.g. ACME CORP'],
        'hsize'           => $size('header'),
        'headerttf'       => ['kind' => 'font',     'default' => $font_default('header')],
        'title'           => ['kind' => 'text',     'default' => '',  'label' => 'Title', 'placeholder' => 'Ticket'],
        'tsize'           => $size('title'),
        'titlettf'        => ['kind' => 'font',     'default' => $font_default('title')],
        'body'            => ['kind' => 'textarea', 'default' => '',  'label' => 'Body', 'placeholder' => 'Body text (each line printed separately)…'],
        'size'            => $size('body'),
        'bodyttf'         => ['kind' => 'font',     'default' => $font_default('body')],
        'trailer'         => ['kind' => 'text',     'default' => '',  'label' => 'Trailer', 'placeholder' => 'Footer note'],
        'qrdata'          => ['kind' => 'text',     'default' => '',  'label' => 'QR Code Data', 'placeholder' => 'URL or text'],
        'qrsize'          => ['kind' => 'range',    'default' => 6,   'min' => 1,  'max' => 16],
        'logo'            => ['kind' => 'file',     'default' => '',  'label' => 'Logo Image'],
        'logosize'        => ['kind' => 'range',    'default' => 300, 'min' => 16, 'max' => max($widths)],
        'images'          => ['kind' => 'files',    'default' => [],  'label' => 'Images (--image)'],
        'imagesep'        => ['kind' => 'check',    'default' => false, 'label' => '--imagesep'],
        'imagename'       => ['kind' => 'check',    'default' => false, 'label' => '--imagename'],
        'center'          => ['kind' => 'check',    'default' => false, 'label' => 'Center-align text'],
        'new_text_render' => ['kind' => 'check',    'default' => (bool)$c['rendering']['new_text_render'], 'label' => 'Use new TTF renderer (Pillow textbbox)'],
        'dest'            => ['kind' => 'dest',     'default' => '',  'label' => 'Printer Destination'],
        'pixwidth'        => ['kind' => 'select',   'default' => $width_default, 'label' => 'Pixel Width', 'choices' => $widths],
        'impl'            => ['kind' => 'select',   'default' => $impl_default,  'label' => 'Graphics Impl', 'choices' => $impls],
        'landscape'       => ['kind' => 'check',    'default' => false, 'label' => 'Landscape / banner mode (alpha)'],
        'cut'             => ['kind' => 'check',    'default' => (bool)$pr['default_cut'],  'label' => 'Cut paper'],
        'beep'            => ['kind' => 'check',    'default' => (bool)$pr['default_beep'], 'label' => 'Beep'],
        'eject'           => ['kind' => 'range',    'default' => 3,   'min' => 0,  'max' => 20, 'label' => 'Eject Lines (paper advance after cut)'],
    ];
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

// [printer] default_queue if CUPS has it, else the first "citizen" queue,
// else the first queue. If lpstat lists nothing, default_queue as-is.
function default_printer(): string {
    $queue = (string)wt_config()['printer']['default_queue'];
    $printers = list_printers();
    if (!$printers) return valid_dest($queue) ? $queue : 'citizen-raw';
    if (in_array($queue, $printers, true)) return $queue;
    foreach ($printers as $p) {
        if (stripos($p, 'citizen') !== false) return $p;
    }
    return $printers[0];
}

function valid_dest(string $d): bool {
    return (bool)preg_match('/^[a-zA-Z0-9_\-.]+$/', $d);
}

// ── Value sanitizing ─────────────────────────────────────────────

// Normalize a scalar field value (from config or POST) to its canonical form.
// Returns null if the value is not acceptable.
function sanitize_value(string $key, $raw) {
    $f = fields()[$key];
    switch ($f['kind']) {
        case 'text':
            return is_scalar($raw) ? trim((string)$raw) : null;
        case 'textarea':
            return is_scalar($raw) ? str_replace("\r\n", "\n", (string)$raw) : null;
        case 'range':
            if (!is_numeric($raw)) return null;
            return max($f['min'], min($f['max'], (int)$raw));
        case 'font':
            return (is_string($raw) && array_key_exists($raw, font_map())) ? $raw : null;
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
    $want = wt_config()['types']['default_type'];
    $types = list_types();
    if ($want !== '' && isset($types[$want])) return $want;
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
        if (!isset(fields()[$k])) throw new ConfigError("$where: unknown field '$k'");
    }

    foreach (fields() as $key => $def) {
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

// %DATE% %TIME% %TIMESTAMP% %UTCTIMESTAMP% are replaced; %% gives a literal %.
function apply_tokens(string $s, ?int $now = null): string {
    $cfg = wt_config()['tokens'];
    $now = $now ?? time();
    return preg_replace_callback('/%(DATE|TIME|TIMESTAMP|UTCTIMESTAMP|)%/', function ($m) use ($cfg, $now) {
        switch ($m[1]) {
            case 'DATE':      return date($cfg['date_format'], $now);
            case 'TIME':      return date($cfg['time_format'], $now);
            case 'TIMESTAMP': return date($cfg['timestamp_format'], $now);
            case 'UTCTIMESTAMP': return gmdate($cfg['utc_timestamp_format'], $now);
            default:          return '%';
        }
    }, $s);
}

// ── Command building ─────────────────────────────────────────────

// $v: field key => final value (logo = path or '', images = list of paths)
function build_command(array $v): string {
    $tool  = wt_config()['tool'];
    $fonts = font_map();
    $bodyttf   = $fonts[$v['bodyttf']];
    $headerttf = $fonts[$v['headerttf']];
    $titlettf  = $fonts[$v['titlettf']];
    $title     = $v['title'] !== '' ? $v['title'] : 'Ticket';

    $cmd  = escapeshellarg($tool['python_bin']) . ' ' . escapeshellarg($tool['script_path']);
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
