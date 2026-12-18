<?php
namespace lessthanweb\Vat_ID_Checker\Checkout;

/**
 * Adds VAT-ID verification to WooCommerce Classic Checkout.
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
use lessthanweb\Vat_ID_Checker\Core\Verification_Status;
use lessthanweb\Vat_ID_Checker\Core\Vies_Client;

/**
 * Validates Classic Checkout VAT IDs and scopes tax removal to verified cart state.
 */
class Classic_Checkout {
	private const VERIFICATION_SESSION_KEY = 'lessthanweb_vat_id_checker_classic_verification';

	private ?Verification_Result $verification_result = null;
	private string $verification_country = '';
	private string $verification_number = '';
	private string $billing_country = '';
	private bool $remove_tax_for_this_order = false;
	private bool $mismatch_acknowledged = false;
	private array $cart_customer_vat_exemption_states = [];
	private ?array $company_details = null;
	private string $vat_field_status = '';
	private bool $company_details_lookup_requested = false;

	/**
	 * Register Classic Checkout fields and validation.
	 *
	 * @param	Fields	$fields	Shared field definitions.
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
		// Keep checkout behavior on WooCommerce's Classic Checkout hooks.
		add_filter( 'woocommerce_checkout_fields', [ $this, 'add_checkout_fields' ] );
		// Run before Blocks and restore after Blocks so temporary customer changes unwind in reverse order.
		add_action( 'woocommerce_before_calculate_totals', [ $this, 'apply_cart_tax_exemption' ], 10, 1 );
		add_action( 'woocommerce_after_calculate_totals', [ $this, 'restore_cart_tax_exemption' ], 20, 1 );
		add_action( 'woocommerce_after_checkout_validation', [ $this, 'validate_checkout' ], 10, 2 );
		add_action( 'woocommerce_checkout_order_created', [ $this, 'save_order_verification' ] );
		add_action( 'woocommerce_checkout_update_order_review', [ $this, 'update_company_details' ] );
		add_action( 'woocommerce_cart_emptied', [ $this, 'clear_classic_verification_state' ] );
		add_filter( 'woocommerce_update_order_review_fragments', [ $this, 'add_company_details_fragment' ] );
		add_action( 'wp_enqueue_scripts', [ $this, 'enqueue_mismatch_script' ] );
	}

	/**
	 * Add optional VAT country and VAT number fields to the order section.
	 *
	 * @param	array	$checkout_fields	Registered Classic Checkout fields.
	 * @return	array	Checkout fields with VAT-ID inputs.
	 * @since	1.0.0
	 */
	public function add_checkout_fields( array $checkout_fields ): array {
		// Use the shared registry as the source for labels, options, and field help.
		$field_sets = $this->fields->get_fields();
		$vat_country = $field_sets['checkout']['vat_country'] ?? [];
		$vat_number = $field_sets['checkout']['vat_number'] ?? [];
		$mismatch_confirmation = $field_sets['checkout']['vat_mismatch_confirmation'] ?? [];
		$country_options = $this->get_country_options( $vat_country );

		$field_location = $this->fields->get_checkout_location() === 'billing' ? 'billing' : 'order';

		if ( ! isset( $checkout_fields[ $field_location ] ) || ! is_array( $checkout_fields[ $field_location ] ) ) {
			$checkout_fields[ $field_location ] = [];
		}

		$checkout_fields[ $field_location ]['lessthanweb_vat_country'] = [
			'type' => 'select',
			'label' => $this->get_field_text( $vat_country, 'label', __( 'VAT country', 'lessthanweb-vat-id-checker' ) ),
			'description' => $this->get_field_text( $vat_country, 'description', '' ),
			'required' => false,
			'options' => [ '' => __( 'Select a country', 'lessthanweb-vat-id-checker' ) ] + $country_options,
			'default' => $this->get_billing_country_prefix( $checkout_fields, $country_options ),
			'class' => [ 'form-row-first' ],
			'priority' => 120,
		];

		$checkout_fields[ $field_location ]['lessthanweb_vat_number'] = [
			'type' => 'text',
			'label' => $this->get_field_text( $vat_number, 'label', __( 'VAT ID', 'lessthanweb-vat-id-checker' ) ),
			'description' => $this->get_field_text( $vat_number, 'description', '' ),
			'required' => false,
			'class' => [ 'form-row-last' ],
			'priority' => 121,
			'autocomplete' => 'off',
		];

		$checkout_fields[ $field_location ]['lessthanweb_vat_id_mismatch_confirmed'] = [
			'type' => 'checkbox',
			'label' => $this->get_field_text( $mismatch_confirmation, 'label', __( 'I confirm that I am authorized to use this VAT ID for this purchase.', 'lessthanweb-vat-id-checker' ) ),
			'description' => $this->get_field_text( $mismatch_confirmation, 'description', __( 'Shown when the VAT country differs from the billing country. Without confirmation, normal taxes apply.', 'lessthanweb-vat-id-checker' ) ),
			'required' => false,
			'class' => [ 'form-row-wide', 'lessthanweb-vat-id-mismatch-field' ],
			'priority' => 122,
		];

		return $checkout_fields;
	}

