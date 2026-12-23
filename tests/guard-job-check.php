<?php
/**
 * Runs the real ES_Order_Actions::run_force_sync_job() against stubbed WordPress
 * functions, in its own process (tests/test-guard-job.php starts it), because
 * the stubs must not leak into the pure tests. Prints one JSON object.
 * Usage: php guard-job-check.php <origin> <sync: on|off|down> <erp post: ok|slow>
 */

error_reporting( E_ALL );
define( 'ABSPATH', __DIR__ . '/' );
list( , $origin, $sync, $post ) = $argv;

class WP_Error {
	private string $m;
	public function __construct( $c = '', $m = '' ) { $this->m = (string) $m; }
	public function get_error_message() { return $this->m; }
}
class WC_Order {
	public array $meta  = array();
	public array $notes = array();
	public function get_status() { return 'processing'; }
	public function get_date_paid() { return new DateTime(); }
	public function get_meta( $k ) { return $this->meta[ $k ] ?? ''; }
	public function update_meta_data( $k, $v ) { $this->meta[ $k ] = $v; }
	public function save_meta_data() {}
	public function save() {}
	public function add_order_note( $n ) { $this->notes[] = $n; }
}
$GLOBALS['order'] = new WC_Order();
$GLOBALS['order']->meta['_es_osg_tries']    = 1;
$GLOBALS['order']->meta['_es_osg_state']    = 'retrying';
$GLOBALS['order']->meta['_es_osg_last_why'] = 'queued (try 1 of 3)';
$GLOBALS['http'] = array();
$GLOBALS['wpdb'] = new class() {
	public $options = 'wp_options';
	public function prepare( $q, ...$a ) { return $q; }
	public function get_results( $q ) {
		return array( (object) array( 'option_value' => array( 'erp_url' => 'https://erp.test', 'erp_api_key' => 'k', 'erp_api_secret' => 's', 'order_guard_enabled' => 'yes' ) ) );
	}
};
function maybe_unserialize( $v ) { return $v; }
function is_wp_error( $v ) { return $v instanceof WP_Error; }
function __( $t, $d = '' ) { return $t; }
function get_option( $k, $d = false ) { return 'es_fulfillment_mode' === $k ? 'active' : $d; }
function home_url() { return 'https://www.shop.test'; }
function apply_filters( $h, $v ) { return $v; }
function delete_transient( $k ) {}
function wc_get_order( $id ) { return $GLOBALS['order']; }
function wc_get_logger() { return new class() { public function error( $m, $c = array() ) {} }; }
function wp_remote_retrieve_response_code( $r ) { return 200; }
function wp_remote_retrieve_body( $r ) { return $r['body']; }
function wp_remote_get( $u, $a ) {
	$GLOBALS['http'][] = array( 'GET', $a['timeout'] );
	if ( 'down' === $GLOBALS['sync'] ) { return new WP_Error( 'http', 'cURL error 28: timed out' ); }
	return array( 'body' => json_encode( array( 'data' => array( 'enable_sync' => 'on' === $GLOBALS['sync'] ? 1 : 0 ) ) ) );
}
function wp_remote_post( $u, $a ) {
	$GLOBALS['http'][] = array( 'POST', $a['timeout'] );
	return 'slow' === $GLOBALS['post'] ? new WP_Error( 'http', 'cURL error 28: timed out' ) : array( 'body' => '{"message":[]}' );
}

require dirname( __DIR__ ) . '/includes/class-es-erpnext-client.php';
require dirname( __DIR__ ) . '/includes/class-es-order-actions.php';
'guard' === $origin ? ES_Order_Actions::run_force_sync_job( 5000, 'guard' ) : ES_Order_Actions::run_force_sync_job( 5000 );
echo json_encode( array( 'http' => $GLOBALS['http'], 'meta' => $GLOBALS['order']->meta, 'notes' => $GLOBALS['order']->notes ) );
