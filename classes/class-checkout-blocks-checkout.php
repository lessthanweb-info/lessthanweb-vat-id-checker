<?php
namespace lessthanweb\Vat_ID_Checker\Checkout;

/**
 * Adds VAT-ID verification and request-scoped tax handling to Checkout Blocks.
 *
 * @author	lessthanweb
 * @package	lessthanweb_VAT_ID_Checker
 * @since	1.0.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use lessthanweb\Vat_ID_Checker\Core\Fields;
use lessthanweb\Vat_ID_Checker\Core\Logger;
use lessthanweb\Vat_ID_Checker\Core\Log_Event;
use lessthanweb\Vat_ID_Checker\Core\Vat_ID_Persistence;
use lessthanweb\Vat_ID_Checker\Core\Tax_Exemption_Policy;
use lessthanweb\Vat_ID_Checker\Core\Verification_Result;
use lessthanweb\Vat_ID_Checker\Core\Verification_Reason;
use lessthanweb\Vat_ID_Checker\Core\Verification_Status;
use lessthanweb\Vat_ID_Checker\Core\Vies_Client;

/**
 * Registers the supported Checkout Fields API and Store API update callback.
 */
class Blocks_Checkout {
	private const SESSION_KEY = 'lessthanweb_vat_id_checker_block_verification';
	private const STORE_API_NAMESPACE = 'lessthanweb-vat-id-checker';
	private const COUNTRY_FIELD_ID = 'lessthanweb-vat-id-checker/vat-country';
	private const NUMBER_FIELD_ID = 'lessthanweb-vat-id-checker/vat-number';
	private const MISMATCH_CONFIRMATION_FIELD_ID = 'lessthanweb-vat-id-checker/mismatch-confirmed';
	private array $cart_customer_vat_exemption_states = [];

	/**
	 * Register the block integration hooks.
	 *
	 * @param	Fields	$fields	Shared checkout field definitions.
	 * @param	Tax_Exemption_Policy	$tax_exemption_policy	Shared tax-removal safeguards.
	 * @param	Vies_Client	$vies_client	Server-side VIES client.
	 * @param	Vat_ID_Persistence	$persistence	Order verification persistence.
	 * @param	Logger	$logger	Privacy-safe diagnostic logger.
	 * @return	void
	 * @since	1.0.0
	 */
	public function __construct(
		private Fields $fields,
		private Tax_Exemption_Policy $tax_exemption_policy,
		private Vies_Client $vies_client,
		private Vat_ID_Persistence $persistence,
		private Logger $logger
	) {
		// Register fields only after WooCommerce has initialized its field API.
		add_action( 'woocommerce_init', [ $this, 'register_checkout_fields' ] );
		add_action( 'woocommerce_blocks_loaded', [ $this, 'register_store_api_callback' ] );
		add_action( 'woocommerce_store_api_checkout_order_processed', [ $this, 'save_order_verification' ] );
		// Reverse priorities pair both checkout integrations' temporary customer-state changes safely.
		add_action( 'woocommerce_before_calculate_totals', [ $this, 'apply_cart_tax_exemption' ], 20, 1 );
		add_action( 'woocommerce_after_calculate_totals', [ $this, 'restore_cart_tax_exemption' ], 10, 1 );
		add_action( 'wp_enqueue_scripts', [ $this, 'enqueue_checkout_script' ] );
	}

	/**
	 * Register VAT country and number fields through WooCommerce's supported API.
	 *
	 * @return	void
	 * @since	1.0.0
	 */
	public function register_checkout_fields(): void {
		// WooCommerce 8.9+ provides this API for Checkout Block fields.
		if ( ! function_exists( 'woocommerce_register_additional_checkout_field' ) ) {
			return;
		}

		$field_sets = $this->fields->get_fields();
		$vat_country = $field_sets['checkout']['vat_country'] ?? [];
		$vat_number = $field_sets['checkout']['vat_number'] ?? [];
		$mismatch_confirmation = $field_sets['checkout']['vat_mismatch_confirmation'] ?? [];
		$field_location = $this->fields->get_checkout_location() === 'billing' ? 'address' : 'order';
		$country_options = [];

		foreach ( $this->get_country_options( $vat_country ) as $country_code => $label ) {
			$country_options[] = [
				'label' => $label,
				'value' => $country_code,
			];
		}

		woocommerce_register_additional_checkout_field( [
			'id' => self::COUNTRY_FIELD_ID,
			'label' => $this->get_field_text( $vat_country, 'label', __( 'VAT country', 'lessthanweb-vat-id-checker' ) ),
			'location' => $field_location,
			'type' => 'select',
			'options' => $country_options,
			'placeholder' => __( 'Select a country', 'lessthanweb-vat-id-checker' ),
			'required' => false,
			'sanitize_callback' => [ $this, 'sanitize_country' ],
			'validate_callback' => [ $this, 'validate_country' ],
		] );

		woocommerce_register_additional_checkout_field( [
			'id' => self::NUMBER_FIELD_ID,
			'label' => $this->get_field_text( $vat_number, 'label', __( 'VAT ID', 'lessthanweb-vat-id-checker' ) ),
			'location' => $field_location,
			'type' => 'text',
			'attributes' => [
				'autocomplete' => 'off',
			],
			'required' => false,
			'sanitize_callback' => [ $this, 'sanitize_number' ],
			'validate_callback' => [ $this, 'validate_number' ],
		] );

		woocommerce_register_additional_checkout_field( [
			'id' => self::MISMATCH_CONFIRMATION_FIELD_ID,
			'label' => $this->get_field_text( $mismatch_confirmation, 'label', __( 'I confirm that I am authorized to use this VAT ID for this purchase.', 'lessthanweb-vat-id-checker' ) ),
			'location' => 'order',
			'type' => 'checkbox',
			'required' => false,
			'sanitize_callback' => [ $this, 'sanitize_mismatch_confirmation' ],
			'validate_callback' => [ $this, 'validate_mismatch_confirmation' ],
		] );
	}