	/**
	 * Verify the VAT ID during an explicitly requested Classic Checkout refresh.
	 *
	 * @param	string	$post_data	Serialized checkout form data.
	 * @return	void
	 * @since	1.0.0
	 */
	public function update_company_details( string $post_data ): void {
		$this->company_details = null;
		$this->vat_field_status = '';
		$this->company_details_lookup_requested = false;
		$this->remove_tax_for_this_order = false;

		parse_str( $post_data, $data );

		$lookup_requested = ! empty( $data['lessthanweb_vat_company_lookup'] );
		$country = isset( $data['lessthanweb_vat_country'] ) && is_scalar( $data['lessthanweb_vat_country'] ) ? strtoupper( trim( (string) $data['lessthanweb_vat_country'] ) ) : '';
		$number = isset( $data['lessthanweb_vat_number'] ) && is_scalar( $data['lessthanweb_vat_number'] ) ? strtoupper( trim( (string) $data['lessthanweb_vat_number'] ) ) : '';
		$billing_country = isset( $data['billing_country'] ) && is_scalar( $data['billing_country'] ) ? strtoupper( trim( (string) $data['billing_country'] ) ) : '';
		$confirmation_checked = isset( $data['lessthanweb_vat_id_mismatch_confirmed'] ) && is_scalar( $data['lessthanweb_vat_id_mismatch_confirmed'] )
			? in_array( strtolower( (string) $data['lessthanweb_vat_id_mismatch_confirmed'] ), [ '1', 'yes', 'true', 'on' ], true )
			: false;

		if ( $lookup_requested ) {
			$this->company_details_lookup_requested = true;
		}

		if ( $number === '' ) {
			$this->clear_classic_verification_state();
			return;
		}

		if ( ! $lookup_requested ) {
			$state = $this->get_classic_verification_state();

			if ( is_array( $state ) && hash_equals( $state['vat_id_hash'], $this->get_classic_verification_hash( $country, $number ) ) ) {
				$status = Verification_Status::tryFrom( $state['status'] );

				if ( $status instanceof Verification_Status ) {
					$this->remove_tax_for_this_order = $this->should_remove_tax_for_status( $status, $billing_country, $country, $confirmation_checked )
						&& $this->tax_exemption_policy->allows_tax_removal_for_current_destination( $country );
				}
			} else {
				$this->clear_classic_verification_state();
			}

			return;
		}

		$country_options = $this->get_country_options( $this->fields->get_fields()['checkout']['vat_country'] ?? [] );

		// Return the same field guidance during live checks as on checkout submission.
		if ( ! array_key_exists( $country, $country_options ) ) {
			$this->clear_classic_verification_state();

			if ( $this->is_detailed_checkout_messages_enabled() ) {
				$this->vat_field_status = __( 'Select a supported VAT country for this VAT ID.', 'lessthanweb-vat-id-checker' );
			} else {
				$this->vat_field_status = __( 'Check the VAT country and VAT ID.', 'lessthanweb-vat-id-checker' );
			}

			return;
		}

		if ( preg_match( '/\A[A-Z0-9+*.]{2,12}\z/', $number ) !== 1 ) {
			$this->clear_classic_verification_state();

			if ( $this->is_detailed_checkout_messages_enabled() ) {
				$this->vat_field_status = __( 'Enter a VAT ID using 2 to 12 letters, numbers, or the supported VAT symbols, without spaces.', 'lessthanweb-vat-id-checker' );
			} else {
				$this->vat_field_status = __( 'Check the VAT country and VAT ID.', 'lessthanweb-vat-id-checker' );
			}

			return;
		}

		$result = $this->vies_client->check_vat( $country, $number );
		$this->set_classic_verification_state( $country, $number, $result->status );
		$this->remove_tax_for_this_order = $this->should_remove_tax_for_status( $result->status, $billing_country, $country, $confirmation_checked )
			&& $this->tax_exemption_policy->allows_tax_removal_for_current_destination( $country );

		if ( $result->status === Verification_Status::VALID ) {
			if ( $this->is_detailed_checkout_messages_enabled() ) {
				$this->vat_field_status = __( 'VIES confirmed that this VAT ID is valid.', 'lessthanweb-vat-id-checker' );
			} else {
				$this->vat_field_status = __( 'VAT ID verified.', 'lessthanweb-vat-id-checker' );
			}

			if ( $this->is_company_details_enabled() ) {
				$this->company_details = [
					'name' => $result->company_name,
					'address' => $result->company_address,
				];
			}

			return;
		}

		if ( $this->is_detailed_checkout_messages_enabled() ) {
			if ( $result->status === Verification_Status::INVALID ) {
				$this->vat_field_status = __( 'VIES confirmed that this VAT ID is invalid. Correct it or remove it to continue checkout.', 'lessthanweb-vat-id-checker' );
			} else {
				$this->vat_field_status = __( 'VIES could not verify this VAT ID. This does not mean it is invalid. Please try again later or remove it to continue checkout.', 'lessthanweb-vat-id-checker' );
			}
		} else {
			if ( $result->status === Verification_Status::INVALID ) {
				$this->vat_field_status = __( 'VAT ID is invalid.', 'lessthanweb-vat-id-checker' );
			} else {
				$this->vat_field_status = __( 'VAT ID could not be verified. Please try again.', 'lessthanweb-vat-id-checker' );
			}
		}
	}

