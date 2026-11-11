<?php
namespace lessthanweb\Vat_ID_Checker\Core;

/**
 * Performs one bounded server-side VAT check against the European Commission VIES service.
 *
 * @author	lessthanweb
 * @package	lessthanweb_VAT_ID_Checker
 * @since	1.0.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Sends normalized VAT IDs to VIES and safely resolves its response.
 */
class Vies_Client {
	private const ENDPOINT = 'https://ec.europa.eu/taxation_customs/vies/rest-api/check-vat-number';
	private const REQUEST_TIMEOUT = 10;
	private const MAX_RESPONSE_BYTES = 65536;

	private Logger $logger;

	/**
	 * Inject the diagnostic logger.
	 *
	 * @param	Logger	$logger	Required plugin diagnostic logger.
	 * @return	void
	 * @since	1.0.0
	 */
	public function __construct( Logger $logger ) {
		$this->logger = $logger;
	}

	/**
	 * Check one already-normalized country prefix and VAT number with VIES.
	 *
	 * @param	string	$country_code	Two-letter uppercase VIES country prefix.
	 * @param	string	$vat_number	Normalized VIES VAT number without the prefix.
	 * @return	Verification_Result	Definitive result or an explicit unverified reason.
	 * @since	1.0.0
	 */
	public function check_vat( string $country_code, string $vat_number ): Verification_Result {
		// Notify extensions of the attempt without giving them a result override.
		do_action( Hooks::ACTION_VERIFICATION_STARTED, $country_code, $vat_number ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- Hook name is a prefixed class constant.

		// Reject malformed normalized inputs locally rather than sending ambiguous JSON.
		if ( ! $this->has_valid_input_shape( $country_code, $vat_number ) ) {
			$result = $this->unverified( Verification_Reason::INVALID_INPUT );
		} else {
			$request_body = json_encode(
				[
					'countryCode' => $country_code,
					'vatNumber' => $vat_number,
				],
				JSON_THROW_ON_ERROR
			);

			$request_args = [
				'timeout' => self::REQUEST_TIMEOUT,
				'redirection' => 0,
				'httpversion' => '1.1',
				'sslverify' => true,
				'reject_unsafe_urls' => true,
				'headers' => [
					'Content-Type' => 'application/json',
					'Content-Length' => (string) strlen( $request_body ),
					'Accept' => 'application/json',
					'Accept-Encoding' => 'identity',
				],
				'body' => $request_body,
				'decompress' => false,
			];

			// Use VIES's official REST API through WordPress's standard HTTP API.
			$response = wp_remote_post( self::ENDPOINT, $request_args );

			// Preserve transport failures as indeterminate outcomes, never invalid IDs.
			$result = is_wp_error( $response ) ? $this->resolve_transport_error( $response ) : $this->resolve_rest_response( $response, $country_code, $vat_number );
		}

		// Publish the final immutable result while leaving core decisions authoritative.
		do_action( Hooks::ACTION_VERIFICATION_COMPLETED, $country_code, $vat_number, $result ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- Hook name is a prefixed class constant.

		return $result;
	}

	/**
	 * Confirm that inputs are already normalized and bounded before sending the request.
	 *
	 * @param	string	$country_code	Country prefix supplied by the caller.
	 * @param	string	$vat_number	VAT number supplied by the caller.
	 * @return	bool	Whether both inputs have the expected normalized shape.
	 * @since	1.0.0
	 */
	private function has_valid_input_shape( string $country_code, string $vat_number ): bool {
		// Do not silently rewrite values; normalization belongs to the calling integration.
		return preg_match( '/\A[A-Z]{2}\z/', $country_code ) === 1 && preg_match( '/\A[A-Za-z0-9+*.]{2,12}\z/', $vat_number ) === 1;
	}

	/**
	 * Validate and normalize the ISO 8601 request timestamp returned by VIES.
	 *
	 * @param	string	$request_date	Untrusted VIES request date.
	 * @return	string|false	Normalized YYYY-MM-DD date, or false for an invalid value.
	 * @since	1.0.0
	 */
	private function normalize_request_date( string $request_date ): string|false {
		// VIES REST timestamps include a date, time, and timezone.
		if ( preg_match( '/\A(\d{4}-\d{2}-\d{2})(?:T(\d{2}):(\d{2}):(\d{2})(?:\.\d+)?(Z|[+-]\d{2}:\d{2})|(?:Z|[+-]\d{2}:\d{2}))?\z/', $request_date, $date_parts, PREG_UNMATCHED_AS_NULL ) !== 1 ) {
			return false;
		}

		$timezone = $date_parts[5] ?? ( $date_parts[6] ?? null );

		// Reject impossible clock values before reducing a REST timestamp to its date.
		if ( $date_parts[2] !== null && ( (int) $date_parts[2] > 23 || (int) $date_parts[3] > 59 || (int) $date_parts[4] > 59 ) ) {
			return false;
		}

		// XML Schema timezone offsets cannot exceed fourteen hours.
		if ( $timezone !== null && $timezone !== 'Z' && preg_match( '/\A[+-](\d{2}):(\d{2})\z/', $timezone, $offset ) === 1 && ( ( (int) $offset[1] > 14 ) || ( (int) $offset[1] === 14 && (int) $offset[2] !== 0 ) || (int) $offset[2] > 59 ) ) {
			return false;
		}

		// Round-trip parsing rejects impossible calendar dates after removing only the timezone.
		$date = \DateTimeImmutable::createFromFormat( '!Y-m-d', $date_parts[1] );
		$errors = \DateTimeImmutable::getLastErrors();

		return $date !== false
			&& ( $errors === false || ( $errors['warning_count'] === 0 && $errors['error_count'] === 0 ) )
			&& $date->format( 'Y-m-d' ) === $date_parts[1]
			? $date_parts[1]
			: false;
	}

	/**
	 * Resolve the official VIES REST response.
	 *
	 * @param	mixed	$response	WordPress HTTP response.
	 * @param	string	$country_code	Requested country prefix.
	 * @param	string	$vat_number	Requested VAT number.
	 * @return	Verification_Result	Definitive result or an explicit unverified reason.
	 * @since	1.0.0
	 */
	private function resolve_rest_response( mixed $response, string $country_code, string $vat_number ): Verification_Result {
		// Reject unexpected WordPress response shapes before reading HTTP fields.
		if ( ! is_array( $response ) ) {
			return $this->unverified( Verification_Reason::MALFORMED_RESPONSE );
		}

		$response_code = wp_remote_retrieve_response_code( $response );

		// Apply the same bounded-response and upstream-error policies to REST responses.
		if ( $response_code === 405 ) {
			return $this->unverified( Verification_Reason::HTTP_METHOD_NOT_ALLOWED );
		}

		$response_body = wp_remote_retrieve_body( $response );

		if ( strlen( $response_body ) > self::MAX_RESPONSE_BYTES ) {
			return $this->unverified( Verification_Reason::MALFORMED_RESPONSE );
		}

		if ( $response_code === 429 ) {
			return $this->unverified( Verification_Reason::RATE_LIMITED );
		}

		if ( $response_code < 200 || $response_code >= 300 ) {
			return $response_body === '' ? $this->resolve_empty_response( $response_code ) : $this->resolve_http_error( $response_code );
		}

		if ( $response_body === '' ) {
			return $this->resolve_empty_response( $response_code );
		}

		// Require a unique, correctly echoed result before trusting the REST validity flag.
		$data = json_decode( $response_body, true );

		if ( ! is_array( $data ) || ! isset( $data['countryCode'], $data['vatNumber'], $data['requestDate'] ) || ! array_key_exists( 'valid', $data ) || ! is_string( $data['countryCode'] ) || ! is_string( $data['vatNumber'] ) || ! is_string( $data['requestDate'] ) || ! is_bool( $data['valid'] ) ) {
			return $this->unverified( Verification_Reason::MALFORMED_RESPONSE );
		}

		$normalized_request_date = $this->normalize_request_date( $data['requestDate'] );

		if ( $data['countryCode'] !== $country_code || $data['vatNumber'] !== $vat_number || $normalized_request_date === false ) {
			return $this->unverified( Verification_Reason::MALFORMED_RESPONSE );
		}

		return new Verification_Result(
			$data['valid'] ? Verification_Status::VALID : Verification_Status::INVALID,
			null,
			$normalized_request_date,
			$data['valid'] ? $this->normalize_company_detail( $data['name'] ?? null ) : null,
			$data['valid'] ? $this->normalize_company_detail( $data['address'] ?? null ) : null
		);
	}

	/**
	 * Normalize an optional VIES company detail for temporary checkout display.
	 *
	 * @param	mixed	$value	Untrusted company detail from VIES.
	 * @return	string|null	Bounded display text, or null when unavailable.
	 * @since	1.0.0
	 */
	private function normalize_company_detail( mixed $value ): ?string {
		// Ignore absent, malformed, and VIES placeholder values instead of displaying them.
		if ( ! is_string( $value ) ) {
			return null;
		}

		$value = trim( preg_replace( '/[\x00-\x1F\x7F]/u', ' ', $value ) ?? '' );

		if ( $value === '' || $value === '---' ) {
			return null;
		}

		// Bound each field while keeping valid multibyte response text intact.
		preg_match( '/\A.{0,250}/us', $value, $matches );

		return isset( $matches[0] ) && $matches[0] !== '' ? $matches[0] : null;
	}

	/**
	 * Map a WordPress transport error to an explicit indeterminate reason.
	 *
	 * @param	\WP_Error	$error	WordPress HTTP transport error.
	 * @return	Verification_Result	Unverified transport result.
	 * @since	1.0.0
	 */
	private function resolve_transport_error( \WP_Error $error ): Verification_Result {
		// WordPress includes timeout details in the transport message and error code.
		$error_code = strtolower( (string) $error->get_error_code() );
		$error_message = strtolower( (string) $error->get_error_message() );

		if ( str_contains( $error_code, 'timeout' ) || str_contains( $error_message, 'timeout' ) || str_contains( $error_message, 'timed out' ) ) {
			return $this->unverified( Verification_Reason::TIMEOUT );
		}

		return $this->unverified( Verification_Reason::TRANSPORT_ERROR );
	}

	/**
	 * Resolve an empty HTTP response based on its status code.
	 *
	 * @param	int	$response_code	HTTP status code.
	 * @return	Verification_Result	Unverified result for an empty response.
	 * @since	1.0.0
	 */
	private function resolve_empty_response( int $response_code ): Verification_Result {
		// Keep empty successful responses distinct from an unavailable upstream service.
		if ( $response_code === 408 || $response_code === 504 ) {
			return $this->unverified( Verification_Reason::TIMEOUT );
		}

		if ( $response_code >= 500 ) {
			return $this->unverified( Verification_Reason::SERVICE_UNAVAILABLE );
		}

		if ( $response_code >= 200 && $response_code < 300 ) {
			return $this->unverified( Verification_Reason::MALFORMED_RESPONSE );
		}

		return $this->resolve_http_error( $response_code );
	}

	/**
	 * Map an unsuccessful HTTP response without treating it as invalid.
	 *
	 * @param	int	$response_code	HTTP status code.
	 * @return	Verification_Result	Unverified HTTP result.
	 * @since	1.0.0
	 */
	private function resolve_http_error( int $response_code ): Verification_Result {
		// Distinguish upstream overload and timeouts from other HTTP failures.
		if ( $response_code === 408 || $response_code === 504 ) {
			return $this->unverified( Verification_Reason::TIMEOUT );
		}

		if ( $response_code >= 500 ) {
			return $this->unverified( Verification_Reason::SERVICE_UNAVAILABLE );
		}

		return $this->unverified( Verification_Reason::HTTP_ERROR );
	}

	/**
	 * Create the common indeterminate result shape.
	 *
	 * @param	Verification_Reason	$reason	Reason the result is indeterminate.
	 * @return	Verification_Result	Unverified verification result.
	 * @since	1.0.0
	 */
	private function unverified( Verification_Reason $reason ): Verification_Result {
		// Centralize the invariant that every unverified result carries a reason.
		$this->logger->log( 'warning', $reason );

		return new Verification_Result( Verification_Status::UNVERIFIED, $reason );
	}
}
