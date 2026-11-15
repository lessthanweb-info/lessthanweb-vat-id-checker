<?php
namespace lessthanweb\Vat_ID_Checker\Admin;

/**
 * Displays order VAT verification details and handles authorized rechecks.
 *
 * @author	lessthanweb
 * @package	lessthanweb_VAT_ID_Checker
 * @since	1.0.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use lessthanweb\Vat_ID_Checker\Core\Fields;
use lessthanweb\Vat_ID_Checker\Core\Hooks;
use lessthanweb\Vat_ID_Checker\Core\Logger;
use lessthanweb\Vat_ID_Checker\Core\Vat_ID_Persistence;
use lessthanweb\Vat_ID_Checker\Core\Verification_Result;
use lessthanweb\Vat_ID_Checker\Core\Verification_Status;
use lessthanweb\Vat_ID_Checker\Core\Vies_Client;

/**
 * Adds order-screen billing details, an audit panel, and a single-order recheck.
 */
class Order_Details {
	public const RECHECK_ACTION = 'lessthanweb_vat_id_checker_recheck_order';
	public const RECHECK_NONCE_ACTION = 'lessthanweb-vat-id-checker-recheck-order';
	private const HPOS_SCREEN_ID = 'woocommerce_page_wc-orders';
	private const BLOCKS_VAT_COUNTRY_FIELD_SUFFIX = 'lessthanweb-vat-id-checker/vat-country';
	private const BLOCKS_VAT_NUMBER_FIELD_SUFFIX = 'lessthanweb-vat-id-checker/vat-number';
	private const BLOCKS_MISMATCH_FIELD_SUFFIX = 'lessthanweb-vat-id-checker/mismatch-confirmed';

