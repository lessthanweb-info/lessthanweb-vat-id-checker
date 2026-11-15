<?php
namespace lessthanweb\Vat_ID_Checker\Account;

/**
 * Displays and verifies the customer's current VAT ID in My Account.
 *
 * @author	lessthanweb
 * @package	lessthanweb_VAT_ID_Checker
 * @since	1.0.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use lessthanweb\Vat_ID_Checker\Core\Fields;
use lessthanweb\Vat_ID_Checker\Core\Vat_ID_Persistence;
use lessthanweb\Vat_ID_Checker\Core\Verification_Result;
use lessthanweb\Vat_ID_Checker\Core\Verification_Status;
use lessthanweb\Vat_ID_Checker\Core\Vies_Client;

/**
 * Handles the WooCommerce account form lifecycle for customer VAT data.
 */
class My_Account {
	private const NONCE_ACTION = 'lessthanweb-vat-id-checker-save-account-details';
	private const NONCE_FIELD = 'lessthanweb_vat_id_account_nonce';

	private ?array $pending_update = null;

	/**
	 * Register account form rendering, validation, and persistence.
	 *
	 * @param	Fields	$fields	Shared field definitions.
	 * @param	Vies_Client	$vies_client	Server-side VIES client.
	 * @param	Vat_ID_Persistence	$persistence	Customer verification persistence.
	 * @return	void
	 * @since	1.0.0
	 */
	public function __construct(
		private Fields $fields,
		private Vies_Client $vies_client,
		private Vat_ID_Persistence $persistence
	) {
		// Use WooCommerce's account form lifecycle so only successfully saved forms update VAT data.
		add_action( 'woocommerce_edit_account_form', [ $this, 'render_fields' ] );
		add_action( 'woocommerce_save_account_details_errors', [ $this, 'validate_account_details' ], 10, 2 );
		add_action( 'woocommerce_save_account_details', [ $this, 'save_account_details' ] );
	}

	/**
	 * Render the saved verification status and editable VAT fields.
	 *
	 * @return	void
	 * @since	1.0.0
	 */
	public function render_fields(): void {
		// Load the current record and shared account field definitions.
		$customer_id = get_current_user_id();
		$record = get_user_meta( $customer_id, Vat_ID_Persistence::CUSTOMER_META_KEY, true );
		$record = is_array( $record ) ? $record : [];
		$field_sets = $this->fields->get_fields();
		$account_fields = $field_sets['my_account'] ?? [];
		$country_field = is_array( $account_fields['vat_country'] ?? null ) ? $account_fields['vat_country'] : [];
		$number_field = is_array( $account_fields['vat_number'] ?? null ) ? $account_fields['vat_number'] : [];
		$countries = $this->get_country_options( $country_field );
		$country = isset( $record['country_prefix'] ) && is_string( $record['country_prefix'] ) && isset( $countries[ $record['country_prefix'] ] ) ? $record['country_prefix'] : '';
		$number = isset( $record['vat_number'] ) && is_string( $record['vat_number'] ) ? $record['vat_number'] : '';
		$country_description = $this->get_field_text( $country_field, 'description', __( 'Select the country prefix used for this VAT ID.', 'lessthanweb-vat-id-checker' ) );
		$number_description = $this->get_field_text( $number_field, 'description', __( 'Enter the VAT identification number without its country prefix. Leave it empty to remove it.', 'lessthanweb-vat-id-checker' ) );

		// Show the most recent result beside the values it describes.
		echo '<fieldset class="lessthanweb-vat-id-account-fields"><legend>' . esc_html__( 'VAT ID verification', 'lessthanweb-vat-id-checker' ) . '</legend>';
		
		// Protect customer VAT changes independently of the surrounding WooCommerce account form.
		wp_nonce_field( self::NONCE_ACTION, self::NONCE_FIELD );
		
		$this->render_status( $record );

		echo '<p class="woocommerce-form-row woocommerce-form-row--wide form-row form-row-wide">';
		echo '<label for="lessthanweb_vat_country">' . esc_html( $this->get_field_text( $country_field, 'label', __( 'VAT country', 'lessthanweb-vat-id-checker' ) ) ) . '</label>';
		echo '<select name="lessthanweb_vat_country" id="lessthanweb_vat_country" aria-describedby="lessthanweb_vat_country_description" autocomplete="off">';
		echo '<option value="">' . esc_html__( 'Select a country', 'lessthanweb-vat-id-checker' ) . '</option>';

		foreach ( $countries as $country_code => $country_label ) {
			echo '<option value="' . esc_attr( $country_code ) . '"' . selected( $country, $country_code, false ) . '>' . esc_html( $country_label ) . '</option>';
		}

		echo '</select>';
		echo '<span id="lessthanweb_vat_country_description" class="description">' . esc_html( $country_description ) . '</span></p>';
		echo '<p class="woocommerce-form-row woocommerce-form-row--wide form-row form-row-wide">';
		echo '<label for="lessthanweb_vat_number">' . esc_html( $this->get_field_text( $number_field, 'label', __( 'VAT ID', 'lessthanweb-vat-id-checker' ) ) ) . '</label>';
		echo '<input type="text" class="woocommerce-Input woocommerce-Input--text input-text" name="lessthanweb_vat_number" id="lessthanweb_vat_number" value="' . esc_attr( $number ) . '" aria-describedby="lessthanweb_vat_number_description" autocomplete="off">';
		echo '<span id="lessthanweb_vat_number_description" class="description">' . esc_html( $number_description ) . '</span>';
		echo '</p></fieldset>';
	}

