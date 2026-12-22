<?php
/**
 * Unsellable Product Remover
 *
 * Removes products that stayed blocked for N days (setting, default 30): moves them to the trash
 * and adds a 301 redirect to the same size in the newest model of the brand and line, or to the
 * brand category. No-price blocks are never removed. The hash row is kept and marked removed so
 * the full sync does not recreate the product. A mass-delete brake stops a run that would remove
 * too many products and alerts Slack instead.
 *
 * @package AutoSync_Product_Manager
 */

if (!defined('ABSPATH')) {
    exit;
}

require_once ASM_PLUGIN_DIR . 'includes/class-hash-manager.php';

class ASM_Unsellable_Remover {

    /**
     * Redirect table (without prefix).
     */
    const REDIRECT_TABLE = 'asm_redirects';

    /**
     * Option set once the redirect table exists (the front-end handler checks it before querying).
     */
    const REDIRECT_TABLE_OPTION = 'asm_redirects_table_version';

    /**
     * Site date (Y-m-d) of the last daily removal check.
     */
    const LAST_RUN_OPTION = 'asm_last_removal_run';

    /**
     * Log of removed products (most recent last).
     */
    const LOG_OPTION = 'asm_removal_log';

    const DEFAULT_REMOVE_AFTER_DAYS = 30;

    /**
     * Mass-delete brake: a run may remove at most this many products, and at most 1% of the catalog.
     */
    const BRAKE_MAX_PRODUCTS = 200;
    const BRAKE_MAX_PERCENT = 1;

    /**
     * Products removed per manual "Remove now" request (keeps the request short).
     */
    const MANUAL_BATCH = 200;

    public static function get_redirect_table() {
        global $wpdb;
        return $wpdb->prefix . self::REDIRECT_TABLE;
    }

    /**
     * Create the redirect table (called from the hash table upgrade).
     */
    public static function create_table() {
        global $wpdb;

        $table = self::get_redirect_table();
        $charset_collate = $wpdb->get_charset_collate();

        $sql = "CREATE TABLE IF NOT EXISTS {$table} (
            id bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT,
            source_path varchar(191) NOT NULL,
            target_url text NOT NULL,
            sku varchar(255) DEFAULT NULL,
            product_id bigint(20) UNSIGNED DEFAULT NULL,
            hits int(10) UNSIGNED NOT NULL DEFAULT 0,
            created_at datetime DEFAULT NULL,
            PRIMARY KEY (id),
            UNIQUE KEY source_path (source_path),
            KEY sku (sku)
        ) {$charset_collate};";

        $wpdb->query($sql);

