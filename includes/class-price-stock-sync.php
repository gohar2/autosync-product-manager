<?php
/**
 * Price Stock Sync Class
 *
 * Handles price and stock synchronization for external cron runners and public endpoints.
 * Only updates price and stock when price_stock_hash changes
 *
 * @package AutoSync_Product_Manager
 * @since 0.1.0
 */

// Exit if accessed directly
if (!defined('ABSPATH')) {
    exit;
}

require_once ASM_PLUGIN_DIR . 'includes/class-logger.php';
require_once ASM_PLUGIN_DIR . 'includes/class-brand-manager.php';
require_once ASM_PLUGIN_DIR . 'includes/class-api-client.php';
require_once ASM_PLUGIN_DIR . 'includes/class-hash-manager.php';
require_once ASM_PLUGIN_DIR . 'includes/class-hash-generator.php';
require_once ASM_PLUGIN_DIR . 'includes/class-sync-status-manager.php';
require_once ASM_PLUGIN_DIR . 'includes/class-cron-lock-log.php';

class ASM_Price_Stock_Sync {

    /**
     * Legacy WordPress cron hook name, kept only to clear old scheduled events.
     */
    const CRON_HOOK = 'asm_price_stock_sync_cron';

    /**
     * Block reasons (stored in _asm_block_reason and on the hash row).
     */
    const BLOCK_REASON_NO_PRICE     = 'no_price';            // Price missing or 0
    const BLOCK_REASON_ZERO_STOCK   = 'zero_stock_expired';  // at 0 inventory for more than N days in a row
    const BLOCK_REASON_DISCONTINUED = 'discontinued';        // AutoSync Status discontinued
    const BLOCK_REASON_MISSING      = 'missing_from_api';    // not returned in 2 completed runs in a row

    /**
     * Completed runs in a row a SKU must be missing before it is blocked.
     */
    const MISSING_RUNS_TO_BLOCK = 2;

    /**
     * Default N (days at 0 stock before blocking).
     */
    const DEFAULT_ZERO_STOCK_DAYS = 60;

    /**
     * Option storing products that would be blocked while report-only mode is on.
     */
    const ZERO_STOCK_REPORT_OPTION = 'asm_zero_stock_report';

    /**
     * Option holding the time of the last price/stock cron run that completed normally.
     */
    const LAST_SUCCESS_OPTION = 'asm_last_successful_price_sync';

    /**
     * Per-request caches.
     */
    private static $zero_stock_days_cache = null;
    private static $report_only_cache = null;
    private static $tracking_enabled_cache = null;

    /**
     * Start time (site time) of the current cron run. Used for last_seen_at / missing-from-API.
     */
    private static $run_started_at = null;

    /**
     * SKU => array(product_id, reason) of products that would be blocked (report-only mode), this request.
     */
    private static $pending_report = array();

    /**
     * Counters for this request (shown in stats).
     */
    private static $block_counts = array(
        'blocked' => 0,
        'unblocked' => 0,
        'would_block' => 0,
        'by_reason' => array(),
    );

    /**
     * Products whose Inventory was missing from the API this request (stock left as it is).
     */
    private static $inventory_missing = array('count' => 0, 'samples' => array());

    /**
     * Brands left out of the missing-from-API count this run by the safety check.
     */
    private static $missing_check_skipped = array();

    /**
     * N from settings (days at 0 inventory before blocking).
     */
    public static function get_zero_stock_days() {
        if (self::$zero_stock_days_cache === null) {
            $days = (int) get_option('asm_zero_stock_days', self::DEFAULT_ZERO_STOCK_DAYS);
            self::$zero_stock_days_cache = $days > 0 ? $days : self::DEFAULT_ZERO_STOCK_DAYS;
        }
        return self::$zero_stock_days_cache;
    }

    /**
     * Report-only mode: count products that would be blocked, change nothing on them.
     * On by default so a deploy never blocks anything until it is switched off.
     */
    public static function is_report_only() {
        if (self::$report_only_cache === null) {
            self::$report_only_cache = (string) get_option('asm_block_report_only', '1') !== '0';
        }
        return self::$report_only_cache;
    }

    /**
     * The block rules only run once the hash table has the schema-3 columns.
     */
    private static function tracking_enabled() {
        if (self::$tracking_enabled_cache === null) {
            self::$tracking_enabled_cache = (get_option(ASM_Hash_Manager::DB_VERSION_OPTION) === ASM_Hash_Manager::DB_VERSION);
        }
        return self::$tracking_enabled_cache;
    }

    /**
     * Shared check on the API data alone (rules 1 and 3). Used by the importer, the full sync,
     * sync_single_product() and sync_products_bulk().
     *
     * @param object $api_data Product data from API
     * @return string Block reason, '' when the API data itself is sellable
     */
    public static function asm_block_reason($api_data) {
        if (!is_object($api_data)) {
            return '';
        }

        // Rule 1: price missing or 0
        if (!isset($api_data->Price) || !is_numeric($api_data->Price) || (float) $api_data->Price <= 0) {
            return self::BLOCK_REASON_NO_PRICE;
        }

        // Rule 3: AutoSync Status discontinued (in case it ever starts being returned)
        if (isset($api_data->Status) && is_scalar($api_data->Status)
            && stripos((string) $api_data->Status, 'discontinu') !== false) {
            return self::BLOCK_REASON_DISCONTINUED;
        }

        return '';
    }

    /**
     * Inventory missing from the API: the product's stock is left as it is. Counted and logged once per run.
     */
    private static function note_missing_inventory($sku) {
        self::$inventory_missing['count']++;
        if (count(self::$inventory_missing['samples']) < 20) {
            self::$inventory_missing['samples'][] = (string) $sku;
        }
    }

    /**
     * True when the API data has a usable Inventory value.
     */
    private static function has_inventory($api_data) {
        return isset($api_data->Inventory) && $api_data->Inventory !== '' && is_numeric($api_data->Inventory);
    }

    /**
     * Client rule for zero_since:
     *  - Inventory goes from above 0 to 0 -> start timer (now)
     *  - Inventory goes back above 0       -> clear timer
     *  - Inventory missing from API         -> leave timer as it is
     *
     * @param object      $api_data           Product data from API
     * @param string|null $current_zero_since Value stored in the hash table
     * @return array action: 'start'|'clear'|'none', zero_since: value after this run, inventory: int|null
     */
    private static function evaluate_zero_since($api_data, $current_zero_since) {
        if (!self::has_inventory($api_data)) {
            return array('action' => 'none', 'zero_since' => $current_zero_since, 'inventory' => null);
        }

        $inventory = (int) $api_data->Inventory;

        if ($inventory <= 0) {
            if (empty($current_zero_since)) {
                return array('action' => 'start', 'zero_since' => current_time('mysql'), 'inventory' => $inventory);
            }
            return array('action' => 'none', 'zero_since' => $current_zero_since, 'inventory' => $inventory);
        }

        if (!empty($current_zero_since)) {
            return array('action' => 'clear', 'zero_since' => null, 'inventory' => $inventory);
        }

        return array('action' => 'none', 'zero_since' => null, 'inventory' => $inventory);
    }

    /**
     * True when the product has been at 0 for more than N days in a row.
     * Both sides are site-local time (zero_since is stored with current_time('mysql')).
     */
    private static function is_zero_stock_expired($zero_since) {
        if (empty($zero_since)) {
            return false;
        }
        $start = strtotime($zero_since);
        if (!$start) {
            return false;
        }
        $days_at_zero = (current_time('timestamp') - $start) / DAY_IN_SECONDS;
        return $days_at_zero > self::get_zero_stock_days();
    }

    /**
     * Current block reason stored on the hash row ('' when not blocked).
     */
    private static function current_reason_from_record($record) {
        if ($record && !empty($record->blocked) && !empty($record->block_reason)) {
            return (string) $record->block_reason;
        }
        return '';
    }

    /**
     * The block reason this product should have after this API response.
     * Order: no price, discontinued, zero stock expired. A product AutoSync returned is not missing.
     *
     * @param object $api_data       Product data from API
     * @param string $current_reason Current reason ('' when not blocked)
     * @param array  $zero           Result of evaluate_zero_since()
     * @return string Wanted reason ('' = sellable)
     */
    private static function decide_block_reason($api_data, $current_reason, $zero) {
        $reason = self::asm_block_reason($api_data);
        if ($reason !== '') {
            return $reason;
        }

        if ($zero['inventory'] === null) {
            // Inventory missing: the zero-stock rule can't be judged, keep a zero-stock block as it is
            return $current_reason === self::BLOCK_REASON_ZERO_STOCK ? self::BLOCK_REASON_ZERO_STOCK : '';
        }

        if ($zero['inventory'] <= 0 && self::is_zero_stock_expired($zero['zero_since'])) {
            return self::BLOCK_REASON_ZERO_STOCK;
        }

        return '';
    }

