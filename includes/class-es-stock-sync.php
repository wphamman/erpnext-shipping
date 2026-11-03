<?php
defined( 'ABSPATH' ) || exit;

class ES_Stock_Sync {

    const OPTION_STOCK      = 'es_shipping_warehouse_stock';
    const OPTION_LAST_SYNC  = 'es_shipping_stock_last_sync';
    const STALE_THRESHOLD   = 1800; // 30 minutes

    private $erp_url;
    private $erp_key;
    /** @var ES_ERPNext_Client */
    private $client;

    public function __construct( $settings ) {
        $this->erp_url = rtrim( $settings['url'] ?? '', '/' );
        $this->erp_key = $settings['api_key'] ?? '';
        // WP-Cron and AJAX load this class directly without firing
        // woocommerce_shipping_init, so the ES_ERPNext_Client dependency may not be
        // loaded yet. Without this guard, WP-Cron stock sync fatals with a
        // "Class ES_ERPNext_Client not found" Error (uncaught — it is not an Exception),
        // which silently broke scheduled syncs from v1.12.0 onward.
        if ( ! class_exists( 'ES_ERPNext_Client' ) ) {
            require_once ES_SHIPPING_PATH . 'includes/class-es-erpnext-client.php';
        }
        // Stock sync uses a longer timeout than the default client (Bin endpoint can be slow on large catalogues).
        $this->client  = new ES_ERPNext_Client( $settings, 30 );
    }

    /**
     * Build warehouse name → location_id map from configured locations.
     *
     * @return array { 'Warehouse Name - Company' => 'location-id', ... }
     */
    public static function build_warehouse_map() {
        $locations = get_option( 'es_shipping_locations', array() );
        $map = array();
        foreach ( $locations as $loc ) {
            $loc_id = $loc['id'] ?? '';
            if ( empty( $loc_id ) ) {
                continue;
            }
            foreach ( ( $loc['erp_warehouses'] ?? array() ) as $wh ) {
                $wh = trim( $wh );
                if ( ! empty( $wh ) ) {
                    $map[ $wh ] = $loc_id;
                }
            }
        }
        return $map;
    }

    /**
     * Get all configured location IDs.
     *
     * @return array Array of location ID strings.
     */
    public static function get_location_ids() {
        $locations = get_option( 'es_shipping_locations', array() );
        // Exclude collection points — they don't have stock or ship orders.
        $warehouse_locations = array_filter( $locations, function( $loc ) {
            return ( $loc['type'] ?? 'warehouse' ) === 'warehouse';
        } );
        return array_filter( array_column( $warehouse_locations, 'id' ) );
    }

    /**
     * Pull Bin data from ERPNext and store in WordPress options.
     */
    /** @var string Last error message (available after sync() returns false). */
    public $last_error = '';

    public function sync() {
        // Mutex: the cron run, manual "Sync Now", and AJAX can overlap (a full
        // sync can outlast the 15-min interval on slow ERP responses), racing
        // the prev-stock diff in sync_to_slw with spurious deplete/restore
        // writes. One sync at a time; the lock self-expires as a crash guard.
        if ( get_transient( 'es_stock_sync_lock' ) ) {
            $this->last_error = 'Another stock sync is already running.';
            return false;
        }
        set_transient( 'es_stock_sync_lock', time(), 10 * MINUTE_IN_SECONDS );
        try {
            return $this->do_sync();
        } finally {
            delete_transient( 'es_stock_sync_lock' );
        }
    }

