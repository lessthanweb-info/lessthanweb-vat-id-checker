<?php
/**
 * Plugin Name: lessthanweb VAT ID Checker
 * Plugin URI: https://www.lessthanweb.com/product/vat-id-checker/
 * Description: Verify customer VAT IDs at checkout and in My Account using the European Commission's VIES service.
 * Version: 1.1.0
 * Requires at least: 6.8
 * Requires PHP: 8.3
 * Requires Plugins: woocommerce
 * WC requires at least: 8.9
 * WC tested up to: 11.2
 * Author: lessthanweb
 * Author URI: https://www.lessthanweb.com
 * Text Domain: lessthanweb-vat-id-checker
 * License: GPL v2 or later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 *
 * @package	lessthanweb_VAT_ID_Checker
 */

namespace lessthanweb\Vat_ID_Checker;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Plugin version, used to identify this release and version its assets.
 *
 * @since	1.0.0
 */
define( 'LESSTHANWEB_VAT_ID_CHECKER_VERSION', '1.1.0' );

/**
 * Absolute path to the main plugin file.
 *
 * @since	1.0.0
 */
define( 'LESSTHANWEB_VAT_ID_CHECKER_FILE', __FILE__ );

/**
 * Absolute plugin directory path for loading local files.
 *
 * @since	1.0.0
 */
define( 'LESSTHANWEB_VAT_ID_CHECKER_DIR', plugin_dir_path( __FILE__ ) );
define( 'LESSTHANWEB_VAT_ID_CHECKER_PLUGIN_FILENAME', basename( __FILE__ ) );

/**
 * Plugin URL for enqueueing local assets.
 *
 * @since	1.0.0
 */
define( 'LESSTHANWEB_VAT_ID_CHECKER_URL', plugin_dir_url( __FILE__ ) );

/**
 * WordPress option name for plugin settings.
 *
 * @since	1.0.0
 */
define( 'LESSTHANWEB_VAT_ID_CHECKER_SETTINGS_OPTION', 'lessthanweb_vat_id_checker_settings' );

/**
 * Register the class loader before initializing any plugin components.
 *
 * @since	1.0.0
 */
require_once LESSTHANWEB_VAT_ID_CHECKER_DIR . 'autoload.php';

use lessthanweb\Vat_ID_Checker\WC;

/**
 * Main plugin class.
 */
class lessthanweb_Vat_ID_Checker {
	/**
	 * Initialize the plugin's main components.
	 *
	 * @return	void
	 * @since	1.0.0
	 */
	public function __construct() {
		// Share one option-backed logger across the admin page and its UI.
		$logger = new Core\Logger();
		$verification_stats = new Core\Verification_Stats( $logger );
		$admin_components = new Admin\UI\Components( $logger, $verification_stats );
		$field_definitions = new Core\Fields();
		$vies_client = new Core\Vies_Client( $logger );
		$persistence = new Core\Vat_ID_Persistence( $logger );
		$tax_exemption_policy = new Core\Tax_Exemption_Policy( $logger );

		new Admin\Page( $admin_components, $field_definitions, $logger );
		new Admin\Assets();
		new Admin\Invoice_Integrations();
		new Admin\Order_Details( $field_definitions, $vies_client, $persistence, $logger );
		new Admin\Order_Totals();
		new Admin\Privacy( $persistence );
		new Checkout\Classic_Checkout( $field_definitions, $tax_exemption_policy, $vies_client, $persistence, $logger );
		new Checkout\Blocks_Checkout( $field_definitions, $tax_exemption_policy, $vies_client, $persistence, $logger );
		new Account\My_Account( $field_definitions, $vies_client, $persistence );
	}
}

/**
 * Register HPOS compatibility before WooCommerce fires before_woocommerce_init.
 *
 */
new WC\Support();

/**
 * Start the main plugin class before WooCommerce initializes its checkout APIs.
 */
add_action(
	'plugins_loaded',
	static function (): void {
		// Keep plugin initialization in one place for future feature steps.
		new lessthanweb_Vat_ID_Checker();
	},
	10
);

/**
 * Explain the WooCommerce dependency if it is unavailable.
 */
add_action(
	'admin_notices',
	static function (): void {
		// Avoid rendering a menu that cannot attach to WooCommerce.
		if ( class_exists( 'WooCommerce' ) ) {
			return;
		}

		echo '<div class="notice notice-error"><p>' . esc_html__( 'lessthanweb VAT ID Checker requires WooCommerce to be installed and active.', 'lessthanweb-vat-id-checker' ) . '</p></div>';
	}
);