    /**
     * Block reason meta on the product ('' when not blocked). Light single-row query.
     */
    private static function get_block_reason($product_id) {
        global $wpdb;
        if (!$product_id) {
            return '';
        }
        $reason = $wpdb->get_var($wpdb->prepare(
            "SELECT meta_value FROM {$wpdb->postmeta} WHERE post_id = %d AND meta_key = '_asm_block_reason' LIMIT 1",
            $product_id
        ));
        return $reason ? (string) $reason : '';
    }

    /**
     * Move a product from its current block state to the wanted one.
     *
     * @return bool True when something changed on the product
     */
    private static function apply_block_decision($product_id, $sku, $current, $wanted, $inventory = null) {
        if ($wanted === $current) {
            return false;
        }
        if ($wanted === '') {
            return self::unblock_product($product_id, $sku, $inventory);
        }
        if ($current === '') {
            return self::block_product($product_id, $sku, $wanted);
        }
        return self::change_block_reason($product_id, $sku, $wanted);
    }

    /**
     * Count a block for the stats / report.
     */
    private static function count_reason($reason) {
        if (!isset(self::$block_counts['by_reason'][$reason])) {
            self::$block_counts['by_reason'][$reason] = 0;
        }
        self::$block_counts['by_reason'][$reason]++;
    }

    /**
     * Block a product: out of stock, backorders off, stock tracking off (so WooCommerce can't turn it
     * back to in stock / on backorder), hidden from catalog and search, reason in _asm_block_reason.
     * The previous settings are kept so an unblock can restore them. In report-only mode nothing is changed.
     *
     * @return bool True when the product was blocked now
     */
    private static function block_product($product_id, $sku, $reason) {
        if (self::is_report_only()) {
            self::$pending_report[$sku] = array('product_id' => (int) $product_id, 'reason' => $reason);
            self::$block_counts['would_block']++;
            self::count_reason($reason);
            return false;
        }

        $now = current_time('mysql');

        if (!$product_id) {
            // SKU without a product (for example a new product with no price that was not created)
            ASM_Hash_Manager::set_block_state($sku, $reason, $now);
            return false;
        }

        $meta_reason = self::get_block_reason($product_id);
        if ($meta_reason !== '') {
            // Already blocked on the product: keep the hash row in step with it
            $blocked_at = get_post_meta($product_id, '_asm_blocked_at', true);
            ASM_Hash_Manager::set_block_state($sku, $meta_reason, $blocked_at ? $blocked_at : $now);
            return false;
        }

        clean_post_cache($product_id);
        $product = wc_get_product($product_id);
        if (!$product) {
            ASM_Hash_Manager::set_block_state($sku, $reason, $now);
            return false;
        }

        $product->update_meta_data('_asm_prev_visibility', $product->get_catalog_visibility());
        $product->update_meta_data('_asm_prev_backorders', $product->get_backorders());
        $product->update_meta_data('_asm_prev_manage_stock', $product->get_manage_stock() ? 'yes' : 'no');
        $product->update_meta_data('_asm_prev_stock_status', $product->get_stock_status());
        $product->update_meta_data('_asm_block_reason', $reason);
        $product->update_meta_data('_asm_blocked_at', $now);
        $product->set_backorders('no');
        $product->set_manage_stock(false);
        $product->set_stock_status('outofstock');
        $product->set_catalog_visibility('hidden');
        $product->save();

        unset($product);
        ASM_Hash_Manager::set_block_state($sku, $reason, $now);
        self::$block_counts['blocked']++;
        self::count_reason($reason);
        return true;
    }

    /**
     * A blocked product now matches a different rule: store the new reason and date.
     *
     * @return bool True when the reason changed
     */
    private static function change_block_reason($product_id, $sku, $reason) {
        if (self::is_report_only()) {
            self::$pending_report[$sku] = array('product_id' => (int) $product_id, 'reason' => $reason);
            self::$block_counts['would_block']++;
            self::count_reason($reason);
            return false;
        }

        $now = current_time('mysql');
        if ($product_id && self::get_block_reason($product_id) !== '') {
            update_post_meta($product_id, '_asm_block_reason', $reason);
            update_post_meta($product_id, '_asm_blocked_at', $now);
            clean_post_cache($product_id);
            ASM_Hash_Manager::set_block_state($sku, $reason, $now);
            self::count_reason($reason);
            return true;
        }

        // Hash row said blocked but the product is not: block it now
        ASM_Hash_Manager::clear_block_state($sku);
        return self::block_product($product_id, $sku, $reason);
    }

    /**
     * Lift a block: restore visibility, backorders and stock tracking as they were before the block.
     *
     * @param int      $product_id Product ID (0 when the SKU has no product)
     * @param string   $sku        SKU
     * @param int|null $inventory  Current API inventory, written after stock tracking is restored
     * @return bool True when the product was unblocked now
     */
    private static function unblock_product($product_id, $sku, $inventory = null) {
        ASM_Hash_Manager::clear_block_state($sku);

        if (!$product_id || self::get_block_reason($product_id) === '') {
            return false;
        }

        clean_post_cache($product_id);
        $product = wc_get_product($product_id);
        if (!$product) {
            return false;
        }

        $prev_visibility = $product->get_meta('_asm_prev_visibility');
        $prev_backorders = $product->get_meta('_asm_prev_backorders');
        $prev_manage_stock = $product->get_meta('_asm_prev_manage_stock');
        $prev_stock_status = $product->get_meta('_asm_prev_stock_status');

        $product->set_catalog_visibility($prev_visibility ? $prev_visibility : 'visible');
        $product->set_backorders($prev_backorders ? $prev_backorders : 'yes');
        if ($inventory !== null && is_numeric($inventory)) {
            // AutoSync sent inventory: track stock with it (same as a normal price/stock update)
            $product->set_manage_stock(true);
            $product->set_stock_quantity((int) $inventory);
        } elseif ($prev_manage_stock === 'no') {
            // No inventory and no stock tracking before the block: put the old stock status back
            $product->set_manage_stock(false);
            $product->set_stock_status($prev_stock_status ? $prev_stock_status : 'instock');
        } else {
            $product->set_manage_stock(true); // WooCommerce uses the stored stock quantity
        }
        $product->delete_meta_data('_asm_block_reason');
        $product->delete_meta_data('_asm_blocked_at');
        $product->delete_meta_data('_asm_prev_visibility');
        $product->delete_meta_data('_asm_prev_backorders');
        $product->delete_meta_data('_asm_prev_manage_stock');
        $product->delete_meta_data('_asm_prev_stock_status');
        $product->save(); // WooCommerce recalculates the stock status from the stock quantity

        unset($product);
        self::$block_counts['unblocked']++;
        return true;
    }

    /**
     * Admin "Clear block": lift the block on the product whatever its reason.
     *
     * @return bool True when the product was unblocked
     */
    public static function force_unblock_product($product_id, $sku) {
        $inventory = get_post_meta($product_id, '_stock', true);
        return self::unblock_product((int) $product_id, $sku, $inventory !== '' ? $inventory : null);
    }

    /**
     * Save the report-only list (products that would be blocked) to an option.
     *
     * @param bool $reset Start a fresh report (start of a full cron run)
     */
    private static function save_zero_stock_report($reset = false) {
        $report = $reset ? array() : get_option(self::ZERO_STOCK_REPORT_OPTION, array());
        if (!is_array($report)) {
            $report = array();
        }
        $items = (!empty($report['items']) && is_array($report['items'])) ? $report['items'] : array();

        // A cron run starts a fresh report; the manual batch sync adds to the existing one.
        foreach (self::$pending_report as $sku => $item) {
            $items[$sku] = $item;
        }

        $by_reason = array();
        foreach ($items as $item) {
            $reason = is_array($item) && !empty($item['reason']) ? $item['reason'] : self::BLOCK_REASON_ZERO_STOCK;
            $by_reason[$reason] = isset($by_reason[$reason]) ? $by_reason[$reason] + 1 : 1;
        }

        $report = array(
            'updated_at' => current_time('mysql'),
            'days' => self::get_zero_stock_days(),
            'items' => $items,
            'by_reason' => $by_reason,
            'removal' => isset($report['removal']) && !$reset ? $report['removal'] : array(),
        );
        update_option(self::ZERO_STOCK_REPORT_OPTION, $report, false);
        self::$pending_report = array();
    }

    /**
     * Store the removal check result (report-only "would remove" list, or the brake) on the report.
     */
    public static function save_removal_report($removal) {
        $report = get_option(self::ZERO_STOCK_REPORT_OPTION, array());
        if (!is_array($report)) {
            $report = array();
        }
        $report['removal'] = $removal;
        update_option(self::ZERO_STOCK_REPORT_OPTION, $report, false);
    }

