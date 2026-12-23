<?php
defined( 'ABSPATH' ) || exit;

/**
 * Admin order actions:
 *  - "Open in ERPNext"        (item 1) — meta box link
 *  - "Re-poll courier status" (item 2) — meta box button + AJAX, bulk action
 *  - "Force ERPNext sync"     (item 5) — meta box button + AJAX, row action
 *
 * One meta box ("ERPNext") on the order edit screen contains all three buttons.
 * Row actions on the order list table add the Re-poll and Force-sync shortcuts.
 *
 * AJAX endpoints:
 *  - wp_ajax_es_repoll_order
 *  - wp_ajax_es_force_sync
 *
 * All actions require `manage_woocommerce` cap + nonce.
 */
class ES_Order_Actions {

    /** Per-order force-sync mutex TTL (seconds). Long enough to cover the queued
     *  async job's run; the worker deletes the lock when it finishes. */
    const FORCE_SYNC_LOCK_TTL = 300;
    /** Max orders accepted in a single bulk Re-poll submission. */
    const BULK_REPOLL_LIMIT = 25;
    /** Sleep between per-order polls during bulk action (microseconds). */
    const BULK_REPOLL_SLEEP_US = 200000; // 200ms
    /** Only run the post-failure SO-existence confirmation if the sync POST
     *  returned within this many seconds — leaves headroom for the extra 5s GET
     *  under a host's hard ~30s PHP cap (worst case ~15s POST + 5s GET). A slow
     *  error is treated like a timeout: log immediately, don't risk being killed. */
    const FORCE_SYNC_CONFIRM_MAX_ELAPSED = 15.0;

    public static function init() {
        // Meta box on order edit screen — HPOS-aware screen selection.
        add_action( 'add_meta_boxes', array( __CLASS__, 'register_meta_box' ) );

        // Row actions on the order list — single hook covers HPOS + legacy CPT.
        add_filter( 'woocommerce_admin_order_actions', array( __CLASS__, 'add_row_actions' ), 10, 2 );

        // Bulk action: Re-poll (legacy + HPOS).
        add_filter( 'bulk_actions-edit-shop_order', array( __CLASS__, 'add_bulk_actions' ) );
        add_filter( 'bulk_actions-woocommerce_page_wc-orders', array( __CLASS__, 'add_bulk_actions' ) );
        add_filter( 'handle_bulk_actions-edit-shop_order', array( __CLASS__, 'handle_bulk_repoll' ), 10, 3 );
        add_filter( 'handle_bulk_actions-woocommerce_page_wc-orders', array( __CLASS__, 'handle_bulk_repoll' ), 10, 3 );
        add_action( 'admin_notices', array( __CLASS__, 'bulk_action_admin_notice' ) );

        // AJAX endpoints (used by the meta-box buttons).
        add_action( 'wp_ajax_es_repoll_order', array( __CLASS__, 'ajax_repoll_order' ) );
        add_action( 'wp_ajax_es_force_sync', array( __CLASS__, 'ajax_force_sync' ) );

        // admin-post.php endpoints (used by row actions, which can't carry POST nonces).
        add_action( 'admin_post_es_repoll_row', array( __CLASS__, 'handle_row_repoll' ) );
        add_action( 'admin_post_es_force_sync_row', array( __CLASS__, 'handle_row_force_sync' ) );
        add_action( 'admin_notices', array( __CLASS__, 'row_action_admin_notice' ) );

        // Enqueue JS on order screens.
        add_action( 'admin_enqueue_scripts', array( __CLASS__, 'enqueue_assets' ) );
    }

    // ── Meta box ───────────────────────────────────────────────────────────

    public static function register_meta_box() {
        $screen = wc_get_container()
            ->get( \Automattic\WooCommerce\Internal\DataStores\Orders\CustomOrdersTableController::class )
            ->custom_orders_table_usage_is_enabled()
                ? wc_get_page_screen_id( 'shop-order' )
                : 'shop_order';

        add_meta_box(
            'es-erpnext-actions',
            __( 'ERPNext', 'erpnext-shipping' ),
            array( __CLASS__, 'render_meta_box' ),
            $screen,
            'side',
            'default'
        );
    }

