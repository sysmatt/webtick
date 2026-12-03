# WebTick

A small web UI for printing ESC/POS receipts/tickets on a CUPS-connected
thermal printer, with a live receipt preview and a command-line preview of the
underlying print call. It's a thin PHP front end over the
[`sysmatt.escpos.ticket.print`](#requirements) Python tool.

An install can define any number of **ticket types**: JSON files that preset
field values and decide which fields the user can edit, see read-only, or not
see at all. A type can be picked from a dropdown, or pinned by URL so a kiosk
shows only that ticket. See [Ticket types](#ticket-types).

## Features

- Live receipt preview (logo, header, title, body, images, trailer, QR code, cut indicator) as you type
- Header/title/body text can render either as native ESC/POS text or as TTF-rendered
  raster images (for custom fonts and sizes)
- Logo image and multiple inline `--image` attachments via drag-and-drop, shown in the preview at printed size
- **Ticket types** with per-field `editable` / `locked` / `hidden` modes, relabeling,
  preset logos/images, and URL pinning (`?type=<id>`)
- `%DATE%` / `%TIME%` / `%TIMESTAMP%` / `%UTCTIMESTAMP%` tokens in text fields
- Printer queue autodetected from CUPS (`lpstat -a`)
- Configurable pixel width / graphics implementation / cut / beep / font defaults
  per deployment via `webtick.ini` (see [Configuration](#configuration))
- Shows the exact command that will be run, plus full stdout/stderr after printing (the log can be hidden per type)
- Optional session-based login via `simplewebauth` (see [Authentication](#authentication))

## Requirements

- PHP 8+ with `exec()` and `proc_open()` enabled, served by a webserver (Apache, Nginx+PHP-FPM, etc.)
- CUPS with `lpstat` available on the host, and at least one configured print queue
- Python 3 with [Pillow](https://pypi.org/project/Pillow/) and the
  `sysmatt.escpos.ticket.print` tool installed
  (referenced via `python_bin` / `script_path` in config — a venv works fine)
- TrueType fonts on disk for any entries you list under `[fonts]` in `webtick.ini`
- Optional: a `simplewebauth` deployment if you enable authentication (see [Authentication](#authentication))

## Installation

1. Deploy `index.php`, `print.php`, `asset.php`, and `lib/` to your webserver's document root
   (e.g. `/var/www/webtick/`).
2. Copy `webtick.ini.example` to `webtick.ini` **one directory above** the project
   root — i.e. outside the web-accessible document root — and edit it for your
   printer and host.
3. Create the ticket type directory, by default `webtick.d/` next to `webtick.ini`
   (also outside the docroot). `webtick.d.example/` in this repo is a starting point:

   ```
   /var/www/webtick.ini          <- config, NOT web-accessible
   /var/www/webtick.d/           <- ticket types + assets, NOT web-accessible
       types/custom.json
       types/coat-check.json
       assets/logo.png
   /var/www/webtick/index.php
   /var/www/webtick/print.php
   /var/www/webtick/asset.php
   /var/www/webtick/lib/
   ```

4. Make sure the webserver user can run `lpstat`, the configured `python_bin`,
   reach the configured printer queue, and read `webtick.ini` and `webtick.d/`.
5. (Optional) Set up `simplewebauth` and enable `[auth] enabled = true` — see
   [Authentication](#authentication).

If `webtick.ini` is missing, WebTick falls back to built-in defaults (the same
values this project originally shipped with), so it will still run — just
against whatever paths/printer those defaults assume. If the types directory is
missing or empty, a built-in `custom` type (every field editable) is used.

## Configuration

All settings are optional; anything you don't set falls back to a default.
See `webtick.ini.example` for a fully-commented copy of this.

These are **install-wide** defaults and limits. Ticket types can then lock or
preset values per ticket, but only within these limits (e.g. a type can only
choose a font, width or impl that the ini allows).

| Section | Key | Meaning | Default |
|---|---|---|---|
| `[auth]` | `enabled` | Protect `index.php`, `print.php` and `asset.php` with [simplewebauth](#authentication) | `false` |
| `[auth]` | `simplewebauth_dir` | Filesystem path to the simplewebauth deployment (must be web-accessible — see [Authentication](#authentication)) | `<sibling of webtick/>/simplewebauth` |
| `[tool]` | `python_bin` | Python interpreter used to run the print tool (point at a venv if needed) | `/usr/bin/python3` |
| `[tool]` | `script_path` | Path to the `sysmatt.escpos.ticket.print` script | `/opt/sage/local/platform/scripts/sysmatt.escpos.ticket.print` |
| `[printer]` | `default_queue` | Default CUPS queue (falls back to a queue name containing "citizen", then the first available queue; used as-is if `lpstat` lists nothing) | `CITIZEN_CT_S310_clocky4` |
| `[printer]` | `widths` | Comma-separated list of selectable pixel widths | `384,576,832` |
| `[printer]` | `default_width` | Default pixel width | `576` |
| `[printer]` | `impls` | Comma-separated list of selectable graphics implementations | `bitImageRaster,graphics,bitImageColumn` |
| `[printer]` | `default_impl` | Default graphics implementation | `bitImageRaster` |
| `[printer]` | `default_cut` | Default of "Cut paper" | `true` |
| `[printer]` | `default_beep` | Default of "Beep" | `false` |
| `[rendering]` | `new_text_render` | Default to the new Pillow `textbbox`-based renderer over the legacy one | `false` |
| `[fonts]` | *(any key)* `= path` | TTF font choices offered for Header/Title/Body. UI label is derived from the key (`liberation-sans-bold` → "Liberation Sans Bold"). Add/remove entries freely | Liberation + Ubuntu families |
| `[font_defaults]` | `header`, `title`, `body` | Which `[fonts]` key (or blank for native ESC/POS) is the default for each field | blank (native) |
| `[font_sizes]` | `{header,title,body}_min` / `_max` / `_default` | Range and default value of each size slider (only meaningful when a TTF font is selected for that field) | header 1–60 (4), title 1–60 (2), body 1–60 (1) |
| `[types]` | `config_dir` | Directory holding `types/<id>.json` and the assets they reference | `webtick.d/` next to `webtick.ini` |
| `[types]` | `default_type` | Type shown at `index.php` when the URL names none | `custom` if it exists, else the first type by label |
| `[tokens]` | `timezone` | Timezone for tokens, e.g. `America/New_York` | blank = system timezone (`/etc/timezone` / `/etc/localtime`); PHP's `date.timezone` is not used |
| `[tokens]` | `date_format`, `time_format`, `timestamp_format` | Token formats, in [PHP `date()` letters](https://www.php.net/manual/en/datetime.format.php) | `Y-m-d`, `H:i:s`, `Y-m-d H:i:s` |
| `[tokens]` | `utc_timestamp_format` | Format for `%UTCTIMESTAMP%`, which is always in UTC whatever `timezone` says | `Y-m-d\TH:i:s\Z` (ISO 8601, e.g. `2026-12-02T19:05:09Z`) |

Only fonts and printer widths/impls listed in `webtick.ini` are ever passed to
the underlying tool — `print.php` validates every submitted value against
these configured whitelists before building the command line.

## Authentication

WebTick can be protected with `simplewebauth`, a drop-in session-based login
for small PHP tools (see its own README for setup/user-management details).
It's off by default; set `[auth] enabled = true` in `webtick.ini` to turn it on.

**Setup:**

1. Deploy a copy of simplewebauth as a sibling of the `webtick/` directory
   itself — e.g. `/var/www/html/simplewebauth` next to `/var/www/html/webtick`
   (the default `webtick.ini` expects exactly this layout), or point
   `simplewebauth_dir` at a shared install elsewhere on the host. Either way,
   **that directory must be web-accessible** — simplewebauth's login redirect
   is computed against `$_SERVER['DOCUMENT_ROOT']`, so it can't live outside
   the docroot the way `webtick.ini` itself does.
2. Follow simplewebauth's own README to add users (`authctl add <username>`)
   and, if you want, configure Apache/Nginx to block direct access to its
   management scripts.
3. Set `[auth] enabled = true` in `webtick.ini`.

Once enabled, `index.php`, `print.php` and `asset.php` all require a valid
session — unauthenticated page loads are redirected to the login page and
returned to WebTick afterward. The header shows the logged-in username and a
sign-out link.

**Note on `print.php`:** it's a JSON endpoint called via `fetch()`, not a
page load. If a session expires mid-use, simplewebauth's default behavior
(HTTP redirect to the login page) will be silently followed by `fetch()`,
and the resulting HTML response will fail to parse as JSON — the UI shows a
generic print-failed error rather than "please log in again." Given
simplewebauth's 8-hour sliding session, this is rare in practice, and a page
reload immediately shows the login screen. (The same applies to preview
images served by `asset.php`, which simply won't load.)

---

## Ticket types

### Choosing a type (URLs)

| URL | What the user sees |
|-----|--------------------|
| `index.php` | The default type, plus a dropdown to switch to any type. |
| `index.php?select=coat-check` | Same dropdown, with `coat-check` selected. Bookmarkable. |
| `index.php?type=coat-check` | **Pinned:** only `coat-check`, with no dropdown. An unknown id shows an error page instead of falling back to another type. |

> **Pinning is not access control.** Anyone who can reach the server can load
> other types or post to `print.php` with a different `type`. Locked/hidden
> values *are* enforced on the server, but if an install should not allow free
> printing, **don't deploy `custom.json`** (or any other permissive type) there.
> Use [Authentication](#authentication) to control who can print at all.

### Files

- One JSON file per type: `<config_dir>/types/<id>.json`. The **file name is the id**: `types/coat-check.json` → `?type=coat-check`.
- Ids may only contain lowercase letters, digits, `_` and `-` (`^[a-z0-9_-]+$`). Files with other names are ignored.
- If `types/` holds no JSON files at all, a built-in `custom` type (everything editable) is used.

### Structure

```json
{
    "label": "Coat Check",
    "ui": { "output_log": false },
    "fields": {
        "<field key>": {
            "mode":        "editable | locked | hidden",
            "value":       "...",
            "label":       "UI label override",
            "placeholder": "UI placeholder override"
        }
    }
}
```

| Key | Required | Meaning |
|-----|----------|---------|
| `label` | no (defaults to the id) | Shown in the dropdown and the header pill. |
| `ui.output_log` | no (default `true`) | `false` hides the output log panel. A failure then shows its error message next to the Print button for 20 s. |
| `fields` | no | Settings per field. **Any field not listed stays editable with its default** (from `webtick.ini` where it has one), so `{"label": "Custom"}` is a complete, fully editable type. |

Every setting inside a field is optional. `mode` defaults to `editable`.

### Modes

| Mode | In the UI | `value` means | Server |
|------|-----------|---------------|--------|
| `editable` | Normal control | The starting value | Uses what the user submitted (checked against the field's limits) |
| `locked` | Visible but read-only, with a 🔒 | The value that is always printed | Ignores anything submitted |
| `hidden` | Not shown | The value that is always printed | Ignores anything submitted |

A locked or hidden field with no `value` uses the default. For example,
`"beep": {"mode": "hidden"}` means "always use `[printer] default_beep`".

The receipt preview and command preview always show every value, hidden ones included.

### Field reference

Field keys match the form names and the print tool's options. "ini" in the
Default column means the default and allowed values come from `webtick.ini`.

| Key | Type of `value` | Default | Tool option | Notes |
|-----|-----------------|---------|-------------|-------|
| `header` | string | `""` | `--header` | Large text above the title. Tokens. Omitted when empty. |
| `hsize` | integer | ini `[font_sizes] header_*` | `--hsize` | Only used when `headerttf` is a TTF font. |
| `headerttf` | font key | ini `[font_defaults] header` | `--headerttf` | `""` or a key from `[fonts]`. |
| `title` | string | `""` | positional | Tokens. Prints `Ticket` when empty. |
| `tsize` | integer | ini `[font_sizes] title_*` | `-T` | Only used with a TTF font. |
| `titlettf` | font key | ini `[font_defaults] title` | `--titlettf` | |
| `body` | string (`\n` for new lines) | `""` | stdin | Multi-line. Tokens. |
| `size` | integer | ini `[font_sizes] body_*` | `-S` | Only used with a TTF font. |
| `bodyttf` | font key | ini `[font_defaults] body` | `--bodyttf` | |
| `trailer` | string | `""` | `--trailer` | Small text in the footer, after the tool's own timestamp. Tokens. |
| `qrdata` | string | `""` | `--qrdata` | QR code content. Tokens. Omitted when empty. |
| `qrsize` | integer 1–16 | `6` | `--qrsize` | |
| `logo` | file path string | none | `--logo` | Printed at the very top. See *Logos and images*. |
| `logosize` | integer 16 – largest ini width | `300` | `--logomax` | The logo is shrunk to fit within this many pixels in both width and height. Never enlarged. |
| `images` | array of file path strings | none | `--image` (repeated) | Printed after the body. See *Logos and images*. |
| `imagesep` | boolean | `false` | `--imagesep` | Bar before each image. |
| `imagename` | boolean | `false` | `--imagename` | `[filename]` under each image. Uploads keep the user's file name, with unsafe characters replaced by `_` and `-2`, `-3`… added to duplicates. |
| `center` | boolean | `false` | `-C` | Center the header and title text. |
| `new_text_render` | boolean | ini `[rendering] new_text_render` | `--new-text-render` | Alternative TTF renderer. |
| `dest` | string `[A-Za-z0-9_.-]+` | ini `[printer] default_queue` (with fallbacks) | `-d` | CUPS queue name. It doesn't need to appear in `lpstat`. If it doesn't, it's added to the dropdown. |
| `pixwidth` | integer | ini `[printer] default_width` | `-P` | Must be one of `[printer] widths`. 576 = 80 mm, 384 = 58 mm, 832 = 4 in. |
| `impl` | string | ini `[printer] default_impl` | `--impl` | Must be one of `[printer] impls`. |
| `landscape` | boolean | `false` | `--landscape` | Alpha. Not reflected in the preview. |
| `cut` | boolean | ini `[printer] default_cut` | `--cut` | |
| `beep` | boolean | ini `[printer] default_beep` | `--beep` | |
| `eject` | integer 0–20 | `3` | `-e` | Lines fed after the cut. |

**Fonts:** `""` is the printer's built-in font (the size sliders are ignored).
Any other value must be a key under `[fonts]` in `webtick.ini` — the defaults
are `liberation-sans`, `liberation-sans-bold`, `liberation-sans-italic`,
`liberation-mono`, `liberation-mono-bold`, `liberation-serif`,
`liberation-serif-bold`, `ubuntu`, `ubuntu-bold`, `ubuntu-mono`, but check the
install's ini. A size only applies when its font is a TTF font.

**Value rules:**
- Use real JSON booleans (`true`/`false`) for boolean fields. Strings like `"yes"` work but aren't recommended.
- Integers outside their range are **silently clamped**: with the default ini, `"hsize": {"value": 99}` becomes 60.
- A string where a number is expected, a font/width/impl the ini doesn't allow, or a bad printer name is an error.
- `pixwidth` and integers may be written as numbers or numeric strings.
- Because the ini sets the allowed fonts, widths and impls, **a type file can become invalid if the ini changes** — re-validate after editing `webtick.ini`.

### Logos and images

| Mode | Behaviour |
|------|-----------|
| `editable` | The normal upload controls (file picker for the logo, drop zone for images). **`value` is ignored.** |
| `locked` | Uses the configured file(s). The UI lists the file names with a 🔒 and has no upload control. |
| `hidden` | Uses the configured file(s). Nothing is shown in the form. |

- Paths are absolute, or relative to **`[types] config_dir`**: `"assets/acme.png"` means `<config_dir>/assets/acme.png`.
- Files must exist and be png, jpg/jpeg, gif, bmp or webp. Otherwise the type fails to load.
- A locked or hidden `logo` with no `value` (or `""`) means **no logo**. Likewise `images` with no `value` (or `[]`) means **no images**.
- The preview gets these files through `asset.php`, which serves only files named by a locked/hidden `logo`/`images` field of that type. They show at the size they will print.
- `logosize`, `imagesep` and `imagename` are separate fields, so set their modes too. For example, hide `logosize` when the logo is fixed.

### Tokens

These are replaced at print time in `header`, `title`, `body`, `trailer` and `qrdata`, whether the text came from the config or the user:

| Token | Default output | Format key (`[tokens]`) |
|-------|----------------|-------------------------|
| `%DATE%` | `2026-12-02` | `date_format` |
| `%TIME%` | `14:05:09` | `time_format` |
| `%TIMESTAMP%` | `2026-12-02 14:05:09` | `timestamp_format` |
| `%UTCTIMESTAMP%` | `2026-12-02T19:05:09Z` (always UTC) | `utc_timestamp_format` |
| `%%` | `%` | |

Other `%...%` text is left unchanged. The server's clock and `[tokens] timezone`
decide what prints. The preview runs the same formats on the browser's clock.

### What the user ends up seeing

- A section (Content, Typography, Hardware, Finishing) is removed when **all** of its fields are hidden:
  - Content: `header hsize headerttf title tsize titlettf body size bodyttf trailer qrdata qrsize logo logosize images imagesep imagename`
  - Typography: `center new_text_render`
  - Hardware: `dest pixwidth impl landscape`
  - Finishing: `cut beep eject`
- The header, title and body boxes each group a text field, a size slider and a font select. The box disappears only when all three are hidden, so hide the size and font fields too for a clean form.
- The QR box groups `qrdata` and `qrsize`. The logo box groups `logo` and `logosize`. The images box groups `images`, `imagesep` and `imagename`.
- The printer name pill in the header, the sign-in pill (when auth is on) and the command preview above the Print button are always shown.

---

## Guide for writing a ticket type (for people and agents)

### Recipe

1. Read the install's `webtick.ini` (`[fonts]`, `[printer] widths`/`impls`, `[font_sizes]`, `[types] config_dir`) — those decide which values are allowed.
2. Choose an id (`^[a-z0-9_-]+$`) and create `<config_dir>/types/<id>.json`.
3. Write a `label`.
4. List **every field the user should not control** as `locked` (they should see it) or `hidden` (they shouldn't), with a `value`.
5. List the fields the user **fills in** as `editable`, adding `label`/`placeholder` in the user's own terms (e.g. `"label": "Claim #"`).
6. For a clean kiosk form, explicitly hide everything else, including the size/font companions of hidden text fields and the whole Hardware/Finishing groups. Unlisted fields are **editable**, not hidden.
7. Put any logo/image files under `<config_dir>/assets/` and reference them relative to `config_dir`.
8. Decide about `ui.output_log` (usually `false` for kiosks).
9. Validate (below), then check `index.php?type=<id>` in a browser.

### Validate

This loads every type the way the server does (using the install's
`webtick.ini`, found one directory above the webtick directory) and prints any errors:

```sh
php -r 'require "/var/www/webtick/lib/webtick.php";
  foreach (array_keys(list_types()) as $id) {
    try { load_type($id); echo "OK   $id\n"; }
    catch (ConfigError $e) { echo "FAIL $id: ", $e->getMessage(), "\n"; } }'
```

Sample failures:

```
FAIL a: Ticket type 'a': unknown field 'tittle'
FAIL b: Ticket type 'b': field 'cut' has invalid mode 'readonly'
FAIL c: Ticket type 'c', field 'logo': asset not found: assets/nope.png
FAIL d: Ticket type 'd', field 'hsize': invalid value "big"
FAIL e: Ticket type 'e', field 'headerttf': invalid value "nonexistent-font"
```

In the UI, a broken type appears in the dropdown as `<id> (invalid)` and opening it shows the error message.

### Strict checks (all errors)

- Top-level keys other than `label`, `ui`, `fields`
- `ui` keys other than `output_log`, or a non-boolean `output_log`
- Field keys not in the field reference above (typos are caught)
- Field settings other than `mode`, `value`, `label`, `placeholder`
- `mode` other than `editable`, `locked`, `hidden`
- Bad values (see *Value rules*), and missing or non-image asset files

### Pitfalls

- **Unlisted means editable.** Only listing the fields you care about leaves the rest open in the UI.
- **Hiding `header` alone doesn't hide its box** if `hsize`/`headerttf` are still editable. Hide all three.
- **Sizes need TTF fonts.** `hsize`/`tsize`/`size` do nothing with the native font (`""`).
- **Fonts, widths and impls come from the ini.** A value valid on one install may be invalid on another.
- **Editable logo/images ignore `value`.** To force a file, use `locked` or `hidden`.
- **`title` empty prints "Ticket".** Lock it to some text if that's not wanted.
- **Pinned URLs are not security.** Leave permissive types off kiosk installs.
- JSON has no comments. Put notes in a README next to the configs if needed.

### Examples

These assume the default `webtick.ini`.

**Everything editable (the free-form UI):**

```json
{ "label": "Custom (all fields editable)" }
```

**Kiosk coat check.** The user types only a claim number and optional notes:

```json
{
    "label": "Coat Check",
    "ui": { "output_log": false },
    "fields": {
        "header":    { "mode": "locked",   "value": "COAT CHECK" },
        "headerttf": { "mode": "hidden",   "value": "liberation-sans-bold" },
        "hsize":     { "mode": "hidden",   "value": 40 },
        "title":     { "mode": "editable", "label": "Claim #", "placeholder": "e.g. 42" },
        "titlettf":  { "mode": "hidden",   "value": "liberation-sans-bold" },
        "tsize":     { "mode": "hidden",   "value": 60 },
        "body":      { "mode": "editable", "label": "Notes", "placeholder": "Optional notes" },
        "bodyttf":   { "mode": "hidden" },
        "size":      { "mode": "hidden" },
        "trailer":   { "mode": "locked",   "value": "Issued %TIMESTAMP%" },
        "qrdata":    { "mode": "hidden" },
        "qrsize":    { "mode": "hidden" },
        "logo":      { "mode": "locked",   "value": "assets/example-logo.png" },
        "logosize":  { "mode": "hidden",   "value": 400 },
        "images":    { "mode": "hidden" },
        "imagesep":  { "mode": "hidden" },
        "imagename": { "mode": "hidden" },
        "center":    { "mode": "hidden",   "value": true },
        "new_text_render": { "mode": "hidden" },
        "dest":      { "mode": "hidden" },
        "pixwidth":  { "mode": "hidden" },
        "impl":      { "mode": "hidden" },
        "landscape": { "mode": "hidden" },
        "cut":       { "mode": "hidden",   "value": true },
        "beep":      { "mode": "hidden",   "value": false },
        "eject":     { "mode": "hidden" }
    }
}
```

**Free text on a fixed printer.** Content stays editable; printer and paper are fixed but visible:

```json
{
    "label": "Front Desk Notes",
    "fields": {
        "dest":      { "mode": "locked", "value": "frontdesk-58mm" },
        "pixwidth":  { "mode": "locked", "value": 384 },
        "impl":      { "mode": "hidden" },
        "landscape": { "mode": "hidden" },
        "trailer":   { "mode": "locked", "value": "Printed %DATE% %TIME%" }
    }
}
```

**Fixed images, with a user-supplied QR link:**

```json
{
    "label": "Wi-Fi Card",
    "fields": {
        "title":     { "mode": "locked",   "value": "Guest Wi-Fi" },
        "body":      { "mode": "editable", "label": "Network / password", "value": "SSID: guest\nPassword: " },
        "qrdata":    { "mode": "editable", "label": "Join link (QR)" },
        "images":    { "mode": "hidden",   "value": ["assets/wifi-icon.png"] },
        "imagesep":  { "mode": "hidden",   "value": true },
        "imagename": { "mode": "hidden" }
    }
}
```

---

## Usage

Open `index.php` in a browser (or a pinned `index.php?type=<id>` URL), fill in
the ticket content, adjust any options the type leaves editable, and click
**Print Ticket**. The preview panel shows a live receipt mockup and, after
printing, the full stdout/stderr from the print tool (unless the type hides the log).

## How it works

- `index.php` loads the ticket type, renders each field according to its mode,
  and runs a live JS preview. Submitting builds a `FormData` payload with the
  type id, the editable fields and any uploaded logo/images, and POSTs it to `print.php`.
- `print.php` loads the same type, takes locked/hidden values from the config
  (ignoring anything posted for them), re-validates and sanitizes the editable
  fields (whitelisted fonts/impls/widths from the ini, `escapeshellarg()`
  throughout, printer name regex, image uploads checked with `getimagesize()`),
  substitutes tokens, builds the `sysmatt.escpos.ticket.print` command line, and
  runs it via `proc_open()`, streaming the ticket body over stdin.
- The JSON response (`success`, `exit_code`, `stdout`, `stderr`) is shown in the UI.
- `asset.php` serves config-supplied logos/images to the preview.

## File layout

```
index.php               Form UI + live preview + AJAX submit
print.php               Server-side validation, type enforcement and print execution
asset.php               Serves a type's configured logo/images to the preview
lib/config.php          webtick.ini loader (with built-in fallback defaults)
lib/webtick.php         Field registry, ticket type loading/validation, tokens, command builder
webtick.ini.example     Documented config template — copy to ../webtick.ini
webtick.d.example/      Example ticket types + asset — copy to ../webtick.d
```

## Security notes

- `webtick.ini` and the types directory (`webtick.d/`) are expected to live
  outside the document root; don't move them inside a web-accessible directory.
- As defense in depth, also block `*.ini` files at the webserver regardless of
  where they live — this catches any config accidentally placed inside the
  docroot (yours or another app's). Nginx:

  ```nginx
  location ~* \.ini$ {
      deny all;
      return 404;
  }
  ```

  Apache equivalent, in a `.conf` or `.htaccess`:

  ```apache
  <FilesMatch "\.ini$">
      Require all denied
  </FilesMatch>
  ```
- Font paths, pixel widths, and graphics implementations are only ever chosen
  from the configured whitelists — arbitrary user input is never used as a
  file path or shell argument without `escapeshellarg()`.
- Ticket type ids are restricted to `[a-z0-9_-]`, so a type name can't point
  outside the types directory. `asset.php` serves only files that a type's
  config names.
- Uploaded images are validated with `getimagesize()` and an extension
  whitelist, saved under sanitized names in a private per-request temp
  directory, and deleted after each request.
- Locked/hidden fields are enforced in `print.php`, but pinned URLs are not
  access control — see [Choosing a type](#choosing-a-type-urls).

## Local testing

`webtick.ini` and `webtick.d/` are read from the directory *above* the repo, so
serve that parent directory:

```sh
cd /path/to/parent-of-webtick
cp webtick/webtick.ini.example webtick.ini
cp -r webtick/webtick.d.example webtick.d
php -S 127.0.0.1:8000 -t .
# open http://127.0.0.1:8000/webtick/?type=example-coat-check
```

To test without a printer, point `[tool] script_path` in that `webtick.ini` at a stub such as:

```python
import sys
print("ARGS:", sys.argv[1:])
print("STDIN:", repr(sys.stdin.read()))
```

The output log then shows the exact arguments and body that would be sent.

Post directly to check that locked fields can't be overridden:

```sh
curl -s http://127.0.0.1:8000/webtick/print.php \
  --form-string type=example-coat-check \
  --form-string header=OVERRIDE --form-string title=42
# header in the output is still "COAT CHECK"
```

## Known limitations / parking lot

- Pinned URLs are a convenience, not access control (see above).
- The preview approximates fonts and grayscale and doesn't model `landscape`. The QR code is drawn as a placeholder box.
- Planned templating beyond date/time tokens (QR built from other fields, auto-incrementing ticket numbers) is not built yet.
- No validation of user input (required fields, max lengths) yet.

## License

GPLv3 — see [LICENSE](LICENSE).
