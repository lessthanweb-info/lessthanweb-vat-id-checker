<?php
namespace lessthanweb\Vat_ID_Checker\Core;

/**
 * Defines why a VIES check could not produce a definitive result.
 *
 * @author	lessthanweb
 * @package	lessthanweb_VAT_ID_Checker
 * @since	1.0.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Rreasons for an unverified outcome.
 */
enum Verification_Reason: string {
	case INVALID_INPUT = 'invalid_input';
	case TRANSPORT_ERROR = 'transport_error';
	case TIMEOUT = 'timeout';
	case RATE_LIMITED = 'rate_limited';
	case SERVICE_UNAVAILABLE = 'service_unavailable';
	case HTTP_ERROR = 'http_error';
	case HTTP_METHOD_NOT_ALLOWED = 'http_method_not_allowed';
	case SOAP_FAULT = 'soap_fault';
	case MALFORMED_RESPONSE = 'malformed_response';
	case PARSER_UNAVAILABLE = 'parser_unavailable';
}
