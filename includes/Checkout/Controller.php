<?php
/**
 * Custom Checkout Controller
 * Controls the checkout page layout and field order when GLS Custom Checkout is enabled
 */

namespace MyGLS\Checkout;

if (!defined('ABSPATH')) {
    exit;
}

class Controller {
    private $settings;
    private $enabled;
    private $field_priorities = [];
    private $default_field_order = ['billing', 'shipping_method', 'shipping', 'parcelshop', 'order_notes', 'payment'];
    private static $instance = null;

    /** Payment HTML already rendered by WooCommerce for the current AJAX refresh */
    private $payment_markup = null;

    /**
     * Get singleton instance
     */
    public static function get_instance() {
        if (self::$instance === null) {
            self::$instance = new self();
        }
        return self::$instance;
    }

    private function __construct() {
        $this->settings = get_option('mygls_settings', []);
        $this->enabled = ($this->settings['enable_custom_checkout'] ?? '0') === '1';
        $this->parcelshop_methods = array_filter((array) ($this->settings['parcelshop_enabled_methods'] ?? []));

        if (!$this->enabled) {
            return;
        }

        // Initialize custom checkout hooks
        $this->init_hooks();
    }

    /**
     * Initialize WordPress/WooCommerce hooks
     */
    private function init_hooks() {
        // Override checkout fields order
        add_filter('woocommerce_checkout_fields', [$this, 'reorder_checkout_fields'], 9999);

        // Completely replace default checkout layout
        add_filter('woocommerce_locate_template', [$this, 'custom_checkout_template'], 10, 3);

        // Ensure custom sections stay in sync with checkout fragments
        add_filter('woocommerce_update_order_review_fragments', [$this, 'register_checkout_fragments']);

        // Enqueue custom checkout styles
        add_action('wp_enqueue_scripts', [$this, 'enqueue_custom_styles']);

        // Enqueue custom checkout scripts
        add_action('wp_enqueue_scripts', [$this, 'enqueue_custom_scripts']);

        // Prevent parcelshop selector from rendering inside shipping method list when custom checkout is active
        add_filter('mygls_show_parcelshop_selector', [$this, 'maybe_hide_inline_parcelshop_selector'], 10, 2);

        // Tell WooCommerce when the customer entered a separate shipping address
        add_action('woocommerce_checkout_process', [$this, 'sync_ship_to_different_address'], 1);

        // Privacy policy checkbox validation
        add_action('woocommerce_checkout_process', [$this, 'validate_privacy_checkbox']);

        // Save privacy policy checkbox value
        add_action('woocommerce_checkout_update_order_meta', [$this, 'save_privacy_checkbox']);

        // Format prices as integers (no decimals) on checkout page
        add_filter('wc_price_args', [$this, 'format_checkout_price_args']);

        // Ensure shipping name fields are enabled
        add_filter('woocommerce_checkout_fields', [$this, 'ensure_shipping_name_fields'], 9998);

        // Ensure billing email appears first
        add_filter('woocommerce_checkout_fields', [$this, 'ensure_billing_email_first'], 9997);
    }

    /**
     * Ensure shipping name fields are present
     */
    public function ensure_shipping_name_fields($fields) {
        // Ensure shipping first name field exists
        if (!isset($fields['shipping']['shipping_first_name'])) {
            $fields['shipping']['shipping_first_name'] = [
                'label' => __('Keresztnév', 'mygls-woocommerce'),
                'required' => true,
                'class' => ['form-row-first'],
                'priority' => 10,
            ];
        }

        // Ensure shipping last name field exists
        if (!isset($fields['shipping']['shipping_last_name'])) {
            $fields['shipping']['shipping_last_name'] = [
                'label' => __('Vezetéknév', 'mygls-woocommerce'),
                'required' => true,
                'class' => ['form-row-last'],
                'priority' => 20,
            ];
        }

        // Ensure shipping company field exists
        if (!isset($fields['shipping']['shipping_company'])) {
            $fields['shipping']['shipping_company'] = [
                'label' => __('Cégnév', 'mygls-woocommerce'),
                'class' => ['form-row-wide'],
                'required' => false,
                'priority' => 30,
            ];
        }

        return $fields;
    }

