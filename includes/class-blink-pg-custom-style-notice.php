<?php
/**
 * Admin notice for stores that used the Custom Style setting removed in 1.4.4.
 *
 * @package Blink_Payment_Gateway_For_WooCommerce
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit; // Exit if accessed directly.
}

/**
 * Shows the CSS saved in the old Custom Style setting, which the plugin no longer
 * outputs, so the merchant can copy it into Additional CSS.
 *
 * The saved value is kept (not migrated or deleted) so a rollback to 1.4.3 still
 * applies it.
 */
class Blink_PG_Custom_Style_Notice {

	/**
	 * Gateway settings option that holds the old custom_style value.
	 */
	const SETTINGS_OPTION = 'woocommerce_blink_settings';

	/**
	 * User meta set when a user dismisses the notice.
	 */
	const DISMISSED_META = 'blink_pg_custom_style_notice_dismissed';

	/**
	 * Action name for dismissing the notice, used for admin-post and its nonce.
	 */
	const DISMISS_ACTION = 'blink_pg_dismiss_custom_style_notice';

	/**
	 * Admin screens the notice appears on.
	 */
	const SCREENS = array( 'dashboard', 'plugins', 'woocommerce_page_wc-settings' );

	/**
	 * Register the notice and its dismiss handler.
	 *
	 * @return void
	 */
	public static function init() {
		add_action( 'admin_notices', array( __CLASS__, 'render' ) );
		add_action( 'admin_post_' . self::DISMISS_ACTION, array( __CLASS__, 'dismiss' ) );
	}

	/**
	 * The CSS saved in the old Custom Style setting.
	 *
	 * @return string Saved CSS, or '' when there is none.
	 */
	public static function get_saved_css() {
		$settings = get_option( self::SETTINGS_OPTION, array() );
		if ( ! is_array( $settings ) || ! isset( $settings['custom_style'] ) || ! is_string( $settings['custom_style'] ) ) {
			return '';
		}
		return trim( $settings['custom_style'] );
	}

	/**
	 * Whether the current user should see the notice on the current screen.
	 *
	 * @return bool
	 */
	public static function should_show() {
		if ( ! current_user_can( 'manage_woocommerce' ) || '' === self::get_saved_css() ) {
			return false;
		}
		if ( get_user_meta( get_current_user_id(), self::DISMISSED_META, true ) ) {
			return false;
		}
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		return $screen && in_array( $screen->id, self::SCREENS, true );
	}

	/**
	 * Output the notice.
	 *
	 * @return void
	 */
	public static function render() {
		if ( ! self::should_show() ) {
			return;
		}

		$dismiss_url = wp_nonce_url( admin_url( 'admin-post.php?action=' . self::DISMISS_ACTION ), self::DISMISS_ACTION );
		?>
		<div class="notice notice-warning blink-pg-custom-style-notice">
			<p><strong><?php esc_html_e( 'Blink: your Custom Style CSS no longer applies', 'blink-payment-gateway-for-woocommerce' ); ?></strong></p>
			<p><?php esc_html_e( 'Blink 1.4.4 removed the Custom Style setting, so the CSS below is no longer added to your checkout. To keep it, copy it into Appearance › Customise › Additional CSS (in a block theme, Appearance › Editor › Styles › Additional CSS).', 'blink-payment-gateway-for-woocommerce' ); ?></p>
			<p>
				<label for="blink-pg-custom-style-css"><?php esc_html_e( 'Your saved Custom Style CSS:', 'blink-payment-gateway-for-woocommerce' ); ?></label><br />
				<textarea id="blink-pg-custom-style-css" class="large-text code" rows="6" readonly="readonly"><?php echo esc_textarea( self::get_saved_css() ); ?></textarea>
			</p>
			<p>
				<?php if ( ! wp_is_block_theme() && current_user_can( 'edit_css' ) ) : ?>
					<a class="button button-primary" href="<?php echo esc_url( admin_url( 'customize.php?autofocus[section]=custom_css' ) ); ?>"><?php esc_html_e( 'Open Additional CSS', 'blink-payment-gateway-for-woocommerce' ); ?></a>
				<?php endif; ?>
				<a class="button" href="<?php echo esc_url( $dismiss_url ); ?>"><?php esc_html_e( 'I have copied it, dismiss', 'blink-payment-gateway-for-woocommerce' ); ?></a>
			</p>
		</div>
		<?php
	}

	/**
	 * Dismiss the notice for the current user, then go back.
	 *
	 * @return void
	 */
	public static function dismiss() {
		check_admin_referer( self::DISMISS_ACTION );
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to do that.', 'blink-payment-gateway-for-woocommerce' ), 403 );
		}

		update_user_meta( get_current_user_id(), self::DISMISSED_META, 1 );

		$back = wp_get_referer();
		wp_safe_redirect( $back ? $back : admin_url() );
		exit;
	}
}