	/**
	 * Register the server-side callback used to refresh Block checkout totals.
	 *
	 * @return	void
	 * @since	1.0.0
	 */
	public function register_store_api_callback(): void {
		// Keep the integration compatible with WooCommerce installations lacking the Blocks API.
		if ( ! function_exists( 'woocommerce_store_api_register_update_callback' ) ) {
			return;
		}

		woocommerce_store_api_register_update_callback( [
			'namespace' => self::STORE_API_NAMESPACE,
			'callback' => [ $this, 'update_cart_verification' ],
		] );

		// Return only the verification outcome and tax decision, never the VAT ID.
		if ( function_exists( 'woocommerce_store_api_register_endpoint_data' ) ) {
			woocommerce_store_api_register_endpoint_data( [
				'endpoint' => 'cart',
				'namespace' => self::STORE_API_NAMESPACE,
				'schema_callback' => [ $this, 'get_cart_verification_schema' ],
				'data_callback' => [ $this, 'get_cart_verification_data' ],
			] );
		}
	}

	/**
	 * Describe the privacy-safe verification result returned with the cart.
	 *
	 * @return	array	Checkout verification response schema.
	 * @since	1.0.0
	 */
	public function get_cart_verification_schema(): array {
		// Keep the Store API extension limited to fields needed for checkout feedback.
		return [
			'status' => [
				'description' => __( 'VAT ID verification status for the current cart.', 'lessthanweb-vat-id-checker' ),
				'type' => 'string',
			],
			'exemption_eligible' => [
				'description' => __( 'Whether the current VAT ID qualifies for tax exemption.', 'lessthanweb-vat-id-checker' ),
				'type' => 'boolean',
			],
			'tax_remains' => [
				'description' => __( 'Whether tax remains in the calculated cart totals.', 'lessthanweb-vat-id-checker' ),
				'type' => [ 'boolean', 'null' ],
			],
			'company_name' => [
				'description' => __( 'VIES company name for the current valid VAT ID, when available.', 'lessthanweb-vat-id-checker' ),
				'type' => [ 'string', 'null' ],
			],
			'company_address' => [
				'description' => __( 'VIES company address for the current valid VAT ID, when available.', 'lessthanweb-vat-id-checker' ),
				'type' => [ 'string', 'null' ],
			],
		];
	}

	/**
	 * Return the current cart verification outcome without exposing the VAT ID.
	 *
	 * @return	array	Privacy-safe verification outcome.
	 * @since	1.0.0
	 */
	public function get_cart_verification_data(): array {
		// Read the session state produced by the immediately preceding cart update.
		$state = $this->get_session_state();
		$tax_remains = $this->cart_has_remaining_tax();

		if ( ! is_array( $state ) ) {
			return [
				'status' => 'empty',
				'exemption_eligible' => false,
				'tax_remains' => $tax_remains,
				'company_name' => null,
				'company_address' => null,
			];
		}

		// Expose only recognized statuses rather than arbitrary session contents.
		$status = isset( $state['status'] ) && is_string( $state['status'] ) ? $state['status'] : 'unknown';

		if ( ! in_array( $status, [ 'empty', 'invalid_input', 'valid', 'invalid', 'unverified' ], true ) ) {
			$status = 'unknown';
		}

		// Report eligibility separately from the cart's actual calculated tax.
		return [
			'status' => $status,
			'exemption_eligible' => $this->should_remove_tax( $state ),
			'tax_remains' => $tax_remains,
			'company_name' => $this->is_company_details_enabled() && is_string( $state['company_name'] ?? null ) ? $state['company_name'] : null,
			'company_address' => $this->is_company_details_enabled() && is_string( $state['company_address'] ?? null ) ? $state['company_address'] : null,
		];
	}

	/**
	 * Refresh verification state and recalculate taxes for the current Block cart.
	 *
	 * @param	array	$data	Field values sent by extensionCartUpdate.
	 * @return	void
	 * @since	1.0.0
	 */
	public function update_cart_verification( array $data ): void {
		// Verify only the namespaced field values sent by this checkout extension.
		$country = isset( $data['vat_country'] ) && is_scalar( $data['vat_country'] ) ? (string) $data['vat_country'] : '';
		$number = isset( $data['vat_number'] ) && is_scalar( $data['vat_number'] ) ? (string) $data['vat_number'] : '';
		$billing_country = isset( $data['billing_country'] ) && is_scalar( $data['billing_country'] ) ? (string) $data['billing_country'] : '';
		$mismatch_confirmed = isset( $data['mismatch_confirmed'] ) && in_array( $data['mismatch_confirmed'], [ true, 1, '1', 'yes', 'true', 'on' ], true );
		$state = $this->verify_and_store( $country, $number, $billing_country, $mismatch_confirmed );

		// Make refreshed tax totals available to the Checkout Block Store API response.
		if ( ! $this->recalculate_and_mark_state( $state ) ) {
			$this->logger->log( 'error', Log_Event::CHECKOUT_TAX_RECALCULATION_FAILED );

			throw new \Automattic\WooCommerce\StoreApi\Exceptions\RouteException(
				'lessthanweb_vat_id_checker_tax_recalculation_failed',
				esc_html__( 'The checkout taxes could not be recalculated. Please try again before placing your order.', 'lessthanweb-vat-id-checker' ),
				500
			);
		}
	}

