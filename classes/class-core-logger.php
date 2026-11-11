<?php
namespace lessthanweb\Vat_ID_Checker\Core;

/**
 * Stores a bounded list of VIES diagnostic reasons without customer data.
 *
 * @author	lessthanweb
 * @package	lessthanweb_VAT_ID_Checker
 * @since	1.0.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Keeps only a level, UTC timestamp, and typed verification reason per entry.
 */
class Logger {
	public const OPTION_NAME = 'lessthanweb_vat_id_checker_logs';
	public const MAX_ENTRIES = 100;
	public const RETENTION_DAYS = 30;

	private const LEVELS = [ 'debug', 'info', 'warning', 'error' ];

	/**
	 * Add a diagnostic reason or operational event to the bounded log.
	 *
	 * @param	string	$level	Diagnostic severity.
	 * @param	Verification_Reason|Log_Event	$reason	Typed reason or operational event.
	 * @return	bool	Whether the entry was saved.
	 * @since	1.0.0
	 */
	public function log( string $level, Verification_Reason|Log_Event $reason ): bool {
		// Accept only fixed severity labels and enum reasons, never free-form data.
		if ( ! in_array( $level, self::LEVELS, true ) ) {
			throw new \InvalidArgumentException( 'Unsupported diagnostic log level.' );
		}

		$entries = $this->get_entries();

		$entries[] = [
			'timestamp' => gmdate( 'Y-m-d H:i:s' ),
			'level' => $level,
			'reason' => $reason->value,
		];

		$entries = array_slice( $entries, -self::MAX_ENTRIES );

		// Keep operational diagnostics out of WordPress's autoloaded options.
		$saved = update_option( self::OPTION_NAME, $entries, false );

		if ( $saved || get_option( self::OPTION_NAME, [] ) === $entries ) {
			return true;
		}

		return false;
	}

	/**
	 * Return valid, unexpired entries, newest last.
	 *
	 * @return	array
	 * @since	1.0.0
	 */
	public function get_entries(): array {
		// Recheck option data before displaying or appending it.
		$stored_entries = get_option( self::OPTION_NAME, [] );

		if ( ! is_array( $stored_entries ) ) {
			return [];
		}

		$cutoff = time() - ( self::RETENTION_DAYS * DAY_IN_SECONDS );
		$entries = [];

		foreach ( $stored_entries as $entry ) {
			if ( ! is_array( $entry ) || count( $entry ) !== 3 || ! isset( $entry['timestamp'], $entry['level'], $entry['reason'] ) ) {
				continue;
			}

			$timestamp = is_string( $entry['timestamp'] ) ? strtotime( $entry['timestamp'] . ' UTC' ) : false;
			$reason_value = is_string( $entry['reason'] ) ? $entry['reason'] : '';
			$reason_is_valid = Verification_Reason::tryFrom( $reason_value ) !== null || Log_Event::tryFrom( $reason_value ) !== null;

			if ( $timestamp === false || $timestamp < $cutoff || ! is_string( $entry['level'] ) || ! in_array( $entry['level'], self::LEVELS, true ) || ! $reason_is_valid ) {
				continue;
			}

			$entries[] = [
				'timestamp' => gmdate( 'Y-m-d H:i:s', $timestamp ),
				'level' => $entry['level'],
				'reason' => $reason_value,
			];
		}

		$entries = array_slice( $entries, -self::MAX_ENTRIES );

		// Remove expired or malformed rows from storage instead of only hiding them.
		if ( $entries !== $stored_entries ) {
			update_option( self::OPTION_NAME, $entries, false );
		}

		return $entries;
	}

	/**
	 * Return a translated, customer-safe explanation for a stored event.
	 *
	 * @param	string	$reason	Stored verification reason or operational event.
	 * @return	string	Human-readable diagnostic message.
	 * @since	1.0.0
	 */
	public function get_message( string $reason ): string {
		// Keep displayed details helpful without storing VAT IDs or raw service responses.
		return match ( $reason ) {
			'invalid_input' => __( 'A VAT ID could not be checked because the input was invalid.', 'lessthanweb-vat-id-checker' ),
			'transport_error' => __( 'The plugin could not connect to the VIES service.', 'lessthanweb-vat-id-checker' ),
			'timeout' => __( 'The VIES service did not respond before the request timed out.', 'lessthanweb-vat-id-checker' ),
			'rate_limited' => __( 'The VIES service temporarily limited verification requests.', 'lessthanweb-vat-id-checker' ),
			'service_unavailable' => __( 'The VIES service is currently unavailable.', 'lessthanweb-vat-id-checker' ),
			'http_error' => __( 'The VIES service returned an unsuccessful response.', 'lessthanweb-vat-id-checker' ),
			'http_method_not_allowed' => __( 'The VIES service rejected the VAT check request with HTTP 405 (Method Not Allowed).', 'lessthanweb-vat-id-checker' ),
			'soap_fault' => __( 'The VIES service returned an error while processing a request.', 'lessthanweb-vat-id-checker' ),
			'malformed_response' => __( 'The VIES service returned a response that could not be read.', 'lessthanweb-vat-id-checker' ),
			'parser_unavailable' => __( 'This server cannot read VIES responses because its XML parser is unavailable.', 'lessthanweb-vat-id-checker' ),
			'customer_verification_save_failed' => __( 'The customer VAT verification could not be saved.', 'lessthanweb-vat-id-checker' ),
			'customer_verification_delete_failed' => __( 'The customer VAT verification could not be removed.', 'lessthanweb-vat-id-checker' ),
			'invalid_order_verification_history' => __( 'An order has invalid VAT verification history. Its existing history was left unchanged.', 'lessthanweb-vat-id-checker' ),
			'order_verification_save_failed' => __( 'The order VAT verification could not be saved.', 'lessthanweb-vat-id-checker' ),
			'checkout_tax_recalculation_failed' => __( 'WooCommerce could not recalculate checkout taxes for an eligible VAT ID.', 'lessthanweb-vat-id-checker' ),
			'tax_destination_unavailable' => __( 'WooCommerce could not determine the tax destination, so tax was not removed for the VAT ID.', 'lessthanweb-vat-id-checker' ),
			'invalid_verification_stats' => __( 'The VAT verification statistics could not be read because the saved data is malformed.', 'lessthanweb-vat-id-checker' ),
			'verification_stats_save_failed' => __( 'The latest VAT verification could not be added to the dashboard statistics.', 'lessthanweb-vat-id-checker' ),
			'pro_license_validation_failed' => __( 'The Pro license service returned an unusable or unsuccessful response.', 'lessthanweb-vat-id-checker' ),
			'pro_update_check_failed' => __( 'The Pro update service could not provide valid update information.', 'lessthanweb-vat-id-checker' ),
			default => __( 'An unknown VAT ID Checker diagnostic event was recorded.', 'lessthanweb-vat-id-checker' ),
		};
	}

	/**
	 * Remove all saved diagnostic entries.
	 *
	 * @return	bool	Whether storage is empty after deletion.
	 * @since	1.0.0
	 */
	public function clear(): bool {
		// Treat an already-empty option as successfully cleared.
		if ( delete_option( self::OPTION_NAME ) || get_option( self::OPTION_NAME, [] ) === [] ) {
			return true;
		}

		return false;
	}
}
