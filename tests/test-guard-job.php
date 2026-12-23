<?php
/**
 * The Force Sync job as WordPress runs it, for a guard-queued order and for a
 * person's click. See guard-job-check.php.
 */

function osg_job( string $origin, string $sync, string $post = 'ok' ): array {
	$out = shell_exec( escapeshellarg( PHP_BINARY ) . ' ' . escapeshellarg( __DIR__ . '/guard-job-check.php' ) . " $origin $sync $post 2>&1" );
	$r   = json_decode( (string) $out, true );
	es_ok( is_array( $r ), 'job ran: ' . substr( (string) $out, 0, 300 ) );
	return is_array( $r ) ? $r : array( 'http' => array(), 'meta' => array(), 'notes' => array() );
}

es_test( 'guard job: [Grok] all its ERPNext calls together stay under the host\'s 30 s limit', function () {
	$r = osg_job( 'guard', 'on', 'slow' );
	es_eq( array( 'GET', 'POST' ), array_column( $r['http'], 0 ), 'one check, one sync' );
	es_ok( array_sum( array_column( $r['http'], 1 ) ) <= 25, 'worst case ' . array_sum( array_column( $r['http'], 1 ) ) . ' s <= 25 s' );
	es_contains( $r['meta']['_es_last_force_sync']['message'] ?? '', 'order #5000', 'the outcome is recorded' );
} );

es_test( 'guard job: [Grok] a skipped sync leaves its reason for the give-up email', function () {
	$r = osg_job( 'guard', 'down' );
	es_eq( array( 'GET' ), array_column( $r['http'], 0 ), 'no sync call' );
	es_contains( $r['meta']['_es_osg_last_why'] ?? '', 'could not be read', 'reason kept (unreadable)' );
	es_eq( 1, $r['meta']['_es_osg_tries'], 'the try still counts, so a person is told after 3' );
	$r = osg_job( 'guard', 'off' );
	es_contains( $r['meta']['_es_osg_last_why'] ?? '', 'paused', 'reason kept (paused)' );
} );

es_test( 'guard job: a person\'s click is unchanged: no check, one 25 s sync, guard meta untouched', function () {
	$r = osg_job( 'click', 'down' );
	es_eq( array( array( 'POST', 25 ) ), $r['http'], 'one 25 s call' );
	es_eq( 'queued (try 1 of 3)', $r['meta']['_es_osg_last_why'], 'guard reason untouched' );
} );