	/**
	 * Register order display and recheck hooks.
	 *
	 * @param	Fields	$fields	Shared field definitions.
	 * @param	Vies_Client	$vies_client	Server-side VIES client.
	 * @param	Vat_ID_Persistence	$persistence	Order verification persistence.
	 * @param	Logger	$logger	Privacy-safe diagnostic logger.
	 * @return	void
	 * @since	1.0.0
	 */
	public function __construct(
		private Fields $fields,
		private Vies_Client $vies_client,
		private Vat_ID_Persistence $persistence,
		private Logger $logger
	) {
		// Use WooCommerce's order object on both the classic and HPOS screens.
		add_action( 'woocommerce_admin_order_data_after_billing_address', [ $this, 'render_billing_vat_number' ] );
		add_action( 'add_meta_boxes', [ $this, 'register_classic_meta_box' ], 10, 2 );
		add_action( 'add_meta_boxes_woocommerce_page_wc-orders', [ $this, 'register_hpos_meta_box' ], 10, 2 );
		add_filter( 'woocommerce_admin_billing_fields', [ $this, 'filter_admin_billing_fields' ], 20, 3 );
		add_filter( 'woocommerce_admin_shipping_fields', [ $this, 'filter_admin_order_fields' ], 20, 3 );

		// Route the manual check through a nonce- and capability-protected AJAX handler.
		add_action( 'wp_ajax_' . self::RECHECK_ACTION, [ $this, 'ajax_recheck_order' ] ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- Hook name is a prefixed class constant.
	}

	/**
	 * Hide the Blocks checkbox from legacy or unchecked orders.
	 *
	 * @param	array	$admin_fields	Fields prepared by WooCommerce for the order screen.
	 * @param	mixed	$order	WooCommerce order or false.
	 * @param	string	$context	Order screen context.
	 * @return	array	Filtered order fields.
	 * @since	1.0.0
	 */
	public function filter_admin_order_fields( array $admin_fields, mixed $order = null, string $context = 'edit' ): array {
		// Keep the order-only VAT inputs together with billing instead of shipping.
		$hide_mismatch_field = $order instanceof \WC_Order && ! $this->has_confirmed_mismatch( $order );

		foreach ( array_keys( $admin_fields ) as $field_key ) {
			if ( ! is_string( $field_key ) ) {
				continue;
			}

			if ( str_ends_with( $field_key, self::BLOCKS_VAT_COUNTRY_FIELD_SUFFIX ) || str_ends_with( $field_key, self::BLOCKS_VAT_NUMBER_FIELD_SUFFIX ) ) {
				unset( $admin_fields[ $field_key ] );
				continue;
			}

			// WooCommerce otherwise treats an absent checkbox value as false and prints "No".
			if ( $hide_mismatch_field && str_ends_with( $field_key, self::BLOCKS_MISMATCH_FIELD_SUFFIX ) ) {
				unset( $admin_fields[ $field_key ] );
			}
		}

		return $admin_fields;
	}

	/**
	 * Place Checkout Block VAT fields in the billing address editor.
	 *
	 * @param	array	$admin_fields	Fields prepared by WooCommerce for the order screen.
	 * @param	mixed	$order	WooCommerce order or false.
	 * @param	string	$context	Order screen context.
	 * @return	array	Filtered billing fields.
	 * @since	1.0.0
	 */
	public function filter_admin_billing_fields( array $admin_fields, mixed $order = null, string $context = 'edit' ): array {
		// Reuse checkout field definitions so the admin labels and country options stay aligned.
		$checkout_fields = $this->fields->get_fields()['checkout'] ?? [];
		$vat_country = is_array( $checkout_fields ) && isset( $checkout_fields['vat_country'] ) && is_array( $checkout_fields['vat_country'] ) ? $checkout_fields['vat_country'] : [];
		$vat_number = is_array( $checkout_fields ) && isset( $checkout_fields['vat_number'] ) && is_array( $checkout_fields['vat_number'] ) ? $checkout_fields['vat_number'] : [];
		$country_options = isset( $vat_country['options'] ) && is_array( $vat_country['options'] ) ? $vat_country['options'] : [];
		$country_meta_key = '_wc_other/' . self::BLOCKS_VAT_COUNTRY_FIELD_SUFFIX;
		$number_meta_key = '_wc_other/' . self::BLOCKS_VAT_NUMBER_FIELD_SUFFIX;

		// Read the existing order-only metadata so billing edits do not change its storage contract.
		$country_value = $order instanceof \WC_Order ? $order->get_meta( $country_meta_key, true ) : '';
		$number_value = $order instanceof \WC_Order ? $order->get_meta( $number_meta_key, true ) : '';
		$country_value = is_scalar( $country_value ) ? (string) $country_value : '';
		$number_value = is_scalar( $number_value ) ? (string) $number_value : '';

		// Keep both fields editable while avoiding a duplicate country line in the read-only billing summary.
		$admin_fields[ $country_meta_key ] = [
			'id' => $country_meta_key,
			'label' => isset( $vat_country['label'] ) && is_string( $vat_country['label'] ) ? $vat_country['label'] : __( 'VAT country', 'lessthanweb-vat-id-checker' ),
			'show' => false,
			'type' => 'select',
			'options' => $country_options,
			'value' => $country_value,
		];

		$admin_fields[ $number_meta_key ] = [
			'id' => $number_meta_key,
			'label' => isset( $vat_number['label'] ) && is_string( $vat_number['label'] ) ? $vat_number['label'] : __( 'VAT ID', 'lessthanweb-vat-id-checker' ),
			'show' => false,
			'type' => 'text',
			'value' => $number_value,
		];

		return $admin_fields;
	}

	/**
	 * Register the audit panel on the classic order editor.
	 *
	 * @param	string	$post_type	Current post type.
	 * @param	mixed	$post	Current post or order object.
	 * @return	void
	 * @since	1.0.0
	 */
	public function register_classic_meta_box( string $post_type = '', mixed $post = null ): void {
		// Keep this panel off unrelated WordPress edit screens.
		if ( $post_type !== 'shop_order' ) {
			return;
		}

		add_meta_box(
			'lessthanweb-vat-id-checker-order-audit',
			__( 'VAT ID verification', 'lessthanweb-vat-id-checker' ),
			[ $this, 'render_meta_box' ],
			'shop_order',
			'side',
			'core'
		);
	}

	/**
	 * Register the audit panel on the HPOS order editor.
	 *
	 * @param	mixed	$post_type	Current screen post type or order object.
	 * @param	mixed	$post	Current post or order object.
	 * @return	void
	 * @since	1.0.0
	 */
	public function register_hpos_meta_box( mixed $post_type = null, mixed $post = null ): void {
		// HPOS uses a WooCommerce screen ID rather than the classic post type.
		add_meta_box(
			'lessthanweb-vat-id-checker-order-audit',
			__( 'VAT ID verification', 'lessthanweb-vat-id-checker' ),
			[ $this, 'render_meta_box' ],
			self::HPOS_SCREEN_ID,
			'side',
			'core'
		);
	}

	/**
	 * Display the saved VAT number below the order billing address.
	 *
	 * @param	\WC_Order	$order	WooCommerce order.
	 * @return	void
	 * @since	1.0.0
	 */
	public function render_billing_vat_number( \WC_Order $order ): void {
		// Require order-edit access before revealing customer VAT data.
		if ( ! current_user_can( 'edit_shop_order', $order->get_id() ) ) {
			return;
		}

		// Prefer editable Checkout Block values when the order has those metadata keys.
		$country_meta_key = '_wc_other/' . self::BLOCKS_VAT_COUNTRY_FIELD_SUFFIX;
		$number_meta_key = '_wc_other/' . self::BLOCKS_VAT_NUMBER_FIELD_SUFFIX;
		$has_blocks_vat_fields = $this->order_has_meta_key( $order, $country_meta_key ) || $this->order_has_meta_key( $order, $number_meta_key );
		$vat_number = '';

		if ( $has_blocks_vat_fields ) {
			$country = $order->get_meta( $country_meta_key, true );
			$number = $order->get_meta( $number_meta_key, true );
			$vat_number = is_string( $country ) && $country !== '' && is_string( $number ) && $number !== '' ? $country . $number : '';
		} else {
			// Keep legacy and Classic Checkout orders on their existing full-number snapshot.
			$vat_number = $order->get_meta( Vat_ID_Persistence::VAT_NUMBER_META_KEY, true );

			if ( ! is_string( $vat_number ) || $vat_number === '' ) {
				// Attempt to retrieve the latest verification record if the VAT number is not directly available.
				$latest_record = $this->get_latest_record( $order );

				// If there is no latest record, the VAT number remains empty.
				$vat_number = is_array( $latest_record ) ? $latest_record['country_prefix'] . $latest_record['vat_number'] : '';
			}
		}

		if ( $vat_number === '' ) {
			return;
		}

		// Render only the escaped snapshot value stored through WooCommerce CRUD.
		echo '<p><strong>' . esc_html__( 'VAT ID', 'lessthanweb-vat-id-checker' ) . ':</strong> ' . esc_html( $vat_number ) . '</p>';
	}

	/**
	 * Check whether an order contains a metadata key, including an intentionally empty value.
	 *
	 * @param	\WC_Order	$order	WooCommerce order.
	 * @param	string	$meta_key	Metadata key to check.
	 * @return	bool	Whether the key exists on the order.
	 * @since	1.0.0
	 */
	private function order_has_meta_key( \WC_Order $order, string $meta_key ): bool {
		// Inspect CRUD metadata so empty values still identify Block-checkout orders.
		foreach ( $order->get_meta_data() as $metadata ) {
			$metadata_key = null;

			if ( is_object( $metadata ) && is_callable( [ $metadata, 'get_data' ] ) ) {
				$metadata_data = $metadata->get_data();
				$metadata_key = is_array( $metadata_data ) && isset( $metadata_data['key'] ) ? $metadata_data['key'] : null;
			} elseif ( is_object( $metadata ) && isset( $metadata->key ) ) {
				$metadata_key = $metadata->key;
			}

			if ( $metadata_key === $meta_key ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Render the latest audit record, prior attempts, and recheck button.
	 *
	 * @param	mixed	$post	Order context supplied by the editor.
	 * @param	array	$box	Meta box configuration.
	 * @return	void
	 * @since	1.0.0
	 */
	public function render_meta_box( mixed $post, array $box = [] ): void {
		// Resolve the WooCommerce order without relying on its underlying storage.
		$order = $this->get_order( $post );

		if ( ! $order || ! current_user_can( 'edit_shop_order', $order->get_id() ) ) {
			return;
		}

		$history = $this->get_history( $order );

		if ( $history === [] ) {
			echo '<p>' . esc_html__( 'This order has no VAT ID verification history.', 'lessthanweb-vat-id-checker' ) . '</p>';

			return;
		}

		// Put the newest attempt first so an old result cannot appear current.
		$latest_record = $history[ count( $history ) - 1 ];

		echo '<h3>' . esc_html__( 'Latest verification', 'lessthanweb-vat-id-checker' ) . '</h3>';

		$this->render_record_details( $latest_record );

		if ( count( $history ) > 1 ) {
			// Keep older results out of the way until the user asks to inspect them.
			echo '<details class="lessthanweb-vat-id-checker-previous-attempts"><summary><strong>' . esc_html__( 'Previous attempts', 'lessthanweb-vat-id-checker' ) . '</strong></summary>';
			
			echo '<ol>';

			foreach ( array_reverse( array_slice( $history, 0, -1 ) ) as $record ) {
				echo '<li>';
				$this->render_record_details( $record );
				echo '</li>';
			}

			echo '</ol></details>';
		}

		$this->render_recheck_button( $order, $latest_record );
	}

	/**
	 * Recheck an order through AJAX after validating the nonce and capability.
	 *
	 * @return	void
	 * @since	1.0.0
	 */
	public function ajax_recheck_order(): void {
		// Resolve the target order before validating its order-specific AJAX nonce.
		$order_id = isset( $_POST['order_id'] ) && is_scalar( $_POST['order_id'] ) ? absint( wp_unslash( $_POST['order_id'] ) ) : 0;

		if ( $order_id <= 0 ) {
			wp_send_json_error(
				[ 'message' => __( 'A valid order is required for a VAT ID recheck.', 'lessthanweb-vat-id-checker' ) ],
				400
			);

			return;
		}

		// Reject requests that do not carry the nonce rendered for this order.
		if ( ! check_ajax_referer( self::RECHECK_NONCE_ACTION . '_' . $order_id, 'nonce', false ) ) {
			wp_send_json_error(
				[ 'message' => __( 'The security check failed. Refresh the page and try again.', 'lessthanweb-vat-id-checker' ) ],
				403
			);

			return;
		}

		$order = wc_get_order( $order_id );

		if ( ! $order instanceof \WC_Order ) {
			wp_send_json_error(
				[ 'message' => __( 'The order could not be found.', 'lessthanweb-vat-id-checker' ) ],
				404
			);

			return;
		}

		// Match the capability WordPress uses to authorize edits to this order.
		if ( ! current_user_can( 'edit_shop_order', $order_id ) ) {
			wp_send_json_error(
				[ 'message' => __( 'You do not have permission to recheck this order.', 'lessthanweb-vat-id-checker' ) ],
				403
			);

			return;
		}

		$latest_record = $this->get_latest_record( $order );

		if ( ! is_array( $latest_record ) || ! $this->is_supported_record( $latest_record ) ) {
			wp_send_json_error(
				[ 'message' => __( 'The VAT ID could not be rechecked or its result could not be saved.', 'lessthanweb-vat-id-checker' ) ],
				400
			);

			return;
		}

		$status = $this->perform_recheck( $order, $latest_record );

		if ( $status === 'failed' ) {
			wp_send_json_error(
				[ 'message' => __( 'The VAT ID could not be rechecked or its result could not be saved.', 'lessthanweb-vat-id-checker' ) ],
				500
			);

			return;
		}

		// Return a human-readable outcome so the order page can update without reloading.
		$message = match ( $status ) {
			'valid' => __( 'VIES confirmed that this VAT ID is valid. The result was added to the order history.', 'lessthanweb-vat-id-checker' ),
			'invalid' => __( 'VIES confirmed that this VAT ID is invalid. The result was added to the order history.', 'lessthanweb-vat-id-checker' ),
			default => __( 'VIES could not verify this VAT ID. The result was added to the order history.', 'lessthanweb-vat-id-checker' ),
		};

		wp_send_json_success( [
			'status' => $status,
			'message' => $message,
		] );
	}

	/**
	 * Render safe details for one stored verification attempt.
	 *
	 * @param	array	$record	Validated order history record.
	 * @return	void
	 * @since	1.0.0
	 */
	private function render_record_details( array $record ): void {
		// Keep customer and audit values escaped while displaying the latest evidence together.

		// Display the VAT number and status first.
		$this->render_detail( __( 'VAT ID', 'lessthanweb-vat-id-checker' ), $record['country_prefix'] . $record['vat_number'] );
		$this->render_detail( __( 'Status', 'lessthanweb-vat-id-checker' ), $this->get_status_label( $record['status'] ) );

		// Display the reason for the status if available.
		if ( isset( $record['reason'] ) && is_string( $record['reason'] ) && $record['reason'] !== '' ) {
			$this->render_detail( __( 'Details', 'lessthanweb-vat-id-checker' ), $this->logger->get_message( $record['reason'] ) );
		}

		// Display the timestamp of when the check was performed.
		$this->render_detail( __( 'Checked', 'lessthanweb-vat-id-checker' ), $this->format_timestamp( $record['checked_at'] ) );
		$this->render_detail( __( 'Billing country', 'lessthanweb-vat-id-checker' ), $record['billing_country'] !== '' ? $record['billing_country'] : __( 'Unknown', 'lessthanweb-vat-id-checker' ) );

		// Display whether the mismatch was acknowledged by the customer.
		if ( isset( $record['mismatch_acknowledged'] ) && $record['mismatch_acknowledged'] === true ) {
			$this->render_detail( __( 'Authorization confirmed', 'lessthanweb-vat-id-checker' ), __( 'Yes', 'lessthanweb-vat-id-checker' ) );
		}

		$this->render_detail( __( 'Customer IP address', 'lessthanweb-vat-id-checker' ), isset( $record['customer_ip'] ) && is_string( $record['customer_ip'] ) && $record['customer_ip'] !== '' ? $record['customer_ip'] : __( 'Unknown', 'lessthanweb-vat-id-checker' ) );
		$this->render_detail( __( 'IP country', 'lessthanweb-vat-id-checker' ), isset( $record['ip_country'] ) && is_string( $record['ip_country'] ) && $record['ip_country'] !== '' ? $record['ip_country'] : __( 'Unknown', 'lessthanweb-vat-id-checker' ) );

		// Expose only the country context needed by extensions, never the VAT ID or IP address.
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- Hook name is a prefixed class constant.
		do_action( Hooks::ACTION_ORDER_VERIFICATION_DETAILS_AFTER_IP_COUNTRY, [
			'country_prefix' => $record['country_prefix'],
			'billing_country' => $record['billing_country'],
			'ip_country' => isset( $record['ip_country'] ) && is_string( $record['ip_country'] ) ? $record['ip_country'] : '',
			'checked_at' => $record['checked_at'],
		] );
	}

	/**
	 * Render one escaped order detail row.
	 *
	 * @param	string	$label	Field label.
	 * @param	string	$value	Field value.
	 * @return	void
	 * @since	1.0.0
	 */
	private function render_detail( string $label, string $value ): void {
		// Keep each escaped value below its emphasized label within one paragraph.
		echo '<p class="lessthanweb-vat-id-checker-order-detail"><strong>' . esc_html( $label ) . '</strong><br><span>' . esc_html( $value ) . '</span></p>';
	}

	/**
	 * Render the nonce-protected AJAX recheck button for the latest saved VAT ID.
	 *
	 * @param	\WC_Order	$order	WooCommerce order.
	 * @param	array	$record	Latest validated order history record.
	 * @return	void
	 * @since	1.0.0
	 */
	private function render_recheck_button( \WC_Order $order, array $record ): void {
		// Do not offer a remote request for a malformed or unsupported stored value.
		if ( ! $this->is_supported_record( $record ) ) {
			return;
		}

		// Attach the order-specific nonce and action to a button handled asynchronously.
		$order_id = $order->get_id();

		echo '<div class="lessthanweb-vat-id-checker-recheck">';
			echo '<button type="button" class="button button-secondary lessthanweb-vat-id-checker-recheck-button" data-action="' . esc_attr( self::RECHECK_ACTION ) . '" data-ajax-url="' . esc_url( admin_url( 'admin-ajax.php' ) ) . '" data-order-id="' . esc_attr( (string) $order_id ) . '" data-nonce="' . esc_attr( wp_create_nonce( self::RECHECK_NONCE_ACTION . '_' . $order_id ) ) . '" data-error-message="' . esc_attr__( 'The recheck request failed. Please try again.', 'lessthanweb-vat-id-checker' ) . '">' . esc_html__( 'Check again with VIES', 'lessthanweb-vat-id-checker' ) . '</button>';
			echo '<span class="spinner" aria-hidden="true"></span>';
			echo '<p class="notice lessthanweb-vat-id-checker-recheck-message" role="status" aria-live="polite" hidden></p>';
		echo '</div>';
	}

	/**
	 * Return the order's well-formed history records.
	 *
	 * @param	\WC_Order	$order	WooCommerce order.
	 * @return	array	Order verification records.
	 * @since	1.0.0
	 */
	private function get_history( \WC_Order $order ): array {
		// Ignore malformed metadata rows rather than exposing notices or arbitrary values.
		$history = $order->get_meta( Vat_ID_Persistence::ORDER_META_KEY, true );

		if ( ! is_array( $history ) ) {
			return [];
		}

		$valid_history = [];

		foreach ( $history as $record ) {
			if ( is_array( $record ) && $this->has_required_record_fields( $record ) ) {
				$valid_history[] = $record;
			}
		}

		return $valid_history;
	}

	/**
	 * Return the latest well-formed record from an order.
	 *
	 * @param	\WC_Order	$order	WooCommerce order.
	 * @return	array|null	Latest record or null when no valid record exists.
	 * @since	1.0.0
	 */
	private function get_latest_record( \WC_Order $order ): ?array {
		// Keep the newest valid attempt as the sole source for the manual recheck.
		$history = $this->get_history( $order );

		return $history === [] ? null : $history[ count( $history ) - 1 ];
	}

	/**
	 * Check whether any saved order attempt records explicit authorization.
	 *
	 * @param	\WC_Order	$order	WooCommerce order.
	 * @return	bool	Whether the customer confirmed authorization.
	 * @since	1.0.0
	 */
	private function has_confirmed_mismatch( \WC_Order $order ): bool {
		// The confirmation belongs to checkout and remains valid across later rechecks.
		foreach ( $this->get_history( $order ) as $record ) {
			if ( isset( $record['mismatch_acknowledged'] ) && $record['mismatch_acknowledged'] === true ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Run and persist one manual VIES check without recalculating the order.
	 *
	 * @param	\WC_Order	$order	WooCommerce order.
	 * @param	array	$record	Latest validated order history record.
	 * @return	string	Saved result status or failed.
	 * @since	1.0.0
	 */
	private function perform_recheck( \WC_Order $order, array $record ): string {
		// Make one bounded remote request and preserve all earlier audit attempts.
		if ( ! $this->is_supported_record( $record ) ) {
			return 'failed';
		}

		$result = $this->vies_client->check_vat( $record['country_prefix'], $record['vat_number'] );
		$saved = $this->persistence->record_order_verification(
			$order,
			$record['country_prefix'],
			$record['vat_number'],
			$order->get_billing_country(),
			$result,
			[
				'mismatch_acknowledged' => isset( $record['mismatch_acknowledged'] ) && $record['mismatch_acknowledged'] === true,
			]
		);

		return $saved ? $result->status->value : 'failed';
	}

	/**
	 * Verify that a stored record has the minimum displayable fields.
	 *
	 * @param	array	$record	Stored history row.
	 * @return	bool	Whether the row has valid required values.
	 * @since	1.0.0
	 */
	private function has_required_record_fields( array $record ): bool {
		// Require the order snapshot's identity and timestamp before display.
		foreach ( [ 'country_prefix', 'vat_number', 'status', 'checked_at', 'billing_country' ] as $key ) {
			if ( ! isset( $record[ $key ] ) || ! is_string( $record[ $key ] ) ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Validate the latest stored VAT ID against supported country and value shapes.
	 *
	 * @param	array	$record	Order verification row.
	 * @return	bool	Whether the record can be submitted to VIES.
	 * @since	1.0.0
	 */
	private function is_supported_record( array $record ): bool {
		// Reuse the shared country list and the VIES client's accepted number shape.
		if ( ! $this->has_required_record_fields( $record ) || preg_match( '/\A[A-Za-z]{2}\z/', $record['country_prefix'] ) !== 1 || preg_match( '/\A[A-Z0-9+*.]{2,12}\z/', $record['vat_number'] ) !== 1 ) {
			return false;
		}

		$checkout_fields = $this->fields->get_fields()['checkout'] ?? [];
		$country_field = is_array( $checkout_fields ) && isset( $checkout_fields['vat_country'] ) && is_array( $checkout_fields['vat_country'] ) ? $checkout_fields['vat_country'] : [];
		$options = isset( $country_field['options'] ) && is_array( $country_field['options'] ) ? $country_field['options'] : [];

		foreach ( $options as $country_code => $label ) {
			if ( is_string( $country_code ) && strtoupper( $country_code ) === strtoupper( $record['country_prefix'] ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Resolve an order from either editor's callback context.
	 *
	 * @param	mixed	$order_context	Order, post, or order ID.
	 * @return	\WC_Order|null	WooCommerce order when found.
	 * @since	1.0.0
	 */
	private function get_order( mixed $order_context ): ?\WC_Order {
		// Prefer a supplied WooCommerce object and otherwise resolve its numeric ID.
		if ( $order_context instanceof \WC_Order ) {
			return $order_context;
		}

		$order_id = is_object( $order_context ) && isset( $order_context->ID ) ? absint( $order_context->ID ) : ( is_scalar( $order_context ) ? absint( $order_context ) : 0 );

		if ( $order_id <= 0 ) {
			return null;
		}

		$order = wc_get_order( $order_id );

		return $order instanceof \WC_Order ? $order : null;
	}

	/**
	 * Format a stored UTC timestamp in the site's configured timezone.
	 *
	 * @param	string	$timestamp	UTC timestamp.
	 * @return	string	Site-local date and time or an unknown label.
	 * @since	1.0.0
	 */
	private function format_timestamp( string $timestamp ): string {
		// Use WordPress's configured date formats and timezone for order staff.
		$unix_timestamp = strtotime( $timestamp );

		if ( $unix_timestamp === false ) {
			return __( 'Unknown', 'lessthanweb-vat-id-checker' );
		}

		return wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $unix_timestamp );
	}

	/**
	 * Return a translated label for a known stored verification state.
	 *
	 * @param	string	$status	Verification status.
	 * @return	string	Translated status label.
	 * @since	1.0.0
	 */
	private function get_status_label( string $status ): string {
		// Keep unknown legacy values from being mistaken for a definitive result.
		return match ( $status ) {
			Verification_Status::VALID->value => __( 'Valid', 'lessthanweb-vat-id-checker' ),
			Verification_Status::INVALID->value => __( 'Invalid', 'lessthanweb-vat-id-checker' ),
			Verification_Status::UNVERIFIED->value => __( 'Unverified', 'lessthanweb-vat-id-checker' ),
			default => __( 'Unknown', 'lessthanweb-vat-id-checker' ),
		};
	}

}
