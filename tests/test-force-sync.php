<?php
/**
 * Force-sync outcome decision — the pure logic behind the "confirm the Sales
 * Order didn't actually land before recording a failure" fix (OQ-16 secondary).
 *
 * Only ES_Order_Actions::decide_force_sync_outcome() is exercised here; it is
 * pure (i18n + sprintf), so no WP/ERP mocking is needed. The surrounding
 * run_force_sync_job() wiring (client GET, order note, meta) is WP-backed and
 * out of scope for this repo-local harness.
 */

// Minimal i18n stub — the loaded pure classes don't use __(), so defining it
// here is harmless and lets us require the WP-backed class for its pure method.
if ( ! function_exists( '__' ) ) {
	function __( $text, $domain = 'default' ) { return $text; }
}

require_once dirname( __DIR__ ) . '/includes/class-es-order-actions.php';

es_test( 'force-sync: clean success reports ok', function () {
	$out = ES_Order_Actions::decide_force_sync_outcome( false, false, true, 'WEB1-030370', '' );
	es_eq( true, $out['ok'], 'ok is true on a non-error result' );
	es_contains( $out['message'], 'completed for WEB1-030370', 'names the SO in the success note' );
	es_not_contains( $out['message'], 'confirmed present', 'plain success is not the confirmation variant' );
} );

es_test( 'force-sync: errored request but SO present → indeterminate "verify" (the fix)', function () {
	$out = ES_Order_Actions::decide_force_sync_outcome( true, false, true, 'WEB1-030370', 'ERPNext HTTP 404: DoesNotExistError' );
	// Existence does NOT prove this update landed, so it is indeterminate, not success.
	es_eq( null, $out['ok'], 'a failed POST with an existing SO is indeterminate (null), not a claimed success' );
	es_contains( $out['message'], 'verify', 'asks the operator to verify the SO is up to date' );
	es_contains( $out['message'], 'matching Sales Order exists', 'states the SO is present' );
	es_not_contains( $out['message'], 'failed', 'not phrased as an outright failure' );
} );

es_test( 'force-sync: timeout, SO not (yet) present → sent/indeterminate', function () {
	$out = ES_Order_Actions::decide_force_sync_outcome( true, true, false, 'WEB1-030370', 'Operation timed out after 25000 ms' );
	es_eq( null, $out['ok'], 'timeout without a confirmed SO stays indeterminate (null)' );
	es_contains( $out['message'], 'timed out', 'keeps the "sent — verify" wording' );
} );

es_test( 'force-sync: hard error, SO absent → failure note kept', function () {
	$out = ES_Order_Actions::decide_force_sync_outcome( true, false, false, 'WEB1-030370', 'ERPNext HTTP 500: ServerError' );
	es_eq( false, $out['ok'], 'a genuine error with no SO is a real failure' );
	es_contains( $out['message'], 'sync failed for WEB1-030370', 'names the SO in the failure note' );
	es_contains( $out['message'], 'ServerError', 'surfaces the underlying error' );
} );

// ── v1.15.3: find the Sales Order by woocommerce_id + WooCommerce Server ──────
// Fusion stopped zero-padding SO names around 2026-09-01 (WEB1-030735 → WEB1-31374),
// so the old name-guess (`WEB1-` + 6-digit pad) 404'd on every order after that.

es_test( 'server name: blank override falls back to the home URL host', function () {
	es_eq( 'www.cactuscraft.co.za', ES_Order_Actions::normalise_server_name( '', 'https://www.cactuscraft.co.za' ), 'home URL host' );
	es_eq( 'wholesale.cactuscraft.co.za', ES_Order_Actions::normalise_server_name( '  ', 'https://wholesale.cactuscraft.co.za/' ), 'whitespace override is blank' );
} );

es_test( 'server name: override wins and is reduced to a bare lowercase host', function () {
	es_eq( 'www.cactuscraft.co.za', ES_Order_Actions::normalise_server_name( 'WWW.CactusCraft.co.za', 'https://staging.cactuscraft.co.za' ), 'bare domain override' );
	es_eq( 'www.cactuscraft.co.za', ES_Order_Actions::normalise_server_name( 'https://www.cactuscraft.co.za/shop/', '' ), 'URL override' );
	es_eq( '', ES_Order_Actions::normalise_server_name( '', '' ), 'nothing to read → empty' );
} );

es_test( 'SO query: scoped to the server, ids as strings, cancelled excluded, newest first', function () {
	$q       = ES_Order_Actions::sales_order_query( array( 31374, '2448' ), 'www.cactuscraft.co.za' );
	$filters = json_decode( $q['filters'], true );
	es_eq( array( 'woocommerce_server', '=', 'www.cactuscraft.co.za' ), $filters[0], 'server filter (retail/wholesale ids can overlap)' );
	es_eq( array( 'woocommerce_id', 'in', array( '31374', '2448' ) ), $filters[1], 'woocommerce_id filter, string ids' );
	es_eq( array( 'docstatus', '!=', 2 ), $filters[2], 'cancelled SOs excluded' );
	es_eq( 'creation desc', $q['order_by'], 'explicit order_by (v16-safe)' );
	es_not_contains( $q['filters'], '"name"', 'never matches on a guessed SO name' );
} );

es_test( 'SO index: first (newest) row per order id wins; junk rows skipped', function () {
	$by_id = ES_Order_Actions::index_sales_orders( array(
		array( 'name' => 'WEB1-30976-1', 'woocommerce_id' => '30976' ),
		array( 'name' => 'WEB1-30976', 'woocommerce_id' => '30976' ),
		array( 'name' => 'WEB1-31374', 'woocommerce_id' => '31374' ),
		array( 'name' => 'no-id' ),
		'junk',
	) );
	es_eq( 'WEB1-30976-1', $by_id[30976]['name'], 'amendment (newest) wins' );
	es_eq( 'WEB1-31374', $by_id[31374]['name'], 'unpadded name kept as ERPNext has it' );
	es_eq( 2, count( $by_id ), 'rows without an id are dropped' );
} );

es_test( 'sync response: SO name read from Fusion\'s [Sales Order, WooCommerce Order] reply', function () {
	$body = array( 'message' => array(
		array( 'doctype' => 'Sales Order', 'name' => 'WEB1-31374' ),
		array( 'doctype' => 'WooCommerce Order', 'name' => 'www.cactuscraft.co.za~31374' ),
	) );
	es_eq( 'WEB1-31374', ES_Order_Actions::so_name_from_sync_response( $body ), 'SO doc name' );
	es_eq( 'WEB1-1', ES_Order_Actions::so_name_from_sync_response( array( 'message' => array( 'doctype' => 'Sales Order', 'name' => 'WEB1-1' ) ) ), 'single doc' );
	es_eq( '', ES_Order_Actions::so_name_from_sync_response( array( 'message' => array( array( 'doctype' => 'WooCommerce Order', 'name' => 'x~1' ) ) ) ), 'no SO doc → empty' );
	es_eq( '', ES_Order_Actions::so_name_from_sync_response( array( 'message' => 'ok' ) ), 'string message → empty' );
	es_eq( '', ES_Order_Actions::so_name_from_sync_response( null ), 'null → empty' );
} );

es_test( 'force-sync: unknown SO name falls back to an order label in the note', function () {
	$out = ES_Order_Actions::decide_force_sync_outcome( true, false, false, 'order #31374', 'ERPNext HTTP 417: ValidationError' );
	es_contains( $out['message'], 'sync failed for order #31374', 'names the order when the SO is unknown' );
} );