    /**
     * Read the report-only list.
     *
     * @return array updated_at, days, items (SKU => array(product_id, reason)), by_reason, removal
     */
    public static function get_zero_stock_report() {
        $report = get_option(self::ZERO_STOCK_REPORT_OPTION, array());
        if (!is_array($report)) {
            $report = array();
        }
        $items = array();
        if (!empty($report['items']) && is_array($report['items'])) {
            foreach ($report['items'] as $sku => $item) {
                // Reports saved by the first version hold SKU => product_id (zero-stock rule only)
                $items[$sku] = is_array($item)
                    ? array('product_id' => (int) $item['product_id'], 'reason' => (string) $item['reason'])
                    : array('product_id' => (int) $item, 'reason' => self::BLOCK_REASON_ZERO_STOCK);
            }
        }
        return array(
            'updated_at' => isset($report['updated_at']) ? $report['updated_at'] : '',
            'days' => isset($report['days']) ? (int) $report['days'] : self::get_zero_stock_days(),
            'items' => $items,
            'by_reason' => (!empty($report['by_reason']) && is_array($report['by_reason'])) ? $report['by_reason'] : array(),
            'removal' => (!empty($report['removal']) && is_array($report['removal'])) ? $report['removal'] : array(),
        );
    }

    /**
     * Free memory between API pages (the cron ran out of memory at 512M, mostly in the object cache).
     */
    private static function free_memory() {
        global $wpdb;
        if (function_exists('wp_cache_flush_runtime')) {
            wp_cache_flush_runtime();
        }
        $wpdb->flush();

        if (function_exists('gc_collect_cycles')) {
            gc_collect_cycles();
        }
    }

    /**

     * Hourly check (WP-Cron): alert Slack when more than 4 hours passed without a successful run.
     * One alert per 4 hours at most.
     */
    public static function health_check() {
        $last = (int) get_option(self::LAST_SUCCESS_OPTION, 0);
        if (!$last) {
            return; // no successful run recorded yet (fresh install / just deployed)
        }
        $now = time();
        if ($now - $last <= 4 * HOUR_IN_SECONDS) {
            return;
        }
        $last_alert = (int) get_option('asm_health_alert_sent', 0);
        if ($now - $last_alert <= 4 * HOUR_IN_SECONDS) {
            return;
        }
        require_once ASM_PLUGIN_DIR . 'includes/class-slack-notifier.php';
        ASM_Slack_Notifier::send_alert(
            'No successful price/stock run in more than 4 hours',
            'Last successful run: ' . wp_date('Y-m-d H:i', $last) . '. Check the Cron Lock Log.'
        );
        update_option('asm_health_alert_sent', $now, false);
    }

    /**

     * Map a PHP error-type bitmask value to a short readable label for log notes.
     */
    private static function php_error_type_label($type) {
        $map = array(
            E_ERROR             => 'E_ERROR',
            E_PARSE             => 'E_PARSE',
            E_CORE_ERROR        => 'E_CORE_ERROR',
            E_COMPILE_ERROR     => 'E_COMPILE_ERROR',
            E_USER_ERROR        => 'E_USER_ERROR',
            E_RECOVERABLE_ERROR => 'E_RECOVERABLE_ERROR',
        );
        return isset($map[$type]) ? $map[$type] : ('TYPE_' . $type);
    }

    /**
     * Sync price and stock for all active brands
     * Only updates products where price_stock_hash has changed
     *
     * @return array Statistics
     */
    public static function sync_all_brands() {
        // Lock file overlap protection prevents multiple external requests from running
        // the same long price/stock sync at the same time.
        $lock_file = WP_CONTENT_DIR . '/autosync-price-stock.lock';
        // Stale-lock age is admin-configurable via ASM_Cron_Lock_Log option;
        // falls back to 45 min when unset/empty/invalid.
        $lock_timeout = ASM_Cron_Lock_Log::get_stale_minutes() * 60;

        $lock_state       = 'not_found';
        $action_taken     = 'created';
        $lock_age_minutes = null;

        if (file_exists($lock_file)) {
            $lock_age         = time() - filemtime($lock_file);
            $lock_age_minutes = round($lock_age / 60, 2);

            if ($lock_age < $lock_timeout) {
                $lock_state      = 'found_active';
                $action_taken    = 'skipped';
                $process_outcome = 'skipped';
                $notes           = 'Active lock detected; new cron process prevented.';

                error_log('AutoSync: Skipped — sync already running (' . $lock_age_minutes . ' min ago)');
                ASM_Cron_Lock_Log::log_start($lock_state, $action_taken, $process_outcome, $lock_age_minutes, $notes);
                return array(
                    'skipped'          => true,
                    'lock_age_minutes' => $lock_age_minutes,
                    'message'          => 'Sync already in progress. Skipped.',
                );
            }

            unlink($lock_file); // stale lock — remove and continue
            $lock_state   = 'found_stale';
            $action_taken = 'cleared_stale_and_created';

            // A stale lock means the previous run never finished (killed / crashed without a shutdown)
            require_once ASM_PLUGIN_DIR . 'includes/class-slack-notifier.php';
            ASM_Slack_Notifier::send_alert(
                'Previous price/stock run never finished',
                'A stale lock (' . $lock_age_minutes . ' min old) was found and cleared. The previous run was killed or crashed.'
            );
        }

        file_put_contents($lock_file, time());

        $log_id = ASM_Cron_Lock_Log::log_start(
            $lock_state,
            $action_taken,
            'proceeding',
            $lock_age_minutes,
            'Lock file created; cron proceeding as new process.'
        );

        // Crash-detection contract: the lock is removed at shutdown ONLY when the
        // sync reached a clean exit point and set $completed_normally = true.
        // If a fatal/uncaught exception aborts the run before that, or the process
        // is hard-killed (SIGKILL/OOM/worker recycle) and this handler never fires,
        // the lock stays on disk so the next cron tick can detect it as a stale
        // lock left behind by a crashed run.
        $completed_normally = false;

        // Memory kept aside so the shutdown handler can still log and alert after an out-of-memory crash
        $memory_reserve = str_repeat(' ', 512 * 1024);

        register_shutdown_function(function () use ($lock_file, $log_id, &$completed_normally, &$memory_reserve) {
            $memory_reserve = null;
            $removed = false;
            $note    = '';

            if (!$completed_normally) {
                @ini_set('memory_limit', '1024M');
                // Pull crash details from PHP's last-error buffer so the admin
                // can see WHY the lock was kept on disk (typical cases: OOM,
                // fatal in third-party code, max_execution_time exceeded).
                // Filtered to fatal-class errors only — warnings/notices
                // shouldn't be reported as the crash cause.
                $crash_detail = '';
                $last_error   = error_get_last();
                $fatal_mask   = E_ERROR | E_PARSE | E_CORE_ERROR | E_COMPILE_ERROR | E_USER_ERROR | E_RECOVERABLE_ERROR;
                if (is_array($last_error) && isset($last_error['type']) && ($last_error['type'] & $fatal_mask)) {
                    $type_label = self::php_error_type_label((int) $last_error['type']);
                    $message    = isset($last_error['message']) ? (string) $last_error['message'] : '';
                    $file       = isset($last_error['file']) ? (string) $last_error['file'] : '';
                    $line       = isset($last_error['line']) ? (int) $last_error['line'] : 0;
                    $crash_detail = sprintf(
                        ' Crash reason: [%s] %s in %s:%d',
                        $type_label,
                        $message,
                        $file,
                        $line
                    );
                }

                $note = file_exists($lock_file)
                    ? 'Lock kept on disk — sync did not complete normally (crash or fatal error).' . $crash_detail
                    : 'Lock file missing at shutdown after abnormal termination.' . $crash_detail;

                try {
                    if (!class_exists('ASM_Slack_Notifier')) {
                        require_once ASM_PLUGIN_DIR . 'includes/class-slack-notifier.php';
                    }
                    ASM_Slack_Notifier::send_alert('Price/stock cron run crashed', $note);
                } catch (\Throwable $e) {
                    error_log('AutoSync: crash alert to Slack failed - ' . $e->getMessage());
                }
            } elseif (file_exists($lock_file)) {
                $removed = (bool) @unlink($lock_file);
                $note    = $removed
                    ? 'Lock file removed at shutdown (sync completed).'
                    : 'Lock file removal failed at shutdown.';
            } else {
                $note = 'Lock file already gone at shutdown.';
            }

            ASM_Cron_Lock_Log::log_end($log_id, $removed, $note);
        });

        // Check if hash table has entries - price/stock sync requires full product sync first
        require_once ASM_PLUGIN_DIR . 'includes/class-hash-manager.php';
        // Make sure the zero_since column exists (file upload without reactivation).
        ASM_Hash_Manager::maybe_upgrade();
        $hash_count = ASM_Hash_Manager::get_total_count();
        
        if ($hash_count == 0) {
            // ASM_Logger::info('Price/Stock sync skipped - hash table is empty. Please run full product sync first.');
            $completed_normally = true;
            return array(
                'start_time' => microtime(true),
                'duration' => 0,
                'tires' => array(
                    'brands_processed' => 0,
                    'total_updated' => 0,
                    'total_skipped' => 0,
                    'total_errors' => 0
                ),
                'wheels' => array(
                    'brands_processed' => 0,
                    'total_updated' => 0,
                    'total_skipped' => 0,
                    'total_errors' => 0
                ),
                'message' => 'Hash table is empty. Please run full product sync first.'
            );
        }
        
        // Check if API key is configured
        $api_key = get_option('asm_api_key', '');
        if (empty($api_key)) {
            // ASM_Logger::info('Price/Stock sync skipped - API key not configured.');
            $completed_normally = true;
            return array(
                'start_time' => microtime(true),
                'duration' => 0,
                'tires' => array(
                    'brands_processed' => 0,
                    'total_updated' => 0,
                    'total_skipped' => 0,
                    'total_errors' => 0
                ),
                'wheels' => array(
                    'brands_processed' => 0,
                    'total_updated' => 0,
                    'total_skipped' => 0,
                    'total_errors' => 0
                ),
                'message' => 'API key not configured.'
            );
        }

        $stats = array(
            'start_time' => microtime(true),
            'tires' => array(
                'brands_processed' => 0,
                'total_updated' => 0,
                'total_skipped' => 0,
                'total_errors' => 0
            ),
            'wheels' => array(
                'brands_processed' => 0,
                'total_updated' => 0,
                'total_skipped' => 0,
                'total_errors' => 0
            )
        );

        // Increase execution time limit
        @set_time_limit(0);
        @ini_set('memory_limit', '512M');

        $api_client = new ASM_API_Client();

        // Run start: SKUs returned in this run get last_seen_at = this time (missing-from-API rule)
        self::$run_started_at = current_time('mysql');

        // Sync tires
        try {
            $tire_stats = self::sync_product_type('tire', $api_client);
            $stats['tires'] = $tire_stats;
        } catch (Exception $e) {
            // ASM_Logger::error('Tire price/stock sync failed', array(
            //     'error' => $e->getMessage(),
            //     'trace' => $e->getTraceAsString()
            // ));
            $stats['tires'] = array(
                'brands_processed' => 0,
                'total_updated' => 0,
                'total_skipped' => 0,
                'total_errors' => 1,
                'error' => $e->getMessage()
            );
        }

        // Sync wheels
        try {
            $wheel_stats = self::sync_product_type('wheel', $api_client);
            $stats['wheels'] = $wheel_stats;
        } catch (Exception $e) {
            // ASM_Logger::error('Wheel price/stock sync failed', array(
            //     'error' => $e->getMessage(),
            //     'trace' => $e->getTraceAsString()
            // ));
            $stats['wheels'] = array(
                'brands_processed' => 0,
                'total_updated' => 0,
                'total_skipped' => 0,
                'total_errors' => 1,
                'error' => $e->getMessage()
            );
        }

        $duration = round(microtime(true) - $stats['start_time'], 2);
        $stats['duration'] = $duration;

        // Block rule results for this run. A full run replaces the report-only list.
        $stats['zero_stock'] = array(
            'report_only' => self::is_report_only(),
            'days' => self::get_zero_stock_days(),
            'blocked' => self::$block_counts['blocked'],
            'unblocked' => self::$block_counts['unblocked'],
            'would_block' => self::$block_counts['would_block'],
            'by_reason' => self::$block_counts['by_reason'],
            'inventory_missing' => self::$inventory_missing['count'],
            'missing_check_skipped' => self::$missing_check_skipped,
        );
        if (self::tracking_enabled()) {
            self::save_zero_stock_report(true);
        }

        // Inventory missing from the API: stock was left as it is. Logged once per run.
        if (self::$inventory_missing['count'] > 0) {
            error_log(sprintf(
                'AutoSync: Inventory missing from API for %d product(s); stock left unchanged. Examples: %s',
                self::$inventory_missing['count'],
                implode(', ', self::$inventory_missing['samples'])
            ));
        }

        // Daily removal of products blocked for N days (report-only: list only). A failure here
        // must not mark the sync itself as crashed.
        if (self::tracking_enabled()) {
            try {
                require_once ASM_PLUGIN_DIR . 'includes/class-unsellable-remover.php';
                $stats['removal'] = ASM_Unsellable_Remover::run_daily();
            } catch (\Throwable $e) {
                error_log('AutoSync: removal step failed - ' . $e->getMessage());
            }
        }

        // ASM_Logger::info('Price/Stock sync completed', array(
        //     'duration_seconds' => $duration,
        //     'tire_stats' => $stats['tires'],
        //     'wheel_stats' => $stats['wheels']
        // ));

        // Save sync status
        self::save_sync_status($stats);

        // Used by the hourly "no successful run in 4 hours" check
        update_option(self::LAST_SUCCESS_OPTION, time(), false);

        $completed_normally = true;
        return $stats;
    }