	/**
	 * Temporarily enable customer exemption immediately before WooCommerce calculates totals.
	 *
	 * @param	object	$cart	WooCommerce cart being calculated.
	 * @return	void
	 * @since	1.0.0
	 */
	public function apply_cart_tax_exemption( object $cart ): void {
		// Keep one stack entry for every before/after action pair, including nested calculations.
		$this->cart_customer_vat_exemption_states[] = null;
		$state_index = array_key_last( $this->cart_customer_vat_exemption_states );

		// Resolve the exact customer used by this cart calculation.
		if ( ! is_callable( [ $cart, 'get_customer' ] ) ) {
			return;
		}

		$customer = $cart->get_customer();

		if ( ! is_object( $customer ) || ! is_callable( [ $customer, 'get_is_vat_exempt' ] ) || ! is_callable( [ $customer, 'set_is_vat_exempt' ] ) ) {
			return;
		}

		$previous_exemption = (bool) $customer->get_is_vat_exempt();

		$this->cart_customer_vat_exemption_states[ $state_index ] = [
			'customer' => $customer,
			'is_vat_exempt' => $previous_exemption,
		];

		// Use the latest session result so every Store API cart recalculation applies the same decision.
		$state = $this->get_session_state();

		if ( is_array( $state ) && $this->should_remove_tax( $state ) ) {
			$customer->set_is_vat_exempt( true );
		}
	}

	/**
	 * Restore the customer's original exemption flag after WooCommerce calculates totals.
	 *
	 * @param	object	$cart	WooCommerce cart that was calculated.
	 * @return	void
	 * @since	1.0.0
	 */
	public function restore_cart_tax_exemption( object $cart ): void {
		// Match this after-action to its corresponding before-action.
		$previous_state = array_pop( $this->cart_customer_vat_exemption_states );

		if ( ! is_array( $previous_state ) || ! isset( $previous_state['customer'] ) || ! is_object( $previous_state['customer'] ) || ! is_bool( $previous_state['is_vat_exempt'] ?? null ) ) {
			return;
		}

		$customer = $previous_state['customer'];

		// Restore only the customer captured before this cart calculation.
		if ( is_callable( [ $customer, 'set_is_vat_exempt' ] ) ) {
			$customer->set_is_vat_exempt( $previous_state['is_vat_exempt'] );
		}
	}

	/**
	 * Check whether the currently calculated cart contains tax.
	 *
	 * @return	bool|null	Whether calculated tax remains, or null when unavailable.
	 * @since	1.0.0
	 */
	private function cart_has_remaining_tax(): ?bool {
		// Read the cart totals after the Store API has recalculated them.
		$woocommerce = function_exists( 'WC' ) ? WC() : null;

		if ( ! is_object( $woocommerce ) || ! isset( $woocommerce->cart ) || ! is_object( $woocommerce->cart ) || ! is_callable( [ $woocommerce->cart, 'get_total_tax' ] ) ) {
			return null;
		}

		return (float) $woocommerce->cart->get_total_tax() > 0;
	}

	/**
	 * Sanitize a submitted country prefix without accepting non-scalar input.
	 *
	 * @param	mixed	$value	Submitted field value.
	 * @return	string	Normalized country prefix.
	 * @since	1.0.0
	 */
	public function sanitize_country( mixed $value ): string {
		// Normalize before validation so the saved order value matches the VIES request.
		return is_scalar( $value ) ? strtoupper( trim( (string) $value ) ) : '';
	}

	/**
	 * Sanitize a submitted VAT number without altering internal characters.
	 *
	 * @param	mixed	$value	Submitted field value.
	 * @return	string	Normalized VAT number.
	 * @since	1.0.0
	 */
	public function sanitize_number( mixed $value ): string {
		// Preserve malformed internal spacing so validation rejects rather than repairs it.
		return is_scalar( $value ) ? strtoupper( trim( (string) $value ) ) : '';
	}

	/**
	 * Normalize the mismatch confirmation checkbox to a boolean.
	 *
	 * @param	mixed	$value	Submitted checkbox value.
	 * @return	bool	Whether the shopper checked the confirmation.
	 * @since	1.0.0
	 */
	public function sanitize_mismatch_confirmation( mixed $value ): bool {
		// Accept only explicit truthy checkbox values from the Checkout Fields API.
		return $value === true || in_array( $value, [ 1, '1', 'yes', 'true', 'on' ], true );
	}