	/**
	 * Validate and check a submitted account VAT ID before WooCommerce saves.
	 *
	 * @param	\WP_Error	$errors	Account form validation errors.
	 * @param	\WP_User	$user	Customer being updated.
	 * @return	void
	 * @since	1.0.0
	 */
	public function validate_account_details( \WP_Error $errors, \WP_User $user ): void {
		// Prevent a repeated validation pass from reusing a result from an earlier pass.
		$this->pending_update = null;

		// Require this plugin's account-form nonce before reading VAT fields.
		$nonce = isset( $_POST[ self::NONCE_FIELD ] ) && is_string( $_POST[ self::NONCE_FIELD ] ) ? sanitize_text_field( wp_unslash( $_POST[ self::NONCE_FIELD ] ) ) : '';

		if ( ! wp_verify_nonce( $nonce, self::NONCE_ACTION ) ) {
			$errors->add( 'lessthanweb_vat_id_nonce', __( 'Please reload the account form and try again.', 'lessthanweb-vat-id-checker' ) );
			
			return;
		}

		// Ignore unrelated account submissions that do not include this integration's fields.
		if ( ! isset( $_POST['lessthanweb_vat_country'] ) && ! isset( $_POST['lessthanweb_vat_number'] ) ) {
			return;
		}

		if ( $errors->has_errors() ) {
			return;
		}

		if ( ! isset( $_POST['lessthanweb_vat_country'] ) || ! isset( $_POST['lessthanweb_vat_number'] ) || ! is_scalar( $_POST['lessthanweb_vat_country'] ) || ! is_scalar( $_POST['lessthanweb_vat_number'] ) ) {
			$errors->add( 'lessthanweb_vat_id', __( 'Please submit both VAT ID fields using the account form.', 'lessthanweb-vat-id-checker' ) );
			
			return;
		}

		$country = strtoupper( trim( sanitize_text_field( wp_unslash( (string) $_POST['lessthanweb_vat_country'] ) ) ) );
		$number = strtoupper( trim( sanitize_text_field( wp_unslash( (string) $_POST['lessthanweb_vat_number'] ) ) ) );

		if ( $number === '' ) {
			$this->pending_update = [
				'customer_id' => $user->ID,
				'country' => '',
				'number' => '',
				'result' => null,
			];
			return;
		}

		// Match checkout's accepted number shape and shared VIES country list before sending a request.
		$field_sets = $this->fields->get_fields();
		$country_field = is_array( $field_sets['my_account']['vat_country'] ?? null ) ? $field_sets['my_account']['vat_country'] : [];
		$countries = $this->get_country_options( $country_field );

		if ( ! isset( $countries[ $country ] ) ) {
			$errors->add( 'lessthanweb_vat_country', __( 'Select a supported VAT country for this VAT ID.', 'lessthanweb-vat-id-checker' ) );
			
			return;
		}

		if ( preg_match( '/\A[A-Z0-9+*.]{2,12}\z/', $number ) !== 1 ) {
			$errors->add( 'lessthanweb_vat_number', __( 'Enter a VAT ID using 2 to 12 letters, numbers, or the supported VAT symbols, without spaces.', 'lessthanweb-vat-id-checker' ) );
			
			return;
		}

		// Store every explicit outcome, including invalid and unavailable, so the account shows the latest check.
		$result = $this->vies_client->check_vat( $country, $number );
		
		$this->pending_update = [
			'customer_id' => $user->ID,
			'country' => $country,
			'number' => $number,
			'result' => $result,
		];
	}

	/**
	 * Persist the checked VAT data only after WooCommerce accepts the account form.
	 *
	 * @param	int	$customer_id	Customer whose account details were saved.
	 * @return	void
	 * @since	1.0.0
	 */
	public function save_account_details( int $customer_id ): void {
		// Ignore missing or mismatched validation state rather than saving unchecked form values.
		if ( ! is_array( $this->pending_update ) || $this->pending_update['customer_id'] !== $customer_id ) {
			return;
		}

		if ( $this->pending_update['result'] === null ) {
			$saved = $this->persistence->delete_customer_verification( $customer_id );
		} else {
			/** @var Verification_Result $result */
			$result = $this->pending_update['result'];

			$saved = $this->persistence->save_customer_verification(
				$customer_id,
				$this->pending_update['country'],
				$this->pending_update['number'],
				$result
			);
		}

		// Report metadata failures instead of implying that the VAT data was updated.
		if ( ! $saved && function_exists( 'wc_add_notice' ) ) {
			wc_add_notice( __( 'Your account was saved, but the VAT ID could not be updated. Please try again.', 'lessthanweb-vat-id-checker' ), 'error' );
		}

		$this->pending_update = null;
	}

