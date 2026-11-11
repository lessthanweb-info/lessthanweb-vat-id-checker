<?php
namespace lessthanweb\Vat_ID_Checker\Core;

/**
 * Defines the definitive and indeterminate VIES outcomes.
 *
 * @author	lessthanweb
 * @package	lessthanweb_VAT_ID_Checker
 * @since	1.0.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * VAT verification outcomes.
 */
enum Verification_Status: string {
	case VALID = 'valid';
	case INVALID = 'invalid';
	case UNVERIFIED = 'unverified';
}
