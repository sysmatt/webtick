# WebTick

A small PHP web UI for printing ESC/POS tickets on CUPS printers. It builds a
command line for `sysmatt.escpos.ticket.print`, shows a live receipt preview,
and runs the print.

An install can define any number of **ticket types**: JSON files that set
field values ahead of time and decide which fields the user can edit, see
read-only, or not see at all. A type can be picked from a dropdown, or pinned
by URL so a kiosk shows only that ticket.

---

## Files

| File        | Purpose |
|-------------|---------|
| `index.php` | The UI and live preview. Renders each field by its mode in the chosen type. |
| `print.php` | Receives the form, loads the type, **uses config values for locked/hidden fields** (anything posted for them is ignored), substitutes tokens, runs the print tool. Returns JSON. |
| `asset.php` | Serves logos and images that a type's config names, so the browser preview can show them. Serves nothing else. |
| `lib.php`   | Shared code: field registry (`FIELDS`), font list, config loading and validation (`load_type`), tokens (`apply_tokens`), command builder (`build_command`). |
| `config/`   | Example configuration. A production install usually uses `/etc/webtick` instead (deployed with Ansible). |

Requirements: PHP 8+, CUPS (`lpstat`) for the printer list, and the print tool
at the path set in `webtick.json`.

---

## Configuration directory

WebTick uses the first of these that applies:

1. `$WEBTICK_CONFIG` environment variable (e.g. `SetEnv WEBTICK_CONFIG /srv/webtick` in Apache)
2. `/etc/webtick` if that directory exists
3. `./config` in this repo

The whole configuration comes from that one directory; directories are never mixed.

```
<config dir>/
  webtick.json          global settings (optional)
  types/<id>.json       one file per ticket type
  assets/               logos/images referenced by types (any name/location works)
```

The web server user must be able to read all of it.

### `webtick.json` (global settings)

Every key is optional and must be a string. Unknown keys are an error.

```json
{
    "tool_python":      "/usr/bin/python3",
    "tool_script":      "/opt/sage/local/platform/scripts/sysmatt.escpos.ticket.print",
    "default_type":     "custom",
    "default_printer":  "",
    "timezone":         "",
    "date_format":      "Y-m-d",
    "time_format":      "H:i:s",
    "timestamp_format": "Y-m-d H:i:s"
}
```

