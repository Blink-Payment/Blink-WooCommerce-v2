<?php
/**
 * Minimal 3DS challenge page template.
 *
 * Loaded by Blink_PG_3D_Secure::output_minimal_3ds_page(), which has already
 * sent the no-cache headers and registered the page's stylesheet.
 * $args['form'] (array|false) holds the bank's URL (action) and the hidden fields
 * (name => value) from Blink_PG_3D_Secure::parse_acs_form(), or false if missing.
 *
 * @package Blink_Payment_Gateway_For_WooCommerce
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

$blink_pg_3ds_form = isset( $args['form'] ) && is_array( $args['form'] ) && ! empty( $args['form']['action'] ) && ! empty( $args['form']['fields'] ) ? $args['form'] : false;
?>
<!DOCTYPE html>
<html <?php language_attributes(); ?>>
<head>
	<meta charset="<?php bloginfo( 'charset' ); ?>">
	<meta name="viewport" content="width=device-width, initial-scale=1">
	<title><?php esc_html_e( 'Complete verification', 'blink-payment-gateway-for-woocommerce' ); ?></title>
	<?php wp_print_styles( 'blink-pg-3ds-challenge' ); ?>
</head>
<body>
<?php if ( $blink_pg_3ds_form ) : ?>
	<div class="blink-3d-container">
		<div class="blink-loading"><?php esc_html_e( 'Processing...', 'blink-payment-gateway-for-woocommerce' ); ?></div>
		<form id="blink-3ds-form" method="post" action="<?php echo esc_url( $blink_pg_3ds_form['action'], array( 'https' ) ); ?>">
			<?php foreach ( $blink_pg_3ds_form['fields'] as $blink_pg_3ds_name => $blink_pg_3ds_value ) : ?>
				<input type="hidden" name="<?php echo esc_attr( $blink_pg_3ds_name ); ?>" value="<?php echo esc_attr( $blink_pg_3ds_value ); ?>">
			<?php endforeach; ?>
		</form>
	</div>
	<?php
	wp_print_inline_script_tag(
		"HTMLFormElement.prototype.submit.call( document.getElementById( 'blink-3ds-form' ) );"
	);
	?>
<?php else : ?>
	<div class="blink-error"><?php esc_html_e( 'Error: 3D Secure token not found.', 'blink-payment-gateway-for-woocommerce' ); ?></div>
	<p><a href="<?php echo esc_url( wc_get_checkout_url() ); ?>"><?php esc_html_e( 'Return to checkout', 'blink-payment-gateway-for-woocommerce' ); ?></a></p>
<?php endif; ?>
</body>
</html>