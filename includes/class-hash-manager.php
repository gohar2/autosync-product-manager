<?php
/**
 * Hash Manager Class
 *
 * Manages product hash storage and comparison for change detection
 * Uses SHA-256 hashing to detect product data changes
 *
 * @package AutoSync_Product_Manager
 * @since 0.1.0
 */

// Exit if accessed directly
if (!defined('ABSPATH')) {
    exit;
}

require_once ASM_PLUGIN_DIR . 'includes/class-logger.php';

class ASM_Hash_Manager {

    /**
     * Table name (without prefix)
     */
    private static $table_name = 'asm_product_hashes';

    /**
     * Get full table name with prefix
     */
    public static function get_table_name() {
        global $wpdb;
        return $wpdb->prefix . self::$table_name;
    }

    /**
     * Hash table schema version. Bump when the table structure changes so
     * maybe_upgrade() applies it on sites that update files without reactivating.
     */
    const DB_VERSION = '3';

    /**
     * Columns added in schema version 3 (unsellable-product rules).
     */
    private static $block_columns = array(
        'last_seen_at' => 'datetime DEFAULT NULL',
        'missed_runs'  => 'smallint(5) UNSIGNED NOT NULL DEFAULT 0',
        'blocked'      => 'tinyint(1) NOT NULL DEFAULT 0',
        'block_reason' => 'varchar(40) DEFAULT NULL',
        'blocked_at'   => 'datetime DEFAULT NULL',
        'removed_at'   => 'datetime DEFAULT NULL',
    );

    /**
     * Option holding the applied schema version.
     */
    const DB_VERSION_OPTION = 'asm_hash_db_version';

    /**
     * Option holding the date zero_since was seeded for products already at 0 (deploy date).
     */
    const ZERO_SINCE_SEEDED_OPTION = 'asm_zero_since_seeded_at';

    /**
     * Apply schema changes on sites that were updated in place (activation hook
     * does not run on a file upload). Cheap when up to date: one autoloaded option read.
     */
    public static function maybe_upgrade() {
        if (get_option(self::DB_VERSION_OPTION) === self::DB_VERSION) {
            return;
        }

        global $wpdb;
        $table_name = self::get_table_name();
        $table_exists = $wpdb->get_var("SHOW TABLES LIKE '{$table_name}'") === $table_name;
        if (!$table_exists) {
            // Plugin not set up yet - activation / hash table creation handles it.
            return;
        }

        self::create_table();

        // Only mark as done when the columns really exist, so a failed ALTER retries next load.
        if (!self::zero_since_column_exists() || !self::block_columns_exist()) {
            return;
        }

        self::seed_zero_since_on_deploy();
        self::sync_block_state_from_meta();

        // Redirect table used when blocked products are removed.
        require_once ASM_PLUGIN_DIR . 'includes/class-unsellable-remover.php';
        ASM_Unsellable_Remover::create_table();

        update_option(self::DB_VERSION_OPTION, self::DB_VERSION, true);
    }

    /**
     * Whether all schema-3 columns exist on the hash table.
     */
    public static function block_columns_exist() {
        global $wpdb;
        $table_name = self::get_table_name();
        $columns = $wpdb->get_col("SHOW COLUMNS FROM {$table_name}");
        if (empty($columns)) {
            return false;
        }
        foreach (array_keys(self::$block_columns) as $column) {
            if (!in_array($column, $columns, true)) {
                return false;
            }
        }
        return true;
    }

    /**
     * Products blocked before schema 3 only have the _asm_block_reason meta:
     * copy that state onto their hash rows (one query, runs during the upgrade).
     */
    public static function sync_block_state_from_meta() {
        global $wpdb;
        $table_name = self::get_table_name();
        $wpdb->query(
            "UPDATE {$table_name} h
             INNER JOIN {$wpdb->postmeta} r ON r.post_id = h.product_id AND r.meta_key = '_asm_block_reason'
             LEFT JOIN {$wpdb->postmeta} a ON a.post_id = h.product_id AND a.meta_key = '_asm_blocked_at'
             SET h.blocked = 1, h.block_reason = r.meta_value, h.blocked_at = COALESCE(a.meta_value, NOW())
             WHERE h.blocked = 0 AND h.product_id IS NOT NULL AND r.meta_value <> ''"
        );
    }

    /**
     * Run an UPDATE ... WHERE sku IN (...) in chunks.
     *
     * @param string $set_sql   SET clause with placeholders (without "SET")
     * @param array  $set_args  Values for the SET placeholders
     * @param array  $skus      SKUs
     * @param string $where_sql Extra WHERE condition (optional)
     */
    private static function update_skus($set_sql, $set_args, $skus, $where_sql = '') {
        global $wpdb;

        if (empty($skus)) {
            return;
        }

        $table_name = self::get_table_name();
        foreach (array_chunk(array_values(array_unique(array_map('strval', $skus))), 200) as $chunk) {
            $placeholders = implode(',', array_fill(0, count($chunk), '%s'));
            $sql = "UPDATE {$table_name} SET {$set_sql} WHERE sku IN ({$placeholders})" . ($where_sql !== '' ? " AND {$where_sql}" : '');
            $wpdb->query($wpdb->prepare($sql, array_merge($set_args, $chunk)));
        }
    }

    /**
     * Mark SKUs as returned by AutoSync in this run (resets the missing-from-API counter).
     *
     * @param array  $skus     SKUs returned by the API
     * @param string $datetime Run time (site time)
     */
    public static function touch_last_seen($skus, $datetime) {
        self::update_skus('last_seen_at = %s, missed_runs = 0', array($datetime), $skus);
    }

