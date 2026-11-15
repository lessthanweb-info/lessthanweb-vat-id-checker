<?php
namespace lessthanweb\Vat_ID_Checker\Core;

/**
 * Centralizes the public WordPress hook names used throughout the plugin.
 *
 * @author	lessthanweb
 * @package	lessthanweb_VAT_ID_Checker
 * @since	1.0.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Public plugin extension hooks.
 */
class Hooks {
	/**
	 * Filters
	 */

	/**
	 * Filters the primary admin tab configuration.
	 *
	 * Return the complete ordered array of tab keys and labels. Keys are sanitized
	 * with sanitize_key(), and labels must be scalar. An empty or invalid result
	 * restores the Free defaults. Applied on each admin-page render before
	 * subtab configurations are prepared.
	 *
	 * @param	array	$tabs	Associative array of tab_key => label.
	 * @return	array	Filtered primary tab configuration.
	 * @since	1.0.0
	 */
	public const FILTER_ADMIN_TABS = 'lessthanweb_vat_id_checker_admin_tabs';

	/**
	 * Prefix for filters that configure subtabs for one primary tab.
	 *
	 * Append the sanitized primary-tab key to this name. Each filter receives
	 * and returns the complete ordered array of subtab keys and labels. Returning
	 * an empty or invalid result restores that tab's Free defaults. Applied when
	 * Free prepares the subtabs for the primary tab.
	 *
	 * @param	array	$subtabs	Associative array of subtab_key => label.
	 * @return	array	Filtered subtab configuration.
	 * @since	1.0.0
	 */
	public const FILTER_ADMIN_SUBTABS_PREFIX = 'lessthanweb_vat_id_checker_admin_subtabs_';

	/**
	 * Filters the shared field registry used by settings, checkout, and My Account.
	 *
	 * The registry is indexed as context => field_key => definition. Supported
	 * UI types are text, number, select, toggle, and notice. Each definition
	 * requires type and label; description, default, and pro_only are optional,
	 * and select definitions may include an options array. Number fields are
	 * rendered and validated for Settings definitions. Settings definitions can
	 * use tab and section keys matching registered admin tabs and subtabs; omitted
	 * keys default to settings and general. Their values are rendered and saved
	 * in that panel. Applied before fields are rendered and when settings are
	 * saved.
	 *
	 * @param	array	$fields	Field registry indexed by context and field key.
	 * @return	array	Filtered field registry.
	 * @since	1.0.0
	 */
	public const FILTER_FIELDS = 'lessthanweb_vat_id_checker_fields';

	/**
	 * Adds customer tax-destination countries where extensions require tax retention.
	 *
	 * The filtered country codes can only restrict VAT removal for a known
	 * destination; they cannot grant an exemption or bypass the domestic safeguard.
	 *
	 * @param	array	$country_codes	Country codes that must retain tax.
	 * @return	array	Filtered country codes.
	 * @since	1.0.0
	 */
	public const FILTER_TAX_RETENTION_COUNTRIES = 'lessthanweb_vat_id_checker_tax_retention_countries';

	/**
	 * Filters help content displayed in the Help tab.
	 *
	 * Return an associative array of help_subtab_key => content. Content must
	 * be scalar and is sanitized with wp_kses_post() before it is rendered.
	 * Applied when Free renders a Help subtab.
	 *
	 * @param	array	$help	Help content keyed by Help subtab.
	 * @return	array	Filtered help content.
	 * @since	1.0.0
	 */
	public const FILTER_ADMIN_HELP_CONTENT = 'lessthanweb_vat_id_checker_admin_help_content';

	/**
	 * Actions
	 */

	/**
	 * Action fired when a VIES verification attempt begins.
	 *
	 * Receives the country prefix and VAT number passed to the VIES client.
	 * The action fires before local input-shape validation and makes no request
	 * by itself.
	 *
	 * @param	string	$country_code	Submitted VAT country prefix.
	 * @param	string	$vat_number	Submitted VAT number without its prefix.
	 * @since	1.0.0
	 */
	public const ACTION_VERIFICATION_STARTED = 'lessthanweb_vat_id_checker_verification_started';

