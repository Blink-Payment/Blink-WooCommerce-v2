<?php

define( 'ABSPATH', __DIR__ . '/' );

$test_filters = array();

class WC_Payment_Gateway {
}

function plugin_dir_path( $file ) {
	return trailingslashit( dirname( $file ) );
}

function trailingslashit( $value ) {
	return rtrim( $value, '/\\' ) . '/';
}

function add_filter( $hook, $callback ) {
	global $test_filters;
	$test_filters[ $hook ][] = $callback;
}

function apply_filters( $hook, $value ) {
	global $test_filters;
	foreach ( isset( $test_filters[ $hook ] ) ? $test_filters[ $hook ] : array() as $callback ) {
		$value = $callback( $value );
	}
	return $value;
}

function apply_filters_deprecated( $hook, $args, $version, $replacement = '' ) {
	global $test_filters, $test_deprecated;
	if ( ! empty( $test_filters[ $hook ] ) ) {
		$test_deprecated[] = $hook;
	}
	return apply_filters( $hook, $args[0] );
}

function wp_strip_all_tags( $text ) {
	$text = preg_replace( '@<(script|style)[^>]*?>.*?</\\1>@si', '', $text );
	return trim( strip_tags( $text ) );
}

$test_styles = array();

function wp_register_style( $handle, $src, $deps = array(), $ver = false ) {
	global $test_styles;
	$test_styles[ $handle ] = array(
		'src'      => $src,
		'deps'     => $deps,
		'enqueued' => false,
		'inline'   => array(),
	);
}

function wp_enqueue_style( $handle ) {
	global $test_styles;
	$test_styles[ $handle ]['enqueued'] = true;
}

function wp_add_inline_style( $handle, $data ) {
	global $test_styles;
	$test_styles[ $handle ]['inline'][] = $data;
}

require_once dirname( __DIR__ ) . '/includes/helper.php';
require_once dirname( __DIR__ ) . '/includes/class-blink-pg-payment-gateway.php';

function blink_hf_assert( $condition, $message ) {
	if ( ! $condition ) {
		throw new RuntimeException( $message );
	}
}

// The CSS the gateway adds as the hosted-fields inline style, or '' when it adds none.
function blink_hf_print() {
	global $test_styles;
	$test_styles = array();
	$reflection  = new ReflectionClass( 'Blink_PG_Payment_Gateway' );
	$gateway     = $reflection->newInstanceWithoutConstructor();
	ob_start();
	$gateway->blink_enqueue_hostedfield_styles();
	blink_hf_assert( '' === ob_get_clean(), 'Nothing is echoed' );
	$handle = Blink_PG_Payment_Gateway::HOSTEDFIELD_STYLE_HANDLE;
	if ( empty( $test_styles[ $handle ] ) ) {
		return '';
	}
	return implode( "\n", $test_styles[ $handle ]['inline'] );
}

// Declarations of the first rule in $css whose selector is exactly $selector.
function blink_hf_rule( $css, $selector ) {
	if ( preg_match( '/(?:^|\}|\*\/)\s*' . preg_quote( $selector, '/' ) . '\s*\{([^}]*)\}/', $css, $match ) ) {
		return $match[1];
	}
	return null;
}

$tests = array(
	'adds hostedfields.css as an inline style with no file, after style.css' => function () {
		global $test_styles;
		$GLOBALS['test_filters'] = array();
		$output                  = blink_hf_print();
		$style                   = $test_styles[ Blink_PG_Payment_Gateway::HOSTEDFIELD_STYLE_HANDLE ];
		blink_hf_assert( 'blink-pg-hostedfields' === Blink_PG_Payment_Gateway::HOSTEDFIELD_STYLE_HANDLE, 'The checkout scripts pass #blink-pg-hostedfields-inline-css to the SDK' );
		blink_hf_assert( false === $style['src'], 'No stylesheet file: the SDK cannot read cssRules from another domain' );
		blink_hf_assert( $style['enqueued'], 'Style is enqueued' );
		blink_hf_assert( array( 'woocommerce_blink_payment_style' ) === $style['deps'], 'Prints after style.css' );
		blink_hf_assert( false !== strpos( $output, '.hostedfield-frame' ), 'Structural iframe rule is added' );
	},
	'iframe text uses system fonts at 16px' => function () {
		$GLOBALS['test_filters'] = array();
		$rule                    = blink_hf_rule( blink_hf_print(), '.hostedfield' );
		blink_hf_assert( null !== $rule, '.hostedfield rule exists' );
		blink_hf_assert( false !== strpos( $rule, '-apple-system' ), '.hostedfield uses the system font stack' );
		blink_hf_assert( false === stripos( $rule, 'Cabin' ), '.hostedfield does not ask for Cabin, which the iframe cannot load' );
		blink_hf_assert( false !== strpos( $rule, 'font-size: 16px' ), '.hostedfield text is 16px' );
	},
	'printed CSS leaves the field box to style.css' => function () {
		$GLOBALS['test_filters'] = array();
		$rule                    = blink_hf_rule( blink_hf_print(), '.hostedfield-wrapper' );
		blink_hf_assert( null !== $rule, '.hostedfield-wrapper rule exists' );
		preg_match_all( '/(?:^|;)\s*([a-z-]+)\s*:/', $rule, $matches );
		foreach ( $matches[1] as $property ) {
			blink_hf_assert( ! preg_match( '/^(border|padding|display|background)|radius/', $property ), ".hostedfield-wrapper must not set {$property}; it prints after style.css and would override it" );
		}
		blink_hf_assert( in_array( 'overflow', $matches[1], true ), 'Declarations were parsed' );
	},
	'blink_pg_hostedfield_css can add rules' => function () {
		$GLOBALS['test_filters'] = array();
		add_filter(
			'blink_pg_hostedfield_css',
			function ( $css ) {
				return $css . "\n.hostedfield { color: #222222; }";
			}
		);
		blink_hf_assert( false !== strpos( blink_hf_print(), '.hostedfield { color: #222222; }' ), 'Filtered rule is printed' );
	},
	'the old blink_hostedfield_css filter still works and is reported as deprecated' => function () {
		$GLOBALS['test_filters']    = array();
		$GLOBALS['test_deprecated'] = array();
		add_filter(
			'blink_hostedfield_css',
			function ( $css ) {
				return $css . "\n.hostedfield { color: #333333; }";
			}
		);
		blink_hf_assert( false !== strpos( blink_hf_print(), '.hostedfield { color: #333333; }' ), 'Old filter rule is printed' );
		blink_hf_assert( array( 'blink_hostedfield_css' ) === $GLOBALS['test_deprecated'], 'Old filter is reported as deprecated' );
	},
	'empty or non-string filter result adds no style' => function () {
		foreach ( array( '', '   ', null, false ) as $value ) {
			$GLOBALS['test_filters'] = array();
			add_filter(
				'blink_pg_hostedfield_css',
				function () use ( $value ) {
					return $value;
				}
			);
			blink_hf_assert( '' === blink_hf_print(), 'No style for ' . var_export( $value, true ) );
		}
	},
	'filtered CSS cannot close the style tag' => function () {
		$GLOBALS['test_filters'] = array();
		add_filter(
			'blink_pg_hostedfield_css',
			function ( $css ) {
				return $css . '</style><script>alert(1)</script>';
			}
		);
		$output = blink_hf_print();
		blink_hf_assert( false === stripos( $output, '<script' ), 'Script tag is stripped' );
		blink_hf_assert( false === stripos( $output, '</style>' ), 'Closing style tag is stripped' );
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
