<?php
namespace lessthanweb\Vat_ID_Checker\Admin\UI;

/**
 * Renders the VAT ID Checker admin page and its reusable UI components.
 *
 * @author	lessthanweb
 * @package	lessthanweb_VAT_ID_Checker
 * @since	1.0.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use lessthanweb\Vat_ID_Checker\Core\Hooks;
use lessthanweb\Vat_ID_Checker\Core\Logger;
use lessthanweb\Vat_ID_Checker\Core\Vat_ID_Persistence;
use lessthanweb\Vat_ID_Checker\Core\Verification_Status;
use lessthanweb\Vat_ID_Checker\Core\Verification_Stats;
use lessthanweb\Vat_ID_Checker\Admin\Page;

/**
 * Admin UI rendering components.
 */
class Components {
	private ?array $verification_history = null;

	/**
	 * Inject the logger used to render the admin diagnostics page.
	 *
	 * @param	Logger	$logger	Plugin diagnostic logger.
	 * @return	void
	 * @since	1.0.0
	 */
	public function __construct( private Logger $logger, private Verification_Stats $verification_stats ) {
		// Share the WordPress-backed log used by the plugin's operational services.
	}

	/**
	 * Render the complete admin page from the prepared extension configurations.
	 *
	 * @param	array	$tabs	Primary tab definitions.
	 * @param	array	$subtabs	Subtab definitions indexed by primary tab.
	 * @param	array	$field_sets	Shared field registry.
	 * @return	void
	 * @since	1.0.0
	 */
	public function render_page( array $tabs, array $subtabs, array $field_sets, string $requested_tab = '', string $requested_subtab = '' ): void {
		// Keep page-level extension output inside the plugin's admin wrapper.
		echo '<div class="wrap lessthanweb-vat-id-checker-admin">';

		// Let extensions render page-level UI before the title and built-in content.
		do_action( Hooks::ACTION_ADMIN_PAGE_BEFORE, $tabs, $subtabs, $field_sets ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- Hook name is a prefixed class constant.

		echo '<h1>' . esc_html__( 'Vat ID', 'lessthanweb-vat-id-checker' ) . '</h1>';

		$active_tab = array_key_exists( $requested_tab, $tabs ) ? $requested_tab : (string) array_key_first( $tabs );
		$active_subtabs = isset( $subtabs[ $active_tab ] ) && is_array( $subtabs[ $active_tab ] ) ? $subtabs[ $active_tab ] : [];
		$active_subtab = array_key_exists( $requested_subtab, $active_subtabs ) ? $requested_subtab : (string) array_key_first( $active_subtabs );

		$this->render_primary_tabs( $tabs, $active_tab );

		echo '<div class="lessthanweb-vat-id-checker-main">';

		foreach ( $tabs as $tab_key => $tab_label ) {
			$tab_subtabs = $subtabs[ $tab_key ] ?? [];
			$is_active = $tab_key === $active_tab;
			$selected_subtab = $is_active ? $active_subtab : '';

			$this->render_tab_panel( $tab_key, $tab_label, $tab_subtabs, $field_sets, $is_active, $selected_subtab );
		}

		echo '</div>';

		// Let extensions render page-level UI after all tab panels and before the wrapper closes.
		do_action( Hooks::ACTION_ADMIN_PAGE_AFTER, $tabs, $subtabs, $field_sets ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- Hook name is a prefixed class constant.

		echo '</div>';
	}

	/**
	 * Render the primary tab navigation.
	 *
	 * @param	array	$tabs	Primary tab definitions.
	 * @return	void
	 * @since	1.0.0
	 */
	private function render_primary_tabs( array $tabs, string $active_tab ): void {
		// Keep the requested panel and primary navigation state synchronized.
		echo '<div class="lessthanweb-vat-id-checker-top-tabs" role="tablist" aria-label="' . esc_attr__( 'VAT ID sections', 'lessthanweb-vat-id-checker' ) . '">';

		foreach ( $tabs as $tab_key => $tab_label ) {
			$is_active = $tab_key === $active_tab;
			$tab_id = 'lessthanweb-vat-id-checker-tab-' . $tab_key;
			$panel_id = 'lessthanweb-vat-id-checker-panel-' . $tab_key;

			echo '<button type="button" class="lessthanweb-vat-id-checker-top-tab' . ( $is_active ? ' is-active' : '' ) . '" id="' . esc_attr( $tab_id ) . '" role="tab" aria-controls="' . esc_attr( $panel_id ) . '" aria-selected="' . ( $is_active ? 'true' : 'false' ) . '" tabindex="' . ( $is_active ? '0' : '-1' ) . '" data-tab-key="' . esc_attr( $tab_key ) . '">' . esc_html( $tab_label ) . '</button>';
		}

		echo '</div>';
	}

	/**
	 * Render one primary tab with its subtab navigation and content panels.
	 *
	 * @param	string	$tab_key	Primary tab key.
	 * @param	string	$tab_label	Primary tab label.
	 * @param	array	$subtabs	Subtab definitions.
	 * @param	array	$field_sets	Shared field registry.
	 * @param	bool	$is_active	Whether the primary tab is selected.
	 * @return	void
	 * @since	1.0.0
	 */
	private function render_tab_panel( string $tab_key, string $tab_label, array $subtabs, array $field_sets, bool $is_active, string $requested_subtab ): void {
		// Share the tab key across navigation, panel IDs, and extension content hooks.
		$panel_id = 'lessthanweb-vat-id-checker-panel-' . $tab_key;
		$active_subtab = array_key_exists( $requested_subtab, $subtabs ) ? $requested_subtab : (string) array_key_first( $subtabs );

		echo '<section class="lessthanweb-vat-id-checker-top-panel" id="' . esc_attr( $panel_id ) . '" role="tabpanel" aria-labelledby="lessthanweb-vat-id-checker-tab-' . esc_attr( $tab_key ) . '"' . ( $is_active ? '' : ' hidden' ) . '>';
		echo '<h2 class="screen-reader-text">' . esc_html( $tab_label ) . '</h2>';
		echo '<div class="lessthanweb-vat-id-checker-layout">';
		echo '<div class="lessthanweb-vat-id-checker-sidebar">';
		echo '<div class="lessthanweb-vat-id-checker-subtabs" role="tablist" aria-label="' . esc_attr( $tab_label ) . '">';

		foreach ( $subtabs as $subtab_key => $subtab_label ) {
			$subtab_active = $subtab_key === $active_subtab;
			$subtab_id = 'lessthanweb-vat-id-checker-subtab-' . $tab_key . '-' . $subtab_key;
			$content_id = 'lessthanweb-vat-id-checker-content-' . $tab_key . '-' . $subtab_key;

			echo '<button type="button" class="lessthanweb-vat-id-checker-subtab' . ( $subtab_active ? ' is-active' : '' ) . '" id="' . esc_attr( $subtab_id ) . '" role="tab" aria-controls="' . esc_attr( $content_id ) . '" aria-selected="' . ( $subtab_active ? 'true' : 'false' ) . '" tabindex="' . ( $subtab_active ? '0' : '-1' ) . '" data-subtab-key="' . esc_attr( $subtab_key ) . '">' . esc_html( $subtab_label ) . '</button>';
		}

		echo '</div>';
		// Keep support links alongside the navigation, outside the tablist.
		echo '<aside class="lessthanweb-vat-id-checker-support-card" aria-label="' . esc_attr__( 'Need help?', 'lessthanweb-vat-id-checker' ) . '">';
		echo '<h2>' . esc_html__( 'Need help?', 'lessthanweb-vat-id-checker' ) . '</h2>';
		echo '<p>' . esc_html__( 'Browse the documentation or contact us if you need a hand.', 'lessthanweb-vat-id-checker' ) . '</p>';
		echo '<div class="lessthanweb-vat-id-checker-support-links">';
		echo '<a href="' . esc_url( 'https://www.lessthanweb.com/docs/' ) . '" target="_blank" rel="noopener noreferrer">' . esc_html__( 'Documentation', 'lessthanweb-vat-id-checker' ) . '</a>';
		echo '<a href="' . esc_url( 'https://www.lessthanweb.com/support/' ) . '" target="_blank" rel="noopener noreferrer">' . esc_html__( 'Contact us', 'lessthanweb-vat-id-checker' ) . '</a>';
		echo '</div>';
		echo '</aside>';
		echo '</div>';
		echo '<div class="lessthanweb-vat-id-checker-content pico">';

		foreach ( $subtabs as $subtab_key => $subtab_label ) {
			$is_subtab_active = $subtab_key === $active_subtab;
			$content_id = 'lessthanweb-vat-id-checker-content-' . $tab_key . '-' . $subtab_key;

			echo '<section class="lessthanweb-vat-id-checker-content-panel" id="' . esc_attr( $content_id ) . '" role="tabpanel" aria-labelledby="lessthanweb-vat-id-checker-subtab-' . esc_attr( $tab_key ) . '-' . esc_attr( $subtab_key ) . '"' . ( $is_subtab_active ? '' : ' hidden' ) . '>';
			echo '<h2>' . esc_html( $subtab_label ) . '</h2>';
			
			$this->render_subtab_content( $tab_key, $subtab_key, $field_sets );
			
			// Let extensions add subtab content after the built-in content for this panel.
			do_action( Hooks::get_subtab_content_action( $tab_key, $subtab_key ) ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- Hook name is a prefixed class constant.
			
			echo '</section>';
		}

		echo '</div>';
		echo '</div>';
		echo '</section>';
	}

	/**
	 * Render the built-in content for the selected tab.
	 *
	 * @param	string	$tab_key	Primary tab key.
	 * @param	string	$subtab_key	Subtab key.
	 * @param	array	$field_sets	Shared field registry.
	 * @return	void
	 * @since	1.0.0
	 */
	private function render_subtab_content( string $tab_key, string $subtab_key, array $field_sets ): void {
		// Keep the overview concise while linking it to the working checkout flow.
		if ( $tab_key === 'overview' && $subtab_key === 'summary' ) {
			$this->render_overview_summary();
			
			return;
		}

		if ( $tab_key === 'overview' && $subtab_key === 'logs' ) {
			$this->render_log_entries();
			
			return;
		}

		$context_fields = $field_sets['settings'] ?? [];

		if ( is_array( $context_fields ) ) {
			$section_fields = array_filter(
				$context_fields,
				static function ( mixed $field ) use ( $tab_key, $subtab_key ): bool {
					$field_tab = is_array( $field ) && isset( $field['tab'] ) && is_string( $field['tab'] ) ? sanitize_key( $field['tab'] ) : 'settings';
					$field_section = is_array( $field ) && isset( $field['section'] ) && is_string( $field['section'] ) ? sanitize_key( $field['section'] ) : 'general';

					return $field_tab === $tab_key && $field_section === $subtab_key;
				}
			);

			// Render a save form only when this panel owns registered settings fields.
			if ( $section_fields !== [] ) {
				$saved_settings = get_option( LESSTHANWEB_VAT_ID_CHECKER_SETTINGS_OPTION, [] );
				$saved_settings = is_array( $saved_settings ) ? $saved_settings : [];

				$section_note = match ( $subtab_key ) {
					'general' => __( 'These settings control VAT ID checkout field placement, customer-facing messages, and zero-tax display.', 'lessthanweb-vat-id-checker' ),
					'vies' => __( 'These settings control company details and checkout behavior when VIES is unavailable.', 'lessthanweb-vat-id-checker' ),
					'invoices' => __( 'Enable optional invoice integrations and choose the VAT ID label shown on supported invoices.', 'lessthanweb-vat-id-checker' ),
					default => '',
				};

				if ( $section_note !== '' ) {
					echo '<p class="lessthanweb-vat-id-checker-section-note">' . esc_html( $section_note ) . '</p>';
				}

				echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
				echo '<input type="hidden" name="action" value="' . esc_attr( Page::SAVE_SETTINGS_ACTION ) . '">';
				echo '<input type="hidden" name="settings_tab" value="' . esc_attr( $tab_key ) . '">';
				echo '<input type="hidden" name="settings_section" value="' . esc_attr( $subtab_key ) . '">';
				
				wp_nonce_field( Page::SAVE_SETTINGS_NONCE_ACTION );
				
				$this->render_fields( $section_fields, 'settings', $saved_settings, true );
				
				echo '<div class="lessthanweb-vat-id-checker-settings-submit">';
				echo '<hr class="lessthanweb-vat-id-checker-settings-separator">';
				echo '<input type="submit" name="btn_save" value="' . esc_attr__( 'Save', 'lessthanweb-vat-id-checker' ) . '">';
				echo '</div>';
				echo '</form>';
			}
		}

		if ( $tab_key === 'verification-history' && in_array( $subtab_key, [ 'checks', 'unverified' ], true ) ) {
			$this->render_verification_history( $subtab_key === 'unverified' );

			return;
		}

		if ( $tab_key === 'help' ) {
			$this->render_help_content( $subtab_key );
		}
	}

	/**
	 * Render live verification counts and the configured WooCommerce checkout flow.
	 *
	 * @return	void
	 * @since	1.0.0
	 */
	private function render_overview_summary(): void {
		// Explain the scope before showing the installation's live counters.
		echo '<p>' . esc_html__( 'Live overview of VAT ID verification activity and the checkout page configured in WooCommerce.', 'lessthanweb-vat-id-checker' ) . '</p>';

		// Avoid presenting misleading zero counts when the saved option is invalid.
		$stats = $this->verification_stats->get_summary();

		if ( $stats === null ) {
			echo '<p class="lessthanweb-vat-id-checker-summary-error">' . esc_html__( 'Verification statistics are unavailable. Check the Logs subtab for details.', 'lessthanweb-vat-id-checker' ) . '</p>';
		} else {
			$recent_counts = $stats['last_24_hours'];
			$total_counts = $stats['statuses'];

			if ( $stats['tracking_started_at'] > 0 ) {
				$tracking_started = sprintf(
					/* translators: %s: localized date and time when statistics tracking began */
					__( 'Tracking since %s.', 'lessthanweb-vat-id-checker' ),
					wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $stats['tracking_started_at'] )
				);
			} else {
				$tracking_started = __( 'Tracking begins when the first verification is recorded.', 'lessthanweb-vat-id-checker' );
			}

			// Keep summary metrics scannable while preserving status context.
			echo '<div class="lessthanweb-vat-id-checker-summary-grid">';

			$this->render_summary_card(
				__( 'Active checkout flow', 'lessthanweb-vat-id-checker' ),
				$this->get_active_checkout_flow(),
				__( 'Based on the Checkout page assigned in WooCommerce.', 'lessthanweb-vat-id-checker' )
			);

			$this->render_summary_card(
				__( 'Last 24 hours', 'lessthanweb-vat-id-checker' ),
				number_format_i18n( array_sum( $recent_counts ) ),
				sprintf(
					/* translators: 1: valid checks, 2: invalid checks, 3: unverified checks */
					__( '%1$s valid, %2$s invalid, %3$s unverified', 'lessthanweb-vat-id-checker' ),
					number_format_i18n( $recent_counts[ Verification_Status::VALID->value ] ),
					number_format_i18n( $recent_counts[ Verification_Status::INVALID->value ] ),
					number_format_i18n( $recent_counts[ Verification_Status::UNVERIFIED->value ] )
				)
			);

			$this->render_summary_card(
				__( 'Total checks recorded', 'lessthanweb-vat-id-checker' ),
				number_format_i18n( $stats['total'] ),
				sprintf(
					/* translators: 1: valid checks, 2: invalid checks, 3: unverified checks */
					__( '%1$s valid, %2$s invalid, %3$s unverified', 'lessthanweb-vat-id-checker' ),
					number_format_i18n( $total_counts[ Verification_Status::VALID->value ] ),
					number_format_i18n( $total_counts[ Verification_Status::INVALID->value ] ),
					number_format_i18n( $total_counts[ Verification_Status::UNVERIFIED->value ] )
				)
			);

			echo '</div>';
			
			echo '<p class="lessthanweb-vat-id-checker-summary-note">' . esc_html( $tracking_started ) . '</p>';
		}

		// Point store managers to the relevant setting without duplicating its controls.
		echo '<p>' . esc_html__( 'VIES outage behavior can be configured under Settings > VIES.', 'lessthanweb-vat-id-checker' ) . '</p>';
	}

	/**
	 * Render one summary metric card.
	 *
	 * @param	string	$label	Metric label.
	 * @param	string	$value	Primary metric value.
	 * @param	string	$detail	Supporting detail.
	 * @return	void
	 * @since	1.0.0
	 */
	private function render_summary_card( string $label, string $value, string $detail ): void {
		// Use block-level content so the card remains readable before styles load.
		echo '<article class="lessthanweb-vat-id-checker-summary-card"><p class="lessthanweb-vat-id-checker-summary-label">' . esc_html( $label ) . '</p><p class="lessthanweb-vat-id-checker-summary-value"><strong>' . esc_html( $value ) . '</strong></p><p class="lessthanweb-vat-id-checker-summary-detail">' . esc_html( $detail ) . '</p></article>';
	}

	/**
	 * Detect whether the assigned WooCommerce Checkout page uses the Checkout Block.
	 *
	 * @return	string	Detected checkout flow or an explicit configuration state.
	 * @since	1.0.0
	 */
	private function get_active_checkout_flow(): string {
		// Use WooCommerce's configured checkout page rather than observed check sources.
		$checkout_page_id = function_exists( 'wc_get_page_id' ) ? wc_get_page_id( 'checkout' ) : 0;

		if ( ! is_int( $checkout_page_id ) || $checkout_page_id <= 0 ) {
			return __( 'Checkout page not configured', 'lessthanweb-vat-id-checker' );
		}

		// Distinguish a missing page from a configured Classic Checkout page.
		$checkout_page = get_post( $checkout_page_id );

		if ( ! is_object( $checkout_page ) ) {
			return __( 'Checkout page not found', 'lessthanweb-vat-id-checker' );
		}

		// WooCommerce's assigned page content identifies the active block-based flow.
		if ( function_exists( 'has_block' ) && has_block( 'woocommerce/checkout', $checkout_page_id ) ) {
			return __( 'Checkout Block', 'lessthanweb-vat-id-checker' );
		}

		return __( 'Classic Checkout', 'lessthanweb-vat-id-checker' );
	}

	/**
	 * Render the latest order verification results in a bounded table.
	 *
	 * @param	bool	$unverified_only	Whether to show only unverified latest results.
	 * @return	void
	 * @since	1.0.0
	 */
	private function render_verification_history( bool $unverified_only ): void {
		$description = $unverified_only ? __( 'Orders whose latest saved VIES result is unverified.', 'lessthanweb-vat-id-checker' ) : __( 'The latest saved VIES result for each order.', 'lessthanweb-vat-id-checker' );
		
		echo '<p>' . esc_html( $description ) . '</p>';

		// Filter only after loading shared rows so both subtabs use one bounded WooCommerce query.
		$entries = array_filter(
			$this->get_verification_history(),
			static function ( array $entry ) use ( $unverified_only ): bool {
				return current_user_can( 'edit_shop_order', $entry['order']->get_id() ) && ( ! $unverified_only || $entry['record']['status'] === Verification_Status::UNVERIFIED->value );
			}
		);

		$entries = array_slice( array_values( $entries ), 0, 50 );

		// Keep an empty history explicit instead of rendering a blank table.
		if ( $entries === [] ) {
			$message = $unverified_only ? __( 'There are no orders with an unverified latest result.', 'lessthanweb-vat-id-checker' ) : __( 'There are no VAT ID verification records yet.', 'lessthanweb-vat-id-checker' );
			
			echo '<p>' . esc_html( $message ) . '</p>';

			return;
		}

		// Use a horizontal wrapper so all columns remain available on narrow screens.
		echo '<div class="lessthanweb-vat-id-checker-history-table-wrap"><table class="lessthanweb-vat-id-checker-history-table">';
		echo '<thead><tr><th scope="col">' . esc_html__( 'Order', 'lessthanweb-vat-id-checker' ) . '</th><th scope="col">' . esc_html__( 'VAT ID', 'lessthanweb-vat-id-checker' ) . '</th><th scope="col">' . esc_html__( 'Result', 'lessthanweb-vat-id-checker' ) . '</th><th scope="col">' . esc_html__( 'Checked', 'lessthanweb-vat-id-checker' ) . '</th></tr></thead><tbody>';

		foreach ( $entries as $entry ) {
			$order = $entry['order'];
			$record = $entry['record'];
			$status = $record['status'];
			$status_label = $this->get_verification_status_label( $status );
			$datetime = $record['checked_at'];
			$date_format = get_option( 'date_format' );
			$time_format = get_option( 'time_format' );
			$display_format = ( is_string( $date_format ) ? $date_format : 'Y-m-d' ) . ' ' . ( is_string( $time_format ) ? $time_format : 'H:i:s' );
			$display_datetime = wp_date( $display_format, $entry['timestamp'] );

			// Link each record to the WooCommerce editor while escaping stored and generated values.
			echo '<tr data-order-id="' . esc_attr( (string) $order->get_id() ) . '">';
			echo '<td><a href="' . esc_url( $order->get_edit_order_url() ) . '">#' . esc_html( (string) $order->get_id() ) . '</a></td>';
			echo '<td>' . esc_html( $record['country_prefix'] . $record['vat_number'] ) . '</td>';
			echo '<td><span class="lessthanweb-vat-id-checker-history-status lessthanweb-vat-id-checker-history-status--' . esc_attr( $status ) . '">' . esc_html( $status_label ) . '</span></td>';
			echo '<td><time datetime="' . esc_attr( $datetime ) . '">' . esc_html( $display_datetime ) . '</time></td>';
			echo '</tr>';
		}

		echo '</tbody></table></div>';
	}

	/**
	 * Load and order the latest well-formed verification result for each recent order.
	 *
	 * @return	array
	 * @since	1.0.0
	 */
	private function get_verification_history(): array {
		// Reuse the same bounded order query for both history subtabs on this page render.
		if ( $this->verification_history !== null ) {
			return $this->verification_history;
		}

		$orders = wc_get_orders( [
			'limit' => 100,
			'orderby' => 'date',
			'order' => 'DESC',
			'return' => 'objects',
			// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- Required to find orders with verification history.
			'meta_query' => [
				[
					'key' => Vat_ID_Persistence::ORDER_META_KEY,
					'compare' => 'EXISTS',
				],
			],
		] );

		$entries = [];

		// Read verification snapshots through WooCommerce CRUD for classic storage and HPOS.
		foreach ( is_array( $orders ) ? $orders : [] as $order ) {
			if ( ! $order instanceof \WC_Order ) {
				continue;
			}

			$history = $order->get_meta( Vat_ID_Persistence::ORDER_META_KEY, true );

			if ( ! is_array( $history ) ) {
				continue;
			}

			// Use the latest well-formed snapshot, matching the order audit panel.
			foreach ( array_reverse( $history ) as $record ) {
				if ( ! is_array( $record )
					|| ! isset( $record['country_prefix'], $record['vat_number'], $record['status'], $record['checked_at'] )
					|| ! is_string( $record['country_prefix'] )
					|| ! is_string( $record['vat_number'] )
					|| ! is_string( $record['status'] )
					|| ! is_string( $record['checked_at'] )
					|| ! in_array(
						$record['status'],
						[
							Verification_Status::VALID->value,
							Verification_Status::INVALID->value,
							Verification_Status::UNVERIFIED->value,
						],
						true
					)
				) {
					continue;
				}

				$timestamp = strtotime( $record['checked_at'] );

				if ( $timestamp === false ) {
					continue;
				}

				$entries[] = [
					'order' => $order,
					'record' => $record,
					'timestamp' => $timestamp,
				];

				break;
			}
		}

		// Sort by the verification time rather than order creation time.
		usort(
			$entries,
			static function ( array $first, array $second ): int {
				return $second['timestamp'] <=> $first['timestamp'];
			}
		);

		$this->verification_history = $entries;

		return $this->verification_history;
	}

	/**
	 * Return the translated label for a known verification result.
	 *
	 * @param	string	$status	Stored verification status.
	 * @return	string	Translated status label.
	 * @since	1.0.0
	 */
	private function get_verification_status_label( string $status ): string {
		// Keep the customer-facing result labels consistent with the order audit panel.
		return match ( $status ) {
			Verification_Status::VALID->value => __( 'Valid', 'lessthanweb-vat-id-checker' ),
			Verification_Status::INVALID->value => __( 'Invalid', 'lessthanweb-vat-id-checker' ),
			Verification_Status::UNVERIFIED->value => __( 'Unverified', 'lessthanweb-vat-id-checker' ),
			default => __( 'Unknown', 'lessthanweb-vat-id-checker' ),
		};
	}

	/**
	 * Render stored diagnostics in newest-first order.
	 *
	 * @return	void
	 * @since	1.0.0
	 */
	private function render_log_entries(): void {
		// The logger has already validated each row and removed expired entries.
		$entries = array_reverse( $this->logger->get_entries() );

		if ( $entries === [] ) {
			echo '<p>' . esc_html__( 'There are no diagnostic entries yet.', 'lessthanweb-vat-id-checker' ) . '</p>';

			return;
		}

		echo '<ol class="lessthanweb-vat-id-checker-log-list">';

		foreach ( $entries as $entry ) {
			$level = $entry['level'];
			$timestamp = $entry['timestamp'];
			$datetime = str_replace( ' ', 'T', $timestamp ) . 'Z';
			$message = $this->logger->get_message( $entry['reason'] );

			echo '<li class="lessthanweb-vat-id-checker-log lessthanweb-vat-id-checker-log--' . esc_attr( sanitize_html_class( $level ) ) . '">';
			echo '<div class="lessthanweb-vat-id-checker-log-heading"><strong>' . esc_html( ucfirst( $level ) ) . '</strong><time datetime="' . esc_attr( $datetime ) . '">' . esc_html( $timestamp ) . ' ' . esc_html__( 'UTC', 'lessthanweb-vat-id-checker' ) . '</time></div>';
			echo '<p>' . esc_html( $message ) . '</p>';
			echo '</li>';
		}

		echo '</ol>';
		echo '<form class="lessthanweb-vat-id-checker-clear-logs" method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		echo '<input type="hidden" name="action" value="' . esc_attr( Page::CLEAR_LOGS_ACTION ) . '">';

		wp_nonce_field( Page::CLEAR_LOGS_NONCE_ACTION );

		echo '<button type="submit" class="button button-secondary">' . esc_html__( 'Clear logs', 'lessthanweb-vat-id-checker' ) . '</button>';
		echo '</form>';
	}

	/**
	 * Render configured fields using the supported UI components.
	 *
	 * @param	array	$fields	Field definitions for a context.
	 * @param	string	$context	Field context.
	 * @return	void
	 * @since	1.0.0
	 */
	private function render_fields( array $fields, string $context, array $saved_values = [], bool $editable = false ): void {
		// Render only the small component types used by the initial UI.
		foreach ( $fields as $field_key => $field ) {
			if ( ! is_string( $field_key ) || ! is_array( $field ) || ! isset( $field['type'], $field['label'] ) || ! is_scalar( $field['type'] ) || ! is_scalar( $field['label'] ) ) {
				continue;
			}

			$type = sanitize_key( (string) $field['type'] );
			$field_id = 'lessthanweb-vat-id-checker-' . sanitize_key( $context ) . '-' . sanitize_key( $field_key );
			$label = (string) $field['label'];
			$note = isset( $field['description'] ) && is_scalar( $field['description'] ) ? (string) $field['description'] : '';
			$value = isset( $field['default'] ) && is_scalar( $field['default'] ) ? (string) $field['default'] : '';
			$is_pro_only = ! empty( $field['pro_only'] );

			if ( $is_pro_only && $note === '' ) {
				$note = __( 'Upgrade to Pro to enable this feature.', 'lessthanweb-vat-id-checker' );
			}

			$field_value = ! $is_pro_only && array_key_exists( $field_key, $saved_values ) && is_scalar( $saved_values[ $field_key ] ) ? $saved_values[ $field_key ] : $value;
			
			$input_name = 'settings[' . $field_key . ']';

			if ( $type === 'notice' ) {
				echo '<aside class="lessthanweb-vat-id-checker-field-notice" role="note">' . wp_kses_post( $label ) . '</aside>';

				continue;
			}

			echo '<div class="lessthanweb-vat-id-checker-field' . ( $is_pro_only ? ' lessthanweb-vat-id-checker-pro-field' : '' ) . '">';
			echo '<label for="' . esc_attr( $field_id ) . '">' . esc_html( $label );

			if ( $is_pro_only ) {
				echo ' <span class="lessthanweb-vat-id-checker-pro-badge">PRO</span>';
			}

			echo '</label>';

			if ( $type === 'text' ) {
				echo '<input type="text" id="' . esc_attr( $field_id ) . '"';

				// Add a settings name only for fields editable in this version.
				if ( $editable && ! $is_pro_only ) {
					echo ' name="' . esc_attr( $input_name ) . '"';
				}

				echo ' value="' . esc_attr( (string) $field_value ) . '"' . disabled( ! $editable || $is_pro_only, true, false ) . '>';
			} elseif ( $type === 'number' ) {
				echo '<input type="number" id="' . esc_attr( $field_id ) . '"';

				// Allow decimal values while retaining the browser's numeric-only control.
				echo ' step="any"';

				// Keep locked and Pro-only settings out of form submissions.
				if ( $editable && ! $is_pro_only ) {
					echo ' name="' . esc_attr( $input_name ) . '"';
				}

				echo ' value="' . esc_attr( (string) $field_value ) . '"' . disabled( ! $editable || $is_pro_only, true, false ) . '>';
			} elseif ( $type === 'select' ) {
				echo '<select id="' . esc_attr( $field_id ) . '"';

				// Keep locked and Pro-only settings out of form submissions.
				if ( $editable && ! $is_pro_only ) {
					echo ' name="' . esc_attr( $input_name ) . '"';
				}

				echo disabled( ! $editable || $is_pro_only, true, false ) . '>';
				
				$options = isset( $field['options'] ) && is_array( $field['options'] ) ? $field['options'] : [];

				foreach ( $options as $option_value => $option_label ) {
					if ( ! is_scalar( $option_value ) || ! is_scalar( $option_label ) ) {
						continue;
					}

					echo '<option value="' . esc_attr( (string) $option_value ) . '"' . selected( (string) $option_value, (string) $field_value, false ) . '>' . esc_html( (string) $option_label ) . '</option>';
				}

				echo '</select>';
			} elseif ( $type === 'toggle' ) {
				echo '<input type="checkbox" id="' . esc_attr( $field_id ) . '"';

				// Only editable fields should submit a value.
				if ( $editable && ! $is_pro_only ) {
					echo ' name="' . esc_attr( $input_name ) . '"';
				}

				echo ' value="1" role="switch"' . disabled( ! $editable || $is_pro_only, true, false ) . checked( ! empty( $field_value ), true, false ) . '>';
			} else {
				echo '</div>';
				
				continue;
			}

			if ( $note !== '' ) {
				echo '<small>' . esc_html( $note ) . '</small>';
			}

			echo '</div>';
		}
	}

	/**
	 * Render help text after allowing extensions to add or replace entries.
	 *
	 * @param	string	$subtab_key	Help subtab key.
	 * @return	void
	 * @since	1.0.0
	 */
	private function render_help_content( string $subtab_key ): void {
		// Keep feature guidance available in the admin without relying on external documentation.
		$help = [
			'setup' => __(
				'<p>Open <strong>WooCommerce &gt; Vat ID &gt; Settings</strong> to configure the plugin. Save your changes at the bottom of each settings section.</p>
				<h3>General and VIES settings</h3>
				<p>Under <strong>General</strong>, choose whether Classic Checkout shows the VAT fields in Order details or the Billing address, and whether customers see concise or detailed VAT ID checkout messages. The Checkout Block places address fields in its billing and shipping sections. You can also choose whether to show a zero-value Tax/VAT line when no tax is charged.</p>
				<p>Under <strong>VIES</strong>, you can choose whether to show a company name and address returned by VIES after a successful check. These details appear only during checkout and are not saved.</p>
				<h3>Invoice settings</h3>
				<p>Under <strong>Invoices</strong>, enable the WP Overnight or YITH invoice integration if that plugin is installed. Each integration is off by default. You can change the label printed next to the saved VAT ID. The VAT ID appears on invoices, not packing slips.</p>
				<p>Settings marked <strong>Pro</strong> require the separate Pro add-on.</p>',
				'lessthanweb-vat-id-checker'
			),
			'checkout' => __(
				'<p>Classic Checkout and the Checkout Block can show optional VAT country and VAT ID fields. Customers choose the VAT country separately and enter the VAT number without its country prefix. Leaving the VAT ID blank does not send a check to VIES.</p>
				<p>After a customer submits a VAT ID, the plugin asks the European Commission VIES service to check it. The result means:</p>
				<ul>
					<li><strong>Valid:</strong> VIES confirmed the VAT ID is valid.</li>
					<li><strong>Invalid:</strong> VIES confirmed the VAT ID is invalid. Checkout is blocked and tax is not removed.</li>
					<li><strong>Unverified:</strong> VIES could not give a clear answer, for example because the service was unavailable. This does not mean the VAT ID is invalid.</li>
				</ul>
				<p>If the VAT country is different from the billing country, the customer must confirm that they are allowed to use that VAT ID for the purchase before the plugin can remove tax. Without that confirmation, normal taxes remain.</p>',
				'lessthanweb-vat-id-checker'
			),
			'tax' => __(
				'<p>A valid VAT ID does not automatically make an order tax-free. The result also depends on your WooCommerce tax setup and the customer tax destination.</p>
				<ul>
					<li><strong>Domestic customers:</strong> By default, the plugin keeps normal taxes when the customer tax destination is in the same country as the store, even if VIES confirms the VAT ID is valid. This is controlled by <strong>Keep tax for domestic VAT IDs</strong>. Turn it off only if your tax advisor confirms your rules require domestic VAT-ID exemptions.</li>
					<li><strong>VIES outages:</strong> In <strong>Settings &gt; VIES</strong>, choose whether checkout can continue when VIES cannot check a VAT ID. The default is to allow checkout and mark the result unverified. A separate setting can allow tax removal for unverified IDs, but it is off by default. When the domestic safeguard is on, it still keeps tax for domestic customers.</li>
					<li><strong>Zero-tax display:</strong> Turn on <strong>Show the tax line when tax is zero</strong> under <strong>Settings &gt; General</strong> to show a zero-value Tax/VAT line in checkout, order totals, and emails, including for tax-exempt orders.</li>
				</ul>
				<p>A confirmed-invalid VAT ID never removes tax. This plugin does not provide tax or legal advice. Ask your tax advisor or accountant to review your tax setup and how the plugin applies it.</p>',
				'lessthanweb-vat-id-checker'
			),
			'account' => __(
				'<p>Customers can view, update, or remove their current VAT ID in <strong>My Account</strong>. They choose the VAT country and enter the number separately.</p>
				<p>When a customer updates their VAT ID, the plugin checks it with VIES. If VIES cannot give a clear answer, the result is saved as unverified. Removing the VAT ID clears the customer account record.</p>
				<p>Changing or removing an account VAT ID does not change VAT details already saved with earlier orders.</p>',
				'lessthanweb-vat-id-checker'
			),
			'orders' => __(
				'<p>Order billing details show the VAT ID submitted for that order. The VAT ID panel shows the latest result, any available explanation, the billing country, and any authorization confirmation recorded when the VAT and billing countries differed. It also shows the customer IP address and country when WooCommerce local geolocation provides them.</p>
				<p>Earlier checks are listed under <strong>Previous attempts</strong>. To check the saved VAT ID again, use the recheck button in the order panel. Each recheck adds a new result to the history and does not change the order taxes. You must have permission to edit the order to recheck it.</p>',
				'lessthanweb-vat-id-checker'
			),
			'activity' => __(
				'<p><strong>Overview &gt; Summary</strong> shows the checkout flow assigned in WooCommerce, verification counts for the last 24 hours, and the total checks recorded since tracking began.</p>
				<p><strong>Verification history &gt; Recent checks</strong> shows the latest saved result for each order. Choose <strong>Unverified</strong> to see orders whose latest result could not be confirmed. Open an order to see its earlier attempts.</p>
				<p><strong>Overview &gt; Logs</strong> helps troubleshoot VIES or plugin problems. Each entry contains a time, severity, and a short reason; it does not contain VAT IDs or customer IP addresses. The plugin keeps up to 100 entries for 30 days. Use <strong>Clear logs</strong> to remove them sooner.</p>',
				'lessthanweb-vat-id-checker'
			),
			'privacy' => sprintf(
				/* translators: 1: link to VIES information, 2: link to the VIES privacy notice. */
				__( '<p>The VAT country prefix and number are sent to the European Commission VIES service for verification. The customer IP address is not sent to VIES. Read the %1$s and its %2$s.</p>
				<p>If enabled, the name and address returned by VIES are shown temporarily during checkout and are not saved. The store saves the current customer VAT ID and verification result. Order history can also include the VAT ID, result, billing country, authorization confirmation, and the customer IP address and country from WooCommerce local geolocation.</p>
				<p>WordPress personal-data exports include account data and order snapshots. Account erasure removes the customer account VAT data. Order snapshots remain with their orders and follow the store’s WooCommerce order-retention and erasure policy.</p>', 'lessthanweb-vat-id-checker' ),
				'<a href="https://ec.europa.eu/taxation_customs/vies/" target="_blank" rel="noopener noreferrer">' . esc_html__( 'VIES information', 'lessthanweb-vat-id-checker' ) . '</a>',
				'<a href="https://ec.europa.eu/taxation_customs/vies/#/disclaimer" target="_blank" rel="noopener noreferrer">' . esc_html__( 'privacy notice', 'lessthanweb-vat-id-checker' ) . '</a>'
			),
		];

		// Let extensions add or replace Help text before validating and sanitizing the selected entry.
		$help = apply_filters( Hooks::FILTER_ADMIN_HELP_CONTENT, $help ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- Hook name is a prefixed class constant.

		if ( ! is_array( $help ) || ! isset( $help[ $subtab_key ] ) || ! is_scalar( $help[ $subtab_key ] ) ) {
			return;
		}

		// Allow safe formatting in extension-provided help while stripping unsafe markup.
		echo '<div class="lessthanweb-vat-id-checker-help-content">' . wp_kses_post( (string) $help[ $subtab_key ] ) . '</div>';
	}
}