    private function do_sync() {
        if ( empty( $this->erp_url ) || empty( $this->erp_key ) ) {
            $this->last_error = 'ERPNext URL or API Key is empty.';
            return false;
        }

        $warehouse_map = self::build_warehouse_map();
        $warehouses    = array_keys( $warehouse_map );
        if ( empty( $warehouses ) ) {
            $this->last_error = 'No ERPNext warehouses configured. Add warehouses to your dispatch locations first.';
            return false;
        }

        $location_ids = array_unique( array_values( $warehouse_map ) );

        $body = $this->client->get( '/api/resource/Bin', array(
            'fields'             => wp_json_encode( array( 'item_code', 'warehouse', 'actual_qty', 'reserved_qty' ) ),
            'filters'            => wp_json_encode( array(
                array( 'warehouse', 'in', $warehouses ),
                array( 'actual_qty', '>', 0 ),
            ) ),
            'limit_page_length'  => 0,
        ) );

        if ( is_wp_error( $body ) ) {
            $this->last_error = $body->get_error_message();
            return false;
        }

        if ( ! isset( $body['data'] ) || ! is_array( $body['data'] ) ) {
            $this->last_error = 'Unexpected response from ERPNext (no "data" key).';
            return false;
        }

        // Build empty stock template from configured locations.
        $empty_stock = array();
        foreach ( $location_ids as $loc_id ) {
            $empty_stock[ $loc_id ] = 0;
        }

        // Build stock map: item_code => { location_id: qty, ... }.
        // Net availability = actual - reserved: stock reserved by submitted
        // Sales Orders is not available for web sale, pickup, or dispatch
        // planning (matches woocommerce_fusion's subtract_reserved_stock).
        $stock = array();
        foreach ( $body['data'] as $bin ) {
            $item      = $bin['item_code'];
            $warehouse = $bin['warehouse'];
            $qty       = floatval( $bin['actual_qty'] ) - floatval( $bin['reserved_qty'] ?? 0 );
            $loc_id    = $warehouse_map[ $warehouse ] ?? null;

            if ( ! $loc_id ) {
                continue;
            }

            if ( ! isset( $stock[ $item ] ) ) {
                $stock[ $item ] = $empty_stock;
            }
            $stock[ $item ][ $loc_id ] += $qty;
        }

        // Depletion is decided on the GLOBAL raw net (sum of actual - reserved
        // across all locations, negatives included) so it matches
        // woocommerce_fusion's stock push exactly. A reservation larger than
        // its own warehouse's stock must consume availability elsewhere too —
        // clamping per location first would resurrect stock Fusion correctly
        // zeroed (v1.12.11 regression). Per-location values are clamped to
        // zero AFTER the global decision, for the SLW display and pickup gate.
        $global_net = array();
        foreach ( $stock as $item => $location_qtys ) {
            $raw = array_sum( $location_qtys );
            if ( $raw <= 0 ) {
                unset( $stock[ $item ] );
                continue;
            }
            $global_net[ $item ] = $raw;
            foreach ( $location_qtys as $loc_id => $qty ) {
                if ( $qty < 0 ) {
                    $stock[ $item ][ $loc_id ] = 0;
                }
            }
        }

        // Get previous stock before overwriting — needed to zero out depleted items in SLW.
        $prev_stock = get_option( self::OPTION_STOCK, array() );

        // Refuse a result that would empty a whole location at once. ERPNext answers
        // a filter that matches nothing (renamed warehouse, or an API user without
        // permission on a warehouse) with an empty list, not an error, and applying
        // it would mark every product stocked there out of stock.
        $vanished = self::vanished_locations( is_array( $prev_stock ) ? $prev_stock : array(), $stock, $location_ids );
        if ( ! empty( $vanished ) ) {
            $this->last_error = sprintf(
                'ERPNext returned no stock for location(s) %s, which held stock at the last sync. Sync refused so products are not marked out of stock. Check the ERPNext warehouse names and the API user\'s warehouse permissions; if a location really is empty, remove its warehouse mapping.',
                implode( ', ', $vanished )
            );
            return false;
        }

        update_option( self::OPTION_STOCK, $stock, false );
        update_option( self::OPTION_LAST_SYNC, time(), false );

        // Write per-location stock to SLW product meta (if SLW is installed).
        $this->sync_to_slw( $stock, $prev_stock, $global_net );

        return count( $stock );
    }

    /**
     * Get stock for an item across all locations.
     *
     * @return array { location_id: qty, ... } or empty array.
     */
    public function get_stock( $item_code ) {
        $stock = get_option( self::OPTION_STOCK, array() );
        return $stock[ $item_code ] ?? array();
    }

    /**
     * Check if stock data is stale (older than 30 min).
     */
    public function is_stale() {
        $last = get_option( self::OPTION_LAST_SYNC, 0 );
        return ( time() - $last ) > self::STALE_THRESHOLD;
    }

    /**
     * Location ID → SLW term_id mapping.
     * Reads from es_shipping_locations option.
     *
     * @return array { 'location-id' => term_id, ... } (only locations with a term_id set)
     */
    public static function get_location_term_map() {
        $locations = get_option( 'es_shipping_locations', array() );
        $map = array();
        foreach ( $locations as $loc ) {
            $loc_id  = $loc['id'] ?? '';
            $term_id = intval( $loc['slw_term_id'] ?? 0 );
            if ( ! empty( $loc_id ) && $term_id > 0 ) {
                $map[ $loc_id ] = $term_id;
            }
        }
        return $map;
    }

