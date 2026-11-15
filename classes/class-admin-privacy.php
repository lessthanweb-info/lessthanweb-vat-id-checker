<?php
namespace lessthanweb\Vat_ID_Checker\Admin;

/**
 * Integrates VAT customer and order snapshots with WordPress privacy tools.
 *
 * @author	lessthanweb
 * @package	lessthanweb_VAT_ID_Checker
 * @since	1.0.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use lessthanweb\Vat_ID_Checker\Core\Vat_ID_Persistence;

/**
 * Registers the personal-data exporter, eraser, and privacy-policy text.
 */
class Privacy {
	private const ORDERS_PER_PAGE = 50;

	/**
	 * Register privacy callbacks and suggested policy content.
	 *
	 * @param	Vat_ID_Persistence	$persistence	Customer-data persistence service.
	 * @return	void
	 * @since	1.0.0
	 */
	public function __construct( private Vat_ID_Persistence $persistence ) {
		// Use WordPress's standard personal-data request workflow.
		add_filter( 'wp_privacy_personal_data_exporters', [ $this, 'register_exporter' ] );
		add_filter( 'wp_privacy_personal_data_erasers', [ $this, 'register_eraser' ] );
		add_action( 'admin_init', [ $this, 'add_privacy_policy_content' ] );
		add_action( 'woocommerce_privacy_remove_order_personal_data', [ $this, 'erase_order_personal_data' ] );
	}

	/**
	 * Register the plugin's WordPress personal-data exporter.
	 *
	 * @param	array	$exporters	Registered exporters.
	 * @return	array	Exporters with the VAT ID exporter.
	 * @since	1.0.0
	 */
	public function register_exporter( array $exporters ): array {
		// Keep the callback name stable for WordPress export requests.
		$exporters['lessthanweb-vat-id-checker'] = [
			'exporter_friendly_name' => __( 'lessthanweb VAT ID Checker', 'lessthanweb-vat-id-checker' ),
			'callback' => [ $this, 'export_personal_data' ],
		];

		return $exporters;
	}

	/**
	 * Register the plugin's WordPress personal-data eraser.
	 *
	 * @param	array	$erasers	Registered erasers.
	 * @return	array	Erasers with the VAT ID eraser.
	 * @since	1.0.0
	 */
	public function register_eraser( array $erasers ): array {
		// Keep the eraser separate from order retention decisions made by the store.
		$erasers['lessthanweb-vat-id-checker'] = [
			'eraser_friendly_name' => __( 'lessthanweb VAT ID Checker', 'lessthanweb-vat-id-checker' ),
			'callback' => [ $this, 'erase_personal_data' ],
		];

		return $erasers;
	}

	/**
	 * Export customer VAT data and paged WooCommerce order snapshots.
	 *
	 * @param	string	$email_address	Email address for the privacy request.
	 * @param	int	$page	Requested page number.
	 * @return	array	WordPress personal-data exporter result.
	 * @since	1.0.0
	 */
	public function export_personal_data( string $email_address, int $page = 1 ): array {
		// Ignore malformed addresses and resolve customer metadata by account email.
		if ( ! is_email( $email_address ) ) {
			return [
				'data' => [],
				'done' => true,
			];
		}

		$user = get_user_by( 'email', $email_address );

		if ( ! $user ) {
			return [
				'data' => [],
				'done' => true,
			];
		}

		$page = max( 1, $page );
		$export_items = [];

		// Include current account data on the first page without duplicating it later.
		if ( $page === 1 ) {
			$customer_record = get_user_meta( $user->ID, Vat_ID_Persistence::CUSTOMER_META_KEY, true );
			$vat_number = get_user_meta( $user->ID, Vat_ID_Persistence::VAT_NUMBER_META_KEY, true );
			$customer_data = $this->get_customer_export_data( $customer_record, $vat_number );

			if ( $customer_data !== [] ) {
				$export_items[] = $this->create_export_item( 'customer-' . $user->ID, $customer_data );
			}
		}

		// Query order CRUD objects so the exporter works with both order storage modes.
		$orders = wc_get_orders( [
			'customer_id' => (int) $user->ID,
			'limit' => self::ORDERS_PER_PAGE,
			'page' => $page,
			'paginate' => false,
			'return' => 'objects',
		] );

		foreach ( $orders as $order ) {
			if ( ! $order instanceof \WC_Order ) {
				continue;
			}

			$order_data = $this->get_order_export_data( $order );

			if ( $order_data !== [] ) {
				$export_items[] = $this->create_export_item( 'order-' . $order->get_id(), $order_data );
			}
		}

		// A full page may have a following page; WordPress will request it as needed.
		return [
			'data' => $export_items,
			'done' => count( $orders ) < self::ORDERS_PER_PAGE,
		];
	}