    /**
     * Ensure billing email field exists and is first in the billing section
     */
    public function ensure_billing_email_first($fields) {
        if (!isset($fields['billing']['billing_email'])) {
            $fields['billing']['billing_email'] = [
                'label' => __('Email cím', 'mygls-woocommerce'),
                'required' => true,
                'type' => 'email',
                'class' => ['form-row-wide'],
                'priority' => 5,
            ];
        } else {
            $fields['billing']['billing_email']['priority'] = 5;
            $fields['billing']['billing_email']['class'] = array_values(array_unique(array_merge(
                (array) ($fields['billing']['billing_email']['class'] ?? []),
                ['form-row-wide']
            )));
        }

        foreach ($fields['billing'] as $key => $field) {
            $label = isset($field['label']) ? (string) $field['label'] : '';
            $type = isset($field['type']) ? (string) $field['type'] : '';
            if (
                $label === 'Subscribe to our Newsletter'
                || $label === __('Subscribe to our Newsletter', 'mygls-woocommerce')
                || stripos($key, 'newsletter') !== false
                || stripos($key, 'subscribe') !== false
            ) {
                $fields['billing'][$key]['priority'] = 6;
                if ($type === 'checkbox') {
                    $fields['billing'][$key]['class'] = array_values(array_unique(array_merge(
                        (array) ($fields['billing'][$key]['class'] ?? []),
                        ['form-row-wide']
                    )));
                }
                break;
            }
        }

        return $fields;
    }

    /**
     * Reorder checkout fields based on admin settings
     */
    public function reorder_checkout_fields($fields) {
        $field_order = $this->get_configured_field_order();

        // Set custom priorities for field groups
        $priorities = [];
        foreach ($field_order as $index => $section) {
            $priorities[$section] = ($index + 1) * 10;
        }

        // Store priorities for later use
        $this->field_priorities = $priorities;

        return $fields;
    }

    /**
     * Use custom checkout template
     */
    public function custom_checkout_template($template, $template_name, $template_path) {
        // Override checkout templates
        $templates_to_override = [
            'checkout/form-checkout.php',
            'checkout/review-order.php'
        ];

        if (in_array($template_name, $templates_to_override, true)) {
            $custom_template = MYGLS_PLUGIN_DIR . 'templates/' . $template_name;
            if (file_exists($custom_template)) {
                return $custom_template;
            }
        }

        return $template;
    }

    /**
     * Render checkout sections in custom order
     */
    public function render_checkout_sections() {
        $field_order = $this->get_configured_field_order();

        foreach ($field_order as $section) {
            echo $this->get_section_wrapper_markup($section);
        }
    }

    /**
     * Build wrapper markup for a checkout section so it can be replaced via fragments
     */
    private function get_section_wrapper_markup(string $section): string {
        $content = $this->get_section_markup($section);

        $classes = ['mygls-section-wrapper'];
        if ($content === '') {
            $classes[] = 'mygls-section-wrapper--empty';
        }

        return sprintf(
            '<div id="mygls-section-wrapper-%1$s" class="%2$s">%3$s</div>',
            esc_attr($section),
            esc_attr(implode(' ', $classes)),
            $content
        );
    }

