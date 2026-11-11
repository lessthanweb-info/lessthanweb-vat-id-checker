<?php
namespace lessthanweb\Vat_ID_Checker\Core;

/**
 * Defines operational failures safe to store in the plugin log.
 *
 * @author	lessthanweb
 * @package	lessthanweb_VAT_ID_Checker
 * @since	1.0.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Fixed operational events that never contain customer-provided data.
 */
enum Log_Event: string {
	case CUSTOMER_VERIFICATION_SAVE_FAILED = 'customer_verification_save_failed';
	case CUSTOMER_VERIFICATION_DELETE_FAILED = 'customer_verification_delete_failed';
	case INVALID_ORDER_VERIFICATION_HISTORY = 'invalid_order_verification_history';
	case ORDER_VERIFICATION_SAVE_FAILED = 'order_verification_save_failed';
	case CHECKOUT_TAX_RECALCULATION_FAILED = 'checkout_tax_recalculation_failed';
	case TAX_DESTINATION_UNAVAILABLE = 'tax_destination_unavailable';
	case INVALID_VERIFICATION_STATS = 'invalid_verification_stats';
	case VERIFICATION_STATS_SAVE_FAILED = 'verification_stats_save_failed';
	case PRO_LICENSE_VALIDATION_FAILED = 'pro_license_validation_failed';
	case PRO_UPDATE_CHECK_FAILED = 'pro_update_check_failed';
}