	/**
	 * Erase the customer's current VAT data while respecting order retention.
	 *
	 * @param	string	$email_address	Email address for the privacy request.
	 * @return	array	WordPress personal-data eraser result.
	 * @since	1.0.0
	 */
	public function erase_personal_data( string $email_address ): array {
		// Only remove customer metadata after resolving the requested account.
		$user = is_email( $email_address ) ? get_user_by( 'email', $email_address ) : false;

		if ( ! $user ) {
			return [
				'items_removed' => false,
				'items_retained' => false,
				'messages' => [],
				'done' => true,
			];
		}

		$customer_data_removed = $this->persistence->delete_customer_verification( (int) $user->ID );
		$order_data_retained = $this->has_retained_order_data( (int) $user->ID );
		$messages = [];

		if ( ! $customer_data_removed ) {
			$messages[] = __( 'The saved customer VAT ID could not be removed. Please review the account record.', 'lessthanweb-vat-id-checker' );
		}

		if ( $order_data_retained ) {
			$messages[] = __( 'VAT verification snapshots remain attached to WooCommerce orders and follow the store’s order retention and erasure policy.', 'lessthanweb-vat-id-checker' );
		}

		// Preserve historical order evidence; only the current account-level copy is erased here.
		return [
			'items_removed' => $customer_data_removed,
			'items_retained' => $order_data_retained,
			'messages' => $messages,
			'done' => true,
		];
	}

	/**
	 * Remove VAT snapshots when WooCommerce erases/anonymizes an order.
	 *
	 * @param	\WC_Order	$order	Anonymized WooCommerce order.
	 * @return	void
	 * @since	1.0.0
	 */
	public function erase_order_personal_data( \WC_Order $order ): void {
		// Follow WooCommerce's order-retention decision and remove its VAT identifiers.
		$order->delete_meta_data( Vat_ID_Persistence::ORDER_META_KEY );
		$order->delete_meta_data( Vat_ID_Persistence::VAT_NUMBER_META_KEY );
		$order->save();
	}

	/**
	 * Add an accurate summary to WordPress's Privacy Policy Guide.
	 *
	 * @return	void
	 * @since	1.0.0
	 */
	public function add_privacy_policy_content(): void {
		// Keep the privacy guide compatible with installations lacking the helper.
		if ( ! function_exists( 'wp_add_privacy_policy_content' ) ) {
			return;
		}

		$vies_link = '<a href="https://ec.europa.eu/taxation_customs/vies/" target="_blank" rel="noopener noreferrer">VIES</a>';
		$privacy_link = '<a href="https://ec.europa.eu/taxation_customs/vies/#/disclaimer" target="_blank" rel="noopener noreferrer">VIES privacy notice</a>';
		$policy_content = '<p>' . sprintf(
			/* translators: 1: link to VIES information, 2: link to the VIES privacy notice. */
			__( 'When a customer submits a VAT ID, its country prefix and number are sent to the European Commission %1$s service for verification. Read the %2$s.', 'lessthanweb-vat-id-checker' ),
			$vies_link,
			$privacy_link
		) . '</p>';
		$policy_content .= '<p>' . esc_html__( 'When enabled, the name and address returned by VIES are shown temporarily during checkout and are not saved to customer or order records.', 'lessthanweb-vat-id-checker' ) . '</p>';
		$policy_content .= '<p>' . esc_html__( 'The store saves the submitted VAT ID, verification status and time, billing country, and (when available) the customer IP address and its country from WooCommerce local geolocation. Order audit details are visible to users who can edit that order.', 'lessthanweb-vat-id-checker' ) . '</p>';
		$policy_content .= '<p>' . esc_html__( 'The customer’s current VAT ID is removed when their account data is erased. Order verification snapshots remain with their orders and follow the store’s WooCommerce order-retention and erasure policy.', 'lessthanweb-vat-id-checker' ) . '</p>';
		$policy_content .= '<p>' . esc_html__( 'The plugin may store up to 100 privacy-safe diagnostic entries. These entries expire after 30 days and do not contain full VAT IDs or customer IP addresses.', 'lessthanweb-vat-id-checker' ) . '</p>';

		// WordPress sanitizes the allowed policy markup before saving it.
		wp_add_privacy_policy_content( __( 'lessthanweb VAT ID Checker', 'lessthanweb-vat-id-checker' ), wp_kses_post( $policy_content ) );
	}

