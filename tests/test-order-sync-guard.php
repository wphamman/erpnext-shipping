<?php
/**
 * Order sync guard (v1.16.0): the pure core of ES_Order_Sync_Guard with a fake
 * ERPNext and a fake shop. No WordPress needed.
 */

require_once dirname( __DIR__ ) . '/includes/class-es-order-sync-guard.php';

class OSG_Fake_ERP implements ES_Order_Guard_ERP {
	public $sync    = true;      // enable_sync; null = unreadable
	public $sos     = array();   // woo order id => SO name
	public $links   = array();   // list of [item, woo_id, enabled]
	public $items   = array();   // code => [disabled, has_variants]
	public $added   = array();
	public $add_err = '';
	public $down    = false;     // everything unreadable
	public function sync_enabled( string $server ): ?bool { return $this->down ? null : $this->sync; }
	public function sales_orders( string $server, array $ids ): ?array {
		if ( $this->down ) { return null; }
		return array_intersect_key( $this->sos, array_flip( $ids ) );
	}
	public function links_for_woo_ids( string $server, array $woo ): ?array {
		if ( $this->down ) { return null; }
		return array_values( array_filter( $this->links, function ( $r ) use ( $woo ) { return in_array( (int) $r['woo_id'], $woo, true ); } ) );
	}
	public function links_for_items( string $server, array $codes ): ?array {
		if ( $this->down ) { return null; }
		return array_values( array_filter( $this->links, function ( $r ) use ( $codes ) { return in_array( $r['item'], $codes, true ); } ) );
	}
	public function items( array $codes ): ?array {
		if ( $this->down ) { return null; }
		return array_intersect_key( $this->items, array_flip( $codes ) );
	}
	public function add_link( string $item, string $server, int $woo_id ): string {
		if ( '' !== $this->add_err ) { return $this->add_err; }
		$this->added[]  = array( $item, $woo_id );
		$this->links[]  = array( 'item' => $item, 'woo_id' => $woo_id, 'enabled' => true );
		return '';
	}
}

class OSG_Fake_Shop implements ES_Order_Guard_Shop {
	public $orders = array();   // id => [paid_at, lines]
	public $meta   = array();
	public $notes  = array();
	public $opts   = array();
	public $locked = false;
	public $sync_msg = array();
	public function candidates( int $from, int $to ): array {
		$out = array();
		foreach ( $this->orders as $id => $o ) {
			$state = $this->get( $id, ES_Order_Sync_Guard::META_STATE );
			if ( in_array( $state, array( 'synced', 'gave_up', 'exception' ), true ) ) { continue; }
			if ( 'retrying' === $state || ( $o['paid_at'] >= $from && $o['paid_at'] <= $to ) ) {
				$out[ $id ] = array( 'lines' => $o['lines'] );
			}
		}
		return $out;
	}
	public function get( int $id, string $k ) { return $this->meta[ $id ][ $k ] ?? ''; }
	public function set( int $id, string $k, $v ): void { $this->meta[ $id ][ $k ] = $v; }
	public function note( int $id, string $t ): void { $this->notes[ $id ][] = $t; }
	public function last_sync_message( int $id ): string { return $this->sync_msg[ $id ] ?? ''; }
	public function option( string $k ) { return $this->opts[ $k ] ?? ''; }
	public function set_option( string $k, $v ): void { $this->opts[ $k ] = $v; }
	public function lock(): bool { if ( $this->locked ) { return false; } return $this->locked = true; }
	public function unlock(): void { $this->locked = false; }
}

