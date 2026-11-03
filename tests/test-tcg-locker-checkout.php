<?php
/** Runtime-light tests for the cart/checkout locker-rate session transition. */

defined( 'ABSPATH' ) || exit;

if ( ! function_exists( '__' ) ) {
	function __( $text, $domain = 'default' ) { return $text; }
}

if ( ! function_exists( 'WC' ) ) {
	function WC() {
		return $GLOBALS['es_checkout_fake_wc'];
	}
}

class ES_Checkout_Fake_Session {
	public $data = array();
	public $unset_keys = array();

	public function get( $key, $default = null ) {
		return array_key_exists( $key, $this->data ) ? $this->data[ $key ] : $default;
	}

	public function set( $key, $value ) {
		$this->data[ $key ] = $value;
	}

	public function __unset( $key ) {
		$this->unset_keys[] = $key;
		unset( $this->data[ $key ] );
	}
}

class ES_Checkout_Fake_Shipping {
	public $packages = array();

	public function get_packages() {
		return $this->packages;
	}
}

class ES_Checkout_Fake_Cart {
	public $calculate_calls = 0;
	public $show_shipping   = true;
	private $shipping;

	public function __construct( $shipping ) {
		$this->shipping = $shipping;
	}

	public function show_shipping() {
		return $this->show_shipping;
	}

	public function calculate_shipping() {
		$this->calculate_calls++;
		$this->shipping->packages = array(
			array(
				'rates' => array(
					'erpnext_shipping:49' => new stdClass(),
					'erpnext_shipping_locker' => new stdClass(),
				),
			),
		);
	}
}

class ES_Checkout_Fake_Customer {
	public $postcode = '';
	public $city     = '';

	public function get_shipping_postcode() {
		return $this->postcode;
	}

	public function get_shipping_city() {
		return $this->city;
	}
}

class ES_Checkout_Fake_WC {
	public $session;
	public $cart;
	public $customer;
	private $shipping_instance;

	public function __construct() {
		$this->session           = new ES_Checkout_Fake_Session();
		$this->shipping_instance = new ES_Checkout_Fake_Shipping();
		$this->cart              = new ES_Checkout_Fake_Cart( $this->shipping_instance );
		$this->customer          = new ES_Checkout_Fake_Customer();
	}

	public function shipping() {
		return $this->shipping_instance;
	}
}

require_once dirname( __DIR__ ) . '/includes/class-es-tcg-locker-checkout.php';

es_test( 'locker selection invalidates WC package cache and auto-chooses priced rate', function () {
	$wc = new ES_Checkout_Fake_WC();
	$wc->session->data['shipping_for_package_0'] = array( 'rates' => array( 'erpnext_shipping:49' ) );
	$wc->session->data['chosen_shipping_methods'] = array( 'erpnext_shipping:49' );
	$wc->shipping()->packages = array( array( 'rates' => array( 'erpnext_shipping:49' => new stdClass() ) ) );
	$GLOBALS['es_checkout_fake_wc'] = $wc;

	$method  = new ReflectionMethod( ES_TCG_Locker_Checkout::class, 'refresh_and_choose_locker_rate' );
	$rate_id = $method->invoke( null );

	es_eq( 'erpnext_shipping_locker', $rate_id, 'newly-calculated locker rate returned' );
	es_eq( 1, $wc->cart->calculate_calls, 'shipping recalculated exactly once' );
	es_ok( in_array( 'shipping_for_package_0', $wc->session->unset_keys, true ), 'stale package cache explicitly invalidated' );
	es_eq( array( 'erpnext_shipping_locker' ), $wc->session->get( 'chosen_shipping_methods' ), 'locker becomes the actual chosen WC radio' );
} );

es_test( 'clearing locker selection removes chosen locker rate and invalidates cache', function () {
	$wc = new ES_Checkout_Fake_WC();
	$wc->session->data['shipping_for_package_0'] = array( 'rates' => array( 'erpnext_shipping_locker' ) );
	$wc->session->data['chosen_shipping_methods'] = array( 'erpnext_shipping_locker' );
	$wc->shipping()->packages = array( array( 'rates' => array( 'erpnext_shipping_locker' => new stdClass() ) ) );
	$GLOBALS['es_checkout_fake_wc'] = $wc;

	$method = new ReflectionMethod( ES_TCG_Locker_Checkout::class, 'unchoose_locker_rate' );
	$method->invoke( null );

	es_eq( array(), $wc->session->get( 'chosen_shipping_methods' ), 'removed locker rate is no longer chosen' );
	es_ok( in_array( 'shipping_for_package_0', $wc->session->unset_keys, true ), 'clear invalidates the package cache too' );
} );

es_test( 'pre-rate locker notice tells an address-less customer to enter their address', function () {
	$no_addr = ES_TCG_Locker_Checkout::pre_rate_notice( false );
	$has     = ES_TCG_Locker_Checkout::pre_rate_notice( true );
	es_contains( $no_addr, 'Enter your delivery address', 'no address: asks for the address' );
	es_not_contains( $no_addr, 'isn\'t available', 'no address: does not claim the locker is unavailable' );
	es_contains( $has, 'isn\'t available', 'address entered: says locker delivery is unavailable' );
	es_contains( $has, 'another delivery option', 'address entered: points to another delivery option' );
} );

es_test( 'customer destination mirrors the rate gate: postcode or town, and WC ready to calculate', function () {
	$wc = new ES_Checkout_Fake_WC();
	$GLOBALS['es_checkout_fake_wc'] = $wc;
	$method = new ReflectionMethod( ES_TCG_Locker_Checkout::class, 'customer_has_destination' );

	es_eq( false, $method->invoke( null ), 'blank address: no destination' );
	$wc->customer->city = '  ';
	es_eq( false, $method->invoke( null ), 'whitespace-only town: no destination' );
	$wc->customer->postcode = '6460';
	es_eq( true, $method->invoke( null ), 'postcode entered: destination' );
	$wc->customer->postcode = '';
	$wc->customer->city     = 'Uniondale';
	es_eq( true, $method->invoke( null ), 'town only: destination' );
	$wc->cart->show_shipping = false;
	es_eq( false, $method->invoke( null ), 'WC says the address is not complete enough: no destination' );
} );