    /**
     * Count one missed run for every SKU of these brands that AutoSync did not return in this run.
     * A brand is left out when more than half of its products (and more than 20) went missing at
     * once: that looks like an API problem, not discontinued products.
     *
     * @param array  $brand_names  Brand names as stored in the hash table (API "Brand" field)
     * @param string $product_type 'tire' or 'wheel'
     * @param string $run_start    Run start time (site time); rows seen before it are missing
     * @return array Brands skipped by the safety check: brand => array(total, unseen)
     */
    public static function count_missed_run($brand_names, $product_type, $run_start) {
        global $wpdb;

        $brand_names = array_values(array_unique(array_filter(array_map('strval', (array) $brand_names), 'strlen')));
        if (empty($brand_names) || empty($run_start)) {
            return array();
        }

        $table_name = self::get_table_name();
        $placeholders = implode(',', array_fill(0, count($brand_names), '%s'));

        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT brand, COUNT(*) AS total,
                    SUM(CASE WHEN last_seen_at IS NULL OR last_seen_at < %s THEN 1 ELSE 0 END) AS unseen
             FROM {$table_name}
             WHERE product_type = %s AND removed_at IS NULL AND brand IN ({$placeholders})
             GROUP BY brand",
            array_merge(array($run_start, $product_type), $brand_names)
        ));

        $safe = array();
        $skipped = array();
        foreach ((array) $rows as $row) {
            $total = (int) $row->total;
            $unseen = (int) $row->unseen;
            if ($unseen > 20 && $unseen > $total * 0.5) {
                $skipped[$row->brand] = array('total' => $total, 'unseen' => $unseen);
                continue;
            }
            if ($unseen > 0) {
                $safe[] = $row->brand;
            }
        }

        if (!empty($safe)) {
            $placeholders = implode(',', array_fill(0, count($safe), '%s'));
            $wpdb->query($wpdb->prepare(
                "UPDATE {$table_name}
                 SET missed_runs = LEAST(missed_runs + 1, 65535)
                 WHERE product_type = %s AND removed_at IS NULL AND brand IN ({$placeholders})
                   AND (last_seen_at IS NULL OR last_seen_at < %s)",
                array_merge(array($product_type), $safe, array($run_start))
            ));
        }

        return $skipped;
    }

    /**
     * SKUs of these brands missing from AutoSync for at least $min_runs completed runs in a row
     * that are not blocked yet.
     *
     * @return array Rows with sku, product_id
     */
    public static function get_missing_unblocked($brand_names, $product_type, $min_runs = 2) {
        global $wpdb;

        $brand_names = array_values(array_unique(array_filter(array_map('strval', (array) $brand_names), 'strlen')));
        if (empty($brand_names)) {
            return array();
        }

        $table_name = self::get_table_name();
        $placeholders = implode(',', array_fill(0, count($brand_names), '%s'));
        return (array) $wpdb->get_results($wpdb->prepare(
            "SELECT sku, product_id FROM {$table_name}
             WHERE product_type = %s AND brand IN ({$placeholders})
               AND missed_runs >= %d AND blocked = 0 AND removed_at IS NULL",
            array_merge(array($product_type), $brand_names, array((int) $min_runs))
        ));
    }

    /**
     * Store the block state on the hash row (kept when the product is removed).
     */
    public static function set_block_state($sku, $reason, $datetime) {
        self::update_skus('blocked = 1, block_reason = %s, blocked_at = %s', array($reason, $datetime), array($sku));
    }

    /**
     * Clear the block state on the hash row.
     */
    public static function clear_block_state($sku) {
        self::update_skus('blocked = 0, block_reason = NULL, blocked_at = NULL', array(), array($sku), 'removed_at IS NULL');
    }

    /**
     * A SKU AutoSync returns but that has no product (for example a new product with no price, which is
     * not created): keep a hash row marked blocked so it shows on the review list. An existing block
     * reason and date are kept. The empty hash makes the full sync look at the SKU again next time.
     */
    public static function mark_sku_blocked_without_product($sku, $reason, $product_type, $brand, $datetime) {
        global $wpdb;

        if (empty($sku)) {
            return false;
        }

        $table_name = self::get_table_name();
        $result = $wpdb->query($wpdb->prepare(
            "INSERT INTO {$table_name} (sku, hash, product_type, brand, blocked, block_reason, blocked_at)
             VALUES (%s, '', %s, %s, 1, %s, %s)
             ON DUPLICATE KEY UPDATE
                block_reason = IF(blocked = 1, block_reason, VALUES(block_reason)),
                blocked_at = IF(blocked = 1, blocked_at, VALUES(blocked_at)),
                blocked = 1",
            $sku, $product_type, $brand, $reason, $datetime
        ));
        return $result !== false;
    }

    /**
     * Mark a SKU as removed (product trashed). The importer skips removed SKUs.
     */
    public static function mark_removed($sku, $datetime) {
        self::update_skus('removed_at = %s', array($datetime), array($sku));
    }

    /**
     * Removed SKUs out of a list (one query per 200 SKUs).
     *
     * @param array $skus SKUs
     * @return array Removed SKUs (values)
     */
    public static function get_removed_skus($skus) {
        global $wpdb;

        if (empty($skus) || !self::block_state_ready()) {
            return array();
        }

        $table_name = self::get_table_name();
        $removed = array();
        foreach (array_chunk(array_values(array_unique(array_map('strval', $skus))), 200) as $chunk) {
            $placeholders = implode(',', array_fill(0, count($chunk), '%s'));
            $found = $wpdb->get_col($wpdb->prepare(
                "SELECT sku FROM {$table_name} WHERE removed_at IS NOT NULL AND sku IN ({$placeholders})",
                $chunk
            ));
            if (!empty($found)) {
                $removed = array_merge($removed, $found);
            }
        }
        return $removed;
    }

    /**
     * True when the SKU was removed by the unsellable-product rules.
     */
    public static function is_sku_removed($sku) {
        return !empty(self::get_removed_skus(array($sku)));
    }

    /**
     * Clear a block completely (Hash Management "Clear block"): the next syncs look at the SKU
     * again from scratch, and the full sync recreates the product if it no longer exists.
     */
    public static function reset_block($sku) {
        self::update_skus(
            "blocked = 0, block_reason = NULL, blocked_at = NULL, removed_at = NULL,
             missed_runs = 0, last_seen_at = NULL, zero_since = NULL, price_stock_hash = NULL, hash = ''",
            array(),
            array($sku)
        );
    }

    /**
     * Whether the schema-3 columns are in place (cached per request).
     */
    public static function block_state_ready() {
        static $ready = null;
        if ($ready === null) {
            $ready = (get_option(self::DB_VERSION_OPTION) === self::DB_VERSION);
        }
        return $ready;
    }

    /**
     * Blocked rows for the admin lists.
     *
     * @param string $reason Only this reason ('' for all)
     * @param int    $limit  Max rows
     * @return array Rows
     */
    public static function get_blocked_rows($reason = '', $limit = 500) {
        global $wpdb;

        if (!self::block_state_ready()) {
            return array();
        }

        $table_name = self::get_table_name();
        if ($reason !== '') {
            return (array) $wpdb->get_results($wpdb->prepare(
                "SELECT sku, product_id, product_type, brand, block_reason, blocked_at, removed_at, missed_runs
                 FROM {$table_name} WHERE blocked = 1 AND block_reason = %s
                 ORDER BY blocked_at DESC LIMIT %d",
                $reason, (int) $limit
            ));
        }
        return (array) $wpdb->get_results($wpdb->prepare(
            "SELECT sku, product_id, product_type, brand, block_reason, blocked_at, removed_at, missed_runs
             FROM {$table_name} WHERE blocked = 1
             ORDER BY blocked_at DESC LIMIT %d",
            (int) $limit
        ));
    }

    /**
     * Blocked / removed counts per reason.
     *
     * @return array reason => array(blocked, removed)
     */
    public static function get_block_counts() {
        global $wpdb;

        if (!self::block_state_ready()) {
            return array();
        }

        $table_name = self::get_table_name();
        $rows = $wpdb->get_results(
            "SELECT block_reason, COUNT(*) AS total, SUM(CASE WHEN removed_at IS NULL THEN 0 ELSE 1 END) AS removed
             FROM {$table_name} WHERE blocked = 1 GROUP BY block_reason"
        );
        $counts = array();
        foreach ((array) $rows as $row) {
            $counts[(string) $row->block_reason] = array(
                'blocked' => (int) $row->total - (int) $row->removed,
                'removed' => (int) $row->removed,
            );
        }
        return $counts;
    }

    /**
     * On product deletion: keep the hash row of blocked / removed SKUs (so the full sync does not
     * recreate them), delete the others as before.
     */
    public static function delete_hash_unless_blocked($sku) {
        global $wpdb;

        if (empty($sku)) {
            return false;
        }

        if (self::block_state_ready()) {
            $table_name = self::get_table_name();
            $kept = $wpdb->query($wpdb->prepare(
                "UPDATE {$table_name} SET product_id = NULL WHERE sku = %s AND (blocked = 1 OR removed_at IS NOT NULL)",
                $sku
            ));
            if ($kept) {
                return true;
            }
        }

        return self::delete_hash($sku);
    }

    /**
     * Whether the zero_since column exists on the hash table.
     */
    public static function zero_since_column_exists() {
        global $wpdb;
        $table_name = self::get_table_name();
        $column = $wpdb->get_results("SHOW COLUMNS FROM {$table_name} LIKE 'zero_since'");
        return !empty($column);
    }

    /**
     * One-time: products already at 0 stock when this ships get zero_since = deploy date,
     * so they don't all get blocked at once (client requirement).
     */
    public static function seed_zero_since_on_deploy() {
        global $wpdb;

        if (get_option(self::ZERO_SINCE_SEEDED_OPTION)) {
            return;
        }

        $table_name = self::get_table_name();
        $now = current_time('mysql');

        $wpdb->query($wpdb->prepare(
            "UPDATE {$table_name} h
             INNER JOIN {$wpdb->postmeta} stock ON stock.post_id = h.product_id AND stock.meta_key = '_stock'
             INNER JOIN {$wpdb->postmeta} manage ON manage.post_id = h.product_id AND manage.meta_key = '_manage_stock'
             SET h.zero_since = %s
             WHERE h.zero_since IS NULL
               AND h.product_id IS NOT NULL
               AND manage.meta_value = 'yes'
               AND stock.meta_value <> ''
               AND CAST(stock.meta_value AS DECIMAL(20,4)) <= 0",
            $now
        ));

        update_option(self::ZERO_SINCE_SEEDED_OPTION, $now, false);
    }

    /**
     * Start the zero-stock timer for SKUs (inventory went from above 0 to 0).
     * Never overwrites a timer that is already running.
     *
     * @param array  $skus     SKUs
     * @param string $datetime MySQL datetime (site time)
     */
    public static function set_zero_since($skus, $datetime) {
        global $wpdb;

        if (empty($skus) || empty($datetime)) {
            return;
        }

        $table_name = self::get_table_name();
        foreach (array_chunk(array_values(array_unique($skus)), 200) as $chunk) {
            $placeholders = implode(',', array_fill(0, count($chunk), '%s'));
            $wpdb->query($wpdb->prepare(
                "UPDATE {$table_name} SET zero_since = %s WHERE zero_since IS NULL AND sku IN ({$placeholders})",
                array_merge(array($datetime), $chunk)
            ));
        }
    }

    /**
     * Clear the zero-stock timer for SKUs (inventory went back above 0).
     *
     * @param array $skus SKUs
     */
    public static function clear_zero_since($skus) {
        global $wpdb;

        if (empty($skus)) {
            return;
        }

        $table_name = self::get_table_name();
        foreach (array_chunk(array_values(array_unique($skus)), 200) as $chunk) {
            $placeholders = implode(',', array_fill(0, count($chunk), '%s'));
            $wpdb->query($wpdb->prepare(
                "UPDATE {$table_name} SET zero_since = NULL WHERE zero_since IS NOT NULL AND sku IN ({$placeholders})",
                $chunk
            ));
        }
    }

    /**
     * Create hash table on plugin activation
     */
    public static function create_table() {
        global $wpdb;
        
        $table_name = self::get_table_name();
        $charset_collate = $wpdb->get_charset_collate();

        $sql = "CREATE TABLE IF NOT EXISTS {$table_name} (
            id bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT,
            sku varchar(255) NOT NULL,
            hash varchar(64) NOT NULL,
            price_stock_hash varchar(64) DEFAULT NULL,
            product_id bigint(20) UNSIGNED DEFAULT NULL,
            product_type varchar(20) DEFAULT NULL,
            brand varchar(255) DEFAULT NULL,
            zero_since datetime DEFAULT NULL,
            last_seen_at datetime DEFAULT NULL,
            missed_runs smallint(5) UNSIGNED NOT NULL DEFAULT 0,
            blocked tinyint(1) NOT NULL DEFAULT 0,
            block_reason varchar(40) DEFAULT NULL,
            blocked_at datetime DEFAULT NULL,
            removed_at datetime DEFAULT NULL,
            last_updated datetime DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            created_at datetime DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            UNIQUE KEY sku (sku),
            KEY hash (hash),
            KEY price_stock_hash (price_stock_hash),
            KEY product_id (product_id),
            KEY product_type (product_type),
            KEY brand (brand),
            KEY blocked (blocked)
        ) {$charset_collate};";
        
        require_once(ABSPATH . 'wp-admin/includes/upgrade.php');
        dbDelta($sql);
        
        // Add brand column if table exists but column doesn't (for existing installations)
        $table_exists = $wpdb->get_var("SHOW TABLES LIKE '{$table_name}'") === $table_name;
        if ($table_exists) {
            $column_exists = $wpdb->get_results("SHOW COLUMNS FROM {$table_name} LIKE 'brand'");
            if (empty($column_exists)) {
                $wpdb->query("ALTER TABLE {$table_name} ADD COLUMN brand varchar(255) DEFAULT NULL AFTER product_type");
                // Check if index already exists before adding
                $index_exists = $wpdb->get_results("SHOW INDEX FROM {$table_name} WHERE Key_name = 'brand'");
                if (empty($index_exists)) {
                    $wpdb->query("ALTER TABLE {$table_name} ADD KEY brand (brand)");
                }
                // ASM_Logger::info('Added brand column to existing hash table');
            }
            
            // Add price_stock_hash column if table exists but column doesn't (for existing installations)
            $price_stock_hash_exists = $wpdb->get_results("SHOW COLUMNS FROM {$table_name} LIKE 'price_stock_hash'");
            if (empty($price_stock_hash_exists)) {
                $wpdb->query("ALTER TABLE {$table_name} ADD COLUMN price_stock_hash varchar(64) DEFAULT NULL AFTER hash");
                // Check if index already exists before adding
                $index_exists = $wpdb->get_results("SHOW INDEX FROM {$table_name} WHERE Key_name = 'price_stock_hash'");
                if (empty($index_exists)) {
                    $wpdb->query("ALTER TABLE {$table_name} ADD KEY price_stock_hash (price_stock_hash)");
                }
                // ASM_Logger::info('Added price_stock_hash column to existing hash table');
            }

            // Add zero_since column if table exists but column doesn't (for existing installations)
            if (!self::zero_since_column_exists()) {
                $wpdb->query("ALTER TABLE {$table_name} ADD COLUMN zero_since datetime DEFAULT NULL AFTER brand");
            }

            // Schema 3 columns (unsellable-product rules), added in one ALTER so a big table is rebuilt once
            $existing_columns = $wpdb->get_col("SHOW COLUMNS FROM {$table_name}");
            if (!empty($existing_columns)) {
                $add = array();
                $after = 'zero_since';
                foreach (self::$block_columns as $column => $definition) {
                    if (!in_array($column, $existing_columns, true)) {
                        $add[] = "ADD COLUMN {$column} {$definition} AFTER {$after}";
                    }
                    $after = $column;
                }
                $index_exists = $wpdb->get_results("SHOW INDEX FROM {$table_name} WHERE Key_name = 'blocked'");
                if (empty($index_exists)) {
                    $add[] = 'ADD KEY blocked (blocked)';
                }
                if (!empty($add)) {
                    $wpdb->query("ALTER TABLE {$table_name} " . implode(', ', $add));
                }
            }
        }

        require_once(ABSPATH . 'wp-admin/includes/upgrade.php');
        dbDelta($sql);

        // ASM_Logger::info('Hash table created successfully', array(
        //     'table_name' => $table_name
        // ));
    }

    /**
     * Drop hash table (for uninstall)
     */
    public static function drop_table() {
        global $wpdb;
        
        $table_name = self::get_table_name();
        $wpdb->query("DROP TABLE IF EXISTS {$table_name}");

        // ASM_Logger::info('Hash table dropped', array(
        //     'table_name' => $table_name
        // ));
    }

    /**
     * Truncate hash table (empty all data but keep table structure)
     *
     * @return array Results with status
     */
    public static function truncate_table() {
        global $wpdb;
        
        $results = array(
            'success' => false,
            'message' => '',
            'rows_deleted' => 0
        );
        
        try {
            $table_name = self::get_table_name();
            
            // Check if table exists
            $table_exists = $wpdb->get_var("SHOW TABLES LIKE '{$table_name}'") === $table_name;
            
            if (!$table_exists) {
                $results['message'] = 'Hash table does not exist';
                return $results;
            }
            
            // Get count before truncate
            $count_before = self::get_total_count();
            
            // Rows of blocked / removed SKUs are kept: without them the next full sync
            // would recreate removed products and forget why products were blocked.
            $kept = 0;
            if (self::block_state_ready()) {
                $kept = (int) $wpdb->get_var("SELECT COUNT(*) FROM {$table_name} WHERE blocked = 1 OR removed_at IS NOT NULL");
            }

            if ($kept > 0) {
                $wpdb->query("DELETE FROM {$table_name} WHERE blocked = 0 AND removed_at IS NULL");
            } else {
                // Truncate table (faster than DELETE and resets AUTO_INCREMENT)
                $wpdb->query("TRUNCATE TABLE {$table_name}");
            }

            // Verify truncation
            $count_after = self::get_total_count();

            if ($kept > 0 && $count_after === $kept) {
                $results['success'] = true;
                $results['rows_deleted'] = $count_before - $kept;
                $results['message'] = sprintf(
                    'Hash table emptied. %d records deleted, %d records of blocked/removed products kept.',
                    $count_before - $kept,
                    $kept
                );
            } elseif ($count_after === 0) {
                $results['success'] = true;
                $results['rows_deleted'] = $count_before;
                $results['message'] = sprintf('Hash table emptied successfully. %d records deleted.', $count_before);
                
                // ASM_Logger::info('Hash table truncated', array(
                //     'table_name' => $table_name,
                //     'rows_deleted' => $count_before
                // ));
            } else {
                $results['message'] = 'Failed to truncate hash table. Some records may still exist.';
                // ASM_Logger::error('Failed to truncate hash table', array(
                //     'table_name' => $table_name,
                //     'count_before' => $count_before,
                //     'count_after' => $count_after
                // ));
            }
            
        } catch (Exception $e) {
            $results['message'] = 'Error truncating hash table: ' . $e->getMessage();
            // ASM_Logger::error('Exception truncating hash table', array(
            //     'error' => $e->getMessage(),
            //     'trace' => $e->getTraceAsString()
            // ));
        }
        
        return $results;
    }

    /**
     * Get total count of rows with price_stock_hash that need to be cleared
     *
     * @return int Count of rows
     */
    public static function get_price_stock_hash_count() {
        global $wpdb;
        
        $table_name = self::get_table_name();
        
        $count = $wpdb->get_var(
            "SELECT COUNT(*) FROM {$table_name} WHERE price_stock_hash IS NOT NULL"
        );
        
        return (int)$count;
    }

    /**
     * Empty price_stock_hash column in batches (set values to NULL)
     * Uses raw SQL query for performance - processes 500 rows at a time
     *
     * @param int $batch_size Number of rows to process per batch (default: 500)
     * @return array Result with success status, message, rows_updated, and has_more flag
     */
    public static function empty_price_stock_hash_batch($batch_size = 500) {
        global $wpdb;
        
        $table_name = self::get_table_name();
        $results = array(
            'success' => false,
            'message' => '',
            'rows_updated' => 0,
            'has_more' => false
        );

        try {
            // Check if table exists
            $table_exists = $wpdb->get_var("SHOW TABLES LIKE '{$table_name}'") === $table_name;
            
            if (!$table_exists) {
                $results['message'] = 'Hash table does not exist';
                return $results;
            }

            // Check if price_stock_hash column exists
            $column_exists = $wpdb->get_results(
                $wpdb->prepare(
                    "SHOW COLUMNS FROM {$table_name} LIKE %s",
                    'price_stock_hash'
                )
            );
            
            if (empty($column_exists)) {
                $results['message'] = 'price_stock_hash column does not exist in the hash table';
                return $results;
            }

            // Get IDs of rows to update (batch of 500)
            $batch_size = absint($batch_size); // Ensure it's a positive integer
            $ids_to_update = $wpdb->get_col(
                $wpdb->prepare(
                    "SELECT id FROM {$table_name} 
                     WHERE price_stock_hash IS NOT NULL 
                     LIMIT %d",
                    $batch_size
                )
            );
            
            if (empty($ids_to_update)) {
                $results['success'] = true;
                $results['rows_updated'] = 0;
                $results['has_more'] = false;
                $results['remaining'] = 0;
                $results['message'] = 'No more rows to clear';
                return $results;
            }
            
            // Prepare IDs for IN clause - sanitize all IDs
            $ids_sanitized = array_map('absint', $ids_to_update);
            $ids_placeholder = implode(',', $ids_sanitized);
            
            // Use raw SQL UPDATE query to set price_stock_hash to NULL for the batch
            // Since IDs are already sanitized as integers, this is safe
            $rows_updated = $wpdb->query(
                "UPDATE {$table_name} 
                 SET price_stock_hash = NULL 
                 WHERE id IN ({$ids_placeholder})"
            );

            if ($rows_updated === false) {
                $results['message'] = 'Failed to clear price_stock_hash. Database error: ' . $wpdb->last_error;
                // ASM_Logger::error('Failed to clear price_stock_hash batch', array(
                //     'error' => $wpdb->last_error
                // ));
                return $results;
            }

            // Check if there are more rows to process
            $remaining_count = self::get_price_stock_hash_count();
            $has_more = $remaining_count > 0;

            $results['success'] = true;
            $results['rows_updated'] = (int)$rows_updated;
            $results['has_more'] = $has_more;
            $results['remaining'] = $remaining_count;
            $results['message'] = $has_more 
                ? "Processed {$rows_updated} rows. {$remaining_count} remaining."
                : 'Price/Stock hash cleared successfully';
            
            // ASM_Logger::info('Price/Stock hash batch cleared', array(
            //     'rows_updated' => $results['rows_updated'],
            //     'remaining' => $remaining_count
            // ));

        } catch (Exception $e) {
            $results['message'] = 'Exception while clearing price_stock_hash: ' . $e->getMessage();
            // ASM_Logger::error('Exception clearing price_stock_hash batch', array(
            //     'error' => $e->getMessage(),
            //     'trace' => $e->getTraceAsString()
            // ));
        }

        return $results;
    }

    /**
     * Get hash for a SKU
     *
     * @param string $sku Product SKU
     * @return string|false Hash value or false if not found
     */
    public static function get_hash($sku) {
        global $wpdb;
        
        if (empty($sku)) {
            return false;
        }

        $table_name = self::get_table_name();
        $hash = $wpdb->get_var($wpdb->prepare(
            "SELECT hash FROM {$table_name} WHERE sku = %s LIMIT 1",
            $sku
        ));

        return $hash ? $hash : false;
    }

    /**
     * Get hash record for a SKU
     *
     * @param string $sku Product SKU
     * @return object|false Hash record or false if not found
     */
    public static function get_hash_record($sku) {
        global $wpdb;
        
        if (empty($sku)) {
            return false;
        }

        $table_name = self::get_table_name();
        $record = $wpdb->get_row($wpdb->prepare(
            "SELECT * FROM {$table_name} WHERE sku = %s LIMIT 1",
            $sku
        ));

        return $record ? $record : false;
    }

    /**
     * Save or update hash for a SKU
     *
     * @param string $sku Product SKU
     * @param string $hash SHA-256 hash
     * @param int|null $product_id Product ID
     * @param string|null $product_type Product type (wheel/tire)
     * @param string|null $brand Product brand
     * @param string|null $price_stock_hash Price and stock hash
     * @return bool Success
     */
    public static function save_hash($sku, $hash, $product_id = null, $product_type = null, $brand = null, $price_stock_hash = null) {
        global $wpdb;

        if (empty($sku)) {
            return false;
        }

        $table_name = self::get_table_name();

        // Check if hash exists for this SKU
        $existing = self::get_hash_record($sku);

        $update_data = array(
            'product_id' => $product_id,
            'product_type' => $product_type,
            'brand' => $brand,
            'last_updated' => current_time('mysql')
        );
        $update_format = array('%d', '%s', '%s', '%s');

        // Only overwrite the full hash if a real one was provided.
        // This lets price/stock sync seed a row without clobbering a prior full hash.
        if (!empty($hash)) {
            $update_data['hash'] = $hash;
            $update_format[] = '%s';
        }
        
        // Add price_stock_hash if provided
        if ($price_stock_hash !== null) {
            $update_data['price_stock_hash'] = $price_stock_hash;
            $update_format[] = '%s';
        }
        
        if ($existing) {
            // Update existing record
            $result = $wpdb->update(
                $table_name,
                $update_data,
                array('sku' => $sku),
                $update_format,
                array('%s')
            );
        } else {
            // Insert new record
            $insert_data = array(
                'sku' => $sku,
                'hash' => $hash,
                'product_id' => $product_id,
                'product_type' => $product_type,
                'brand' => $brand,
                'created_at' => current_time('mysql'),
                'last_updated' => current_time('mysql')
            );
            $insert_format = array('%s', '%s', '%d', '%s', '%s', '%s', '%s');
            
            // Add price_stock_hash if provided
            if ($price_stock_hash !== null) {
                $insert_data['price_stock_hash'] = $price_stock_hash;
                $insert_format[] = '%s';
            }
            
            $result = $wpdb->insert(
                $table_name,
                $insert_data,
                $insert_format
            );
        }

        if ($result === false) {
            // ASM_Logger::error('Failed to save hash', array(
            //     'sku' => $sku,
            //     'error' => $wpdb->last_error
            // ));
            return false;
        }

        return true;
    }

    /**
     * Get price_stock_hash for a SKU
     *
     * @param string $sku Product SKU
     * @return string|false Hash value or false if not found
     */
    public static function get_price_stock_hash($sku) {
        global $wpdb;
        
        if (empty($sku)) {
            return false;
        }

        $table_name = self::get_table_name();
        $hash = $wpdb->get_var($wpdb->prepare(
            "SELECT price_stock_hash FROM {$table_name} WHERE sku = %s LIMIT 1",
            $sku
        ));

        return $hash ? $hash : false;
    }

    /**
     * Batch get price_stock_hashes for multiple SKUs
     *
     * @param array $skus Array of SKUs
     * @return array Associative array: SKU => price_stock_hash (or false if not found)
     */
    public static function batch_get_price_stock_hashes($skus) {
        global $wpdb;
        
        if (empty($skus) || !is_array($skus)) {
            return array();
        }

        $table_name = self::get_table_name();
        
        // Prepare SKUs for IN clause
        $placeholders = implode(',', array_fill(0, count($skus), '%s'));
        $query = $wpdb->prepare(
            "SELECT sku, price_stock_hash FROM {$table_name} WHERE sku IN ({$placeholders})",
            $skus
        );

        $results = $wpdb->get_results($query, ARRAY_A);
        
        // Convert to associative array
        $hash_map = array();
        if ($results) {
            foreach ($results as $row) {
                $hash_map[$row['sku']] = $row['price_stock_hash'] ? $row['price_stock_hash'] : false;
            }
        }
        
        // Add false for SKUs not found
        foreach ($skus as $sku) {
            if (!isset($hash_map[$sku])) {
                $hash_map[$sku] = false;
            }
        }

        return $hash_map;
    }

    /**
     * Batch get hash records for multiple SKUs (includes all hash data)
     *
     * @param array $skus Array of SKUs
     * @return array Associative array: SKU => hash record object
     */
    public static function batch_get_hash_records($skus) {
        global $wpdb;
        
        if (empty($skus) || !is_array($skus)) {
            return array();
        }

        $table_name = self::get_table_name();
        
        // Prepare SKUs for IN clause
        $placeholders = implode(',', array_fill(0, count($skus), '%s'));
        $query = $wpdb->prepare(
            "SELECT * FROM {$table_name} WHERE sku IN ({$placeholders})",
            $skus
        );

        $results = $wpdb->get_results($query, OBJECT);
        
        // Convert to associative array
        $hash_map = array();
        if ($results) {
            foreach ($results as $row) {
                $hash_map[$row->sku] = $row;
            }
        }

        return $hash_map;
    }

    /**
     * Check if price_stock_hash exists and matches
     *
     * @param string $sku Product SKU
     * @param string $new_hash New hash to compare
     * @return bool True if hash matches, false if different or doesn't exist
     */
    public static function price_stock_hash_matches($sku, $new_hash) {
        $existing_hash = self::get_price_stock_hash($sku);
        
        if ($existing_hash === false) {
            // Hash doesn't exist
            return false;
        }

        // Compare hashes (case-sensitive)
        return hash_equals($existing_hash, $new_hash);
    }

    /**
     * Delete hash for a SKU
     *
     * @param string $sku Product SKU
     * @return bool Success
     */
    public static function delete_hash($sku) {
        global $wpdb;
        
        if (empty($sku)) {
            return false;
        }

        $table_name = self::get_table_name();
        $result = $wpdb->delete(
            $table_name,
            array('sku' => $sku),
            array('%s')
        );

        return $result !== false;
    }

    /**
     * Check if hash exists and matches
     *
     * @param string $sku Product SKU
     * @param string $new_hash New hash to compare
     * @return bool True if hash matches, false if different or doesn't exist
     */
    public static function hash_matches($sku, $new_hash) {
        $existing_hash = self::get_hash($sku);
        
        if ($existing_hash === false) {
            // Hash doesn't exist
            return false;
        }

        // Compare hashes (case-sensitive)
        return hash_equals($existing_hash, $new_hash);
    }

    /**
     * Get all hashes (for admin UI)
     *
     * @param int $limit Limit results
     * @param int $offset Offset
     * @return array Hash records
     */
    public static function get_all_hashes($limit = 100, $offset = 0) {
        global $wpdb;
        
        $table_name = self::get_table_name();
        $results = $wpdb->get_results($wpdb->prepare(
            "SELECT * FROM {$table_name} ORDER BY last_updated DESC LIMIT %d OFFSET %d",
            $limit,
            $offset
        ));

        return $results ? $results : array();
    }

    /**
     * Get total hash count
     *
     * @return int Total count
     */
    public static function get_total_count() {
        global $wpdb;
        
        $table_name = self::get_table_name();
        $count = $wpdb->get_var("SELECT COUNT(*) FROM {$table_name}");

        return intval($count);
    }

    /**
     * Batch get hashes for multiple SKUs
     *
     * @param array $skus Array of SKUs
     * @return array Associative array: SKU => hash
     */
    public static function batch_get_hashes($skus) {
        global $wpdb;
        
        if (empty($skus) || !is_array($skus)) {
            return array();
        }

        $table_name = self::get_table_name();
        
        // Prepare SKUs for IN clause
        $placeholders = implode(',', array_fill(0, count($skus), '%s'));
        $query = $wpdb->prepare(
            "SELECT sku, hash FROM {$table_name} WHERE sku IN ({$placeholders})",
            $skus
        );

        $results = $wpdb->get_results($query, ARRAY_A);
        
        // Convert to associative array
        $hash_map = array();
        if ($results) {
            foreach ($results as $row) {
                $hash_map[$row['sku']] = $row['hash'];
            }
        }

        return $hash_map;
    }

    /**
     * Batch save hashes
     *
     * @param array $hashes Array of arrays with keys: sku, hash, product_id, product_type, brand
     * @return int Number of hashes saved
     */
    public static function batch_save_hashes($hashes) {
        global $wpdb;
        
        if (empty($hashes) || !is_array($hashes)) {
            return 0;
        }

        $table_name = self::get_table_name();
        $saved = 0;

        // Process in chunks to avoid query size limits
        $chunks = array_chunk($hashes, 100);
        
        foreach ($chunks as $chunk) {
            $values = array();
            $placeholders = array();
            
            foreach ($chunk as $hash_data) {
                $sku = isset($hash_data['sku']) ? $hash_data['sku'] : '';
                $hash = isset($hash_data['hash']) ? $hash_data['hash'] : '';
                $price_stock_hash = isset($hash_data['price_stock_hash']) ? $hash_data['price_stock_hash'] : null;
                $product_id = isset($hash_data['product_id']) ? intval($hash_data['product_id']) : null;
                $product_type = isset($hash_data['product_type']) ? $hash_data['product_type'] : null;
                $brand = isset($hash_data['brand']) ? $hash_data['brand'] : null;
                
                if (empty($sku)) {
                    continue;
                }

                // Allow empty full hash so price/stock sync can seed a row;
                // ON DUPLICATE KEY clause below preserves any existing real hash.
                $sku_escaped = esc_sql($sku);
                $hash_escaped = esc_sql($hash !== null ? $hash : '');
                $price_stock_hash_escaped = $price_stock_hash ? "'" . esc_sql($price_stock_hash) . "'" : 'NULL';
                $product_id_escaped = $product_id ? intval($product_id) : 'NULL';
                $product_type_escaped = $product_type ? "'" . esc_sql($product_type) . "'" : 'NULL';
                $brand_escaped = $brand ? "'" . esc_sql($brand) . "'" : 'NULL';
                $now = esc_sql(current_time('mysql'));

                $values[] = "('{$sku_escaped}', '{$hash_escaped}', {$price_stock_hash_escaped}, {$product_id_escaped}, {$product_type_escaped}, {$brand_escaped}, '{$now}', '{$now}')";
            }

            if (empty($values)) {
                continue;
            }

            // Use INSERT ... ON DUPLICATE KEY UPDATE for batch upsert
            $values_sql = implode(',', $values);
            $sql = "INSERT INTO {$table_name} (sku, hash, price_stock_hash, product_id, product_type, brand, created_at, last_updated) 
                    VALUES {$values_sql}
                    ON DUPLICATE KEY UPDATE
                    hash = COALESCE(NULLIF(VALUES(hash), ''), hash),
                    price_stock_hash = COALESCE(VALUES(price_stock_hash), price_stock_hash),
                    product_id = COALESCE(VALUES(product_id), product_id),
                    product_type = COALESCE(VALUES(product_type), product_type),
                    brand = COALESCE(VALUES(brand), brand),
                    last_updated = VALUES(last_updated)";

            $result = $wpdb->query($sql);
            
            if ($result !== false) {
                $saved += count($chunk);
            }
        }

        return $saved;
    }

    /**
     * Create hash table structure (empty table only)
     * Hashes will be created automatically during bulk import operations
     *
     * @return array Results with status
     */
    public static function create_hash_table_structure() {
        $results = array(
            'success' => false,
            'message' => '',
            'table_exists' => false
        );

        try {
            // Check if table already exists
            global $wpdb;
            $table_name = self::get_table_name();
            $table_exists = $wpdb->get_var("SHOW TABLES LIKE '{$table_name}'") === $table_name;
            
            if ($table_exists) {
                $results['success'] = true;
                $results['table_exists'] = true;
                $results['message'] = 'Hash table already exists';
                // ASM_Logger::info('Hash table already exists', array(
                //     'table_name' => $table_name
                // ));
                return $results;
            }

            // Create the table
            self::create_table();
            
            // Verify table was created
            $table_exists_after = $wpdb->get_var("SHOW TABLES LIKE '{$table_name}'") === $table_name;
            
            if ($table_exists_after) {
                $results['success'] = true;
                $results['table_exists'] = true;
                $results['message'] = 'Hash table created successfully';
                // ASM_Logger::info('Hash table created successfully', array(
                //     'table_name' => $table_name
                // ));
            } else {
                $results['success'] = false;
                $results['message'] = 'Failed to create hash table';
                // ASM_Logger::error('Failed to verify hash table creation', array(
                //     'table_name' => $table_name,
                //     'wpdb_error' => $wpdb->last_error
                // ));
            }
            
        } catch (Exception $e) {
            $results['success'] = false;
            $results['message'] = 'Error creating hash table: ' . $e->getMessage();
            // ASM_Logger::error('Exception creating hash table', array(
            //     'error' => $e->getMessage(),
            //     'trace' => $e->getTraceAsString()
            // ));
        }

        return $results;
    }

    /**
     * Determine product type from product meta or categories
     *
     * @param WC_Product $product Product object
     * @return string Product type (wheel/tire)
     */
    private static function determine_product_type($product) {
        // Check StyleId meta (wheels have 'wgp-' prefix)
        $style_id = $product->get_meta('StyleId');
        if (!empty($style_id) && strpos($style_id, 'wgp-') === 0) {
            return 'wheel';
        }

        // Check ModelId meta (tires have 'tgp-' prefix)
        $model_id = $product->get_meta('ModelId');
        if (!empty($model_id) && strpos($model_id, 'tgp-') === 0) {
            return 'tire';
        }

        // Check categories
        $categories = wp_get_post_terms($product->get_id(), 'product_cat', array('fields' => 'slugs'));
        if (in_array('wheels', $categories)) {
            return 'wheel';
        }
        if (in_array('tires', $categories)) {
            return 'tire';
        }

        // Default to wheel if cannot determine
        return 'wheel';
    }
}

