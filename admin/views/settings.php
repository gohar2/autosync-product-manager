<?php
/**
 * Settings Page View
 *
 * @package AutoSync_Product_Manager
 * @since 0.1.0
 */

// Exit if accessed directly
if (!defined('ABSPATH')) {
    exit;
}
?>

<div class="wrap">
    <h1>AutoSync Product Manager</h1>
    <p class="description">Settings Page</p>

    <!-- Tabs Navigation -->
    <nav class="nav-tab-wrapper">
        <a href="#dashboard" class="nav-tab nav-tab-active">Dashboard</a>
        <a href="#api-config" class="nav-tab">API Configuration</a>
        <a href="#sync-settings" class="nav-tab">Sync Settings</a>
        <a href="#helper" class="nav-tab">Helper</a>
        <a href="#cron-lock-log" class="nav-tab">Cron Lock Log</a>
    </nav>

    <div class="asm-container">
        <!-- Dashboard Tab -->
        <div id="dashboard" class="asm-tab-content active">
            <?php include ASM_PLUGIN_DIR . 'admin/views/dashboard.php'; ?>
        </div>

        <!-- API Configuration Tab -->
        <div id="api-config" class="asm-tab-content">
            <div class="asm-card">
                <h2>API Configuration</h2>

                <form method="post" action="options.php">
                    <?php settings_fields('asm_settings'); ?>

                <table class="form-table">
                    <tr>
                        <th scope="row">
                            <label for="asm_api_key">API Key</label>
                        </th>
                        <td>
                            <input type="text"
                                   id="asm_api_key"
                                   name="asm_api_key"
                                   value="<?php echo esc_attr(get_option('asm_api_key')); ?>"
                                   class="regular-text"
                                   placeholder="Enter your AutoSync API key" />
                            <p class="description">Your AutoSync Studio API key (required)</p>
                        </td>
                    </tr>
                    <tr>
                        <th scope="row">
                            <label for="asm_api_url">API URL</label>
                        </th>
                        <td>
                            <input type="url"
                                   id="asm_api_url"
                                   name="asm_api_url"
                                   value="<?php echo esc_attr(get_option('asm_api_url', 'https://api.autosyncstudio.com')); ?>"
                                   class="regular-text" />
                            <p class="description">AutoSync API base URL (default: https://api.autosyncstudio.com)</p>
                        </td>
                    </tr>
                </table>

                <?php submit_button(); ?>
            </form>
            </div>

            <!-- API Test Section -->
            <div class="asm-card">
                <h2>Test API Connection</h2>
                <p>Click the button below to verify your API connection is working.</p>

                <button type="button" id="asm-test-api" class="button button-primary">
                    Test Connection
                </button>

                <div id="asm-test-result" style="margin-top: 20px;"></div>
            </div>
            

            <?php /* Import Test Wheel Product Section
            <div class="asm-card">
                <h2>Import Test Wheel Product</h2>
                <p>Import a single wheel product from the API to test the import functionality.</p>

                <button type="button" id="asm-import-test" class="button button-secondary">
                    Import Test Wheel
                </button>

                <div id="asm-import-result" style="margin-top: 20px;"></div>
            </div>
            */ ?>

            <?php /* Import Test Tire Product Section
            <div class="asm-card">
                <h2>Import Test Tire Product</h2>
                <p>Import a single tire product from the API to test the tire import functionality.</p>

                <button type="button" id="asm-import-test-tire" class="button button-secondary">
                    Import Test Tire
                </button>

                <div id="asm-import-tire-result" style="margin-top: 20px;"></div>
            </div>
            */ ?>

            <!-- Bulk Import Wheels Section -->
            <?php /*
            <div class="asm-card">
                <h2>Bulk Import Wheels</h2>
                <p>Import multiple wheel products with pagination support.</p>

                <table class="form-table">
                    <tr>
                        <th scope="row">
                            <label for="asm_bulk_page_size">Products Per Page</label>
                        </th>
                        <td>
                            <select id="asm_bulk_page_size">
                                <option value="500" selected>500</option>
                            </select>
                            <p class="description">Number of products to import per batch</p>
                        </td>
                    </tr>
                    
                    <tr>
                        <th scope="row">
                            <label for="asm_bulk_import_limit">Import Limit (Optional)</label>
                        </th>
                        <td>
                            <input type="number"
                                   id="asm_bulk_import_limit"
                                   class="small-text"
                                   placeholder="e.g., 50"
                                   min="1" />
                            <p class="description">Maximum number of products to import (leave empty for no limit)</p>
                        </td>
                    </tr>
                    
                    <tr>
                        <th scope="row">
                            <label for="asm_bulk_brand">Brand Filter (Optional)</label>
                        </th>
                        <td>
                            <input type="text"
                                   id="asm_bulk_brand"
                                   class="regular-text"
                                   placeholder="e.g., Method, Fuel, etc." />
                            <p class="description">Leave empty to import all brands</p>
                        </td>
                    </tr>
                </table>

                <button type="button" id="asm-bulk-import" class="button button-primary">
                    Start Bulk Import
                </button>

                <div id="asm-bulk-progress" style="margin-top: 20px; display: none;">
                    <div class="asm-progress-bar">
                        <div class="asm-progress-fill"></div>
                    </div>
                    <p class="asm-progress-text"></p>
                </div>

                <div id="asm-bulk-result" style="margin-top: 20px;"></div>
            </div>
            */ ?>
            <!-- Bulk Import Tires Section -->
             <?php /*
            <div class="asm-card">
                <h2>Bulk Import Tires</h2>
                <p>Import multiple tire products with pagination support.</p>

                <table class="form-table">
                    <tr>
                        <th scope="row">
                            <label for="asm_bulk_tire_page_size">Products Per Page</label>
                        </th>
                        <td>
                            <select id="asm_bulk_tire_page_size">
                                <option value="500" selected>500</option>
                            </select>
                            <p class="description">Number of tire products to import per batch</p>
                        </td>
                    </tr>
                   
                    <tr>
                        <th scope="row">
                            <label for="asm_bulk_tire_import_limit">Import Limit (Optional)</label>
                        </th>
                        <td>
                            <input type="number"
                                   id="asm_bulk_tire_import_limit"
                                   class="small-text"
                                   placeholder="e.g., 50"
                                   min="1" />
                            <p class="description">Maximum number of tire products to import (leave empty for no limit)</p>
                        </td>
                    </tr>
                    <tr>
                        <th scope="row">
                            <label for="asm_bulk_tire_brand">Brand Filter (Optional)</label>
                        </th>
                        <td>
                            <input type="text"
                                   id="asm_bulk_tire_brand"
                                   class="regular-text"
                                   placeholder="e.g., Michelin, Goodyear, etc." />
                            <p class="description">Leave empty to import all tire brands</p>
                        </td>
                    </tr>
                </table>

                <button type="button" id="asm-bulk-import-tires" class="button button-primary">
                    Start Tire Bulk Import
                </button>

                <div id="asm-bulk-tire-progress" style="margin-top: 20px; display: none;">
                    <div class="asm-progress-bar">
                        <div class="asm-progress-fill"></div>
                    </div>
                    <p class="asm-progress-text"></p>
                </div>

                <div id="asm-bulk-tire-result" style="margin-top: 20px;"></div>
            </div>
            */ ?>
        </div>

        <!-- Sync Settings Tab -->
        <div id="sync-settings" class="asm-tab-content">
            <div class="asm-card">
                <h2>Sync Settings</h2>

                <form method="post" action="options.php">
                    <?php settings_fields('asm_sync_settings'); ?>

                    <table class="form-table">
                        <tr>
                            <th scope="row">
                                <label for="asm_product_import_mode">Product Import Mode</label>
                            </th>
                            <td>
                                <select id="asm_product_import_mode" name="asm_product_import_mode">
                                    <option value="both" <?php selected(get_option('asm_product_import_mode', 'both'), 'both'); ?>>
                                        Both (Create & Update)
                                    </option>
                                    <option value="create" <?php selected(get_option('asm_product_import_mode'), 'create'); ?>>
                                        Create Only
                                    </option>
                                    <option value="update" <?php selected(get_option('asm_product_import_mode'), 'update'); ?>>
                                        Update Only
                                    </option>
                                </select>
                                <p class="description">Choose whether to create new products, update existing ones, or both</p>
                            </td>
                        </tr>
                        <tr>
                            <th scope="row">
                                <label for="asm_image_mode">Image Storage Mode</label>
                            </th>
                            <td>
                                <select id="asm_image_mode" name="asm_image_mode">
                                    <option value="external" <?php selected(get_option('asm_image_mode', 'external'), 'external'); ?>>
                                        External URLs (Faster)
                                    </option>
                                    <option value="download" <?php selected(get_option('asm_image_mode'), 'download'); ?>>
                                        Download to WordPress
                                    </option>
                                </select>
                                <p class="description">External URLs are faster but depend on API server. Download stores images locally.</p>
                            </td>
                        </tr>
                    </table>

                    <?php submit_button(); ?>
                </form>
            </div>

            <!-- Email Notifications Section -->
            <div class="asm-card" style="margin-top: 20px;">
                <h2>Email Notifications</h2>
                <p class="description">Configure email notifications for product sync completion.</p>

                <table class="form-table">
                    <tr>
                        <th scope="row">
                            <label>Product Sync Notification Email</label>
                        </th>
                        <td>
                            <p>
                                <a href="<?php echo esc_url(admin_url('admin.php?page=wc-settings&tab=email&section=wc_email_product_sync')); ?>" 
                                   class="button button-secondary" 
                                   target="_blank">
                                    <span class="dashicons dashicons-email-alt" style="margin-top: 3px;"></span> 
                                    Configure Email Settings
                                </a>
                            </p>
                            <p class="description">
                                Click the button above to open WooCommerce email settings where you can enable/disable the Product Sync notification email and configure recipient addresses.
                            </p>
                        </td>
                    </tr>
                </table>
            </div>

            <!-- Slack Notifications Section -->
            <div class="asm-card" style="margin-top: 20px;">
                <h2>Slack Notifications</h2>
                <p class="description">Configure Slack webhook to receive notifications when product sync completes.</p>

                <form method="post" action="options.php">
                    <?php settings_fields('asm_sync_settings'); ?>

                    <table class="form-table">
                        <tr>
                            <th scope="row">
                                <label for="asm_slack_enabled">Enable Slack Notifications</label>
                            </th>
                            <td>
                                <!-- Hidden field ensures "0" is saved when checkbox is unchecked -->
                                <input type="hidden" name="asm_slack_enabled" value="0" />

                                <label>
                                    <input type="checkbox"
                                           id="asm_slack_enabled"
                                           name="asm_slack_enabled"
                                           value="1"
                                           <?php checked(get_option('asm_slack_enabled', '1'), '1'); ?> />
                                    Turn on Slack notifications for product syncs
                                </label>
                                <p class="description">
                                    Turn this off to stop sending Slack notifications without removing the webhook URL.
                                </p>
                            </td>
                        </tr>
                        <tr>
                            <th scope="row">
                                <label for="asm_slack_webhook_url">Slack Webhook URL</label>
                            </th>
                            <td>
                                <input type="url"
                                       id="asm_slack_webhook_url"
                                       name="asm_slack_webhook_url"
                                       value="<?php echo esc_attr(get_option('asm_slack_webhook_url', '')); ?>"
                                       class="regular-text"
                                       placeholder="https://hooks.slack.com/services/YOUR/WEBHOOK/URL" />
                                <p class="description">
                                    Enter your Slack webhook URL to receive sync completion notifications.<br>
                                    <a href="https://api.slack.com/messaging/webhooks" target="_blank">Learn how to create a Slack webhook</a>
                                </p>
                            </td>
                        </tr>
                    </table>

                    <?php submit_button(); ?>
                </form>

                <!-- Test Slack Notification -->
                <?php /*
                <div style="margin-top: 20px; padding-top: 20px; border-top: 1px solid #ddd;">
                    <h3>Test Slack Notification</h3>
                    <p>Click the button below to send a test notification to your Slack channel.</p>

                    <button type="button" id="asm-test-slack" class="button button-secondary">
                        Send Test Notification
                    </button>

                    <div id="asm-test-slack-result" style="margin-top: 15px;"></div>
                </div>
                */?>
            </div>

            <!-- Unsellable Product Rules Section -->
            <?php
            require_once ASM_PLUGIN_DIR . 'includes/class-price-stock-sync.php';
            require_once ASM_PLUGIN_DIR . 'includes/class-unsellable-remover.php';
            $asm_report        = ASM_Price_Stock_Sync::get_zero_stock_report();
            $asm_report_items  = $asm_report['items'];
            $asm_report_only   = ASM_Price_Stock_Sync::is_report_only();
            $asm_block_counts  = ASM_Hash_Manager::get_block_counts();
            $asm_no_price_rows = ASM_Hash_Manager::get_blocked_rows(ASM_Price_Stock_Sync::BLOCK_REASON_NO_PRICE, 500);
            $asm_removal_log   = ASM_Unsellable_Remover::get_log(500);
            $asm_removal       = $asm_report['removal'];
            $asm_reason_labels = array(
                'no_price'           => 'No price (missing or 0)',
                'zero_stock_expired' => 'At 0 stock for more than N days',
                'discontinued'       => 'Discontinued (AutoSync Status)',
                'missing_from_api'   => 'Not returned by AutoSync (2 completed runs)',
            );
            $asm_label = function ($reason) use ($asm_reason_labels) {
                return isset($asm_reason_labels[$reason]) ? $asm_reason_labels[$reason] : $reason;
            };
            $asm_last_success = (int) get_option(ASM_Price_Stock_Sync::LAST_SUCCESS_OPTION, 0);
            ?>
            <div class="asm-card" style="margin-top: 20px;">
                <h2>Unsellable Product Rules</h2>
                <p class="description">
                    A product is blocked (out of stock, backorders off, hidden from catalog and search, can't be added to the cart,
                    reason in <code>_asm_block_reason</code>) when: its price is missing or 0; it has been at 0 inventory for more than
                    the set number of days in a row; AutoSync returns Status discontinued; or AutoSync did not return it in 2 completed
                    runs in a row for its brand. A blocked product is unblocked automatically when it is sellable again.
                    Products blocked for the set number of days are moved to the trash with a 301 redirect (no-price blocks are never removed).
                </p>

                <form method="post" action="options.php">
                    <?php settings_fields('asm_block_settings'); ?>

                    <table class="form-table">
                        <tr>
                            <th scope="row">
                                <label for="asm_zero_stock_days">Block after days at 0 stock</label>
                            </th>
                            <td>
                                <input type="number"
                                       min="1"
                                       step="1"
                                       id="asm_zero_stock_days"
                                       name="asm_zero_stock_days"
                                       value="<?php echo esc_attr(get_option('asm_zero_stock_days', 60)); ?>"
                                       class="small-text" /> days
                                <p class="description">Default 60. Counted from the day inventory dropped to 0 (products already at 0 on deploy count from the deploy date).</p>
                            </td>
                        </tr>
                        <tr>
                            <th scope="row">
                                <label for="asm_remove_after_days">Remove after days blocked</label>
                            </th>
                            <td>
                                <input type="number"
                                       min="0"
                                       step="1"
                                       id="asm_remove_after_days"
                                       name="asm_remove_after_days"
                                       value="<?php echo esc_attr(ASM_Unsellable_Remover::get_remove_after_days()); ?>"
                                       class="small-text" /> days
                                <p class="description">Default 30. Checked once a day after a completed price/stock cron run. A run that would remove more than 1% of the catalog or 200 products removes nothing and alerts Slack.</p>
                            </td>
                        </tr>
                        <tr>
                            <th scope="row">
                                <label for="asm_block_report_only">Report only</label>
                            </th>
                            <td>
                                <!-- Hidden field ensures "0" is saved when checkbox is unchecked -->
                                <input type="hidden" name="asm_block_report_only" value="0" />
                                <label>
                                    <input type="checkbox"
                                           id="asm_block_report_only"
                                           name="asm_block_report_only"
                                           value="1"
                                           <?php checked(get_option('asm_block_report_only', '1'), '1'); ?> />
                                    Only count products that would be blocked or removed; do not change them
                                </label>
                                <p class="description">On by default. Turn off to start blocking and removing.</p>
                            </td>
                        </tr>
                    </table>

                    <?php submit_button(); ?>
                </form>

                <p>
                    Last successful price/stock cron run:
                    <strong><?php echo $asm_last_success ? esc_html(wp_date('Y-m-d H:i', $asm_last_success)) : 'not recorded yet'; ?></strong>
                    (Slack is alerted when a run crashes and when more than 4 hours pass without a successful run).
                </p>

                <h3 style="margin-top: 20px;">Blocked now</h3>
                <?php if (empty($asm_block_counts)): ?>
                    <p>No products are blocked.</p>
                <?php else: ?>
                    <table class="widefat striped" style="max-width: 700px;">
                        <thead><tr><th>Reason</th><th>Blocked</th><th>Removed</th></tr></thead>
                        <tbody>
                            <?php foreach ($asm_block_counts as $asm_reason => $asm_count): ?>
                                <tr>
                                    <td><?php echo esc_html($asm_label($asm_reason)); ?></td>
                                    <td><?php echo esc_html(number_format_i18n($asm_count['blocked'])); ?></td>
                                    <td><?php echo esc_html(number_format_i18n($asm_count['removed'])); ?></td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                <?php endif; ?>

                <h3 style="margin-top: 20px;">Removal check</h3>
                <?php if (empty($asm_removal)): ?>
                    <p>Not run yet. It runs once a day at the end of a completed price/stock cron run.</p>
                <?php else: ?>
                    <p>
                        Last check: <?php echo esc_html(isset($asm_removal['checked_at']) ? $asm_removal['checked_at'] : ''); ?>.
                        <?php if (!empty($asm_removal['report_only'])): ?>
                            Report only: <strong><?php echo esc_html(number_format_i18n((int) $asm_removal['due'])); ?></strong>
                            product(s) would be blocked for a reason that leads to removal.
                        <?php else: ?>
                            <strong><?php echo esc_html(number_format_i18n((int) $asm_removal['due'])); ?></strong> product(s) were due,
                            <strong><?php echo esc_html(number_format_i18n((int) $asm_removal['removed'])); ?></strong> removed.
                        <?php endif; ?>
                        Brake limit: <?php echo esc_html(number_format_i18n((int) $asm_removal['limit'])); ?>
                        (catalog <?php echo esc_html(number_format_i18n((int) $asm_removal['catalog'])); ?>).
                        <?php if (!empty($asm_removal['braked'])): ?>
                            <strong style="color: #d63638;">
                                <?php echo !empty($asm_removal['report_only']) ? 'The first removal would be stopped by the brake.' : 'Stopped by the mass-delete brake: nothing was removed.'; ?>
                            </strong>
                        <?php endif; ?>
                    </p>
                <?php endif; ?>
                <?php if (!$asm_report_only): ?>
                    <p>
                        <button type="button" class="button" id="asm-remove-due-now">Remove due products now</button>
                        <label style="margin-left: 10px;">
                            <input type="checkbox" id="asm-remove-ignore-brake" value="1" />
                            Ignore the mass-delete brake (approved list)
                        </label>
                        <span id="asm-remove-due-result" style="margin-left: 10px;"></span>
                    </p>
                    <p class="description">Removes up to 200 due products per click (no-price blocks are never removed).</p>
                <?php endif; ?>

                <h3 style="margin-top: 20px;">Report only: products that would be blocked</h3>
                <?php if (empty($asm_report['updated_at'])): ?>
                    <p>No report yet. It is filled by the next price/stock sync while report-only mode is on.</p>
                <?php else: ?>
                    <p>
                        <strong><?php echo esc_html(number_format_i18n(count($asm_report_items))); ?></strong>
                        product(s). Last updated: <?php echo esc_html($asm_report['updated_at']); ?>
                    </p>
                    <?php if (!empty($asm_report['by_reason'])): ?>
                        <ul style="list-style: disc; margin-left: 20px;">
                            <?php foreach ($asm_report['by_reason'] as $asm_reason => $asm_count): ?>
                                <li><?php echo esc_html($asm_label($asm_reason)); ?>: <strong><?php echo esc_html(number_format_i18n($asm_count)); ?></strong></li>
                            <?php endforeach; ?>
                        </ul>
                    <?php endif; ?>
                    <?php if (!empty($asm_report_items)): ?>
                        <div style="max-height: 260px; overflow: auto; border: 1px solid #ddd; padding: 8px; background: #fff;">
                            <table class="widefat striped">
                                <thead>
                                    <tr><th>SKU</th><th>Reason</th><th>Product</th></tr>
                                </thead>
                                <tbody>
                                    <?php foreach (array_slice($asm_report_items, 0, 500, true) as $asm_sku => $asm_item): ?>
                                        <tr>
                                            <td><?php echo esc_html($asm_sku); ?></td>
                                            <td><?php echo esc_html($asm_label($asm_item['reason'])); ?></td>
                                            <td>
                                                <?php if ($asm_item['product_id']): ?>
                                                    <a href="<?php echo esc_url(admin_url('post.php?post=' . intval($asm_item['product_id']) . '&action=edit')); ?>" target="_blank">
                                                        #<?php echo esc_html(intval($asm_item['product_id'])); ?>
                                                    </a>
                                                <?php else: ?>
                                                    not created
                                                <?php endif; ?>
                                            </td>
                                        </tr>
                                    <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                        <?php if (count($asm_report_items) > 500): ?>
                            <p class="description">Showing the first 500.</p>
                        <?php endif; ?>
                    <?php endif; ?>
                <?php endif; ?>

                <h3 style="margin-top: 20px;">Review list: blocked for no price (never removed)</h3>
                <?php if (empty($asm_no_price_rows)): ?>
                    <p>None.</p>
                <?php else: ?>
                    <div style="max-height: 260px; overflow: auto; border: 1px solid #ddd; padding: 8px; background: #fff;">
                        <table class="widefat striped">
                            <thead><tr><th>SKU</th><th>Brand</th><th>Type</th><th>Blocked at</th><th>Product</th></tr></thead>
                            <tbody>
                                <?php foreach ($asm_no_price_rows as $asm_row): ?>
                                    <tr>
                                        <td><?php echo esc_html($asm_row->sku); ?></td>
                                        <td><?php echo esc_html($asm_row->brand); ?></td>
                                        <td><?php echo esc_html($asm_row->product_type); ?></td>
                                        <td><?php echo esc_html($asm_row->blocked_at); ?></td>
                                        <td>
                                            <?php if (!empty($asm_row->product_id)): ?>
                                                <a href="<?php echo esc_url(admin_url('post.php?post=' . intval($asm_row->product_id) . '&action=edit')); ?>" target="_blank">#<?php echo esc_html(intval($asm_row->product_id)); ?></a>
                                            <?php else: ?>
                                                not created
                                            <?php endif; ?>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                <?php endif; ?>

                <h3 style="margin-top: 20px;">Removed products</h3>
                <?php if (empty($asm_removal_log)): ?>
                    <p>None yet.</p>
                <?php else: ?>
                    <div style="max-height: 260px; overflow: auto; border: 1px solid #ddd; padding: 8px; background: #fff;">
                        <table class="widefat striped">
                            <thead><tr><th>Removed at</th><th>SKU</th><th>Product</th><th>Reason</th><th>Blocked at</th><th>301 from</th><th>301 to</th></tr></thead>
                            <tbody>
                                <?php foreach ($asm_removal_log as $asm_entry): ?>
                                    <tr>
                                        <td><?php echo esc_html($asm_entry['removed_at']); ?></td>
                                        <td><?php echo esc_html($asm_entry['sku']); ?></td>
                                        <td><?php echo esc_html($asm_entry['title'] !== '' ? $asm_entry['title'] : ('#' . intval($asm_entry['product_id']))); ?></td>
                                        <td><?php echo esc_html($asm_label($asm_entry['reason'])); ?></td>
                                        <td><?php echo esc_html($asm_entry['blocked_at']); ?></td>
                                        <td><?php echo esc_html($asm_entry['source']); ?></td>
                                        <td><?php echo $asm_entry['target'] !== '' ? '<a href="' . esc_url($asm_entry['target']) . '" target="_blank">' . esc_html($asm_entry['target']) . '</a>' : ''; ?></td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                    <p class="description">A removal can be undone with "Clear block" on the Hash Management screen.</p>
                <?php endif; ?>
            </div>
            <?php if (!$asm_report_only): ?>
                <script>
                jQuery(function ($) {
                    $('#asm-remove-due-now').on('click', function () {
                        var ignore = $('#asm-remove-ignore-brake').is(':checked');
                        if (!window.confirm('Move the blocked products that are due to the trash (with 301 redirects)?' + (ignore ? '\n\nThe mass-delete brake is ignored.' : ''))) {
                            return;
                        }
                        var $btn = $(this).prop('disabled', true);
                        var $out = $('#asm-remove-due-result').text('Working...');
                        $.post(ajaxurl, {
                            action: 'asm_remove_due_now',
                            nonce: '<?php echo esc_js(wp_create_nonce('asm_nonce')); ?>',
                            ignore_brake: ignore ? '1' : '0'
                        }).done(function (r) {
                            $out.text(r && r.data ? (r.data.message || r.data) : 'Done.');
                        }).fail(function () {
                            $out.text('Request failed.');
                        }).always(function () {
                            $btn.prop('disabled', false);
                        });
                    });
                });
                </script>
            <?php endif; ?>
        </div>

        <!-- Helper Tab -->
        <div id="helper" class="asm-tab-content">
            <?php
            // Load required classes
            require_once ASM_PLUGIN_DIR . 'includes/class-product-deleter.php';
            require_once ASM_PLUGIN_DIR . 'includes/class-brand-manager.php';
            
            // Get all brands (fast - just from options)
            $tire_brands = ASM_Brand_Manager::get_brands('tire');
            $wheel_brands = ASM_Brand_Manager::get_brands('wheel');
            
            // Build brands arrays (counts will be loaded via AJAX for better performance)
            $tire_brands_with_counts = array();
            $wheel_brands_with_counts = array();
            
            foreach ($tire_brands as $brand) {
                $tire_brands_with_counts[] = array(
                    'brand_name' => $brand->brand_name,
                    'brand_id' => $brand->brand_id,
                    'product_count' => 0 // Will be loaded via AJAX
                );
            }
            
            foreach ($wheel_brands as $brand) {
                $wheel_brands_with_counts[] = array(
                    'brand_name' => $brand->brand_name,
                    'brand_id' => $brand->brand_id,
                    'product_count' => 0 // Will be loaded via AJAX
                );
            }
            ?>
            
            <div class="asm-card">
                <h2>Delete Products by Brand</h2>
                <p class="description">
                    <strong>Warning:</strong> This will permanently delete products and all their meta fields. This action cannot be undone.
                </p>

                <!-- Tire Brands Section -->
                <?php if (!empty($tire_brands_with_counts)): ?>
                <div style="margin-top: 30px;">
                    <h3>Tire Brands</h3>
                    <table class="wp-list-table widefat fixed striped">
                        <thead>
                            <tr>
                                <th style="width: 30px;">
                                    <input type="checkbox" id="asm-select-all-tires" />
                                </th>
                                <th>Brand ID</th>
                                <th>Brand Name</th>
                                <th style="width: 150px; text-align: center;">Actions</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($tire_brands_with_counts as $brand): ?>
                            <tr data-brand-name="<?php echo esc_attr($brand['brand_name']); ?>" data-product-type="tire">
                                <td>
                                    <input type="checkbox" class="asm-brand-checkbox-delete" 
                                           data-brand-name="<?php echo esc_attr($brand['brand_name']); ?>"
                                           data-product-type="tire"
                                           data-product-count="0" />
                                </td>
                                <td><?php echo esc_html($brand['brand_id']); ?></td>
                                <td><strong><?php echo esc_html($brand['brand_name']); ?></strong></td>
                                <td style="text-align: center;">
                                    <button type="button" 
                                            class="button button-small button-link-delete asm-delete-single-brand"
                                            data-brand-name="<?php echo esc_attr($brand['brand_name']); ?>"
                                            data-product-type="tire"
                                            data-product-count="0">
                                        Delete
                                    </button>
                                </td>
                            </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                    <div style="margin-top: 15px;">
                        <button type="button" id="asm-delete-selected-tires" class="button button-primary" disabled>
                            Delete Selected Tire Brands
                        </button>
                    </div>
                    <div id="asm-delete-tires-result" style="margin-top: 15px;"></div>
                </div>
                <?php endif; ?>

                <!-- Wheel Brands Section -->
                <?php if (!empty($wheel_brands_with_counts)): ?>
                <div style="margin-top: 40px;">
                    <h3>Wheel Brands</h3>
                    <table class="wp-list-table widefat fixed striped">
                        <thead>
                            <tr>
                                <th style="width: 30px;">
                                    <input type="checkbox" id="asm-select-all-wheels" />
                                </th>
                                <th>Brand ID</th>
                                <th>Brand Name</th>
                                <th style="width: 150px; text-align: center;">Actions</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($wheel_brands_with_counts as $brand): ?>
                            <tr data-brand-name="<?php echo esc_attr($brand['brand_name']); ?>" data-product-type="wheel">
                                <td>
                                    <input type="checkbox" class="asm-brand-checkbox-delete" 
                                           data-brand-name="<?php echo esc_attr($brand['brand_name']); ?>"
                                           data-product-type="wheel"
                                           data-product-count="0" />
                                </td>
                                <td><?php echo esc_html($brand['brand_id']); ?></td>
                                <td><strong><?php echo esc_html($brand['brand_name']); ?></strong></td>
                                <td style="text-align: center;">
                                    <button type="button" 
                                            class="button button-small button-link-delete asm-delete-single-brand"
                                            data-brand-name="<?php echo esc_attr($brand['brand_name']); ?>"
                                            data-product-type="wheel"
                                            data-product-count="0">
                                        Delete
                                    </button>
                                </td>
                            </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                    <div style="margin-top: 15px;">
                        <button type="button" id="asm-delete-selected-wheels" class="button button-primary" disabled>
                            Delete Selected Wheel Brands
                        </button>
                    </div>
                    <div id="asm-delete-wheels-result" style="margin-top: 15px;"></div>
                </div>
                <?php endif; ?>

                <?php if (empty($tire_brands_with_counts) && empty($wheel_brands_with_counts)): ?>
                <p>No brands found. Please fetch brands from the Brand Management page first.</p>
                <?php endif; ?>
            </div>
        </div>

        <!-- Cron Lock Log Tab -->
        <div id="cron-lock-log" class="asm-tab-content">
            <?php include ASM_PLUGIN_DIR . 'admin/views/cron-lock-log.php'; ?>
        </div>

    </div>
</div>
