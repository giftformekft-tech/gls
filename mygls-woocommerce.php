<?php
/**
 * Plugin Name: GLS & Express One WooCommerce Integration
 * Plugin URI: https://github.com/giftformekft-tech/gls
 * Description: GLS és Express One szállítási címkék és csomagpont választó WooCommerce-hez
 * Version: 1.2.6
 * Author: GiftForMe Kft
 * Author URI: https://giftforme.hu
 * License: GPL v2 or later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: mygls-woocommerce
 * Domain Path: /languages
 * Requires at least: 6.0
 * Requires PHP: 8.0
 * WC requires at least: 7.0
 * WC tested up to: 9.0
 */

// Exit if accessed directly
if (!defined('ABSPATH')) {
    exit;
}

// Define plugin constants
define('MYGLS_VERSION', '1.2.6');
define('MYGLS_PLUGIN_DIR', plugin_dir_path(__FILE__));
define('MYGLS_PLUGIN_URL', plugin_dir_url(__FILE__));
define('MYGLS_PLUGIN_BASENAME', plugin_basename(__FILE__));

/**
 * Check if WooCommerce is active
 */
if (!in_array('woocommerce/woocommerce.php', apply_filters('active_plugins', get_option('active_plugins')))) {
    add_action('admin_notices', function() {
        echo '<div class="error"><p>';
        echo __('MyGLS WooCommerce Integration requires WooCommerce to be installed and active.', 'mygls-woocommerce');
        echo '</p></div>';
    });
    return;
}

/**
 * Autoloader for plugin classes
 */
spl_autoload_register(function($class) {
    // Keresés a MyGLS és az ExpressOne névterekben
    if (strpos($class, 'MyGLS\\') === 0) {
        $class_path = str_replace('MyGLS\\', '', $class);
        $file = MYGLS_PLUGIN_DIR . 'includes/' . str_replace('\\', '/', $class_path) . '.php';
    } elseif (strpos($class, 'ExpressOne\\') === 0) {
        $class_path = str_replace('ExpressOne\\', '', $class);
        $file = MYGLS_PLUGIN_DIR . 'includes/ExpressOne/' . str_replace('\\', '/', $class_path) . '.php';
    } else {
        return;
    }

    // Ha a fájl létezik, töltsük be
    if (file_exists($file)) {
        require_once $file;
    }
});

/**
 * Declare WooCommerce HPOS compatibility
 */
add_action('before_woocommerce_init', function() {
    if (class_exists(\Automattic\WooCommerce\Utilities\FeaturesUtil::class)) {
        \Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility('custom_order_tables', __FILE__, true);
    }
});

/**
 * Initialize the plugin
 */
function mygls_init() {
    // Load text domain for translations
    load_plugin_textdomain('mygls-woocommerce', false, dirname(MYGLS_PLUGIN_BASENAME) . '/languages');

    // Initialize API Client
    if (class_exists('MyGLS\\API\\Client')) {
        // API Client is loaded on demand
    }

    // Initialize Admin Settings
    if (is_admin() && class_exists('MyGLS\\Admin\\Settings')) {
        new MyGLS\Admin\Settings();
    }

    // Initialize Order MetaBox
    if (is_admin() && class_exists('MyGLS\\Admin\\OrderMetaBox')) {
        new MyGLS\Admin\OrderMetaBox();
    }

    // Initialize Bulk Actions
    if (is_admin() && class_exists('MyGLS\\Admin\\BulkActions')) {
        new MyGLS\Admin\BulkActions();
    }

    // Initialize Parcelshop Selector
    if (class_exists('MyGLS\\Parcelshop\\Selector')) {
        new MyGLS\Parcelshop\Selector();
    }

    // Initialize Custom Checkout Controller (Singleton)
    if (class_exists('MyGLS\\Checkout\\Controller')) {
        MyGLS\Checkout\Controller::get_instance();
    }

    // Initialize Parcelshop Selector for Express One
    if (class_exists('ExpressOne\\Parcelshop\\Selector')) {
        new ExpressOne\Parcelshop\Selector();
    }

    // Initialize Payment Surcharge handler
    if (class_exists('MyGLS\\Checkout\\PaymentFee')) {
        new MyGLS\Checkout\PaymentFee();
    }
    
    // Initialize Checkout Controller for Express One (ha létezik)
    if (class_exists('ExpressOne\\Checkout\\Controller')) {
        ExpressOne\Checkout\Controller::get_instance();
    }

    // Initialize Delivery Status Sync (cron handler)
    if (class_exists('MyGLS\\Cron\\DeliveryStatusSync')) {
        new MyGLS\Cron\DeliveryStatusSync();
    }

    // Cron ütemezés – régi mygls_sixhours event migrálása + helyes interval biztosítása
    $next = wp_next_scheduled('mygls_sync_delivery_statuses');
    if ($next) {
        // Ha még a régi 'mygls_sixhours' intervallal fut, töröljük és újraütemezzük
        $crons = _get_cron_array();
        $event = $crons[$next]['mygls_sync_delivery_statuses'] ?? [];
        $schedule_name = current($event)['schedule'] ?? '';
        if ($schedule_name === 'mygls_sixhours') {
            wp_clear_scheduled_hook('mygls_sync_delivery_statuses');
            $next = false;
        }
    }
    if (!$next) {
        wp_schedule_event(time(), 'mygls_sync_interval', 'mygls_sync_delivery_statuses');
    }
}
// Use woocommerce_loaded to ensure WooCommerce is fully initialized before our plugin
add_action('woocommerce_loaded', 'mygls_init');

