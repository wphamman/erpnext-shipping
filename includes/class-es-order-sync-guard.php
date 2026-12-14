<?php
/**
 * Order sync guard (v1.16.0): paid web orders that never reached ERPNext are
 * retried, relinked on an exact match, and handed to a person otherwise.
 *
 * Why: retail #31374 (R250 gift card, 30 Nov 2026) never became a Sales
 * Order because its ERP item had lost its WooCommerce link. Rudolf found it by
 * hand and it took three people and three days.
 *
 * OFF by default (setting "Order sync guard" on the ERPNext Shipping method).
 * When on, every 15 minutes:
 *  1. If Fusion's own sync is paused for this site (WooCommerce Server
 *     enable_sync = 0), do nothing: a pause is deliberate.
 *  2. Find paid orders from the last 7 days, older than 1 hour, with no Sales
 *     Order (looked up by woocommerce_id + WooCommerce Server, as v1.15.3 does).
 *  3. More than 5 missing at once means something bigger is wrong: touch
 *     nothing, email once a day.
 *  4. Take ONE due order per run. For each line, the Woo product (variation id
 *     if any) must be linked to an ERP Item for this server. If a link is
 *     missing, add it ONLY when it is exact and unique: the line's SKU is an
 *     enabled, non-template ERP Item with that item code, no other Item row
 *     claims the Woo id, and that Item has no link to this server yet. Any
 *     doubt = exception: no writes at all, one email with the missing piece.
 *  5. Queue the existing Force ERPNext Sync job (v1.15.3) for the order.
 *  6. The next run checks: Sales Order present -> done (order note). Still
 *     missing after 3 tries -> one email with the last sync error.
 * Every step leaves an order note.
 *
 * The core is pure (ports below) and tested in tests/test-order-sync-guard.php.
 *
 * @package ERPNext_Shipping
 */

defined( 'ABSPATH' ) || exit;

/** ERPNext reads/writes the guard needs. Every method returns null when ERPNext can't be read. */
interface ES_Order_Guard_ERP {
	/** WooCommerce Server enable_sync: true/false, null if unreadable. */
	public function sync_enabled( string $server ): ?bool;
	/** Woo order id => Sales Order name, for the ids that have one. */
	public function sales_orders( string $server, array $order_ids ): ?array;
	/** Link rows for these Woo ids: list of ['item' => code, 'woo_id' => int, 'enabled' => bool]. */
	public function links_for_woo_ids( string $server, array $woo_ids ): ?array;
	/** Link rows for these Item codes (same shape). */
	public function links_for_items( string $server, array $codes ): ?array;
	/** code => ['disabled' => bool, 'has_variants' => bool] for codes that exist. */
	public function items( array $codes ): ?array;
	/** Add the link row. Returns '' on success, else an error message. */
	public function add_link( string $item, string $server, int $woo_id ): string;
}

/** WooCommerce side. */
interface ES_Order_Guard_Shop {
	/**
	 * Paid orders paid between $from and $to (unix) whose guard state is not
	 * final, plus any order in state "retrying".
	 *
	 * @return array<int,array{lines: array<int,array{woo_id:int,sku:string,name:string}>}>
	 */
	public function candidates( int $from, int $to ): array;
	public function get( int $order_id, string $key );
	public function set( int $order_id, string $key, $value ): void;
	public function note( int $order_id, string $text ): void;
	/** The message of the last Force ERPNext Sync on the order ('' if none). */
	public function last_sync_message( int $order_id ): string;
	public function option( string $key );
	public function set_option( string $key, $value ): void;
	public function lock(): bool;
	public function unlock(): void;
}

class ES_Order_Sync_Guard {

	const META_STATE = '_es_osg_state';    // '' | retrying | synced | gave_up | exception
	const META_TRIES = '_es_osg_tries';
	const META_LAST  = '_es_osg_last_try'; // unix
	const META_WHY   = '_es_osg_last_why'; // what the last try did or hit

	const CRON_HOOK = 'es_order_sync_guard';

	const MIN_AGE      = 3600;        // Fusion's hourly sweep gets its chance first
	const MAX_AGE      = 7 * 86400;
	const RETRY_GAP    = 900;         // one cron interval between tries
	const MAX_TRIES    = 3;
	const MAX_MISSING  = 5;           // more than this at once: hands off, alert
	const BREAKER_OPT  = 'es_osg_breaker_mailed';
	const BREAKER_GAP  = 86400;

	private ES_Order_Guard_ERP $erp;
	private ES_Order_Guard_Shop $shop;
	private string $server;
	/** @var callable(int): string  'queued' | 'busy' | 'noerp' | 'noqueue' */
	private $queue_sync;
	/** @var callable(string $to, string $subject, string $body): bool */
	private $mailer;
	/** @var callable(): int */
	private $clock;
	private string $alert_to;
	private string $site;

