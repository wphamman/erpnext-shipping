<?php
/** Pure stock-sync helpers: the vanished-location guard and split-shipment assignment. */

defined( 'ABSPATH' ) || exit;

require_once dirname( __DIR__ ) . '/includes/class-es-stock-sync.php';

es_test( 'sync guard: a location that held stock and now returns none is refused', function () {
	$prev = array(
		'A' => array( 'pta' => 5, 'cpt' => 0 ),
		'B' => array( 'pta' => 0, 'cpt' => 3 ),
	);
	$locs = array( 'pta', 'cpt' );

	es_eq( array( 'pta', 'cpt' ), ES_Stock_Sync::vanished_locations( $prev, array(), $locs ), 'empty ERP answer: both locations vanished' );
	es_eq( array( 'cpt' ), ES_Stock_Sync::vanished_locations( $prev, array( 'A' => array( 'pta' => 4, 'cpt' => 0 ) ), $locs ), 'one warehouse invisible: that location flagged' );
	es_eq( array(), ES_Stock_Sync::vanished_locations( $prev, array( 'C' => array( 'pta' => 1, 'cpt' => 1 ) ), $locs ), 'different items but both locations stocked: allowed' );
	es_eq( array(), ES_Stock_Sync::vanished_locations( array(), array(), $locs ), 'first sync (no previous stock): allowed' );
	es_eq( array(), ES_Stock_Sync::vanished_locations( $prev, array( 'A' => array( 'pta' => 4 ) ), array( 'pta' ) ), 'unmapped location is not checked' );
} );

es_test( 'split planner: a backordered item joins the busiest shipment instead of forcing a split', function () {
	$locs  = array( 'pta', 'cpt' );
	$stock = array( 'A' => array( 'pta' => 0, 'cpt' => 5 ) );
	$a     = array( 'sku' => 'A', 'qty' => 1 );
	$b     = array( 'sku' => 'B', 'qty' => 2 ); // 0 everywhere

	es_eq( array( 'cpt' => array( $a, $b ) ), ES_Stock_Sync::assign_split_shipments( array( $a, $b ), $stock, $locs ), 'backorder after a stocked item: one shipment' );
	es_eq( array( 'cpt' => array( $a, $b ) ), ES_Stock_Sync::assign_split_shipments( array( $b, $a ), $stock, $locs ), 'cart order does not matter' );
	es_eq( array( 'pta' => array( $b ) ), ES_Stock_Sync::assign_split_shipments( array( $b ), array(), $locs ), 'only backorders: first location' );

	// A genuine split still splits; a partially stocked item still goes where most of it is.
	$stock2 = array( 'A' => array( 'pta' => 0, 'cpt' => 5 ), 'C' => array( 'pta' => 5, 'cpt' => 0 ), 'D' => array( 'pta' => 1, 'cpt' => 2 ) );
	$c      = array( 'sku' => 'C', 'qty' => 1 );
	$d      = array( 'sku' => 'D', 'qty' => 9 );
	$got    = ES_Stock_Sync::assign_split_shipments( array( $a, $c, $d ), $stock2, $locs );
	es_eq( array( $a, $d ), $got['cpt'], 'partial stock goes to the location with most of it' );
	es_eq( array( $c ), $got['pta'], 'genuine two-location cart still splits' );
} );
