<?php
/**
 * WordPress / ERPNext wiring for the order sync guard (v1.16.0).
 * The logic lives in class-es-order-sync-guard.php; this file only adapts it.
 *
 * @package ERPNext_Shipping
 */

defined( 'ABSPATH' ) || exit;

require_once __DIR__ . '/class-es-order-sync-guard.php';

/** ERPNext through the plugin's own client. Every read returns null on any error. */
class ES_WP_Order_Guard_ERP implements ES_Order_Guard_ERP {

	private ES_ERPNext_Client $client;

	public function __construct( ES_ERPNext_Client $client ) {
		$this->client = $client;
	}

	public function sync_enabled( string $server ): ?bool {
		$body = $this->client->get( '/api/resource/WooCommerce Server/' . rawurlencode( $server ) );
		if ( is_wp_error( $body ) || ! isset( $body['data'] ) || ! is_array( $body['data'] ) || ! array_key_exists( 'enable_sync', $body['data'] ) ) {
			return null;
		}
		return ! empty( $body['data']['enable_sync'] );
	}

	public function sales_orders( string $server, array $order_ids ): ?array {
		$out = array();
		foreach ( array_chunk( array_values( $order_ids ), 100 ) as $chunk ) { // keep each URL short
			$body = $this->client->get( '/api/resource/Sales Order', ES_Order_Actions::sales_order_query( $chunk, $server ) );
			if ( is_wp_error( $body ) || ! isset( $body['data'] ) || ! is_array( $body['data'] ) ) {
				return null;
			}
			foreach ( ES_Order_Actions::index_sales_orders( $body['data'] ) as $wid => $row ) {
				$out[ (int) $wid ] = (string) ( $row['name'] ?? '' );
			}
		}
		return $out;
	}

	public function links_for_woo_ids( string $server, array $woo_ids ): ?array {
		return $this->links( array(
			array( 'woocommerce_server', '=', $server ),
			array( 'woocommerce_id', 'in', array_values( array_map( 'strval', array_map( 'intval', $woo_ids ) ) ) ),
		) );
	}

	public function links_for_items( string $server, array $codes ): ?array {
		return $this->links( array(
			array( 'woocommerce_server', '=', $server ),
			array( 'parent', 'in', array_values( array_map( 'strval', $codes ) ) ),
		) );
	}

	/** Item WooCommerce Server rows (Fusion's item link child table). */
	private function links( array $filters ): ?array {
		$body = $this->client->get( '/api/method/frappe.client.get_list', array(
			'doctype'           => 'Item WooCommerce Server',
			'parent'            => 'Item',
			'fields'            => array( 'parent', 'woocommerce_id', 'enabled' ),
			'filters'           => $filters,
			'order_by'          => 'parent asc',
			'limit_page_length' => 0,
		) );
		if ( is_wp_error( $body ) || ! isset( $body['message'] ) || ! is_array( $body['message'] ) ) {
			return null;
		}
		$rows = array();
		foreach ( $body['message'] as $r ) {
			if ( is_array( $r ) ) {
				$rows[] = array(
					'item'    => (string) ( $r['parent'] ?? '' ),
					'woo_id'  => (int) ( $r['woocommerce_id'] ?? 0 ),
					'enabled' => ! empty( $r['enabled'] ),
				);
			}
		}
		return $rows;
	}

	public function items( array $codes ): ?array {
		if ( ! $codes ) {
			return array();
		}
		$body = $this->client->get( '/api/resource/Item', array(
			'fields'            => array( 'name', 'disabled', 'has_variants' ),
			'filters'           => array( array( 'name', 'in', array_values( array_map( 'strval', $codes ) ) ) ),
			'order_by'          => 'name asc',
			'limit_page_length' => 0,
		) );
		if ( is_wp_error( $body ) || ! isset( $body['data'] ) || ! is_array( $body['data'] ) ) {
			return null;
		}
		$out = array();
		foreach ( $body['data'] as $r ) {
			if ( ! is_array( $r ) || ! isset( $r['name'] ) || ! array_key_exists( 'disabled', $r ) || ! array_key_exists( 'has_variants', $r ) ) {
				return null; // Incomplete answer: never relink on a guess.
			}
			$out[ (string) $r['name'] ] = array(
				'disabled'     => ! empty( $r['disabled'] ),
				'has_variants' => ! empty( $r['has_variants'] ),
			);
		}
		return $out;
	}