	public function __construct( ES_Order_Guard_ERP $erp, ES_Order_Guard_Shop $shop, string $server, callable $queue_sync, callable $mailer, callable $clock, string $alert_to, string $site ) {
		$this->erp        = $erp;
		$this->shop       = $shop;
		$this->server     = $server;
		$this->queue_sync = $queue_sync;
		$this->mailer     = $mailer;
		$this->clock      = $clock;
		$this->alert_to   = $alert_to;
		$this->site       = $site;
	}

	private function now(): int {
		return (int) call_user_func( $this->clock );
	}

	/**
	 * One guard run.
	 *
	 * @return array Summary for the log: what happened.
	 */
	public function run(): array {
		$out = array( 'result' => '', 'missing' => array(), 'synced' => array(), 'queued' => array(), 'relinked' => array(), 'exception' => array(), 'gave_up' => array() );

		if ( '' === $this->server ) {
			$out['result'] = 'no_server';
			return $out;
		}
		if ( ! $this->shop->lock() ) {
			$out['result'] = 'locked';
			return $out;
		}
		try {
			$this->run_locked( $out );
		} finally {
			$this->shop->unlock();
		}
		return $out;
	}

	private function run_locked( array &$out ): void {
		$enabled = $this->erp->sync_enabled( $this->server );
		if ( null === $enabled ) {
			$out['result'] = 'erp_unreadable';
			return;
		}
		if ( ! $enabled ) {
			$out['result'] = 'fusion_paused';
			return;
		}

		$now    = $this->now();
		$orders = $this->shop->candidates( $now - self::MAX_AGE, $now - self::MIN_AGE );
		if ( ! $orders ) {
			$out['result'] = 'nothing_to_check';
			return;
		}

		$sos = $this->erp->sales_orders( $this->server, array_keys( $orders ) );
		if ( null === $sos ) {
			$out['result'] = 'erp_unreadable';
			return;
		}

		// Orders the guard was retrying that are now in ERPNext: done.
		$missing = array();
		foreach ( $orders as $id => $order ) {
			if ( isset( $sos[ $id ] ) ) {
				if ( 'retrying' === $this->shop->get( $id, self::META_STATE ) ) {
					$this->shop->set( $id, self::META_STATE, 'synced' );
					$this->shop->note( $id, sprintf( 'Order sync guard: Sales Order %s is now in ERPNext.', $sos[ $id ] ) );
					$out['synced'][] = $id;
				}
				continue;
			}
			$missing[ $id ] = $order;
		}
		$out['missing'] = array_keys( $missing );

		if ( ! $missing ) {
			$out['result'] = 'all_in_erp';
			return;
		}
		if ( count( $missing ) > self::MAX_MISSING ) {
			$this->breaker( array_keys( $missing ) );
			$out['result'] = 'breaker';
			return;
		}

		// Give up on orders that used all their tries; then act on ONE due order.
		$acted = false;
		foreach ( $missing as $id => $order ) {
			$tries = (int) $this->shop->get( $id, self::META_TRIES );
			$last  = (int) $this->shop->get( $id, self::META_LAST );

			if ( $tries >= self::MAX_TRIES ) {
				if ( $last + self::RETRY_GAP <= $now ) {
					$this->give_up( $id, $tries );
					$out['gave_up'][] = $id;
				}
				continue;
			}
			if ( $acted || ( $tries > 0 && $last + self::RETRY_GAP > $now ) ) {
				continue;
			}
			$acted = $this->attempt( $id, $order, $tries, $out );
		}
		$out['result'] = 'acted';
	}

	/**
	 * Diagnose links, relink on an exact match, queue the Fusion sync.
	 *
	 * @return bool Whether this used the run's one action (false lets the next order go).
	 */
	private function attempt( int $id, array $order, int $tries, array &$out ): bool {
		$plan = $this->link_plan( $order['lines'] );
		if ( null === $plan ) {
			return true; // ERPNext unreadable mid-run: stop here, try again next run, no try used.
		}
		if ( $plan['problems'] ) {
			if ( $this->exception( $id, $plan['problems'] ) ) {
				$out['exception'][] = $id;
			}
			return false; // No ERP write or sync was made: the next order may go this run.
		}

		foreach ( $plan['relink'] as $r ) {
			$err = $this->erp->add_link( $r['item'], $this->server, $r['woo_id'] );
			if ( '' !== $err ) {
				$this->record_try( $id, $tries, sprintf( 'Order sync guard: could not link ERP Item %s to Woo product %d: %s', $r['item'], $r['woo_id'], $err ) );
				return true;
			}
			$this->shop->note( $id, sprintf( 'Order sync guard: ERP Item %1$s had no link to Woo product %2$d (%3$s) on %4$s. It is the only enabled Item with SKU %1$s, so the link was added.', $r['item'], $r['woo_id'], $r['name'], $this->server ) );
			$out['relinked'][] = $r['item'];
		}

		$q = (string) call_user_func( $this->queue_sync, $id );
		if ( 'busy' === $q ) {
			return true; // A Force Sync is already running for it: no try used.
		}
		if ( 'queued' !== $q ) {
			$this->record_try( $id, $tries, sprintf( 'Order sync guard: could not queue the ERPNext sync (%s).', $q ) );
			return true;
		}
		$this->record_try( $id, $tries, sprintf( 'Order sync guard: paid order not in ERPNext after %s; ERPNext sync queued (try %d of %d).', self::age_words( self::MIN_AGE ), $tries + 1, self::MAX_TRIES ) );
		$out['queued'][] = $id;
		return true;
	}