	/**
	 * Validate the VAT country against the cached values used for the latest cart update.
	 *
	 * @param	mixed	$value	Submitted country prefix.
	 * @return	\WP_Error|null	Validation error or null when valid.
	 * @since	1.0.0
	 */
	public function validate_country( mixed $value ): ?\WP_Error {
		// Optional VAT fields remain optional unless a VAT number was entered.
		$country = $this->sanitize_country( $value );
		$state = $this->get_session_state();

		if ( $country === '' && ( ! is_array( $state ) || ( $state['number'] ?? '' ) === '' ) ) {
			return null;
		}

		if ( ! array_key_exists( $country, $this->get_country_options( $this->get_checkout_field( 'vat_country' ) ) ) ) {
			return new \WP_Error( 'lessthanweb_vat_id_checker_unsupported_country', __( 'Select a supported VAT country for this VAT ID.', 'lessthanweb-vat-id-checker' ) );
		}

		if ( is_array( $state ) && ( $state['number'] ?? '' ) !== '' && ( $state['country'] ?? '' ) !== $country ) {
			return new \WP_Error( 'lessthanweb_vat_id_checker_refresh_required', __( 'Please wait for the VAT verification and updated totals before placing your order.', 'lessthanweb-vat-id-checker' ) );
		}

		return null;
	}

	/**
	 * Validate the submitted VAT number against the latest server-side VIES result.
	 *
	 * @param	mixed	$value	Submitted VAT number.
	 * @return	\WP_Error|null	Validation error or null when valid or allowed unverified.
	 * @since	1.0.0
	 */
	public function validate_number( mixed $value ): ?\WP_Error {
		// An empty identifier is optional and must never trigger a VIES request.
		$number = $this->sanitize_number( $value );

		if ( $number === '' ) {
			$state = $this->get_session_state();

			// Remove any prior exemption and recalculate before accepting an empty replacement.
			if ( is_array( $state ) && ( ( $state['number'] ?? '' ) !== '' || empty( $state['totals_updated'] ) ) ) {
				$empty_state = $this->verify_and_store( '', '' );

				if ( ! $this->recalculate_and_mark_state( $empty_state ) ) {
					$this->logger->log( 'error', Log_Event::CHECKOUT_TAX_RECALCULATION_FAILED );
					return new \WP_Error( 'lessthanweb_vat_id_checker_tax_recalculation_failed', __( 'The checkout taxes could not be recalculated. Please try again.', 'lessthanweb-vat-id-checker' ) );
				}
			}

			$this->clear_session_state();

			return null;
		}

		if ( preg_match( '/\A[A-Z0-9+*.]{2,12}\z/', $number ) !== 1 ) {
			return new \WP_Error( 'lessthanweb_vat_id_checker_invalid_number', __( 'Enter a VAT ID using 2 to 12 letters, numbers, or the supported VAT symbols, without spaces.', 'lessthanweb-vat-id-checker' ) );
		}

		$state = $this->get_session_state();
		$country = is_array( $state ) && isset( $state['country'] ) && is_string( $state['country'] ) ? $state['country'] : '';

		if ( ! array_key_exists( $country, $this->get_country_options( $this->get_checkout_field( 'vat_country' ) ) ) ) {
			return new \WP_Error( 'lessthanweb_vat_id_checker_country_required', __( 'Select a supported VAT country and wait for its verification before placing your order.', 'lessthanweb-vat-id-checker' ) );
		}

		// Verify again if the latest cart update did not cover the submitted number.
		if ( ! is_array( $state ) || ( $state['number'] ?? '' ) !== $number ) {
			$state = $this->verify_and_store(
				$country,
				$number,
				is_array( $state ) && isset( $state['billing_country'] ) && is_string( $state['billing_country'] ) ? $state['billing_country'] : '',
				is_array( $state ) && ( $state['mismatch_confirmed'] ?? false ) === true
			);

			if ( ! $this->recalculate_and_mark_state( $state ) ) {
				$this->logger->log( 'error', Log_Event::CHECKOUT_TAX_RECALCULATION_FAILED );

				return new \WP_Error( 'lessthanweb_vat_id_checker_tax_recalculation_failed', __( 'The checkout taxes could not be recalculated. Please try again.', 'lessthanweb-vat-id-checker' ) );
			}
		} elseif ( empty( $state['totals_updated'] ) && ! $this->recalculate_and_mark_state( $state ) ) {
			$this->logger->log( 'error', Log_Event::CHECKOUT_TAX_RECALCULATION_FAILED );

			return new \WP_Error( 'lessthanweb_vat_id_checker_tax_recalculation_failed', __( 'The checkout taxes could not be recalculated. Please try again.', 'lessthanweb-vat-id-checker' ) );
		} else {
			$state = $this->get_session_state() ?? $state;
		}

		if ( ( $state['status'] ?? '' ) === Verification_Status::INVALID->value ) {
			return new \WP_Error( 'lessthanweb_vat_id_checker_invalid', __( 'VIES confirmed that this VAT ID is invalid. Correct it or remove it to continue checkout.', 'lessthanweb-vat-id-checker' ) );
		}

		if ( ( $state['status'] ?? '' ) === Verification_Status::UNVERIFIED->value && $this->is_outage_policy_blocked() ) {
			return new \WP_Error( 'lessthanweb_vat_id_checker_unverified', __( 'VIES could not verify this VAT ID. This does not mean it is invalid. Please try again later or remove it to continue checkout.', 'lessthanweb-vat-id-checker' ) );
		}

		return null;
	}