    /**
     * Write per-location stock to SLW product meta.
     * Also zeroes out SLW meta for items that dropped to zero stock since the last sync.
     * Skips gracefully if SLW plugin is not installed.
     */
    private function sync_to_slw( $stock, $prev_stock = array(), $global_net = array() ) {
        if ( ! taxonomy_exists( 'location' ) ) {
            return;
        }

        $map = self::get_location_term_map();
        if ( empty( $map ) ) {
            return;
        }

        $term_ids = array_values( $map );
        $updated  = 0;

        // Update items that have stock.
        foreach ( $stock as $item_code => $location_qtys ) {
            $product_id = wc_get_product_id_by_sku( $item_code );
            if ( ! $product_id ) {
                continue;
            }

            // Assign location terms to this product.
            wp_set_object_terms( $product_id, $term_ids, 'location', false );

            // Write per-location stock quantities. ERP stock can be fractional
            // (per-kg items) — intval() previously truncated 0.9 to 0, falsely
            // zeroing location stock and blocking the pickup feasibility gate.
            $total_qty = 0;
            foreach ( $map as $loc_id => $term_id ) {
                $qty = floatval( $location_qtys[ $loc_id ] ?? 0 );
                update_post_meta( $product_id, '_stock_at_' . $term_id, $qty );
                $total_qty += $qty;
            }

            // Restore WC core stock if product was previously depleted.
            // This is the inverse of the depletion path below. The restore
            // quantity is the GLOBAL net (may be lower than the sum of the
            // clamped location displays when another location is
            // over-reserved) so it never exceeds what Fusion would push.
            // Stock + status are set on ONE object and saved once —
            // wc_update_product_stock() on a separate instance followed by
            // saving this (stale) object raced the status write and could
            // leave qty/status inconsistent.
            $restore_qty = floatval( $global_net[ $item_code ] ?? $total_qty );
            $product     = wc_get_product( $product_id );
            if ( $product && $product->managing_stock() && $restore_qty > 0 ) {
                $current_stock = (float) $product->get_stock_quantity();
                if ( $current_stock <= 0 || 'outofstock' === $product->get_stock_status() ) {
                    $product->set_stock_quantity( $restore_qty );
                    $product->set_stock_status( 'instock' );
                    $product->save();
                }
            }

            $updated++;
        }

        // Zero out items that had stock in the previous sync but are now depleted
        // (not present in $stock because ERPNext filter is actual_qty > 0).
        $depleted = array_diff_key( $prev_stock, $stock );
        foreach ( $depleted as $item_code => $old_qtys ) {
            $product_id = wc_get_product_id_by_sku( $item_code );
            if ( ! $product_id ) {
                continue;
            }

            // Zero out all SLW location meta.
            foreach ( $map as $loc_id => $term_id ) {
                update_post_meta( $product_id, '_stock_at_' . $term_id, 0 );
            }

            // Update WC main stock to 0 and mark as out of stock (single
            // object + single save — see note on the restore path above;
            // the old two-instance write left qty=0 with status "instock").
            $product = wc_get_product( $product_id );
            if ( $product && $product->managing_stock() ) {
                $product->set_stock_quantity( 0 );
                $product->set_stock_status( 'outofstock' );
                $product->save();
            }

            $updated++;
        }

        return $updated;
    }

    /**
     * Ensure stock data is reasonably fresh. Sync if stale.
     */
    private function ensure_fresh() {
        if ( $this->is_stale() ) {
            $this->sync();
        }
    }

    /**
     * Fast fulfillment plan — uses cached stock only, never calls ERPNext.
     * If no stock data or locations exist, defaults to the first configured location.
     */
    public function get_fulfillment_plan_fast( $cart_items ) {
        return $this->get_fulfillment_plan_internal( $cart_items, false );
    }

    /**
     * Determine the fulfillment plan for a set of cart items.
     *
     * @param array $cart_items Array of { sku, qty, weight, length, width, height, name }.
     * @return array Fulfillment plan.
     */
    public function get_fulfillment_plan( $cart_items ) {
        return $this->get_fulfillment_plan_internal( $cart_items, true );
    }

    private function get_fulfillment_plan_internal( $cart_items, $allow_sync = true ) {
        if ( $allow_sync ) {
            $this->ensure_fresh();
        }

        $stock        = get_option( self::OPTION_STOCK, array() );
        $location_ids = self::get_location_ids();

        // Fallback: if no locations configured, return single with empty location.
        if ( empty( $location_ids ) ) {
            return array(
                'type'     => 'single',
                'location' => '',
                'items'    => $cart_items,
            );
        }

        // Check which locations can fully fulfill all items.
        $can_fulfill = array();
        foreach ( $location_ids as $loc_id ) {
            $can = true;
            foreach ( $cart_items as $item ) {
                $s   = $stock[ $item['sku'] ] ?? array();
                $qty = floatval( $s[ $loc_id ] ?? 0 );
                if ( $qty < $item['qty'] ) {
                    $can = false;
                    break;
                }
            }
            if ( $can ) {
                $can_fulfill[] = $loc_id;
            }
        }

        // Multiple locations can fulfill — let caller quote all and pick cheapest.
        if ( count( $can_fulfill ) > 1 ) {
            return array(
                'type'      => 'chooseable',
                'locations' => $can_fulfill,
                'items'     => $cart_items,
            );
        }

        // Exactly one location can fulfill.
        if ( count( $can_fulfill ) === 1 ) {
            return array(
                'type'     => 'single',
                'location' => $can_fulfill[0],
                'items'    => $cart_items,
            );
        }

        // No location can fully fulfill — split across locations.
        $shipments = self::assign_split_shipments( $cart_items, $stock, $location_ids );

        // If everything ended up in one location, it's a single shipment.
        if ( count( $shipments ) === 1 ) {
            $loc_id = array_key_first( $shipments );
            return array(
                'type'     => 'single',
                'location' => $loc_id,
                'items'    => $shipments[ $loc_id ],
            );
        }

        return array(
            'type'      => 'split',
            'shipments' => $shipments,
        );
    }

