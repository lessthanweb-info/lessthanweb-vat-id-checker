<?php
namespace lessthanweb\Vat_ID_Checker\Admin;

/**
 * Registers the WooCommerce admin submenu and prepares its UI configuration.
 *
 * @author	lessthanweb
 * @package	lessthanweb_VAT_ID_Checker
 * @since	1.0.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use lessthanweb\Vat_ID_Checker\Admin\UI\Components;
use lessthanweb\Vat_ID_Checker\Core\Fields;
use lessthanweb\Vat_ID_Checker\Core\Hooks;
use lessthanweb\Vat_ID_Checker\Core\Logger;

/**
 * Plugin settings and help page.
 */
class Page {
	public const CLEAR_LOGS_ACTION = 'lessthanweb_vat_id_checker_clear_logs';
	public const CLEAR_LOGS_NONCE_ACTION = 'lessthanweb-vat-id-checker-clear-logs';
	public const SAVE_SETTINGS_ACTION = 'lessthanweb_vat_id_checker_save_settings';
	public const SAVE_SETTINGS_NONCE_ACTION = 'lessthanweb-vat-id-checker-save-settings';

	/**
	 * Register the WooCommerce submenu.
	 *
	 * @param	Components	$components	Admin UI renderer.
	 * @param	Fields		$fields		Shared field definitions.
	 * @param	Logger		$logger		Plugin diagnostic logger.
	 * @return	void
	 * @since	1.0.0
	 */
	public function __construct( private Components $components, private Fields $fields, private Logger $logger ) {
		// Register the page only after WooCommerce has added its menu.
		add_action( 'admin_menu', [ $this, 'register_menu' ], 99 );

		// Route the nonce-protected log-clearing form through WordPress's admin handler.
		add_action( 'admin_post_' . self::CLEAR_LOGS_ACTION, [ $this, 'clear_logs' ] );

		// Keep settings writes behind the same WordPress admin request boundary.
		add_action( 'admin_post_' . self::SAVE_SETTINGS_ACTION, [ $this, 'save_settings' ] );
	}

	/**
	 * Add the plugin page under WooCommerce.
	 *
	 * @return	void
	 * @since	1.0.0
	 */
	public function register_menu(): void {
		// WooCommerce must register its parent menu first.
		if ( ! class_exists( 'WooCommerce' ) ) {
			return;
		}

		add_submenu_page(
			'woocommerce',
			__( 'Vat ID', 'lessthanweb-vat-id-checker' ),
			__( 'Vat ID', 'lessthanweb-vat-id-checker' ),
			'manage_woocommerce',
			'lessthanweb-vat-id-checker',
			[ $this, 'render' ],
			10
		);
	}