    /**
     * Sync price and stock for a specific product type
     *
     * @param string $product_type 'tire' or 'wheel'
     * @param ASM_API_Client $api_client API client instance
     * @return array Statistics
     */
    private static function sync_product_type($product_type, $api_client) {
        try {
            // ASM_Logger::info('Starting price/stock sync for product type', array('type' => $product_type));

            // Get all active brands for this product type
            $all_brands = ASM_Brand_Manager::get_brands($product_type);
            $active_brands = array();

            foreach ($all_brands as $brand) {
                $is_active = is_bool($brand->is_active) ? ($brand->is_active ? 1 : 0) : intval($brand->is_active);
                if ($is_active == 1) {
                    $active_brands[] = $brand;
                }
            }

            if (empty($active_brands)) {
                // ASM_Logger::info('No active brands found for product type', array('type' => $product_type));
                return array(
                    'brands_processed' => 0,
                    'total_updated' => 0,
                    'total_skipped' => 0,
                    'total_errors' => 0
                );
            }

            $stats = array(
                'brands_processed' => 0,
                'total_updated' => 0,
                'total_skipped' => 0,
                'total_errors' => 0
            );

            // Process each active brand
            // Brand names (API "Brand" field) of brands that completed normally / did not,
            // for the missing-from-API rule
            $completed_names = array();
            $failed_names = array();

            foreach ($active_brands as $brand) {
                try {
                    $brand_stats = self::sync_brand($product_type, $brand, $api_client);
                    $stats['brands_processed']++;
                    $stats['total_updated'] += $brand_stats['updated'];
                    $stats['total_skipped'] += $brand_stats['skipped'];
                    $stats['total_errors'] += $brand_stats['errors'];
                    $names = isset($brand_stats['brand_names']) ? $brand_stats['brand_names'] : array();
                    if (!empty($brand_stats['completed'])) {
                        $completed_names = array_merge($completed_names, $names);
                    } else {
                        $failed_names = array_merge($failed_names, $names);
                    }
                } catch (Exception $e) {
                    $stats['total_errors']++;
                    // ASM_Logger::error('Error syncing brand for price/stock', array(
                    //     'brand' => $brand->brand_name,
                    //     'type' => $product_type,
                    //     'error' => $e->getMessage()
                    // ));
                }
            }

            // Missing from API: count a missed run only for brands that completed normally
            // (a name shared with a brand that failed is left out), then block SKUs missing 2 runs in a row.
            if (self::tracking_enabled() && self::$run_started_at) {
                $names = array_values(array_diff(array_unique($completed_names), array_unique($failed_names)));
                self::process_missing_products($names, $product_type);
            }

            return $stats;

        } catch (Exception $e) {
            // ASM_Logger::error('Price/stock sync failed for product type', array(
            //     'type' => $product_type,
            //     'error' => $e->getMessage()
            // ));
            throw $e;
        }
    }