	/**
	 * Replace the temporary company-details element during a checkout refresh.
	 *
	 * @param	array	$fragments	WooCommerce checkout HTML fragments.
	 * @return	array	Checkout fragments with the company-details element.
	 * @since	1.0.0
	 */
	public function add_company_details_fragment( array $fragments ): array {
		// Keep details in the current request only; never persist them to an order or customer.
		if ( ! $this->company_details_lookup_requested ) {
			return $fragments;
		}

		$details = $this->company_details;
		$markup = '<div id="lessthanweb-vat-id-status" class="lessthanweb-vat-id-checkout-status" role="status" aria-live="polite">';

		if ( $this->vat_field_status !== '' ) {
			$markup .= '<span>' . esc_html( $this->vat_field_status ) . '</span>';
		}

		if ( is_array( $details ) ) {
			$markup .= $this->vat_field_status !== '' ? '<br>' : '';

			if ( is_string( $details['name'] ?? null ) && $details['name'] !== '' ) {
				$markup .= '<span>' . esc_html( $details['name'] ) . '</span>';
			}

			if ( is_string( $details['address'] ?? null ) && $details['address'] !== '' ) {
				$markup .= is_string( $details['name'] ?? null ) && $details['name'] !== '' ? '<br>' : '';
				$markup .= '<span>' . esc_html( $details['address'] ) . '</span>';
			}
		}

		$fragments['#lessthanweb-vat-id-status'] = $markup . '</div>';

		return $fragments;
	}