	/**
	 * Reconcile checkout billing-country state before applying mismatch-based tax handling.
	 *
	 * @param	mixed	$value	Submitted confirmation checkbox value.
	 * @return	\WP_Error|null	Validation error or null when the order may proceed.
	 * @since	1.0.0
	 */
	public function validate_mismatch_confirmation( mixed $value ): ?\WP_Error {
		// This control does not affect orders without a VAT number.
		$state = $this->get_session_state();

		if ( ! is_array( $state ) || ( $state['number'] ?? '' ) === '' ) {
			return null;
		}

		$billing_country = $this->get_current_billing_country();
		$mismatch_confirmed = $this->sanitize_mismatch_confirmation( $value );
		$previous_billing_country = (string) ( $state['billing_country'] ?? '' );
		$previous_confirmation = ( $state['mismatch_confirmed'] ?? false ) === true;
		$previous_acknowledgement = ( $state['mismatch_acknowledged'] ?? false ) === true;
		$state['billing_country'] = $billing_country !== '' ? $billing_country : (string) ( $state['billing_country'] ?? '' );
		$state['mismatch_confirmed'] = $mismatch_confirmed;
		$state['mismatch_acknowledged'] = $this->is_country_mismatch( $state['billing_country'], (string) ( $state['country'] ?? '' ) ) && $mismatch_confirmed;

		// Recalculate only when submitted state differs from the last successful cart update.
		$state_changed = $previous_billing_country !== $state['billing_country']
			|| $previous_confirmation !== $state['mismatch_confirmed']
			|| $previous_acknowledgement !== $state['mismatch_acknowledged']
			|| empty( $state['totals_updated'] );

		if ( $state_changed && ! $this->recalculate_and_mark_state( $state ) ) {
			$this->logger->log( 'error', Log_Event::CHECKOUT_TAX_RECALCULATION_FAILED );

			return new \WP_Error( 'lessthanweb_vat_id_checker_tax_recalculation_failed', __( 'The checkout taxes could not be recalculated. Please try again.', 'lessthanweb-vat-id-checker' ) );
		}

		return null;
	}

	/**
	 * Save the verified checkout result to the created order and clear its session state.
	 *
	 * @param	\WC_Order	$order	Created WooCommerce order.
	 * @return	void
	 * @since	1.0.0
	 */
	public function save_order_verification( \WC_Order $order ): void {
		// Persist only the latest result matching the submitted order field values.
		$state = $this->get_session_state();

		if ( ! is_array( $state ) || empty( $state['totals_updated'] ) || ! in_array( $state['status'] ?? '', [ Verification_Status::VALID->value, Verification_Status::INVALID->value, Verification_Status::UNVERIFIED->value ], true ) ) {
			return;
		}

		$result = $this->create_result_from_state( $state );

		// Order creation recalculates taxes independently of the already-exempt cart totals.
		if ( $this->should_remove_tax( $state ) ) {
			$order->update_meta_data( 'is_vat_exempt', 'yes' );
			$order->calculate_taxes();
			$order->calculate_totals( false );
		}

		$this->persistence->record_order_verification(
			$order,
			(string) ( $state['country'] ?? '' ),
			(string) ( $state['number'] ?? '' ),
			$order->get_billing_country(),
			$result,
			$this->persistence->get_local_ip_audit_data() + [
				'mismatch_acknowledged' => ( $state['mismatch_acknowledged'] ?? false ) === true,
			]
		);

		// Do not carry an order's temporary exemption into a later cart.
		$this->clear_session_state();
	}

	/**
	 * Verify a VAT ID and cache only the minimum session data needed by this cart.
	 *
	 * @param	string	$country	Country prefix.
	 * @param	string	$number	VAT number.
	 * @return	array{country: string, number: string, billing_country: string, mismatch_confirmed: bool, mismatch_acknowledged: bool, status: string, reason: string|null, request_date: string|null, checked_at: string, totals_updated: bool}
	 * @since	1.0.0
	 */
	private function verify_and_store( string $country, string $number, string $billing_country = '', bool $mismatch_confirmed = false ): array {
		// Normalize the values to ensure the Store API and order validation share one representation.
		$country = $this->sanitize_country( $country );
		$number = $this->sanitize_number( $number );
		$billing_country = strtoupper( trim( $billing_country ) );

		if ( $number === '' && $country === '' ) {
			$state = [
				'country' => '',
				'number' => '',
				'billing_country' => $billing_country,
				'mismatch_confirmed' => false,
				'mismatch_acknowledged' => false,
				'status' => 'empty',
				'reason' => null,
				'request_date' => null,
				'checked_at' => gmdate( 'Y-m-d\TH:i:s\Z' ),
				'totals_updated' => false,
			];

			$this->set_session_state( $state );

			return $state;
		}

		if ( $number === '' && $country === '' ) {
			$state = [
				'country' => '',
				'number' => '',
				'status' => 'empty',
				'reason' => null,
				'request_date' => null,
				'checked_at' => gmdate( 'Y-m-d\TH:i:s\Z' ),
				'totals_updated' => false,
			];

			$this->set_session_state( $state );

			return $state;
		}

		if ( $number === '' ) {
			// Retain a selected country without requesting VIES for an empty optional ID.
			$state = [
				'country' => $country,
				'number' => '',
				'billing_country' => $billing_country,
				'mismatch_confirmed' => false,
				'mismatch_acknowledged' => false,
				'status' => 'empty',
				'reason' => null,
				'request_date' => null,
				'checked_at' => gmdate( 'Y-m-d\TH:i:s\Z' ),
				'totals_updated' => false,
			];

			$this->set_session_state( $state );

			return $state;
		}

		if ( ! array_key_exists( $country, $this->get_country_options( $this->get_checkout_field( 'vat_country' ) ) ) || preg_match( '/\A[A-Z0-9+*.]{2,12}\z/', $number ) !== 1 ) {
			$state = [
				'country' => $country,
				'number' => $number,
				'billing_country' => $billing_country,
				'mismatch_confirmed' => $mismatch_confirmed,
				'mismatch_acknowledged' => $this->is_country_mismatch( $billing_country, $country ) && $mismatch_confirmed,
				'status' => 'invalid_input',
				'reason' => Verification_Reason::INVALID_INPUT->value,
				'request_date' => null,
				'checked_at' => gmdate( 'Y-m-d\TH:i:s\Z' ),
				'totals_updated' => false,
			];

			$this->set_session_state( $state );

			return $state;
		}

		$result = $this->vies_client->check_vat( $country, $number );

		$state = [
			'country' => $country,
			'number' => $number,
			'billing_country' => $billing_country,
			'mismatch_confirmed' => $mismatch_confirmed,
			'mismatch_acknowledged' => $this->is_country_mismatch( $billing_country, $country ) && $mismatch_confirmed,
			'status' => $result->status->value,
			'reason' => $result->reason?->value,
			'request_date' => $result->request_date,
			'company_name' => $this->is_company_details_enabled() && $result->status === Verification_Status::VALID ? $result->company_name : null,
			'company_address' => $this->is_company_details_enabled() && $result->status === Verification_Status::VALID ? $result->company_address : null,
			'checked_at' => gmdate( 'Y-m-d\TH:i:s\Z' ),
			'totals_updated' => false,
		];

		$this->set_session_state( $state );

		return $state;
	}