    /**
     * Sync price and stock for a specific brand
     *
     * @param string $product_type 'tire' or 'wheel'
     * @param object $brand Brand object
     * @param ASM_API_Client $api_client API client instance
     * @return array Statistics
     */
    private static function sync_brand($product_type, $brand, $api_client) {
        $stats = array(
            'updated' => 0,
            'skipped' => 0,
            'errors' => 0,
            // Missing-from-API rule: did every page load, and which brand names did the API return
            'completed' => true,
            'brand_names' => array(),
        );

        $page = 1;
        $page_size = 500;
        $has_more = true;
        $sku_field = ($product_type === 'tire') ? 'PartNumber' : 'Pn';
        $track_seen = self::tracking_enabled() && self::$run_started_at;

        while ($has_more) {
            try {
                // Fetch products from API (with Status / UpdatedAt for the block rules)
                if ($product_type === 'tire') {
                    $response = $api_client->get_tires($page, $page_size, $brand->brand_id, true);
                } else {
                    $response = $api_client->get_wheels($page, $page_size, $brand->brand_id, true);
                }

                if (!$response || !isset($response['products']) || empty($response['products'])) {
                    // A failed request, or a brand that returns nothing at all, is not a completed run:
                    // its products must not be counted as missing.
                    if (!$response || !isset($response['products']) || $page === 1) {
                        $stats['completed'] = false;
                    }
                    $has_more = false;
                    break;
                }

                $products = $response['products'];
                $page_skus = array();

                // Process each product
                foreach ($products as $api_data) {
                    if (is_object($api_data)) {
                        if (!empty($api_data->$sku_field)) {
                            $page_skus[] = (string) $api_data->$sku_field;
                        }
                        if (!empty($api_data->Brand) && is_scalar($api_data->Brand)) {
                            $stats['brand_names'][(string) $api_data->Brand] = true;
                        }
                    }
                    try {
                        $result = self::sync_single_product($api_data, $product_type);
                        if ($result === 'updated') {
                            $stats['updated']++;
                        } elseif ($result === 'skipped') {
                            $stats['skipped']++;
                        } else {
                            $stats['errors']++;
                        }
                    } catch (Exception $e) {
                        $stats['errors']++;
                        // ASM_Logger::error('Error syncing product price/stock', array(
                        //     'sku' => isset($api_data->PartNumber) ? $api_data->PartNumber : (isset($api_data->Pn) ? $api_data->Pn : 'unknown'),
                        //     'error' => $e->getMessage()
                        // ));
                    }

                    // Every product loaded/saved stays in the in-memory object cache for the rest of
                    // this long CLI run, so free it regularly or memory grows until PHP is killed.
                    if (++self::$products_since_cleanup >= self::MEMORY_CLEANUP_EVERY) {
                        self::free_memory();
                    }
                }

                // Returned by AutoSync in this run (resets the missing-from-API counter)
                if ($track_seen && !empty($page_skus)) {
                    ASM_Hash_Manager::touch_last_seen($page_skus, self::$run_started_at);
                }

                // Check if there are more pages
                $has_more = isset($response['has_more']) ? $response['has_more'] : (count($products) >= $page_size);
                $page++;

                // Free memory after every API page (daytime runs crashed at 512M)
                unset($products, $response, $page_skus);
                self::free_memory();

            } catch (Exception $e) {
                $stats['errors']++;
                $stats['completed'] = false;
                // ASM_Logger::error('Error fetching products for price/stock sync', array(
                //     'brand' => $brand->brand_name,
                //     'page' => $page,
                //     'error' => $e->getMessage()
                // ));
                $has_more = false;
            }
        }

        $stats['brand_names'] = array_keys($stats['brand_names']);
        return $stats;
    }

    /**
     * Missing-from-API rule: count one missed run for SKUs of these brands that AutoSync did not
     * return in this run, then block the ones missing MISSING_RUNS_TO_BLOCK completed runs in a row.
     *
     * @param array  $brand_names  Brand names of brands that completed normally
     * @param string $product_type 'tire' or 'wheel'
     */
    private static function process_missing_products($brand_names, $product_type) {
        if (empty($brand_names)) {
            return;
        }

        $skipped = ASM_Hash_Manager::count_missed_run($brand_names, $product_type, self::$run_started_at);
        if (!empty($skipped)) {
            foreach ($skipped as $name => $info) {
                self::$missing_check_skipped[$product_type . ':' . $name] = $info;
            }
            // Many products of a brand missing at once looks like an API problem: alert once a day per brand
            $lines = array();
            foreach ($skipped as $name => $info) {
                $key = 'asm_missing_alert_' . md5($product_type . '|' . $name);
                if (!get_transient($key)) {
                    set_transient($key, 1, DAY_IN_SECONDS);
                    $lines[] = sprintf('%s (%s): %d of %d products not returned', $name, $product_type, $info['unseen'], $info['total']);
                }
            }
            if (!empty($lines)) {
                require_once ASM_PLUGIN_DIR . 'includes/class-slack-notifier.php';
                ASM_Slack_Notifier::send_alert(
                    'Missing-from-API check skipped for some brands',
                    "More than half of these brands' products were not returned, so nothing was counted as missing:\n" . implode("\n", $lines)
                );
            }
        }

        $rows = ASM_Hash_Manager::get_missing_unblocked($brand_names, $product_type, self::MISSING_RUNS_TO_BLOCK);
        $done = 0;
        foreach ($rows as $row) {
            $product_id = $row->product_id ? (int) $row->product_id : 0;
            if ($product_id && get_post_type($product_id) !== 'product') {
                $product_id = 0; // stale product ID on the hash row
            }
            self::block_product($product_id, $row->sku, self::BLOCK_REASON_MISSING);
            if (++$done % 100 === 0) {
                self::free_memory();
            }
        }
    }