	private function record_try( int $id, int $tries, string $note ): void {
		$this->shop->set( $id, self::META_STATE, 'retrying' );
		$this->shop->set( $id, self::META_TRIES, $tries + 1 );
		$this->shop->set( $id, self::META_LAST, $this->now() );
		$this->shop->set( $id, self::META_WHY, $note );
		$this->shop->note( $id, $note );
	}

	/**
	 * Pure-ish: what must change so every line's Woo product is linked.
	 *
	 * @return array{relink: array, problems: string[]}|null null if ERPNext can't be read.
	 */
	public function link_plan( array $lines ): ?array {
		$plan    = array( 'relink' => array(), 'problems' => array() );
		$by_woo  = array();
		// SKUs over ALL lines (linked ones too): a shared SKU means we can't tell which product an Item belongs to.
		$all_skus = array();
		foreach ( $lines as $line ) {
			$sku = trim( (string) ( $line['sku'] ?? '' ) );
			if ( '' !== $sku ) {
				$all_skus[ $sku ] = ( $all_skus[ $sku ] ?? 0 ) + 1;
			}
		}
		foreach ( $lines as $line ) {
			$woo = (int) ( $line['woo_id'] ?? 0 );
			if ( $woo <= 0 ) {
				$plan['problems'][] = sprintf( 'Line "%s" has no WooCommerce product (deleted?).', $line['name'] ?? '?' );
				continue;
			}
			$by_woo[ $woo ] = $line;
		}
		if ( ! $by_woo ) {
			return $plan;
		}

		$links = $this->erp->links_for_woo_ids( $this->server, array_keys( $by_woo ) );
		if ( null === $links ) {
			return null;
		}
		$rows_for = array();
		foreach ( $links as $row ) {
			$rows_for[ (int) $row['woo_id'] ][] = $row;
		}

		$unlinked = array();
		foreach ( $by_woo as $woo => $line ) {
			$rows    = $rows_for[ $woo ] ?? array();
			$enabled = array_values( array_filter( $rows, function ( $r ) { return ! empty( $r['enabled'] ); } ) );
			if ( $enabled ) {
				continue; // Linked. (Several Items on one Woo id is Fusion's call, not ours.)
			}
			if ( $rows ) {
				$plan['problems'][] = sprintf( 'Woo product %d (%s) has a DISABLED link on ERP Item %s. Someone switched it off; check before re-enabling.', $woo, $line['name'] ?? '?', $rows[0]['item'] );
				continue;
			}
			$unlinked[ $woo ] = $line;
		}
		if ( ! $unlinked ) {
			return $plan;
		}

		$codes = array();
		foreach ( $unlinked as $woo => $line ) {
			$sku = trim( (string) ( $line['sku'] ?? '' ) );
			if ( '' === $sku ) {
				$plan['problems'][] = sprintf( 'Woo product %d (%s) is not linked to any ERP Item and has no SKU to match on.', $woo, $line['name'] ?? '?' );
				continue;
			}
			$codes[ $woo ] = $sku;
		}
		if ( ! $codes ) {
			return $plan;
		}

		$items = $this->erp->items( array_values( array_unique( $codes ) ) );
		$taken = $this->erp->links_for_items( $this->server, array_values( array_unique( $codes ) ) );
		if ( null === $items || null === $taken ) {
			return null;
		}
		$taken_by = array();
		foreach ( $taken as $row ) {
			$taken_by[ (string) $row['item'] ][] = (int) $row['woo_id'];
		}

		foreach ( $codes as $woo => $sku ) {
			$name = $unlinked[ $woo ]['name'] ?? '?';
			if ( ! isset( $items[ $sku ] ) ) {
				$plan['problems'][] = sprintf( 'Woo product %d (%s) is not linked, and there is no ERP Item with code %s.', $woo, $name, $sku );
			} elseif ( ! empty( $items[ $sku ]['disabled'] ) ) {
				$plan['problems'][] = sprintf( 'Woo product %d (%s) is not linked, and ERP Item %s is disabled.', $woo, $name, $sku );
			} elseif ( ! empty( $items[ $sku ]['has_variants'] ) ) {
				$plan['problems'][] = sprintf( 'Woo product %d (%s) is not linked, and ERP Item %s is a template (has variants).', $woo, $name, $sku );
			} elseif ( ! empty( $taken_by[ $sku ] ) ) {
				$plan['problems'][] = sprintf( 'Woo product %d (%s) is not linked, but ERP Item %s is already linked to Woo product %s on %s. Crossed link: a person must decide.', $woo, $name, $sku, implode( ', ', $taken_by[ $sku ] ), $this->server );
			} elseif ( ( $all_skus[ $sku ] ?? 0 ) > 1 ) {
				$plan['problems'][] = sprintf( 'Two Woo products on this order share SKU %s; can\'t tell which one ERP Item %s belongs to.', $sku, $sku );
			} else {
				$plan['relink'][] = array( 'item' => $sku, 'woo_id' => $woo, 'name' => $name );
			}
		}

		// All or nothing: if anything needs a person, change nothing.
		if ( $plan['problems'] ) {
			$plan['relink'] = array();
		}
		return $plan;
	}