        if ($wpdb->get_var("SHOW TABLES LIKE '{$table}'") === $table) {
            update_option(self::REDIRECT_TABLE_OPTION, '1', true);
        }
    }

    /**
     * Days a product stays blocked before it is removed (setting).
     */
    public static function get_remove_after_days() {
        $days = get_option('asm_remove_after_days', self::DEFAULT_REMOVE_AFTER_DAYS);
        if ($days === '' || !is_numeric($days) || (int) $days < 0) {
            return self::DEFAULT_REMOVE_AFTER_DAYS;
        }
        return (int) $days;
    }

    /**
     * Published products in the catalog.
     */
    public static function get_catalog_count() {
        global $wpdb;
        return (int) $wpdb->get_var(
            "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type = 'product' AND post_status = 'publish'"
        );
    }

    /**
     * Most products one run may remove: 1% of the catalog, at most 200.
     */
    public static function get_brake_limit($catalog_count) {
        $percent_limit = (int) floor($catalog_count * self::BRAKE_MAX_PERCENT / 100);
        return max(1, min(self::BRAKE_MAX_PRODUCTS, $percent_limit));
    }

    /**
     * Blocked SKUs due for removal (no-price blocks are never removed).
     *
     * @param int $limit Max rows
     * @return array Rows
     */
    public static function get_due_rows($limit = 5000) {
        global $wpdb;

        $table = ASM_Hash_Manager::get_table_name();
        $cutoff = date('Y-m-d H:i:s', current_time('timestamp') - self::get_remove_after_days() * DAY_IN_SECONDS);

        return (array) $wpdb->get_results($wpdb->prepare(
            "SELECT sku, product_id, product_type, brand, block_reason, blocked_at
             FROM {$table}
             WHERE blocked = 1 AND removed_at IS NULL AND block_reason <> %s AND blocked_at <= %s
             ORDER BY blocked_at ASC
             LIMIT %d",
            ASM_Price_Stock_Sync::BLOCK_REASON_NO_PRICE,
            $cutoff,
            (int) $limit
        ));
    }

    /**
     * Daily step at the end of a completed price/stock cron run.
     *
     * @param bool $force Run even if it already ran today
     * @return array Result summary
     */
    public static function run_daily($force = false) {
        require_once ASM_PLUGIN_DIR . 'includes/class-price-stock-sync.php';

        $today = date('Y-m-d', current_time('timestamp'));
        if (!$force && get_option(self::LAST_RUN_OPTION) === $today) {
            return array('status' => 'already_checked_today');
        }
        update_option(self::LAST_RUN_OPTION, $today, false);

        $catalog = self::get_catalog_count();
        $limit = self::get_brake_limit($catalog);

        if (ASM_Price_Stock_Sync::is_report_only()) {
            return self::report_only_check($catalog, $limit);
        }

        $due = self::get_due_rows();
        $result = array(
            'status' => 'done',
            'checked_at' => current_time('mysql'),
            'report_only' => false,
            'due' => count($due),
            'limit' => $limit,
            'catalog' => $catalog,
            'braked' => false,
            'removed' => 0,
        );

        if (empty($due)) {
            ASM_Price_Stock_Sync::save_removal_report($result);
            return $result;
        }

        // Mass-delete brake: remove nothing and alert Slack instead
        if (count($due) > $limit) {
            $result['status'] = 'braked';
            $result['braked'] = true;
            ASM_Price_Stock_Sync::save_removal_report($result);

            require_once ASM_PLUGIN_DIR . 'includes/class-slack-notifier.php';
            ASM_Slack_Notifier::send_alert(
                'Product removal stopped by the mass-delete brake',
                sprintf(
                    "%d blocked products are due for removal, more than the limit of %d (1%% of %d products, max %d). Nothing was removed.\nReview the list under AutoSync Manager > Sync Settings > Unsellable Product Rules.",
                    count($due), $limit, $catalog, self::BRAKE_MAX_PRODUCTS
                )
            );
            return $result;
        }

        $result['removed'] = self::remove_rows($due);
        ASM_Price_Stock_Sync::save_removal_report($result);
        return $result;
    }

    /**
     * Report-only mode: nothing is blocked yet, so estimate the first removal from the
     * "would block" list (all reasons except no price) and check it against the brake.
     */
    private static function report_only_check($catalog, $limit) {
        $report = ASM_Price_Stock_Sync::get_zero_stock_report();
        $would_remove = 0;
        foreach ($report['items'] as $item) {
            if ($item['reason'] !== ASM_Price_Stock_Sync::BLOCK_REASON_NO_PRICE) {
                $would_remove++;
            }
        }

        $result = array(
            'status' => 'report_only',
            'checked_at' => current_time('mysql'),
            'report_only' => true,
            'due' => $would_remove,
            'limit' => $limit,
            'catalog' => $catalog,
            'braked' => $would_remove > $limit,
            'removed' => 0,
        );
        ASM_Price_Stock_Sync::save_removal_report($result);
        return $result;
    }

    /**
     * Manual removal from the admin (approved list): removes up to MANUAL_BATCH due products per call.
     *
     * @param bool $ignore_brake Remove even if more products are due than the brake allows
     * @return array Result
     */
    public static function run_manual($ignore_brake = false) {
        require_once ASM_PLUGIN_DIR . 'includes/class-price-stock-sync.php';

        if (ASM_Price_Stock_Sync::is_report_only()) {
            return array('success' => false, 'message' => 'Report-only mode is on: nothing is blocked, so nothing can be removed.');
        }

        $due_total = count(self::get_due_rows());
        $catalog = self::get_catalog_count();
        $limit = self::get_brake_limit($catalog);

        if ($due_total === 0) {
            return array('success' => true, 'message' => 'No blocked products are due for removal.', 'removed' => 0, 'remaining' => 0);
        }

        if ($due_total > $limit && !$ignore_brake) {
            return array(
                'success' => false,
                'message' => sprintf('%d products are due, more than the brake limit of %d. Tick "ignore the brake" to remove an approved list.', $due_total, $limit),
            );
        }

        $removed = self::remove_rows(self::get_due_rows(self::MANUAL_BATCH));
        $remaining = count(self::get_due_rows());

        return array(
            'success' => true,
            'message' => sprintf('%d product(s) removed. %d still due%s.', $removed, $remaining, $remaining ? ' (run again)' : ''),
            'removed' => $removed,
            'remaining' => $remaining,
        );
    }

    /**
     * Remove a list of due rows: redirect, trash, mark removed. Slack summary when anything was removed.
     *
     * @return int Products removed
     */
    private static function remove_rows($rows) {
        $removed = 0;
        $log = get_option(self::LOG_OPTION, array());
        if (!is_array($log)) {
            $log = array();
        }

        foreach ($rows as $row) {
            $entry = self::remove_one($row);
            if ($entry) {
                $removed++;
                $log[] = $entry;
            }
            if ($removed > 0 && $removed % 50 === 0 && function_exists('wp_cache_flush_runtime')) {
                wp_cache_flush_runtime();
            }
        }

        if ($removed > 0) {
            update_option(self::LOG_OPTION, array_slice($log, -2000), false);

            require_once ASM_PLUGIN_DIR . 'includes/class-slack-notifier.php';
            ASM_Slack_Notifier::send_alert(
                sprintf('%d blocked product(s) removed', $removed),
                'Moved to the trash with a 301 redirect. The list is under AutoSync Manager > Sync Settings > Unsellable Product Rules.'
            );
        }

        return $removed;
    }

    /**
     * Remove one blocked product.
     *
     * @return array|false Log entry, false when skipped
     */
    private static function remove_one($row) {
        $sku = (string) $row->sku;
        $product_id = self::find_product_id($row);
        $now = current_time('mysql');

        $entry = array(
            'removed_at' => $now,
            'sku' => $sku,
            'product_id' => $product_id,
            'title' => '',
            'reason' => (string) $row->block_reason,
            'blocked_at' => (string) $row->blocked_at,
            'source' => '',
            'target' => '',
        );

        if ($product_id) {
            // Safety: only remove products that really are blocked
            if ((string) get_post_meta($product_id, '_asm_block_reason', true) === '') {
                return false;
            }

            $entry['title'] = get_the_title($product_id);
            $source = self::normalize_path(get_permalink($product_id));
            $target = self::find_redirect_target($product_id, (string) $row->product_type);
            // No redirect from "/" (plain ?p= permalinks have no product path) and none to itself
            if ($source !== '' && $source !== '/' && $target !== '' && self::normalize_path($target) !== $source) {
                self::add_redirect($source, $target, $sku, $product_id);
                $entry['source'] = $source;
                $entry['target'] = $target;
            }

            if (!wp_trash_post($product_id)) {
                return false;
            }
        }

        ASM_Hash_Manager::mark_removed($sku, $now);
        return $entry;
    }

    /**
     * Product ID of a hash row, checked against the posts table.
     */
    private static function find_product_id($row) {
        $product_id = !empty($row->product_id) ? (int) $row->product_id : 0;
        if ($product_id && get_post_type($product_id) === 'product' && get_post_status($product_id) !== 'trash') {
            return $product_id;
        }
        $product_id = (int) wc_get_product_id_by_sku($row->sku);
        return $product_id > 0 ? $product_id : 0;
    }

    /**
     * Redirect target: the same size in the newest model of the brand and line (model name starting
     * with the removed product's model, e.g. "Assurance MaxLife" -> "Assurance MaxLife 2"), otherwise
     * the brand's tire or wheel category.
     *
     * @param int    $product_id Product being removed
     * @param string $type       'tire' or 'wheel'
     * @return string URL
     */
    public static function find_redirect_target($product_id, $type) {
        global $wpdb;

        $brand = (string) get_post_meta($product_id, 'Brand', true);
        $size = (string) get_post_meta($product_id, 'Size', true);
        $candidate = 0;

        if ($type !== 'wheel' && $brand !== '' && $size !== '') {
            $model = (string) get_post_meta($product_id, 'Model', true);
            if ($model !== '') {
                // Same brand and size, model of the same line; a different (newer) model first, newest product first
                $candidate = (int) $wpdb->get_var($wpdb->prepare(
                    "SELECT p.ID FROM {$wpdb->posts} p
                     INNER JOIN {$wpdb->postmeta} b ON b.post_id = p.ID AND b.meta_key = 'Brand' AND b.meta_value = %s
                     INNER JOIN {$wpdb->postmeta} s ON s.post_id = p.ID AND s.meta_key = 'Size' AND s.meta_value = %s
                     INNER JOIN {$wpdb->postmeta} m ON m.post_id = p.ID AND m.meta_key = 'Model' AND m.meta_value LIKE %s
                     LEFT JOIN {$wpdb->postmeta} k ON k.post_id = p.ID AND k.meta_key = '_asm_block_reason'
                     WHERE p.post_type = 'product' AND p.post_status = 'publish' AND p.ID <> %d AND k.meta_id IS NULL
                     ORDER BY (m.meta_value = %s) ASC, p.ID DESC
                     LIMIT 1",
                    $brand, $size, $wpdb->esc_like($model) . '%', $product_id, $model
                ));
            }
        } elseif ($type === 'wheel' && $brand !== '' && $size !== '') {
            // Wheels: same style (model) and size and bolt pattern, newest product first
            $style = (string) get_post_meta($product_id, 'StyleId', true);
            $bolt = (string) get_post_meta($product_id, 'BoltPattern', true);
            if ($style !== '') {
                $candidate = (int) $wpdb->get_var($wpdb->prepare(
                    "SELECT p.ID FROM {$wpdb->posts} p
                     INNER JOIN {$wpdb->postmeta} st ON st.post_id = p.ID AND st.meta_key = 'StyleId' AND st.meta_value = %s
                     INNER JOIN {$wpdb->postmeta} s ON s.post_id = p.ID AND s.meta_key = 'Size' AND s.meta_value = %s
                     INNER JOIN {$wpdb->postmeta} bp ON bp.post_id = p.ID AND bp.meta_key = 'BoltPattern' AND bp.meta_value = %s
                     LEFT JOIN {$wpdb->postmeta} k ON k.post_id = p.ID AND k.meta_key = '_asm_block_reason'
                     WHERE p.post_type = 'product' AND p.post_status = 'publish' AND p.ID <> %d AND k.meta_id IS NULL
                     ORDER BY p.ID DESC
                     LIMIT 1",
                    $style, $size, $bolt, $product_id
                ));
            }
        }

        if ($candidate) {
            $url = get_permalink($candidate);
            if ($url) {
                return $url;
            }
        }

        return self::find_category_target($product_id, $brand, $type);
    }

    /**
     * The brand's tire / wheel category of the product, else its main category, else the shop page.
     */
    private static function find_category_target($product_id, $brand, $type) {
        $terms = wp_get_post_terms($product_id, 'product_cat');
        if (!is_wp_error($terms) && !empty($terms)) {
            $brand_slug = $brand !== '' ? sanitize_title($brand) : '';
            $pick = null;
            foreach ($terms as $term) {
                if ($brand_slug !== '' && $term->slug === $brand_slug) {
                    $pick = $term;
                    break;
                }
            }
            if (!$pick) {
                foreach ($terms as $term) {
                    if ((int) $term->parent !== 0) {
                        $pick = $term;
                        break;
                    }
                }
            }
            if (!$pick) {
                $main_slug = ($type === 'wheel') ? 'wheels' : 'tires';
                foreach ($terms as $term) {
                    if ($term->slug === $main_slug) {
                        $pick = $term;
                        break;
                    }
                }
            }
            if (!$pick) {
                $pick = $terms[0];
            }
            $link = get_term_link($pick);
            if (!is_wp_error($link)) {
                return $link;
            }
        }

        $shop = function_exists('wc_get_page_permalink') ? wc_get_page_permalink('shop') : '';
        return $shop ? $shop : home_url('/');
    }

    /**
     * Path part of a URL, lower case, with a trailing slash ("/product/some-tire/").
     */
    public static function normalize_path($url) {
        if (!is_string($url) || $url === '') {
            return '';
        }
        $path = wp_parse_url($url, PHP_URL_PATH);
        if (!is_string($path) || $path === '') {
            return '';
        }
        $path = '/' . trim(strtolower(rawurldecode($path)), '/') . '/';
        return $path === '//' ? '/' : $path;
    }

    /**
     * Save a 301 redirect (an existing one for the same path is replaced).
     */
    public static function add_redirect($source_path, $target_url, $sku = '', $product_id = 0) {
        global $wpdb;

        if (!get_option(self::REDIRECT_TABLE_OPTION)) {
            self::create_table();
        }

        $table = self::get_redirect_table();
        return $wpdb->query($wpdb->prepare(
            "INSERT INTO {$table} (source_path, target_url, sku, product_id, created_at)
             VALUES (%s, %s, %s, %d, %s)
             ON DUPLICATE KEY UPDATE target_url = VALUES(target_url), sku = VALUES(sku),
                                     product_id = VALUES(product_id), created_at = VALUES(created_at)",
            substr($source_path, 0, 191), $target_url, $sku, (int) $product_id, current_time('mysql')
        )) !== false;
    }

    /**
     * Delete the redirects of a SKU (block cleared).
     */
    public static function delete_redirects_for_sku($sku) {
        global $wpdb;
        if (!get_option(self::REDIRECT_TABLE_OPTION) || $sku === '') {
            return;
        }
        $wpdb->delete(self::get_redirect_table(), array('sku' => $sku), array('%s'));
    }

    /**
     * Front end: send 404s of removed products to their target with a 301.
     * Hooked to template_redirect before WordPress' own canonical guessing.
     */
    public static function handle_redirect() {
        global $wpdb;

        if (!is_404() || !get_option(self::REDIRECT_TABLE_OPTION)) {
            return;
        }

        // Request path as the browser sent it (same form as get_permalink()'s path, sub-folder included)
        $request = isset($_SERVER['REQUEST_URI']) ? wp_unslash($_SERVER['REQUEST_URI']) : '';
        $path = self::normalize_path('http://x' . $request);
        if ($path === '' || $path === '/') {
            return;
        }

        $table = self::get_redirect_table();
        $row = $wpdb->get_row($wpdb->prepare(
            "SELECT id, target_url FROM {$table} WHERE source_path = %s LIMIT 1",
            $path
        ));
        if (!$row || empty($row->target_url) || self::normalize_path($row->target_url) === $path) {
            return;
        }

        $wpdb->query($wpdb->prepare("UPDATE {$table} SET hits = hits + 1 WHERE id = %d", $row->id));
        wp_redirect($row->target_url, 301, 'AutoSync Product Manager');
        exit;
    }

    /**
     * Admin "Clear block": the product comes back on the next sync.
     *  - product in the trash: restored with its previous status, redirect deleted
     *  - product blocked: unblocked (visibility, backorders, stock tracking restored)
     *  - hash row reset so the next price/stock and full syncs look at the SKU again from scratch
     *
     * @param string $sku SKU
     * @return array success, message
     */
    public static function clear_block($sku) {
        global $wpdb;

        require_once ASM_PLUGIN_DIR . 'includes/class-price-stock-sync.php';

        $sku = trim((string) $sku);
        $record = ASM_Hash_Manager::get_hash_record($sku);
        if (!$record) {
            return array('success' => false, 'message' => 'SKU not found in the hash table.');
        }

        $notes = array();

        // Product, also when it is in the trash
        $product_id = (int) $wpdb->get_var($wpdb->prepare(
            "SELECT p.ID FROM {$wpdb->posts} p
             INNER JOIN {$wpdb->postmeta} m ON m.post_id = p.ID AND m.meta_key = '_sku' AND m.meta_value = %s
             WHERE p.post_type = 'product'
             ORDER BY (p.post_status = 'trash') ASC, p.ID DESC LIMIT 1",
            $sku
        ));

        if ($product_id && get_post_status($product_id) === 'trash') {
            $restore_status = function_exists('wp_untrash_post_set_previous_status');
            if ($restore_status) {
                add_filter('wp_untrash_post_status', 'wp_untrash_post_set_previous_status', 10, 3);
            }
            wp_untrash_post($product_id);
            if ($restore_status) {
                remove_filter('wp_untrash_post_status', 'wp_untrash_post_set_previous_status', 10);
            }
            $notes[] = 'product restored from the trash';
        }

        if ($product_id && (string) get_post_meta($product_id, '_asm_block_reason', true) !== '') {
            ASM_Price_Stock_Sync::force_unblock_product($product_id, $sku);
            $notes[] = 'product unblocked';
        }

        self::delete_redirects_for_sku($sku);
        ASM_Hash_Manager::reset_block($sku);
        $notes[] = 'block cleared';

        if (!$product_id) {
            $notes[] = 'the next full sync recreates the product if AutoSync still returns it';
        }

        return array('success' => true, 'message' => $sku . ': ' . implode(', ', $notes) . '.');
    }

    /**
     * Removed-products log for the admin.
     */
    public static function get_log($limit = 500) {
        $log = get_option(self::LOG_OPTION, array());
        if (!is_array($log)) {
            return array();
        }
        return array_reverse(array_slice($log, -$limit));
    }
}