    /**
     * Sync price and stock for multiple products in bulk
     * Uses batch operations for better performance
     *
     * @param array $products Array of product objects from API
     * @param string $product_type 'tire' or 'wheel'
     * @return array Statistics: processed, updated, skipped, errors
     */
    private static function sync_products_bulk($products, $product_type) {
        global $wpdb;
        
        $stats = array(
            'processed' => 0,
            'updated' => 0,
            'skipped' => 0,
            'errors' => 0
        );
        
        if (empty($products) || !is_array($products)) {
            return $stats;
        }
        
        $sku_field = ($product_type === 'tire') ? 'PartNumber' : 'Pn';
        $product_data_map = array();
        $skus = array();
        
        // Step 1: Extract SKUs and prepare product data
        foreach ($products as $api_data) {
            $sku = isset($api_data->$sku_field) ? $api_data->$sku_field : '';
            if (empty($sku)) {
                $stats['errors']++;
                continue;
            }
            
            $skus[] = $sku;
            $product_data_map[$sku] = $api_data;
        }
        
        if (empty($skus)) {
            return $stats;
        }
        
        $stats['processed'] = count($skus);
        
        // Step 2: Batch get existing price_stock_hashes
        $existing_hashes = ASM_Hash_Manager::batch_get_price_stock_hashes($skus);
        
        // Step 3: Batch get product IDs by SKU
        $sku_to_product_id = array();
        $placeholders = implode(',', array_fill(0, count($skus), '%s'));
        $product_ids_query = $wpdb->prepare(
            "SELECT post_id, meta_value FROM {$wpdb->postmeta} 
             WHERE meta_key = '_sku' AND meta_value IN ({$placeholders})",
            $skus
        );
        $product_id_results = $wpdb->get_results($product_ids_query, ARRAY_A);
        foreach ($product_id_results as $row) {
            $sku_to_product_id[$row['meta_value']] = intval($row['post_id']);
        }
        
        // Step 4: Generate new hashes and identify products that need updates
        $products_to_update = array();
        $hash_updates = array();
        $hash_records = ASM_Hash_Manager::batch_get_hash_records($skus);

        // Block rules: checked for every product, also when the price/stock hash is unchanged
        $tracking_enabled    = self::tracking_enabled();
        $zero_since_now      = current_time('mysql');
        $zero_since_to_start = array(); // SKUs whose stock went to 0
        $zero_since_to_clear = array(); // SKUs whose stock came back
        $block_decisions     = array(); // SKU => array(product_id, current, wanted, inventory)

        foreach ($skus as $sku) {
            if (!isset($product_data_map[$sku])) {
                $stats['errors']++;
                continue;
            }

            $api_data = $product_data_map[$sku];
            $new_price_stock_hash = ASM_Hash_Generator::generate_price_stock_hash_from_api_data($api_data);

            if (empty($new_price_stock_hash)) {
                $stats['errors']++;
                continue;
            }

            // Removed by the block rules (product in the trash): left alone until a block is cleared by hand
            if ($tracking_enabled && isset($hash_records[$sku]) && !empty($hash_records[$sku]->removed_at)) {
                $stats['skipped']++;
                continue;
            }

            if ($tracking_enabled && isset($hash_records[$sku])) {
                $record = $hash_records[$sku];
                $current_zero_since = !empty($record->zero_since) ? $record->zero_since : null;
                $zero = self::evaluate_zero_since($api_data, $current_zero_since);

                if ($zero['action'] === 'start') {
                    $zero_since_to_start[] = $sku;
                } elseif ($zero['action'] === 'clear') {
                    $zero_since_to_clear[] = $sku;
                }

                $current_reason = self::current_reason_from_record($record);
                $wanted_reason = self::decide_block_reason($api_data, $current_reason, $zero);
                if ($wanted_reason !== $current_reason) {
                    $block_decisions[$sku] = array(
                        'product_id' => isset($sku_to_product_id[$sku]) ? (int) $sku_to_product_id[$sku] : 0,
                        'current' => $current_reason,
                        'wanted' => $wanted_reason,
                        'inventory' => $zero['inventory'],
                    );
                }
            }

            // Check if hash matches
            $existing_hash = isset($existing_hashes[$sku]) ? $existing_hashes[$sku] : false;
            if ($existing_hash !== false && hash_equals($existing_hash, $new_price_stock_hash)) {
                // Hash matches - skip
                $stats['skipped']++;
                continue;
            }
            
            // Check if product exists
            if (!isset($sku_to_product_id[$sku])) {
                // Product doesn't exist locally - skip
                $stats['skipped']++;
                continue;
            }
            
            $product_id = $sku_to_product_id[$sku];
            
            // Prepare update data
            $price = isset($api_data->Price) ? floatval($api_data->Price) : 0;
            $inventory = isset($api_data->Inventory) ? $api_data->Inventory : '';
            
            $products_to_update[$product_id] = array(
                'sku' => $sku,
                'price' => $price,
                'inventory' => $inventory,
                'new_hash' => $new_price_stock_hash
            );
            
            // Always queue a hash row so the next run can short-circuit on a match.
            // If no record exists yet, seed one with an empty full hash; the next
            // full sync will compute and persist the real one. batch_save_hashes
            // preserves any existing real hash on duplicate key.
            $existing_hash_record = isset($hash_records[$sku]) ? $hash_records[$sku] : null;
            if ($existing_hash_record) {
                $hash_updates[] = array(
                    'sku' => $sku,
                    'hash' => $existing_hash_record->hash,
                    'product_id' => $product_id,
                    'product_type' => $existing_hash_record->product_type,
                    'brand' => $existing_hash_record->brand,
                    'price_stock_hash' => $new_price_stock_hash
                );
            } else {
                $hash_updates[] = array(
                    'sku' => $sku,
                    'hash' => '',
                    'product_id' => $product_id,
                    'product_type' => $product_type,
                    'brand' => isset($api_data->Brand) ? $api_data->Brand : null,
                    'price_stock_hash' => $new_price_stock_hash
                );
            }
        }
        
        // Save zero_since changes for every product on the page (including skipped ones)
        if ($tracking_enabled) {
            ASM_Hash_Manager::set_zero_since($zero_since_to_start, $zero_since_now);
            ASM_Hash_Manager::clear_zero_since($zero_since_to_clear);
        }

        if (empty($products_to_update)) {
            self::apply_block_decisions($block_decisions);
            return $stats;
        }

        // Products blocked right now: their stock tracking and stock status stay as the block set them
        $blocked_now = array();
        $ids_sql = implode(',', array_map('intval', array_keys($products_to_update)));
        $blocked_rows = $wpdb->get_col(
            "SELECT post_id FROM {$wpdb->postmeta}
             WHERE meta_key = '_asm_block_reason' AND meta_value <> '' AND post_id IN ({$ids_sql})"
        );
        foreach ((array) $blocked_rows as $blocked_id) {
            $blocked_now[(int) $blocked_id] = true;
        }

        // Step 5: Bulk update prices and stock using true bulk SQL operations
        // Collect all meta values to update
        $meta_to_insert = array();
        $product_ids_to_update = array();

        foreach ($products_to_update as $product_id => $update_data) {
            $product_ids_to_update[] = $product_id;
            $price = floatval($update_data['price']);
            $inventory = $update_data['inventory'];

            // Add price meta
            if ($price > 0) {
                $meta_to_insert[] = array(
                    'product_id' => $product_id,
                    'meta_key' => '_regular_price',
                    'meta_value' => $price
                );
                $meta_to_insert[] = array(
                    'product_id' => $product_id,
                    'meta_key' => '_price',
                    'meta_value' => $price
                );
            }

            // Add stock meta
            if ($inventory !== '' && is_numeric($inventory)) {
                $inventory_int = intval($inventory);
                $meta_to_insert[] = array(
                    'product_id' => $product_id,
                    'meta_key' => '_stock',
                    'meta_value' => $inventory_int
                );
                if (!isset($blocked_now[(int) $product_id])) {
                    $meta_to_insert[] = array(
                        'product_id' => $product_id,
                        'meta_key' => '_manage_stock',
                        'meta_value' => 'yes'
                    );
                    $stock_status = ($inventory_int == 0) ? 'outofstock' : 'instock';
                    $meta_to_insert[] = array(
                        'product_id' => $product_id,
                        'meta_key' => '_stock_status',
                        'meta_value' => $stock_status
                    );
                }
            } else {
                // Inventory missing from AutoSync: leave the product's stock as it is (logged per run)
                self::note_missing_inventory($update_data['sku']);
            }
        }
        
        // Use bulk_insert_meta method (same as full product sync)
        if (!empty($meta_to_insert)) {
            $table_prefix = $wpdb->prefix;
            self::bulk_insert_meta($meta_to_insert, $table_prefix);
        }
        
        // Update post modified time in bulk
        if (!empty($product_ids_to_update)) {
            $chunks = array_chunk($product_ids_to_update, 100);
            foreach ($chunks as $chunk) {
                $ids_sql = implode(',', array_map('intval', $chunk));
                $wpdb->query(
                    "UPDATE {$wpdb->posts} 
                     SET post_modified = NOW(), post_modified_gmt = UTC_TIMESTAMP()
                     WHERE ID IN ({$ids_sql})"
                );
            }
        }
        
        // Step 6: Hash updates should only contain existing hash records
        // Removed code that creates new hash records - price/stock sync should only update existing hashes
        // If hash record doesn't exist, it means full product sync hasn't run, so we skip hash creation
        
        // Step 7: Batch update hashes
        if (!empty($hash_updates)) {
            $hash_data_for_save = array();
            foreach ($hash_updates as $hash_update) {
                $hash_data_for_save[] = array(
                    'sku' => $hash_update['sku'],
                    'hash' => isset($hash_update['hash']) ? $hash_update['hash'] : '',
                    'product_id' => $hash_update['product_id'],
                    'product_type' => isset($hash_update['product_type']) ? $hash_update['product_type'] : null,
                    'brand' => isset($hash_update['brand']) ? $hash_update['brand'] : null,
                    'price_stock_hash' => $hash_update['price_stock_hash']
                );
            }
            ASM_Hash_Manager::batch_save_hashes($hash_data_for_save);
        }

        // Block / unblock after the stock writes above
        self::apply_block_decisions($block_decisions);

        $stats['updated'] = count($products_to_update);

        return $stats;
    }

    /**
     * Apply the block decisions of one page of the bulk sync.
     *
     * @param array $decisions SKU => array(product_id, current, wanted, inventory)
     */
    private static function apply_block_decisions($decisions) {
        foreach ($decisions as $sku => $decision) {
            self::apply_block_decision(
                (int) $decision['product_id'],
                (string) $sku,
                $decision['current'],
                $decision['wanted'],
                $decision['inventory']
            );
        }
    }