/** [guard, erp, shop, ctx] with clock / mail / queue capture. */
function osg_rig( $server = 'www.cactuscraft.co.za' ) {
	$ctx  = (object) array( 'now' => 1_765_000_000, 'mail' => array(), 'queued' => array(), 'queue_answer' => 'queued' );
	$erp  = new OSG_Fake_ERP();
	$shop = new OSG_Fake_Shop();
	$g    = new ES_Order_Sync_Guard(
		$erp, $shop, $server,
		function ( $id ) use ( $ctx ) { $ctx->queued[] = $id; return $ctx->queue_answer; },
		function ( $to, $s, $b ) use ( $ctx ) { $ctx->mail[] = array( $to, $s, $b ); return true; },
		function () use ( $ctx ) { return $ctx->now; },
		'rudolf@cactuscraft.co.za',
		'https://www.cactuscraft.co.za'
	);
	return array( $g, $erp, $shop, $ctx );
}
function osg_line( $woo, $sku, $name = 'Thing' ) { return array( 'woo_id' => $woo, 'sku' => $sku, 'name' => $name ); }
function osg_state( $shop, $id ) { return $shop->get( $id, ES_Order_Sync_Guard::META_STATE ); }

es_test( 'order guard: Fusion paused (enable_sync=0) -> nothing at all', function () {
	list( $g, $erp, $shop, $cx ) = osg_rig();
	$erp->sync = false;
	$shop->orders[ 31374 ] = array( 'paid_at' => $cx->now - 7200, 'lines' => array( osg_line( 1108, '1108' ) ) );
	$out = $g->run();
	es_eq( 'fusion_paused', $out['result'], 'paused result' );
	es_eq( array(), $cx->queued, 'nothing queued' );
	es_eq( array(), $erp->added, 'nothing linked' );
	es_eq( array(), $cx->mail, 'no mail' );
} );

es_test( 'order guard: ERP unreadable -> nothing, no try used', function () {
	list( $g, $erp, $shop, $cx ) = osg_rig();
	$erp->down = true;
	$shop->orders[ 1 ] = array( 'paid_at' => $cx->now - 7200, 'lines' => array( osg_line( 5, 'A' ) ) );
	es_eq( 'erp_unreadable', $g->run()['result'], 'unreadable' );
	es_eq( '', $shop->get( 1, ES_Order_Sync_Guard::META_TRIES ), 'no try used' );
} );

es_test( 'order guard: blank server name -> does nothing', function () {
	list( $g ) = osg_rig( '' );
	es_eq( 'no_server', $g->run()['result'], 'no server' );
} );

es_test( 'order guard: all orders already in ERP -> quiet', function () {
	list( $g, $erp, $shop, $cx ) = osg_rig();
	$shop->orders[ 10 ] = array( 'paid_at' => $cx->now - 7200, 'lines' => array( osg_line( 5, 'A' ) ) );
	$erp->sos[ 10 ]     = 'WEB1-10';
	$out = $g->run();
	es_eq( 'all_in_erp', $out['result'], 'all in ERP' );
	es_eq( array(), $shop->notes, 'no notes on untouched orders' );
} );

es_test( 'order guard: younger than 1 h or older than 7 days is left alone', function () {
	list( $g, $erp, $shop, $cx ) = osg_rig();
	$shop->orders[ 11 ] = array( 'paid_at' => $cx->now - 3000, 'lines' => array( osg_line( 5, 'A' ) ) );
	$shop->orders[ 12 ] = array( 'paid_at' => $cx->now - 8 * 86400, 'lines' => array( osg_line( 5, 'A' ) ) );
	es_eq( 'nothing_to_check', $g->run()['result'], 'neither is a candidate' );
} );