/**
 * Register custom cron interval – a beállításokból olvassa a percet
 */
add_filter('cron_schedules', 'mygls_add_cron_intervals');
function mygls_add_cron_intervals($schedules) {
    $settings = get_option('mygls_settings', []);
    $minutes  = max(15, min(1440, absint($settings['status_sync_interval'] ?? 60)));

    $schedules['mygls_sync_interval'] = [
        'interval' => $minutes * MINUTE_IN_SECONDS,
        'display'  => sprintf(__('Minden %d percben (MyGLS)', 'mygls-woocommerce'), $minutes),
    ];

    return $schedules;
}

/**
 * Ha a sync_interval megváltozik a mentéskor, töröljük és újraütemezzük a cront
 */
add_action('update_option_mygls_settings', 'mygls_reschedule_sync_cron', 10, 2);
function mygls_reschedule_sync_cron($old_value, $new_value) {
    $old_interval = absint($old_value['status_sync_interval'] ?? 60);
    $new_interval = absint($new_value['status_sync_interval'] ?? 60);

    if ($old_interval !== $new_interval) {
        wp_clear_scheduled_hook('mygls_sync_delivery_statuses');
        // mygls_init() fogja újraütemezni a következő oldalletöltéskor
    }
}

/**
 * Register shipping method
 */
function mygls_register_shipping_method($methods) {
    require_once MYGLS_PLUGIN_DIR . 'includes/Shipping/Method.php';
    $methods['mygls'] = 'MyGLS\\Shipping\\Method';

    if (file_exists(MYGLS_PLUGIN_DIR . 'includes/ExpressOne/Shipping/Method.php')) {
        require_once MYGLS_PLUGIN_DIR . 'includes/ExpressOne/Shipping/Method.php';
        $methods['expressone'] = 'ExpressOne\\Shipping\\Method';
    }
    
    return $methods;
}
add_filter('woocommerce_shipping_methods', 'mygls_register_shipping_method');

/**
 * Register custom order statuses "Szállítás alatt" and "Visszaküldve"
 */
add_action('init', 'mygls_register_szallitas_alatt_status');
function mygls_register_szallitas_alatt_status() {
    register_post_status('wc-szallitas-alatt', array(
        'label'                     => _x('Szállítás alatt', 'Order status', 'mygls-woocommerce'),
        'public'                    => true,
        'exclude_from_search'       => false,
        'show_in_admin_all_list'    => true,
        'show_in_admin_status_list' => true,
        /* translators: %s: number of orders */
        'label_count'               => _n_noop('Szállítás alatt <span class="count">(%s)</span>', 'Szállítás alatt <span class="count">(%s)</span>', 'mygls-woocommerce')
    ));

    // Set by the delivery sync when the carrier returned the parcel to the sender
    register_post_status('wc-visszakuldve', array(
        'label'                     => _x('Visszaküldve', 'Order status', 'mygls-woocommerce'),
        'public'                    => true,
        'exclude_from_search'       => false,
        'show_in_admin_all_list'    => true,
        'show_in_admin_status_list' => true,
        /* translators: %s: number of orders */
        'label_count'               => _n_noop('Visszaküldve <span class="count">(%s)</span>', 'Visszaküldve <span class="count">(%s)</span>', 'mygls-woocommerce')
    ));
}

