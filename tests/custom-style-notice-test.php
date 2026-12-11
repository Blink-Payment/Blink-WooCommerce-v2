<?php

define( 'ABSPATH', __DIR__ . '/' );

$test_options     = array();
$test_user_meta   = array();
$test_caps        = array();
$test_screen      = 'dashboard';
$test_block_theme = false;
$test_nonce_ok    = true;
$test_actions     = array();

class Blink_Notice_Test_Redirect extends Exception {
}

function get_option( $name, $default = false ) {
	global $test_options;
	return array_key_exists( $name, $test_options ) ? $test_options[ $name ] : $default;
}

function current_user_can( $cap ) {
	global $test_caps;
	return in_array( $cap, $test_caps, true );
}

function get_current_user_id() {
	return 7;
}

function get_user_meta( $user_id, $key, $single = false ) {
	global $test_user_meta;
	return isset( $test_user_meta[ $user_id ][ $key ] ) ? $test_user_meta[ $user_id ][ $key ] : '';
}

function update_user_meta( $user_id, $key, $value ) {
	global $test_user_meta;
	$test_user_meta[ $user_id ][ $key ] = $value;
	return true;
}

function get_current_screen() {
	global $test_screen;
	return $test_screen ? (object) array( 'id' => $test_screen ) : null;
}

function add_action( $hook, $callback ) {
	global $test_actions;
	$test_actions[ $hook ] = $callback;
}

function esc_html_e( $text, $domain = null ) {
	echo htmlspecialchars( $text, ENT_QUOTES );
}

function esc_html__( $text, $domain = null ) {
	return htmlspecialchars( $text, ENT_QUOTES );
}

function esc_textarea( $text ) {
	return htmlspecialchars( $text, ENT_QUOTES );
}

function esc_url( $url ) {
	return htmlspecialchars( $url, ENT_QUOTES );
}

function admin_url( $path = '' ) {
	return 'https://example.com/wp-admin/' . $path;
}

function wp_nonce_url( $url, $action ) {
	return $url . '&_wpnonce=nonce-' . $action;
}

function wp_is_block_theme() {
	global $test_block_theme;
	return $test_block_theme;
}

function check_admin_referer( $action ) {
	global $test_nonce_ok;
	if ( ! $test_nonce_ok ) {
		throw new RuntimeException( 'nonce failed' );
	}
	return 1;
}

function wp_die( $message, $code = null ) {
	throw new RuntimeException( 'wp_die: ' . $message );
}

function wp_get_referer() {
	return 'https://example.com/wp-admin/plugins.php';
}

function wp_safe_redirect( $url ) {
	throw new Blink_Notice_Test_Redirect( $url );
}

require_once dirname( __DIR__ ) . '/includes/class-blink-pg-custom-style-notice.php';

function blink_notice_assert( $condition, $message ) {
	if ( ! $condition ) {
		throw new RuntimeException( $message );
	}
}

function blink_notice_reset( $css = '.blink { color: red; }' ) {
	global $test_options, $test_user_meta, $test_caps, $test_screen, $test_block_theme, $test_nonce_ok;
	$test_options     = array( 'woocommerce_blink_settings' => array( 'custom_style' => $css ) );
	$test_user_meta   = array();
	$test_caps        = array( 'manage_woocommerce', 'edit_css' );
	$test_screen      = 'dashboard';
	$test_block_theme = false;
	$test_nonce_ok    = true;
}

function blink_notice_html() {
	ob_start();
	Blink_PG_Custom_Style_Notice::render();
	return ob_get_clean();
}

