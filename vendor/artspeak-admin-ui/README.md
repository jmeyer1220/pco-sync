# ArtSpeak Admin UI (`asp-`)

Shared WordPress admin chrome for ArtSpeak plugins: tokens, CSS, a small JS helper, and PHP components (`ArtSpeak\Framework\UI\*`).

Open `assets/preview.html` in a browser to see every piece. Token and piece reference: [`docs/plugin-ui.md`](docs/plugin-ui.md).

## Contents

| Path | What |
|------|------|
| `assets/css/plugin-ui.css` | Tokens and pieces, scoped to `.asp-app` |
| `assets/js/plugin-ui.js` | Live filter for rule lists (`#asp-rules-filter`); fallback for `command`/`commandfor` on dialogs in browsers without invoker commands |
| `assets/preview.html` | Static preview of all pieces |
| `ui/load.php` | Requires every PHP component |
| `ui/components/*.php` | `Button`, `ChoiceField`, `Dialog`, `Diff`, `Progress`, `Table`, `Panel`, `Tabs`, `Tab`, `Section`, `FieldGroup`, `SelectField`, `TextField`, `ToggleField` |

## Use in a plugin

Copy (vendor) this repo into your plugin, for example at `vendor/artspeak-admin-ui/`. Define the two constants the components use to find assets, then load and enqueue:

```php
define( 'ARTSPEAK_FRAMEWORK_PATH', plugin_dir_path( __FILE__ ) . 'vendor/artspeak-admin-ui/' );
define( 'ARTSPEAK_FRAMEWORK_URL', plugin_dir_url( __FILE__ ) . 'vendor/artspeak-admin-ui/' );

require_once ARTSPEAK_FRAMEWORK_PATH . 'ui/load.php';

add_action( 'admin_enqueue_scripts', array( \ArtSpeak\Framework\UI\Panel::class, 'enqueue' ) );
```

Assets load on admin pages whose hook contains `artspeak`. Override with the `artspeak_ui_enqueue` and `artspeak_ui_active` filters.

## Rules

- Change pieces here first, then re-copy into consuming plugins. Do not edit vendored copies.
- If a piece is missing, add it here and to `plugin-ui.css`. Do not write one-off admin styles.
- Each admin screen is its own `admin.php?page=` route with its own saves. The masthead is navigation, not a view switcher.

## Secrets

Use `TextField::render( array( 'type' => 'password', 'saved' => $has_secret, ... ) )`. It never prints a saved value (the value attribute is always empty); when `saved` is true the placeholder reads "Saved. Leave blank to keep." On save, call `TextField::keep_or_replace( $submitted, $existing, $clear )` so a blank submit keeps the secret.

## Tests

`php tests/render-test.php` (plain PHP, WordPress escaping functions stubbed).

## License

GPL-2.0-or-later. See [LICENSE](LICENSE).