    public static function render_meta_box( $post_or_order ) {
        $order = ( $post_or_order instanceof WP_Post ) ? wc_get_order( $post_or_order->ID ) : $post_or_order;
        if ( ! $order ) {
            return;
        }
        $order_id = $order->get_id();
        // The Sales Order name comes from ERPNext itself (looked up by WooCommerce
        // order id + WooCommerce Server), never guessed from a naming pattern.
        $sync     = ( class_exists( 'ES_Fulfillment_Admin' ) && method_exists( 'ES_Fulfillment_Admin', 'get_sync_state' ) )
            ? ES_Fulfillment_Admin::get_sync_state( $order_id )
            : null;
        $so_name  = ( is_array( $sync ) && ! empty( $sync['so_name'] ) ) ? (string) $sync['so_name'] : '';
        $erp_url  = self::resolve_erp_url();
        $erp_link = ( $erp_url && '' !== $so_name ) ? trailingslashit( $erp_url ) . 'app/sales-order/' . rawurlencode( $so_name ) : '';

        $nonce = wp_create_nonce( 'es_order_actions_' . $order_id );
        ?>
        <p style="margin-top:0;">
            <strong><?php esc_html_e( 'Sales Order:', 'erpnext-shipping' ); ?></strong>
            <?php if ( '' !== $so_name ) : ?>
                <code><?php echo esc_html( $so_name ); ?></code>
            <?php else : ?>
                <em><?php esc_html_e( 'not found in ERPNext', 'erpnext-shipping' ); ?></em>
            <?php endif; ?>
        </p>
        <?php
        // Authoritative live ERP-sync state (does this order actually exist in
        // ERPNext right now?). A stale "sync failed" note from an earlier
        // Force-Sync can no longer mislead — the panel reflects current ERP reality.
        // Cached 5 min in a transient, so a warm cache costs nothing.
        if ( is_array( $sync ) ) :
                ?>
                <p style="margin-top:0;">
                    <strong><?php esc_html_e( 'ERP sync:', 'erpnext-shipping' ); ?></strong>
                    <span title="<?php echo esc_attr( $sync['title'] ?? '' ); ?>"><?php
                        echo esc_html( trim( ( $sync['marker'] ?? '—' ) . ' ' . ( $sync['title'] ?? '' ) ) );
                    ?></span>
                </p>
                <?php
        endif;
        ?>
        <?php if ( $erp_link ) : ?>
            <p>
                <a href="<?php echo esc_url( $erp_link ); ?>" target="_blank" rel="noopener" class="button button-secondary" style="width:100%;text-align:center;">
                    <?php esc_html_e( 'Open in ERPNext', 'erpnext-shipping' ); ?>
                </a>
            </p>
        <?php elseif ( ! self::resolve_erp_url() ) : ?>
            <p><em><?php esc_html_e( 'Configure ERPNext URL in shipping method settings to enable the open link.', 'erpnext-shipping' ); ?></em></p>
        <?php endif; ?>
        <p>
            <button type="button" class="button button-secondary es-action-repoll" style="width:100%;"
                data-order-id="<?php echo esc_attr( $order_id ); ?>"
                data-nonce="<?php echo esc_attr( $nonce ); ?>">
                <?php esc_html_e( 'Re-poll Courier', 'erpnext-shipping' ); ?>
            </button>
        </p>
        <p>
            <button type="button" class="button button-secondary es-action-force-sync" style="width:100%;"
                data-order-id="<?php echo esc_attr( $order_id ); ?>"
                data-nonce="<?php echo esc_attr( $nonce ); ?>">
                <?php esc_html_e( 'Force ERPNext Sync', 'erpnext-shipping' ); ?>
            </button>
        </p>
        <div class="es-action-result" style="font-size:12px;color:#555;"></div>
        <?php
    }

    // ── Row actions ────────────────────────────────────────────────────────

    public static function add_row_actions( $actions, $order ) {
        if ( ! current_user_can( 'manage_woocommerce' ) || ! ( $order instanceof WC_Order ) ) {
            return $actions;
        }
        $order_id = $order->get_id();

        // Each action is a real admin-post.php URL with its own nonce, so the
        // browser navigates server-side and we handle the action there.
        $actions['es_repoll'] = array(
            'url'    => wp_nonce_url(
                add_query_arg(
                    array( 'action' => 'es_repoll_row', 'order_id' => $order_id ),
                    admin_url( 'admin-post.php' )
                ),
                'es_row_repoll_' . $order_id
            ),
            'name'   => __( 'Re-poll Courier', 'erpnext-shipping' ),
            'action' => 'es-action-repoll-row',
        );
        $actions['es_force_sync'] = array(
            'url'    => wp_nonce_url(
                add_query_arg(
                    array( 'action' => 'es_force_sync_row', 'order_id' => $order_id ),
                    admin_url( 'admin-post.php' )
                ),
                'es_row_force_sync_' . $order_id
            ),
            'name'   => __( 'Force ERPNext Sync', 'erpnext-shipping' ),
            'action' => 'es-action-force-sync-row',
        );
        return $actions;
    }

    /**
     * Where to send the user back to after a row-action invocation.
     */
    private static function row_action_redirect_target( $order_id ) {
        $referer = wp_get_referer();
        if ( ! $referer ) {
            return admin_url( 'edit.php?post_type=shop_order' );
        }
        return $referer;
    }

    public static function handle_row_repoll() {
        $order_id = intval( $_GET['order_id'] ?? 0 );
        if ( ! current_user_can( 'manage_woocommerce' ) ) {
            wp_die( 'Permission denied.', '', array( 'response' => 403 ) );
        }
        check_admin_referer( 'es_row_repoll_' . $order_id );

        $order = wc_get_order( $order_id );
        if ( ! $order ) {
            wp_die( 'Order not found.', '', array( 'response' => 404 ) );
        }
        $r = ES_Fulfillment_Cron::poll_single_order( $order );
        $msg = ( null === $r )
            ? sprintf( 'no-tracking-%d', $order_id )
            : sprintf( 'repoll-done-%d-%d', $order_id, ! empty( $r['had_failure'] ) ? 1 : 0 );

        wp_safe_redirect( add_query_arg( 'es_row_msg', $msg, self::row_action_redirect_target( $order_id ) ) );
        exit;
    }

