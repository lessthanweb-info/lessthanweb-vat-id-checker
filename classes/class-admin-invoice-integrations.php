<?php
namespace lessthanweb\Vat_ID_Checker\Admin;

/**
 * Adds the saved VAT ID to supported invoice-plugin templates.
 *
 * @author	lessthanweb
 * @package	lessthanweb_VAT_ID_Checker
 * @since	1.0.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use lessthanweb\Vat_ID_Checker\Core\Vat_ID_Persistence;

/**
 * Optional, order-meta-based invoice integrations.
 */
class Invoice_Integrations {
	/**
	 * Register supported invoice template hooks without requiring either plugin.
	 *
	 * @return	void
	 * @since	1.0.0
	 */
	public function __construct() {
		// Inactive invoice plugins never invoke these hooks, so no dependency is required.
		add_action( 'wpo_wcpdf_after_order_data', [ $this, 'render_wpo_vat_id' ], 10, 2 );
		add_action( 'ywpi_before_template_generation', [ $this, 'register_yith_vat_id' ], 11 );
	}

	/**
	 * Register the YITH template callback after its document callbacks are added.
	 *
	 * @return	void
	 * @since	1.0.0
	 */
	public function register_yith_vat_id(): void {
		// YITH clears its template hooks after each render, so register this per document.
		if ( $this->is_enabled( 'invoice_yith_enabled' ) ) {
			add_action( 'yith_ywpi_invoice_template_customer_data', [ $this, 'render_yith_vat_id' ], 20 );
		}
	}

	/**
	 * Render the VAT ID in the WP Overnight invoice order-data table.
	 *
	 * @param	mixed	$document_type	Invoice document type.
	 * @param	mixed	$order	WooCommerce order.
	 * @return	void
	 * @since	1.0.0
	 */
	public function render_wpo_vat_id( mixed $document_type, mixed $order ): void {
		// Limit output to invoices and respect the independent integration toggle.
		if ( $document_type !== 'invoice' || ! $this->is_enabled( 'invoice_wpo_enabled' ) || ! $order instanceof \WC_Order ) {
			return;
		}

		$vat_number = $this->get_vat_number( $order );

		if ( $vat_number === '' ) {
			return;
		}

		echo '<tr class="lessthanweb-vat-id-checker-invoice-vat"><th>' . esc_html( $this->get_label() ) . '</th><td>' . esc_html( $vat_number ) . '</td></tr>';
	}

	/**
	 * Render the VAT ID in YITH's invoice customer-data section.
	 *
	 * @return	void
	 * @since	1.0.0
	 */
	public function render_yith_vat_id(): void {
		global $ywpi_document;

		// YITH exposes the current WooCommerce order through its document during template rendering.
		if ( ! is_object( $ywpi_document ) || ( $ywpi_document->document_type ?? '' ) !== 'invoice' || ! isset( $ywpi_document->order ) || ! $ywpi_document->order instanceof \WC_Order ) {
			return;
		}

		$vat_number = $this->get_vat_number( $ywpi_document->order );

		if ( $vat_number === '' ) {
			return;
		}

		echo '<br><strong>' . esc_html( $this->get_label() ) . ':</strong> ' . esc_html( $vat_number );
	}

	/**
	 * Read a non-empty saved VAT number from WooCommerce order metadata.
	 *
	 * @param	\WC_Order	$order	WooCommerce order.
	 * @return	string	Saved VAT number or an empty string.
	 * @since	1.0.0
	 */
	private function get_vat_number( \WC_Order $order ): string {
		// Use WooCommerce CRUD so the invoice integrations remain HPOS-compatible.
		$value = $order->get_meta( Vat_ID_Persistence::VAT_NUMBER_META_KEY, true );

		return is_string( $value ) ? trim( $value ) : '';
	}

	/**
	 * Read the merchant's invoice integration setting.
	 *
	 * @param	string	$key	Integration setting key.
	 * @return	bool	Whether the integration is enabled.
	 * @since	1.0.0
	 */
	private function is_enabled( string $key ): bool {
		// Keep invoice output disabled unless the matching plugin integration is enabled.
		$settings = get_option( LESSTHANWEB_VAT_ID_CHECKER_SETTINGS_OPTION, [] );

		return is_array( $settings ) && ! empty( $settings[ $key ] );
	}

	/**
	 * Return the configured invoice label with a safe default.
	 *
	 * @return	string	Invoice VAT label.
	 * @since	1.0.0
	 */
	private function get_label(): string {
		// Avoid empty or malformed labels while allowing merchant wording changes.
		$settings = get_option( LESSTHANWEB_VAT_ID_CHECKER_SETTINGS_OPTION, [] );

		$label = is_array( $settings ) && isset( $settings['invoice_vat_label'] ) && is_string( $settings['invoice_vat_label'] ) ? trim( $settings['invoice_vat_label'] ) : '';

		return $label !== '' ? $label : __( 'VAT ID', 'lessthanweb-vat-id-checker' );
	}
}