es_test( 'order guard: #31374 case - lost link, unique exact SKU match -> relinks then queues sync', function () {
	list( $g, $erp, $shop, $cx ) = osg_rig();
	$shop->orders[ 31374 ] = array( 'paid_at' => $cx->now - 7200, 'lines' => array( osg_line( 1108, '1108', 'Gift Card - R250' ) ) );
	$erp->items['1108']    = array( 'disabled' => false, 'has_variants' => false );
	$out = $g->run();
	es_eq( array( array( '1108', 1108 ) ), $erp->added, 'link added for 1108' );
	es_eq( array( 31374 ), $cx->queued, 'Force Sync queued' );
	es_eq( 'retrying', osg_state( $shop, 31374 ), 'state retrying' );
	es_eq( 1, $shop->get( 31374, ES_Order_Sync_Guard::META_TRIES ), 'try 1' );
	es_contains( implode( ' | ', $shop->notes[31374] ), 'only enabled Item with SKU 1108', 'note explains the relink' );
	es_eq( array(), $cx->mail, 'no mail while it can fix it' );

	// Next run: the SO is there -> synced + note, nothing else.
	$cx->now += 900;
	$erp->sos[31374] = 'WEB1-31374';
	$out = $g->run();
	es_eq( array( 31374 ), $out['synced'], 'reported synced' );
	es_eq( 'synced', osg_state( $shop, 31374 ), 'state synced' );
	es_contains( end( $shop->notes[31374] ), 'WEB1-31374', 'note names the SO' );
	es_eq( 1, count( $cx->queued ), 'not queued again' );
} );

es_test( 'order guard: linked items, sync keeps failing -> 3 tries 15 min apart, then one email', function () {
	list( $g, $erp, $shop, $cx ) = osg_rig();
	$shop->orders[ 20 ] = array( 'paid_at' => $cx->now - 7200, 'lines' => array( osg_line( 5, 'A' ) ) );
	$erp->links[]       = array( 'item' => 'A', 'woo_id' => 5, 'enabled' => true );
	$shop->sync_msg[20] = 'ERPNext sync failed for order #20: ERPNext HTTP 417: ValidationError';
	$g->run();
	es_eq( array( 20 ), $cx->queued, 'try 1' );
	$cx->now += 600;
	$g->run();
	es_eq( 1, count( $cx->queued ), 'not before 15 min' );
	$cx->now += 300;
	$g->run();
	$cx->now += 900;
	$g->run();
	es_eq( 3, count( $cx->queued ), 'three tries' );
	es_eq( array(), $erp->added, 'no relink when linked' );
	$cx->now += 900;
	$out = $g->run();
	es_eq( array( 20 ), $out['gave_up'], 'gives up after the 3rd try had its 15 min' );
	es_eq( 'gave_up', osg_state( $shop, 20 ), 'state gave_up' );
	es_eq( 1, count( $cx->mail ), 'one email' );
	es_eq( 'rudolf@cactuscraft.co.za', $cx->mail[0][0], 'to the alert address' );
	es_contains( $cx->mail[0][2], 'ValidationError', 'email carries the last sync result' );
	$cx->now += 86400;
	$g->run();
	es_eq( 1, count( $cx->mail ), 'quiet afterwards' );
	es_eq( 3, count( $cx->queued ), 'no more tries' );
} );

es_test( 'order guard: one order per run; the next waits its turn', function () {
	list( $g, $erp, $shop, $cx ) = osg_rig();
	foreach ( array( 30, 31 ) as $id ) {
		$shop->orders[ $id ] = array( 'paid_at' => $cx->now - 7200, 'lines' => array( osg_line( 5, 'A' ) ) );
	}
	$erp->links[] = array( 'item' => 'A', 'woo_id' => 5, 'enabled' => true );
	$g->run();
	es_eq( array( 30 ), $cx->queued, 'only the first this run' );
	$g->run();
	es_eq( array( 30, 31 ), $cx->queued, 'the second on the next run' );
} );

es_test( 'order guard: more than 5 missing -> hands off, one alert a day', function () {
	list( $g, $erp, $shop, $cx ) = osg_rig();
	for ( $id = 40; $id < 46; $id++ ) {
		$shop->orders[ $id ] = array( 'paid_at' => $cx->now - 7200, 'lines' => array( osg_line( 1108, '1108' ) ) );
	}
	$erp->items['1108'] = array( 'disabled' => false, 'has_variants' => false );
	$out = $g->run();
	es_eq( 'breaker', $out['result'], 'breaker' );
	es_eq( array(), $cx->queued, 'nothing queued' );
	es_eq( array(), $erp->added, 'nothing linked' );
	es_eq( 1, count( $cx->mail ), 'one alert' );
	es_contains( $cx->mail[0][2], '#40, #41', 'alert lists the orders' );
	$cx->now += 3600;
	$g->run();
	es_eq( 1, count( $cx->mail ), 'not again within a day' );
	$cx->now += 86400;
	$g->run();
	es_eq( 2, count( $cx->mail ), 'again next day' );
} );