	/**
	 * Create a typed persistence result from a validated session record.
	 *
	 * @param	array	$state	Cached verification state.
	 * @return	Verification_Result	Typed result for order persistence.
	 * @since	1.0.0
	 */
	private function create_result_from_state( array $state ): Verification_Result {
		// Map only known enum values from the private WooCommerce session record.
		$status = Verification_Status::from( (string) $state['status'] );

		$reason = $status === Verification_Status::UNVERIFIED ? Verification_Reason::from( (string) $state['reason'] ) : null;

		return new Verification_Result( $status, $reason, isset( $state['request_date'] ) && is_string( $state['request_date'] ) ? $state['request_date'] : null );
	}

	/**
	 * Return whether the current result is permitted to remove tax.
	 *
	 * @param	array	$state	Cached verification state.
	 * @return	bool	Whether the current cart should be exempt.
	 * @since	1.0.0
	 */
	private function should_remove_tax( array $state ): bool {
		// Never remove tax for invalid input or a confirmed-invalid identifier.
		if ( empty( $state['totals_updated'] ) ) {
			return false;
		}

		// Use the verified VAT prefix for the shared domestic-tax rule.
		$vat_country = isset( $state['country'] ) && is_string( $state['country'] ) ? $state['country'] : '';

		if ( $this->is_country_mismatch( (string) ( $state['billing_country'] ?? '' ), (string) ( $state['country'] ?? '' ) ) && empty( $state['mismatch_acknowledged'] ) ) {
			return false;
		}

		if ( ( $state['status'] ?? '' ) === Verification_Status::VALID->value ) {
			return $this->tax_exemption_policy->allows_tax_removal_for_current_destination( $vat_country );
		}

		return ( $state['status'] ?? '' ) === Verification_Status::UNVERIFIED->value
			&& ! $this->is_outage_policy_blocked()
			&& $this->is_unverified_tax_removal_enabled()
			&& $this->tax_exemption_policy->allows_tax_removal_for_current_destination( $vat_country );
	}

	/**
	 * Recalculate totals while marking the verification state as usable only on success.
	 *
	 * @param	array	$state	Verification state for the current cart.
	 * @return	bool	Whether the cart totals were recalculated.
	 * @since	1.0.0
	 */
	private function recalculate_and_mark_state( array $state ): bool {
		// Expose the result to WooCommerce's tax-exemption filter only during recalculation.
		$state['totals_updated'] = true;
		$this->set_session_state( $state );

		if ( $this->recalculate_cart_totals() ) {
			return true;
		}

		$state['totals_updated'] = false;
		$this->set_session_state( $state );

		return false;
	}

	/**
	 * Recalculate current cart totals while the session exemption is active.
	 *
	 * @return	bool	Whether WooCommerce's cart calculation was available.
	 * @since	1.0.0
	 */
	private function recalculate_cart_totals(): bool {
		// Fail visibly rather than accepting an order calculated with stale taxes.
		if ( ! function_exists( 'WC' ) ) {
			return false;
		}

		$woocommerce = WC();

		if ( ! is_object( $woocommerce ) || ! isset( $woocommerce->cart ) || ! is_object( $woocommerce->cart ) || ! is_callable( [ $woocommerce->cart, 'calculate_totals' ] ) ) {
			return false;
		}

		$woocommerce->cart->calculate_totals();

		return true;
	}

	/**
	 * Return supported country options from the shared checkout registry.
	 *
	 * @param	array	$field	Field definition.
	 * @return	array	VIES prefixes and labels.
	 * @since	1.0.0
	 */
	private function get_country_options( array $field ): array {
		// Reject malformed extension-provided entries before using them for VIES requests.
		$options = isset( $field['options'] ) && is_array( $field['options'] ) ? $field['options'] : [];
		$valid_options = [];

		foreach ( $options as $country_code => $label ) {
			if ( is_string( $country_code ) && is_scalar( $label ) && preg_match( '/\A[A-Z]{2}\z/i', $country_code ) === 1 ) {
				$valid_options[ strtoupper( $country_code ) ] = (string) $label;
			}
		}

		return $valid_options;
	}