	/**
	 * Validate access and render the configured admin UI.
	 *
	 * @return	void
	 * @since	1.0.0
	 */
	public function render(): void {
		// Keep the callback protected even if invoked outside the submenu flow.
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'You do not have permission to access this page.', 'lessthanweb-vat-id-checker' ) );
		}

		$this->render_log_action_notice();
		$this->render_settings_action_notice();

		$tabs = $this->get_tabs();
		$field_sets = $this->fields->get_fields();
		$subtabs = [];

		// This GET value only selects read-only admin navigation.
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- No state changes occur from selecting a tab.
		$active_tab = isset( $_GET['lessthanweb_vat_id_checker_tab'] ) && is_string( $_GET['lessthanweb_vat_id_checker_tab'] ) ? sanitize_key( wp_unslash( $_GET['lessthanweb_vat_id_checker_tab'] ) ) : '';
		
		// This GET value only selects read-only admin navigation.
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- No state changes occur from selecting a subtab.
		$active_subtab = isset( $_GET['lessthanweb_vat_id_checker_subtab'] ) && is_string( $_GET['lessthanweb_vat_id_checker_subtab'] ) ? sanitize_key( wp_unslash( $_GET['lessthanweb_vat_id_checker_subtab'] ) ) : '';

		// Prepare each tab's independent subtab configuration before rendering.
		foreach ( $tabs as $tab_key => $tab_label ) {
			$subtabs[ $tab_key ] = $this->get_subtabs( $tab_key );
		}

		$this->components->render_page( $tabs, $subtabs, $field_sets, $active_tab, $active_subtab );
	}

	/**
	 * Validate and persist the registered settings submitted from the admin page.
	 *
	 * @return	void
	 * @since	1.0.0
	 */
	public function save_settings(): void {
		// Require both a valid form nonce and WooCommerce management access.
		check_admin_referer( self::SAVE_SETTINGS_NONCE_ACTION );

		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'You do not have permission to change these settings.', 'lessthanweb-vat-id-checker' ) );
		}

		$field_sets = $this->fields->get_fields();
		$definitions = isset( $field_sets['settings'] ) && is_array( $field_sets['settings'] ) ? $field_sets['settings'] : [];
		$settings_tab = isset( $_POST['settings_tab'] ) && is_string( $_POST['settings_tab'] ) ? sanitize_key( wp_unslash( $_POST['settings_tab'] ) ) : 'settings';
		$settings_section = isset( $_POST['settings_section'] ) && is_string( $_POST['settings_section'] ) ? sanitize_key( wp_unslash( $_POST['settings_section'] ) ) : 'general';
		$tabs = $this->get_tabs();
		$subtabs = array_key_exists( $settings_tab, $tabs ) ? $this->get_subtabs( $settings_tab ) : [];

		if ( ! array_key_exists( $settings_section, $subtabs ) ) {
			$this->redirect_after_settings_save( 'invalid' );
		}

		// Save only the active settings group so omitted controls in other subtabs are preserved.
		$definitions = array_filter(
			$definitions,
			static function ( mixed $definition ) use ( $settings_tab, $settings_section ): bool {
				$tab = is_array( $definition ) && isset( $definition['tab'] ) && is_string( $definition['tab'] ) ? sanitize_key( $definition['tab'] ) : 'settings';
				$section = is_array( $definition ) && isset( $definition['section'] ) && is_string( $definition['section'] ) ? sanitize_key( $definition['section'] ) : 'general';

				return $tab === $settings_tab && $section === $settings_section;
			}
		);
		
		// Values are validated and sanitized per registered field before persistence.
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- sanitize_submitted_settings validates types and sanitizes each registered value.
		$submitted = isset( $_POST['settings'] ) && is_array( $_POST['settings'] ) ? wp_unslash( $_POST['settings'] ) : null;

		if ( ! is_array( $submitted ) ) {
			$this->redirect_after_settings_save( 'invalid', $settings_tab, $settings_section );
		}

		$stored_settings = get_option( LESSTHANWEB_VAT_ID_CHECKER_SETTINGS_OPTION, [] );
		$stored_settings = is_array( $stored_settings ) ? $stored_settings : [];
		$is_valid = true;
		$settings = $this->sanitize_submitted_settings( $submitted, $definitions, $stored_settings, $is_valid );

		if ( ! $is_valid ) {
			$this->redirect_after_settings_save( 'invalid', $settings_tab, $settings_section );
		}

		// Treat an unchanged option as saved when WordPress reports no update.
		$updated = update_option( LESSTHANWEB_VAT_ID_CHECKER_SETTINGS_OPTION, $settings );
		$status = $updated || get_option( LESSTHANWEB_VAT_ID_CHECKER_SETTINGS_OPTION, [] ) === $settings ? 'saved' : 'failed';

		$this->redirect_after_settings_save( $status, $settings_tab, $settings_section );
	}

	/**
	 * Sanitize values using the supported field definitions and preserve other extension settings.
	 *
	 * @param	array	$submitted	Submitted settings keyed by field.
	 * @param	array	$definitions	Registered settings field definitions.
	 * @param	array	$stored_settings	Previously saved values.
	 * @param	bool	$is_valid	Whether all submitted registered values are valid.
	 * @return	array	Sanitized settings.
	 * @since	1.0.0
	 */
	private function sanitize_submitted_settings( array $submitted, array $definitions, array $stored_settings, bool &$is_valid ): array {
		// Update only fields in the shared registry so extensions retain unrelated values.
		foreach ( $definitions as $field_key => $definition ) {
			if ( ! is_string( $field_key ) || ! is_array( $definition ) || ! isset( $definition['type'] ) || ! is_string( $definition['type'] ) ) {
				continue;
			}

			// Promotional controls must never alter saved settings.
			if ( ! empty( $definition['pro_only'] ) ) {
				continue;
			}

			$type = sanitize_key( $definition['type'] );

			if ( $type === 'notice' ) {
				continue;
			}

			if ( $type === 'toggle' ) {
				if ( ! array_key_exists( $field_key, $submitted ) ) {
					$stored_settings[ $field_key ] = false;

					continue;
				}

				if ( ! is_scalar( $submitted[ $field_key ] ) || ! in_array( (string) $submitted[ $field_key ], [ '1', 'on' ], true ) ) {
					$is_valid = false;

					continue;
				}

				$stored_settings[ $field_key ] = true;

				continue;
			}

			if ( ! array_key_exists( $field_key, $submitted ) || ! is_scalar( $submitted[ $field_key ] ) ) {
				$is_valid = false;

				continue;
			}

			$value = sanitize_text_field( (string) $submitted[ $field_key ] );

			if ( $type === 'text' ) {
				$stored_settings[ $field_key ] = $value;
			} elseif ( $type === 'number' ) {
				// Reject non-numeric values even when the browser-side number control is bypassed.
				if ( ! is_numeric( $value ) ) {
					$is_valid = false;

					continue;
				}

				$stored_settings[ $field_key ] = $value;
			} elseif ( $type === 'select' ) {
				$options = isset( $definition['options'] ) && is_array( $definition['options'] ) ? $definition['options'] : [];

				if ( ! array_key_exists( $value, $options ) ) {
					$is_valid = false;
					
					continue;
				}

				$stored_settings[ $field_key ] = $value;
			}
		}

		return $stored_settings;
	}

	/**
	 * Redirect to Settings > General after reporting the save result.
	 *
	 * @param	string	$status	Result status.
	 * @param	string	$tab	Primary tab to return to.
	 * @param	string	$subtab	Subtab to return to.
	 * @return	void
	 * @since	1.0.0
	 */
	private function redirect_after_settings_save( string $status, string $tab = 'settings', string $subtab = 'general' ): void {
		// Return managers to the submitted settings panel with an explicit result notice.
		$redirect_url = add_query_arg(
			[
				'page' => 'lessthanweb-vat-id-checker',
				'lessthanweb_vat_id_checker_tab' => $tab,
				'lessthanweb_vat_id_checker_subtab' => $subtab,
				'lessthanweb_vat_id_checker_settings_status' => $status,
			],
			admin_url( 'admin.php' )
		);

		wp_safe_redirect( $redirect_url );
		die();
	}

	/**
	 * Clear saved diagnostics after validating the nonce and user capability.
	 *
	 * @return	void
	 * @since	1.0.0
	 */
	public function clear_logs(): void {
		// Require both a valid form nonce and WooCommerce management access.
		check_admin_referer( self::CLEAR_LOGS_NONCE_ACTION );

		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'You do not have permission to clear these logs.', 'lessthanweb-vat-id-checker' ) );
		}

		$cleared = $this->logger->clear();
		$status = $cleared ? 'cleared' : 'failed';
		$redirect_url = add_query_arg(
			[
				'page' => 'lessthanweb-vat-id-checker',
				'lessthanweb_vat_id_checker_log_status' => $status,
			],
			admin_url( 'admin.php' )
		);

		// Return managers to the plugin page with an explicit result notice.
		wp_safe_redirect( $redirect_url );
		die();
	}

	/**
	 * Show the result of a log-clearing request on the plugin page.
	 *
	 * @return	void
	 * @since	1.0.0
	 */
	private function render_log_action_notice(): void {
		// Ignore query values that are absent or malformed.
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- This GET value only selects a non-mutating notice.
		if ( ! isset( $_GET['lessthanweb_vat_id_checker_log_status'] ) || ! is_string( $_GET['lessthanweb_vat_id_checker_log_status'] ) ) {
			return;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- The sanitized GET value only selects a non-mutating notice.
		$status = sanitize_key( wp_unslash( $_GET['lessthanweb_vat_id_checker_log_status'] ) );

		if ( $status === 'cleared' ) {
			echo '<div class="notice notice-success is-dismissible"><p>' . esc_html__( 'Diagnostic logs were cleared.', 'lessthanweb-vat-id-checker' ) . '</p></div>';
		} elseif ( $status === 'failed' ) {
			echo '<div class="notice notice-error is-dismissible"><p>' . esc_html__( 'The diagnostic logs could not be cleared. Please try again.', 'lessthanweb-vat-id-checker' ) . '</p></div>';
		}
	}

	/**
	 * Show the result of a settings save request on the plugin page.
	 *
	 * @return	void
	 * @since	1.0.0
	 */
	private function render_settings_action_notice(): void {
		// Ignore query values that are absent or malformed.
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- This GET value only selects a non-mutating notice.
		if ( ! isset( $_GET['lessthanweb_vat_id_checker_settings_status'] ) || ! is_string( $_GET['lessthanweb_vat_id_checker_settings_status'] ) ) {
			return;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- The sanitized GET value only selects a non-mutating notice.
		$status = sanitize_key( wp_unslash( $_GET['lessthanweb_vat_id_checker_settings_status'] ) );

		if ( $status === 'saved' ) {
			echo '<div class="notice notice-success is-dismissible"><p>' . esc_html__( 'Settings saved.', 'lessthanweb-vat-id-checker' ) . '</p></div>';
		} elseif ( $status === 'invalid' ) {
			echo '<div class="notice notice-error is-dismissible"><p>' . esc_html__( 'Settings were not saved because one or more values are invalid. Review the fields and try again.', 'lessthanweb-vat-id-checker' ) . '</p></div>';
		} elseif ( $status === 'failed' ) {
			echo '<div class="notice notice-error is-dismissible"><p>' . esc_html__( 'Settings could not be saved. Please try again.', 'lessthanweb-vat-id-checker' ) . '</p></div>';
		}
	}

	/**
	 * Return primary tabs after allowing extensions to modify them.
	 *
	 * @return	array
	 * @since	1.0.0
	 */
	private function get_tabs(): array {
		// Use a stable associative shape so extensions can reorder tabs by key.
		$default_tabs = [
			'overview' => __( 'Overview', 'lessthanweb-vat-id-checker' ),
			'settings' => __( 'Settings', 'lessthanweb-vat-id-checker' ),
			'verification-history' => __( 'Verification history', 'lessthanweb-vat-id-checker' ),
			'help' => __( 'Help', 'lessthanweb-vat-id-checker' ),
		];

		// Let extensions customize the ordered primary tabs before validating keys and labels.
		$tabs = apply_filters( Hooks::FILTER_ADMIN_TABS, $default_tabs ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- Hook name is a prefixed class constant.

		if ( ! is_array( $tabs ) || $tabs === [] ) {
			$tabs = $default_tabs;
		}

		$valid_tabs = [];

		foreach ( $tabs as $key => $label ) {
			if ( ! is_string( $key ) || ! is_scalar( $label ) ) {
				continue;
			}

			$tab_key = sanitize_key( $key );

			if ( $tab_key !== '' ) {
				$valid_tabs[ $tab_key ] = (string) $label;
			}
		}

		return $valid_tabs;
	}

	/**
	 * Return subtabs for a primary tab after allowing extensions to modify them.
	 *
	 * @param	string	$tab_key	Primary tab key.
	 * @return	array
	 * @since	1.0.0
	 */
	private function get_subtabs( string $tab_key ): array {
		// Keep each primary tab's subtab filter independent for straightforward extensions.
		$subtabs = [
			'overview' => [
				'summary' => __( 'Summary', 'lessthanweb-vat-id-checker' ),
				'logs' => __( 'Logs', 'lessthanweb-vat-id-checker' ),
			],
			'settings' => [
				'general' => __( 'General', 'lessthanweb-vat-id-checker' ),
				'vies' => __( 'VIES', 'lessthanweb-vat-id-checker' ),
				'invoices' => __( 'Invoices', 'lessthanweb-vat-id-checker' ),
			],
			'verification-history' => [
				'checks' => __( 'Recent checks', 'lessthanweb-vat-id-checker' ),
				'unverified' => __( 'Unverified', 'lessthanweb-vat-id-checker' ),
			],
			'help' => [
				'setup' => __( 'Settings and invoices', 'lessthanweb-vat-id-checker' ),
				'checkout' => __( 'Checkout and validation', 'lessthanweb-vat-id-checker' ),
				'tax' => __( 'Tax and VIES outages', 'lessthanweb-vat-id-checker' ),
				'account' => __( 'My Account VAT ID', 'lessthanweb-vat-id-checker' ),
				'orders' => __( 'Order details and history', 'lessthanweb-vat-id-checker' ),
				'activity' => __( 'Dashboard and logs', 'lessthanweb-vat-id-checker' ),
				'privacy' => __( 'Privacy and data handling', 'lessthanweb-vat-id-checker' ),
			],
		];

		$default_subtabs = $subtabs[ $tab_key ] ?? [];

		// Let extensions customize this tab's ordered subtabs before validating keys and labels.
		$filtered_subtabs = apply_filters( Hooks::get_subtabs_filter( $tab_key ), $default_subtabs ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- Hook name is a prefixed class constant.

		if ( ! is_array( $filtered_subtabs ) || $filtered_subtabs === [] ) {
			$filtered_subtabs = $default_subtabs;
		}

		$valid_subtabs = [];

		foreach ( $filtered_subtabs as $key => $label ) {
			if ( ! is_string( $key ) || ! is_scalar( $label ) ) {
				continue;
			}

			$subtab_key = sanitize_key( $key );

			if ( $subtab_key !== '' ) {
				$valid_subtabs[ $subtab_key ] = (string) $label;
			}
		}

		return $valid_subtabs;
	}

}
