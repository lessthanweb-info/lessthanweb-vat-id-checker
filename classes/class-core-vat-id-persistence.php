<?php
namespace lessthanweb\Vat_ID_Checker\Core;

/**
 * Persists current customer data and order-specific verification snapshots.
 *
 * @author	lessthanweb
 * @package	lessthanweb_VAT_ID_Checker
 * @since	1.0.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Stores verification data through WordPress and WooCommerce metadata APIs.
 */
class Vat_ID_Persistence {
	public const CUSTOMER_META_KEY = '_lessthanweb_vat_id_verification';
	public const ORDER_META_KEY = '_lessthanweb_vat_id_verification_history';
	public const VAT_NUMBER_META_KEY = '_vat_number';

	/**
	 * Inject the shared diagnostic logger used for persistence failures.
	 *
	 * @param	Logger	$logger	Plugin diagnostic logger.
	 * @return	void
	 * @since	1.0.0
	 */
	public function __construct( private Logger $logger ) {
		// Keep persistence failures in the same WordPress log shown in the admin UI.
	}

	/**
	 * Save the customer's current VAT ID and its latest verification result.
	 *
	 * @param	int	$customer_id	WordPress customer ID.
	 * @param	string	$country_prefix	VAT country prefix.
	 * @param	string	$vat_number	VAT number.
	 * @param	Verification_Result	$result	Verification result.
	 * @return	bool	Whether the record is stored.
	 * @since	1.0.0
	 */
	public function save_customer_verification( int $customer_id, string $country_prefix, string $vat_number, Verification_Result $result ): bool {
		// Reject anonymous or invalid customer IDs rather than creating orphaned metadata.
		if ( $customer_id <= 0 ) {
			throw new \InvalidArgumentException( 'A valid customer ID is required.' );
		}

		$record = $this->create_record( $country_prefix, $vat_number, $result );
		$full_vat_number = $country_prefix . $vat_number;
		$vat_number_saved = update_user_meta( $customer_id, self::VAT_NUMBER_META_KEY, $full_vat_number ) || get_user_meta( $customer_id, self::VAT_NUMBER_META_KEY, true ) === $full_vat_number;
		$record_saved = update_user_meta( $customer_id, self::CUSTOMER_META_KEY, $record ) || get_user_meta( $customer_id, self::CUSTOMER_META_KEY, true ) === $record;

		// Keep the public VAT value and its verification record in sync, including unchanged writes.
		if ( $vat_number_saved && $record_saved ) {
			return true;
		}

		// Store a fixed event so the admin can diagnose the failure without customer data.
		$this->logger->log( 'error', Log_Event::CUSTOMER_VERIFICATION_SAVE_FAILED );

		return false;
	}

	/**
	 * Remove the customer's saved VAT verification when they clear the account field.
	 *
	 * @param	int	$customer_id	WordPress customer ID.
	 * @return	bool	Whether the record is absent.
	 * @since	1.0.0
	 */
	public function delete_customer_verification( int $customer_id ): bool {
		// Reject anonymous or invalid customer IDs rather than touching unrelated metadata.
		if ( $customer_id <= 0 ) {
			throw new \InvalidArgumentException( 'A valid customer ID is required.' );
		}

		$deleted_record = delete_user_meta( $customer_id, self::CUSTOMER_META_KEY );
		$remaining_record = get_user_meta( $customer_id, self::CUSTOMER_META_KEY, true );
		$deleted_vat_number = delete_user_meta( $customer_id, self::VAT_NUMBER_META_KEY );
		$remaining_vat_number = get_user_meta( $customer_id, self::VAT_NUMBER_META_KEY, true );

		// WordPress returns false when no row changed, so confirm both values are absent.
		if ( ( $deleted_record || $remaining_record === false || $remaining_record === '' ) && ( $deleted_vat_number || $remaining_vat_number === false || $remaining_vat_number === '' ) ) {
			return true;
		}

		// Keep failed removals visible without logging the customer's VAT data.
		$this->logger->log( 'error', Log_Event::CUSTOMER_VERIFICATION_DELETE_FAILED );

		return false;
	}