	/**
	 * Compare billing and VAT prefixes while accounting for the Greek prefix alias.
	 *
	 * @param	string	$billing_country	Billing country code.
	 * @param	string	$vat_country	VAT country prefix.
	 * @return	bool	Whether the two country codes differ.
	 * @since	1.0.0
	 */
	private function is_country_mismatch( string $billing_country, string $vat_country ): bool {
		// Treat WooCommerce's GR code and VIES's EL prefix as the same country.
		$billing_country = strtoupper( trim( $billing_country ) );
		$vat_country = strtoupper( trim( $vat_country ) );

		if ( $billing_country === 'GR' ) {
			$billing_country = 'EL';
		}

		return $billing_country !== '' && $vat_country !== '' && $billing_country !== $vat_country;
	}

	/**
	 * Return one checkout field definition from the shared registry.
	 *
	 * @param	string	$field_key	Shared checkout field key.
	 * @return	array	Field definition or an empty array.
	 * @since	1.0.0
	 */
	private function get_checkout_field( string $field_key ): array {
		// Keep both Block and Classic Checkout labels and country choices aligned.
		$field = $this->fields->get_fields()['checkout'][ $field_key ] ?? [];

		return is_array( $field ) ? $field : [];
	}

	/**
	 * Read a scalar label or description with a safe fallback.
	 *
	 * @param	array	$field	Field definition.
	 * @param	string	$key	Field property to read.
	 * @param	string	$fallback	Fallback text.
	 * @return	string	Field text.
	 * @since	1.0.0
	 */
	private function get_field_text( array $field, string $key, string $fallback ): string {
		// Avoid rendering malformed extension-provided field values.
		return isset( $field[ $key ] ) && is_scalar( $field[ $key ] ) ? (string) $field[ $key ] : $fallback;
	}

	/**
	 * Return whether store settings block checkout during VIES outages.
	 *
	 * @return	bool	Whether an unverified result blocks checkout.
	 * @since	1.0.0
	 */
	private function is_outage_policy_blocked(): bool {
		// Match the setting key and default used by Classic Checkout.
		$settings = get_option( LESSTHANWEB_VAT_ID_CHECKER_SETTINGS_OPTION, [] );

		$policy = is_array( $settings ) && isset( $settings['outage_policy'] ) && is_string( $settings['outage_policy'] ) ? sanitize_key( $settings['outage_policy'] ) : 'allow';

		return $policy === 'block';
	}

	/**
	 * Check whether VIES-returned company details are enabled for checkout.
	 *
	 * @return	bool	Whether company details should be included in the checkout response.
	 * @since	1.0.0
	 */
	private function is_company_details_enabled(): bool {
		// Keep VIES company data out of the checkout session and response unless enabled.
		$settings = get_option( LESSTHANWEB_VAT_ID_CHECKER_SETTINGS_OPTION, [] );

		return is_array( $settings ) && ! empty( $settings['show_company_details'] );
	}

	/**
	 * Return whether the store explicitly allows tax removal for unverified IDs.
	 *
	 * @return	bool	Whether unverified VAT IDs may remove tax.
	 * @since	1.0.0
	 */
	private function is_unverified_tax_removal_enabled(): bool {
		// Keep unverified tax removal disabled unless the merchant explicitly enables it.
		$settings = get_option( LESSTHANWEB_VAT_ID_CHECKER_SETTINGS_OPTION, [] );

		return is_array( $settings ) && ! empty( $settings['remove_tax_when_unverified'] );
	}

	/**
	 * Read the current verification state from the WooCommerce session.
	 *
	 * @return	array|null	Current cart state or null when no session state exists.
	 * @since	1.0.0
	 */
	private function get_session_state(): ?array {
		// Never use a global customer exemption; keep this state in the current cart session.
		$woocommerce = function_exists( 'WC' ) ? WC() : null;

		if ( ! is_object( $woocommerce ) || ! isset( $woocommerce->session ) || ! is_object( $woocommerce->session ) || ! is_callable( [ $woocommerce->session, 'get' ] ) ) {
			return null;
		}

		$state = $woocommerce->session->get( self::SESSION_KEY );

		return is_array( $state ) ? $state : null;
	}

	/**
	 * Return the billing country currently held by WooCommerce's checkout customer.
	 *
	 * @return	string	Uppercase billing country or an empty string when unavailable.
	 * @since	1.0.0
	 */
	private function get_current_billing_country(): string {
		// Prefer the Store API's current customer state over a possibly older session snapshot.
		$woocommerce = function_exists( 'WC' ) ? WC() : null;

		if ( is_object( $woocommerce ) && isset( $woocommerce->customer ) && is_object( $woocommerce->customer ) && is_callable( [ $woocommerce->customer, 'get_billing_country' ] ) ) {
			$billing_country = $woocommerce->customer->get_billing_country();

			if ( is_string( $billing_country ) && $billing_country !== '' ) {
				return strtoupper( trim( $billing_country ) );
			}
		}

		$state = $this->get_session_state();

		return is_array( $state ) && isset( $state['billing_country'] ) && is_string( $state['billing_country'] ) ? strtoupper( trim( $state['billing_country'] ) ) : '';
	}