	/**
	 * Append one link row to the Item. frappe.client.insert with a parent
	 * appends the child and saves the Item (as adding the row in the desk does).
	 */
	public function add_link( string $item, string $server, int $woo_id ): string {
		$body = $this->client->post( '/api/method/frappe.client.insert', array(
			'doc' => wp_json_encode( array(
				'doctype'            => 'Item WooCommerce Server',
				'parenttype'         => 'Item',
				'parent'             => $item,
				'parentfield'        => 'woocommerce_servers',
				'woocommerce_server' => $server,
				'woocommerce_id'     => (string) $woo_id,
				'enabled'            => 1,
			) ),
		) );
		if ( is_wp_error( $body ) ) {
			return $body->get_error_message();
		}
		// Read back: the row must now be there and enabled.
		$check = $this->links_for_items( $server, array( $item ) );
		if ( null === $check ) {
			return 'link written but could not be read back';
		}
		foreach ( $check as $row ) {
			if ( $row['woo_id'] === $woo_id && $row['enabled'] ) {
				return '';
			}
		}
		return 'link not found on read-back';
	}
}

/** WooCommerce orders, notes, options and the run lock. */
class ES_WP_Order_Guard_Shop implements ES_Order_Guard_Shop {

	const LOCK_KEY   = 'es_order_sync_guard_lock';
	const LOCK_LEASE = 600;

	private string $owner = '';

	/** Paid statuses, including this plugin's own fulfilment statuses. */
	public static function paid_statuses(): array {
		$paid = function_exists( 'wc_get_is_paid_statuses' ) ? (array) wc_get_is_paid_statuses() : array( 'processing', 'completed' );
		return array_values( array_unique( array_merge( $paid, array( 'processing', 'completed', 'partially-shipped', 'delivered', 'processing-lp', 'dispatched-pickup', 'ready-pickup', 'pickup' ) ) ) );
	}

	public function candidates( int $from, int $to ): array {
		// By PAYMENT date (an old order paid yesterday counts; an order never paid
		// has no date_paid and is never a candidate). Newest first, so a backlog
		// can't hide recent orders.
		$found = wc_get_orders( array(
			'status'    => self::paid_statuses(),
			'date_paid' => $from . '...' . $to,
			'limit'     => -1, // bounded by the 7-day payment window
			'orderby'   => 'ID',
			'order'     => 'DESC',
			'type'      => 'shop_order',
		) );
		$retrying = wc_get_orders( array(
			'meta_key'   => ES_Order_Sync_Guard::META_STATE,
			'meta_value' => 'retrying',
			'limit'      => 100,
			'type'       => 'shop_order',
		) );

		$out = array();
		foreach ( array_merge( (array) $found, (array) $retrying ) as $order ) {
			if ( ! $order instanceof WC_Order || isset( $out[ $order->get_id() ] ) ) {
				continue;
			}
			$state = (string) $order->get_meta( ES_Order_Sync_Guard::META_STATE );
			if ( in_array( $state, array( 'synced', 'gave_up', 'exception', 'stopped' ), true ) ) {
				continue;
			}
			if ( ! self::is_paid( $order ) ) {
				if ( 'retrying' === $state ) {
					// Refunded / cancelled / back to unpaid since the last try: stop for good.
					$order->update_meta_data( ES_Order_Sync_Guard::META_STATE, 'stopped' );
					$order->save_meta_data();
					$order->add_order_note( sprintf( 'Order sync guard: stopped; the order is now "%s", not paid.', $order->get_status() ) );
				}
				continue;
			}
			$paid_at = $order->get_date_paid()->getTimestamp();
			if ( 'retrying' !== $state && ( $paid_at < $from || $paid_at > $to ) ) {
				continue; // Paid less than an hour ago: Fusion gets its chance first.
			}
			$out[ $order->get_id() ] = array( 'lines' => self::lines( $order ) );
		}
		return $out;
	}