	/**
	 * Append an immutable verification attempt to an order's history.
	 *
	 * @param	\WC_Order	$order	WooCommerce order.
	 * @param	string	$country_prefix	VAT country prefix.
	 * @param	string	$vat_number	VAT number.
	 * @param	string	$billing_country	Order billing country.
	 * @param	Verification_Result	$result	Verification result.
	 * @return	bool	Whether the record is stored.
	 * @since	1.0.0
	 */
	public function record_order_verification( \WC_Order $order, string $country_prefix, string $vat_number, string $billing_country, Verification_Result $result, array $audit_data = [] ): bool {
		// Read and extend the order's own metadata so this also works with HPOS.
		$history = $order->get_meta( self::ORDER_META_KEY, true );

		if ( $history === '' || $history === null ) {
			$history = [];
		}

		if ( ! is_array( $history ) ) {
			// Preserve malformed history and record only the non-sensitive failure category.
			$this->logger->log( 'error', Log_Event::INVALID_ORDER_VERIFICATION_HISTORY );
			
			return false;
		}

		$record = $this->create_record( $country_prefix, $vat_number, $result );

		$record['billing_country'] = $billing_country;

		if ( array_key_exists( 'mismatch_acknowledged', $audit_data ) ) {
			$record['mismatch_acknowledged'] = $audit_data['mismatch_acknowledged'] === true;
		}

		if ( array_key_exists( 'customer_ip', $audit_data ) ) {
			$customer_ip = is_string( $audit_data['customer_ip'] ) ? $audit_data['customer_ip'] : '';

			$record['customer_ip'] = filter_var( $customer_ip, FILTER_VALIDATE_IP ) !== false ? $customer_ip : '';
		}

		if ( array_key_exists( 'ip_country', $audit_data ) ) {
			$ip_country = is_string( $audit_data['ip_country'] ) ? strtoupper( $audit_data['ip_country'] ) : '';

			$record['ip_country'] = preg_match( '/\A[A-Z]{2}\z/', $ip_country ) === 1 ? $ip_country : '';
		}

		$history[] = $record;

		$order->update_meta_data( self::ORDER_META_KEY, $history );
		$order->update_meta_data( self::VAT_NUMBER_META_KEY, $country_prefix . $vat_number );

		// Save both the audit history and the current invoice-friendly VAT value together.
		if ( $order->save() > 0 ) {
			return true;
		}

		// Keep the failed write visible to store managers without logging order data.
		$this->logger->log( 'error', Log_Event::ORDER_VERIFICATION_SAVE_FAILED );

		return false;
	}

	/**
	 * Read the checkout IP and country from WooCommerce's local geolocation facilities.
	 *
	 * @return	array{customer_ip: string, ip_country: string}
	 * @since	1.0.0
	 */
	public function get_local_ip_audit_data(): array {
		// Avoid external IP or geolocation services; use only WooCommerce's local lookup.
		if ( ! class_exists( '\WC_Geolocation' ) || ! is_callable( [ '\WC_Geolocation', 'get_ip_address' ] ) || ! is_callable( [ '\WC_Geolocation', 'geolocate_ip' ] ) ) {
			return [
				'customer_ip' => '',
				'ip_country' => '',
			];
		}

		$customer_ip = \WC_Geolocation::get_ip_address();

		if ( ! is_string( $customer_ip ) || filter_var( $customer_ip, FILTER_VALIDATE_IP ) === false ) {
			return [
				'customer_ip' => '',
				'ip_country' => '',
			];
		}

		$geolocation = \WC_Geolocation::geolocate_ip( $customer_ip, false, false );
		$ip_country = is_array( $geolocation ) && isset( $geolocation['country'] ) && is_string( $geolocation['country'] ) ? strtoupper( $geolocation['country'] ) : '';

		return [
			'customer_ip' => $customer_ip,
			'ip_country' => preg_match( '/\A[A-Z]{2}\z/', $ip_country ) === 1 ? $ip_country : '',
		];
	}

	/**
	 * Build a minimal verification record.
	 *
	 * @param	string	$country_prefix	VAT country prefix.
	 * @param	string	$vat_number	VAT number.
	 * @param	Verification_Result	$result	Verification result.
	 * @return	array{country_prefix: string, vat_number: string, status: string, reason: string|null, checked_at: string}
	 * @since	1.0.0
	 */
	private function create_record( string $country_prefix, string $vat_number, Verification_Result $result ): array {
		// Store only the submitted identifier, typed outcome, and UTC check time.
		return [
			'country_prefix' => $country_prefix,
			'vat_number' => $vat_number,
			'status' => $result->status->value,
			'reason' => $result->reason?->value,
			'checked_at' => gmdate( 'Y-m-d\TH:i:s\Z' ),
		];
	}
}