add_filter('wc_order_statuses', 'mygls_add_szallitas_alatt_to_order_statuses');
function mygls_add_szallitas_alatt_to_order_statuses($order_statuses) {
    $new_order_statuses = array();
    foreach ($order_statuses as $key => $status) {
        $new_order_statuses[$key] = $status;
        if ('wc-processing' === $key) {
            $new_order_statuses['wc-szallitas-alatt'] = _x('Szállítás alatt', 'Order status', 'mygls-woocommerce');
            $new_order_statuses['wc-visszakuldve'] = _x('Visszaküldve', 'Order status', 'mygls-woocommerce');
        }
    }
    return $new_order_statuses;
}

/**
 * Hide shipping methods if free shipping is available
 */
function mygls_hide_shipping_methods($rates, $package) {
    if (is_admin() && !defined('DOING_AJAX')) {
        return $rates;
    }

    // Check if free shipping is available
    $free_shipping_available = false;
    foreach ($rates as $rate_id => $rate) {
        if ($rate->cost == 0) {
            $free_shipping_available = true;
            break;
        }
    }

    // If free shipping is available, check if any methods should be hidden
    if ($free_shipping_available) {
        $settings = mygls_get_settings();
        $hide_if_free_methods = $settings['hide_if_free_methods'] ?? [];

        foreach ($rates as $rate_id => $rate) {
            // Check if it's our method AND it is a paid method
            if ((strpos($rate_id, 'mygls') !== false || strpos($rate_id, 'expressone') !== false) && $rate->cost > 0) {
                // Check if this method is configured to be hidden
                // Rate ID format matches the value saved in settings (method_id:instance_id)
                if (in_array($rate_id, $hide_if_free_methods)) {
                    unset($rates[$rate_id]);
                }
            }
        }
    }

    return $rates;
}
add_filter('woocommerce_package_rates', 'mygls_hide_shipping_methods', 100, 2);

/**
 * Add "Free" text to shipping methods with 0 cost
 */
add_filter('woocommerce_cart_shipping_method_full_label', function($label, $method) {
    if ($method->cost == 0) {
        $label .= ': <span class="woocommerce-Price-amount amount">' . __('Ingyenes', 'mygls-woocommerce') . '</span>';
    }
    return $label;
}, 10, 2);

/**
 * Disable shipping calculation on cart page if enabled in settings
 */
add_filter('woocommerce_cart_ready_to_calc_shipping', function($show_shipping) {
    if (is_cart()) {
        $settings = mygls_get_settings();
        if (!empty($settings['disable_cart_shipping'])) {
            return false;
        }
    }
    return $show_shipping;
});

/**
 * Zero out shipping totals on cart page when cart shipping is disabled.
 * Uses template_redirect because is_cart() is not available during
 * woocommerce_after_calculate_totals (fires at wp_loaded before main query).
 * This ensures Google tracking (gtag) and other scripts see the correct
 * cart value without shipping cost included.
 */
add_action('template_redirect', function() {
    if (is_cart() && !is_checkout()) {
        $settings = mygls_get_settings();
        if (!empty($settings['disable_cart_shipping'])) {
            $cart = WC()->cart;
            if ($cart) {
                $shipping_total = floatval($cart->get_shipping_total());
                $shipping_tax = floatval($cart->get_shipping_tax());
                $cart->set_shipping_total(0);
                $cart->set_shipping_tax(0);
                // Recalculate total without shipping
                $current_total = floatval($cart->get_total('edit'));
                $new_total = max(0, $current_total - $shipping_total - $shipping_tax);
                $cart->set_total($new_total);
            }
        }
    }
});

/**
 * Get API Client instance
 */
function mygls_get_api_client() {
    if (!class_exists('MyGLS\\API\\Client')) {
        return null;
    }
    return new MyGLS\API\Client();
}