	/** Paid status AND a recorded payment date. */
	public static function is_paid( $order ): bool {
		return $order instanceof WC_Order
			&& in_array( $order->get_status(), self::paid_statuses(), true )
			&& null !== $order->get_date_paid();
	}

	private static function lines( WC_Order $order ): array {
		$lines = array();
		foreach ( $order->get_items( 'line_item' ) as $item ) {
			$woo     = (int) ( $item->get_variation_id() ?: $item->get_product_id() );
			$product = $woo ? wc_get_product( $woo ) : null;
			$lines[] = array(
				'woo_id' => $product ? $woo : 0,
				// 'edit' = the product's OWN SKU; in 'view' a variation with a blank
				// SKU inherits its parent's, which would match the parent's ERP Item.
				'sku'    => $product ? (string) $product->get_sku( 'edit' ) : '',
				'name'   => (string) $item->get_name(),
			);
		}
		return $lines;
	}

	public function get( int $order_id, string $key ) {
		$order = wc_get_order( $order_id );
		return $order ? $order->get_meta( $key ) : '';
	}

	public function set( int $order_id, string $key, $value ): void {
		$order = wc_get_order( $order_id );
		if ( $order ) {
			$order->update_meta_data( $key, $value );
			$order->save_meta_data();
		}
	}

	public function note( int $order_id, string $text ): void {
		$order = wc_get_order( $order_id );
		if ( $order ) {
			$order->add_order_note( $text );
		}
	}

	public function last_sync_message( int $order_id ): string {
		$m = $this->get( $order_id, '_es_last_force_sync' );
		return is_array( $m ) ? (string) ( $m['message'] ?? '' ) : '';
	}

	public function option( string $key ) {
		return get_option( $key, '' );
	}

	public function set_option( string $key, $value ): void {
		update_option( $key, $value, false );
	}

	public function lock(): bool {
		$this->owner = wp_generate_password( 16, false );
		return ES_Option_Mutex::acquire_or_replace_stale( self::LOCK_KEY, $this->owner, self::LOCK_LEASE );
	}

	public function unlock(): void {
		if ( '' !== $this->owner ) {
			ES_Option_Mutex::release( self::LOCK_KEY, $this->owner );
			$this->owner = '';
		}
	}
}

/** Settings, cron and the run entry point. */
class ES_Order_Sync_Guard_WP {

	/** All ERPNext Shipping instance settings, in the same order every resolver uses. */
	private static function instances(): array {
		global $wpdb;
		$rows = $wpdb->get_results( $wpdb->prepare(
			"SELECT option_value FROM {$wpdb->options} WHERE option_name LIKE %s",
			'woocommerce_erpnext_shipping_%_settings'
		) );
		$out = array();
		foreach ( (array) $rows as $row ) {
			$opts = maybe_unserialize( $row->option_value );
			if ( is_array( $opts ) ) {
				$out[] = $opts;
			}
		}
		return $out;
	}

	/**
	 * On only if some instance has "Order sync guard" ticked AND the fulfilment
	 * module is active (the Force Sync worker only exists in active mode).
	 */
	public static function enabled(): bool {
		return 'active' === get_option( 'es_fulfillment_mode', 'migration' ) && null !== self::guard_instance();
	}

	private static function guard_instance(): ?array {
		foreach ( self::instances() as $opts ) {
			if ( 'yes' === ( $opts['order_guard_enabled'] ?? '' ) ) {
				return $opts;
			}
		}
		return null;
	}