	/**
	 * Action fired after the VIES client resolves a verification attempt.
	 *
	 * Receives the country prefix, VAT number, and immutable verification
	 * result. Invalid input is reported as an unverified result; action
	 * callbacks cannot alter the result used by checkout or tax handling.
	 *
	 * @param	string	$country_code	Submitted VAT country prefix.
	 * @param	string	$vat_number	Submitted VAT number without its prefix.
	 * @param	Verification_Result	$result	Resolved verification result.
	 * @since	1.0.0
	 */
	public const ACTION_VERIFICATION_COMPLETED = 'lessthanweb_vat_id_checker_verification_completed';

	/**
	 * Action fired in the order verification details after the IP country.
	 *
	 * It fires once for each rendered order verification record, including the
	 * latest attempt and each previous attempt inside Free's collapsed history.
	 * Receives only the record's VAT country prefix, billing country, IP country,
	 * and check timestamp. It is intended for supplemental admin details.
	 *
	 * @param	array	$review_context	Country values and timestamp for this attempt.
	 * @since	1.0.1
	 */
	public const ACTION_ORDER_VERIFICATION_DETAILS_AFTER_IP_COUNTRY = 'lessthanweb_vat_id_checker_order_verification_details_after_ip_country';

	/**
	 * Action fired inside the admin page wrapper before the page title.
	 *
	 * Use this to render supplemental page-level UI. This action receives the
	 * prepared tab and subtab configuration and the shared field registry.
	 *
	 * @param	array	$tabs		Primary tabs keyed by tab key.
	 * @param	array	$subtabs	Subtabs keyed by primary-tab key and subtab key.
	 * @param	array	$field_sets	Shared field registry keyed by context.
	 * @since	1.0.0
	 */
	public const ACTION_ADMIN_PAGE_BEFORE = 'lessthanweb_vat_id_checker_admin_page_before';

	/**
	 * Action fired inside the admin page wrapper after all tab panels.
	 *
	 * This action receives the prepared tab and subtab configuration and the
	 * shared field registry. It is intended for supplemental page-level UI.
	 *
	 * @param	array	$tabs		Primary tabs keyed by tab key.
	 * @param	array	$subtabs	Subtabs keyed by primary-tab key and subtab key.
	 * @param	array	$field_sets	Shared field registry keyed by context.
	 * @since	1.0.0
	 */
	public const ACTION_ADMIN_PAGE_AFTER = 'lessthanweb_vat_id_checker_admin_page_after';

	/**
	 * Prefix for actions that render content in a specific subtab panel.
	 *
	 * Append the sanitized primary-tab key, an underscore, and the sanitized
	 * subtab key. The action fires after Free's built-in panel content; custom
	 * tab/subtab panels also receive this action. It receives no arguments.
	 *
	 * @since	1.0.0
	 */
	public const ACTION_ADMIN_SUBTAB_CONTENT_PREFIX = 'lessthanweb_vat_id_checker_admin_subtab_content_';

	/**
	 * Return the filter name for a primary tab's subtabs.
	 *
	 * @param	string	$tab_key	Primary tab key.
	 * @return	string
	 * @since	1.0.0
	 */
	public static function get_subtabs_filter( string $tab_key ): string {
		// Sanitize dynamic identifiers so callers use the same public hook format.
		return self::FILTER_ADMIN_SUBTABS_PREFIX . sanitize_key( $tab_key );
	}

	/**
	 * Return the action name for a primary tab and subtab's content.
	 *
	 * @param	string	$tab_key	Primary tab key.
	 * @param	string	$subtab_key	Subtab key.
	 * @return	string
	 * @since	1.0.0
	 */
	public static function get_subtab_content_action( string $tab_key, string $subtab_key ): string {
		// Keep dynamic content actions predictable and aligned with sanitized tab IDs.
		return self::ACTION_ADMIN_SUBTAB_CONTENT_PREFIX . sanitize_key( $tab_key ) . '_' . sanitize_key( $subtab_key );
	}
}