    /**
     * Generate markup for an individual checkout section
     */
    private function get_section_markup(string $section): string {
        if (!function_exists('WC')) {
            return '';
        }

        $checkout = WC()->checkout();

        switch ($section) {
            case 'billing':
                ob_start();
                echo '<div class="mygls-checkout-section mygls-section-billing">';
                echo '<h3 class="mygls-section-title">';
                echo mygls_icon('user');
                echo esc_html__('Számlázási adatok', 'mygls-woocommerce');
                echo '</h3>';
                echo '<div class="mygls-section-content">';
                foreach ($checkout->get_checkout_fields('billing') as $key => $field) {
                    woocommerce_form_field($key, $field, $checkout->get_value($key));
                }
                echo $this->get_account_fields_markup($checkout);
                echo '</div>';
                echo '</div>';
                return ob_get_clean();

            case 'shipping_method':
                if (!WC()->cart || !WC()->cart->needs_shipping()) {
                    return '';
                }

                ob_start();
                echo '<div class="mygls-checkout-section mygls-section-shipping-method">';
                echo '<h3 class="mygls-section-title">';
                echo mygls_icon('truck');
                echo esc_html__('Szállítási mód', 'mygls-woocommerce');
                echo '</h3>';
                echo '<div class="mygls-section-content">';
                echo $this->get_shipping_methods_markup();
                echo '</div>';
                echo '</div>';
                return ob_get_clean();

            case 'shipping':
                if (!WC()->session || $this->is_parcelshop_delivery_selected() || !WC()->cart || !WC()->cart->needs_shipping() || wc_ship_to_billing_address_only()) {
                    return '';
                }

                ob_start();
                echo '<div class="mygls-checkout-section mygls-section-shipping">';
                echo '<h3 class="mygls-section-title">';
                echo mygls_icon('map-pin');
                echo esc_html__('Szállítási adatok', 'mygls-woocommerce');
                echo '</h3>';
                echo '<div class="mygls-section-content">';

                $ship_to_different = $this->is_different_shipping_address_posted();

                // Marks in the posted data that this form was shown to the customer
                echo '<input type="hidden" name="mygls_shipping_form" value="1" />';

                // Native WooCommerce flag, kept in sync by custom-checkout.js. Without it
                // WooCommerce overwrites the shipping address with the billing address.
                echo '<div id="ship-to-different-address" style="display:none" aria-hidden="true">';
                echo '<input type="checkbox" id="ship-to-different-address-checkbox" name="ship_to_different_address" value="1" tabindex="-1" ' . checked($ship_to_different, true, false) . ' />';
                echo '</div>';

                // Add checkbox for "same as billing"
                echo '<div class="mygls-same-as-billing-wrapper">';
                echo '<label class="mygls-same-as-billing-label">';
                echo '<input type="checkbox" id="mygls_same_as_billing" name="mygls_same_as_billing" ' . checked($ship_to_different, false, false) . ' />';
                echo '<span>' . esc_html__('Megegyezik a számlázási adatokkal', 'mygls-woocommerce') . '</span>';
                echo '</label>';
                echo '</div>';

                // Shipping fields wrapper
                echo '<div class="mygls-shipping-fields-wrap">';
                foreach ($checkout->get_checkout_fields('shipping') as $key => $field) {
                    woocommerce_form_field($key, $field, $checkout->get_value($key));
                }
                echo '</div>';

                echo '</div>';
                echo '</div>';
                return ob_get_clean();

            case 'parcelshop':
                if (!WC()->session || !$this->is_parcelshop_delivery_selected()) {
                    return '';
                }

                ob_start();
                echo '<div class="mygls-checkout-section mygls-section-parcelshop">';
                echo '<h3 class="mygls-section-title">';
                echo mygls_icon('map');
                echo esc_html__('Csomagpont kiválasztása', 'mygls-woocommerce');
                echo '</h3>';
                echo '<div class="mygls-section-content">';
                
                $selected_method = $this->get_selected_parcelshop_method();
                if ($selected_method && strpos($selected_method, 'expressone') !== false) {
                    echo do_shortcode('[expressone_parcelshop_selector]');
                } else {
                    echo do_shortcode('[mygls_parcelshop_selector]');
                }
                
                echo '</div>';
                echo '</div>';
                return ob_get_clean();

            case 'order_notes':
                if (!apply_filters('woocommerce_enable_order_notes_field', 'yes' === get_option('woocommerce_enable_order_comments', 'yes'))) {
                    return '';
                }

                ob_start();
                echo '<div class="mygls-checkout-section mygls-section-notes">';
                echo '<h3 class="mygls-section-title">';
                echo mygls_icon('edit');
                echo esc_html__('Megjegyzések a rendeléshez', 'mygls-woocommerce');
                echo '</h3>';
                echo '<div class="mygls-section-content">';
                foreach ($checkout->get_checkout_fields('order') as $key => $field) {
                    woocommerce_form_field($key, $field, $checkout->get_value($key));
                }
                echo '</div>';
                echo '</div>';
                return ob_get_clean();

            case 'payment':
                ob_start();
                echo '<div class="mygls-checkout-section mygls-section-payment">';
                echo '<h3 class="mygls-section-title">';
                echo mygls_icon('credit-card');
                echo esc_html__('Fizetési mód', 'mygls-woocommerce');
                echo '</h3>';
                echo '<div class="mygls-section-content">';
                if ($this->payment_markup !== null) {
                    echo $this->payment_markup;
                } else {
                    woocommerce_checkout_payment();
                }
                echo '<div class="mygls-mobile-order-summary-anchor"></div>';
                echo $this->get_mobile_order_summary_markup();

                // Add privacy policy checkbox
                echo '<div class="mygls-privacy-checkbox-wrapper">';
                woocommerce_form_field('mygls_privacy_policy', [
                    'type' => 'checkbox',
                    'class' => ['form-row-wide', 'mygls-privacy-policy-checkbox'],
                    'label' => sprintf(
                        __('Elolvastam és elfogadom az %s', 'mygls-woocommerce'),
                        '<a href="' . esc_url(get_privacy_policy_url()) . '" target="_blank">' . __('adatkezelési tájékoztatót', 'mygls-woocommerce') . '</a>'
                    ),
                    'required' => true,
                ], $checkout->get_value('mygls_privacy_policy'));
                echo '</div>';

                echo '</div>';
                echo '</div>';
                return ob_get_clean();
        }

        return '';
    }