	/**
	 * Store the current cart's verification state in the WooCommerce session.
	 *
	 * @param	array	$state	Verification state to store.
	 * @return	void
	 * @since	1.0.0
	 */
	private function set_session_state( array $state ): void {
		// Keep only this cart's current result; do not create customer-level exemption metadata.
		$woocommerce = function_exists( 'WC' ) ? WC() : null;

		if ( is_object( $woocommerce ) && isset( $woocommerce->session ) && is_object( $woocommerce->session ) && is_callable( [ $woocommerce->session, 'set' ] ) ) {
			$woocommerce->session->set( self::SESSION_KEY, $state );
		}
	}

	/**
	 * Remove the current cart's verification and tax-exemption state.
	 *
	 * @return	void
	 * @since	1.0.0
	 */
	private function clear_session_state(): void {
		// Clear this cart's state when the shopper removes the optional VAT ID.
		$woocommerce = function_exists( 'WC' ) ? WC() : null;

		if ( is_object( $woocommerce ) && isset( $woocommerce->session ) && is_object( $woocommerce->session ) && is_callable( [ $woocommerce->session, 'set' ] ) ) {
			$woocommerce->session->set( self::SESSION_KEY, null );
		}
	}

	/**
	 * Enqueue the Store API bridge only on pages containing the Checkout Block.
	 *
	 * @return	void
	 * @since	1.0.0
	 */
	public function enqueue_checkout_script(): void {
		// Load the bridge on the checkout page even when a block theme supplies the block from a template.
		if ( ! function_exists( 'is_checkout' ) || ! is_checkout() || ( function_exists( 'is_order_received_page' ) && is_order_received_page() ) ) {
			return;
		}

		wp_enqueue_style( 'lessthanweb-vat-id-checker-block-checkout', LESSTHANWEB_VAT_ID_CHECKER_URL . 'assets/checkout/css/blocks-checkout.css', [], LESSTHANWEB_VAT_ID_CHECKER_VERSION );

		wp_enqueue_script(
			'lessthanweb-vat-id-checker-block-checkout',
			LESSTHANWEB_VAT_ID_CHECKER_URL . 'assets/checkout/js/blocks-checkout.js',
			[ 'wc-blocks-checkout' ],
			LESSTHANWEB_VAT_ID_CHECKER_VERSION,
			true
		);

		$settings = get_option( LESSTHANWEB_VAT_ID_CHECKER_SETTINGS_OPTION, [] );
		$detailed_messages = is_array( $settings ) && isset( $settings['checkout_message_detail'] ) && $settings['checkout_message_detail'] === 'detailed';

		wp_localize_script(
			'lessthanweb-vat-id-checker-block-checkout',
			'lessthanwebVatIdCheckerCheckout',
			[
				'namespace' => self::STORE_API_NAMESPACE,
				'companyDetailsEnabled' => $this->is_company_details_enabled(),
				'detailedMessages' => $detailed_messages,
				'strings' => [
					'checking' => __( 'Checking the VAT ID and updating checkout totals...', 'lessthanweb-vat-id-checker' ),
					'updating' => __( 'Updating checkout totals...', 'lessthanweb-vat-id-checker' ),
					'updated' => __( 'Checkout totals were recalculated, but the VAT verification result is unavailable.', 'lessthanweb-vat-id-checker' ),
					'updatedConcise' => __( 'VAT ID verification status is unavailable.', 'lessthanweb-vat-id-checker' ),
					'verified' => __( 'VAT ID verified.', 'lessthanweb-vat-id-checker' ),
					'verifiedNotExempt' => __( 'VAT ID verified, but the exemption conditions were not met. Check the billing country, VAT country, and mismatch confirmation.', 'lessthanweb-vat-id-checker' ),
					'verifiedNoTax' => __( 'VAT ID verified; no tax remains in the current checkout totals.', 'lessthanweb-vat-id-checker' ),
					'verifiedTaxRemains' => __( 'VAT ID verified, but tax remains in the checkout totals. The store tax calculation needs review.', 'lessthanweb-vat-id-checker' ),
					'verifiedTaxUnknown' => __( 'VAT ID verified, but the current checkout tax total could not be confirmed.', 'lessthanweb-vat-id-checker' ),
					'invalid' => __( 'VIES confirmed that this VAT ID is invalid; tax was not removed.', 'lessthanweb-vat-id-checker' ),
					'invalidConcise' => __( 'VAT ID is invalid.', 'lessthanweb-vat-id-checker' ),
					'unverifiedConcise' => __( 'VAT ID could not be verified. Please try again.', 'lessthanweb-vat-id-checker' ),
					'unverifiedTaxed' => __( 'VIES could not verify this VAT ID; tax was not removed.', 'lessthanweb-vat-id-checker' ),
					'unverifiedNoTax' => __( 'VIES could not verify this VAT ID; no tax remains under the store tax settings.', 'lessthanweb-vat-id-checker' ),
					'unverifiedTaxRemains' => __( 'VIES could not verify this VAT ID; tax remains in the checkout totals.', 'lessthanweb-vat-id-checker' ),
					'unverifiedTaxUnknown' => __( 'VIES could not verify this VAT ID, and the current checkout tax total could not be confirmed.', 'lessthanweb-vat-id-checker' ),
					'invalidInput' => __( 'The VAT ID could not be checked. Check the VAT country and number format.', 'lessthanweb-vat-id-checker' ),
					'invalidInputConcise' => __( 'Check the VAT country and VAT ID.', 'lessthanweb-vat-id-checker' ),
					'updateFailed' => __( 'Checkout totals could not be refreshed. Please try again before placing your order.', 'lessthanweb-vat-id-checker' ),
				],
			]
		);
	}
}