	/**
	 * Prepare current account metadata as WordPress export fields.
	 *
	 * @param	mixed	$customer_record	Stored verification record.
	 * @param	mixed	$vat_number	Stored full VAT ID.
	 * @return	array	Named customer data fields.
	 * @since	1.0.0
	 */
	private function get_customer_export_data( mixed $customer_record, mixed $vat_number ): array {
		// Export only scalar values from the account's current plugin metadata.
		$data = [];

		if ( is_string( $vat_number ) && $vat_number !== '' ) {
			$data[] = [
				'name' => __( 'Current VAT ID', 'lessthanweb-vat-id-checker' ),
				'value' => $vat_number,
			];
		}

		if ( is_array( $customer_record ) ) {
			foreach ( [
				'country_prefix' => __( 'VAT country prefix', 'lessthanweb-vat-id-checker' ),
				'status' => __( 'Verification status', 'lessthanweb-vat-id-checker' ),
				'reason' => __( 'Verification details', 'lessthanweb-vat-id-checker' ),
				'checked_at' => __( 'Verification time (UTC)', 'lessthanweb-vat-id-checker' ),
			] as $key => $label ) {
				if ( isset( $customer_record[ $key ] ) && is_scalar( $customer_record[ $key ] ) ) {
					$data[] = [
						'name' => $label,
						'value' => (string) $customer_record[ $key ],
					];
				}
			}
		}

		return $data;
	}

	/**
	 * Prepare an order's complete VAT history as WordPress export fields.
	 *
	 * @param	\WC_Order	$order	WooCommerce order.
	 * @return	array	Named order data fields.
	 * @since	1.0.0
	 */
	private function get_order_export_data( \WC_Order $order ): array {
		// Export every saved attempt, including the audit details stored on that order.
		$history = $order->get_meta( Vat_ID_Persistence::ORDER_META_KEY, true );

		if ( ! is_array( $history ) ) {
			return [];
		}

		$data = [];

		foreach ( $history as $attempt_index => $record ) {
			if ( ! is_array( $record ) ) {
				continue;
			}

			$attempt_number = (int) $attempt_index + 1;

			foreach ( [
				'country_prefix' => __( 'VAT country prefix', 'lessthanweb-vat-id-checker' ),
				'vat_number' => __( 'VAT ID', 'lessthanweb-vat-id-checker' ),
				'status' => __( 'Verification status', 'lessthanweb-vat-id-checker' ),
				'reason' => __( 'Verification details', 'lessthanweb-vat-id-checker' ),
				'checked_at' => __( 'Verification time (UTC)', 'lessthanweb-vat-id-checker' ),
				'billing_country' => __( 'Billing country', 'lessthanweb-vat-id-checker' ),
				'mismatch_acknowledged' => __( 'Authorization confirmed', 'lessthanweb-vat-id-checker' ),
				'customer_ip' => __( 'Customer IP address', 'lessthanweb-vat-id-checker' ),
				'ip_country' => __( 'IP country', 'lessthanweb-vat-id-checker' ),
			] as $key => $label ) {
				if ( ! array_key_exists( $key, $record ) || ( ! is_scalar( $record[ $key ] ) && $record[ $key ] !== null ) ) {
					continue;
				}

				$data[] = [
					'name' => sprintf(
						/* translators: 1: attempt number, 2: field label. */
						__( 'Attempt %1$d: %2$s', 'lessthanweb-vat-id-checker' ),
						$attempt_number,
						$label
					),
					'value' => is_bool( $record[ $key ] ) ? ( $record[ $key ] ? __( 'Yes', 'lessthanweb-vat-id-checker' ) : __( 'No', 'lessthanweb-vat-id-checker' ) ) : (string) $record[ $key ],
				];
			}
		}

		return $data;
	}

	/**
	 * Build a WordPress personal-data export item.
	 *
	 * @param	string	$item_id	Stable item identifier.
	 * @param	array	$data	Named export fields.
	 * @return	array	WordPress export item.
	 * @since	1.0.0
	 */
	private function create_export_item( string $item_id, array $data ): array {
		// Use the official exporter data shape and identify the owning account/order.
		return [
			'group_id' => 'lessthanweb-vat-id-checker',
			'group_label' => __( 'VAT ID Checker', 'lessthanweb-vat-id-checker' ),
			'item_id' => $item_id,
			'data' => $data,
		];
	}

	/**
	 * Check whether a customer has a VAT audit snapshot retained on an order.
	 *
	 * @param	int	$customer_id	WordPress customer ID.
	 * @return	bool	Whether an order VAT record is retained.
	 * @since	1.0.0
	 */
	private function has_retained_order_data( int $customer_id ): bool {
		// Use WooCommerce's CRUD query so the check works with HPOS and classic storage.
		$orders = wc_get_orders( [
			'customer_id' => $customer_id,
			'limit' => 1,
			'return' => 'objects',
			// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- Required to find orders retaining VAT audit data.
			'meta_query' => [
				[
					'key' => Vat_ID_Persistence::ORDER_META_KEY,
					'compare' => 'EXISTS',
				],
			],
		] );

		return is_array( $orders ) && $orders !== [];
	}
}