    public static function handle_row_force_sync() {
        $order_id = intval( $_GET['order_id'] ?? 0 );
        if ( ! current_user_can( 'manage_woocommerce' ) ) {
            wp_die( 'Permission denied.', '', array( 'response' => 403 ) );
        }
        check_admin_referer( 'es_row_force_sync_' . $order_id );

        $status = self::enqueue_force_sync( $order_id );
        $map    = array(
            'busy'    => 'force-busy',
            'noerp'   => 'force-noerp',
            'noqueue' => 'force-fail',
            'queued'  => 'force-queued',
        );
        $code = $map[ $status ] ?? 'force-queued';
        wp_safe_redirect( add_query_arg( 'es_row_msg', $code . '-' . $order_id, self::row_action_redirect_target( $order_id ) ) );
        exit;
    }

    public static function row_action_admin_notice() {
        $msg = sanitize_text_field( $_GET['es_row_msg'] ?? '' );
        if ( '' === $msg ) {
            return;
        }
        // Message format: {prefix}-{order_id} or {prefix}-{order_id}-{flag}
        // where {prefix} is one of: repoll-done, no-tracking, force-ok, force-fail, force-busy, force-noerp.
        $known = array(
            'repoll-done' => 'repoll',
            'no-tracking' => 'noTracking',
            'force-ok'     => 'forceOk',
            'force-fail'   => 'forceFail',
            'force-busy'   => 'forceBusy',
            'force-noerp'  => 'forceNoErp',
            'force-queued' => 'forceQueued',
        );
        $matched_prefix = null;
        foreach ( array_keys( $known ) as $p ) {
            if ( 0 === strpos( $msg, $p . '-' ) ) {
                $matched_prefix = $p;
                break;
            }
        }
        if ( ! $matched_prefix ) {
            return;
        }
        $tail     = substr( $msg, strlen( $matched_prefix ) + 1 );
        $tail_p   = explode( '-', $tail );
        $order_id = intval( $tail_p[0] ?? 0 );
        $flag     = intval( $tail_p[1] ?? 0 );

        switch ( $matched_prefix ) {
            case 'repoll-done':
                $class = $flag ? 'notice-warning' : 'notice-success';
                $text  = sprintf(
                    /* translators: %d order id, %s suffix */
                    __( 'Order #%1$d re-polled%2$s.', 'erpnext-shipping' ),
                    $order_id,
                    $flag ? __( ' (with API errors)', 'erpnext-shipping' ) : ''
                );
                break;
            case 'no-tracking':
                $class = 'notice-info';
                $text  = sprintf( __( 'Order #%d has no tracking items to poll.', 'erpnext-shipping' ), $order_id );
                break;
            case 'force-ok':
                $class = 'notice-success';
                $text  = sprintf( __( 'ERPNext sync requested for order #%d.', 'erpnext-shipping' ), $order_id );
                break;
            case 'force-fail':
                $class = 'notice-error';
                $text  = sprintf( __( 'ERPNext sync failed for order #%d. Check Diagnostics tab for details.', 'erpnext-shipping' ), $order_id );
                break;
            case 'force-busy':
                $class = 'notice-warning';
                $text  = sprintf( __( 'A force-sync for order #%d is already in progress.', 'erpnext-shipping' ), $order_id );
                break;
            case 'force-noerp':
                $class = 'notice-error';
                $text  = __( 'ERPNext credentials are not configured.', 'erpnext-shipping' );
                break;
            case 'force-queued':
                $class = 'notice-info';
                $text  = sprintf( __( 'ERPNext sync queued for order #%d — the result will appear in the order notes shortly.', 'erpnext-shipping' ), $order_id );
                break;
            default:
                return;
        }
        echo '<div class="notice ' . esc_attr( $class ) . ' is-dismissible"><p>' . esc_html( $text ) . '</p></div>';
    }

    // ── Bulk action: Re-poll ───────────────────────────────────────────────

    public static function add_bulk_actions( $actions ) {
        if ( current_user_can( 'manage_woocommerce' ) ) {
            $actions['es_bulk_repoll'] = __( 'Re-poll Courier Status', 'erpnext-shipping' );
        }
        return $actions;
    }