$tests = array(
	'init hooks the notice and its dismiss action' => function () {
		global $test_actions;
		Blink_PG_Custom_Style_Notice::init();
		blink_notice_assert( isset( $test_actions['admin_notices'] ), 'admin_notices hooked.' );
		blink_notice_assert( isset( $test_actions['admin_post_blink_pg_dismiss_custom_style_notice'] ), 'Dismiss action hooked.' );
	},
	'a store manager with saved CSS sees it, escaped, in a read-only box' => function () {
		blink_notice_reset( '.a > .b { content: "</textarea><script>x</script>"; }' );
		$html = blink_notice_html();
		blink_notice_assert( false !== strpos( $html, 'readonly="readonly"' ), 'Read-only box.' );
		blink_notice_assert( false !== strpos( $html, '.a &gt; .b { content: &quot;&lt;/textarea&gt;&lt;script&gt;x&lt;/script&gt;&quot;; }' ), 'CSS is escaped.' );
		blink_notice_assert( false === strpos( $html, '<script>' ), 'No raw script tag.' );
		blink_notice_assert( false !== strpos( $html, 'Appearance › Customise › Additional CSS' ), 'Recovery steps for a classic theme.' );
		blink_notice_assert( false !== strpos( $html, 'Appearance › Editor › Styles › Additional CSS' ), 'Recovery steps for a block theme.' );
		blink_notice_assert( false !== strpos( $html, 'customize.php?autofocus[section]=custom_css' ), 'Link to Additional CSS.' );
		blink_notice_assert( false !== strpos( $html, '_wpnonce=nonce-blink_pg_dismiss_custom_style_notice' ), 'Dismiss link has a nonce.' );
	},
	'a block theme gets no Customiser link' => function () {
		global $test_block_theme;
		blink_notice_reset();
		$test_block_theme = true;
		blink_notice_assert( false === strpos( blink_notice_html(), 'customize.php' ), 'No Customiser link.' );
	},
	'no notice without saved CSS' => function () {
		global $test_options;
		blink_notice_reset( "  \n" );
		blink_notice_assert( '' === blink_notice_html(), 'Blank CSS.' );
		$test_options = array( 'woocommerce_blink_settings' => array( 'enabled' => 'yes' ) );
		blink_notice_assert( '' === blink_notice_html(), 'No custom_style key.' );
		$test_options = array();
		blink_notice_assert( '' === blink_notice_html(), 'No settings.' );
	},
	'no notice for a user who cannot manage WooCommerce' => function () {
		global $test_caps;
		blink_notice_reset();
		$test_caps = array( 'edit_posts' );
		blink_notice_assert( '' === blink_notice_html(), 'Hidden.' );
	},
	'no notice on other admin screens' => function () {
		global $test_screen;
		blink_notice_reset();
		$test_screen = 'edit-post';
		blink_notice_assert( '' === blink_notice_html(), 'Hidden on the posts list.' );
		$test_screen = 'woocommerce_page_wc-settings';
		blink_notice_assert( '' !== blink_notice_html(), 'Shown on WooCommerce settings.' );
		$test_screen = 'plugins';
		blink_notice_assert( '' !== blink_notice_html(), 'Shown on Plugins.' );
	},
	'dismissing hides it for that user and keeps the saved CSS' => function () {
		global $test_options;
		blink_notice_reset();
		try {
			Blink_PG_Custom_Style_Notice::dismiss();
			throw new RuntimeException( 'Expected a redirect.' );
		} catch ( Blink_Notice_Test_Redirect $redirect ) {
			blink_notice_assert( 'https://example.com/wp-admin/plugins.php' === $redirect->getMessage(), 'Goes back.' );
		}
		blink_notice_assert( '' === blink_notice_html(), 'Hidden after dismissal.' );
		blink_notice_assert( '.blink { color: red; }' === $test_options['woocommerce_blink_settings']['custom_style'], 'Saved CSS kept for rollback.' );
	},
	'dismissing needs a valid nonce and the capability' => function () {
		global $test_nonce_ok, $test_caps, $test_user_meta;
		blink_notice_reset();
		$test_nonce_ok = false;
		try {
			Blink_PG_Custom_Style_Notice::dismiss();
		} catch ( RuntimeException $error ) {
			blink_notice_assert( 'nonce failed' === $error->getMessage(), 'Nonce checked.' );
		}
		blink_notice_assert( array() === $test_user_meta, 'Not dismissed without a nonce.' );

		$test_nonce_ok = true;
		$test_caps     = array();
		try {
			Blink_PG_Custom_Style_Notice::dismiss();
		} catch ( RuntimeException $error ) {
			blink_notice_assert( 0 === strpos( $error->getMessage(), 'wp_die' ), 'Capability checked.' );
		}
		blink_notice_assert( array() === $test_user_meta, 'Not dismissed without the capability.' );
	},
);

$failures = 0;
foreach ( $tests as $name => $test ) {
	try {
		$test();
		echo "PASS: {$name}\n";
	} catch ( Throwable $error ) {
		++$failures;
		fwrite( STDERR, "FAIL: {$name} - {$error->getMessage()}\n" );
	}
}

echo count( $tests ) . ' tests, ' . $failures . " failures\n";
exit( 0 === $failures ? 0 : 1 );
