<?php
/**
 * Render tests for the PHP components, plain PHP (no WordPress). Run: php tests/render-test.php
 */
declare( strict_types=1 );

define( 'ABSPATH', __DIR__ . '/' );
function esc_attr( $s ) { return htmlspecialchars( (string) $s, ENT_QUOTES, 'UTF-8' ); }
function esc_html( $s ) { return htmlspecialchars( (string) $s, ENT_QUOTES, 'UTF-8' ); }
function esc_textarea( $s ) { return htmlspecialchars( (string) $s, ENT_QUOTES, 'UTF-8' ); }
function esc_url( $s ) { return (string) $s; }
function __( $s, $d = '' ) { return $s; }
function selected( $a, $b, $echo = true ) { return (string) $a === (string) $b ? ' selected="selected"' : ''; }
require __DIR__ . '/../ui/load.php';

use ArtSpeak\Framework\UI\{TextField, Button, ChoiceField, Table, Progress, Diff, Dialog};

$pass = 0; $fail = 0;
function ok( string $name, bool $cond ): void { global $pass, $fail; if ( $cond ) { $pass++; echo "PASS $name\n"; } else { $fail++; echo "FAIL $name\n"; } }
function out( callable $fn ): string { ob_start(); $fn(); return (string) ob_get_clean(); }

$secret = 'pco_secret_DO_NOT_PRINT_123';
$h = out( fn() => TextField::render( array( 'type' => 'password', 'id' => 's', 'name' => 'o[secret]', 'value' => $secret, 'saved' => true ) ) );
ok( 'password: saved value never printed', ! str_contains( $h, $secret ) );
ok( 'password: value attribute empty', str_contains( $h, 'value=""' ) );
ok( 'password: type password, autocomplete new-password', str_contains( $h, 'type="password"' ) && str_contains( $h, 'autocomplete="new-password"' ) );
ok( 'password: saved placeholder says leave blank to keep', str_contains( $h, 'Leave blank to keep' ) && str_contains( $h, 'data-saved="1"' ) );
$h = out( fn() => TextField::render( array( 'type' => 'password', 'name' => 'x' ) ) );
ok( 'password: unsaved has no placeholder', ! str_contains( $h, 'placeholder' ) && str_contains( $h, 'data-saved="0"' ) );
ok( 'keep_or_replace: blank keeps', TextField::keep_or_replace( '', 'old' ) === 'old' );
ok( 'keep_or_replace: whitespace keeps', TextField::keep_or_replace( "  ", 'old' ) === 'old' );
ok( 'keep_or_replace: new replaces (trimmed)', TextField::keep_or_replace( ' new ', 'old' ) === 'new' );
ok( 'keep_or_replace: clear empties', TextField::keep_or_replace( 'new', 'old', true ) === '' );
ok( 'keep_or_replace: non-string keeps', TextField::keep_or_replace( null, 'old' ) === 'old' );
$h = out( fn() => TextField::render( array( 'type' => 'text', 'value' => 'a"b' ) ) );
ok( 'text: unchanged behaviour, escaped value', str_contains( $h, 'value="a&quot;b"' ) );

$h = out( fn() => Button::render( array( 'label' => 'Sync now', 'name' => 'do', 'value' => 'sync' ) ) );
ok( 'button: submit primary', str_contains( $h, 'class="asp-btn"' ) && str_contains( $h, 'type="submit"' ) && str_contains( $h, 'name="do"' ) );
$h = out( fn() => Button::render( array( 'label' => 'Delete', 'variant' => 'danger', 'type' => 'button', 'command' => 'show-modal', 'commandfor' => 'd1' ) ) );
ok( 'button: danger with invoker attrs', str_contains( $h, 'asp-btn--danger' ) && str_contains( $h, 'command="show-modal"' ) && str_contains( $h, 'commandfor="d1"' ) && str_contains( $h, 'type="button"' ) );
$h = out( fn() => Button::render( array( 'label' => 'Add', 'href' => 'admin.php?page=x', 'disabled' => true, 'variant' => 'quiet' ) ) );
ok( 'button: link, disabled via aria', str_starts_with( $h, '<a class="asp-btn asp-btn--quiet"' ) && str_contains( $h, 'aria-disabled="true"' ) );
$h = out( fn() => Button::render( array( 'label' => '<b>x</b>' ) ) );
ok( 'button: label escaped', str_contains( $h, '&lt;b&gt;' ) );