    private function get_mobile_order_summary_markup(): string {
        if (!function_exists('WC') || !WC()->cart) {
            return '';
        }

        $cart = WC()->cart;
        $item_count = $cart->get_cart_contents_count();
        $totals = $cart->get_totals();
        $subtotal = $totals['subtotal'] ?? 0;
        $shipping_total = ($totals['shipping_total'] ?? 0) + ($totals['shipping_tax'] ?? 0);
        $grand_total = $totals['total'] ?? 0;
        $fees = $cart->get_fees();

        $popup_id = 'mygls-cart-popup';

        ob_start();
        ?>
        <div class="mygls-mobile-order-summary" aria-hidden="false">
            <div class="mygls-mobile-order-summary-header">
                <span class="mygls-mobile-order-summary-title"><?php echo esc_html__('Rendelés összesítő', 'mygls-woocommerce'); ?></span>
                <div class="mygls-mobile-order-summary-actions">
                    <span class="mygls-mobile-order-summary-count">
                        <?php echo esc_html(sprintf(__('A kosárban %d tétel van.', 'mygls-woocommerce'), $item_count)); ?>
                    </span>
                    <button type="button" class="mygls-mobile-cart-link" data-mygls-cart-popup="<?php echo esc_attr($popup_id); ?>">
                        <?php echo esc_html__('Kosár tartalma', 'mygls-woocommerce'); ?>
                    </button>
                </div>
            </div>
            <div class="mygls-mobile-order-summary-totals">
                <div class="mygls-summary-line">
                    <span><?php echo esc_html__('Részösszeg', 'mygls-woocommerce'); ?></span>
                    <span><?php echo wp_kses_post(wc_price($subtotal)); ?></span>
                </div>
                <?php foreach ($cart->get_coupons() as $coupon) : ?>
                    <div class="mygls-summary-line mygls-summary-coupon">
                        <span><?php wc_cart_totals_coupon_label($coupon); ?></span>
                        <span><?php wc_cart_totals_coupon_html($coupon); ?></span>
                    </div>
                <?php endforeach; ?>
                <div class="mygls-summary-line">
                    <span><?php echo esc_html__('Szállítás', 'mygls-woocommerce'); ?></span>
                    <span><?php echo wp_kses_post(wc_price($shipping_total)); ?></span>
                </div>
                <?php if (!empty($fees)) : ?>
                    <?php foreach ($fees as $fee) : ?>
                        <div class="mygls-summary-line">
                            <span><?php echo esc_html($fee->name); ?></span>
                            <span><?php echo wp_kses_post(wc_price($fee->amount + $fee->tax)); ?></span>
                        </div>
                    <?php endforeach; ?>
                <?php endif; ?>
                <div class="mygls-summary-line mygls-summary-total">
                    <span><?php echo esc_html__('Összesen', 'mygls-woocommerce'); ?></span>
                    <span><?php echo wp_kses_post(wc_price($grand_total)); ?></span>
                </div>
            </div>
            <div class="mygls-cart-popup" id="<?php echo esc_attr($popup_id); ?>" aria-hidden="true" role="dialog" aria-modal="true">
                <div class="mygls-cart-popup__overlay" data-mygls-cart-popup-close></div>
                <div class="mygls-cart-popup__content" role="document">
                    <div class="mygls-cart-popup__header">
                        <h4><?php echo esc_html__('Kosár tartalma', 'mygls-woocommerce'); ?></h4>
                        <button type="button" class="mygls-cart-popup__close" data-mygls-cart-popup-close aria-label="<?php echo esc_attr__('Bezárás', 'mygls-woocommerce'); ?>">
                            ×
                        </button>
                    </div>
                    <ul class="mygls-cart-popup__items">
                        <?php foreach ($cart->get_cart() as $cart_item) : ?>
                            <?php
                            $product = $cart_item['data'] ?? null;
                            $quantity = $cart_item['quantity'] ?? 0;
                            if (!$product || $quantity < 1) {
                                continue;
                            }
                            $item_name = $product->get_name();
                            $item_total = $cart->get_product_subtotal($product, $quantity);
                            $item_thumbnail = $product->get_image('thumbnail', [
                                'class' => 'mygls-cart-popup__thumb',
                                'alt' => $item_name,
                            ]);
                            $attribute_values = [];
                            $variation = $cart_item['variation'] ?? [];
                            $attribute_groups = [
                                [
                                    'attribute_pa_termektipus',
                                    'attribute_termektipus',
                                    'pa_termektipus',
                                    'termektipus',
                                    'attribute_pa_type',
                                    'attribute_type',
                                    'pa_type',
                                    'type',
                                ],
                                [
                                    'attribute_pa_szin',
                                    'attribute_szin',
                                    'pa_szin',
                                    'szin',
                                    'attribute_pa_color',
                                    'attribute_color',
                                    'pa_color',
                                    'color',
                                ],
                                [
                                    'attribute_pa_meret',
                                    'attribute_meret',
                                    'pa_meret',
                                    'meret',
                                    'attribute_pa_size',
                                    'attribute_size',
                                    'pa_size',
                                    'size',
                                ],
                            ];

                            foreach ($attribute_groups as $attribute_keys) {
                                $value = '';
                                foreach ($attribute_keys as $attribute_key) {
                                    if (!isset($variation[$attribute_key]) || $variation[$attribute_key] === '') {
                                        continue;
                                    }

                                    $value = (string) $variation[$attribute_key];
                                    $taxonomy = str_replace('attribute_', '', $attribute_key);
                                    if (taxonomy_exists($taxonomy)) {
                                        $term = get_term_by('slug', $value, $taxonomy);
                                        if ($term && !is_wp_error($term)) {
                                            $value = $term->name;
                                        }
                                    }
                                    break;
                                }

                                if ($value !== '') {
                                    $attribute_values[] = $value;
                                }
                            }

                            $bonus_fee = '';
                            foreach (mygls_get_cart_item_data($cart_item) as $data) {
                                if (stripos($data['key'], 'bónusz') !== false || stripos($data['key'], 'bonus') !== false) {
                                    $bonus_fee = $data['display'];
                                    break;
                                }
                            }
                            ?>
                            <li class="mygls-cart-popup__item">
                                <div class="mygls-cart-popup__item-thumb"><?php echo wp_kses_post($item_thumbnail); ?></div>
                                <div class="mygls-cart-popup__item-details">
                                    <div class="mygls-cart-popup__item-name"><?php echo esc_html($item_name); ?></div>
                                    <div class="mygls-cart-popup__item-meta">
                                        <span class="mygls-cart-popup__item-qty"><?php echo esc_html(sprintf(__('Mennyiség: %d', 'mygls-woocommerce'), $quantity)); ?></span>
                                        <span class="mygls-cart-popup__item-total"><?php echo wp_kses_post($item_total); ?></span>
                                    </div>
                                    <?php if (!empty($attribute_values)) : ?>
                                        <div class="mygls-cart-popup__item-attributes">
                                            <?php echo esc_html(implode(', ', $attribute_values)); ?>
                                        </div>
                                    <?php endif; ?>
                                    <?php if ($bonus_fee !== '') : ?>
                                        <div class="mygls-cart-popup__item-bonus">
                                            <?php echo esc_html($bonus_fee); ?>
                                        </div>
                                    <?php endif; ?>
                                </div>
                                <?php
                                ?>
                            </li>
                        <?php endforeach; ?>
                    </ul>
                </div>
            </div>
        </div>
        <?php

        return ob_get_clean();
    }