	/**
	 * Display the current result as a translated account status.
	 *
	 * @param	array	$record	Stored customer verification.
	 * @return	void
	 * @since	1.0.0
	 */
	private function render_status( array $record ): void {
		// Do not show a status for absent or malformed customer metadata.
		$status = isset( $record['status'] ) && is_string( $record['status'] ) ? $record['status'] : '';

		if ( ! in_array( $status, [ 'valid', 'invalid', 'unverified' ], true ) ) {
			return;
		}

		$labels = [
			'valid' => __( 'Valid', 'lessthanweb-vat-id-checker' ),
			'invalid' => __( 'Invalid', 'lessthanweb-vat-id-checker' ),
			'unverified' => __( 'Unable to verify (pending)', 'lessthanweb-vat-id-checker' ),
		];

		echo '<p class="lessthanweb-vat-id-status lessthanweb-vat-id-status--' . esc_attr( $status ) . '">';
		echo '<strong>' . esc_html__( 'Latest verification:', 'lessthanweb-vat-id-checker' ) . '</strong> ' . esc_html( $labels[ $status ] );

		if ( $status === Verification_Status::UNVERIFIED->value ) {
			$reason = isset( $record['reason'] ) && is_string( $record['reason'] ) ? $record['reason'] : '';
			
			echo ' — ' . esc_html( $this->get_reason_label( $reason ) );
		}

		$checked_at = isset( $record['checked_at'] ) && is_string( $record['checked_at'] ) ? strtotime( $record['checked_at'] ) : false;

		if ( $checked_at !== false ) {
			$date_format = (string) get_option( 'date_format', 'F j, Y' );
			$time_format = (string) get_option( 'time_format', 'g:i a' );

			echo ' <span class="lessthanweb-vat-id-checked-at">' . esc_html( 
				sprintf(
					/* translators: %s: date and time of verification. */
					__( 'Checked %s', 'lessthanweb-vat-id-checker' ), 
					wp_date( $date_format . ' ' . $time_format, $checked_at ) 
				)
			) . '</span>';
		}

		echo '</p>';
	}

	/**
	 * Return supported country options from the shared account field registry.
	 *
	 * @param	array	$field	Country field definition.
	 * @return	array	Supported country codes and labels.
	 * @since	1.0.0
	 */
	private function get_country_options( array $field ): array {
		// Keep account choices aligned with checkout and reject malformed extensions.
		$options = isset( $field['options'] ) && is_array( $field['options'] ) ? $field['options'] : [];

		$countries = [];

		foreach ( $options as $country_code => $label ) {
			$country_code = is_string( $country_code ) ? strtoupper( $country_code ) : '';

			if ( preg_match( '/\A[A-Z]{2}\z/', $country_code ) === 1 && is_scalar( $label ) ) {
				$countries[ $country_code ] = (string) $label;
			}
		}

		return $countries;
	}

	/**
	 * Return a translated explanation for an unverified result reason.
	 *
	 * @param	string	$reason	Verification reason.
	 * @return	string	Customer-facing reason.
	 * @since	1.0.0
	 */
	private function get_reason_label( string $reason ): string {
		// Keep stored reason codes stable while translating their account display.
		$labels = [
			'invalid_input' => __( 'The VAT ID could not be checked.', 'lessthanweb-vat-id-checker' ),
			'transport_error' => __( 'The VIES service could not be reached.', 'lessthanweb-vat-id-checker' ),
			'timeout' => __( 'The VIES service did not respond in time.', 'lessthanweb-vat-id-checker' ),
			'rate_limited' => __( 'The VIES service is receiving too many requests.', 'lessthanweb-vat-id-checker' ),
			'service_unavailable' => __( 'The VIES service is temporarily unavailable.', 'lessthanweb-vat-id-checker' ),
			'http_error' => __( 'The VIES service returned an error.', 'lessthanweb-vat-id-checker' ),
			'http_method_not_allowed' => __( 'The VIES service temporarily rejected the request.', 'lessthanweb-vat-id-checker' ),
			'soap_fault' => __( 'The VIES service could not complete the request.', 'lessthanweb-vat-id-checker' ),
			'malformed_response' => __( 'The VIES service returned an unreadable response.', 'lessthanweb-vat-id-checker' ),
			'parser_unavailable' => __( 'This site could not read the VIES response.', 'lessthanweb-vat-id-checker' ),
		];

		return $labels[ $reason ] ?? __( 'The VAT ID could not be verified. You can try again later.', 'lessthanweb-vat-id-checker' );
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
		// Ignore malformed extension-provided text instead of rendering non-scalar values.
		return isset( $field[ $key ] ) && is_scalar( $field[ $key ] ) ? (string) $field[ $key ] : $fallback;
	}
}