$h = out( fn() => ChoiceField::render( array( 'name' => 'c', 'label' => 'Trash missing', 'hint' => 'Never deletes', 'danger' => true, 'checked' => true ) ) );
ok( 'choice: danger, checked, hint', str_contains( $h, 'asp-choice is-danger' ) && str_contains( $h, ' checked' ) && str_contains( $h, 'asp-choice__hint' ) );
$h = out( fn() => ChoiceField::render( array( 'type' => 'radio', 'name' => 'r', 'value' => 'a', 'label' => 'A' ) ) );
ok( 'choice: radio', str_contains( $h, 'type="radio"' ) && str_contains( $h, 'value="a"' ) );

$h = out( fn() => Table::render( array( 'when' => 'When', 'n' => array( 'label' => 'Created', 'num' => true ), 'k' => array( 'label' => 'Trigger', 'mono' => true ) ), array( array( 'when' => '<now>', 'n' => 3, 'k' => 'webhook' ) ) ) );
ok( 'table: header, num, mono, escaped', str_contains( $h, '<th scope="col" class="is-num">Created</th>' ) && str_contains( $h, '<td class="is-num">3</td>' ) && str_contains( $h, 'asp-table__mono' ) && str_contains( $h, '&lt;now&gt;' ) );
$h = out( fn() => Table::render( array( 'a' => 'A' ), array(), 'No runs yet.' ) );
ok( 'table: empty state', $h === '<p class="asp-empty">No runs yet.</p>' );

$h = out( fn() => Progress::render( array( 'label' => 'Syncing', 'value' => 30, 'max' => 60, 'live' => true ) ) );
ok( 'progress: determinate', str_contains( $h, 'max="60" value="30"' ) && str_contains( $h, '50%' ) && str_contains( $h, 'role="status"' ) );
$h = out( fn() => Progress::render( array( 'label' => 'Waiting' ) ) );
ok( 'progress: indeterminate has no value attribute', str_contains( $h, '<progress class="asp-progress__bar" aria-label="Waiting"></progress>' ) );
$h = out( fn() => Progress::render( array( 'label' => 'x', 'value' => 99, 'max' => 10 ) ) );
ok( 'progress: clamps over max', str_contains( $h, 'value="10"' ) && str_contains( $h, '100%' ) );

$h = out( fn() => Diff::render( 'Old <title>', 'New title' ) );
ok( 'diff: del arrow ins, escaped', str_contains( $h, '<del>Old &lt;title&gt;</del>' ) && str_contains( $h, 'asp-diff__arrow' ) && str_contains( $h, '<ins>New title</ins>' ) );
$h = out( fn() => Diff::render( '', 'Created' ) );
ok( 'diff: insert only has no arrow', ! str_contains( $h, 'arrow' ) );

$h = out( function () { Dialog::open( 'confirm-cleanup', array( 'title' => 'Turn on cleanup?', 'danger' => true ) ); Dialog::actions_open(); Dialog::actions_close(); Dialog::close(); } );
ok( 'dialog: native dialog, labelled, danger', str_contains( $h, '<dialog class="asp-dialog is-danger" id="confirm-cleanup" closedby="closerequest" aria-labelledby="confirm-cleanup-title">' ) && str_contains( $h, 'id="confirm-cleanup-title"' ) && str_ends_with( $h, '</div></dialog>' ) );
$h = out( function () { Dialog::open( 'x', array( 'closedby' => 'bogus' ) ); Dialog::close(); } );
ok( 'dialog: invalid closedby falls back', str_contains( $h, 'closedby="closerequest"' ) );

echo "\n$pass passed, $fail failed\n";
exit( $fail ? 1 : 0 );