    /**
     * Sync price and stock for a single product
     *
     * @param object $api_data Product data from API
     * @param string $product_type 'tire' or 'wheel'
     * @return string 'updated', 'skipped', or 'error'
     */
    private static function sync_single_product($api_data, $product_type) {
        // Get SKU
        $sku_field = ($product_type === 'tire') ? 'PartNumber' : 'Pn';
        $sku = isset($api_data->$sku_field) ? $api_data->$sku_field : '';

        if (empty($sku)) {
            return 'error';
        }

        // Generate price_stock_hash from API data
        $new_price_stock_hash = ASM_Hash_Generator::generate_price_stock_hash_from_api_data($api_data);

        if (empty($new_price_stock_hash)) {
            return 'error';
        }

        // One query: the hash row holds price_stock_hash and zero_since
        $existing_hash_record = ASM_Hash_Manager::get_hash_record($sku);
        $existing_price_stock_hash = ($existing_hash_record && !empty($existing_hash_record->price_stock_hash))
            ? $existing_hash_record->price_stock_hash
            : false;

        // Block rules: checked for every product, also when the price/stock hash is unchanged
        $decide = $existing_hash_record && self::tracking_enabled();

        // Removed by the block rules (product in the trash): left alone until a block is cleared by hand
        if ($decide && !empty($existing_hash_record->removed_at)) {
            return 'skipped';
        }

        $current_reason = '';
        $wanted_reason = '';
        $api_inventory = null;
        if ($decide) {
            $current_zero_since = !empty($existing_hash_record->zero_since) ? $existing_hash_record->zero_since : null;
            $zero = self::evaluate_zero_since($api_data, $current_zero_since);

            if ($zero['action'] === 'start') {
                ASM_Hash_Manager::set_zero_since(array($sku), $zero['zero_since']);
            } elseif ($zero['action'] === 'clear') {
                ASM_Hash_Manager::clear_zero_since(array($sku));
            }

            $api_inventory = $zero['inventory'];
            $current_reason = self::current_reason_from_record($existing_hash_record);
            $wanted_reason = self::decide_block_reason($api_data, $current_reason, $zero);
        }
        $needs_block_change = $decide && ($wanted_reason !== $current_reason);

        $hash_matches = ($existing_price_stock_hash !== false && hash_equals($existing_price_stock_hash, $new_price_stock_hash));

        // If hash exists and matches and the block rules have nothing to do, skip (no changes in API)
        if ($hash_matches && !$needs_block_change) {
            // Hash matches - no price/stock changes in API, skip
            // ASM_Logger::info('Product price/stock skipped - hash matches (no API changes)', array(
            //     'sku' => $sku,
            //     'type' => $product_type
            // ));
            return 'skipped';
        }

        if ($hash_matches) {
            // Price/stock unchanged - only the block rules need to act
            $product_id = (int) wc_get_product_id_by_sku($sku);
            $changed = self::apply_block_decision($product_id, $sku, $current_reason, $wanted_reason, $api_inventory);
            return $changed ? 'updated' : 'skipped';
        }

        // Log if we're updating
        if ($existing_price_stock_hash === false) {
            // ASM_Logger::info('Product price/stock will be updated - hash not found', array(
            //     'sku' => $sku,
            //     'type' => $product_type
            // ));
        } else {
            // ASM_Logger::info('Product price/stock will be updated - hash differs (API changed)', array(
            //     'sku' => $sku,
            //     'type' => $product_type,
            //     'old_hash' => substr($existing_price_stock_hash, 0, 8) . '...',
            //     'new_hash' => substr($new_price_stock_hash, 0, 8) . '...'
            // ));
        }

        // Hash doesn't exist or doesn't match - update price and stock from API
        $product_id = wc_get_product_id_by_sku($sku);

        if (!$product_id) {
            // Product doesn't exist locally - skip (we only update existing products).
            // A SKU without a product can still carry a block on its hash row (e.g. no price).
            if ($needs_block_change) {
                self::apply_block_decision(0, $sku, $current_reason, $wanted_reason, $api_inventory);
            }
            return 'skipped';
        }

        $product = wc_get_product($product_id);
        if (!$product) {
            return 'error';
        }

        // Blocked right now: stock tracking and stock status stay as the block set them
        $is_blocked_now = ((string) $product->get_meta('_asm_block_reason')) !== '';

        // Update price from API (a missing or 0 price never overwrites the current one; rule 1 blocks it)
        $price = isset($api_data->Price) ? floatval($api_data->Price) : 0;
        if ($price > 0) {
            $product->set_regular_price($price);
        }

        // Update inventory from API
        if (self::has_inventory($api_data)) {
            $inventory = $api_data->Inventory;
            if ($is_blocked_now) {
                $product->set_stock_quantity($inventory);
            } else {
                $product->set_manage_stock(true);
                $product->set_stock_quantity($inventory);

                if ($inventory == 0) {
                    $product->set_stock_status('outofstock');
                } else {
                    $product->set_stock_status('instock');
                }
            }
        } else {
            // Inventory missing from AutoSync: leave the product's stock as it is (logged per run)
            self::note_missing_inventory($sku);
        }

        // Save product
        $product->save();

        unset($product);

        // Always persist the price_stock_hash so the next run can short-circuit.
        // If no record exists yet, seed one with an empty full hash; the next full
        // sync will fill in the real one. save_hash preserves any existing real
        // hash when an empty value is passed.
        if ($existing_hash_record) {
            ASM_Hash_Manager::save_hash(
                $sku,
                $existing_hash_record->hash,
                $product_id,
                $existing_hash_record->product_type,
                $existing_hash_record->brand,
                $new_price_stock_hash
            );
        } else {
            ASM_Hash_Manager::save_hash(
                $sku,
                '',
                $product_id,
                $product_type,
                isset($api_data->Brand) ? $api_data->Brand : null,
                $new_price_stock_hash
            );
        }

        // Block rules: block / unblock / change reason after the stock write above
        if ($needs_block_change) {
            self::apply_block_decision((int) $product_id, $sku, $current_reason, $wanted_reason, $api_inventory);
        }

        return 'updated';
    }

    /**
     * Get all active brands for batch processing
     * Returns structure for tracking batch progress
     *
     * @return array Brands structure for batch processing
     */
    public static function get_active_brands_for_batch() {
        $brands_structure = array(
            'tires' => array(),
            'wheels' => array()
        );

        // Get active tire brands
        $tire_brands = ASM_Brand_Manager::get_brands('tire');
        foreach ($tire_brands as $brand) {
            $is_active = is_bool($brand->is_active) ? ($brand->is_active ? 1 : 0) : intval($brand->is_active);
            if ($is_active == 1) {
                $brands_structure['tires'][] = array(
                    'brand_id' => $brand->brand_id,
                    'brand_name' => $brand->brand_name
                );
            }
        }

        // Get active wheel brands
        $wheel_brands = ASM_Brand_Manager::get_brands('wheel');
        foreach ($wheel_brands as $brand) {
            $is_active = is_bool($brand->is_active) ? ($brand->is_active ? 1 : 0) : intval($brand->is_active);
            if ($is_active == 1) {
                $brands_structure['wheels'][] = array(
                    'brand_id' => $brand->brand_id,
                    'brand_name' => $brand->brand_name
                );
            }
        }

        return $brands_structure;
    }