    /**
     * Render shipping methods selection
     */
    private function render_shipping_methods() {
        echo $this->get_shipping_methods_markup();
    }

    private function get_shipping_methods_markup(): string {
        if (!function_exists('WC') || !WC()->cart) {
            return '<div id="mygls-shipping-methods"></div>';
        }

        $needs_shipping = WC()->cart->needs_shipping();
        $show_shipping = WC()->cart->show_shipping();
        $enabled_methods = $this->settings['parcelshop_enabled_methods'] ?? [];

        ob_start();

        echo '<div id="mygls-shipping-methods">';

        if (!$needs_shipping) {
            echo '<p class="mygls-no-shipping">' . esc_html__('Ehhez a rendeléshez nincs szükség szállításra.', 'mygls-woocommerce') . '</p>';
            echo '</div>';
            return ob_get_clean();
        }

        if (!$show_shipping) {
            echo '<p class="mygls-no-shipping">' . esc_html__('Add meg a szállítási címet, hogy elérhetőek legyenek a szállítási módok.', 'mygls-woocommerce') . '</p>';
            echo '</div>';
            return ob_get_clean();
        }

        $packages = WC()->shipping()->get_packages();
        $chosen_methods = [];

        if (WC()->session) {
            $chosen_methods = (array) WC()->session->get('chosen_shipping_methods', []);
        }

        if (empty($packages)) {
            echo '<p class="mygls-no-shipping">' . esc_html__('Jelenleg nincsenek elérhető szállítási módok.', 'mygls-woocommerce') . '</p>';
            echo '</div>';
            return ob_get_clean();
        }

        $multiple_packages = count($packages) > 1;

        foreach ($packages as $package_index => $package) {
            $available_methods = $package['rates'] ?? [];

            if (empty($available_methods)) {
                echo '<p class="mygls-no-shipping">' . esc_html__('Jelenleg nincsenek elérhető szállítási módok.', 'mygls-woocommerce') . '</p>';
                continue;
            }

            $available_count = count($available_methods);
            $chosen_for_package = $chosen_methods[$package_index] ?? '';

            if ($multiple_packages) {
                $package_name = apply_filters('woocommerce_shipping_package_name', sprintf(__('Csomag %d', 'mygls-woocommerce'), $package_index + 1), $package_index, $package);
                echo '<p class="shipping-package-title">' . esc_html($package_name) . '</p>';
            }

            $list_id = $package_index === 0 ? 'shipping_method' : sprintf('shipping_method_%d', $package_index);

            echo '<ul class="woocommerce-shipping-methods" id="' . esc_attr($list_id) . '" data-package-index="' . esc_attr((string) $package_index) . '">';

            foreach ($available_methods as $rate_id => $method) {
                $method_id = method_exists($method, 'get_id') ? $method->get_id() : $rate_id;
                $sanitized_id = sanitize_title($method_id);
                $input_id = sprintf('shipping_method_%d_%s', $package_index, $sanitized_id);
                $is_checked = checked($method_id, $chosen_for_package, false);
                $is_parcelshop_rate = $this->is_parcelshop_method($method_id, $enabled_methods);

                if ('' === $chosen_for_package && $available_count === 1) {
                    $is_checked = 'checked="checked"';
                }

                $li_classes = [];
                if ($is_parcelshop_rate) {
                    $li_classes[] = 'mygls-shipping-method--parcelshop';
                }

                echo '<li' . (!empty($li_classes) ? ' class="' . esc_attr(implode(' ', $li_classes)) . '"' : '') . '>';
                printf(
                    '<input type="radio" name="shipping_method[%1$s]" data-index="%1$s" id="%2$s" value="%3$s" class="shipping_method" data-parcelshop="%5$s" %4$s />',
                    esc_attr((string) $package_index),
                    esc_attr($input_id),
                    esc_attr($method_id),
                    $is_checked,
                    esc_attr($is_parcelshop_rate ? '1' : '0')
                );

                $label = function_exists('wc_cart_totals_shipping_method_label')
                    ? wc_cart_totals_shipping_method_label($method)
                    : $method->get_label();

                // Get method logo from GLS admin settings
                $logo_html = '';
                $method_logos = $this->settings['shipping_method_logos'] ?? [];
                $logo_url = $method_logos[$method_id] ?? '';
                if (!empty($logo_url)) {
                    $logo_html = sprintf(
                        '<img src="%s" alt="" class="mygls-shipping-method-logo" />',
                        esc_url($logo_url)
                    );
                }

                printf(
                    '<label for="%1$s">%2$s%3$s</label>',
                    esc_attr($input_id),
                    $logo_html,
                    wp_kses_post($label)
                );

                if (method_exists($method, 'get_method_description')) {
                    $description = $method->get_method_description();
                    if (!empty($description)) {
                        echo '<p class="shipping-method-description">' . wp_kses_post($description) . '</p>';
                    }
                }

                do_action('woocommerce_after_shipping_rate', $method, $package_index);
                echo '</li>';
            }

            echo '</ul>';
        }

        echo '</div>';

        return ob_get_clean();
    }