/**
 * Get Express One API Client instance
 *
 * Must be declared once in the global namespace. The admin classes used to declare it
 * inside their methods (in the MyGLS\Admin namespace), which caused a
 * "Cannot redeclare" fatal error when the same method ran more than once per request.
 */
if (!function_exists('expressone_get_api_client')) {
    function expressone_get_api_client() {
        if (!class_exists('ExpressOne\\API\\Client')) {
            return null;
        }
        return new \ExpressOne\API\Client();
    }
}

/**
 * Get plugin settings
 */
function mygls_get_settings() {
    return get_option('mygls_settings', []);
}

/**
 * Whether the current page is the checkout form itself.
 * is_checkout() is also true on the thank-you and order-pay pages.
 */
function mygls_is_checkout_form() {
    return is_checkout() && !is_order_received_page() && !is_checkout_pay_page();
}

/**
 * Inline SVG icon for the checkout. WordPress only loads its own icon font
 * for logged-in users, so customers would see an empty space instead.
 */
function mygls_icon($name) {
    $icons = [
        'user' => '<path d="M20 21v-2a4 4 0 0 0-4-4H8a4 4 0 0 0-4 4v2"/><circle cx="12" cy="7" r="4"/>',
        'truck' => '<path d="M1 3h15v13H1z"/><path d="M16 8h4l3 3v5h-7z"/><circle cx="5.5" cy="18.5" r="2.5"/><circle cx="18.5" cy="18.5" r="2.5"/>',
        'map-pin' => '<path d="M21 10c0 7-9 13-9 13s-9-6-9-13a9 9 0 0 1 18 0z"/><circle cx="12" cy="10" r="3"/>',
        'map' => '<path d="M1 6v16l7-4 8 4 7-4V2l-7 4-8-4z"/><path d="M8 2v16"/><path d="M16 6v16"/>',
        'edit' => '<path d="M12 20h9"/><path d="M16.5 3.5a2.1 2.1 0 0 1 3 3L7 19l-4 1 1-4z"/>',
        'credit-card' => '<rect x="1" y="4" width="22" height="16" rx="2"/><path d="M1 10h22"/>',
        'cart' => '<circle cx="9" cy="21" r="1"/><circle cx="20" cy="21" r="1"/><path d="M1 1h4l2.7 13.4a2 2 0 0 0 2 1.6h9.7a2 2 0 0 0 2-1.6L23 6H6"/>',
    ];

    return '<svg class="mygls-icon" xmlns="http://www.w3.org/2000/svg" width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">'
        . ($icons[$name] ?? '') . '</svg>';
}

/**
 * Extra data that other plugins attach to a cart item (e.g. personalisation),
 * as a list of ['key' => label, 'display' => value]. WooCommerce only returns it
 * as ready-made HTML, together with the variation attributes.
 */
function mygls_get_cart_item_data($cart_item) {
    $item_data = apply_filters('woocommerce_get_item_data', [], $cart_item);
    $entries = [];

    foreach (is_array($item_data) ? $item_data : [] as $data) {
        $display = !empty($data['display']) ? $data['display'] : ($data['value'] ?? '');

        if (!empty($data['hidden']) || !is_scalar($display) || (string) $display === '') {
            continue;
        }

        $entries[] = [
            'key' => wp_strip_all_tags((string) (!empty($data['key']) ? $data['key'] : ($data['name'] ?? ''))),
            'display' => wp_strip_all_tags((string) $display),
        ];
    }

    return $entries;
}

/**
 * WooCommerce shows its privacy notice in English when the default text was never
 * edited or translated. Only that untouched default is replaced, a custom text
 * saved in the WooCommerce settings is always kept.
 */
add_filter('woocommerce_get_privacy_policy_text', function($text, $type = '') {
    $defaults = [
        'checkout' => [
            'Your personal data will be used to process your order, support your experience throughout this website, and for other purposes described in our [privacy_policy].',
            __('A személyes adatokat a rendelés feldolgozásához, a weboldal használatának támogatásához és az itt leírt egyéb célokra használjuk: [privacy_policy].', 'mygls-woocommerce'),
        ],
        'registration' => [
            'Your personal data will be used to support your experience throughout this website, to manage access to your account, and for other purposes described in our [privacy_policy].',
            __('A személyes adatokat a weboldal használatának támogatásához, a fiókhoz való hozzáférés kezeléséhez és az itt leírt egyéb célokra használjuk: [privacy_policy].', 'mygls-woocommerce'),
        ],
    ];

    if (isset($defaults[$type]) && trim((string) $text) === $defaults[$type][0]) {
        return $defaults[$type][1];
    }

    return $text;
}, 10, 2);

