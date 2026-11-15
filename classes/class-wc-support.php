<?php
namespace lessthanweb\Vat_ID_Checker\WC;

/**
 * WooCommerce compatibility declarations
 *
 * @author		lessthanweb
 * @package 	lessthanweb_VAT_ID_Checker
 * @since		1.0.0
 *
 */
 
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Add support to WC
 */
class Support {
	/**
	 * Constructor
	 *
	 * @param	void
	 * @return	void
	 * @since	1.0.0
	 *
	 */
	public function __construct() {
        add_action( 'before_woocommerce_init', [ $this, 'declare_support' ] );
    }

    /**
	 * Declares support for HPOS in WooCommerce.
	 *
	 * @param	void
	 * @return	void
	 * @since	1.0.0
	 *
	 */
    public function declare_support(): void {
		if ( class_exists( \Automattic\WooCommerce\Utilities\FeaturesUtil::class ) ) {
            \Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 
				'custom_order_tables', 
				LESSTHANWEB_VAT_ID_CHECKER_DIR . LESSTHANWEB_VAT_ID_CHECKER_PLUGIN_FILENAME,
				true
			);
        }
    }
}