    public function register_checkout_fragments($fragments) {
        $fragments['div#mygls-shipping-methods'] = $this->get_shipping_methods_markup();

        // Do not redraw a shipping form the customer is already filling in: it would
        // discard what they typed. custom-checkout.js hides it for parcelshop delivery.
        $posted = $this->get_posted_checkout_data();
        if (empty($posted['mygls_shipping_form']) || !WC()->cart || !WC()->cart->needs_shipping()) {
            $fragments['#mygls-section-wrapper-shipping'] = $this->get_section_wrapper_markup('shipping');
        }

        $fragments['#mygls-section-wrapper-parcelshop'] = $this->get_section_wrapper_markup('parcelshop');

        // WooCommerce has just rendered the payment box for its own fragment: reuse it
        $this->payment_markup = $fragments['.woocommerce-checkout-payment'] ?? null;
        $fragments['#mygls-section-wrapper-payment'] = $this->get_section_wrapper_markup('payment');
        $this->payment_markup = null;

        return $fragments;
    }

    public function maybe_hide_inline_parcelshop_selector($show, $method) {
        if (!$this->enabled) {
            return $show;
        }

        return false;
    }

    /**
     * Enqueue custom checkout styles
     */
    public function enqueue_custom_styles() {
        if (!is_checkout()) {
            return;
        }

        // Load settings fresh to ensure we get the latest value
        $current_settings = get_option('mygls_settings', []);
        $logo_size = absint($current_settings['shipping_logo_size'] ?? 40);
        if ($logo_size < 20) $logo_size = 20;
        if ($logo_size > 100) $logo_size = 100;

        wp_enqueue_style(
            'mygls-custom-checkout-css',
            MYGLS_PLUGIN_URL . 'assets/css/custom-checkout.css',
            ['mygls-frontend-css'],
            MYGLS_VERSION
        );
        wp_add_inline_style('mygls-custom-checkout-css', ':root{--mygls-logo-size:' . $logo_size . 'px}');
    }

