<?php
namespace lessthanweb\Vat_ID_Checker\Core;

/**
 * Contains the shared field definitions used by the plugin.
 *
 * @author	lessthanweb.
 * @package	lessthanweb_VAT_ID_Checker
 * @since	1.0.0
 *
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Defines the configurable field registry.
 */
class Fields {
	/**
	 * Return the shared field registry after allowing extensions to modify it.
	 *
	 * @return	array
	 * @since	1.0.0
	 */
	public function get_fields(): array {
		// Keep field definitions centralized for admin, checkout, and account surfaces.
		$vat_country_options = $this->get_vat_country_options();
		
		$fields = [
			'settings'  => [
				'vat_checkout_location' => [
					'type' => 'select',
					'label' => __( 'VAT ID checkout section', 'lessthanweb-vat-id-checker' ),
					'description' => __( 'Choose where the VAT country and VAT ID fields appear. In Classic Checkout, they can be placed in the billing address or order details section. In Checkout Block, they can be placed in the address fields or order details section.', 'lessthanweb-vat-id-checker' ),
					'default' => 'order',
					'options' => [
						'order' => __( 'Order details', 'lessthanweb-vat-id-checker' ),
						'billing' => __( 'Billing address', 'lessthanweb-vat-id-checker' ),
					],
				],
				'checkout_message_detail' => [
					'type' => 'select',
					'label' => __( 'VAT ID checkout messages', 'lessthanweb-vat-id-checker' ),
					'description' => __( 'Choose whether customers see concise VAT ID results or detailed information about verification and checkout tax totals.', 'lessthanweb-vat-id-checker' ),
					'default' => 'concise',
					'options' => [
						'concise' => __( 'Concise', 'lessthanweb-vat-id-checker' ),
						'detailed' => __( 'Detailed', 'lessthanweb-vat-id-checker' ),
					],
				],
				'show_company_details' => [
					'section' => 'vies',
					'type' => 'toggle',
					'label' => __( 'Show company details returned by VIES', 'lessthanweb-vat-id-checker' ),
					'description' => __( 'Show the available name and address under the VAT ID after a successful check. These details are not saved to the customer or order.', 'lessthanweb-vat-id-checker' ),
					'default' => false,
				],
				'keep_tax_for_domestic_vat_ids' => [
					'section' => 'vies',
					'type' => 'toggle',
					'label' => __( 'Keep tax for domestic VAT IDs', 'lessthanweb-vat-id-checker' ),
					'description' => __( 'Enabled by default. Keep normal taxes when the selected VAT country matches the store country, even when the VAT ID is valid.', 'lessthanweb-vat-id-checker' ),
					'default' => true,
				],
				'tax_exemption_keep_tax_countries' => [
					'section' => 'vies',
					'type' => 'text',
					'pro_only' => true,
					'label' => __( 'Keep tax in selected countries (Pro)', 'lessthanweb-vat-id-checker' ),
					'description' => __( 'Upgrade to Pro to keep tax for valid VAT IDs in selected customer tax countries beyond the store country.', 'lessthanweb-vat-id-checker' ),
					'default' => '',
				],
				'auto_retry_unverified' => [
					'section' => 'vies',
					'type' => 'toggle',
					'pro_only' => true,
					'label' => __( 'Automatically retry unverified VAT IDs (Pro)', 'lessthanweb-vat-id-checker' ),
					'description' => __( 'Upgrade to Pro to enable automatic retries.', 'lessthanweb-vat-id-checker' ),
					'default' => false,
				],
				'auto_retry_interval' => [
					'section' => 'vies',
					'type' => 'text',
					'pro_only' => true,
					'label' => __( 'Retry interval in hours (Pro)', 'lessthanweb-vat-id-checker' ),
					'description' => __( 'Upgrade to Pro to configure retry timing.', 'lessthanweb-vat-id-checker' ),
					'default' => '24',
				],
				'auto_retry_limit' => [
					'section' => 'vies',
					'type' => 'text',
					'pro_only' => true,
					'label' => __( 'Maximum retry attempts (Pro)', 'lessthanweb-vat-id-checker' ),
					'description' => __( 'Upgrade to Pro to configure retry limits.', 'lessthanweb-vat-id-checker' ),
					'default' => '3',
				],
				'auto_retry_eligible_statuses' => [
					'section' => 'vies',
					'type' => 'select',
					'pro_only' => true,
					'label' => __( 'Statuses eligible for automatic rechecks (Pro)', 'lessthanweb-vat-id-checker' ),
					'description' => __( 'Upgrade to Pro to choose whether scheduled rechecks include unverified results or pending and unverified results.', 'lessthanweb-vat-id-checker' ),
					'default' => 'pending_unverified',
					'options' => [
						'pending' => __( 'Pending only', 'lessthanweb-vat-id-checker' ),
						'unverified' => __( 'Unverified only', 'lessthanweb-vat-id-checker' ),
						'pending_unverified' => __( 'Pending and unverified', 'lessthanweb-vat-id-checker' ),
					],
				],
				'vies_failure_alerts_enabled' => [
					'section' => 'vies',
					'type' => 'toggle',
					'pro_only' => true,
					'label' => __( 'Alert on sustained VIES failures (Pro)', 'lessthanweb-vat-id-checker' ),
					'description' => __( 'Upgrade to Pro to receive actionable admin alerts for sustained VIES outages and repeated failures.', 'lessthanweb-vat-id-checker' ),
					'default' => false,
				],
				'vies_failure_alert_threshold' => [
					'section' => 'vies',
					'type' => 'text',
					'pro_only' => true,
					'label' => __( 'Failure threshold before alerting (Pro)', 'lessthanweb-vat-id-checker' ),
					'description' => __( 'Upgrade to Pro to set the threshold that filters out isolated VIES failures.', 'lessthanweb-vat-id-checker' ),
					'default' => '3',
				],
				'cross_country_review_enabled' => [
					'section' => 'vies',
					'type' => 'toggle',
					'pro_only' => true,
					'label' => __( 'Cross-country risk review (Pro)', 'lessthanweb-vat-id-checker' ),
					'description' => __( 'Upgrade to Pro to flag country mismatches for staff review. A mismatch is a risk signal, not proof of fraud.', 'lessthanweb-vat-id-checker' ),
					'default' => false,
				],
				'show_zero_tax_line' => [
					'type' => 'toggle',
					'label' => __( 'Show the tax line when tax is zero', 'lessthanweb-vat-id-checker' ),
					'description' => __( 'Include a zero-value Tax/VAT line in checkout, order totals, and emails, including for tax-exempt orders.', 'lessthanweb-vat-id-checker' ),
					'default' => false,
				],
				'bulk_recheck_enabled' => [
					'pro_only' => true,
					'type' => 'toggle',
					'label' => __( 'Bulk recheck unresolved orders (Pro)', 'lessthanweb-vat-id-checker' ),
					'description' => __( 'Upgrade to Pro for a paginated queue and bounded bulk rechecks of unresolved orders.', 'lessthanweb-vat-id-checker' ),
					'default' => false,
				],
				'verification_reports_enabled' => [
					'pro_only' => true,
					'type' => 'toggle',
					'label' => __( 'Verification reports and exports (Pro)', 'lessthanweb-vat-id-checker' ),
					'description' => __( 'Upgrade to Pro for date- and status-filtered reports with privacy-conscious, on-demand exports.', 'lessthanweb-vat-id-checker' ),
					'default' => false,
				],
				'invoice_wpo_enabled' => [
					'section' => 'invoices',
					'type' => 'toggle',
					'label' => __( 'Show VAT ID on PDF Invoices & Packing Slips for WooCommercew', 'lessthanweb-vat-id-checker' ),
					'description' => __( 'Adds the VAT ID to invoice documents when the WP Overnight plugin is active.', 'lessthanweb-vat-id-checker' ),
					'default' => false,
				],
				'invoice_yith_enabled' => [
					'section' => 'invoices',
					'type' => 'toggle',
					'label' => __( 'Show VAT ID on YITH WooCommerce PDF Invoice & Shipping List invoices', 'lessthanweb-vat-id-checker' ),
					'description' => __( 'Adds the VAT ID to invoice documents when YITH WooCommerce PDF Invoice & Shipping List is active.', 'lessthanweb-vat-id-checker' ),
					'default' => false,
				],
				'invoice_vat_label' => [
					'section' => 'invoices',
					'type' => 'text',
					'label' => __( 'Invoice VAT ID label', 'lessthanweb-vat-id-checker' ),
					'description' => __( 'The label shown next to the VAT ID on supported invoice documents.', 'lessthanweb-vat-id-checker' ),
					'default' => __( 'VAT ID', 'lessthanweb-vat-id-checker' ),
				],
				'outage_policy' => [
					'section' => 'vies',
					'type' => 'select',
					'label' => __( 'Checkout when VIES is unavailable', 'lessthanweb-vat-id-checker' ),
					'description' => __( 'Choose whether checkout can continue when a VAT ID cannot be checked.', 'lessthanweb-vat-id-checker' ),
					'default' => 'allow',
					'options' => [
						'allow' => __( 'Allow checkout and mark the VAT ID unverified', 'lessthanweb-vat-id-checker' ),
						'block' => __( 'Block checkout until VIES responds', 'lessthanweb-vat-id-checker' ),
					],
				],
				'remove_tax_when_unverified' => [
					'section' => 'vies',
					'type' => 'toggle',
					'label' => __( 'Remove tax for an unverified VAT ID', 'lessthanweb-vat-id-checker' ),
					'description' => __( 'Off by default. A confirmed-invalid VAT ID must never remove tax.', 'lessthanweb-vat-id-checker' ),
					'default' => false,
				],
			],
			'checkout'  => [
				'vat_country' => [
					'type' => 'select',
					'label' => __( 'VAT country', 'lessthanweb-vat-id-checker' ),
					'default' => '',
					'options' => $vat_country_options,
				],
				'vat_number' => [
					'type' => 'text',
					'label' => __( 'VAT ID', 'lessthanweb-vat-id-checker' ),
					'description' => __( 'Enter the VAT identification number without its country prefix.', 'lessthanweb-vat-id-checker' ),
				],
				'vat_mismatch_confirmation' => [
					'type' => 'toggle',
					'label' => __( 'I confirm that I am authorized to use this VAT ID for this purchase', 'lessthanweb-vat-id-checker' ),
					'description' => __( 'Shown when the VAT country differs from the billing country. Without confirmation, normal taxes apply.', 'lessthanweb-vat-id-checker' ),
					'default' => false,
				],
			],
			'my_account' => [
				'vat_country' => [
					'type' => 'select',
					'label' => __( 'VAT country', 'lessthanweb-vat-id-checker' ),
					'default' => '',
					'options' => $vat_country_options,
				],
				'vat_number' => [
					'type' => 'text',
					'label' => __( 'VAT ID', 'lessthanweb-vat-id-checker' ),
					'description' => __( 'Customers will be able to update this field in My Account.', 'lessthanweb-vat-id-checker' ),
				],
			],
		];

		// Let extensions modify the shared definitions before validating their contexts.
		$filtered_fields = apply_filters( Hooks::FILTER_FIELDS, $fields ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- Hook name is a prefixed class constant.

		if ( ! is_array( $filtered_fields ) ) {
			return [];
		}

		$valid_field_sets = [];

		foreach ( $filtered_fields as $context => $context_fields ) {
			if ( is_string( $context ) && is_array( $context_fields ) ) {
				$valid_field_sets[ $context ] = $context_fields;
			}
		}

		return $valid_field_sets;
	}

	/**
	 * Return the selected location in WooCommerce's checkout field APIs.
	 *
	 * @return	string	Selected location, defaulting to order details.
	 * @since	1.0.0
	 */
	public function get_checkout_location(): string {
		// Reject unknown saved values so integrations always register a supported location.
		$settings = get_option( LESSTHANWEB_VAT_ID_CHECKER_SETTINGS_OPTION, [] );

		$location = is_array( $settings ) && isset( $settings['vat_checkout_location'] ) && is_string( $settings['vat_checkout_location'] ) ? sanitize_key( $settings['vat_checkout_location'] ) : 'order';

		return in_array( $location, [ 'order', 'billing' ], true ) ? $location : 'order';
	}

	/**
	 * Return the VIES country prefixes shared by checkout and My Account.
	 *
	 * @return	array	VIES country prefixes and translated labels.
	 * @since	1.0.0
	 */
	private function get_vat_country_options(): array {
		// Keep both customer entry points aligned with VIES country-prefix rules.
		return [
			'AT' => __( 'Austria (AT)', 'lessthanweb-vat-id-checker' ),
			'BE' => __( 'Belgium (BE)', 'lessthanweb-vat-id-checker' ),
			'BG' => __( 'Bulgaria (BG)', 'lessthanweb-vat-id-checker' ),
			'CY' => __( 'Cyprus (CY)', 'lessthanweb-vat-id-checker' ),
			'CZ' => __( 'Czechia (CZ)', 'lessthanweb-vat-id-checker' ),
			'DE' => __( 'Germany (DE)', 'lessthanweb-vat-id-checker' ),
			'DK' => __( 'Denmark (DK)', 'lessthanweb-vat-id-checker' ),
			'EE' => __( 'Estonia (EE)', 'lessthanweb-vat-id-checker' ),
			'ES' => __( 'Spain (ES)', 'lessthanweb-vat-id-checker' ),
			'FI' => __( 'Finland (FI)', 'lessthanweb-vat-id-checker' ),
			'FR' => __( 'France (FR)', 'lessthanweb-vat-id-checker' ),
			'EL' => __( 'Greece (EL)', 'lessthanweb-vat-id-checker' ),
			'HR' => __( 'Croatia (HR)', 'lessthanweb-vat-id-checker' ),
			'HU' => __( 'Hungary (HU)', 'lessthanweb-vat-id-checker' ),
			'IE' => __( 'Ireland (IE)', 'lessthanweb-vat-id-checker' ),
			'IT' => __( 'Italy (IT)', 'lessthanweb-vat-id-checker' ),
			'LT' => __( 'Lithuania (LT)', 'lessthanweb-vat-id-checker' ),
			'LU' => __( 'Luxembourg (LU)', 'lessthanweb-vat-id-checker' ),
			'LV' => __( 'Latvia (LV)', 'lessthanweb-vat-id-checker' ),
			'MT' => __( 'Malta (MT)', 'lessthanweb-vat-id-checker' ),
			'NL' => __( 'Netherlands (NL)', 'lessthanweb-vat-id-checker' ),
			'PL' => __( 'Poland (PL)', 'lessthanweb-vat-id-checker' ),
			'PT' => __( 'Portugal (PT)', 'lessthanweb-vat-id-checker' ),
			'RO' => __( 'Romania (RO)', 'lessthanweb-vat-id-checker' ),
			'SE' => __( 'Sweden (SE)', 'lessthanweb-vat-id-checker' ),
			'SI' => __( 'Slovenia (SI)', 'lessthanweb-vat-id-checker' ),
			'SK' => __( 'Slovakia (SK)', 'lessthanweb-vat-id-checker' ),
			'XI' => __( 'Northern Ireland (XI)', 'lessthanweb-vat-id-checker' ),
		];
	}
}
