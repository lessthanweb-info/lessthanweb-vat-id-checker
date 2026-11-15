<?php
namespace lessthanweb\Vat_ID_Checker\Admin;

/**
 * Enqueues the admin UI assets on the plugin and order screens.
 *
 * @author	lessthanweb
 * @package	lessthanweb_VAT_ID_Checker
 * @since	1.0.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Admin asset registration.
 */
class Assets {
	/**
	 * Register the admin asset hook.
	 *
	 * @return	void
	 * @since	1.0.0
	 */
	public function __construct() {
		// Limit the assets to the plugin's settings page.
		add_action( 'admin_enqueue_scripts', [ $this, 'enqueue_admin_assets' ] );
	}

	/**
	 * Enqueue local CSS and JavaScript for plugin and order screens.
	 *
	 * @param	string	$hook_suffix	The current admin page hook.
	 * @return	void
	 * @since	1.0.0
	 */
	public function enqueue_admin_assets( string $hook_suffix ): void {
		$is_settings_screen = $hook_suffix === 'woocommerce_page_lessthanweb-vat-id-checker';
		$current_screen = get_current_screen();
		$is_order_screen = $current_screen && in_array( $current_screen->id, [ 'shop_order', 'woocommerce_page_wc-orders' ], true );

		if ( ! $is_settings_screen && ! $is_order_screen ) {
			return;
		}

		// Keep order-specific styles out of the settings screen and other admin pages.
		if ( $is_order_screen ) {
			wp_enqueue_style( 'lessthanweb-vat-id-checker-order', \LESSTHANWEB_VAT_ID_CHECKER_URL . 'assets/admin/css/order.css', [], \LESSTHANWEB_VAT_ID_CHECKER_VERSION );
		}

		// Keep the plugin settings styles limited to the plugin's own page.
		if ( $is_settings_screen ) {
			wp_enqueue_style( 'lessthanweb-vat-id-checker-pico', \LESSTHANWEB_VAT_ID_CHECKER_URL . 'assets/admin/css/pico.conditional.yellow.min.css', [], \LESSTHANWEB_VAT_ID_CHECKER_VERSION );
			wp_enqueue_style( 'lessthanweb-vat-id-checker-admin', \LESSTHANWEB_VAT_ID_CHECKER_URL . 'assets/admin/css/style.css', [ 'lessthanweb-vat-id-checker-pico' ], \LESSTHANWEB_VAT_ID_CHECKER_VERSION );
		}

		// Use the registered jQuery on both settings and order screens.
		wp_enqueue_script( 'lessthanweb-vat-id-checker-admin', \LESSTHANWEB_VAT_ID_CHECKER_URL . 'assets/admin/js/functions.js', [ 'jquery' ], \LESSTHANWEB_VAT_ID_CHECKER_VERSION, true );
	}
}