    public static function handle_bulk_repoll( $redirect, $action, $ids ) {
        if ( 'es_bulk_repoll' !== $action ) {
            return $redirect;
        }
        if ( ! current_user_can( 'manage_woocommerce' ) ) {
            return $redirect;
        }
        $ids = array_map( 'intval', (array) $ids );
        if ( count( $ids ) > self::BULK_REPOLL_LIMIT ) {
            return add_query_arg(
                array(
                    'es_bulk_repoll_error' => 'too_many',
                    'es_bulk_repoll_count' => count( $ids ),
                ),
                $redirect
            );
        }

        $tokens = ES_Fulfillment_Cron::resolve_tokens();
        $processed = 0;
        $errors    = 0;
        foreach ( $ids as $id ) {
            $order = wc_get_order( $id );
            if ( ! $order ) {
                continue;
            }
            $r = ES_Fulfillment_Cron::poll_single_order( $order, $tokens['tcg'], $tokens['mds'] );
            if ( null === $r ) {
                continue;
            }
            $processed++;
            if ( $r['had_failure'] ) {
                $errors++;
            }
            // Rate-limit between orders to avoid hammering carrier APIs.
            usleep( self::BULK_REPOLL_SLEEP_US );
        }

        return add_query_arg(
            array(
                'es_bulk_repoll_done'   => $processed,
                'es_bulk_repoll_errors' => $errors,
            ),
            $redirect
        );
    }

    public static function bulk_action_admin_notice() {
        if ( ! empty( $_GET['es_bulk_repoll_error'] ) && 'too_many' === $_GET['es_bulk_repoll_error'] ) {
            $n = intval( $_GET['es_bulk_repoll_count'] ?? 0 );
            echo '<div class="notice notice-error is-dismissible"><p>';
            printf(
                esc_html__( 'Re-poll Courier: selected %d orders, but the bulk action is capped at %d. Process in smaller batches.', 'erpnext-shipping' ),
                $n,
                self::BULK_REPOLL_LIMIT
            );
            echo '</p></div>';
            return;
        }
        if ( isset( $_GET['es_bulk_repoll_done'] ) ) {
            $done   = intval( $_GET['es_bulk_repoll_done'] );
            $errors = intval( $_GET['es_bulk_repoll_errors'] ?? 0 );
            $class  = $errors > 0 ? 'notice-warning' : 'notice-success';
            echo '<div class="notice ' . esc_attr( $class ) . ' is-dismissible"><p>';
            printf(
                esc_html__( 'Re-poll Courier: processed %d orders (%d with API errors).', 'erpnext-shipping' ),
                $done,
                $errors
            );
            echo '</p></div>';
        }
    }

    // ── AJAX: Re-poll ──────────────────────────────────────────────────────

    public static function ajax_repoll_order() {
        $order_id = intval( $_POST['order_id'] ?? 0 );
        $nonce    = $_POST['nonce'] ?? '';

        if ( ! current_user_can( 'manage_woocommerce' ) ) {
            wp_send_json_error( array( 'message' => 'Permission denied.' ), 403 );
        }
        if ( ! wp_verify_nonce( $nonce, 'es_order_actions_' . $order_id ) ) {
            wp_send_json_error( array( 'message' => 'Invalid nonce.' ), 400 );
        }

        $order = wc_get_order( $order_id );
        if ( ! $order ) {
            wp_send_json_error( array( 'message' => 'Order not found.' ), 404 );
        }

        $result = ES_Fulfillment_Cron::poll_single_order( $order );
        if ( null === $result ) {
            wp_send_json_success( array( 'message' => __( 'No tracking items on this order.', 'erpnext-shipping' ) ) );
        }

        $parts = array();
        foreach ( $result['per_provider'] as $slug => $stats ) {
            $parts[] = sprintf( '%s: %d ok, %d fail', $slug, $stats['successes'], $stats['failures'] );
        }
        wp_send_json_success( array(
            'message' => sprintf(
                /* translators: %s = per-provider counts */
                __( 'Polled. %s', 'erpnext-shipping' ),
                implode( ' · ', $parts )
            ),
            'had_failure' => $result['had_failure'],
        ) );
    }

    // ── AJAX: Force ERPNext sync ───────────────────────────────────────────

    public static function ajax_force_sync() {
        $order_id = intval( $_POST['order_id'] ?? 0 );
        $nonce    = $_POST['nonce'] ?? '';

        if ( ! current_user_can( 'manage_woocommerce' ) ) {
            wp_send_json_error( array( 'message' => 'Permission denied.' ), 403 );
        }
        if ( ! wp_verify_nonce( $nonce, 'es_order_actions_' . $order_id ) ) {
            wp_send_json_error( array( 'message' => 'Invalid nonce.' ), 400 );
        }

        $status = self::enqueue_force_sync( $order_id );
        switch ( $status ) {
            case 'busy':
                wp_send_json_error( array(
                    'message' => __( 'A force-sync for this order is already in progress.', 'erpnext-shipping' ),
                ), 429 );
                break;
            case 'noerp':
                wp_send_json_error( array(
                    'message' => __( 'ERPNext credentials are not configured in shipping method settings.', 'erpnext-shipping' ),
                ), 500 );
                break;
            case 'noqueue':
                wp_send_json_error( array(
                    'message' => __( 'Could not queue the sync (scheduler unavailable). Try again shortly.', 'erpnext-shipping' ),
                ), 500 );
                break;
            case 'queued':
            default:
                wp_send_json_success( array(
                    'message' => sprintf(
                        /* translators: %d = order id */
                        __( 'Sync queued for order #%d — it runs in the background; the result is recorded in the order notes.', 'erpnext-shipping' ),
                        $order_id
                    ),
                ) );
        }
    }