es_test( 'order guard: crossed link (Item already linked to another Woo id) -> exception, no writes, one email', function () {
	list( $g, $erp, $shop, $cx ) = osg_rig();
	$shop->orders[ 50 ] = array( 'paid_at' => $cx->now - 7200, 'lines' => array( osg_line( 900, 'DMF034', 'Fitting' ) ) );
	$erp->items['DMF034'] = array( 'disabled' => false, 'has_variants' => false );
	$erp->links[]         = array( 'item' => 'DMF034', 'woo_id' => 777, 'enabled' => true );
	$g->run();
	es_eq( array(), $erp->added, 'no link added' );
	es_eq( array(), $cx->queued, 'no sync queued' );
	es_eq( 'exception', osg_state( $shop, 50 ), 'state exception' );
	es_contains( $cx->mail[0][2], 'already linked to Woo product 777', 'email names the crossed link' );
	$cx->now += 86400;
	$g->run();
	es_eq( 1, count( $cx->mail ), 'one email only' );
} );

es_test( 'order guard: no exact match -> exception (no Item, disabled, template, no SKU, disabled link, deleted product)', function () {
	$cases = array(
		'no item'       => array( osg_line( 901, 'NOPE' ), function ( $erp ) {}, 'no ERP Item with code NOPE' ),
		'disabled item' => array( osg_line( 902, 'OLD1' ), function ( $erp ) { $erp->items['OLD1'] = array( 'disabled' => true, 'has_variants' => false ); }, 'is disabled' ),
		'template'      => array( osg_line( 903, 'TPL' ), function ( $erp ) { $erp->items['TPL'] = array( 'disabled' => false, 'has_variants' => true ); }, 'template' ),
		'no sku'        => array( osg_line( 904, '' ), function ( $erp ) {}, 'no SKU to match on' ),
		'disabled link' => array( osg_line( 905, 'X1' ), function ( $erp ) { $erp->links[] = array( 'item' => 'X1', 'woo_id' => 905, 'enabled' => false ); }, 'DISABLED link' ),
		'deleted'       => array( osg_line( 0, 'Z' ), function ( $erp ) {}, 'no WooCommerce product' ),
	);
	foreach ( $cases as $label => $c ) {
		list( $g, $erp, $shop, $cx ) = osg_rig();
		$shop->orders[ 60 ] = array( 'paid_at' => $cx->now - 7200, 'lines' => array( $c[0] ) );
		$c[1]( $erp );
		$g->run();
		es_eq( 'exception', osg_state( $shop, 60 ), "$label: exception" );
		es_eq( array(), $erp->added, "$label: no link" );
		es_eq( array(), $cx->queued, "$label: no sync" );
		es_contains( $cx->mail[0][2] ?? '', $c[2], "$label: email says why" );
	}
} );

es_test( 'order guard: all or nothing - one fixable line + one unfixable line -> no link added', function () {
	list( $g, $erp, $shop, $cx ) = osg_rig();
	$shop->orders[ 70 ] = array( 'paid_at' => $cx->now - 7200, 'lines' => array( osg_line( 1108, '1108' ), osg_line( 906, 'NOPE' ) ) );
	$erp->items['1108'] = array( 'disabled' => false, 'has_variants' => false );
	$g->run();
	es_eq( array(), $erp->added, 'fixable line not linked either' );
	es_eq( 'exception', osg_state( $shop, 70 ), 'exception' );
} );

es_test( 'order guard: two lines sharing one unlinked SKU -> exception', function () {
	list( $g, $erp, $shop, $cx ) = osg_rig();
	$shop->orders[ 71 ] = array( 'paid_at' => $cx->now - 7200, 'lines' => array( osg_line( 910, 'DUP' ), osg_line( 911, 'DUP' ) ) );
	$erp->items['DUP']  = array( 'disabled' => false, 'has_variants' => false );
	$g->run();
	es_eq( array(), $erp->added, 'no link' );
	es_eq( 'exception', osg_state( $shop, 71 ), 'exception' );
} );