    /**
     * Enqueue custom checkout scripts
     */
    public function enqueue_custom_scripts() {
        if (!mygls_is_checkout_form()) {
            return;
        }

        wp_register_script(
            'mygls-custom-checkout',
            MYGLS_PLUGIN_URL . 'assets/js/custom-checkout.js',
            ['jquery', 'wc-checkout'],
            MYGLS_VERSION,
            true
        );

        // Changing the payment method only affects the total when there is a COD fee
        $cod_fee_active = ($this->settings['cod_fee_enabled'] ?? '0') === '1'
            && (float) ($this->settings['cod_fee_amount'] ?? 0) > 0;

        $settings = [
            'refreshOnPaymentChange' => (bool) apply_filters('mygls_refresh_on_payment_change', $cod_fee_active),
            'loadingMessage'    => __('Betöltés...', 'mygls-woocommerce'),
            'placeholderMarkup' => '<div class="mygls-checkout-section mygls-section-loading"><div class="mygls-section-content"><p class="mygls-loading-message"></p></div></div>',
        ];

        wp_localize_script('mygls-custom-checkout', 'myglsCustomCheckout', $settings);
        wp_enqueue_script('mygls-custom-checkout');
    }

    private function get_configured_field_order(): array {
        $configured = $this->settings['checkout_field_order'] ?? $this->default_field_order;

        if (!is_array($configured)) {
            $configured = $this->default_field_order;
        }

        $allowed_sections = $this->default_field_order;
        $normalised_order = array_values(array_intersect($configured, $allowed_sections));

        foreach ($allowed_sections as $section) {
            if (!in_array($section, $normalised_order, true)) {
                $normalised_order[] = $section;
            }
        }

        return $normalised_order;
    }

    private function get_selected_parcelshop_method() {
        if (!function_exists('WC') || !WC()->session) {
            return false;
        }

        if (!WC()->cart || !WC()->cart->needs_shipping()) {
            return false;
        }

        $shipping = WC()->shipping();
        if (!$shipping) {
            return false;
        }

        $enabled_methods = $this->settings['parcelshop_enabled_methods'] ?? [];
        
        $chosen_methods = (array) WC()->session->get('chosen_shipping_methods', []);

        foreach ($chosen_methods as $chosen_method) {
            if ($this->is_parcelshop_method($chosen_method, $enabled_methods)) {
                return $chosen_method;
            }
            // Check if it's expressly an Express One parcelshop method
            if (strpos($chosen_method, 'expressone') !== false) {
                $parts = explode(':', $chosen_method);
                $instance_id = isset($parts[1]) ? intval($parts[1]) : 0;
                
                if ($instance_id > 0 && class_exists('\ExpressOne\Shipping\Method')) {
                    $eo_method = new \ExpressOne\Shipping\Method($instance_id);
                    if (method_exists($eo_method, 'is_parcelshop_delivery') && $eo_method->is_parcelshop_delivery()) {
                        return $chosen_method;
                    }
                }
            }
        }

        $packages = $shipping->get_packages();
        foreach ($packages as $package) {
            $available_methods = $package['rates'] ?? [];
            if (count($available_methods) !== 1) {
                continue;
            }

            $method = reset($available_methods);
            if (is_object($method) && method_exists($method, 'get_id')) {
                if ($this->is_parcelshop_method($method->get_id(), $enabled_methods)) {
                    return $method->get_id();
                }
            }
        }

        return false;
    }

    private function is_parcelshop_delivery_selected(): bool {
        return $this->get_selected_parcelshop_method() !== false;
    }