    /**
     * Queue an async ERPNext sync for one order. The actual (slow) sync runs in
     * run_force_sync_job() off the HTTP request, so it can never hit the host's
     * 30s PHP time limit — which was killing the previous synchronous button and
     * returning a non-JSON 5xx ("Request failed") even though ERPNext still
     * completed the sync.
     *
     * @return string One of: 'busy' | 'noerp' | 'queued' | 'noqueue'.
     */
    private static function enqueue_force_sync( $order_id, $origin = '' ) {
        $order_id = intval( $order_id );
        // A person's click keeps the original one-argument job; the order sync
        // guard's job carries its origin so the worker re-checks eligibility.
        $job_args = ( 'guard' === $origin ) ? array( $order_id, 'guard' ) : array( $order_id );
        $lock_key = 'es_force_sync_lock_' . $order_id;

        if ( get_transient( $lock_key ) ) {
            return 'busy';
        }
        // Cheap, no-HTTP credentials check so we can fail fast with a clear message.
        if ( ! ES_ERPNext_Client::from_settings( 30 ) ) {
            return 'noerp';
        }
        set_transient( $lock_key, time(), self::FORCE_SYNC_LOCK_TTL );

        if ( function_exists( 'as_enqueue_async_action' ) ) {
            // as_enqueue_async_action() returns 0 on a scheduling error — don't
            // report "queued" (with a held lock + no job) if the enqueue failed.
            $action_id = as_enqueue_async_action( 'es_force_sync_job', $job_args, 'erpnext-shipping' );
            if ( $action_id ) {
                return 'queued';
            }
            delete_transient( $lock_key );
            return 'noqueue';
        }
        // Fallback: WP-Cron single event, nudged to run promptly.
        if ( wp_schedule_single_event( time() + 1, 'es_force_sync_job', $job_args ) ) {
            if ( function_exists( 'spawn_cron' ) ) {
                spawn_cron();
            }
            return 'queued';
        }
        delete_transient( $lock_key );
        return 'noqueue';
    }

    /**
     * Queue the Force ERPNext Sync job for an order (used by the order sync
     * guard, v1.16.0). Same job, lock and notes as the button.
     *
     * @return string 'busy' | 'noerp' | 'queued' | 'noqueue'
     */
    public static function queue_force_sync( $order_id ) {
        return self::enqueue_force_sync( $order_id, 'guard' );
    }