	/** @return bool Whether the email was accepted (and the case closed). */
	private function exception( int $id, array $problems ): bool {
		$sent = $this->mail(
			sprintf( 'Web order #%d is not in ERPNext: needs a person', $id ),
			sprintf( "Paid web order #%d on %s has not reached ERPNext, and the guard could not fix it safely, so it changed nothing.\n\nWhat is missing:\n- %s\n\nOnce fixed, use Force ERPNext Sync on the order.\n\nOrder: %s", $id, $this->site, implode( "\n- ", $problems ), $this->order_link( $id ) )
		);
		if ( ! $sent ) {
			return false; // Email not accepted: leave the order open so the next run tries again.
		}
		$this->shop->set( $id, self::META_STATE, 'exception' );
		$this->shop->set( $id, self::META_LAST, $this->now() );
		$this->shop->note( $id, "Order sync guard: this paid order is not in ERPNext and needs a person (emailed). Nothing was changed.\n- " . implode( "\n- ", $problems ) );
		return true;
	}

	private function give_up( int $id, int $tries ): void {
		$last = $this->shop->last_sync_message( $id );
		$why  = (string) $this->shop->get( $id, self::META_WHY );
		$sent = $this->mail(
			sprintf( 'Web order #%d is not in ERPNext after %d tries', $id, $tries ),
			sprintf( "Paid web order #%d on %s is still not in ERPNext after %d tries, 15 minutes apart.\n\nLast try: %s\nLast Force ERPNext Sync result: %s\n\nIf ERPNext shows a Fusion error for it, that may need Starktail. Once fixed, use Force ERPNext Sync on the order.\n\nOrder: %s", $id, $this->site, $tries, '' !== $why ? $why : '(none recorded)', '' !== $last ? $last : '(none recorded)', $this->order_link( $id ) )
		);
		if ( ! $sent ) {
			return; // Next run tries the email again.
		}
		$this->shop->set( $id, self::META_STATE, 'gave_up' );
		$this->shop->note( $id, sprintf( 'Order sync guard: still not in ERPNext after %d tries; a person has been emailed.', $tries ) );
	}

	private function breaker( array $ids ): void {
		$last = (int) $this->shop->option( self::BREAKER_OPT );
		if ( $last + self::BREAKER_GAP > $this->now() ) {
			return;
		}
		sort( $ids );
		$sent = $this->mail(
			sprintf( '%d paid web orders are not in ERPNext: guard standing back', count( $ids ) ),
			sprintf( "%d paid web orders on %s from the last 7 days are not in ERPNext (more than %d at once). That points to something bigger (Fusion, ERPNext or the connection), so the guard changed nothing.\n\nOrders: #%s\n\nThis email repeats at most once a day while it lasts.", count( $ids ), $this->site, self::MAX_MISSING, implode( ', #', $ids ) )
		);
		if ( $sent ) {
			$this->shop->set_option( self::BREAKER_OPT, $this->now() );
		}
	}

	private function mail( string $subject, string $body ): bool {
		return (bool) call_user_func( $this->mailer, $this->alert_to, $subject, $body . "\n\nERPNext Shipping order sync guard on " . $this->site . "\n" );
	}

	private function order_link( int $id ): string {
		return rtrim( $this->site, '/' ) . '/wp-admin/post.php?post=' . $id . '&action=edit';
	}

	private static function age_words( int $seconds ): string {
		return ( 0 === $seconds % 3600 ) ? ( $seconds / 3600 ) . ' h' : round( $seconds / 60 ) . ' min';
	}
}