/**
 * Automatic database update check on admin init
 * This ensures schema updates apply even if plugin is not deactivated/reactivated
 */
add_action('admin_init', 'mygls_update_db_check');
function mygls_update_db_check() {
    $current_version = get_option('mygls_db_version', '1.0');
    if ($current_version !== '1.1') {
        mygls_activate();
        update_option('mygls_db_version', '1.1');
    }
}

/**
 * Plugin activation hook
 */
function mygls_activate() {
    global $wpdb;

    $table_name = $wpdb->prefix . 'mygls_labels';
    $charset_collate = $wpdb->get_charset_collate();

    $sql = "CREATE TABLE IF NOT EXISTS $table_name (
        id bigint(20) NOT NULL AUTO_INCREMENT,
        order_id bigint(20) NOT NULL,
        parcel_id bigint(20) NOT NULL,
        parcel_number varchar(100) NOT NULL,
        carrier varchar(50) DEFAULT 'gls',
        tracking_url varchar(255) DEFAULT NULL,
        label_pdf longblob,
        status varchar(50) DEFAULT 'pending',
        created_at datetime DEFAULT CURRENT_TIMESTAMP,
        updated_at datetime DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        PRIMARY KEY (id),
        KEY order_id (order_id),
        KEY parcel_number (parcel_number)
    ) $charset_collate;";

    require_once(ABSPATH . 'wp-admin/includes/upgrade.php');
    dbDelta($sql);

    // Biztosítjuk, hogy meglévő tábla esetén is módosuljanak az oszlopok
    $wpdb->query("ALTER TABLE $table_name MODIFY parcel_number VARCHAR(100) NOT NULL");
    
    $carrier_column = $wpdb->get_results("SHOW COLUMNS FROM $table_name LIKE 'carrier'");
    if (empty($carrier_column)) {
        $wpdb->query("ALTER TABLE $table_name ADD carrier VARCHAR(50) DEFAULT 'gls' AFTER parcel_number");
    }

    // Schedule delivery status sync cron
    if (!wp_next_scheduled('mygls_sync_delivery_statuses')) {
        wp_schedule_event(time(), 'mygls_sync_interval', 'mygls_sync_delivery_statuses');
    }

    // Set default options
    if (!get_option('mygls_settings')) {
        update_option('mygls_settings', array(
            'country' => 'HU',
            'language' => 'hu',
            'test_mode' => false,
            'auto_generate_labels' => false,
            'auto_status_sync' => false,
            'status_sync_interval' => 60,
            'printer_type' => 'A4_2x2',
            'map_display_mode' => 'modal',
            'map_button_style' => 'primary',
            'map_position' => 'after_shipping',
            'enable_custom_checkout' => '1',
            'cod_fee_enabled' => '0',
            'cod_fee_amount' => '0',
            'cod_fee_label' => __('Cash on Delivery fee', 'mygls-woocommerce'),
            'cod_fee_taxable' => '0'
        ));
    }
}
register_activation_hook(__FILE__, 'mygls_activate');

/**
 * Plugin deactivation hook
 */
function mygls_deactivate() {
    // Clean up scheduled events
    wp_clear_scheduled_hook('mygls_sync_statuses');
    wp_clear_scheduled_hook('mygls_sync_delivery_statuses');
}
register_deactivation_hook(__FILE__, 'mygls_deactivate');

/**
 * Enqueue admin styles and scripts
 */