    /**
     * Background worker (Action Scheduler async action, or WP-Cron fallback).
     * Runs the slow ERPNext sync away from the HTTP request and records the
     * outcome on the order as a note + meta. Registered in erpnext-shipping.php
     * outside the is_admin() gate so the cron/loopback queue runner can find it.
     */
    public static function run_force_sync_job( $order_id, $origin = '' ) {
        $order_id = intval( $order_id );
        $lock_key = 'es_force_sync_lock_' . $order_id;

        // Best-effort: lift the time limit for this background run. On hosts that
        // disable set_time_limit (e.g. shared LiteSpeed with a hard 30s cap) this
        // is a no-op — so the ERP client timeout below is deliberately kept UNDER
        // 30s, guaranteeing wp_remote_post returns a graceful timeout (lock release
        // + "sent — verify" note) before PHP would kill the process mid-call. The
        // Fusion sync completes on the ERP side regardless of whether we wait.
        if ( function_exists( 'set_time_limit' ) ) {
            @set_time_limit( 0 );
        }

        // A guard-queued job first spends up to 5 s on its own check, so its sync
        // call gets 20 s: the two together stay at the same 25 s.
        $client = ES_ERPNext_Client::from_settings( 'guard' === $origin ? 20 : 25 );
        if ( ! $client ) {
            delete_transient( $lock_key );
            self::log_force_sync_result( $order_id, false, __( 'ERPNext credentials are not configured.', 'erpnext-shipping' ) );
            return;
        }

        // v1.16.0: a sync the order sync guard queued (origin 'guard') re-checks,
        // at run time, that the guard is still on and the order is still paid.
        // A person's Force Sync click is never second-guessed.
        $started_at = microtime( true );
        $guard_skip = ( 'guard' === $origin ) ? self::guard_job_should_skip( $order_id ) : '';
        if ( '' !== $guard_skip ) {
            // Lock left alone: it may by now belong to a person's newer click
            // (it expires on its own after FORCE_SYNC_LOCK_TTL).
            $o = wc_get_order( $order_id );
            if ( $o ) {
                $why = 'Order sync guard: queued ERPNext sync skipped; ' . $guard_skip . '.';
                // The try still counts (after 3 a person is told); the email then quotes this reason.
                $o->update_meta_data( ES_Order_Sync_Guard::META_WHY, $why );
                $o->save_meta_data();
                $o->add_order_note( $why );
            }
            return;
        }

        // Sync by the WooCommerce order reference ("{server}~{id}"), not by a Sales
        // Order name: Fusion then finds the order's existing SO itself (by
        // woocommerce_id + woocommerce_server) and updates it, or CREATES it when the
        // order never reached ERPNext — the case Force Sync exists for. (Syncing by
        // sales_order_name 404s for a missing SO.) Verified against Fusion v1.17.2
        // on 2026-12-03: a re-run on an existing order updated it, no duplicate.
        $order_ref = self::woocommerce_order_ref( $order_id );
        $result    = $client->post(
            '/api/method/woocommerce_fusion.tasks.sync_sales_orders.run_sales_order_sync',
            array( 'woocommerce_order_name' => $order_ref )
        );
        $elapsed = microtime( true ) - $started_at;
        // Fusion answers with the synced [Sales Order, WooCommerce Order] docs; name
        // the SO from that so the note needs no extra ERP call.
        $so_name = is_wp_error( $result ) ? '' : self::so_name_from_sync_response( $result );
        if ( '' === $so_name ) {
            /* translators: %d = order id */
            $so_name = sprintf( __( 'order #%d', 'erpnext-shipping' ), $order_id );
        }

        // Hold the per-order lock through confirmation AND result logging — not
        // just the POST — so a second click/worker cannot start a competing sync
        // during the extra confirmation GET and race the note/meta writes (older
        // job overwriting the newer job's outcome). `finally` guarantees release
        // even if logging throws; the 300s lock TTL is only a backstop.
        try {
            $is_error = is_wp_error( $result );
            $err      = $is_error ? $result->get_error_message() : '';
            // A WP-side timeout does NOT mean ERPNext failed — once the request is
            // received, the Fusion sync usually completes there regardless.
            $timed_out = $is_error && ( false !== stripos( $err, 'timed out' ) || false !== stripos( $err, 'cURL error 28' ) );

            // On a FAST failure (e.g. a 404/500 returned quickly, or Fusion's
            // concurrent-modification race), a Sales Order for this order may already
            // be present — in which case a bare "sync failed" note is misleading.
            // Confirm existence with a SHORT-timeout client so this can never push the
            // worker past the host's hard ~30s PHP limit. We gate on BOTH the timeout
            // flag AND the measured elapsed time: a slow error (POST that dawdled near
            // its 25s cap before failing) has no budget left for the extra GET, so we
            // skip it and log the failure immediately rather than risk PHP killing the
            // worker before it records any outcome. Existence only downgrades the
            // failure to an indeterminate "verify" note, NEVER to an unconditional
            // success — a present SO does not prove THIS force-sync's changes landed.
            $so_exists = false;
            if ( $is_error && ! $timed_out && $elapsed < self::FORCE_SYNC_CONFIRM_MAX_ELAPSED ) {
                $confirm_client = ES_ERPNext_Client::from_settings( 5 );
                $found          = $confirm_client ? self::find_sales_order( $confirm_client, $order_id ) : null;
                if ( is_array( $found ) ) {
                    $so_exists = true;
                    $so_name   = (string) ( $found['name'] ?? $so_name );
                }
            }

            $outcome = self::decide_force_sync_outcome( $is_error, $timed_out, $so_exists, $so_name, $err );
            self::log_force_sync_result( $order_id, $outcome['ok'], $outcome['message'] );

            // This order's ERP-sync state may have just changed — drop both indicator
            // caches (the id-keyed orders-list column and the name-scoped metabox
            // accessor) so they re-check against ERPNext on next render instead of
            // showing a stale marker for up to 5 minutes.
            delete_transient( 'es_sync_state_' . $order_id );
            delete_transient( 'es_sync_state_so2_' . $order_id );
        } finally {
            delete_transient( $lock_key );
        }
    }

    /** For a job the order sync guard queued: '' to go ahead, else the reason to skip. */
    private static function guard_job_should_skip( $order_id ) {
        $order = wc_get_order( $order_id );
        if ( ! $order ) {
            return 'the order no longer exists';
        }
        require_once __DIR__ . '/class-es-order-sync-guard-wp.php';
        if ( ! ES_Order_Sync_Guard_WP::enabled() ) {
            return 'the guard has been switched off';
        }
        if ( ! ES_WP_Order_Guard_Shop::is_paid( $order ) ) {
            return 'the order is no longer paid (' . $order->get_status() . ')';
        }
        $mismatch = ES_Order_Sync_Guard_WP::config_mismatch();
        if ( '' !== $mismatch ) {
            return $mismatch;
        }
        $check = ES_ERPNext_Client::from_settings( 5 );
        $sync  = $check ? ( new ES_WP_Order_Guard_ERP( $check ) )->sync_enabled( self::woocommerce_server_name() ) : null;
        if ( true !== $sync ) {
            return null === $sync ? 'ERPNext could not be read to confirm Fusion sync is on' : 'Fusion sync is paused for this site';
        }
        return '';
    }

