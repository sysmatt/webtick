<?php
require __DIR__ . '/lib/webtick.php';

$config = webtick_load_config();
if ($config['auth']['enabled']) {
    require $config['auth']['simplewebauth_dir'] . '/auth.php';

    // Derive a root-relative logout URL from the filesystem path the same
    // way auth.php derives the login redirect, since simplewebauth_dir is a
    // filesystem path and may not match the site's URL structure.
    $docRoot = rtrim($_SERVER['DOCUMENT_ROOT'] ?? '', '/');
    $authDirReal = realpath($config['auth']['simplewebauth_dir']);
    $logout_url = ($authDirReal && $docRoot && str_starts_with($authDirReal, $docRoot))
        ? str_replace($docRoot, '', $authDirReal) . '/logout.php'
        : rtrim($config['auth']['simplewebauth_dir'], '/') . '/logout.php';
}

function h($s): string { return htmlspecialchars((string)$s, ENT_QUOTES); }

// ── Resolve ticket type ──────────────────────────────────────────
// ?type=x   → pinned: only this type, no selector
// ?select=x → selector shown, x pre-selected
// neither   → selector shown, default type
$pinned = isset($_GET['type']);
try {
    wt_config();
    $type_id = $pinned ? (string)$_GET['type'] : (string)($_GET['select'] ?? default_type_id());
    $T = load_type($type_id);
    $type_list = $pinned ? [] : list_types();
} catch (ConfigError $e) {
    http_response_code(404);
    ?><!DOCTYPE html>
<html lang="en"><head><meta charset="UTF-8"><title>WebTick — Error</title>
<style>body{font-family:system-ui,sans-serif;background:#0d1117;color:#e6edf3;padding:40px}
.err{max-width:640px;margin:auto;background:#1c2128;border:1px solid #f85149;border-radius:8px;padding:20px 24px}
h1{font-size:18px;color:#f85149;margin:0 0 8px}a{color:#58a6ff}</style></head>
<body><div class="err"><h1>WebTick configuration error</h1><p><?= h($e->getMessage()) ?></p>
<?php if (!$pinned): ?><p><a href="?">Back to default ticket type</a></p><?php endif; ?></div></body></html>
<?php
    exit;
}

$F = $T['fields'];

// Field helpers
function mode(string $k): string { global $F; return $F[$k]['mode']; }
function shown(string ...$keys): bool {
    foreach ($keys as $k) if (mode($k) !== 'hidden') return true;
    return false;
}
function val(string $k) { global $F; return $F[$k]['value']; }
function lbl(string $k): string {
    global $F;
    return h($F[$k]['label']) . (mode($k) === 'locked' ? ' <span class="lock" title="Set by ticket type">🔒</span>' : '');
}
function ph(string $k): string { global $F; return h($F[$k]['placeholder']); }
// readonly for text inputs; disabled for everything else
function lock_attr(string $k, bool $text = false): string {
    if (mode($k) !== 'locked') return '';
    return $text ? ' readonly class="locked"' : ' disabled';
}
function checked(string $k): string { return val($k) ? ' checked' : ''; }
function sel($a, $b): string { return (string)$a === (string)$b ? ' selected' : ''; }

function range_input(string $k, string $ctrl_id = ''): void {
    if (mode($k) === 'hidden') return;
    $f = fields()[$k]; ?>
    <div class="size-control<?= mode($k) === 'locked' ? ' locked' : '' ?>"<?= $ctrl_id ? ' id="' . $ctrl_id . '"' : '' ?>>
      <?= mode($k) === 'locked' ? '<span class="lock" title="Set by ticket type">🔒</span>' : '' ?>
      <input type="range" id="<?= $k ?>" name="<?= $k ?>" min="<?= $f['min'] ?>" max="<?= $f['max'] ?>" value="<?= h(val($k)) ?>"<?= lock_attr($k) ?>>
      <span class="size-val" id="<?= $k ?>-val"><?= h(val($k)) ?></span>
    </div>
<?php }

function font_select(string $k): void {
    if (mode($k) === 'hidden') return; ?>
    <select id="<?= $k ?>" name="<?= $k ?>"<?= lock_attr($k) ?>>
      <?php foreach (font_labels() as $fk => $fl): ?>
      <option value="<?= h($fk) ?>"<?= sel($fk, val($k)) ?>><?= h($fl) ?></option>
      <?php endforeach; ?>
    </select>
<?php }

function toggle(string $k): void {
    if (mode($k) === 'hidden') return; ?>
    <div class="field">
      <label class="toggle-label<?= mode($k) === 'locked' ? ' locked' : '' ?>">
        <input type="checkbox" id="<?= $k ?>" name="<?= $k ?>"<?= checked($k) ?><?= lock_attr($k) ?>>
        <span class="toggle-switch"></span>
        <span class="toggle-text"><?= lbl($k) ?></span>
      </label>
    </div>
<?php }

// Text/textarea field with optional size slider + font select (header/title/body)
function text_block(string $k, string $sizeKey = '', string $ttfKey = ''): void {
    $keys = array_filter([$k, $sizeKey, $ttfKey]);
    if (!shown(...$keys)) return;
    $isArea = fields()[$k]['kind'] === 'textarea'; ?>
    <div class="field">
      <div class="field-label-row">
        <label for="<?= $k ?>"><?= lbl($k) ?></label>
        <?php if ($sizeKey) range_input($sizeKey, $sizeKey . '-ctrl'); ?>
      </div>
      <?php if ($sizeKey && $ttfKey && shown($sizeKey)): ?>
      <span class="native-hint" id="<?= $sizeKey ?>-hint">Size ignored with native ESC/POS font</span>
      <?php endif; ?>
      <?php if ($ttfKey) font_select($ttfKey); ?>
      <?php if (shown($k)): ?>
        <?php if ($isArea): ?>
      <textarea id="<?= $k ?>" name="<?= $k ?>" rows="5" placeholder="<?= ph($k) ?>"<?= lock_attr($k, true) ?>><?= h(val($k)) ?></textarea>
        <?php else: ?>
      <input type="text" id="<?= $k ?>" name="<?= $k ?>" placeholder="<?= ph($k) ?>" autocomplete="off" value="<?= h(val($k)) ?>"<?= lock_attr($k, true) ?>>
        <?php endif; ?>
      <?php endif; ?>
    </div>
<?php }

// Data handed to the page's JavaScript
$cfg = wt_config();
$js_assets = ['logo' => null, 'images' => []];
if ($T['assets']['logo']) {
    $js_assets['logo'] = [
        'path' => $T['assets']['logo']['path'],
        'name' => $T['assets']['logo']['name'],
        'url'  => 'asset.php?type=' . rawurlencode($T['id']) . '&field=logo',
    ];
}
foreach ($T['assets']['images'] as $i => $a) {
    $js_assets['images'][] = [
        'path' => $a['path'],
        'name' => $a['name'],
        'url'  => 'asset.php?type=' . rawurlencode($T['id']) . '&field=images&i=' . $i,
    ];
}
$js_fields = [];
foreach ($F as $k => $f) $js_fields[$k] = ['mode' => $f['mode'], 'value' => $f['value']];
$WEBTICK = [
    'type'    => $T['id'],
    'fields'  => $js_fields,
    'assets'  => $js_assets,
    'fonts'   => font_map(),
    'tool'    => $cfg['tool']['python_bin'] . ' ' . $cfg['tool']['script_path'],
    'formats' => [
        'DATE'      => $cfg['tokens']['date_format'],
        'TIME'      => $cfg['tokens']['time_format'],
        'TIMESTAMP' => $cfg['tokens']['timestamp_format'],
        'UTCTIMESTAMP' => $cfg['tokens']['utc_timestamp_format'],
    ],
];

$printers = list_printers();
if (!in_array(val('dest'), $printers, true)) array_unshift($printers, val('dest'));

$sec_content = shown('header','hsize','headerttf','title','tsize','titlettf','body','size','bodyttf',
                     'trailer','qrdata','qrsize','logo','logosize','images','imagesep','imagename');
$sec_typo    = shown('center', 'new_text_render');
$sec_hw      = shown('dest', 'pixwidth', 'impl', 'landscape');
$sec_finish  = shown('cut', 'beep', 'eject');
?><!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>WebTick — <?= h($T['label']) ?></title>
<style>
:root {
    --bg:        #0d1117;
    --surface:   #161b22;
    --card:      #1c2128;
    --border:    #30363d;
    --border-hi: #484f58;
    --accent:    #58a6ff;
    --accent-dim:#1f6feb33;
    --green:     #3fb950;
    --red:       #f85149;
    --amber:     #e3b341;
    --text:      #e6edf3;
    --muted:     #8b949e;
    --faint:     #30363d;
    --receipt-bg:#fefcf7;
    --receipt-text:#1a1a1a;
    --receipt-sep:#c8c0b0;
}

*, *::before, *::after { box-sizing: border-box; margin: 0; padding: 0; }

html, body {
    height: 100%;
    font-family: -apple-system, BlinkMacSystemFont, 'Segoe UI', system-ui, sans-serif;
    font-size: 14px;
    background: var(--bg);
    color: var(--text);
    line-height: 1.5;
}

/* ── Header ────────────────────────────────────────────────── */
.app-header {
    display: flex;
    align-items: center;
    justify-content: space-between;
    padding: 0 24px;
    height: 56px;
    background: var(--surface);
    border-bottom: 1px solid var(--border);
    position: sticky;
    top: 0;
    z-index: 100;
}

.brand {
    display: flex;
    align-items: center;
    gap: 10px;
}

.brand-icon {
    width: 32px;
    height: 32px;
    background: var(--accent);
    border-radius: 8px;
    display: flex;
    align-items: center;
    justify-content: center;
    font-size: 18px;
    line-height: 1;
}

.brand-name {
    font-size: 18px;
    font-weight: 700;
    letter-spacing: -0.3px;
    color: var(--text);
}

.brand-sub {
    font-size: 12px;
    color: var(--muted);
    margin-left: 4px;
}

.header-right {
    display: flex;
    align-items: center;
    gap: 12px;
}

.printer-pill {
    display: flex;
    align-items: center;
    gap: 6px;
    padding: 4px 10px;
    background: var(--card);
    border: 1px solid var(--border);
    border-radius: 20px;
    font-size: 12px;
    color: var(--muted);
}

.printer-dot {
    width: 7px;
    height: 7px;
    border-radius: 50%;
    background: var(--green);
    box-shadow: 0 0 6px var(--green);
}

.auth-pill {
    display: flex;
    align-items: center;
    gap: 8px;
    padding: 4px 10px;
    background: var(--card);
    border: 1px solid var(--border);
    border-radius: 20px;
    font-size: 12px;
    color: var(--muted);
}

.auth-pill a {
    color: var(--accent);
    text-decoration: none;
}

.auth-pill a:hover {
    text-decoration: underline;
}

/* ── Main Layout ────────────────────────────────────────────── */
.app-main {
    display: grid;
    grid-template-columns: 480px 1fr;
    height: calc(100vh - 56px);
    overflow: hidden;
}

/* ── Control Panel ──────────────────────────────────────────── */
.control-panel {
    background: var(--surface);
    border-right: 1px solid var(--border);
    overflow-y: auto;
    display: flex;
    flex-direction: column;
}

.control-panel::-webkit-scrollbar { width: 6px; }
.control-panel::-webkit-scrollbar-track { background: transparent; }
.control-panel::-webkit-scrollbar-thumb { background: var(--border-hi); border-radius: 3px; }

.form-body {
    flex: 1;
    padding: 20px;
    display: flex;
    flex-direction: column;
    gap: 6px;
}

/* ── Form Sections ──────────────────────────────────────────── */
.form-section {
    background: var(--card);
    border: 1px solid var(--border);
    border-radius: 10px;
    overflow: hidden;
}

.section-header {
    display: flex;
    align-items: center;
    justify-content: space-between;
    padding: 12px 16px;
    cursor: pointer;
    user-select: none;
    border-bottom: 1px solid transparent;
    transition: background 0.15s;
}

.section-header:hover {
    background: rgba(255,255,255,0.03);
}

.section-header.open {
    border-bottom-color: var(--border);
}

.section-title {
    display: flex;
    align-items: center;
    gap: 8px;
    font-weight: 600;
    font-size: 13px;
    color: var(--text);
}

.section-icon {
    font-size: 15px;
    opacity: 0.8;
}

.section-chevron {
    color: var(--muted);
    font-size: 11px;
    transition: transform 0.2s;
}

.section-header.open .section-chevron {
    transform: rotate(180deg);
}

.section-body {
    padding: 14px 16px;
    display: flex;
    flex-direction: column;
    gap: 12px;
}

/* ── Fields ─────────────────────────────────────────────────── */
.field { display: flex; flex-direction: column; gap: 5px; }

.field-label-row {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 8px;
}
.field-label-row label { margin: 0; }
.field-label-row .size-control { width: 120px; flex-shrink: 0; }

.field label {
    font-size: 12px;
    font-weight: 500;
    color: var(--muted);
    letter-spacing: 0.3px;
    text-transform: uppercase;
}

.field-row {
    display: grid;
    grid-template-columns: 1fr 1fr 1fr;
    gap: 10px;
}

.field-2col {
    display: grid;
    grid-template-columns: 1fr 1fr;
    gap: 10px;
}

input[type=text],
input[type=number],
textarea,
select {
    width: 100%;
    background: var(--bg);
    border: 1px solid var(--border);
    border-radius: 6px;
    color: var(--text);
    padding: 7px 10px;
    font-size: 13px;
    font-family: inherit;
    transition: border-color 0.15s, box-shadow 0.15s;
    -webkit-appearance: none;
    appearance: none;
}

input[type=text]:focus,
input[type=number]:focus,
textarea:focus,
select:focus {
    outline: none;
    border-color: var(--accent);
    box-shadow: 0 0 0 3px var(--accent-dim);
}

textarea {
    resize: vertical;
    min-height: 90px;
    font-family: 'Courier New', Courier, monospace;
    font-size: 13px;
    line-height: 1.5;
}

select {
    background-image: url("data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' width='10' height='6'%3E%3Cpath d='M0 0l5 6 5-6z' fill='%238b949e'/%3E%3C/svg%3E");
    background-repeat: no-repeat;
    background-position: right 10px center;
    padding-right: 28px;
    cursor: pointer;
}

select option { background: #1c2128; }

input[type=number] { width: 100%; }

/* ── Toggle Switches ─────────────────────────────────────────── */
.toggle-row {
    display: grid;
    grid-template-columns: 1fr 1fr;
    gap: 8px;
}

.toggle-label {
    display: flex;
    align-items: center;
    gap: 10px;
    cursor: pointer;
    font-size: 13px !important;
    color: var(--text) !important;
    text-transform: none !important;
    letter-spacing: 0 !important;
    font-weight: 400 !important;
    padding: 6px 0;
}

.toggle-label input[type=checkbox] {
    display: none;
}

.toggle-switch {
    position: relative;
    width: 34px;
    height: 19px;
    flex-shrink: 0;
    background: var(--faint);
    border-radius: 10px;
    transition: background 0.2s;
    border: 1px solid var(--border-hi);
}

.toggle-switch::after {
    content: '';
    position: absolute;
    top: 2px;
    left: 2px;
    width: 13px;
    height: 13px;
    border-radius: 50%;
    background: var(--muted);
    transition: transform 0.2s, background 0.2s;
}

.toggle-label input:checked + .toggle-switch {
    background: var(--accent);
    border-color: var(--accent);
}

.toggle-label input:checked + .toggle-switch::after {
    transform: translateX(15px);
    background: white;
}

.toggle-text { font-size: 13px; color: var(--text); }

/* ── Size Slider ─────────────────────────────────────────────── */
.size-control {
    display: flex;
    align-items: center;
    gap: 8px;
}

.size-control input[type=range] {
    flex: 1;
    min-width: 0;
    -webkit-appearance: none;
    appearance: none;
    height: 4px;
    background: var(--border-hi);
    border-radius: 2px;
    border: none;
    padding: 0;
    box-shadow: none;
}

.size-control input[type=range]::-webkit-slider-thumb {
    -webkit-appearance: none;
    width: 16px;
    height: 16px;
    border-radius: 50%;
    background: var(--accent);
    cursor: pointer;
    border: 2px solid var(--bg);
    box-shadow: 0 0 4px rgba(88,166,255,0.5);
}

.size-control input[type=range]:focus {
    outline: none;
    box-shadow: none;
    border: none;
}

.size-control.native {
    opacity: 0.3;
    pointer-events: none;
}

.native-hint {
    display: none;
    font-size: 11px;
    color: var(--amber);
    font-style: italic;
}

input[type=file] {
    width: 100%;
    font-size: 12px;
    color: var(--muted);
    background: var(--bg);
    border: 1px solid var(--border);
    border-radius: 6px;
    padding: 6px 10px;
    cursor: pointer;
    box-sizing: border-box;
}
input[type=file]::file-selector-button {
    background: var(--surface);
    color: var(--text);
    border: 1px solid var(--border-hi);
    border-radius: 4px;
    padding: 3px 8px;
    cursor: pointer;
    font-size: 12px;
    margin-right: 8px;
}

.drop-zone {
    border: 2px dashed var(--border-hi);
    border-radius: 6px;
    padding: 14px 12px;
    text-align: center;
    cursor: pointer;
    font-size: 12px;
    color: var(--muted);
    transition: border-color 0.15s, background 0.15s;
    user-select: none;
}
.drop-zone:hover, .drop-zone.drag-over {
    border-color: var(--accent);
    background: var(--accent-dim);
    color: var(--accent);
}
.image-file-list {
    display: flex;
    flex-direction: column;
    gap: 4px;
    margin-top: 6px;
}
.image-file-item {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 8px;
    background: var(--card);
    border: 1px solid var(--border);
    border-radius: 4px;
    padding: 4px 8px;
    font-size: 11px;
    color: var(--text);
    font-family: 'Courier New', Courier, monospace;
}
.image-file-name {
    flex: 1 1 auto;
    min-width: 0;
    overflow-wrap: anywhere;
    word-break: break-all;
}
.image-file-item button {
    background: none;
    border: none;
    color: var(--red);
    cursor: pointer;
    font-size: 13px;
    line-height: 1;
    padding: 0 2px;
    flex-shrink: 0;
}

.size-val {
    min-width: 28px;
    text-align: right;
    font-weight: 600;
    color: var(--accent);
    font-size: 13px;
    flex-shrink: 0;
}

/* ── Actions Bar ─────────────────────────────────────────────── */
.actions-bar {
    padding: 16px 20px;
    border-top: 1px solid var(--border);
    background: var(--surface);
    display: flex;
    flex-direction: column;
    gap: 10px;
}

.btn-print {
    display: flex;
    align-items: center;
    justify-content: center;
    gap: 8px;
    width: 100%;
    padding: 12px;
    background: var(--accent);
    color: #0d1117;
    border: none;
    border-radius: 8px;
    font-size: 15px;
    font-weight: 700;
    cursor: pointer;
    transition: background 0.15s, transform 0.1s, opacity 0.2s;
    letter-spacing: -0.2px;
}

.btn-print:hover:not(:disabled) {
    background: #79b8ff;
}

.btn-print:active:not(:disabled) {
    transform: scale(0.98);
}

.btn-print:disabled {
    opacity: 0.5;
    cursor: not-allowed;
}

.btn-print .btn-icon {
    font-size: 18px;
}

.result-area {
    font-size: 13px;
    border-radius: 8px;
    overflow: hidden;
    transition: all 0.3s;
}

.result-area:empty { display: none; }

.cmd-preview {
    background: var(--card);
    border: 1px solid var(--border);
    border-radius: 6px;
    padding: 8px 10px;
    font-family: 'Courier New', Courier, monospace;
    font-size: 11px;
    color: var(--muted);
    white-space: pre-wrap;
    word-break: break-all;
    line-height: 1.5;
    max-height: 80px;
    overflow-y: auto;
}

.result-success {
    background: rgba(63, 185, 80, 0.12);
    border: 1px solid rgba(63, 185, 80, 0.3);
    color: var(--green);
    padding: 10px 14px;
    border-radius: 8px;
}

.result-error {
    background: rgba(248, 81, 73, 0.1);
    border: 1px solid rgba(248, 81, 73, 0.3);
    color: var(--red);
    padding: 10px 14px;
    border-radius: 8px;
}

.result-error pre {
    font-size: 11px;
    margin-top: 6px;
    white-space: pre-wrap;
    word-break: break-all;
    opacity: 0.85;
}

.result-error details summary {
    cursor: pointer;
    margin-top: 6px;
    color: var(--muted);
    font-size: 12px;
}

.result-error details pre {
    background: rgba(0,0,0,0.3);
    padding: 8px;
    border-radius: 4px;
    margin-top: 4px;
}

/* ── Preview Panel ───────────────────────────────────────────── */
.preview-panel {
    background: #181c24;
    display: flex;
    flex-direction: column;
    align-items: center;
    overflow-y: auto;
    padding: 32px 24px;
    gap: 16px;
}

.preview-panel::-webkit-scrollbar { width: 6px; }
.preview-panel::-webkit-scrollbar-thumb { background: var(--border-hi); border-radius: 3px; }

/* ── Output log ──────────────────────────────────────────────── */
.output-log {
    width: 100%;
    max-width: 340px;
    background: #0d1117;
    border: 1px solid var(--border);
    border-radius: 8px;
    overflow: hidden;
}
.output-log-header {
    display: flex;
    align-items: center;
    justify-content: space-between;
    padding: 6px 10px;
    background: var(--surface);
    border-bottom: 1px solid var(--border);
    font-size: 11px;
    font-weight: 600;
    text-transform: uppercase;
    letter-spacing: 0.8px;
    color: var(--muted);
}
.output-log-status {
    font-size: 11px;
    font-weight: 700;
    text-transform: none;
    letter-spacing: 0;
}
.output-log-status.ok  { color: var(--green); }
.output-log-status.err { color: var(--red); }
.output-log-body {
    padding: 8px 10px;
    font-family: 'Courier New', Courier, monospace;
    font-size: 11px;
    color: #c9d1d9;
    white-space: pre-wrap;
    word-break: break-all;
    max-height: 200px;
    overflow-y: auto;
    line-height: 1.5;
}
.output-log-body:empty::before {
    content: 'No output yet.';
    color: var(--muted);
    font-style: italic;
}

.preview-label {
    font-size: 11px;
    font-weight: 600;
    text-transform: uppercase;
    letter-spacing: 1px;
    color: var(--muted);
}

/* ── Receipt ─────────────────────────────────────────────────── */
.receipt-wrapper {
    width: 100%;
    max-width: 340px;
    display: flex;
    flex-direction: column;
    align-items: center;
}

.receipt {
    width: 100%;
    background: var(--receipt-bg);
    border-radius: 3px;
    box-shadow:
        0 2px 8px rgba(0,0,0,0.4),
        0 8px 32px rgba(0,0,0,0.3),
        inset 0 0 0 1px rgba(0,0,0,0.06);
    position: relative;
    color: var(--receipt-text);
}

.receipt-edge {
    height: 14px;
    background:
        linear-gradient(135deg, var(--receipt-bg) 33.33%, transparent 33.33%) 0 0 / 14px 14px,
        linear-gradient(-135deg, var(--receipt-bg) 33.33%, transparent 33.33%) 0 0 / 14px 14px;
    background-color: #181c24;
}

.receipt-edge-top {
    border-radius: 3px 3px 0 0;
}

.receipt-edge-bottom {
    transform: scaleY(-1);
    border-radius: 0 0 3px 3px;
}

.receipt-inner {
    padding: 14px 18px;
    display: flex;
    flex-direction: column;
    gap: 0;
}

.receipt-sep {
    border: none;
    border-top: 1.5px solid var(--receipt-sep);
    margin: 10px 0;
}

.receipt-sep-dashed {
    border: none;
    border-top: 1.5px dashed var(--receipt-sep);
    margin: 10px 0;
}

.r-header {
    font-family: -apple-system, BlinkMacSystemFont, 'Segoe UI', sans-serif;
    font-size: 20px;
    font-weight: 800;
    line-height: 1.2;
    letter-spacing: -0.5px;
    padding: 4px 0;
    word-break: break-word;
}

.r-title {
    font-family: -apple-system, BlinkMacSystemFont, 'Segoe UI', sans-serif;
    font-size: 16px;
    font-weight: 700;
    line-height: 1.3;
    padding: 4px 0;
    word-break: break-word;
}

.r-body {
    font-family: 'Courier New', Courier, monospace;
    font-size: 12px;
    line-height: 1.6;
    white-space: pre-wrap;
    word-break: break-word;
    padding: 4px 0;
}

.r-footer {
    display: flex;
    justify-content: space-between;
    align-items: baseline;
    font-family: 'Courier New', Courier, monospace;
    font-size: 10px;
    color: #666;
    padding: 2px 0;
    gap: 8px;
}

.r-trailer {
    font-style: italic;
    text-align: right;
}

.r-qr {
    display: flex;
    justify-content: center;
    padding: 8px 0 4px;
}

.qr-box {
    width: 72px;
    height: 72px;
    background: repeating-linear-gradient(
        45deg,
        #000 0, #000 2px,
        transparent 2px, transparent 6px
    );
    border: 2px solid #000;
    border-radius: 4px;
    position: relative;
    overflow: hidden;
}

.qr-box::before {
    content: 'QR';
    position: absolute;
    inset: 0;
    display: flex;
    align-items: center;
    justify-content: center;
    background: rgba(255,255,255,0.85);
    font-size: 11px;
    font-weight: 700;
    color: #000;
}

.r-cut {
    border-top: 2px dashed #aaa;
    margin: 0;
    padding: 5px 18px;
    background: var(--receipt-bg);
    font-family: monospace;
    font-size: 11px;
    color: #999;
    display: flex;
    align-items: center;
    gap: 4px;
}

/* ── Spinner ──────────────────────────────────────────────────── */
@keyframes spin { to { transform: rotate(360deg); } }
.spinning { display: inline-block; animation: spin 0.7s linear infinite; }

/* ── Hint text ───────────────────────────────────────────────── */
.hint {
    font-size: 11px;
    color: var(--muted);
    line-height: 1.4;
    font-style: italic;
}

/* ── Responsive ──────────────────────────────────────────────── */
@media (max-width: 860px) {
    .app-main {
        grid-template-columns: 1fr;
        grid-template-rows: auto 1fr;
        height: auto;
        overflow: visible;
    }
    .preview-panel {
        min-height: 420px;
    }
    .control-panel {
        max-height: none;
        overflow: visible;
    }
}

@media (max-width: 560px) {
    .field-row, .field-2col { grid-template-columns: 1fr; }
    .toggle-row { grid-template-columns: 1fr; }
    .app-header { padding: 0 16px; }
    .form-body { padding: 14px; }
}

/* ── Ticket types: locked fields & type selector ─────────────── */
.lock {
    font-size: 11px;
    margin-left: 4px;
    text-transform: none;
    letter-spacing: 0;
    opacity: 0.85;
}
input.locked,
textarea.locked,
select:disabled {
    color: var(--muted);
    background: var(--card);
    border-style: dashed;
    cursor: not-allowed;
}
input.locked:focus,
textarea.locked:focus {
    border-color: var(--border);
    box-shadow: none;
}
.size-control.locked input { cursor: not-allowed; opacity: 0.6; }
.toggle-label.locked { cursor: not-allowed; opacity: 0.7; }
.asset-item {
    display: flex;
    align-items: center;
    gap: 6px;
    background: var(--card);
    border: 1px dashed var(--border);
    border-radius: 4px;
    padding: 4px 8px;
    font-size: 11px;
    color: var(--muted);
    font-family: 'Courier New', Courier, monospace;
}
.asset-list { display: flex; flex-direction: column; gap: 4px; }
.type-select {
    width: auto;
    min-width: 180px;
    padding: 4px 10px;
    font-size: 12px;
    border-radius: 20px;
    background: var(--card);
    cursor: pointer;
}
.type-name {
    font-size: 13px;
    font-weight: 600;
    color: var(--text);
    padding: 4px 10px;
    background: var(--card);
    border: 1px solid var(--border);
    border-radius: 20px;
}

/* ── Preview: logo & images ─────────────────────────────────── */
.r-img {
    display: flex;
    justify-content: center;
    padding: 4px 0;
}
.r-img img {
    display: block;
    max-width: 100%;
    height: auto;
    filter: grayscale(1) contrast(1.15);
}
.r-imgsep {
    height: 4px;
    background: var(--receipt-text);
    margin: 8px 0 4px;
}
.r-imgname {
    font-family: 'Courier New', Courier, monospace;
    font-size: 11px;
    padding: 2px 0;
}
</style>
</head>
<body>

<header class="app-header">
  <div class="brand">
    <div class="brand-icon">🖨</div>
    <div>
      <span class="brand-name">WebTick</span>
      <span class="brand-sub">ESC/POS Ticket Printer</span>
    </div>
  </div>
  <div class="header-right">
    <?php if ($config['auth']['enabled']): ?>
    <div class="auth-pill">
      <span><?= h(auth_user()) ?></span>
      <a href="<?= h($logout_url) ?>">Sign out</a>
    </div>
    <?php endif; ?>
    <?php if ($pinned): ?>
    <span class="type-name"><?= h($T['label']) ?></span>
    <?php else: ?>
    <select class="type-select" id="type-select" title="Ticket type">
      <?php foreach ($type_list as $tid => $tlabel): ?>
      <option value="<?= h($tid) ?>"<?= sel($tid, $T['id']) ?>><?= h($tlabel) ?></option>
      <?php endforeach; ?>
    </select>
    <?php endif; ?>
    <div class="printer-pill">
      <div class="printer-dot" id="printer-dot"></div>
      <span id="active-printer-name"><?= h(val('dest')) ?></span>
    </div>
  </div>
</header>

<main class="app-main">

  <!-- ── Control Panel ─────────────────────────────────────── -->
  <div class="control-panel">
    <div class="form-body">

      <?php if ($sec_content): ?>
      <!-- Content -->
      <div class="form-section">
        <div class="section-header open" data-target="s-content">
          <div class="section-title"><span class="section-icon">✏️</span> Content</div>
          <span class="section-chevron">▼</span>
        </div>
        <div class="section-body" id="s-content">
          <?php text_block('header', 'hsize', 'headerttf'); ?>
          <?php text_block('title', 'tsize', 'titlettf'); ?>
          <?php text_block('body', 'size', 'bodyttf'); ?>

          <?php if (shown('trailer', 'qrdata', 'qrsize')): ?>
          <div class="field-2col">
            <?php if (shown('trailer')): ?>
            <div class="field">
              <label for="trailer"><?= lbl('trailer') ?></label>
              <input type="text" id="trailer" name="trailer" placeholder="<?= ph('trailer') ?>" autocomplete="off" value="<?= h(val('trailer')) ?>"<?= lock_attr('trailer', true) ?>>
            </div>
            <?php endif; ?>
            <?php if (shown('qrdata', 'qrsize')): ?>
            <div class="field">
              <div class="field-label-row">
                <label for="qrdata"><?= lbl('qrdata') ?></label>
                <?php range_input('qrsize'); ?>
              </div>
              <?php if (shown('qrdata')): ?>
              <input type="text" id="qrdata" name="qrdata" placeholder="<?= ph('qrdata') ?>" autocomplete="off" value="<?= h(val('qrdata')) ?>"<?= lock_attr('qrdata', true) ?>>
              <?php endif; ?>
            </div>
            <?php endif; ?>
          </div>
          <?php endif; ?>

          <?php if (shown('logo', 'logosize')): ?>
          <!-- Logo -->
          <div class="field">
            <div class="field-label-row">
              <label for="logo"><?= lbl('logo') ?></label>
              <?php range_input('logosize'); ?>
            </div>
            <?php if (mode('logo') === 'editable'): ?>
            <input type="file" id="logo" name="logo" accept="image/*">
            <?php elseif (mode('logo') === 'locked'): ?>
            <div class="asset-list">
              <div class="asset-item">🔒 <?= $T['assets']['logo'] ? h($T['assets']['logo']['name']) : '(no logo)' ?></div>
            </div>
            <?php endif; ?>
          </div>
          <?php endif; ?>

          <?php if (shown('images', 'imagesep', 'imagename')): ?>
          <!-- Images -->
          <div class="field">
            <label><?= lbl('images') ?></label>
            <?php if (mode('images') === 'editable'): ?>
            <input type="file" id="images-picker" accept="image/*" multiple style="display:none">
            <div class="drop-zone" id="image-drop-zone">Drop images here or click to select</div>
            <div class="image-file-list" id="image-file-list"></div>
            <?php elseif (mode('images') === 'locked'): ?>
            <div class="asset-list">
              <?php foreach ($T['assets']['images'] as $a): ?>
              <div class="asset-item">🔒 <?= h($a['name']) ?></div>
              <?php endforeach; ?>
              <?php if (!$T['assets']['images']): ?><div class="asset-item">🔒 (no images)</div><?php endif; ?>
            </div>
            <?php endif; ?>
            <?php if (shown('imagesep', 'imagename')): ?>
            <div class="toggle-row" style="margin-top:4px">
              <?php toggle('imagesep'); ?>
              <?php toggle('imagename'); ?>
            </div>
            <?php endif; ?>
          </div>
          <?php endif; ?>
        </div>
      </div>
      <?php endif; ?>

      <?php if ($sec_typo): ?>
      <!-- Typography -->
      <div class="form-section">
        <div class="section-header open" data-target="s-typo">
          <div class="section-title"><span class="section-icon">🔤</span> Typography</div>
          <span class="section-chevron">▼</span>
        </div>
        <div class="section-body" id="s-typo">
          <?php toggle('center'); ?>
          <?php toggle('new_text_render'); ?>
          <span class="hint">Font selects use TTF rendering — raster image output, ideal for custom looks.</span>
        </div>
      </div>
      <?php endif; ?>

      <?php if ($sec_hw): ?>
      <!-- Hardware -->
      <div class="form-section">
        <div class="section-header open" data-target="s-hw">
          <div class="section-title"><span class="section-icon">⚙️</span> Hardware</div>
          <span class="section-chevron">▼</span>
        </div>
        <div class="section-body" id="s-hw">
          <?php if (shown('dest')): ?>
          <div class="field">
            <label for="dest"><?= lbl('dest') ?></label>
            <select id="dest" name="dest"<?= lock_attr('dest') ?>>
              <?php foreach ($printers as $p): ?>
              <option value="<?= h($p) ?>"<?= sel($p, val('dest')) ?>><?= h($p) ?></option>
              <?php endforeach; ?>
            </select>
          </div>
          <?php endif; ?>
          <?php if (shown('pixwidth', 'impl')): ?>
          <div class="field-2col">
            <?php if (shown('pixwidth')): ?>
            <div class="field">
              <label for="pixwidth"><?= lbl('pixwidth') ?></label>
              <select id="pixwidth" name="pixwidth"<?= lock_attr('pixwidth') ?>>
                <?php foreach (fields()['pixwidth']['choices'] as $pw): ?>
                <option value="<?= (int)$pw ?>"<?= sel($pw, val('pixwidth')) ?>><?= h(PIXWIDTH_LABELS[$pw] ?? ($pw . ' px')) ?></option>
                <?php endforeach; ?>
              </select>
            </div>
            <?php endif; ?>
            <?php if (shown('impl')): ?>
            <div class="field">
              <label for="impl"><?= lbl('impl') ?></label>
              <select id="impl" name="impl"<?= lock_attr('impl') ?>>
                <?php foreach (fields()['impl']['choices'] as $im): ?>
                <option value="<?= h($im) ?>"<?= sel($im, val('impl')) ?>><?= h($im) ?></option>
                <?php endforeach; ?>
              </select>
            </div>
            <?php endif; ?>
          </div>
          <?php endif; ?>
          <?php toggle('landscape'); ?>
        </div>
      </div>
      <?php endif; ?>

      <?php if ($sec_finish): ?>
      <!-- Finishing -->
      <div class="form-section">
        <div class="section-header open" data-target="s-finish">
          <div class="section-title"><span class="section-icon">✂️</span> Finishing</div>
          <span class="section-chevron">▼</span>
        </div>
        <div class="section-body" id="s-finish">
          <?php if (shown('cut', 'beep')): ?>
          <div class="toggle-row">
            <?php toggle('cut'); ?>
            <?php toggle('beep'); ?>
          </div>
          <?php endif; ?>
          <?php if (shown('eject')): ?>
          <div class="field">
            <label for="eject"><?= lbl('eject') ?></label>
            <?php range_input('eject'); ?>
          </div>
          <?php endif; ?>
        </div>
      </div>
      <?php endif; ?>

    </div><!-- /form-body -->

    <div class="actions-bar">
      <div class="cmd-preview" id="cmd-preview"></div>
      <button type="button" class="btn-print" id="print-btn">
        <span class="btn-icon" id="print-icon">🖨</span>
        <span id="print-label">Print Ticket</span>
      </button>
      <div class="result-area" id="result-area"></div>
    </div>
  </div><!-- /control-panel -->

  <!-- ── Preview Panel ──────────────────────────────────────── -->
  <div class="preview-panel">
    <div class="preview-label">Live Preview</div>

    <div class="receipt-wrapper">
      <div class="receipt" id="receipt">
        <div class="receipt-edge receipt-edge-top"></div>
        <div class="receipt-inner" id="receipt-inner">

          <!-- Logo block (hidden when no logo) -->
          <div id="prev-logo-block" style="display:none">
            <div class="r-img"><img id="prev-logo" alt=""></div>
            <hr class="receipt-sep">
          </div>

          <!-- Header block (hidden when empty) -->
          <div id="prev-header-block" style="display:none">
            <div id="prev-header" class="r-header" style="text-align:left"></div>
            <hr class="receipt-sep">
          </div>

          <!-- Title block -->
          <div id="prev-title" class="r-title">Ticket</div>
          <hr class="receipt-sep">

          <!-- Body block -->
          <div id="prev-body" class="r-body"></div>

          <!-- Images (after body) -->
          <div id="prev-images"></div>

          <!-- QR block (hidden when empty) -->
          <div id="prev-qr-block" style="display:none">
            <hr class="receipt-sep-dashed">
            <div class="r-qr"><div class="qr-box" id="prev-qr-box" title=""></div></div>
          </div>

          <!-- Footer -->
          <hr class="receipt-sep">
          <div class="r-footer">
            <span id="prev-ts"></span>
            <span id="prev-trailer-text" class="r-trailer"></span>
          </div>

        </div><!-- /receipt-inner -->

        <!-- Cut indicator (hidden when off) -->
        <div id="prev-cut" class="r-cut" style="display:none">
          ✂ &nbsp;─ ─ ─ ─ ─ ─ ─ ─ ─ ─ ─ ─ ─ ─ ─
        </div>

        <div class="receipt-edge receipt-edge-bottom"></div>
      </div>
    </div>

    <?php if ($T['ui']['output_log']): ?>
    <!-- Output log -->
    <div class="output-log" id="output-log">
      <div class="output-log-header">
        <span>Output</span>
        <span class="output-log-status" id="output-log-status"></span>
      </div>
      <div class="output-log-body" id="output-log-body"></div>
    </div>
    <?php endif; ?>

  </div>

</main>

<script>
const WEBTICK = <?= json_encode($WEBTICK, JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ?>;
const $ = id => document.getElementById(id);

// ── Field values: locked/hidden come from config, editable from the form ──
function getVal(id) {
    const f = WEBTICK.fields[id];
    if (f.mode !== 'editable') return f.value;
    const el = $(id);
    if (!el) return f.value;
    return el.type === 'checkbox' ? el.checked : el.value;
}
function getInt(id) { return parseInt(getVal(id), 10) || 0; }
function getText(id) { return String(getVal(id) ?? ''); }

// ── Tokens: %DATE% %TIME% %TIMESTAMP% %UTCTIMESTAMP% (%% → %) ────
// Formats use PHP date() letters, matching print.php.
const DAYS   = ['Sunday','Monday','Tuesday','Wednesday','Thursday','Friday','Saturday'];
const MONTHS = ['January','February','March','April','May','June','July','August','September','October','November','December'];
function phpDate(fmt, d, utc = false) {
    const pad = n => String(n).padStart(2, '0');
    const g = utc
        ? { Y: d.getUTCFullYear(), mo: d.getUTCMonth(), D: d.getUTCDate(), wd: d.getUTCDay(),
            H: d.getUTCHours(), i: d.getUTCMinutes(), s: d.getUTCSeconds() }
        : { Y: d.getFullYear(), mo: d.getMonth(), D: d.getDate(), wd: d.getDay(),
            H: d.getHours(), i: d.getMinutes(), s: d.getSeconds() };
    const H = g.H, h12 = H % 12 || 12;
    const map = {
        d: pad(g.D), j: g.D,
        D: DAYS[g.wd].slice(0, 3), l: DAYS[g.wd], N: g.wd || 7, w: g.wd,
        m: pad(g.mo + 1), n: g.mo + 1,
        M: MONTHS[g.mo].slice(0, 3), F: MONTHS[g.mo],
        Y: g.Y, y: String(g.Y).slice(-2),
        H: pad(H), G: H, h: pad(h12), g: h12,
        i: pad(g.i), s: pad(g.s),
        A: H < 12 ? 'AM' : 'PM', a: H < 12 ? 'am' : 'pm',
    };
    let out = '';
    for (let i = 0; i < fmt.length; i++) {
        const c = fmt[i];
        if (c === '\\') { out += fmt[++i] ?? ''; continue; }
        out += Object.prototype.hasOwnProperty.call(map, c) ? map[c] : c;
    }
    return out;
}
function applyTokens(s, d = new Date()) {
    return String(s).replace(/%(DATE|TIME|TIMESTAMP|UTCTIMESTAMP|)%/g,
        (_, t) => t ? phpDate(WEBTICK.formats[t], d, t === 'UTCTIMESTAMP') : '%');
}

// ── Type selector (only when not pinned by URL) ──────────────────
const typeSelect = $('type-select');
if (typeSelect) {
    typeSelect.addEventListener('change', () => {
        location.href = '?select=' + encodeURIComponent(typeSelect.value);
    });
}

// ── Section collapse ────────────────────────────────────────────
document.querySelectorAll('.section-header').forEach(hdr => {
    hdr.addEventListener('click', () => {
        const target = $(hdr.dataset.target);
        if (!target) return;
        const open = hdr.classList.toggle('open');
        target.style.display = open ? '' : 'none';
    });
});

// ── Slider value display ─────────────────────────────────────────
['hsize', 'tsize', 'size', 'eject', 'qrsize', 'logosize'].forEach(id => {
    const el = $(id), val = $(id + '-val');
    if (el && val) el.addEventListener('input', () => { val.textContent = el.value; });
});

// ── Native font — gray out size slider ───────────────────────────
function syncNativeFonts() {
    [['headerttf', 'hsize'], ['titlettf', 'tsize'], ['bodyttf', 'size']].forEach(([ttf, sz]) => {
        const isNative = getVal(ttf) === '';
        const ctrl = $(sz + '-ctrl'), hint = $(sz + '-hint');
        if (ctrl) ctrl.classList.toggle('native', isNative);
        if (hint) hint.style.display = isNative ? '' : 'none';
    });
}

// ── Object URLs for uploaded files (preview only) ────────────────
const fileUrls = new WeakMap();
function fileUrl(f) {
    if (!fileUrls.has(f)) fileUrls.set(f, URL.createObjectURL(f));
    return fileUrls.get(f);
}
function dropFileUrl(f) {
    if (fileUrls.has(f)) { URL.revokeObjectURL(fileUrls.get(f)); fileUrls.delete(f); }
}

// ── Image drop zone (editable images only) ───────────────────────
let imageFiles = [];

function renderImageList() {
    const list = $('image-file-list');
    if (!list) return;
    list.innerHTML = '';
    imageFiles.forEach((f, i) => {
        const item = document.createElement('div');
        item.className = 'image-file-item';
        const name = document.createElement('span');
        name.className = 'image-file-name';
        name.textContent = f.name;
        const btn = document.createElement('button');
        btn.textContent = '✕';
        btn.title = 'Remove';
        btn.addEventListener('click', () => {
            dropFileUrl(imageFiles[i]);
            imageFiles.splice(i, 1);
            renderImageList();
        });
        item.append(name, btn);
        list.appendChild(item);
    });
    updatePreview();
}

function addImageFiles(files) {
    Array.from(files).forEach(f => {
        if (f.type.startsWith('image/') && !imageFiles.some(e => e.name === f.name && e.size === f.size))
            imageFiles.push(f);
    });
    renderImageList();
}

const dropZone = $('image-drop-zone');
const picker   = $('images-picker');
if (dropZone && picker) {
    dropZone.addEventListener('click', () => picker.click());
    picker.addEventListener('change', () => { addImageFiles(picker.files); picker.value = ''; });
    dropZone.addEventListener('dragover',  e => { e.preventDefault(); dropZone.classList.add('drag-over'); });
    dropZone.addEventListener('dragleave', e => { if (!dropZone.contains(e.relatedTarget)) dropZone.classList.remove('drag-over'); });
    dropZone.addEventListener('drop', e => {
        e.preventDefault();
        dropZone.classList.remove('drag-over');
        addImageFiles(e.dataTransfer.files);
    });
}

// ── Logo size slider max tracks printer pixel width ───────────────
function syncLogoMax() {
    const slider = $('logosize');
    if (!slider || slider.disabled) return;
    const pw = getInt('pixwidth');
    slider.max = pw;
    if (parseInt(slider.value, 10) > pw) {
        slider.value = pw;
        $('logosize-val').textContent = pw;
    }
}

// ── Logo / image sources (uploads or config assets) ──────────────
function logoSource() {
    if (WEBTICK.fields.logo.mode !== 'editable') return WEBTICK.assets.logo;
    const el = $('logo');
    const f = el && el.files[0];
    return f ? { name: f.name, path: f.name, url: fileUrl(f) } : null;
}
function imageSources() {
    if (WEBTICK.fields.images.mode !== 'editable') return WEBTICK.assets.images;
    return imageFiles.map(f => ({ name: f.name, path: f.name, url: fileUrl(f) }));
}

// Mirror PIL thumbnail(): shrink to fit maxW×maxH, never enlarge.
// Width is shown as a fraction of the paper's pixel width.
function sizeImg(img, maxW, maxH) {
    const w = img.naturalWidth, h = img.naturalHeight;
    if (!w || !h) return;
    const scale = Math.min(1, maxW / w, maxH / h);
    const pw = getInt('pixwidth') || 576;
    img.style.width = Math.min(100, (w * scale) / pw * 100) + '%';
}
function updateImageSizes() {
    const pw = getInt('pixwidth') || 576;
    const logo = $('prev-logo');
    if (logo.getAttribute('src')) sizeImg(logo, getInt('logosize'), getInt('logosize'));
    document.querySelectorAll('#prev-images img').forEach(img => sizeImg(img, pw, 1500));
}
$('prev-logo').addEventListener('load', updateImageSizes);

function renderPreviewImages() {
    // Logo
    const logo = logoSource();
    const block = $('prev-logo-block'), img = $('prev-logo');
    if (logo) {
        block.style.display = '';
        if (img.getAttribute('src') !== logo.url) { img.src = logo.url; img.alt = logo.name; }
    } else {
        block.style.display = 'none';
        img.removeAttribute('src');
    }

    // Images (rebuild only when the list or options change)
    const srcs = imageSources();
    const sep = !!getVal('imagesep'), showName = !!getVal('imagename');
    const key = srcs.map(s => s.url).join('|') + '#' + sep + showName;
    const box = $('prev-images');
    if (box.dataset.key !== key) {
        box.dataset.key = key;
        box.innerHTML = '';
        srcs.forEach(s => {
            if (sep) {
                const bar = document.createElement('div');
                bar.className = 'r-imgsep';
                box.appendChild(bar);
            }
            const wrap = document.createElement('div');
            wrap.className = 'r-img';
            const im = new Image();
            im.alt = s.name;
            im.addEventListener('load', updateImageSizes);
            im.src = s.url;
            wrap.appendChild(im);
            box.appendChild(wrap);
            if (showName) {
                const nm = document.createElement('div');
                nm.className = 'r-imgname';
                nm.textContent = '[' + s.name + ']';
                box.appendChild(nm);
            }
        });
    }
    updateImageSizes();
}

// ── Command preview ──────────────────────────────────────────────
function shellArg(s) {
    s = String(s);
    if (/^[a-zA-Z0-9_.\/\-]+$/.test(s)) return s;
    return "'" + s.replace(/'/g, "'\\''") + "'";
}

function buildCmdPreview() {
    const now       = new Date();
    const title     = applyTokens(getText('title').trim(), now) || 'Ticket';
    const header    = applyTokens(getText('header').trim(), now);
    const trailer   = applyTokens(getText('trailer').trim(), now);
    const qrdata    = applyTokens(getText('qrdata').trim(), now);
    const bodyttf   = WEBTICK.fonts[getVal('bodyttf')]   || '';
    const headerttf = WEBTICK.fonts[getVal('headerttf')] || '';
    const titlettf  = WEBTICK.fonts[getVal('titlettf')]  || '';
    const logo      = logoSource();

    let cmd = WEBTICK.tool;
    cmd += ' -d ' + shellArg(getVal('dest'));
    if (bodyttf)   cmd += ' -S '      + getInt('size');
    if (titlettf)  cmd += ' -T '      + getInt('tsize');
    if (headerttf) cmd += ' --hsize ' + getInt('hsize');
    cmd += ' -e '     + getInt('eject');
    cmd += ' -P '     + getInt('pixwidth');
    cmd += ' --impl ' + shellArg(getVal('impl'));
    if (header)  cmd += ' --header '  + shellArg(header);
    if (trailer) cmd += ' --trailer ' + shellArg(trailer);
    if (qrdata)  cmd += ' --qrdata '  + shellArg(qrdata) + ' --qrsize ' + getInt('qrsize');
    if (logo)    cmd += ' --logo '    + shellArg(logo.path) + ' --logomax ' + getInt('logosize');
    imageSources().forEach(s => { cmd += ' --image ' + shellArg(s.path); });
    if (getVal('imagesep'))  cmd += ' --imagesep';
    if (getVal('imagename')) cmd += ' --imagename';
    if (bodyttf)   cmd += ' --bodyttf '   + shellArg(bodyttf);
    if (headerttf) cmd += ' --headerttf ' + shellArg(headerttf);
    if (titlettf)  cmd += ' --titlettf '  + shellArg(titlettf);
    if (getVal('cut'))             cmd += ' --cut';
    if (getVal('beep'))            cmd += ' --beep';
    if (getVal('center'))          cmd += ' -C';
    if (getVal('landscape'))       cmd += ' --landscape';
    if (getVal('new_text_render')) cmd += ' --new-text-render';
    cmd += ' ' + shellArg(title);

    const el = $('cmd-preview');
    if (el.textContent !== cmd) el.textContent = cmd;
}

// ── Preview update ───────────────────────────────────────────────
const FONT_CSS = {
    '':                      "'Courier New', Courier, monospace",
    'liberation-sans':       'sans-serif',
    'liberation-sans-bold':  'sans-serif',
    'liberation-sans-italic':'sans-serif',
    'liberation-mono':       "'Courier New', Courier, monospace",
    'liberation-mono-bold':  "'Courier New', Courier, monospace",
    'liberation-serif':      'Georgia, serif',
    'liberation-serif-bold': 'Georgia, serif',
    'ubuntu':                'sans-serif',
    'ubuntu-bold':           'sans-serif',
    'ubuntu-mono':           "'Courier New', Courier, monospace",
};

function fmtTs() {
    return new Date().toLocaleString('en-US', {
        month:'2-digit', day:'2-digit', year:'numeric',
        hour:'2-digit', minute:'2-digit', second:'2-digit'
    });
}

function setText(el, s) { if (el.textContent !== s) el.textContent = s; }

function updatePreview() {
    const now       = new Date();
    const title     = applyTokens(getText('title'), now) || 'Ticket';
    const header    = applyTokens(getText('header').trim(), now);
    const body      = applyTokens(getText('body'), now);
    const trailer   = applyTokens(getText('trailer').trim(), now);
    const qrdata    = applyTokens(getText('qrdata').trim(), now);
    const center    = !!getVal('center');
    const cut       = !!getVal('cut');
    const hsize     = getInt('hsize') || 4;
    const tsize     = getInt('tsize') || 2;
    const size      = getInt('size') || 1;
    const bodyttf   = getVal('bodyttf');
    const headerttf = getVal('headerttf');
    const titlettf  = getVal('titlettf');
    const align     = center ? 'center' : 'left';

    syncNativeFonts();

    // Header
    const headerBlock = $('prev-header-block');
    const prevHeader  = $('prev-header');
    if (header) {
        headerBlock.style.display = '';
        setText(prevHeader, header);
        prevHeader.style.fontSize = (hsize + 10) + 'px';
        prevHeader.style.textAlign = align;
        prevHeader.style.fontFamily = FONT_CSS[headerttf] || 'sans-serif';
        prevHeader.style.fontWeight = '800';
    } else {
        headerBlock.style.display = 'none';
    }

    // Title
    const prevTitle = $('prev-title');
    setText(prevTitle, title);
    prevTitle.style.fontSize = (tsize * 0.8 + 10) + 'px';
    prevTitle.style.textAlign = align;
    prevTitle.style.fontFamily = FONT_CSS[titlettf] || 'sans-serif';
    prevTitle.style.fontWeight = titlettf.includes('bold') ? '800' : '700';

    // Body
    const prevBody = $('prev-body');
    setText(prevBody, body);
    prevBody.style.fontSize = (size * 0.4 + 10) + 'px';
    prevBody.style.textAlign = align;
    prevBody.style.fontFamily = FONT_CSS[bodyttf] || "'Courier New', Courier, monospace";
    prevBody.style.display = body ? '' : 'none';

    // Logo & images
    renderPreviewImages();

    // QR
    $('prev-qr-block').style.display = qrdata ? '' : 'none';
    if (qrdata) $('prev-qr-box').title = qrdata;

    // Footer & cut
    setText($('prev-trailer-text'), trailer);
    $('prev-cut').style.display = cut ? '' : 'none';

    // Printer pill
    setText($('active-printer-name'), String(getVal('dest')));

    buildCmdPreview();
}

// Live timestamp; re-render token text each second only if tokens are used
const usesTokens = () => ['header', 'title', 'body', 'trailer', 'qrdata']
    .some(id => /%(DATE|TIME|TIMESTAMP|UTCTIMESTAMP)%/.test(getText(id)));
$('prev-ts').textContent = fmtTs();
setInterval(() => {
    $('prev-ts').textContent = fmtTs();
    if (usesTokens()) updatePreview();
}, 1000);

// Attach all form listeners
document.querySelectorAll('.control-panel input, .control-panel textarea, .control-panel select').forEach(el => {
    el.addEventListener('input', updatePreview);
    el.addEventListener('change', updatePreview);
});
const pixSel = $('pixwidth');
if (pixSel) pixSel.addEventListener('change', () => { syncLogoMax(); updatePreview(); });

window.addEventListener('DOMContentLoaded', () => {
    syncLogoMax();
    updatePreview();
});

// ── Print / AJAX submit ──────────────────────────────────────────
document.getElementById('print-btn').addEventListener('click', async function () {
    const fd = new FormData();
    fd.append('type', WEBTICK.type);
    // Only editable fields are sent; the server supplies locked/hidden values.
    Object.entries(WEBTICK.fields).forEach(([id, f]) => {
        if (f.mode !== 'editable' || id === 'logo' || id === 'images') return;
        const el = $(id);
        if (!el) return;
        if (el.type === 'checkbox') { if (el.checked) fd.append(id, '1'); }
        else fd.append(id, el.value);
    });
    if (WEBTICK.fields.logo.mode === 'editable') {
        const logoInput = $('logo');
        if (logoInput && logoInput.files[0]) fd.append('logo', logoInput.files[0]);
    }
    if (WEBTICK.fields.images.mode === 'editable') {
        imageFiles.forEach(f => fd.append('images[]', f));
    }

    const btn = this;
    const icon = $('print-icon');
    const label = $('print-label');
    btn.disabled = true;
    icon.textContent = '⏳';
    icon.className = 'btn-icon spinning';
    label.textContent = 'Sending to printer…';

    try {
        const res = await fetch('print.php', { method: 'POST', body: fd });
        if (!res.ok) throw new Error('HTTP ' + res.status);
        const json = await res.json();
        showResult(json);
    } catch (e) {
        showResult({ success: false, error: String(e) });
    } finally {
        btn.disabled = false;
        icon.className = 'btn-icon';
        icon.textContent = '🖨';
        label.textContent = 'Print Ticket';
    }
});

function esc(str) {
    return String(str)
        .replace(/&/g,'&amp;')
        .replace(/</g,'&lt;')
        .replace(/>/g,'&gt;');
}

function showResult(r) {
    const logBody = $('output-log-body');

    // Brief indicator in the actions bar
    const area = $('result-area');
    if (r.success) {
        area.className = 'result-area result-success';
        area.innerHTML = '✓ Ticket sent successfully!';
    } else {
        area.className = 'result-area result-error';
        area.innerHTML = `<strong>Print failed</strong> (exit ${esc(r.exit_code ?? '?')})`
            + (!logBody && r.error ? '<br>' + esc(r.error) : '');
    }
    clearTimeout(area._timer);
    area._timer = setTimeout(() => {
        area.className = 'result-area';
        area.innerHTML = '';
    }, r.success || logBody ? 8000 : 20000);

    // Full output in the log below the preview (if enabled for this type)
    if (!logBody) return;
    const status = $('output-log-status');
    if (r.success) {
        status.textContent = '✓ OK';
        status.className = 'output-log-status ok';
    } else {
        status.textContent = '✗ Error (exit ' + (r.exit_code ?? '?') + ')';
        status.className = 'output-log-status err';
    }
    const parts = [];
    if (r.stdout && r.stdout.trim()) parts.push(r.stdout.trim());
    if (r.stderr && r.stderr.trim()) parts.push('--- stderr ---\n' + r.stderr.trim());
    if (!parts.length && !r.success)  parts.push(r.error || 'No output captured.');
    logBody.textContent = parts.join('\n\n');
    logBody.scrollTop = logBody.scrollHeight;
}
</script>
</body>
</html>