es_test( 'order guard: a Woo id linked to several Items is left to Fusion (not our call)', function () {
	list( $g, $erp, $shop, $cx ) = osg_rig();
	$shop->orders[ 72 ] = array( 'paid_at' => $cx->now - 7200, 'lines' => array( osg_line( 22632, 'ABST001' ) ) );
	foreach ( array( 'ABST001', 'ABST017', 'ABST018' ) as $code ) {
		$erp->links[] = array( 'item' => $code, 'woo_id' => 22632, 'enabled' => true );
	}
	$g->run();
	es_eq( array( 72 ), $cx->queued, 'treated as linked: sync queued' );
	es_eq( array(), $erp->added, 'no link change' );
} );

es_test( 'order guard: link write fails -> counts as a try, no sync queued', function () {
	list( $g, $erp, $shop, $cx ) = osg_rig();
	$shop->orders[ 80 ] = array( 'paid_at' => $cx->now - 7200, 'lines' => array( osg_line( 1108, '1108' ) ) );
	$erp->items['1108'] = array( 'disabled' => false, 'has_variants' => false );
	$erp->add_err       = 'ERPNext HTTP 403: PermissionError';
	$g->run();
	es_eq( array(), $cx->queued, 'no sync' );
	es_eq( 1, $shop->get( 80, ES_Order_Sync_Guard::META_TRIES ), 'try used' );
	es_contains( end( $shop->notes[80] ), 'PermissionError', 'note has the error' );
} );

es_test( 'order guard: Force Sync already running (busy) -> no try used', function () {
	list( $g, $erp, $shop, $cx ) = osg_rig();
	$shop->orders[ 81 ] = array( 'paid_at' => $cx->now - 7200, 'lines' => array( osg_line( 5, 'A' ) ) );
	$erp->links[]       = array( 'item' => 'A', 'woo_id' => 5, 'enabled' => true );
	$cx->queue_answer   = 'busy';
	$g->run();
	es_eq( '', $shop->get( 81, ES_Order_Sync_Guard::META_TRIES ), 'no try used' );
} );

es_test( 'order guard: a person fixed it after an exception? exception stays final (no repeat mail)', function () {
	list( $g, $erp, $shop, $cx ) = osg_rig();
	$shop->orders[ 82 ] = array( 'paid_at' => $cx->now - 7200, 'lines' => array( osg_line( 907, 'NOPE' ) ) );
	$g->run();
	$cx->now += 900;
	$g->run();
	es_eq( 1, count( $cx->mail ), 'one mail' );
} );

es_test( 'order guard: lock held -> run does nothing', function () {
	list( $g, $erp, $shop, $cx ) = osg_rig();
	$shop->locked       = true;
	$shop->orders[ 83 ] = array( 'paid_at' => $cx->now - 7200, 'lines' => array( osg_line( 5, 'A' ) ) );
	es_eq( 'locked', $g->run()['result'], 'locked' );
	es_eq( array(), $cx->queued, 'nothing queued' );
} );

es_test( 'order guard: lock released even when ERP throws', function () {
	list( $g, $erp, $shop, $cx ) = osg_rig();
	$bad  = new class() extends OSG_Fake_ERP { public function sync_enabled( string $s ): ?bool { throw new RuntimeException( 'boom' ); } };
	$g2   = new ES_Order_Sync_Guard( $bad, $shop, 'x', function () { return 'queued'; }, function () { return true; }, function () { return 1; }, 'a@b.co', 'https://x' );
	try { $g2->run(); } catch ( RuntimeException $e ) {}
	es_eq( false, $shop->locked, 'lock released' );
} );