    /**
     * Configured locations that held stock at the last sync but have none now.
     *
     * @param array $prev_stock   item_code => [ location_id => qty ] from the last sync.
     * @param array $stock        The same shape from this sync.
     * @param array $location_ids Locations currently mapped to ERPNext warehouses.
     * @return array Location ids.
     */
    public static function vanished_locations( $prev_stock, $stock, $location_ids ) {
        $vanished = array();
        foreach ( $location_ids as $loc_id ) {
            $had = false;
            foreach ( $prev_stock as $qtys ) {
                if ( is_array( $qtys ) && floatval( $qtys[ $loc_id ] ?? 0 ) > 0 ) {
                    $had = true;
                    break;
                }
            }
            if ( ! $had ) {
                continue;
            }
            $has = false;
            foreach ( $stock as $qtys ) {
                if ( floatval( $qtys[ $loc_id ] ?? 0 ) > 0 ) {
                    $has = true;
                    break;
                }
            }
            if ( ! $has ) {
                $vanished[] = $loc_id;
            }
        }
        return $vanished;
    }

    /**
     * Assign cart items to locations when no single location holds the whole cart.
     *
     * Each item goes to a location with enough stock, preferring the one already
     * holding the most items. An item short everywhere goes to the location with
     * the most of it. An item with no stock anywhere (backorder) is placed last,
     * with the shipment already holding the most items, so it never forces a
     * split on its own; before v1.15.2 it always went to the first location,
     * which split the cart, summed two door rates and removed free shipping.
     *
     * @param array $cart_items   Items with 'sku' and 'qty'.
     * @param array $stock        item_code => [ location_id => qty ].
     * @param array $location_ids Dispatch locations, in priority order.
     * @return array location_id => items (no empty entries).
     */
    public static function assign_split_shipments( $cart_items, $stock, $location_ids ) {
        $shipments = array(); // location_id => array of items
        $unstocked = array();

        foreach ( $cart_items as $item ) {
            $sku       = $item['sku'];
            $s         = $stock[ $sku ] ?? array();
            $candidates = array();

            // Find all locations that can fulfill this item.
            foreach ( $location_ids as $loc_id ) {
                if ( floatval( $s[ $loc_id ] ?? 0 ) >= $item['qty'] ) {
                    $candidates[] = $loc_id;
                }
            }

            if ( count( $candidates ) === 1 ) {
                // Only one location has it.
                $shipments[ $candidates[0] ][] = $item;
            } elseif ( count( $candidates ) > 1 ) {
                // Multiple have it — prefer the one already holding the most items.
                $best     = $candidates[0];
                $best_cnt = count( $shipments[ $best ] ?? array() );
                foreach ( $candidates as $c ) {
                    $cnt = count( $shipments[ $c ] ?? array() );
                    if ( $cnt > $best_cnt ) {
                        $best     = $c;
                        $best_cnt = $cnt;
                    }
                }
                $shipments[ $best ][] = $item;
            } else {
                // No location has enough — pick the one with the most stock for this item.
                $best     = $location_ids[0];
                $best_qty = 0;
                foreach ( $location_ids as $loc_id ) {
                    $q = floatval( $s[ $loc_id ] ?? 0 );
                    if ( $q > $best_qty ) {
                        $best     = $loc_id;
                        $best_qty = $q;
                    }
                }
                if ( $best_qty <= 0 ) {
                    $unstocked[] = $item;
                    continue;
                }
                $shipments[ $best ][] = $item;
            }
        }

        // Backordered items join the shipment holding the most items.
        foreach ( $unstocked as $item ) {
            $best     = $location_ids[0];
            $best_cnt = 0;
            foreach ( $location_ids as $loc_id ) {
                $cnt = count( $shipments[ $loc_id ] ?? array() );
                if ( $cnt > $best_cnt ) {
                    $best     = $loc_id;
                    $best_cnt = $cnt;
                }
            }
            $shipments[ $best ][] = $item;
        }

        // Remove empty entries.
        return array_filter( $shipments );
    }
}