| Key | Meaning |
|-----|---------|
| `tool_python`, `tool_script` | The interpreter and print script that get run. |
| `default_type` | Type shown at plain `index.php`. Falls back to `custom`, then the first type alphabetically by label. |
| `default_printer` | Printer for any type that doesn't set `dest`. If empty, the first CUPS printer with "citizen" in its name, else the first printer, else `citizen-raw`. |
| `timezone` | e.g. `America/New_York`. Empty means the system timezone (`/etc/timezone` or `/etc/localtime`). PHP's own `date.timezone` setting is not used. |
| `*_format` | Formats for the tokens, using [PHP `date()` letters](https://www.php.net/manual/en/datetime.format.php). |

---

## Choosing a ticket type (URLs)

| URL | What the user sees |
|-----|--------------------|
| `index.php` | The default type, plus a dropdown to switch to any type. |
| `index.php?select=coat-check` | Same dropdown, with `coat-check` selected. Bookmarkable. |
| `index.php?type=coat-check` | **Pinned:** only `coat-check`, with no dropdown. An unknown id shows an error page instead of falling back to another type. |

> **Pinning is not access control.** Anyone who can reach the server can load
> other types or post to `print.php` with a different `type`. Locked/hidden
> values *are* enforced on the server, but if an install should not allow free
> printing, **don't deploy `custom.json`** (or any other permissive type) there.

---

## Ticket type files

### Basics

- One JSON file per type: `types/<id>.json`. The **file name is the id**: `types/coat-check.json` → `?type=coat-check`.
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
| `fields` | no | Settings per field. **Any field not listed stays editable with its built-in default**, so `{"label": "Custom"}` is a complete, fully editable type. |

Every setting inside a field is optional. `mode` defaults to `editable`.

### Modes

| Mode | In the UI | `value` means | Server |
|------|-----------|---------------|--------|
| `editable` | Normal control | The starting value | Uses what the user submitted (checked against the field's limits) |
| `locked` | Visible but read-only, with a 🔒 | The value that is always printed | Ignores anything submitted |
| `hidden` | Not shown | The value that is always printed | Ignores anything submitted |

A locked or hidden field with no `value` uses the built-in default. For
example, `"beep": {"mode": "hidden"}` means "never beep" and `"cut": {"mode": "hidden"}` means "always cut".

The receipt preview and command preview always show every value, hidden ones included.

### Field reference

Field keys match the form names and the print tool's options.

| Key | Type of `value` | Default | Tool option | Notes |
|-----|-----------------|---------|-------------|-------|
| `header` | string | `""` | `--header` | Large text above the title. Tokens. Omitted when empty. |
| `hsize` | integer 1–60 | `4` | `--hsize` | Only used when `headerttf` is a TTF font. |
| `headerttf` | font id | `""` | `--headerttf` | See font list. |
| `title` | string | `""` | positional | Tokens. Prints `Ticket` when empty. |
| `tsize` | integer 1–60 | `2` | `-T` | Only used with a TTF font. |
| `titlettf` | font id | `""` | `--titlettf` | |
| `body` | string (`\n` for new lines) | `""` | stdin | Multi-line. Tokens. |
| `size` | integer 1–60 | `1` | `-S` | Only used with a TTF font. |
| `bodyttf` | font id | `""` | `--bodyttf` | |
| `trailer` | string | `""` | `--trailer` | Small text in the footer, after the tool's own timestamp. Tokens. |
| `qrdata` | string | `""` | `--qrdata` | QR code content. Tokens. Omitted when empty. |
| `qrsize` | integer 1–16 | `6` | `--qrsize` | |
| `logo` | file path string | none | `--logo` | Printed at the very top. See *Logos and images*. |
| `logosize` | integer 16–832 | `300` | `--logomax` | The logo is shrunk to fit within this many pixels in both width and height. Never enlarged. |
| `images` | array of file path strings | none | `--image` (repeated) | Printed after the body. See *Logos and images*. |
| `imagesep` | boolean | `false` | `--imagesep` | Bar before each image. |
| `imagename` | boolean | `false` | `--imagename` | `[filename]` under each image. Uploads keep the user's file name, with unsafe characters replaced by `_` and `-2`, `-3`… added to duplicates. |
| `center` | boolean | `false` | `-C` | Center the header and title text. |
| `new_text_render` | boolean | `false` | `--new-text-render` | Alternative TTF renderer. |
| `dest` | string `[A-Za-z0-9_.-]+` | see `default_printer` | `-d` | CUPS queue name. It doesn't need to appear in `lpstat`. If it doesn't, it's added to the dropdown. |
| `pixwidth` | `576`, `384` or `832` | `576` | `-P` | Paper width in dots: 576 = 80 mm, 384 = 58 mm, 832 = 4 in. |
| `impl` | `"bitImageRaster"`, `"graphics"`, `"bitImageColumn"` | `"bitImageRaster"` | `--impl` | |
| `landscape` | boolean | `false` | `--landscape` | Alpha. Not reflected in the preview. |
| `cut` | boolean | `true` | `--cut` | |
| `beep` | boolean | `false` | `--beep` | |
| `eject` | integer 0–20 | `3` | `-e` | Lines fed after the cut. |

**Font ids:** `""` (the printer's built-in font; the size sliders are ignored),
`liberation-sans`, `liberation-sans-bold`, `liberation-sans-italic`,
`liberation-mono`, `liberation-mono-bold`, `liberation-serif`,
`liberation-serif-bold`, `ubuntu`, `ubuntu-bold`, `ubuntu-mono`. A size only
applies when its font is a TTF font. Native-font sizes are fixed by the printer.

**Value rules:**
- Use real JSON booleans (`true`/`false`) for boolean fields. Strings like `"yes"` work but aren't recommended.
- Integers outside their range are **silently clamped**: `"hsize": {"value": 99}` becomes 60.
- A string where a number is expected, an unknown font or impl, or a bad printer name is an error.
- `pixwidth` and integers may be written as numbers or numeric strings.

### Logos and images

| Mode | Behaviour |
|------|-----------|
| `editable` | The normal upload controls (file picker for the logo, drop zone for images). **`value` is ignored.** |
| `locked` | Uses the configured file(s). The UI lists the file names with a 🔒 and has no upload control. |
| `hidden` | Uses the configured file(s). Nothing is shown in the form. |

- Paths are absolute, or relative to the **config directory**: `"assets/acme.png"` means `<config dir>/assets/acme.png`.
- Files must exist and be png, jpg/jpeg, gif, bmp or webp. Otherwise the type fails to load.
- A locked or hidden `logo` with no `value` (or `""`) means **no logo**. Likewise `images` with no `value` (or `[]`) means **no images**.
- The preview shows these files for both locked and hidden, at the size they will print.
- The UI and the server treat `logosize`, `imagesep` and `imagename` as separate fields, so set their modes too. For example, hide `logosize` when the logo is fixed.

### Tokens

These are replaced at print time in `header`, `title`, `body`, `trailer` and `qrdata`, whether the text came from the config or the user:

| Token | Default output | Format key |
|-------|----------------|------------|
| `%DATE%` | `2026-12-02` | `date_format` |
| `%TIME%` | `14:05:09` | `time_format` |
| `%TIMESTAMP%` | `2026-12-02 14:05:09` | `timestamp_format` |
| `%%` | `%` | |

Other `%...%` text is left unchanged. The server's clock and timezone decide
what prints. The preview runs the same formats on the browser's clock.

### What the user ends up seeing

- A section (Content, Typography, Hardware, Finishing) is removed when **all** of its fields are hidden:
  - Content: `header hsize headerttf title tsize titlettf body size bodyttf trailer qrdata qrsize logo logosize images imagesep imagename`
  - Typography: `center new_text_render`
  - Hardware: `dest pixwidth impl landscape`
  - Finishing: `cut beep eject`
- The header, title and body boxes each group a text field, a size slider and a font select. The box disappears only when all three are hidden, so hide the size and font fields too for a clean form.
- The QR box groups `qrdata` and `qrsize`. The logo box groups `logo` and `logosize`. The images box groups `images`, `imagesep` and `imagename`.
- The printer name pill in the header and the command preview above the Print button are always shown.

---

## Guide for writing a ticket type (for people and agents)

### Recipe

1. Choose an id (`^[a-z0-9_-]+$`) and create `types/<id>.json`.
2. Write a `label`.
3. List **every field the user should not control** as `locked` (they should see it) or `hidden` (they shouldn't), with a `value`.
4. List the fields the user **fills in** as `editable`, adding `label`/`placeholder` in the user's own terms (e.g. `"label": "Claim #"`).
5. For a clean kiosk form, explicitly hide everything else, including the size/font companions of hidden text fields and the whole Hardware/Finishing groups. Unlisted fields are **editable**, not hidden.
6. Put any logo/image files in `assets/` and reference them relative to the config dir.
7. Decide about `ui.output_log` (usually `false` for kiosks).
8. Validate (below), then check `index.php?type=<id>` in a browser.

### Validate

This loads every type the way the server does and prints any errors:

```sh
WEBTICK_CONFIG=/etc/webtick php -r 'require "/path/to/webtick/lib.php";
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
- **Editable logo/images ignore `value`.** To force a file, use `locked` or `hidden`.
- **`title` empty prints "Ticket".** Lock it to some text if that's not wanted.
- **Pinned URLs are not security.** Leave permissive types off kiosk installs.
- JSON has no comments. Put notes in a README next to the configs if needed.

### Examples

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
        "beep":      { "mode": "hidden" },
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

## Local testing

```sh
WEBTICK_CONFIG=$PWD/config php -S 127.0.0.1:8000
# open http://127.0.0.1:8000/?type=example-coat-check
```

To test without a printer, copy `config/` somewhere, point `tool_script` in
the copy's `webtick.json` at a stub such as:

```python
import sys
print("ARGS:", sys.argv[1:])
print("STDIN:", repr(sys.stdin.read()))
```

and set `WEBTICK_CONFIG` to the copy. The output log then shows the exact arguments and body that would be sent.

Post directly to check that locked fields can't be overridden:

```sh
curl -s http://127.0.0.1:8000/print.php \
  --form-string type=example-coat-check \
  --form-string header=OVERRIDE --form-string title=42
# header in the output is still "COAT CHECK"
```

---

## Known limitations / parking lot

- Pinned URLs are a convenience, not access control (see above).
- The preview approximates fonts and grayscale and doesn't model `landscape`. The QR code is drawn as a placeholder box.
- Planned templating beyond date/time tokens (QR built from other fields, auto-incrementing ticket numbers) is not built yet.
- No validation of user input (required fields, max lengths) yet.