	/**
	 * The guard instance must point at the same ERPNext and WooCommerce Server
	 * the Force Sync job uses (first instance with credentials; first non-blank
	 * server setting). If shipping instances disagree, the guard refuses to run
	 * rather than write links into the wrong place. '' = consistent.
	 */
	public static function config_mismatch(): string {
		$guard = self::guard_instance();
		if ( null === $guard ) {
			return 'guard not enabled';
		}
		$creds = null;
		foreach ( self::instances() as $opts ) {
			if ( ! empty( $opts['erp_url'] ) && ! empty( $opts['erp_api_key'] ) && ! empty( $opts['erp_api_secret'] ) ) {
				$creds = $opts;
				break;
			}
		}
		if ( null === $creds ) {
			return 'no ERPNext credentials';
		}
		if ( rtrim( (string) ( $guard['erp_url'] ?? '' ), '/' ) !== rtrim( (string) $creds['erp_url'], '/' )
			|| (string) ( $guard['erp_api_key'] ?? '' ) !== (string) $creds['erp_api_key'] ) {
			return 'the instance with the guard ticked has different ERPNext settings from the one Force Sync uses';
		}
		$own = ES_Order_Actions::normalise_server_name( (string) ( $guard['erp_woocommerce_server'] ?? '' ), home_url() );
		if ( $own !== ES_Order_Actions::woocommerce_server_name() ) {
			return 'the instance with the guard ticked names a different WooCommerce Server';
		}
		return '';
	}

	/** Keep the 15-minute cron in step with the setting. */
	public static function sync_schedule(): void {
		$next = wp_next_scheduled( ES_Order_Sync_Guard::CRON_HOOK );
		$on   = self::enabled();
		if ( $on && ! $next ) {
			wp_schedule_event( time() + 300, 'es_every_15_min', ES_Order_Sync_Guard::CRON_HOOK );
		} elseif ( ! $on && $next ) {
			wp_clear_scheduled_hook( ES_Order_Sync_Guard::CRON_HOOK );
		}
	}

	public static function run(): array {
		if ( ! self::enabled() || ! class_exists( 'WooCommerce' ) ) {
			return array( 'result' => 'off' );
		}
		require_once __DIR__ . '/class-es-erpnext-client.php';
		require_once __DIR__ . '/class-es-order-actions.php';
		require_once __DIR__ . '/class-es-option-mutex.php';

		if ( function_exists( 'set_time_limit' ) ) {
			@set_time_limit( 120 );
		}
		$mismatch = self::config_mismatch();
		if ( '' !== $mismatch ) {
			if ( function_exists( 'wc_get_logger' ) ) {
				wc_get_logger()->warning( 'Order sync guard not run: ' . $mismatch . '.', array( 'source' => 'erpnext-shipping' ) );
			}
			return array( 'result' => 'config_mismatch', 'why' => $mismatch );
		}
		$client = ES_ERPNext_Client::from_settings( 8 );
		if ( ! $client ) {
			return array( 'result' => 'no_erp' );
		}

		$guard_opts = self::guard_instance();
		$to         = trim( (string) ( $guard_opts['order_guard_alert_email'] ?? '' ) );
		if ( '' === $to ) {
			$to = (string) get_option( 'admin_email' );
		}

		$guard = new ES_Order_Sync_Guard(
			new ES_WP_Order_Guard_ERP( $client ),
			new ES_WP_Order_Guard_Shop(),
			ES_Order_Actions::woocommerce_server_name(),
			array( 'ES_Order_Actions', 'queue_force_sync' ),
			'wp_mail',
			'time',
			$to,
			home_url()
		);
		$out = $guard->run();
		if ( function_exists( 'wc_get_logger' ) && ! in_array( $out['result'], array( 'nothing_to_check', 'all_in_erp' ), true ) ) {
			wc_get_logger()->info( 'Order sync guard: ' . wp_json_encode( $out ), array( 'source' => 'erpnext-shipping' ) );
		}
		return $out;
	}
}