    /**
     * Decide the force-sync outcome (status + human note) from the ERP call
     * result and a confirmation of whether a Sales Order for the order exists.
     * Pure — touches only i18n/sprintf — so it is directly unit-testable.
     *
     * Note: a present Sales Order after an errored request is INDETERMINATE, not
     * success — existence proves the order is in ERPNext, not that THIS force-sync's
     * requested changes landed (the POST may have failed mid-update). We therefore
     * flag it for verification (ok=null) rather than claim success (ok=true).
     *
     * @param bool   $is_error  The sync POST returned a WP_Error.
     * @param bool   $timed_out The error looked like a WP-side timeout.
     * @param bool   $so_exists A Sales Order for this order was confirmed in ERPNext.
     * @param string $so_name   Sales Order name, or an "order #id" label when unknown (for the message).
     * @param string $err       Error message (for the note).
     * @return array{ok: bool|null, message: string} ok: true=success, false=failure, null=indeterminate/verify.
     */
    public static function decide_force_sync_outcome( $is_error, $timed_out, $so_exists, $so_name, $err = '' ) {
        if ( ! $is_error ) {
            return array(
                'ok'      => true,
                /* translators: %s = Sales Order name */
                'message' => sprintf( __( 'ERPNext sync completed for %s.', 'erpnext-shipping' ), $so_name ),
            );
        }
        if ( $so_exists ) {
            return array(
                'ok'      => null,
                /* translators: 1: Sales Order name, 2: error message */
                'message' => sprintf( __( 'ERPNext sync reported an error for %1$s (%2$s), but a matching Sales Order exists — verify it reflects the latest order changes.', 'erpnext-shipping' ), $so_name, $err ),
            );
        }
        if ( $timed_out ) {
            return array(
                'ok'      => null,
                /* translators: %s = Sales Order name */
                'message' => sprintf( __( 'ERPNext sync request sent for %s, but the response timed out — verify the Sales Order in ERPNext.', 'erpnext-shipping' ), $so_name ),
            );
        }
        return array(
            'ok'      => false,
            /* translators: 1: Sales Order name, 2: error message */
            'message' => sprintf( __( 'ERPNext sync failed for %1$s: %2$s', 'erpnext-shipping' ), $so_name, $err ),
        );
    }

    /**
     * Record a force-sync outcome on the order (private note + meta) so the
     * result of the async job is visible from the order screen.
     *
     * @param int         $order_id Order ID.
     * @param bool|null   $ok       true = success, false = failure, null = sent/indeterminate.
     * @param string      $message  Human-readable note.
     */
    private static function log_force_sync_result( $order_id, $ok, $message ) {
        $order = wc_get_order( $order_id );
        if ( ! $order ) {
            return;
        }
        $order->add_order_note( $message );
        $order->update_meta_data( '_es_last_force_sync', array(
            'time'    => time(),
            'status'  => ( true === $ok ) ? 'ok' : ( ( null === $ok ) ? 'sent' : 'fail' ),
            'message' => $message,
        ) );
        $order->save();
    }

    // ── Helpers ────────────────────────────────────────────────────────────

    /**
     * The WooCommerce Server name ERPNext/Fusion uses for THIS site — the name of
     * its `WooCommerce Server` record, which is the site's domain (e.g.
     * `www.cactuscraft.co.za`, `wholesale.cactuscraft.co.za`). Taken from the
     * optional `erp_woocommerce_server` setting, else this site's home URL host.
     * Filterable via `es_erp_woocommerce_server`.
     */
    public static function woocommerce_server_name() {
        $name = self::normalise_server_name( self::resolve_setting( 'erp_woocommerce_server' ), home_url() );
        return (string) apply_filters( 'es_erp_woocommerce_server', $name );
    }

    /**
     * Pure: reduce a setting value or URL to a bare lowercase host. An empty
     * override falls back to the home URL. Returns '' when no host can be read.
     */
    public static function normalise_server_name( $override, $home_url ) {
        $value = trim( (string) $override );
        if ( '' === $value ) {
            $value = trim( (string) $home_url );
        }
        if ( '' === $value ) {
            return '';
        }
        if ( false === strpos( $value, '://' ) ) {
            $value = 'http://' . $value;
        }
        $host = parse_url( $value, PHP_URL_HOST );
        return is_string( $host ) ? strtolower( rtrim( $host, '.' ) ) : '';
    }

    /**
     * Fusion's reference for a WooCommerce order: "{server}~{order id}".
     */
    public static function woocommerce_order_ref( $order_id ) {
        return self::woocommerce_server_name() . '~' . intval( $order_id );
    }

    /**
     * Pure: query args for "the Sales Orders of these WooCommerce orders on this
     * server". Scoped by woocommerce_server because retail and wholesale share one
     * ERPNext and their order ids can overlap. Cancelled SOs (docstatus 2) are
     * excluded, so an amended order (`WEB1-30976-1`) resolves to its live
     * amendment. Newest first, so the first row per order id wins.
     *
     * Why not a name pattern: Fusion stopped zero-padding SO names around
     * 2026-09-01 (`WEB1-030735` → `WEB1-31374`), which silently broke every
     * name-based lookup. ERPNext's own woocommerce_id is the stable key.
     *
     * @param int[]  $order_ids
     * @param string $server
     * @return array
     */
    public static function sales_order_query( array $order_ids, $server ) {
        return array(
            'fields'            => json_encode( array( 'name', 'woocommerce_id', 'woocommerce_status', 'modified' ) ),
            'filters'           => json_encode( array(
                array( 'woocommerce_server', '=', (string) $server ),
                array( 'woocommerce_id', 'in', array_values( array_map( 'strval', array_map( 'intval', $order_ids ) ) ) ),
                array( 'docstatus', '!=', 2 ),
            ) ),
            'order_by'          => 'creation desc',
            'limit_page_length' => 0,
        );
    }