    private function is_parcelshop_method(string $method_id, array $enabled_methods): bool {
        foreach ($enabled_methods as $enabled_method) {
            if ($method_id === $enabled_method || strpos($method_id, $enabled_method) === 0) {
                return true;
            }
        }
        
        // Check if it's expressly an Express One parcelshop method
        if (strpos($method_id, 'expressone') !== false) {
            $parts = explode(':', $method_id);
            $instance_id = isset($parts[1]) ? intval($parts[1]) : 0;
            
            if ($instance_id > 0 && class_exists('\ExpressOne\Shipping\Method')) {
                $eo_method = new \ExpressOne\Shipping\Method($instance_id);
                if (method_exists($eo_method, 'is_parcelshop_delivery') && $eo_method->is_parcelshop_delivery()) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Checkout form values, from either the order submit or the update_order_review AJAX call
     */
    private function get_posted_checkout_data(): array {
        if (isset($_POST['post_data']) && is_string($_POST['post_data'])) {
            parse_str(wp_unslash($_POST['post_data']), $data);
            return $data;
        }

        return wp_unslash($_POST);
    }

    /**
     * Whether the shipping form was shown and the customer unticked "same as billing"
     */
    private function is_different_shipping_address_posted(): bool {
        $data = $this->get_posted_checkout_data();

        return !empty($data['mygls_shipping_form']) && empty($data['mygls_same_as_billing']);
    }

    /**
     * Set WooCommerce's ship_to_different_address flag before it reads the posted data.
     * The order must not depend on JavaScript having kept the hidden checkbox in sync.
     */
    public function sync_ship_to_different_address() {
        if (empty($_POST['mygls_shipping_form'])) {
            return;
        }

        $enabled_methods = array_filter((array) ($this->settings['parcelshop_enabled_methods'] ?? []));
        $is_parcelshop = false;
        foreach ((array) wc_clean(wp_unslash($_POST['shipping_method'] ?? [])) as $method_id) {
            if ($this->is_parcelshop_method((string) $method_id, $enabled_methods)) {
                $is_parcelshop = true;
                break;
            }
        }

        if (!$is_parcelshop && $this->is_different_shipping_address_posted()) {
            $_POST['ship_to_different_address'] = '1';
        } else {
            unset($_POST['ship_to_different_address']);
        }
    }

    /**
     * Account creation fields, same markup as WooCommerce's form-billing.php
     * so that its checkout.js can toggle them
     */
    private function get_account_fields_markup($checkout): string {
        if (is_user_logged_in() || !$checkout->is_registration_enabled()) {
            return '';
        }

        ob_start();
        ?>
        <div class="woocommerce-account-fields">
            <?php if (!$checkout->is_registration_required()) : ?>
                <p class="form-row form-row-wide create-account">
                    <label class="woocommerce-form__label woocommerce-form__label-for-checkbox checkbox">
                        <input class="woocommerce-form__input woocommerce-form__input-checkbox input-checkbox" id="createaccount" <?php checked(true === $checkout->get_value('createaccount') || true === apply_filters('woocommerce_create_account_default_checked', false)); ?> type="checkbox" name="createaccount" value="1" />
                        <span><?php esc_html_e('Create an account?', 'woocommerce'); ?></span>
                    </label>
                </p>
            <?php endif; ?>

            <?php do_action('woocommerce_before_checkout_registration_form', $checkout); ?>

            <?php $account_fields = $checkout->get_checkout_fields('account'); ?>
            <?php if ($account_fields) : ?>
                <div class="create-account">
                    <?php foreach ($account_fields as $key => $field) : ?>
                        <?php woocommerce_form_field($key, $field, $checkout->get_value($key)); ?>
                    <?php endforeach; ?>
                    <div class="clear"></div>
                </div>
            <?php endif; ?>

            <?php do_action('woocommerce_after_checkout_registration_form', $checkout); ?>
        </div>
        <?php
        return ob_get_clean();
    }

    /**
     * Validate privacy policy checkbox
     */
    public function validate_privacy_checkbox() {
        if (empty($_POST['mygls_privacy_policy'])) {
            wc_add_notice(__('Kérjük, fogadja el az adatkezelési tájékoztatót a folytatáshoz.', 'mygls-woocommerce'), 'error');
        }
    }

    /**
     * Save privacy policy checkbox value to order meta
     */
    public function save_privacy_checkbox($order_id) {
        if (!empty($_POST['mygls_privacy_policy'])) {
            update_post_meta($order_id, '_mygls_privacy_policy_accepted', '1');
            update_post_meta($order_id, '_mygls_privacy_policy_accepted_date', current_time('mysql'));
        }
    }

    /**
     * Format prices as integers (no decimals) on checkout page
     */
    public function format_checkout_price_args($args) {
        if (is_checkout()) {
            $args['decimals'] = 0;
        }
        return $args;
    }
}