es_test( 'order guard: [Astra B3] unlinked line shares its SKU with a LINKED line -> exception, no relink', function () {
	list( $g, $erp, $shop, $cx ) = osg_rig();
	$shop->orders[ 90 ] = array( 'paid_at' => $cx->now - 7200, 'lines' => array( osg_line( 500, 'SAME' ), osg_line( 501, 'SAME' ) ) );
	$erp->links[]       = array( 'item' => 'OTHER', 'woo_id' => 500, 'enabled' => true ); // line 1 linked to another Item
	$erp->items['SAME'] = array( 'disabled' => false, 'has_variants' => false );
	$g->run();
	es_eq( array(), $erp->added, 'no relink' );
	es_eq( 'exception', osg_state( $shop, 90 ), 'exception' );
	es_contains( $cx->mail[0][2] ?? '', 'share SKU SAME', 'email says the SKU is shared' );
} );

es_test( 'order guard: [Astra S3] give-up after failed link writes says what really happened', function () {
	list( $g, $erp, $shop, $cx ) = osg_rig();
	$shop->orders[ 91 ] = array( 'paid_at' => $cx->now - 7200, 'lines' => array( osg_line( 1108, '1108' ) ) );
	$erp->items['1108'] = array( 'disabled' => false, 'has_variants' => false );
	$erp->add_err       = 'ERPNext HTTP 403: PermissionError';
	for ( $i = 0; $i < 4; $i++ ) { $g->run(); $cx->now += 900; }
	es_eq( 'gave_up', osg_state( $shop, 91 ), 'gave up' );
	es_eq( array(), $cx->queued, 'never queued a sync' );
	es_contains( $cx->mail[0][2], 'PermissionError', 'email gives the real last failure' );
	es_not_contains( $cx->mail[0][2], 'Every item is linked', 'no false claim' );
} );

es_test( 'order guard: [Astra S7] failed alert email leaves the case open and retries it next run', function () {
	list( $g, $erp, $shop, $cx ) = osg_rig();
	$shop->orders[ 92 ] = array( 'paid_at' => $cx->now - 7200, 'lines' => array( osg_line( 908, 'NOPE' ) ) );
	$ok = false;
	$g2 = new ES_Order_Sync_Guard( $erp, $shop, 'www.cactuscraft.co.za',
		function () { return 'queued'; },
		function ( $to, $s, $b ) use ( &$ok, $cx ) { if ( $ok ) { $cx->mail[] = array( $to, $s, $b ); } return $ok; },
		function () use ( $cx ) { return $cx->now; }, 'a@b.co', 'https://x' );
	$g2->run();
	es_eq( '', osg_state( $shop, 92 ), 'still open after failed email' );
	$ok = true;
	$cx->now += 900;
	$g2->run();
	es_eq( 'exception', osg_state( $shop, 92 ), 'closed once the email went' );
	es_eq( 1, count( $cx->mail ), 'one email delivered' );
} );

es_test( 'order guard: [Astra r3] an exception (no write) does not use up the run; a failing email cannot starve other orders', function () {
	list( $g, $erp, $shop, $cx ) = osg_rig();
	$shop->orders[ 94 ] = array( 'paid_at' => $cx->now - 7200, 'lines' => array( osg_line( 909, 'NOPE' ) ) );
	$shop->orders[ 95 ] = array( 'paid_at' => $cx->now - 7200, 'lines' => array( osg_line( 5, 'A' ) ) );
	$erp->links[]       = array( 'item' => 'A', 'woo_id' => 5, 'enabled' => true );
	$g2 = new ES_Order_Sync_Guard( $erp, $shop, 'www.cactuscraft.co.za',
		function ( $id ) use ( $cx ) { $cx->queued[] = $id; return 'queued'; },
		function () { return false; }, // mail down
		function () use ( $cx ) { return $cx->now; }, 'a@b.co', 'https://x' );
	$g2->run();
	es_eq( array( 95 ), $cx->queued, 'the syncable order is queued in the same run' );
	es_eq( '', osg_state( $shop, 94 ), 'the exception stays open for its email' );
} );
