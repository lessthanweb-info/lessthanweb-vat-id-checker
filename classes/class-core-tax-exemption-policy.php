<?php
namespace lessthanweb\Vat_ID_Checker\Core;

/**
 * Determines whether the current WooCommerce tax destination can be exempted.
 *
 * @author		lessthanweb.
 * @package 	lessthanweb_Vat_ID_Checker
 * @since		1.0.0
 *
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Keeps domestic tax in place and fails closed when the tax destination is unavailable.
 */
class Tax_Exemption_Policy {
	private const KEEP_DOMESTIC_TAX_SETTING = 'keep_tax_for_domestic_vat_ids';

	private bool $destination_error_logged = false;

	/**
	 * Create the tax-exemption policy.
	 *
	 * @param	Logger	$logger	Privacy-safe diagnostic logger.
	 * @return	void
	 * @since	1.0.0
	 */
	public function __construct( private Logger $logger ) {
		// Keep destination diagnostics on the shared bounded logger.
	}

	/**
	 * Return whether VAT may be removed for the current checkout.
	 *
	 * @param	string|null	$vat_country	Selected VAT country, when supplied by a checkout integration.
	 * @return	bool	Whether the current checkout may remove tax.
	 * @since	1.0.0
	 */
	public function allows_tax_removal_for_current_destination( ?string $vat_country = null ): bool {
		// Respect an explicit merchant opt-out while protecting new installs by default.
		$settings = get_option( LESSTHANWEB_VAT_ID_CHECKER_SETTINGS_OPTION, [] );

		$keep_domestic_tax = ! is_array( $settings ) || ! array_key_exists( self::KEEP_DOMESTIC_TAX_SETTING, $settings ) || $settings[ self::KEEP_DOMESTIC_TAX_SETTING ] !== false;

		// A selected VAT country can replace the customer destination for the domestic safeguard.
		$has_customer_taxable_address = function_exists( 'wc_get_customer_taxable_address' );

		if ( ! function_exists( 'wc_get_base_location' ) || ( $vat_country === null && ! $has_customer_taxable_address ) ) {
			if ( $keep_domestic_tax ) {
				$this->log_destination_error();

				return false;
			}

			return true;
		}

		$base_location = wc_get_base_location();
		$taxable_address = $has_customer_taxable_address ? wc_get_customer_taxable_address() : [];
		$store_country = is_array( $base_location ) && isset( $base_location['country'] ) && is_string( $base_location['country'] ) ? strtoupper( trim( $base_location['country'] ) ) : '';
		$customer_country = is_array( $taxable_address ) && isset( $taxable_address[0] ) && is_string( $taxable_address[0] ) ? strtoupper( trim( $taxable_address[0] ) ) : '';

		// A selected VAT country can determine domestic status even before WooCommerce has a taxable country.
		if ( preg_match( '/\A[A-Z]{2}\z/', $store_country ) !== 1 || ( $vat_country === null && preg_match( '/\A[A-Z]{2}\z/', $customer_country ) !== 1 ) ) {
			if ( $keep_domestic_tax ) {
				$this->log_destination_error();

				return false;
			}

			return true;
		}

		// Checkout integrations key the domestic safeguard to the selected VAT country when available.
		if ( $keep_domestic_tax ) {
			$domestic_country = $vat_country === null ? $customer_country : strtoupper( trim( $vat_country ) );

			if ( preg_match( '/\A[A-Z]{2}\z/', $domestic_country ) !== 1 ) {
				$this->log_destination_error();

				return false;
			}

			// VIES uses EL while WooCommerce stores Greece as GR.
			if ( $domestic_country === 'EL' ) {
				$domestic_country = 'GR';
			}

			if ( $store_country === $domestic_country ) {
				$this->destination_error_logged = false;

				return false;
			}
		}

		// Pro may add retained-tax countries, but this hook cannot grant an exemption.
		$tax_retention_countries = apply_filters( Hooks::FILTER_TAX_RETENTION_COUNTRIES, [] ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- Hook name is a prefixed class constant.

		if ( is_array( $tax_retention_countries ) && $tax_retention_countries !== [] && preg_match( '/\A[A-Z]{2}\z/', $customer_country ) !== 1 ) {
			$this->log_destination_error();

			return false;
		}

		if ( is_array( $tax_retention_countries ) ) {
			foreach ( $tax_retention_countries as $country_code ) {
				if ( ! is_string( $country_code ) ) {
					continue;
				}

				$country_code = strtoupper( trim( $country_code ) );

				if ( preg_match( '/\A[A-Z]{2}\z/', $country_code ) === 1 && $customer_country === $country_code ) {
					$this->destination_error_logged = false;

					return false;
				}
			}
		}

		// A known destination outside the configured retained-tax countries may be exempted.
		$this->destination_error_logged = false;

		return true;
	}

	/**
	 * Log a missing tax destination once per request.
	 *
	 * @return	void
	 * @since	1.0.0
	 */
	private function log_destination_error(): void {
		// Avoid repeating the same diagnostic during WooCommerce's nested cart calculations.
		if ( $this->destination_error_logged ) {
			return;
		}

		$this->logger->log( 'warning', Log_Event::TAX_DESTINATION_UNAVAILABLE );
		$this->destination_error_logged = true;
	}
}
