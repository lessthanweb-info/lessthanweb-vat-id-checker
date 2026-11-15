<?php
namespace lessthanweb\Vat_ID_Checker\Admin;

/**
 * Controls tax-row visibility in WooCommerce order totals.
 *
 * @author	lessthanweb
 * @package	lessthanweb_VAT_ID_Checker
 * @since	1.0.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Adds a zero-value tax row to order totals when the merchant opts in.
 */
class Order_Totals {
	/**
	 * Register the WooCommerce order totals display filter.
	 *
	 * @return	void
	 * @since	1.0.0
	 */
	public function __construct() {
		// WooCommerce uses this output for customer orders and order emails.
		add_filter( 'woocommerce_get_order_item_totals', [ $this, 'show_zero_tax_line' ], 10, 3 );
		// WooCommerce uses cart tax totals for itemized classic and block checkout rows.
		add_filter( 'woocommerce_cart_tax_totals', [ $this, 'show_zero_cart_tax_line' ], 10, 2 );
	}

	/**
	 * Add a display-only zero-value tax row to cart totals when enabled.
	 *
	 * @param	array	$tax_totals	Tax rows prepared by WooCommerce.
	 * @param	object	$cart	WooCommerce cart.
	 * @return	array	Tax rows, including a zero-value row when enabled.
	 * @since	1.0.0
	 */
	public function show_zero_cart_tax_line( array $tax_totals, object $cart ): array {
		// Preserve WooCommerce's output unless the merchant explicitly enables the setting.
		$settings = get_option( LESSTHANWEB_VAT_ID_CHECKER_SETTINGS_OPTION, [] );

		if ( ! is_array( $settings ) || empty( $settings['show_zero_tax_line'] ) ) {
			return $tax_totals;
		}

		// Avoid duplicates and leave nonzero taxes or unsupported cart objects unchanged.
		if ( $tax_totals !== [] || ! is_callable( [ $cart, 'get_total_tax' ] ) || (float) $cart->get_total_tax() !== 0.0 ) {
			return $tax_totals;
		}

		// Supply the standard tax-total fields so classic checkout and Store API can render the row.
		$tax_totals['lessthanweb-zero-tax'] = (object) [
			'amount' => 0.0,
			'tax_rate_id' => 0,
			'is_compound' => false,
			'label' => WC()->countries->tax_or_vat(),
			'formatted_amount' => wc_price( 0 ),
		];

		return $tax_totals;
	}

	/**
	 * Add a tax row when the order has no tax and the merchant enabled it.
	 *
	 * @param	array	$total_rows	Order total rows prepared by WooCommerce.
	 * @param	mixed	$order	WooCommerce order.
	 * @param	string	$tax_display	Tax display mode.
	 * @return	array	Order total rows, including a zero-value tax row when enabled.
	 * @since	1.0.0
	 */
	public function show_zero_tax_line( array $total_rows, mixed $order, string $tax_display = '' ): array {
		// Keep WooCommerce's normal totals unchanged unless the setting explicitly opts in.
		$settings = get_option( LESSTHANWEB_VAT_ID_CHECKER_SETTINGS_OPTION, [] );

		if ( ! is_array( $settings ) || empty( $settings['show_zero_tax_line'] ) || ! $order instanceof \WC_Order ) {
			return $total_rows;
		}

		// Do not alter nonzero totals or add a duplicate tax row from another integration.
		if ( (float) $order->get_total_tax() !== 0.0 || isset( $total_rows['tax'] ) || isset( $total_rows['taxes'] ) ) {
			return $total_rows;
		}

		$tax_row = [
			'tax' => [
				'label' => WC()->countries->tax_or_vat() . ':',
				'value' => wc_price( $order->get_total_tax(), [ 'currency' => $order->get_currency() ] ),
			],
		];
		
		$order_total_position = array_search( 'order_total', array_keys( $total_rows ), true );

		// Keep the tax row in the standard position immediately before the final total.
		if ( $order_total_position === false ) {
			return $total_rows + $tax_row;
		}

		return array_slice( $total_rows, 0, $order_total_position, true )
			+ $tax_row
			+ array_slice( $total_rows, $order_total_position, null, true );
	}
}