function mygls_admin_enqueue_scripts($hook) {
    // Get current screen
    $screen = get_current_screen();

    // Check if we're on relevant admin pages
    $is_settings_page = $hook === 'toplevel_page_mygls-settings';
    $is_orders_page = $hook === 'post.php' || $hook === 'edit.php';
    $is_hpos_order_page = $screen && in_array($screen->id, ['woocommerce_page_wc-orders', 'shop_order']);

    if (!$is_settings_page && !$is_orders_page && !$is_hpos_order_page) {
        return;
    }

    wp_enqueue_style(
        'mygls-admin-css',
        MYGLS_PLUGIN_URL . 'assets/css/admin.css',
        array(),
        MYGLS_VERSION
    );

    wp_enqueue_script(
        'mygls-admin-js',
        MYGLS_PLUGIN_URL . 'assets/js/admin.js',
        array('jquery'),
        MYGLS_VERSION,
        true
    );

    wp_localize_script('mygls-admin-js', 'myglsAdmin', array(
        'ajaxurl' => admin_url('admin-ajax.php'),
        'nonce' => wp_create_nonce('mygls_admin_nonce'),
        'i18n' => array(
            'processing' => __('Processing...', 'mygls-woocommerce'),
            'error' => __('Connection failed', 'mygls-woocommerce'),
            'confirmGenerate' => __('Are you sure you want to generate a shipping label?', 'mygls-woocommerce'),
            'confirmDelete' => __('Are you sure you want to delete this label? This action cannot be undone.', 'mygls-woocommerce')
        )
    ));
}
add_action('admin_enqueue_scripts', 'mygls_admin_enqueue_scripts');

/**
 * Enqueue frontend styles and scripts
 */
function mygls_frontend_enqueue_scripts() {
    // Only load on checkout page
    if (!is_checkout()) {
        return;
    }

    wp_enqueue_style(
        'mygls-frontend-css',
        MYGLS_PLUGIN_URL . 'assets/css/frontend.css',
        array(),
        MYGLS_VERSION
    );

    // The thank-you and order-pay pages have no shipping selection
    if (!mygls_is_checkout_form()) {
        return;
    }

    wp_enqueue_script(
        'mygls-parcelshop-map',
        MYGLS_PLUGIN_URL . 'assets/js/parcelshop-map.js',
        array('jquery'),
        MYGLS_VERSION,
        true
    );

    $settings = mygls_get_settings();
    wp_localize_script('mygls-parcelshop-map', 'myglsCheckout', array(
        'ajaxUrl' => admin_url('admin-ajax.php'),
        'nonce' => wp_create_nonce('mygls_checkout_nonce'),
        'country' => strtolower($settings['country'] ?? 'hu'),
        'language' => strtolower($settings['language'] ?? 'hu'),
        'enabledMethods' => $settings['parcelshop_enabled_methods'] ?? [],
        // Official GLS map widget, loaded by parcelshop-map.js only when it is needed
        'widgetUrl' => 'https://map.gls-hungary.com/widget/gls-dpm.js',
        'i18n' => array(
            'searching' => __('Keresés...', 'mygls-woocommerce'),
            'noResults' => __('Nem található csomagpont', 'mygls-woocommerce'),
            'error' => __('Hiba a csomagpontok betöltése közben', 'mygls-woocommerce'),
            'selectParcelshop' => __('Kérjük, válasszon egy csomagpontot', 'mygls-woocommerce'),
            'mapLoading' => __('A térkép betöltése folyamatban...', 'mygls-woocommerce'),
            'mapError' => __('A térképet most nem sikerült betölteni. Kérjük, kattintson újra a gombra, vagy válasszon másik szállítási módot.', 'mygls-woocommerce')
        )
    ));
}
add_action('wp_enqueue_scripts', 'mygls_frontend_enqueue_scripts');

/**
 * Add settings link to plugin page
 */
function mygls_plugin_action_links($links) {
    $settings_link = '<a href="' . admin_url('admin.php?page=mygls-settings') . '">' . __('Settings', 'mygls-woocommerce') . '</a>';
    array_unshift($links, $settings_link);
    return $links;
}
add_filter('plugin_action_links_' . MYGLS_PLUGIN_BASENAME, 'mygls_plugin_action_links');

/**
 * Logging function
 */
function mygls_log($message, $level = 'info') {
    if (function_exists('wc_get_logger')) {
        $logger = wc_get_logger();
        $logger->log($level, $message, array('source' => 'mygls'));
    }
}

/**
 * Disable cart fragments on non-cart and non-checkout pages to save server resources
 */
add_action('wp_enqueue_scripts', function() {
    if (function_exists('is_cart') && function_exists('is_checkout')) {
        if (!is_cart() && !is_checkout()) {
            wp_dequeue_script('wc-cart-fragments');
        }
    }
}, 99);