    /**
     * Pure: index Sales Order rows by woocommerce_id, keeping the first row per id
     * (rows arrive newest first — see sales_order_query()).
     *
     * @param array $rows
     * @return array<int,array>
     */
    public static function index_sales_orders( $rows ) {
        $by_id = array();
        foreach ( (array) $rows as $row ) {
            if ( ! is_array( $row ) ) {
                continue;
            }
            $wid = intval( $row['woocommerce_id'] ?? 0 );
            if ( $wid > 0 && ! isset( $by_id[ $wid ] ) ) {
                $by_id[ $wid ] = $row;
            }
        }
        return $by_id;
    }

    /**
     * Find this order's Sales Order in ERPNext by woocommerce_id + this site's
     * WooCommerce Server.
     *
     * @param ES_ERPNext_Client $client
     * @param int               $order_id
     * @return array|null|WP_Error The SO row, null when there is none, WP_Error when ERPNext can't be read.
     */
    public static function find_sales_order( $client, $order_id ) {
        $server = self::woocommerce_server_name();
        if ( '' === $server ) {
            return new WP_Error( 'es_no_woocommerce_server', 'Could not work out this site\'s WooCommerce Server name.' );
        }
        $body = $client->get( '/api/resource/Sales Order', self::sales_order_query( array( $order_id ), $server ) );
        if ( is_wp_error( $body ) ) {
            return $body;
        }
        $by_id = self::index_sales_orders( isset( $body['data'] ) && is_array( $body['data'] ) ? $body['data'] : array() );
        return $by_id[ intval( $order_id ) ] ?? null;
    }

    /**
     * Pure: the Sales Order name from a run_sales_order_sync response. Fusion
     * returns `message` = [Sales Order doc, WooCommerce Order doc]. '' if absent.
     *
     * @param mixed $body Decoded response.
     * @return string
     */
    public static function so_name_from_sync_response( $body ) {
        $docs = ( is_array( $body ) && isset( $body['message'] ) ) ? $body['message'] : null;
        if ( ! is_array( $docs ) ) {
            return '';
        }
        if ( isset( $docs['doctype'] ) ) {
            $docs = array( $docs );
        }
        foreach ( $docs as $doc ) {
            if ( is_array( $doc ) && 'Sales Order' === ( $doc['doctype'] ?? '' ) && ! empty( $doc['name'] ) && is_string( $doc['name'] ) ) {
                return $doc['name'];
            }
        }
        return '';
    }

    /**
     * Read one key from the first shipping-method instance that has it set
     * (same resolution pattern as resolve_erp_url). '' when none does.
     */
    public static function resolve_setting( $key ) {
        global $wpdb;
        $rows = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT option_value FROM {$wpdb->options} WHERE option_name LIKE %s",
                'woocommerce_erpnext_shipping_%_settings'
            )
        );
        foreach ( (array) $rows as $row ) {
            $opts = maybe_unserialize( $row->option_value );
            if ( is_array( $opts ) && ! empty( $opts[ $key ] ) && is_string( $opts[ $key ] ) ) {
                return $opts[ $key ];
            }
        }
        return '';
    }

    /**
     * Pull the ERPNext URL from any shipping-method instance settings.
     */
    public static function resolve_erp_url() {
        global $wpdb;
        $rows = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT option_value FROM {$wpdb->options} WHERE option_name LIKE %s",
                'woocommerce_erpnext_shipping_%_settings'
            )
        );
        foreach ( $rows as $row ) {
            $opts = maybe_unserialize( $row->option_value );
            if ( is_array( $opts ) && ! empty( $opts['erp_url'] ) ) {
                return rtrim( $opts['erp_url'], '/' );
            }
        }
        return '';
    }

    // ── Assets ─────────────────────────────────────────────────────────────

    public static function enqueue_assets( $hook ) {
        // Limit to order-related screens.
        $screen = get_current_screen();
        if ( ! $screen ) {
            return;
        }
        $order_screens = array( 'shop_order', 'edit-shop_order', 'woocommerce_page_wc-orders' );
        if ( ! in_array( $screen->id, $order_screens, true ) ) {
            return;
        }
        wp_enqueue_script(
            'es-order-actions',
            plugins_url( 'assets/js/es-order-actions.js', ES_SHIPPING_PATH . 'erpnext-shipping.php' ),
            array( 'jquery' ),
            ES_SHIPPING_VERSION,
            true
        );
        wp_localize_script( 'es-order-actions', 'esOrderActions', array(
            'ajaxurl' => admin_url( 'admin-ajax.php' ),
        ) );
    }
}