    /**
     * Process a single batch of products for price/stock sync
     * Used for AJAX batch processing
     *
     * @param array $batch_state Current batch state from transient
     * @return array Updated batch state and batch stats
     */
    public static function process_batch($batch_state) {
        ASM_Hash_Manager::maybe_upgrade();
        $api_client = new ASM_API_Client();
        $page_size = 500; // Max API limit - same as full sync for performance
        $max_pages_per_batch = 1; // Process 1 page (500 products) per AJAX call for faster progress updates
        
        $batch_stats = array(
            'updated' => 0,
            'skipped' => 0,
            'errors' => 0,
            'products_processed' => 0
        );

        // Initialize brand states if needed
        if (!empty($batch_state['tires'])) {
            foreach ($batch_state['tires'] as $brand_idx => $brand_data) {
                if (!isset($brand_data['current_page'])) {
                    $batch_state['tires'][$brand_idx]['current_page'] = 1;
                }
                if (!isset($brand_data['completed'])) {
                    $batch_state['tires'][$brand_idx]['completed'] = false;
                }
            }
        }
        if (!empty($batch_state['wheels'])) {
            foreach ($batch_state['wheels'] as $brand_idx => $brand_data) {
                if (!isset($brand_data['current_page'])) {
                    $batch_state['wheels'][$brand_idx]['current_page'] = 1;
                }
                if (!isset($brand_data['completed'])) {
                    $batch_state['wheels'][$brand_idx]['completed'] = false;
                }
            }
        }

        $pages_processed = 0;
        $current_type = null;
        
        // Process multiple brands in one batch call until max_pages_per_batch is reached
        while ($pages_processed < $max_pages_per_batch) {
            // Find next incomplete brand
            $current_brand = null;
            $current_brand_idx = null;
            $current_page = 1;

            // Check tires first
            if (!empty($batch_state['tires'])) {
                foreach ($batch_state['tires'] as $brand_idx => $brand_data) {
                    if (!isset($brand_data['completed']) || !$brand_data['completed']) {
                        $current_type = 'tire';
                        $current_brand = $brand_data;
                        $current_brand_idx = $brand_idx;
                        $current_page = isset($brand_data['current_page']) ? $brand_data['current_page'] : 1;
                        break;
                    }
                }
            }

            // If no tire brand to process, check wheels
            if (!$current_brand && !empty($batch_state['wheels'])) {
                foreach ($batch_state['wheels'] as $brand_idx => $brand_data) {
                    if (!isset($brand_data['completed']) || !$brand_data['completed']) {
                        $current_type = 'wheel';
                        $current_brand = $brand_data;
                        $current_brand_idx = $brand_idx;
                        $current_page = isset($brand_data['current_page']) ? $brand_data['current_page'] : 1;
                        break;
                    }
                }
            }

            // No more brands to process
            if (!$current_brand) {
                break;
            }

            // Process pages for current brand
            $has_more = true;
            $brand_pages_processed = 0;
            
            while ($has_more && $pages_processed < $max_pages_per_batch) {
                try {
                    // Fetch products from API
                    if ($current_type === 'tire') {
                        $response = $api_client->get_tires($current_page, $page_size, $current_brand['brand_id'], true);
                    } else {
                        $response = $api_client->get_wheels($current_page, $page_size, $current_brand['brand_id'], true);
                    }

                    if (!$response || !isset($response['products']) || empty($response['products'])) {
                        // No more products for this brand - mark as completed
                        $has_more = false;
                        if ($current_type === 'tire' && $current_brand_idx !== null) {
                            $batch_state['tires'][$current_brand_idx]['completed'] = true;
                        } elseif ($current_type === 'wheel' && $current_brand_idx !== null) {
                            $batch_state['wheels'][$current_brand_idx]['completed'] = true;
                        }
                        break;
                    }

                    $products = $response['products'];

                    // Process products in bulk
                    $bulk_result = self::sync_products_bulk($products, $current_type);

                    // Returned by AutoSync (resets the missing-from-API counter; misses are only
                    // counted by the full cron run)
                    if (self::tracking_enabled()) {
                        $seen_field = ($current_type === 'tire') ? 'PartNumber' : 'Pn';
                        $seen_skus = array();
                        foreach ($products as $seen_product) {
                            if (is_object($seen_product) && !empty($seen_product->$seen_field)) {
                                $seen_skus[] = (string) $seen_product->$seen_field;
                            }
                        }
                        ASM_Hash_Manager::touch_last_seen($seen_skus, current_time('mysql'));
                    }
                    $batch_stats['products_processed'] += $bulk_result['processed'];
                    $batch_stats['updated'] += $bulk_result['updated'];
                    $batch_stats['skipped'] += $bulk_result['skipped'];
                    $batch_stats['errors'] += $bulk_result['errors'];

                    // Check if there are more pages for this brand
                    $has_more = isset($response['has_more']) ? $response['has_more'] : (count($products) >= $page_size);
                    $pages_processed++;
                    $brand_pages_processed++;
                    
                    if ($has_more) {
                        $current_page++;
                        // Update page number in batch state
                        if ($current_type === 'tire' && $current_brand_idx !== null) {
                            $batch_state['tires'][$current_brand_idx]['current_page'] = $current_page;
                        } elseif ($current_type === 'wheel' && $current_brand_idx !== null) {
                            $batch_state['wheels'][$current_brand_idx]['current_page'] = $current_page;
                        }
                    } else {
                        // No more pages - mark brand as completed
                        if ($current_type === 'tire' && $current_brand_idx !== null) {
                            $batch_state['tires'][$current_brand_idx]['completed'] = true;
                        } elseif ($current_type === 'wheel' && $current_brand_idx !== null) {
                            $batch_state['wheels'][$current_brand_idx]['completed'] = true;
                        }
                    }
                } catch (Exception $e) {
                    $batch_stats['errors']++;
                    // ASM_Logger::error('Error fetching products for price/stock sync batch', array(
                    //     'brand' => $current_brand['brand_name'],
                    //     'type' => $current_type,
                    //     'page' => $current_page,
                    //     'error' => $e->getMessage()
                    // ));
                    // Mark brand as completed on error to avoid infinite loops
                    if ($current_type === 'tire' && $current_brand_idx !== null) {
                        $batch_state['tires'][$current_brand_idx]['completed'] = true;
                    } elseif ($current_type === 'wheel' && $current_brand_idx !== null) {
                        $batch_state['wheels'][$current_brand_idx]['completed'] = true;
                    }
                    $has_more = false;
                    break;
                }
            }
            
            // If brand still has more pages but we've reached max_pages_per_batch, update page number
            if ($has_more && $pages_processed >= $max_pages_per_batch) {
                if ($current_type === 'tire' && $current_brand_idx !== null) {
                    $batch_state['tires'][$current_brand_idx]['current_page'] = $current_page;
                } elseif ($current_type === 'wheel' && $current_brand_idx !== null) {
                    $batch_state['wheels'][$current_brand_idx]['current_page'] = $current_page;
                }
            }
        }

        // Calculate brand progress
        $total_brands = 0;
        $completed_brands = 0;
        $current_brand_num = 0;
        $current_brand_name = '';
        
        // Count total and completed brands
        if (!empty($batch_state['tires'])) {
            $total_brands += count($batch_state['tires']);
            foreach ($batch_state['tires'] as $brand) {
                if (isset($brand['completed']) && $brand['completed']) {
                    $completed_brands++;
                }
            }
        }
        if (!empty($batch_state['wheels'])) {
            $total_brands += count($batch_state['wheels']);
            foreach ($batch_state['wheels'] as $brand) {
                if (isset($brand['completed']) && $brand['completed']) {
                    $completed_brands++;
                }
            }
        }
        
        // Find current brand being processed and calculate its position
        if ($current_brand && isset($current_brand['brand_name'])) {
            $current_brand_name = $current_brand['brand_name'];
            // Calculate brand number (1-based) - count all brands up to and including current
            $brand_counter = 0;
            
            // Count tire brands
            if (!empty($batch_state['tires'])) {
                foreach ($batch_state['tires'] as $brand_idx => $brand_data) {
                    $brand_counter++;
                    if ($brand_idx === $current_brand_idx && $current_type === 'tire') {
                        $current_brand_num = $brand_counter;
                        break;
                    }
                }
            }
            
            // If not found in tires, check wheels
            if ($current_brand_num == 0 && !empty($batch_state['wheels'])) {
                // Start counter from tire count
                $brand_counter = !empty($batch_state['tires']) ? count($batch_state['tires']) : 0;
                foreach ($batch_state['wheels'] as $brand_idx => $brand_data) {
                    $brand_counter++;
                    if ($brand_idx === $current_brand_idx && $current_type === 'wheel') {
                        $current_brand_num = $brand_counter;
                        break;
                    }
                }
            }
        }

        // Check if all brands are completed
        $all_completed = true;
        if (!empty($batch_state['tires'])) {
            foreach ($batch_state['tires'] as $brand) {
                if (!isset($brand['completed']) || !$brand['completed']) {
                    $all_completed = false;
                    break;
                }
            }
        }
        if ($all_completed && !empty($batch_state['wheels'])) {
            foreach ($batch_state['wheels'] as $brand) {
                if (!isset($brand['completed']) || !$brand['completed']) {
                    $all_completed = false;
                    break;
                }
            }
        }

        // Report-only mode: add this batch's "would block" products to the stored list
        if (self::tracking_enabled() && !empty(self::$pending_report)) {
            self::save_zero_stock_report(false);
        }

        return array(
            'batch_state' => $batch_state,
            'batch_stats' => $batch_stats,
            'completed' => $all_completed,
            'current_type' => $current_type,
            'current_brand_name' => $current_brand_name,
            'current_brand_num' => $current_brand_num,
            'total_brands' => $total_brands,
            'completed_brands' => $completed_brands
        );
    }

    /**
     * Clear legacy WordPress cron events for price/stock sync.
     */
    public static function unregister_cron() {
        return wp_clear_scheduled_hook(self::CRON_HOOK) !== false;
    }

    /**
     * Save sync status after completion
     *
     * @param array $stats Sync statistics
     * @param string $sync_type 'manual' or 'cron'
     */
    public static function save_sync_status($stats, $sync_type = 'manual') {
        try {
            $sync_data = ASM_Price_Stock_Sync_Status_Manager::format_sync_data_from_stats($stats, $sync_type);
            ASM_Price_Stock_Sync_Status_Manager::save_sync_status($sync_data);
        } catch (Exception $e) {
            // ASM_Logger::error('Failed to save price/stock sync status', array(
            //     'error' => $e->getMessage()
            // ));
        }
    }

    /**
     * Bulk insert/update meta values using true bulk SQL operations
     * Same approach as full product sync for maximum performance
     *
     * @param array $meta_array Array of meta data: product_id, meta_key, meta_value
     * @param string $table_prefix Database table prefix
     */
    private static function bulk_insert_meta($meta_array, $table_prefix) {
        global $wpdb;
        
        $table = $table_prefix . 'postmeta';
        
        if (empty($meta_array)) {
            return;
        }
        
        // Filter out invalid product IDs
        $valid_meta = array();
        foreach ($meta_array as $meta) {
            if (is_numeric($meta['product_id']) && intval($meta['product_id']) > 0) {
                $valid_meta[] = $meta;
            }
        }
        
        if (empty($valid_meta)) {
            return;
        }
        
        // Group meta by product_id for batch deletion
        $product_meta_keys = array();
        foreach ($valid_meta as $meta) {
            $product_id = intval($meta['product_id']);
            $meta_key = esc_sql($meta['meta_key']);
            if (!isset($product_meta_keys[$product_id])) {
                $product_meta_keys[$product_id] = array();
            }
            if (!in_array($meta_key, $product_meta_keys[$product_id])) {
                $product_meta_keys[$product_id][] = $meta_key;
            }
        }
        
        // Batch delete existing meta (one query per product)
        foreach ($product_meta_keys as $product_id => $meta_keys) {
            if (empty($meta_keys)) {
                continue;
            }
            $keys_sql = "'" . implode("','", array_map('esc_sql', $meta_keys)) . "'";
            $delete_sql = "DELETE FROM {$table} WHERE post_id = {$product_id} AND meta_key IN ({$keys_sql})";
            $wpdb->query($delete_sql);
        }
        
        // Process in chunks of 1000 to avoid query size limits
        $chunk_size = 1000;
        $chunks = array_chunk($valid_meta, $chunk_size);
        
        foreach ($chunks as $chunk) {
            $values = array();
            
            foreach ($chunk as $meta) {
                $product_id = intval($meta['product_id']);
                $meta_key = esc_sql($meta['meta_key']);
                // Handle serialized data properly - use addslashes for serialized strings
                $meta_value = is_serialized($meta['meta_value']) 
                    ? addslashes($meta['meta_value']) 
                    : esc_sql($meta['meta_value']);
                
                $values[] = "({$product_id}, '{$meta_key}', '{$meta_value}')";
            }
            
            if (empty($values)) {
                continue;
            }
            
            // Multi-row INSERT - true bulk operation
            $values_sql = implode(',', $values);
            $insert_sql = "INSERT INTO {$table} (post_id, meta_key, meta_value) VALUES {$values_sql}";
            
            $result = $wpdb->query($insert_sql);
            
            if ($result === false) {
                // ASM_Logger::error('Failed to bulk insert meta in price/stock sync', array(
                //     'error' => $wpdb->last_error,
                //     'chunk_size' => count($chunk)
                // ));
            }
        }
    }
}