	/**
	 * Verify a submitted VAT ID and apply the configured outage behavior.
	 *
	 * @param	array	$data	Sanitized checkout values.
	 * @param	\WP_Error	$errors	Checkout validation errors.
	 * @return	void
	 * @since	1.0.0
	 */
	public function validate_checkout( array $data, \WP_Error $errors ): void {
		// Reset request state so a failed or empty submission cannot reuse a prior result.
		$this->verification_result = null;
		$this->verification_country = '';
		$this->verification_number = '';
		$this->billing_country = '';
		$this->remove_tax_for_this_order = false;
		$this->mismatch_acknowledged = false;

		$submitted_number = isset( $data['lessthanweb_vat_number'] ) && is_scalar( $data['lessthanweb_vat_number'] ) ? trim( (string) $data['lessthanweb_vat_number'] ) : '';

		if ( $submitted_number === '' ) {
			$this->clear_classic_verification_state();

			return;
		}

		$country_options = $this->get_country_options( $this->fields->get_fields()['checkout']['vat_country'] ?? [] );
		$submitted_country = isset( $data['lessthanweb_vat_country'] ) && is_scalar( $data['lessthanweb_vat_country'] ) ? strtoupper( trim( (string) $data['lessthanweb_vat_country'] ) ) : '';
		$normalized_number = strtoupper( $submitted_number );

		// Reject unsupported prefixes and malformed values before making a remote request.
		if ( ! array_key_exists( $submitted_country, $country_options ) ) {
			$this->clear_classic_verification_state();

			if ( $this->is_detailed_checkout_messages_enabled() ) {
				$message = __( 'Select a supported VAT country for this VAT ID.', 'lessthanweb-vat-id-checker' );
			} else {
				$message = __( 'Check the VAT country and VAT ID.', 'lessthanweb-vat-id-checker' );
			}

			$this->add_checkout_error( $errors, 'lessthanweb_vat_country', $message );
			
			return;
		}

		if ( preg_match( '/\A[A-Z0-9+*.]{2,12}\z/', $normalized_number ) !== 1 ) {
			$this->clear_classic_verification_state();

			if ( $this->is_detailed_checkout_messages_enabled() ) {
				$message = __( 'Enter a VAT ID using 2 to 12 letters, numbers, or the supported VAT symbols, without spaces.', 'lessthanweb-vat-id-checker' );
			} else {
				$message = __( 'Check the VAT country and VAT ID.', 'lessthanweb-vat-id-checker' );
			}

			$this->add_checkout_error( $errors, 'lessthanweb_vat_number', $message );
			
			return;
		}

		$this->billing_country = isset( $data['billing_country'] ) && is_scalar( $data['billing_country'] ) ? strtoupper( (string) $data['billing_country'] ) : '';
		$country_mismatch = $this->is_country_mismatch( $this->billing_country, $submitted_country );
		
		$confirmation_checked = isset( $data['lessthanweb_vat_id_mismatch_confirmed'] ) && is_scalar( $data['lessthanweb_vat_id_mismatch_confirmed'] )
			? in_array( strtolower( (string) $data['lessthanweb_vat_id_mismatch_confirmed'] ), [ '1', 'yes', 'true', 'on' ], true )
			: false;

		$this->mismatch_acknowledged = $country_mismatch && $confirmation_checked;
		$result = $this->vies_client->check_vat( $submitted_country, $normalized_number );
		$this->set_classic_verification_state( $submitted_country, $normalized_number, $result->status );

		if ( $result->status === Verification_Status::INVALID ) {
			if ( $this->is_detailed_checkout_messages_enabled() ) {
				$message = __( 'VIES confirmed that this VAT ID is invalid. Correct it or remove it to continue checkout.', 'lessthanweb-vat-id-checker' );
			} else {
				$message = __( 'VAT ID is invalid.', 'lessthanweb-vat-id-checker' );
			}

			$this->add_checkout_error( $errors, 'lessthanweb_vat_number', $message );
			
			return;
		}

		if ( $result->status === Verification_Status::UNVERIFIED && $this->is_outage_policy_blocked() ) {
			if ( $this->is_detailed_checkout_messages_enabled() ) {
				$message = __( 'VIES could not verify this VAT ID. This does not mean it is invalid. Please try again later or remove it to continue checkout.', 'lessthanweb-vat-id-checker' );
			} else {
				$message = __( 'VAT ID could not be verified. Please try again.', 'lessthanweb-vat-id-checker' );
			}

			$this->add_checkout_error( $errors, 'lessthanweb_vat_number', $message );
			
			return;
		}

		$this->verification_result = $result;
		$this->verification_country = $submitted_country;
		$this->verification_number = $normalized_number;
		
		// Apply domestic tax retention using the selected VAT country rather than the customer tax destination.
		$this->remove_tax_for_this_order = $this->should_remove_tax_for_status( $result->status, $this->billing_country, $submitted_country, $confirmation_checked )
			&& $this->tax_exemption_policy->allows_tax_removal_for_current_destination( $submitted_country );

		// Recalculate the order totals before checkout creates the order.
		if ( $this->remove_tax_for_this_order && ! $this->recalculate_cart_totals() ) {
			$this->remove_tax_for_this_order = false;
			$this->verification_result = null;

			$this->logger->log( 'error', Log_Event::CHECKOUT_TAX_RECALCULATION_FAILED );

			$this->add_checkout_error( $errors, 'lessthanweb_vat_number', __( 'The checkout taxes could not be recalculated. Please try again.', 'lessthanweb-vat-id-checker' ) );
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

		// Apply only a verified result that remains eligible for the current tax destination.
		if ( $this->remove_tax_for_this_order ) {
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
	 * Append the successful checkout verification to the saved order history.
	 *
	 * @param	\WC_Order	$order	Created WooCommerce order.
	 * @return	void
	 * @since	1.0.0
	 */
	public function save_order_verification( \WC_Order $order ): void {
		$this->clear_classic_verification_state();

		// Save only IDs that passed checkout validation and were allowed to proceed.
		if ( $this->verification_result === null ) {
			return;
		}

		// Order creation recalculates taxes independently of the already-exempt cart totals.
		if ( $this->remove_tax_for_this_order ) {
			$order->update_meta_data( 'is_vat_exempt', 'yes' );
			$order->calculate_taxes();
			$order->calculate_totals( false );
		}

		$this->persistence->record_order_verification(
			$order,
			$this->verification_country,
			$this->verification_number,
			$this->billing_country,
			$this->verification_result,
			$this->persistence->get_local_ip_audit_data() + [
				'mismatch_acknowledged' => $this->mismatch_acknowledged,
			]
		);

		// Stop applying the request-scoped exemption after this order is saved.
		$this->remove_tax_for_this_order = false;
		$this->verification_result = null;
		$this->mismatch_acknowledged = false;
	}

	/**
	 * Load the conditional mismatch control only on Classic Checkout pages.
	 *
	 * @return	void
	 * @since	1.0.0
	 */
	public function enqueue_mismatch_script(): void {
		// Avoid loading the Classic Checkout behavior on unrelated pages or Checkout Blocks.
		if ( ! function_exists( 'is_checkout' ) || ! is_checkout() || ( function_exists( 'is_order_received_page' ) && is_order_received_page() ) ) {
			return;
		}

		$post_id = function_exists( 'get_queried_object_id' ) ? get_queried_object_id() : 0;

		if ( $post_id > 0 && function_exists( 'has_block' ) && has_block( 'woocommerce/checkout', $post_id ) ) {
			return;
		}

		// Match the VAT country selector's spacing and height to the paired text input.
		wp_enqueue_style( 'lessthanweb-vat-id-checker-classic-checkout', LESSTHANWEB_VAT_ID_CHECKER_URL . 'assets/checkout/css/classic-checkout.css', [], LESSTHANWEB_VAT_ID_CHECKER_VERSION );

		wp_enqueue_script(
			'lessthanweb-vat-id-checker-classic-mismatch',
			LESSTHANWEB_VAT_ID_CHECKER_URL . 'assets/checkout/js/classic-mismatch.js',
			[ 'jquery' ],
			LESSTHANWEB_VAT_ID_CHECKER_VERSION,
			true
		);

		wp_localize_script(
			'lessthanweb-vat-id-checker-classic-mismatch',
			'lessthanwebVatIdCheckerClassic',
			[
				'checking' => __( 'Checking VAT ID...', 'lessthanweb-vat-id-checker' ),
			]
		);
	}

	/**
	 * Check whether VIES-returned company details are enabled for checkout.
	 *
	 * @return	bool	Whether company details should be requested.
	 * @since	1.0.0
	 */
	private function is_company_details_enabled(): bool {
		// Keep the default off until the merchant explicitly enables the display.
		$settings = get_option( LESSTHANWEB_VAT_ID_CHECKER_SETTINGS_OPTION, [] );

		return is_array( $settings ) && ! empty( $settings['show_company_details'] );
	}

	/**
	 * Check whether the store has enabled detailed checkout status messages.
	 *
	 * @return	bool	Whether detailed checkout messages are enabled.
	 * @since	1.0.0
	 */
	private function is_detailed_checkout_messages_enabled(): bool {
		// Treat missing or unsupported values as concise to preserve the new default.
		$settings = get_option( LESSTHANWEB_VAT_ID_CHECKER_SETTINGS_OPTION, [] );

		return is_array( $settings ) && isset( $settings['checkout_message_detail'] ) && $settings['checkout_message_detail'] === 'detailed';
	}

	/**
	 * Store the current Classic Checkout verification without retaining the VAT ID.
	 *
	 * @param	string	$country	VIES country prefix.
	 * @param	string	$number	Normalized VAT ID.
	 * @param	Verification_Status	$status	VIES status.
	 * @return	void
	 * @since	1.0.0
	 */
	private function set_classic_verification_state( string $country, string $number, Verification_Status $status ): void {
		$session = $this->get_classic_checkout_session();

		if ( $session !== null ) {
			$session->set(
				self::VERIFICATION_SESSION_KEY,
				[
					'vat_id_hash' => $this->get_classic_verification_hash( $country, $number ),
					'status' => $status->value,
				]
			);
		}
	}

	/**
	 * Return the cached Classic Checkout verification for the current WooCommerce session.
	 *
	 * @return	array|null	Verified VAT ID hash and status, if available.
	 * @since	1.0.0
	 */
	private function get_classic_verification_state(): ?array {
		$session = $this->get_classic_checkout_session();

		if ( $session === null ) {
			return null;
		}

		$state = $session->get( self::VERIFICATION_SESSION_KEY );

		if ( ! is_array( $state ) || ! isset( $state['vat_id_hash'], $state['status'] ) || ! is_string( $state['vat_id_hash'] ) || $state['vat_id_hash'] === '' || ! is_string( $state['status'] ) || Verification_Status::tryFrom( $state['status'] ) === null ) {
			return null;
		}

		return $state;
	}

	/**
	 * Remove the cached Classic Checkout verification.
	 *
	 * @return	void
	 * @since	1.0.0
	 */
	public function clear_classic_verification_state(): void {
		$session = $this->get_classic_checkout_session();

		if ( $session !== null ) {
			$session->set( self::VERIFICATION_SESSION_KEY, null );
		}
	}

	/**
	 * Return the WooCommerce session when it supports the required accessors.
	 *
	 * @return	object|null	WooCommerce session or null when unavailable.
	 * @since	1.0.0
	 */
	private function get_classic_checkout_session(): ?object {
		$woocommerce = function_exists( 'WC' ) ? WC() : null;

		if ( ! is_object( $woocommerce ) || ! isset( $woocommerce->session ) || ! is_object( $woocommerce->session ) || ! is_callable( [ $woocommerce->session, 'get' ] ) || ! is_callable( [ $woocommerce->session, 'set' ] ) ) {
			return null;
		}

		return $woocommerce->session;
	}

	/**
	 * Hash the country and VAT ID so checkout refreshes can match verification state safely.
	 *
	 * @param	string	$country	VIES country prefix.
	 * @param	string	$number	VAT ID.
	 * @return	string	Keyed hash of the normalized VAT ID input.
	 * @since	1.0.0
	 */
	private function get_classic_verification_hash( string $country, string $number ): string {
		return wp_hash( strtoupper( trim( $country ) ) . "\0" . strtoupper( trim( $number ) ), 'auth' );
	}

	/**
	 * Determine whether a result and mismatch confirmation allow tax removal.
	 *
	 * @param	Verification_Status	$status	VIES result status.
	 * @param	string	$billing_country	Checkout billing country.
	 * @param	string	$vat_country	VAT country prefix.
	 * @param	bool	$confirmation_checked	Whether the mismatch control is checked.
	 * @return	bool	Whether the verification qualifies for tax removal.
	 * @since	1.0.0
	 */
	private function should_remove_tax_for_status( Verification_Status $status, string $billing_country, string $vat_country, bool $confirmation_checked ): bool {
		$country_mismatch = $this->is_country_mismatch( $billing_country, $vat_country );
		$result_allows_removal = $status === Verification_Status::VALID || ( $status === Verification_Status::UNVERIFIED && ! $this->is_outage_policy_blocked() && $this->is_unverified_tax_removal_enabled() );

		return $result_allows_removal && ( ! $country_mismatch || $confirmation_checked );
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
	 * Return validated country choices from the shared checkout field definition.
	 *
	 * @param	array	$field	Field definition.
	 * @return	array	VIES country prefixes and labels.
	 * @since	1.0.0
	 */
	private function get_country_options( array $field ): array {
		// Restrict submitted prefixes to the configured VIES country options.
		$options = isset( $field['options'] ) && is_array( $field['options'] ) ? $field['options'] : [];
		$valid_options = [];

		foreach ( $options as $country_code => $label ) {
			if ( ! is_string( $country_code ) || ! is_scalar( $label ) ) {
				continue;
			}

			$country_code = strtoupper( $country_code );

			if ( preg_match( '/\A[A-Z]{2}\z/', $country_code ) === 1 ) {
				$valid_options[ $country_code ] = (string) $label;
			}
		}

		return $valid_options;
	}

	/**
	 * Choose a supported VAT prefix from the checkout billing-country default.
	 *
	 * @param	array	$checkout_fields	Registered checkout fields.
	 * @param	array	$country_options	Supported VIES countries.
	 * @return	string	Supported country prefix or an empty value.
	 * @since	1.0.0
	 */
	private function get_billing_country_prefix( array $checkout_fields, array $country_options ): string {
		// Keep the VAT country independent while preselecting a matching billing country.
		$billing_country = $checkout_fields['billing']['billing_country']['default'] ?? '';
		$billing_country = is_string( $billing_country ) ? strtoupper( $billing_country ) : '';
		$vat_country = $billing_country === 'GR' ? 'EL' : $billing_country;

		return isset( $country_options[ $vat_country ] ) ? $vat_country : '';
	}

	/**
	 * Return whether an unavailable VIES result should block checkout.
	 *
	 * @return	bool	Whether the configured outage policy blocks checkout.
	 * @since	1.0.0
	 */
	private function is_outage_policy_blocked(): bool {
		// Match the setting key defined in the shared field registry.
		$settings = get_option( LESSTHANWEB_VAT_ID_CHECKER_SETTINGS_OPTION, [] );

		$policy = is_array( $settings ) && isset( $settings['outage_policy'] ) && is_string( $settings['outage_policy'] ) ? sanitize_key( $settings['outage_policy'] ) : 'allow';

		return $policy === 'block';
	}

	/**
	 * Return whether the store explicitly allows tax removal for unverified IDs.
	 *
	 * @return	bool	Whether unverified VAT IDs may remove tax.
	 * @since	1.0.0
	 */
	private function is_unverified_tax_removal_enabled(): bool {
		// Keep the default off unless the store has explicitly enabled the setting.
		$settings = get_option( LESSTHANWEB_VAT_ID_CHECKER_SETTINGS_OPTION, [] );

		return is_array( $settings ) && ! empty( $settings['remove_tax_when_unverified'] );
	}

	/**
	 * Recalculate the cart while the request-scoped VAT exemption filter is active.
	 *
	 * @return	bool	Whether WooCommerce's cart calculation was available.
	 * @since	1.0.0
	 */
	private function recalculate_cart_totals(): bool {
		// Do not accept an untaxed order if WooCommerce cannot recalculate its cart.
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
	 * Add a field-associated checkout validation error.
	 *
	 * @param	\WP_Error	$errors	Checkout validation errors.
	 * @param	string	$field_key	Checkout field key.
	 * @param	string	$message	Customer-facing error.
	 * @return	void
	 * @since	1.0.0
	 */
	private function add_checkout_error( \WP_Error $errors, string $field_key, string $message ): void {
		// Attach the message to the field so WooCommerce can identify its source.
		$errors->add( $field_key, $message, [ 'id' => $field_key ] );
	}

	/**
	 * Return a scalar field label or description with a safe fallback.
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
}
