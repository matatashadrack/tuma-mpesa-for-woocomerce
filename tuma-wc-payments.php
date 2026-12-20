<?php

/**
 * @package Tuma Payments for WooCommerce
 * @author Tuma Payments < matata@tuma.co.ke >
 * @version 2.1.1
 *
 * Plugin Name: Tuma Payments for WooCommerce
 * Plugin URI: https://merchant.tuma.co.ke/
 * Description: This plugin extends WordPress and WooCommerce functionality to integrate your online shop with bank accounts to accept and process online payments via M-Pesa. Supports product variations sync with Tuma POS.
 * Author: Shadrack Matata < matata@tuma.co.ke >
 * Version: 2.1.1
 * Author URI: https://twitter.com/shadrac_matata/
 *
 * Requires at least: 6.7
 * Tested up to: 6.7
 * Requires PHP: 7.4
 *
 * WC requires at least: 8.0.0
 * WC tested up to: 10.4.3
 *
 * License: GPLv3
 * License URI: http://www.gnu.org/licenses/gpl-3.0.html
 */

// Exit if accessed directly.
if (!defined('ABSPATH')) {
    exit;
}

define('TUMA_WC_VER', '2.1.1');
if (!defined('TUMA_WC_PLUGIN_FILE')) {
    define('TUMA_WC_PLUGIN_FILE', __FILE__);
}

require_once plugin_dir_path(__FILE__) . 'includes/class-tuma-pdf-receipt.php';
require_once plugin_dir_path(__FILE__) . 'includes/variation-labels.php';

register_activation_hook(__FILE__, function () {
    set_transient('tuma-wc-activation-notice', true, 5);
    
    if (!function_exists('is_plugin_active')) {
        include_once(ABSPATH . 'wp-admin/includes/plugin.php');
    }
    
    if (!is_plugin_active('woocommerce/woocommerce.php')) {
        deactivate_plugins(plugin_basename(__FILE__));

        add_action('admin_notices', function () {
            $class   = 'notice notice-error is-dismissible';
            $message = __('Please Install/Activate WooCommerce for Tuma Payments to work.', 'woocommerce');

            printf('<div class="%1$s"><p>%2$s</p></div>', esc_attr($class), esc_html($message));
        });
        return;
    }

    flush_rewrite_rules();
});

add_action('init', function () {
    add_rewrite_rule(
        '^tuma-callback/([0-9a-fA-F-]{36})/?$',
        'index.php?tuma_callback_token=$matches[1]',
        'top'
    );

    if (get_option('tuma_callback_route_version') !== TUMA_WC_VER) {
        flush_rewrite_rules(false);
        update_option('tuma_callback_route_version', TUMA_WC_VER, false);
    }
});

add_filter('query_vars', function ($vars) {
    $vars[] = 'tuma_callback_token';
    return $vars;
});

add_action('template_redirect', function () {
    $token = (string) get_query_var('tuma_callback_token');
    if ($token === '') {
        return;
    }

    if (!function_exists('WC') || !WC()->payment_gateways()) {
        status_header(503);
        exit;
    }

    $gateways = WC()->payment_gateways()->payment_gateways();
    if (!isset($gateways['tuma_payments']) ||
        !is_callable(array($gateways['tuma_payments'], 'handle_dynamic_callback'))) {
        status_header(503);
        exit;
    }

    $gateways['tuma_payments']->handle_dynamic_callback($token);
}, 0);

/**
 * Check transient and show notice only once - delete transient immediately after
 */
add_action('admin_notices', function () {
    if (get_transient('tuma-wc-activation-notice')) {
        $class         = 'updated notice is-dismissible';
        $message       = 'Thank you for installing Tuma Payments for WooCommerce! <strong>You are awesome</strong>!';
        $settings_url  = admin_url('admin.php?page=wc-settings&tab=checkout&section=tuma_payments');
        $settings_text = 'Configure Tuma Payments';
        $btn_class     = 'button button-primary';

        printf(
            '<div class="%1$s"><p>%2$s</p><p><a class="%3$s" href="%4$s">%5$s</a></p></div>',
            esc_attr($class),
            esc_html($message),
            esc_attr($btn_class),
            esc_attr($settings_url),
            esc_html($settings_text)
        );

        delete_transient('tuma-wc-activation-notice');
    }
});

// Declare compatibility with WooCommerce features
add_action('before_woocommerce_init', function() {
    if (class_exists('\Automattic\WooCommerce\Utilities\FeaturesUtil')) {
        \Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility('custom_order_tables', __FILE__, true);
        \Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility('orders_cache', __FILE__, true);
        \Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility('cart_checkout_blocks', __FILE__, true);
    }
});

// Register WooCommerce Blocks support for Tuma Payments
add_action('woocommerce_blocks_loaded', function() {
    if (!class_exists('Automattic\WooCommerce\Blocks\Payments\Integrations\AbstractPaymentMethodType')) {
        return;
    }
    
    // Include the blocks integration class
    require_once plugin_dir_path(__FILE__) . 'includes/class-tuma-blocks-support.php';
    
    add_action(
        'woocommerce_blocks_payment_method_type_registration',
        function(\Automattic\WooCommerce\Blocks\Payments\PaymentMethodRegistry $payment_method_registry) {
            $payment_method_registry->register(new Tuma_Blocks_Support());
        }
    );
});

// Initialize the payment gateway
add_action('plugins_loaded', 'init_tuma_payments_gateway');

function init_tuma_payments_gateway() {
    if (!class_exists('WC_Payment_Gateway')) {
        return;
    }
    
    if (!function_exists('is_plugin_active')) {
        include_once(ABSPATH . 'wp-admin/includes/plugin.php');
    }

    class WC_Tuma_Payments_Gateway extends WC_Payment_Gateway {
        
        // Declare properties explicitly for PHP 8.2+ compatibility
        public $testmode;
        public $api_email;
        public $api_key;
        public $api_base_url;
        public $enable_pos_sync;
        public $enable_product_sync;
        public $enable_website_product_sync;
        public $enable_sms;
        public $sms_token;
        public $sms_sender_id;
        public $admin_number;
        public $sms_templates = array();
        private $callback_order;

        const STATUS_FALLBACK_DELAY = 45;
        const STATUS_QUERY_INTERVAL = 30;
        const STATUS_QUERY_MAX_ATTEMPTS = 20;
        
        public function __construct() {
            $this->id                 = 'tuma_payments';
            $this->icon               = 'https://tuma.co.ke/assets/images/linkpay.png';
            $this->has_fields         = true;
            $this->method_title       = 'Tuma Payments';
            $this->method_description = 'Accept M-Pesa payments through Tuma Payments API';
            $this->supports           = array('products');

            // Load the settings
            $this->init_form_fields();
            $this->init_settings();

            // Define user set variables
            $this->title              = $this->get_option('title');
            $this->description        = $this->get_option('description');
            $this->enabled            = $this->get_option('enabled');
            $this->testmode           = 'yes' === $this->get_option('testmode');
            $this->api_email          = $this->get_option('api_email');
            $this->api_key            = $this->get_option('api_key');
            $this->api_base_url       = 'https://api.tuma.co.ke';

            // POS sync settings
            $this->enable_pos_sync     = 'yes' === $this->get_option('enable_pos_sync');
            $this->enable_product_sync = 'yes' === $this->get_option('enable_product_sync');
            $this->enable_website_product_sync = 'yes' === $this->get_option('enable_website_product_sync', 'yes');

            // SMS (Mobile Sasa) settings
            $this->enable_sms    = 'yes' === $this->get_option('enable_sms');
            $this->sms_token     = $this->get_option('mobilesasa_token');
            $this->sms_sender_id = $this->get_option('mobilesasa_sender_id');
            $this->admin_number  = $this->get_option('admin_number');
            $this->sms_templates = array(
                'customer_success' => $this->get_option('sms_customer_success_template', self::default_sms_template('customer_success')),
                'customer_failure' => $this->get_option('sms_customer_failure_template', self::default_sms_template('customer_failure')),
                'admin_success'    => $this->get_option('sms_admin_success_template', self::default_sms_template('admin_success')),
                'admin_failure'    => $this->get_option('sms_admin_failure_template', self::default_sms_template('admin_failure')),
            );

            // Initialize gateway settings
            add_action('woocommerce_update_options_payment_gateways_' . $this->id, array($this, 'process_admin_options'));
            
            // Add webhook handlers
            add_action('woocommerce_api_tuma_receipt', array($this, 'get_transaction_receipt'));
            add_action('woocommerce_api_tuma_resend', array($this, 'resend_payment_request'));
            add_action('woocommerce_api_tuma_status', array($this, 'get_payment_status'));
            add_action('woocommerce_api_tuma_pdf_receipt', array($this, 'download_pdf_receipt'));
            
            // Hook thankyou page to show payment status
            add_action('woocommerce_thankyou_' . $this->id, array($this, 'thankyou_page'));
            add_action('woocommerce_admin_field_tuma_test_connection', array($this, 'generate_tuma_test_connection_html'));
            add_action('woocommerce_admin_field_tuma_sync_products_button', array($this, 'generate_tuma_sync_products_button_html'));
            add_action('woocommerce_admin_field_tuma_sms_placeholders', array($this, 'generate_tuma_sms_placeholders_html'));
            
            // Enqueue scripts on order received page
            add_action('wp_enqueue_scripts', array($this, 'payment_scripts'));
            add_action('woocommerce_order_details_after_order_table', array($this, 'show_receipt_download'), 20);
        }

        public function init_form_fields() {
            $this->form_fields = array(
                'enabled' => array(
                    'title'   => 'Enable/Disable',
                    'type'    => 'checkbox',
                    'label'   => 'Enable Tuma Payments',
                    'default' => 'no'
                ),
                'title' => array(
                    'title'       => 'Title',
                    'type'        => 'text',
                    'description' => 'This controls the title which the user sees during checkout.',
                    'default'     => 'M-Pesa via Tuma Payments',
                    'desc_tip'    => true,
                ),
                'description' => array(
                    'title'       => 'Description',
                    'type'        => 'textarea',
                    'description' => 'Payment method description that the customer will see on your checkout.',
                    'default'     => 'Pay securely using M-Pesa through Tuma Payments.',
                ),
                'testmode' => array(
                    'title'       => 'Test mode',
                    'label'       => 'Enable Test Mode',
                    'type'        => 'checkbox',
                    'description' => 'Place the payment gateway in test mode using test API credentials.',
                    'default'     => 'yes',
                    'desc_tip'    => true,
                ),
                'api_email' => array(
                    'title'       => 'Shop Email',
                    'type'        => 'email',
                    'description' => 'Enter your Shop Email from the Developer section',
                    'default'     => '',
                    'desc_tip'    => true,
                ),
                'api_key' => array(
                    'title'       => 'Shop API Key',
                    'type'        => 'password',
                    'description' => 'Enter your Shop API Key from the Developer section',
                    'default'     => '',
                    'desc_tip'    => true,
                ),
                'test_connection' => array(
                    'title'       => 'Connection Status',
                    'type'        => 'tuma_test_connection',
                    'description' => 'Test your API credentials to verify connection.',
                ),
                'pos_sync_section' => array(
                    'title'       => 'POS Inventory Sync',
                    'type'        => 'title',
                    'description' => 'Configure integration with Tuma POS inventory system.',
                ),
                'enable_pos_sync' => array(
                    'title'       => 'Enable POS Sync',
                    'type'        => 'checkbox',
                    'label'       => 'Enable POS inventory synchronization',
                    'description' => 'When enabled, orders will be synced with Tuma POS and inventory will be managed through the POS system.',
                    'default'     => 'no',
                    'desc_tip'    => true,
                ),
                'enable_product_sync' => array(
                    'title'       => 'Enable Product Sync',
                    'type'        => 'checkbox',
                    'label'       => 'Automatically sync products from Tuma POS',
                    'description' => 'When enabled, product details and stock are refreshed from the primary Tuma POS catalog on the configured schedule.',
                    'default'     => 'no',
                    'desc_tip'    => true,
                ),
                'product_sync_interval' => array(
                    'title'             => 'Stock Sync Frequency',
                    'type'              => 'number',
                    'description'       => 'How often POS product and stock data is refreshed in WooCommerce. Minimum 15 minutes; maximum 60 minutes.',
                    'default'           => '30',
                    'desc_tip'          => true,
                    'custom_attributes' => array(
                        'min'  => '15',
                        'max'  => '60',
                        'step' => '1',
                    ),
                ),
                'enable_website_product_sync' => array(
                    'title'       => 'Website to POS Sync',
                    'type'        => 'checkbox',
                    'label'       => 'Create new WooCommerce products in Tuma POS automatically',
                    'description' => 'When POS sync is enabled, newly created website products and their variations are sent to Tuma POS immediately.',
                    'default'     => 'yes',
                    'desc_tip'    => true,
                ),
                'sync_products_button' => array(
                    'title'       => 'Manual Product Sync',
                    'type'        => 'tuma_sync_products_button',
                    'description' => 'Choose the sync direction. Importing WooCommerce to POS is useful when the website existed before adopting Tuma POS.',
                ),
                'sms_section' => array(
                    'title'       => 'SMS Notifications (Mobile Sasa)',
                    'type'        => 'title',
                    'description' => 'Send SMS confirmations to customers and the admin when payments succeed or fail.',
                ),
                'enable_sms' => array(
                    'title'       => 'Enable SMS',
                    'type'        => 'checkbox',
                    'label'       => 'Send SMS notifications via Mobile Sasa',
                    'description' => 'When disabled, no SMS is sent and the Mobile Sasa credentials below are not required.',
                    'default'     => 'no',
                ),
                'mobilesasa_token' => array(
                    'title'       => 'Mobile Sasa API Token',
                    'type'        => 'password',
                    'description' => 'Your Mobile Sasa API token (starts with mbs_).',
                    'default'     => '',
                    'desc_tip'    => true,
                    'class'       => 'tuma-sms-field',
                ),
                'mobilesasa_sender_id' => array(
                    'title'       => 'Sender ID',
                    'type'        => 'text',
                    'description' => 'An approved Mobile Sasa sender ID on your account (case-sensitive).',
                    'default'     => 'MOBILESASA',
                    'desc_tip'    => true,
                    'class'       => 'tuma-sms-field',
                ),
                'admin_number' => array(
                    'title'       => 'Admin Phone Number',
                    'type'        => 'text',
                    'description' => 'Admin/support number. Included in the customer SMS and used to notify the admin of successful and failed payments.',
                    'default'     => '',
                    'desc_tip'    => true,
                    'class'       => 'tuma-sms-field',
                ),
                'sms_templates_section' => array(
                    'title'       => 'SMS Message Templates',
                    'type'        => 'title',
                    'description' => 'Write your own message for each notification. Anything in curly braces is replaced with the real order details when the SMS is sent. Clear a template to stop that message being sent.',
                    'class'       => 'tuma-sms-field',
                ),
                'sms_placeholders' => array(
                    'title'       => 'Available Variables',
                    'type'        => 'tuma_sms_placeholders',
                    'description' => 'Click a variable to insert it into the message you are editing.',
                    'class'       => 'tuma-sms-field',
                ),
                'sms_customer_success_template' => array(
                    'title'       => 'Customer - Payment Successful',
                    'type'        => 'textarea',
                    'description' => 'Sent to the customer once the payment is confirmed.',
                    'default'     => self::default_sms_template('customer_success'),
                    'class'       => 'tuma-sms-field tuma-sms-template',
                ),
                'sms_customer_failure_template' => array(
                    'title'       => 'Customer - Payment Failed',
                    'type'        => 'textarea',
                    'description' => 'Sent to the customer when the payment fails or is cancelled.',
                    'default'     => self::default_sms_template('customer_failure'),
                    'class'       => 'tuma-sms-field tuma-sms-template',
                ),
                'sms_admin_success_template' => array(
                    'title'       => 'Admin - Payment Successful',
                    'type'        => 'textarea',
                    'description' => 'Sent to the Admin Phone Number when a payment succeeds.',
                    'default'     => self::default_sms_template('admin_success'),
                    'class'       => 'tuma-sms-field tuma-sms-template',
                ),
                'sms_admin_failure_template' => array(
                    'title'       => 'Admin - Payment Failed',
                    'type'        => 'textarea',
                    'description' => 'Sent to the Admin Phone Number when a payment fails.',
                    'default'     => self::default_sms_template('admin_failure'),
                    'class'       => 'tuma-sms-field tuma-sms-template',
                ),
            );
        }

        /**
         * Placeholders that can be used inside the SMS templates, with a short
         * description and a sample value for the settings screen reference.
         */
        public static function sms_placeholder_help() {
            return array(
                'amount'         => array('Amount paid', '4,600'),
                'currency'       => array('Order currency code', 'KES'),
                'receipt'        => array('M-Pesa transaction/receipt number', 'UJ6HZ8QQLI'),
                'order_number'   => array('WooCommerce order number', '1042'),
                'order_total'    => array('Order total', '4,600'),
                'customer_name'  => array('Customer billing first name', 'Jane'),
                'customer_phone' => array('Customer M-Pesa number', '254712345678'),
                'admin_number'   => array('Admin phone number set above', '0709876543'),
                'failure_reason' => array('Why a payment failed (failure messages only)', 'Request cancelled by user'),
                'site_name'      => array('Your store name', 'My Shop'),
            );
        }

        /**
         * Built-in message templates, used as defaults and as a fallback when a
         * stored template is missing.
         */
        public static function default_sms_template($type) {
            $defaults = array(
                'customer_success' => 'Hi, we have received your order and {currency} {amount} payment via MPESA transaction {receipt}. Thank you call {admin_number}.',
                'customer_failure' => 'Hi, your {currency} {amount} payment has failed due to {failure_reason}. Try again.',
                'admin_success'    => 'Order #{order_number} paid. {currency} {amount} received from {customer_phone} via MPESA transaction {receipt}.',
                'admin_failure'    => 'Order #{order_number} payment failed. Customer {customer_phone}. Amount {currency} {amount}. Reason {failure_reason}.',
            );

            return isset($defaults[$type]) ? $defaults[$type] : '';
        }

        public function payment_fields() {
            if ($this->description) {
                echo wpautop(wp_kses_post($this->description));
            }
            ?>
            <fieldset id="wc-<?php echo esc_attr($this->id); ?>-form" class='wc-payment-form' style='background:transparent;'>
                <div class='form-row form-row-wide'>
                    <label>M-Pesa Phone Number <span class="required">*</span></label>
                    <input id="tuma_phone" name="tuma_phone" type="tel" placeholder="0712345678 or 254712345678" autocomplete="tel">
                    <small>Enter your M-Pesa registered phone number (07xxxxxxxx, 01xxxxxxxx, or 254xxxxxxxxx)</small>
                </div>
                <div class='clear'></div>
            </fieldset>
            <?php
        }

        public function validate_fields() {
            if (empty($_POST['tuma_phone'])) {
                wc_add_notice('M-Pesa phone number is required!', 'error');
                return false;
            }

            $phone = sanitize_text_field($_POST['tuma_phone']);
            
            // Validate and normalize phone number
            $normalized_phone = $this->normalize_phone_number($phone);
            if (!$normalized_phone) {
                wc_add_notice('Please enter a valid M-Pesa phone number (e.g., 0712345678 or 254712345678)', 'error');
                return false;
            }

            return true;
        }

        /**
         * Normalize phone number to 254 format
         * Accepts: 07xxxxxxxx, 01xxxxxxxx, 254xxxxxxxxx, +254xxxxxxxxx
         * Returns: 254xxxxxxxxx or false if invalid
         */
        private function normalize_phone_number($phone) {
            // Remove any spaces, dashes, or other non-numeric characters except +
            $phone = preg_replace('/[^0-9+]/', '', $phone);
            
            // Remove + prefix if present
            $phone = ltrim($phone, '+');
            
            // Handle different formats
            if (preg_match('/^07[0-9]{8}$/', $phone)) {
                // 07xxxxxxxx -> 254xxxxxxxxx (take last 9 digits and prepend 254)
                return '254' . substr($phone, -9);
            } elseif (preg_match('/^01[0-9]{8}$/', $phone)) {
                // 01xxxxxxxx -> 254xxxxxxxxx (take last 9 digits and prepend 254)
                return '254' . substr($phone, -9);
            } elseif (preg_match('/^254[71][0-9]{8}$/', $phone)) {
                // 254xxxxxxxxx -> already in correct format (must start with 7 or 1 after 254)
                return $phone;
            }
            
            // If none of the above patterns match, try to extract last 9 digits and prepend 254
            if (strlen($phone) >= 9) {
                $last_nine = substr($phone, -9);
                // Validate that the last 9 digits start with 7 or 1 (valid Kenyan mobile prefixes)
                // 7 = Safaricom, 1 = Airtel
                if (preg_match('/^[71][0-9]{8}$/', $last_nine)) {
                    return '254' . $last_nine;
                }
            }
            
            return false; // Invalid phone number
        }

        /**
         * Extract the customer phone number from a callback payload.
         * The last 10 digits of the checkout_request_id are the customer number
         * (e.g. ws_CO_28022026175239080729590095 -> 0729590095).
         * Falls back to the phone stored on the order when unusable.
         */
        private function get_callback_phone($data, $order = null) {
            if (!empty($data['checkout_request_id'])) {
                $digits = preg_replace('/[^0-9]/', '', $data['checkout_request_id']);
                if (strlen($digits) >= 10) {
                    $phone = $this->normalize_phone_number(substr($digits, -10));
                    if ($phone) {
                        return $phone;
                    }
                }
            }

            if (!empty($data['phone'])) {
                $phone = $this->normalize_phone_number($data['phone']);
                if ($phone) {
                    return $phone;
                }
            }

            if ($order) {
                return $this->normalize_phone_number($order->get_meta('_tuma_phone'));
            }

            return false;
        }

        /**
         * Format an amount for SMS: 10 -> "10", 10.5 -> "10.50"
         */
        private function format_sms_amount($amount) {
            $amount = (float) $amount;
            return number_format($amount, floor($amount) == $amount ? 0 : 2);
        }

        /**
         * Build the placeholder values shared by all SMS templates.
         */
        private function get_sms_template_vars($order, $data, $extra = array()) {
            $phone   = $this->get_callback_phone($data, $order);
            $receipt = isset($data['mpesa_receipt_number']) ? $data['mpesa_receipt_number'] : $order->get_transaction_id();

            $vars = array(
                'amount'         => $this->format_sms_amount(isset($data['amount']) ? $data['amount'] : $order->get_total()),
                'currency'       => $order->get_currency() ? $order->get_currency() : 'KES',
                'receipt'        => $receipt ? $receipt : 'unavailable',
                'order_number'   => $order->get_order_number(),
                'order_total'    => $this->format_sms_amount($order->get_total()),
                'customer_name'  => $order->get_billing_first_name(),
                'customer_phone' => $phone ? $phone : 'unknown number',
                'admin_number'   => $this->admin_number,
                'failure_reason' => '',
                'site_name'      => get_bloginfo('name'),
            );

            return array_merge($vars, $extra);
        }

        /**
         * Replace {placeholders} in a stored template. Unknown placeholders are
         * left untouched so typos are visible instead of silently dropped.
         */
        private function render_sms_template($type, $vars) {
            $template = isset($this->sms_templates[$type]) ? trim((string) $this->sms_templates[$type]) : '';
            if ('' === $template) {
                return '';
            }

            $replacements = array();
            foreach ($vars as $key => $value) {
                $replacements['{' . $key . '}'] = (string) $value;
            }

            $message = strtr($template, $replacements);

            // Collapse whitespace left behind by empty placeholders.
            return trim(preg_replace('/[ \t]+/', ' ', $message));
        }

        /**
         * Send an SMS through the Mobile Sasa API.
         */
        private function send_sms($phone, $message) {
            if (!$this->enable_sms) {
                return false;
            }

            if (empty($this->sms_token) || empty($this->sms_sender_id)) {
                error_log('Tuma SMS: Mobile Sasa token or sender ID not configured');
                return false;
            }

            if (empty($phone) || empty($message)) {
                return false;
            }

            $response = wp_remote_post('https://api.mobilesasa.com/v1/send/message', array(
                'headers' => array(
                    'Content-Type'  => 'application/json',
                    'Accept'        => 'application/json',
                    'Authorization' => 'Bearer ' . $this->sms_token,
                ),
                'body' => json_encode(array(
                    'senderID' => $this->sms_sender_id,
                    'phone'    => $phone,
                    'message'  => $message,
                )),
                'timeout' => 30
            ));

            if (is_wp_error($response)) {
                error_log('Tuma SMS error to ' . $phone . ': ' . $response->get_error_message());
                return false;
            }

            $body = json_decode(wp_remote_retrieve_body($response), true);
            $sent = isset($body['status']) ? (bool) $body['status'] : (wp_remote_retrieve_response_code($response) === 200);

            if (!$sent) {
                error_log('Tuma SMS failed to ' . $phone . ': ' . wp_remote_retrieve_body($response));
            }

            return $sent;
        }

        /**
         * Notify the customer and the admin about a successful payment.
         */
        private function send_payment_success_sms($order, $data) {
            if (!$this->enable_sms || $order->get_meta('_tuma_sms_sent') === 'success') {
                return;
            }

            $phone = $this->get_callback_phone($data, $order);
            $vars  = $this->get_sms_template_vars($order, $data);

            if ($phone) {
                $this->send_sms($phone, $this->render_sms_template('customer_success', $vars));
            }

            if (!empty($this->admin_number)) {
                $admin_phone = $this->normalize_phone_number($this->admin_number);
                if ($admin_phone) {
                    $this->send_sms($admin_phone, $this->render_sms_template('admin_success', $vars));
                }
            }

            $order->update_meta_data('_tuma_sms_sent', 'success');
            $order->save();
        }

        /**
         * Notify the customer and the admin about a failed/cancelled payment.
         */
        private function send_payment_failure_sms($order, $data, $reason) {
            // Guard against duplicate callbacks for the same failed attempt
            $attempt = 'failed:' . (isset($data['checkout_request_id']) ? $data['checkout_request_id'] : '');
            if (!$this->enable_sms || $order->get_meta('_tuma_sms_sent') === $attempt) {
                return;
            }

            $phone = $this->get_callback_phone($data, $order);
            $vars  = $this->get_sms_template_vars($order, $data, array('failure_reason' => $reason));

            if ($phone) {
                $this->send_sms($phone, $this->render_sms_template('customer_failure', $vars));
            }

            if (!empty($this->admin_number)) {
                $admin_phone = $this->normalize_phone_number($this->admin_number);
                if ($admin_phone) {
                    $this->send_sms($admin_phone, $this->render_sms_template('admin_failure', $vars));
                }
            }

            $order->update_meta_data('_tuma_sms_sent', $attempt);
            $order->save();
        }

        public function process_payment($order_id) {
            $order = wc_get_order($order_id);
            $phone = $this->normalize_phone_number(sanitize_text_field($_POST['tuma_phone']));

            // Get access token from Tuma API
            $token = $this->get_access_token();
            if (!$token) {
                wc_add_notice('Payment processing failed. Please try again.', 'error');
                return array('result' => 'fail');
            }

            // Check if POS sync is enabled - use Tuma Sales API instead
            if ($this->enable_pos_sync) {
                return $this->process_pos_sale_payment($order, $phone, $token);
            }

            // Standard payment flow (no POS sync)
            $callback_url = $this->create_callback_url($order, false);

            // Prepare payment data
            $payment_data = array(
                'amount' => $order->get_total(),
                'phone' => $phone,
                'description' => 'WooCommerce Order #' . $order->get_order_number(),
                'callback_url' => $callback_url
            );

            // Make STK push request
            $response = $this->make_stk_request($token, $payment_data);

            if ($response && isset($response['success']) && $response['success']) {
                // Store payment details in order meta (phone is already normalized)
                $order->update_meta_data('_tuma_payment_id', $response['data']['payment_id']);
                $order->update_meta_data('_tuma_merchant_request_id', $response['data']['merchant_request_id']);
                $order->update_meta_data('_tuma_checkout_request_id', $response['data']['checkout_request_id']);
                $order->update_meta_data('_tuma_phone', $phone);
                $this->prepare_status_fallback($order, $token);
                $order->save();

                // Mark as pending payment
                $order->update_status('pending', __('Awaiting M-Pesa payment confirmation.', 'woocommerce'));

                // Reduce stock levels
                wc_reduce_stock_levels($order_id);

                // Remove cart
                WC()->cart->empty_cart();

                return array(
                    'result'   => 'success',
                    'redirect' => $this->get_return_url($order)
                );
            } else {
                $error_message = isset($response['message']) ? $response['message'] : 'Payment initiation failed';
                wc_add_notice($error_message, 'error');
                return array('result' => 'fail');
            }
        }

        private function create_callback_url($order, $pos_sync) {
            $token = wp_generate_uuid4();
            $digest = hash_hmac('sha256', strtolower($token), wp_salt('auth'));
            $order->update_meta_data('_tuma_callback_token_hash', $digest);
            $order->update_meta_data('_tuma_pos_sync', $pos_sync ? 'yes' : 'no');
            $order->save();

            return home_url('/tuma-callback/' . rawurlencode($token));
        }

        private function callback_order_for_token($token) {
            if (!preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/i', $token)) {
                return false;
            }

            $digest = hash_hmac('sha256', strtolower($token), wp_salt('auth'));
            $orders = wc_get_orders(array(
                'meta_key'   => '_tuma_callback_token_hash',
                'meta_value' => $digest,
                'limit'      => 1,
            ));

            return empty($orders) ? false : $orders[0];
        }

        private function callback_matches_order($order, $data) {
            $checks = array(
                'payment_id'          => '_tuma_payment_id',
                'merchant_request_id' => '_tuma_merchant_request_id',
                'checkout_request_id' => '_tuma_checkout_request_id',
                'sale_id'             => '_tuma_sale_id',
            );

            foreach ($checks as $payload_key => $meta_key) {
                $expected = (string) $order->get_meta($meta_key);
                if ($expected !== '' && isset($data[$payload_key]) &&
                    !hash_equals($expected, (string) $data[$payload_key])) {
                    return false;
                }
            }

            return true;
        }

        private function expire_callback_token($order) {
            $order->delete_meta_data('_tuma_callback_token_hash');
        }

        public function handle_dynamic_callback($token) {
            $order = $this->callback_order_for_token($token);
            $payload = file_get_contents('php://input');
            $data = json_decode($payload, true);

            if (!$order || !is_array($data) || !$this->callback_matches_order($order, $data)) {
                status_header($order ? 400 : 404);
                exit;
            }

            $this->callback_order = $order;
            if ($order->get_meta('_tuma_pos_sync') === 'yes' || isset($data['sale_id'])) {
                $this->pos_sale_callback($data, $payload);
            }

            $this->webhook($data, $payload);
        }

        /**
         * Calculate the additional charges (shipping, fees, taxes) that are not
         * part of the product line items. In POS sync mode, the POS recalculates
         * the order total from product prices, so we must pass these extra charges
         * as the shipping_fee to ensure the customer is billed the full WooCommerce
         * order total (including shipping methods/fees like shipping-by-cities).
         */
        private function calculate_pos_shipping_fee($order) {
            // Sum of product line item totals (incl. their tax)
            $products_total = 0;
            foreach ($order->get_items() as $item) {
                $products_total += floatval($item->get_total()) + floatval($item->get_total_tax());
            }

            // Everything else in the order total = shipping + fees + remaining tax - discounts
            $extra = floatval($order->get_total()) - $products_total;

            // Never send a negative shipping fee
            if ($extra < 0) {
                $extra = 0;
            }

            // Round to 2 decimals
            $extra = round($extra, 2);

            error_log(sprintf(
                'Tuma POS shipping calc: order_total=%s, products_total=%s, shipping_total=%s, shipping_tax=%s => shipping_fee=%s',
                $order->get_total(),
                $products_total,
                $order->get_shipping_total(),
                $order->get_shipping_tax(),
                $extra
            ));

            return $extra;
        }

        /**
         * Add the effective discounted unit price expected by the POS Sales API.
         * WooCommerce line totals already include product-sale and coupon discounts;
         * taxes are included here because calculate_pos_shipping_fee() treats product
         * totals as tax-inclusive when separating additional order charges.
         */
        private function add_discounted_price_to_sale_item($sale_item, $item, $product) {
            $quantity = max(1, intval($item->get_quantity()));
            $subtotal = floatval($item->get_subtotal()) + floatval($item->get_subtotal_tax());
            $total = floatval($item->get_total()) + floatval($item->get_total_tax());
            $has_coupon_discount = $total < ($subtotal - 0.00001);
            $has_sale_price = method_exists($product, 'is_on_sale') && $product->is_on_sale();

            if ($has_coupon_discount || $has_sale_price) {
                $precision = max(6, function_exists('wc_get_price_decimals') ? wc_get_price_decimals() + 4 : 6);
                $sale_item['price'] = round($total / $quantity, $precision);

                error_log(sprintf(
                    'Tuma POS discounted unit price: product_id=%s, quantity=%d, price=%s, source=%s',
                    $sale_item['product_id'],
                    $quantity,
                    $sale_item['price'],
                    $has_coupon_discount ? 'coupon' : 'sale'
                ));
            }

            return $sale_item;
        }

        /**
         * Process payment through Tuma POS Sales API
         * This syncs the order with POS inventory
         */
        private function process_pos_sale_payment($order, $phone, $token) {
            $order_id = $order->get_id();
            
            // Build items array with Tuma product IDs (supporting variations)
            $items = array();
            $missing_products = array();
            
            foreach ($order->get_items() as $item) {
                $product = $item->get_product();
                if (!$product) continue;
                
                $tuma_product_id = null;
                $tuma_variant_id = null;
                
                // Check if this is a variation
                if ($product->is_type('variation')) {
                    // Get the parent product's Tuma ID
                    $parent_id = $product->get_parent_id();
                    $parent_product = wc_get_product($parent_id);
                    
                    if ($parent_product) {
                        $tuma_product_id = $parent_product->get_meta('_tuma_product_id');
                        
                        // Fallback: try to find parent by SKU
                        if (empty($tuma_product_id)) {
                            $parent_sku = $parent_product->get_sku();
                            if (!empty($parent_sku)) {
                                $tuma_product_id = $this->get_tuma_product_id_by_sku($token, $parent_sku);
                                if ($tuma_product_id) {
                                    $parent_product->update_meta_data('_tuma_product_id', $tuma_product_id);
                                    $parent_product->save();
                                }
                            }
                        }
                    }
                    
                    // Get the variant's Tuma ID
                    $tuma_variant_id = $product->get_meta('_tuma_variant_id');
                    
                    // Fallback: try to find variant by SKU
                    if (empty($tuma_variant_id) && !empty($tuma_product_id)) {
                        $variant_sku = $product->get_sku();
                        if (!empty($variant_sku)) {
                            $tuma_variant_id = $this->get_tuma_variant_id_by_sku($token, $tuma_product_id, $variant_sku);
                            if ($tuma_variant_id) {
                                $product->update_meta_data('_tuma_variant_id', $tuma_variant_id);
                                $product->save();
                            }
                        }
                    }
                } else {
                    // Simple product
                    $tuma_product_id = $product->get_meta('_tuma_product_id');
                    
                    // Fallback: try to find by SKU
                    if (empty($tuma_product_id)) {
                        $sku = $product->get_sku();
                        if (!empty($sku)) {
                            $tuma_product_id = $this->get_tuma_product_id_by_sku($token, $sku);
                            if ($tuma_product_id) {
                                $product->update_meta_data('_tuma_product_id', $tuma_product_id);
                                $product->save();
                            }
                        }
                    }
                }
                
                if (empty($tuma_product_id)) {
                    $missing_products[] = $product->get_name();
                    continue;
                }
                
                $sale_item = array(
                    'product_id' => $tuma_product_id,
                    'quantity'   => $item->get_quantity(),
                );
                
                // Add variant ID if this is a variation
                if (!empty($tuma_variant_id)) {
                    $sale_item['product_variant_id'] = $tuma_variant_id;
                }

                $sale_item = $this->add_discounted_price_to_sale_item($sale_item, $item, $product);
                
                $items[] = $sale_item;
            }
            
            // If no valid items, fall back to standard payment
            if (empty($items)) {
                error_log('Tuma POS: No products with Tuma IDs found. Products missing: ' . implode(', ', $missing_products));
                wc_add_notice('Some products are not synced with POS. Please contact support or try again.', 'error');
                return array('result' => 'fail');
            }
            
            // Calculate shipping fee from WooCommerce order (shipping + fees + tax)
            $shipping_total = $this->calculate_pos_shipping_fee($order);
            
            // Prepare sale payload
            $sale_payload = array(
                'items'          => $items,
                'customer_name'  => $order->get_billing_first_name() . ' ' . $order->get_billing_last_name(),
                'customer_email' => $order->get_billing_email(),
                'customer_phone' => $phone,
                'payment_method' => 'mpesa',
                'callback_url'   => $this->create_callback_url($order, true),
                'shipping_fee'   => $shipping_total,
            );
            
            // Make sale request to Tuma POS
            $response = wp_remote_post($this->api_base_url . '/sales', array(
                'headers' => array(
                    'Content-Type'  => 'application/json',
                    'Authorization' => 'Bearer ' . $token,
                ),
                'body'    => json_encode($sale_payload),
                'timeout' => 30,
            ));
            
            if (is_wp_error($response)) {
                error_log('Tuma POS Sale error: ' . $response->get_error_message());
                wc_add_notice('Payment processing failed. Please try again.', 'error');
                return array('result' => 'fail');
            }
            
            $body = json_decode(wp_remote_retrieve_body($response), true);
            $status_code = wp_remote_retrieve_response_code($response);
            
            error_log('Tuma POS Sale response: ' . wp_remote_retrieve_body($response));
            
            if ($status_code === 200 || $status_code === 201) {
                // Cash responses use data.sale; M-Pesa responses return fields directly in data.
                $sale_data = isset($body['data']['sale']) ? $body['data']['sale'] : $body['data'];
                $sale_id = isset($sale_data['sale_id']) ? $sale_data['sale_id'] : ($sale_data['id'] ?? '');
                
                // Store sale details in order meta
                if (!empty($sale_id)) {
                    $order->update_meta_data('_tuma_sale_id', $sale_id);
                }
                if (!empty($sale_data['merchant_request_id'])) {
                    $order->update_meta_data('_tuma_merchant_request_id', $sale_data['merchant_request_id']);
                }
                if (!empty($sale_data['checkout_request_id'])) {
                    $order->update_meta_data('_tuma_checkout_request_id', $sale_data['checkout_request_id']);
                }
                $order->update_meta_data('_tuma_phone', $phone);
                $order->update_meta_data('_tuma_pos_sync', 'yes');
                $this->prepare_status_fallback($order, $token);
                $order->save();
                
                error_log('Tuma POS Sale: Saved sale_id ' . ($sale_id ?: 'none') . ' to order ' . $order->get_id());
                
                // Mark as pending payment
                $order->update_status('pending', __('Awaiting M-Pesa payment confirmation (POS Sync).', 'woocommerce'));
                
                // Note: Stock will be managed by POS, so we don't reduce WC stock here
                // unless product sync is also enabled
                
                // Remove cart
                WC()->cart->empty_cart();
                
                return array(
                    'result'   => 'success',
                    'redirect' => $this->get_return_url($order),
                );
            } else {
                $error_message = isset($body['message']) ? $body['message'] : 'POS sale creation failed';
                error_log('Tuma POS Sale failed: ' . $error_message);
                wc_add_notice($error_message, 'error');
                return array('result' => 'fail');
            }
        }

        /**
         * Get Tuma product ID by SKU
         */
        private function get_tuma_product_id_by_sku($token, $sku) {
            // Search for product by SKU in Tuma API
            $response = wp_remote_get(
                add_query_arg(array('search' => $sku), $this->api_base_url . '/products'),
                array(
                    'headers' => array(
                        'Authorization' => 'Bearer ' . $token,
                    ),
                    'timeout' => 30,
                )
            );
            
            if (is_wp_error($response)) {
                return false;
            }
            
            $body = json_decode(wp_remote_retrieve_body($response), true);
            
            if (!empty($body['data']['products'])) {
                foreach ($body['data']['products'] as $product) {
                    if ($product['sku'] === $sku) {
                        return $product['id'];
                    }
                }
            }
            
            return false;
        }
        
        /**
         * Get Tuma variant ID by SKU
         */
        private function get_tuma_variant_id_by_sku($token, $product_id, $variant_sku) {
            // Get product details which includes variants
            $response = wp_remote_get(
                $this->api_base_url . '/products/' . $product_id,
                array(
                    'headers' => array(
                        'Authorization' => 'Bearer ' . $token,
                    ),
                    'timeout' => 30,
                )
            );
            
            if (is_wp_error($response)) {
                return false;
            }
            
            $body = json_decode(wp_remote_retrieve_body($response), true);
            
            if (!empty($body['data']['product']['variants'])) {
                foreach ($body['data']['product']['variants'] as $variant) {
                    if ($variant['sku'] === $variant_sku) {
                        return $variant['id'];
                    }
                }
            }
            
            return false;
        }

        /**
         * Handle POS sale callback from Tuma
         */
        public function pos_sale_callback($data = null, $payload = null) {
            $payload = $payload === null ? file_get_contents('php://input') : $payload;
            $data = $data === null ? json_decode($payload, true) : $data;
            
            error_log('Tuma POS callback received: ' . $payload);
            
            if (!$data || empty($data['sale_id'])) {
                error_log('Tuma POS callback: Invalid payload - missing sale_id');
                http_response_code(400);
                exit(json_encode(array('success' => false, 'message' => 'Invalid payload')));
            }
            
            error_log('Tuma POS callback: Looking for order with sale_id: ' . $data['sale_id']);
            
            // Find order by sale_id using meta_query for HPOS compatibility
            $orders = $this->callback_order ? array($this->callback_order) : wc_get_orders(array(
                'meta_query' => array(
                    array(
                        'key'   => '_tuma_sale_id',
                        'value' => $data['sale_id'],
                    ),
                ),
                'limit' => 1,
            ));
            
            error_log('Tuma POS callback: Found ' . count($orders) . ' orders by sale_id');
            
            // Fallback to merchant_request_id
            if (empty($orders) && !empty($data['merchant_request_id'])) {
                error_log('Tuma POS callback: Trying merchant_request_id: ' . $data['merchant_request_id']);
                $orders = wc_get_orders(array(
                    'meta_query' => array(
                        array(
                            'key'   => '_tuma_merchant_request_id',
                            'value' => $data['merchant_request_id'],
                        ),
                    ),
                    'limit' => 1,
                ));
                error_log('Tuma POS callback: Found ' . count($orders) . ' orders by merchant_request_id');
            }
            
            if (empty($orders)) {
                error_log('Tuma POS callback: Order not found for sale_id: ' . $data['sale_id']);
                http_response_code(404);
                exit(json_encode(array('success' => false, 'message' => 'Order not found')));
            }
            
            $order = $orders[0];
            
            // Prevent processing if already completed
            if (in_array($order->get_status(), array('completed', 'processing'))) {
                http_response_code(200);
                exit(json_encode(array('success' => true, 'message' => 'Already processed')));
            }
            
            // Extract callback data
            $result_code = isset($data['result_code']) ? intval($data['result_code']) : -1;
            $result_desc = isset($data['result_desc']) ? $data['result_desc'] : '';
            $sale_id = isset($data['sale_id']) ? $data['sale_id'] : '';
            $checkout_request_id = isset($data['checkout_request_id']) ? $data['checkout_request_id'] : '';
            $amount = isset($data['amount']) ? floatval($data['amount']) : 0;
            $timestamp = isset($data['timestamp']) ? $data['timestamp'] : '';
            
            // result_code 0 = success, any other code = failure
            $is_success = ($result_code === 0);
            
            if ($is_success) {
                // Payment successful - capture M-Pesa receipt number
                $receipt = isset($data['mpesa_receipt_number']) ? $data['mpesa_receipt_number'] : '';
                $phone = $order->get_meta('_tuma_phone');
                $old_status = $order->get_status();

                // The POS sale callback means POS has already deducted stock.
                // Persist this before changing status because WooCommerce status
                // hooks may immediately queue external-channel stock sync.
                $order->update_meta_data('_tuma_pos_stock_managed', 'yes');
                $order->save_meta_data();

                $order->set_transaction_id($receipt);
                $order->payment_complete($receipt);
                $order->update_status('completed', 'Payment completed via M-Pesa (POS Sync)');
                
                // Add comprehensive order note
                $note = sprintf(
                    'Full MPesa Payment Received (POS Sync) From %s. Receipt Number: %s. Sale ID: %s. Amount: KES %s. Order status changed from %s to Completed.',
                    $phone,
                    $receipt,
                    $sale_id,
                    number_format($amount, 2),
                    ucfirst(str_replace('-', ' ', $old_status))
                );
                $order->add_order_note($note);
                
                // Store all callback data as order meta
                $order->update_meta_data('_tuma_mpesa_receipt', $receipt);
                $order->update_meta_data('_tuma_checkout_request_id', $checkout_request_id);
                $order->update_meta_data('_tuma_sale_id', $sale_id);
                $order->update_meta_data('_tuma_result_code', $result_code);
                $order->update_meta_data('_tuma_result_desc', $result_desc);
                $order->update_meta_data('_tuma_callback_amount', $amount);
                $order->update_meta_data('_tuma_callback_timestamp', $timestamp);
                $this->expire_callback_token($order);
                $order->save();

                $this->send_payment_success_sms($order, $data);
                
            } else {
                // Payment failed or cancelled - capture failure details
                $failure_reason = isset($data['failure_reason']) ? $data['failure_reason'] : '';
                $status = isset($data['status']) ? $data['status'] : 'failed';
                
                // Determine the appropriate WC status based on Tuma status
                $wc_status = ($status === 'cancelled') ? 'cancelled' : 'failed';
                $status_label = ($status === 'cancelled') ? 'cancelled' : 'failed';
                
                // Use failure_reason if available, otherwise use result_desc
                $reason_text = !empty($failure_reason) ? $failure_reason : (!empty($result_desc) ? $result_desc : 'Payment failed');
                
                $order->set_transaction_id('fail');
                $order->update_status($wc_status, 'M-Pesa payment ' . $status_label . ' (POS Sync): ' . $reason_text);
                $order->add_order_note(sprintf(
                    'POS Sale payment %s. Sale ID: %s. Result Code: %d. Reason: %s. Result Desc: %s',
                    $status_label,
                    $sale_id,
                    $result_code,
                    $failure_reason,
                    $result_desc
                ));
                
                // Store failure details as order meta
                $order->update_meta_data('_tuma_checkout_request_id', $checkout_request_id);
                $order->update_meta_data('_tuma_sale_id', $sale_id);
                $order->update_meta_data('_tuma_result_code', $result_code);
                $order->update_meta_data('_tuma_result_desc', $result_desc);
                $order->update_meta_data('_tuma_failure_reason', $failure_reason);
                $order->update_meta_data('_tuma_callback_amount', $amount);
                $order->update_meta_data('_tuma_callback_timestamp', $timestamp);
                $order->update_meta_data('_tuma_payment_status', $status);
                $this->expire_callback_token($order);
                $order->save();

                $this->send_payment_failure_sms($order, $data, $reason_text);
            }
            
            http_response_code(200);
            exit(json_encode(array('success' => true)));
        }
        
        // Override thankyou page to show payment status - like original M-Pesa plugin
        public function thankyou_page($order_id) {
            $order = wc_get_order($order_id);
            
            if (!$order || $order->get_payment_method() !== 'tuma_payments') {
                return;
            }

            $phone = $order->get_meta('_tuma_phone');
            $total = $order->get_total();
            
            // Only show payment status interface if order is pending
            if ($order->get_status() === 'pending') {
                echo '<div class="woocommerce-order" style="margin-top: 20px;">';
                echo '<h2>Complete Your M-Pesa Payment</h2>';
                
                // Payment instructions
                echo '<div style="background: #f8f9fa; border: 1px solid #dee2e6; border-radius: 5px; padding: 15px; margin: 20px 0;">';
                echo '<h3 style="margin-top: 0; color: #28a745;">Payment Instructions</h3>';
                echo '<ol style="margin: 10px 0; padding-left: 20px;">';
                echo '<li><strong>Check your phone:</strong> An M-Pesa STK push has been sent to <strong>' . esc_html($phone) . '</strong></li>';
                echo '<li><strong>Confirm the amount:</strong> KSh ' . number_format($total, 2) . '</li>';
                echo '<li><strong>Enter your M-Pesa PIN</strong> to authorize the payment</li>';
                echo '<li><strong>Wait for confirmation</strong> - Do not close this page</li>';
                echo '</ol>';
                echo '</div>';
                
                echo '<div id="tuma_receipt" style="padding: 15px; background: #fff3cd; border: 1px solid #ffeaa7; border-radius: 5px; margin: 20px 0;">Confirming receipt, please wait <span>.</span><span>.</span><span>.</span><span>.</span><span>.</span><span>.</span></div>';
                
                echo '<table id="renitiate-tuma-table" style="margin-top: 20px;">';
                echo '<tr>';
                echo '<td><button type="button" id="renitiate-tuma-button" class="button alt" style="background: #0073aa; color: white; padding: 10px 20px; border: none; border-radius: 3px; cursor: pointer;">Resend STK Push</button></td>';
                echo '</tr>';
                echo '</table>';
                
                // Hidden fields for JavaScript
                echo '<input type="hidden" id="current_order" value="' . esc_attr($order_id) . '" />';
                echo '<input type="hidden" id="current_order_key" value="' . esc_attr($order->get_order_key()) . '" />';
                echo '<input type="hidden" id="return_url" value="' . esc_url($order->get_checkout_order_received_url()) . '" />';
                echo '<input type="hidden" id="payment_method" value="tuma_payments" />';
                
                echo '</div>';
            }
        }

        private function get_access_token() {
            $auth_data = array(
                'email' => $this->api_email,
                'api_key' => $this->api_key
            );

            $response = wp_remote_post($this->api_base_url . '/auth/token', array(
                'headers' => array(
                    'Content-Type' => 'application/json',
                ),
                'body' => json_encode($auth_data),
                'timeout' => 30
            ));

            if (is_wp_error($response)) {
                error_log('Tuma API auth error: ' . $response->get_error_message());
                return false;
            }

            $body = json_decode(wp_remote_retrieve_body($response), true);
            
            if (isset($body['success']) && $body['success'] && isset($body['data']['token'])) {
                return $body['data']['token'];
            }

            error_log('Tuma API auth failed: ' . wp_remote_retrieve_body($response));
            return false;
        }

        private function make_stk_request($token, $payment_data) {
            $response = wp_remote_post($this->api_base_url . '/payment/stk-push', array(
                'headers' => array(
                    'Content-Type' => 'application/json',
                    'Authorization' => 'Bearer ' . $token,
                ),
                'body' => json_encode($payment_data),
                'timeout' => 30
            ));

            if (is_wp_error($response)) {
                error_log('Tuma STK Push error: ' . $response->get_error_message());
                return false;
            }

            return json_decode(wp_remote_retrieve_body($response), true);
        }

        /**
         * Keep the exact JWT used for the STK request out of the browser while it
         * is needed for delayed status reconciliation.
         */
        private function prepare_status_fallback($order, $token) {
            if (function_exists('as_unschedule_all_actions')) {
                as_unschedule_all_actions('tuma_reconcile_payment_status', array($order->get_id()), 'tuma-payments');
            } else {
                wp_clear_scheduled_hook('tuma_reconcile_payment_status', array($order->get_id()));
            }
            set_transient('tuma_status_token_' . $order->get_id(), $token, HOUR_IN_SECONDS);
            $order->update_meta_data('_tuma_stk_started_at', time());
            $order->delete_meta_data('_tuma_last_status_query_at');
            $order->delete_meta_data('_tuma_confirmation_source');
            $order->delete_meta_data('_tuma_failure_reason');
            $order->delete_meta_data('_tuma_result_code');
            $order->delete_meta_data('_tuma_result_desc');
            $order->update_meta_data('_tuma_status_query_attempts', 0);
            $order->set_transaction_id('');
            if (in_array($order->get_status(), array('failed', 'cancelled'), true)) {
                $order->set_status('pending');
            }
            $this->schedule_status_reconciliation($order->get_id(), self::STATUS_FALLBACK_DELAY);
        }

        private function schedule_status_reconciliation($order_id, $delay) {
            $timestamp = time() + max(1, (int) $delay);
            if (function_exists('as_schedule_single_action')) {
                as_schedule_single_action($timestamp, 'tuma_reconcile_payment_status', array($order_id), 'tuma-payments');
            } elseif (!wp_next_scheduled('tuma_reconcile_payment_status', array($order_id))) {
                wp_schedule_single_event($timestamp, 'tuma_reconcile_payment_status', array($order_id));
            }
        }

        private function status_failure_details($result_code, $result_desc = '') {
            $failures = array(
                1    => array('failed', 'Insufficient balance in M-Pesa account'),
                1032 => array('cancelled', 'Transaction cancelled by user'),
                2001 => array('failed', 'Invalid M-Pesa PIN entered'),
                1037 => array('failed', 'MPESA number unreachable. Restart phone'),
                17   => array('failed', 'Bank unable to process payment. Retry after 20-30 seconds'),
            );

            if (isset($failures[$result_code])) {
                return $failures[$result_code];
            }

            return array('failed', $result_desc !== '' ? $result_desc : 'Payment failed');
        }

        private function complete_from_status_query($order, $data) {
            if ($order->is_paid()) {
                return;
            }

            $receipt = isset($data['mpesa_receipt_number']) ? trim((string) $data['mpesa_receipt_number']) : '';
            $old_status = $order->get_status();

            if ($order->get_meta('_tuma_pos_sync') === 'yes') {
                $order->update_meta_data('_tuma_pos_stock_managed', 'yes');
                $order->save_meta_data();
            }

            if ($receipt !== '' && strtoupper($receipt) !== 'N/A') {
                $order->set_transaction_id($receipt);
                $order->update_meta_data('_tuma_mpesa_receipt', $receipt);
                $order->payment_complete($receipt);
                $receipt_note = ' Receipt Number: ' . $receipt . '.';
            } else {
                // A status query confirms the payment but does not return the
                // receipt from the original M-Pesa callback.
                $order->payment_complete();
                $receipt_note = ' M-Pesa receipt number was not returned by the status query.';
            }

            $order->update_status('completed', 'Payment completed via M-Pesa status query');
            $order->update_meta_data('_tuma_confirmation_source', 'status_query');
            $order->update_meta_data('_tuma_result_code', 0);
            $order->update_meta_data('_tuma_result_desc', isset($data['result_desc']) ? $data['result_desc'] : 'Payment confirmed');
            $this->expire_callback_token($order);
            $order->add_order_note(sprintf(
                'Full MPesa Payment confirmed by manual status query.%s Order status changed from %s to Completed.',
                $receipt_note,
                ucfirst(str_replace('-', ' ', $old_status))
            ));
            $order->save();

            $notification_data = array(
                'phone' => $order->get_meta('_tuma_phone'),
                'amount' => $order->get_total(),
                'checkout_request_id' => $order->get_meta('_tuma_checkout_request_id'),
            );
            if ($receipt !== '' && strtoupper($receipt) !== 'N/A') {
                $notification_data['mpesa_receipt_number'] = $receipt;
            }
            $this->send_payment_success_sms($order, $notification_data);
            delete_transient('tuma_status_token_' . $order->get_id());
        }

        private function fail_from_status_query($order, $status, $reason, $result_code, $result_desc) {
            if ($order->is_paid()) {
                return;
            }

            $wc_status = $status === 'cancelled' ? 'cancelled' : 'failed';
            $order->set_transaction_id('fail');
            $order->update_status($wc_status, 'M-Pesa payment ' . $wc_status . ': ' . $reason);
            $order->update_meta_data('_tuma_confirmation_source', 'status_query');
            $order->update_meta_data('_tuma_result_code', $result_code);
            $order->update_meta_data('_tuma_result_desc', $result_desc);
            $order->update_meta_data('_tuma_failure_reason', $reason);
            $this->expire_callback_token($order);
            $order->add_order_note(sprintf(
                'M-Pesa status query returned Result Code %s. Reason: %s',
                $result_code,
                $reason
            ));
            $order->save();

            $this->send_payment_failure_sms($order, array(
                'phone' => $order->get_meta('_tuma_phone'),
                'amount' => $order->get_total(),
                'checkout_request_id' => $order->get_meta('_tuma_checkout_request_id'),
            ), $reason);
            delete_transient('tuma_status_token_' . $order->get_id());
        }

        public function webhook($data = null, $payload = null) {
            $payload = $payload === null ? file_get_contents('php://input') : $payload;
            $data = $data === null ? json_decode($payload, true) : $data;

            if (!$data) {
                http_response_code(400);
                exit('Invalid payload');
            }

            // Log webhook data for debugging
            error_log('Tuma webhook received: ' . $payload);

            // Process the callback using payment_id or merchant_request_id
            $order = $this->callback_order;
            $order_id = null;

            if (isset($data['payment_id'])) {
                $orders = wc_get_orders(array(
                    'meta_key' => '_tuma_payment_id',
                    'meta_value' => $data['payment_id'],
                    'limit' => 1
                ));
                if (!empty($orders)) {
                    $order = $orders[0];
                }
            }
            
            // Fallback to merchant_request_id if payment_id not found
            if (!$order && isset($data['merchant_request_id'])) {
                $orders = wc_get_orders(array(
                    'meta_key' => '_tuma_merchant_request_id',
                    'meta_value' => $data['merchant_request_id'],
                    'limit' => 1
                ));
                if (!empty($orders)) {
                    $order = $orders[0];
                }
            }

            if ($order) {
                // Prevent processing if already completed
                if ($order->get_status() === 'completed') {
                    http_response_code(200);
                    echo 'OK';
                    exit;
                }
                
                $status = isset($data['status']) ? $data['status'] : 'unknown';
                
                switch ($status) {
                    case 'completed':
                        $receipt = isset($data['mpesa_receipt_number']) ? $data['mpesa_receipt_number'] : 'N/A';
                        $phone = isset($data['phone']) ? $data['phone'] : $order->get_meta('_tuma_phone');
                        $old_status = $order->get_status();
                        
                        $order->set_transaction_id($receipt);
                        $order->update_status('completed', 'Payment completed via M-Pesa');
                        $order->payment_complete($receipt);
                        $this->expire_callback_token($order);
                        
                        // Add comprehensive order note like original M-Pesa plugin
                        $note = sprintf(
                            'Full MPesa Payment Received From %s. Receipt Number %s Order status changed from %s to Completed.',
                            $phone,
                            $receipt,
                            ucfirst(str_replace('-', ' ', $old_status))
                        );
                        $order->add_order_note($note);
                        $order->save();

                        $this->send_payment_success_sms($order, $data);
                        break;
                        
                    case 'failed':
                        $reason = isset($data['failure_reason']) ? $data['failure_reason'] : 
                                  (isset($data['result_desc']) ? $data['result_desc'] : 'Payment failed');
                        $order->set_transaction_id('fail');
                        $order->update_status('failed', 'M-Pesa payment failed: ' . $reason);
                        $this->expire_callback_token($order);
                        $order->add_order_note('Payment failed: ' . $reason);
                        $order->save();

                        $this->send_payment_failure_sms($order, $data, $reason);
                        break;
                        
                    case 'cancelled':
                        $order->set_transaction_id('fail');
                        $order->update_status('cancelled', 'M-Pesa payment was cancelled by customer');
                        $this->expire_callback_token($order);
                        $order->add_order_note('Payment cancelled by customer');
                        $order->save();

                        $this->send_payment_failure_sms($order, $data, 'the payment was cancelled');
                        break;
                        
                    case 'pending':
                        $order->add_order_note('M-Pesa payment is still pending');
                        break;
                        
                    default:
                        error_log('Unknown payment status: ' . $status);
                        break;
                }
            } else {
                error_log('Order not found for webhook data: ' . $payload);
            }

            // Respond with success as per API documentation
            http_response_code(200);
            echo json_encode(array('success' => true, 'message' => 'Callback received'));
            exit;
        }

        public function get_payment_status() {
            $order_id = isset($_GET['order']) ? absint($_GET['order']) : 0;
            $order_key = isset($_GET['key']) ? wc_clean(wp_unslash($_GET['key'])) : '';
            $order = wc_get_order($order_id);

            if (!$order || $order->get_payment_method() !== $this->id || $order_key === '' ||
                !hash_equals((string) $order->get_order_key(), (string) $order_key)) {
                wp_send_json_error(array('message' => 'Order not found'), 404);
            }

            wp_send_json_success($this->reconcile_payment_status($order));
        }

        public function reconcile_scheduled_payment($order_id) {
            $order = wc_get_order(absint($order_id));
            if (!$order || $order->get_payment_method() !== $this->id) {
                return;
            }

            $result = $this->reconcile_payment_status($order);
            if (isset($result['status']) && $result['status'] === 'pending' &&
                (int) $order->get_meta('_tuma_status_query_attempts') < self::STATUS_QUERY_MAX_ATTEMPTS) {
                $delay = isset($result['retry_after']) ? $result['retry_after'] : self::STATUS_QUERY_INTERVAL;
                $this->schedule_status_reconciliation($order->get_id(), $delay);
            }
        }

        private function send_status_query($order, $token) {
            $headers = array(
                'Authorization' => 'Bearer ' . $token,
                'Content-Type'  => 'application/json',
            );
            $sale_id = (string) $order->get_meta('_tuma_sale_id');

            if ($order->get_meta('_tuma_pos_sync') === 'yes' && $sale_id !== '') {
                return wp_remote_get($this->api_base_url . '/sales/' . rawurlencode($sale_id), array(
                    'headers' => $headers,
                    'timeout' => 30,
                ));
            }

            return wp_remote_post($this->api_base_url . '/payment/status', array(
                'headers' => $headers,
                'body' => wp_json_encode(array(
                    'checkout_request_id' => (string) $order->get_meta('_tuma_checkout_request_id'),
                )),
                'timeout' => 30,
            ));
        }

        private function reconcile_payment_status($order) {
            $order_id = $order->get_id();

            if ($order->is_paid()) {
                delete_transient('tuma_status_token_' . $order_id);
                return array('status' => 'completed');
            }

            if (in_array($order->get_status(), array('failed', 'cancelled'), true)) {
                delete_transient('tuma_status_token_' . $order_id);
                return array(
                    'status' => $order->get_status(),
                    'message' => $order->get_meta('_tuma_failure_reason'),
                );
            }

            $started_at = (int) $order->get_meta('_tuma_stk_started_at');
            $wait = self::STATUS_FALLBACK_DELAY - (time() - $started_at);
            if ($started_at > 0 && $wait > 0) {
                return array('status' => 'pending', 'retry_after' => $wait);
            }

            $last_query = (int) $order->get_meta('_tuma_last_status_query_at');
            if ($last_query > 0 && (time() - $last_query) < self::STATUS_QUERY_INTERVAL) {
                return array(
                    'status' => 'pending',
                    'retry_after' => self::STATUS_QUERY_INTERVAL - (time() - $last_query),
                );
            }

            $checkout_request_id = (string) $order->get_meta('_tuma_checkout_request_id');
            $token = get_transient('tuma_status_token_' . $order_id);
            if ($checkout_request_id === '') {
                error_log('Tuma status fallback unavailable for order ' . $order_id . ': missing checkout ID');
                return array('status' => 'pending');
            }

            $attempts = (int) $order->get_meta('_tuma_status_query_attempts');
            if ($attempts >= self::STATUS_QUERY_MAX_ATTEMPTS) {
                return array('status' => 'pending', 'retry_after' => 300);
            }

            $order->update_meta_data('_tuma_last_status_query_at', time());
            $order->update_meta_data('_tuma_status_query_attempts', $attempts + 1);
            $order->save();

            if (!$token) {
                $token = $this->get_access_token();
                if (!$token) {
                    error_log('Tuma status fallback could not authenticate for order ' . $order_id);
                    return array('status' => 'pending');
                }
                set_transient('tuma_status_token_' . $order_id, $token, HOUR_IN_SECONDS);
            }

            $response = $this->send_status_query($order, $token);

            if (is_wp_error($response)) {
                error_log('Tuma status query error for order ' . $order_id . ': ' . $response->get_error_message());
                return array('status' => 'pending');
            }

            $http_status = wp_remote_retrieve_response_code($response);
            if ($http_status === 401) {
                delete_transient('tuma_status_token_' . $order_id);
                $token = $this->get_access_token();
                if ($token) {
                    set_transient('tuma_status_token_' . $order_id, $token, HOUR_IN_SECONDS);
                    $response = $this->send_status_query($order, $token);
                    if (!is_wp_error($response)) {
                        $http_status = wp_remote_retrieve_response_code($response);
                    }
                }
            }

            if (is_wp_error($response)) {
                error_log('Tuma status query retry error for order ' . $order_id . ': ' . $response->get_error_message());
                return array('status' => 'pending');
            }

            $body = json_decode(wp_remote_retrieve_body($response), true);
            if ($http_status < 200 || $http_status >= 300 || !is_array($body)) {
                error_log('Tuma status query returned HTTP ' . $http_status . ' for order ' . $order_id);
                return array('status' => 'pending');
            }

            if ($order->get_meta('_tuma_pos_sync') === 'yes' &&
                isset($body['data']['sale']) && is_array($body['data']['sale'])) {
                $sale = $body['data']['sale'];
                $status = strtolower((string) ($sale['payment_status'] ?? $sale['status'] ?? 'pending'));
                if ($status === 'completed') {
                    $this->complete_from_status_query(wc_get_order($order_id), $sale);
                } elseif (in_array($status, array('failed', 'cancelled'), true)) {
                    $reason = (string) ($sale['payment_failure_reason'] ?? 'Payment failed');
                    $this->fail_from_status_query(wc_get_order($order_id), $status, $reason, '', $reason);
                }
                return array('status' => $status, 'message' => isset($reason) ? $reason : '');
            }

            // Current Spring API response: { success, transaction: { status } }.
            if (isset($body['transaction']) && is_array($body['transaction'])) {
                $transaction = $body['transaction'];
                $status = isset($transaction['status']) ? strtolower((string) $transaction['status']) : 'pending';
                if ($status === 'completed') {
                    $order = wc_get_order($order_id);
                    $transaction['result_desc'] = 'Payment confirmed by Tuma payment status';
                    $this->complete_from_status_query($order, $transaction);
                } elseif (in_array($status, array('failed', 'cancelled'), true)) {
                    $order = wc_get_order($order_id);
                    $reason = !empty($transaction['failure_reason']) ? $transaction['failure_reason'] : 'Payment failed';
                    $this->fail_from_status_query($order, $status, $reason, '', $reason);
                }

                return array('status' => $status, 'message' => isset($reason) ? $reason : '');
            }

            // Direct M-Pesa query response: ResultCode 0 succeeds; every other
            // valid ResultCode is treated as a final failure, as documented.
            $response_code = isset($body['ResponseCode']) ? (string) $body['ResponseCode'] : '';
            $returned_checkout = isset($body['CheckoutRequestID']) ? (string) $body['CheckoutRequestID'] : '';
            if ($response_code !== '0' || $returned_checkout !== $checkout_request_id || !isset($body['ResultCode']) ||
                filter_var($body['ResultCode'], FILTER_VALIDATE_INT) === false) {
                error_log('Tuma status query returned an invalid response for order ' . $order_id);
                return array('status' => 'pending');
            }

            $result_code = (int) $body['ResultCode'];
            $result_desc = isset($body['ResultDesc']) ? sanitize_text_field($body['ResultDesc']) : '';

            if ($result_code === 0) {
                $order = wc_get_order($order_id);
                $this->complete_from_status_query($order, array('result_desc' => $result_desc));
                return array('status' => 'completed');
            }

            list($status, $reason) = $this->status_failure_details($result_code, $result_desc);
            $order = wc_get_order($order_id);
            $this->fail_from_status_query($order, $status, $reason, $result_code, $result_desc);
            return array('status' => $status, 'message' => $reason);
        }
        
        // Get transaction receipt like original M-Pesa plugin
        public function get_transaction_receipt() {
            $response = array('receipt' => '');

            if (!empty($_GET['order'])) {
                $order_id = sanitize_text_field($_GET['order']);
                $order    = wc_get_order(esc_attr($order_id));
                $notes    = wc_get_order_notes(array(
                    'post_id' => $order_id,
                    'number'  => 1,
                ));

                if ($order) {
                    $response = array(
                        'receipt'                    => $order->get_transaction_id(),
                        'payment_status'             => $order->get_status(),
                        'confirmed_without_receipt'  => $order->is_paid() && !$order->get_transaction_id(),
                        'note'                       => !empty($notes) ? $notes[0] : null,
                        'user_token'                 => $order->get_meta('user_token'),
                        'user_token_instructions'    => $order->get_meta('user_token_instructions'),
                    );
                }
            }

            exit(wp_send_json($response));
        }
        
        // Resend payment request
        public function resend_payment_request() {
            $order_id = sanitize_text_field($_POST['order']);
            $order = wc_get_order($order_id);
            
            if (!$order) {
                wp_send_json_error('Order not found');
            }
            
            $total = $order->get_total();
            $phone = $order->get_meta('_tuma_phone');
            
            if (!$phone) {
                wp_send_json_error('Phone number not found');
            }
            
            // Ensure phone is in normalized format
            $phone = $this->normalize_phone_number($phone);
            if (!$phone) {
                wp_send_json_error('Invalid phone number format');
            }
            
            // Get access token
            $token = $this->get_access_token();
            if (!$token) {
                wp_send_json_error('Authentication failed');
            }
            
            // Check if this is a POS sync order - resend via sales API
            $is_pos_sync = $order->get_meta('_tuma_pos_sync') === 'yes';
            if ($is_pos_sync) {
                $this->resend_pos_sale_request($order, $phone, $token);
                return;
            }
            
            // Standard payment - Make STK push request
            $payment_data = array(
                'amount' => $total,
                'phone' => $phone,
                'description' => 'WooCommerce Order #' . $order->get_order_number() . ' (Resend)',
                'callback_url' => $this->create_callback_url($order, false)
            );
            
            $response = $this->make_stk_request($token, $payment_data);
            
            if ($response && isset($response['success']) && $response['success']) {
                // Update payment metadata
                $order->update_meta_data('_tuma_payment_id', $response['data']['payment_id']);
                $order->update_meta_data('_tuma_merchant_request_id', $response['data']['merchant_request_id']);
                $order->update_meta_data('_tuma_checkout_request_id', $response['data']['checkout_request_id']);
                $this->prepare_status_fallback($order, $token);
                $order->save();
                
                $order->add_order_note(
                    sprintf(__('Tuma STK push resent to %s. Merchant Request ID: %s'), $phone, $response['data']['merchant_request_id'])
                );
                
                wp_send_json_success($response['data']);
            } else {
                $error_message = isset($response['message']) ? $response['message'] : 'Payment request failed';
                wp_send_json_error($error_message);
            }
        }
        
        // Resend POS sale payment request
        private function resend_pos_sale_request($order, $phone, $token) {
            // Build items array with Tuma product IDs (supporting variations)
            $items = array();
            
            foreach ($order->get_items() as $item) {
                $product = $item->get_product();
                if (!$product) continue;
                
                $tuma_product_id = null;
                $tuma_variant_id = null;
                
                // Check if this is a variation
                if ($product->is_type('variation')) {
                    $parent_id = $product->get_parent_id();
                    $parent_product = wc_get_product($parent_id);
                    
                    if ($parent_product) {
                        $tuma_product_id = $parent_product->get_meta('_tuma_product_id');
                        
                        if (empty($tuma_product_id)) {
                            $parent_sku = $parent_product->get_sku();
                            if (!empty($parent_sku)) {
                                $tuma_product_id = $this->get_tuma_product_id_by_sku($token, $parent_sku);
                            }
                        }
                    }
                    
                    $tuma_variant_id = $product->get_meta('_tuma_variant_id');
                    
                    if (empty($tuma_variant_id) && !empty($tuma_product_id)) {
                        $variant_sku = $product->get_sku();
                        if (!empty($variant_sku)) {
                            $tuma_variant_id = $this->get_tuma_variant_id_by_sku($token, $tuma_product_id, $variant_sku);
                        }
                    }
                } else {
                    $tuma_product_id = $product->get_meta('_tuma_product_id');
                    
                    if (empty($tuma_product_id)) {
                        $sku = $product->get_sku();
                        if (!empty($sku)) {
                            $tuma_product_id = $this->get_tuma_product_id_by_sku($token, $sku);
                        }
                    }
                }
                
                if (empty($tuma_product_id)) continue;
                
                $sale_item = array(
                    'product_id' => $tuma_product_id,
                    'quantity'   => $item->get_quantity(),
                );
                
                if (!empty($tuma_variant_id)) {
                    $sale_item['product_variant_id'] = $tuma_variant_id;
                }

                $sale_item = $this->add_discounted_price_to_sale_item($sale_item, $item, $product);
                
                $items[] = $sale_item;
            }
            
            if (empty($items)) {
                wp_send_json_error('No valid products found for POS sync');
                return;
            }
            
            // Calculate shipping fee from WooCommerce order (shipping + fees + tax)
            $shipping_total = $this->calculate_pos_shipping_fee($order);
            
            // Prepare sale payload
            $sale_payload = array(
                'items'          => $items,
                'customer_name'  => $order->get_billing_first_name() . ' ' . $order->get_billing_last_name(),
                'customer_email' => $order->get_billing_email(),
                'customer_phone' => $phone,
                'payment_method' => 'mpesa',
                'callback_url'   => $this->create_callback_url($order, true),
                'shipping_fee'   => $shipping_total,
            );
            
            $response = wp_remote_post($this->api_base_url . '/sales', array(
                'headers' => array(
                    'Content-Type'  => 'application/json',
                    'Authorization' => 'Bearer ' . $token,
                ),
                'body'    => json_encode($sale_payload),
                'timeout' => 30,
            ));
            
            if (is_wp_error($response)) {
                wp_send_json_error('Failed to resend payment request');
                return;
            }
            
            $body = json_decode(wp_remote_retrieve_body($response), true);
            $status_code = wp_remote_retrieve_response_code($response);
            
            if ($status_code === 200 || $status_code === 201) {
                // Cash responses use data.sale; M-Pesa responses return fields directly in data.
                $sale_data = isset($body['data']['sale']) ? $body['data']['sale'] : $body['data'];
                $sale_id = isset($sale_data['sale_id']) ? $sale_data['sale_id'] : ($sale_data['id'] ?? '');
                
                if (!empty($sale_id)) {
                    $order->update_meta_data('_tuma_sale_id', $sale_id);
                }
                if (!empty($sale_data['merchant_request_id'])) {
                    $order->update_meta_data('_tuma_merchant_request_id', $sale_data['merchant_request_id']);
                }
                if (!empty($sale_data['checkout_request_id'])) {
                    $order->update_meta_data('_tuma_checkout_request_id', $sale_data['checkout_request_id']);
                }
                $this->prepare_status_fallback($order, $token);
                $order->save();
                
                $order->add_order_note(
                    sprintf(__('Tuma POS sale resent to %s. Sale ID: %s'), $phone, $sale_id ?: 'N/A')
                );
                
                wp_send_json_success($body['data'] ?? array());
            } else {
                $error_message = isset($body['message']) ? $body['message'] : 'POS sale request failed';
                wp_send_json_error($error_message);
            }
        }

        public function generate_tuma_test_connection_html($key, $data) {
            $field_key = $this->get_field_key($key);
            $defaults  = array(
                'title'             => '',
                'disabled'          => false,
                'class'             => '',
                'css'               => '',
                'placeholder'       => '',
                'type'              => 'text',
                'desc_tip'          => false,
                'description'       => '',
                'custom_attributes' => array(),
            );

            $data = wp_parse_args($data, $defaults);

            ob_start();
            ?>
            <tr valign="top">
                <th scope="row" class="titledesc">
                    <label for="<?php echo esc_attr($field_key); ?>"><?php echo wp_kses_post($data['title']); ?></label>
                </th>
                <td class="forminp">
                    <div id="tuma-connection-status">
                        <button type="button" id="test-tuma-connection" class="button-secondary">Test Connection</button>
                        <div id="tuma-connection-result" style="margin-top: 10px;"></div>
                    </div>
                    <?php if (!empty($data['description'])) : ?>
                        <p class="description"><?php echo wp_kses_post($data['description']); ?></p>
                    <?php endif; ?>
                </td>
            </tr>
            <script type="text/javascript">
            jQuery(document).ready(function($) {
                $('#test-tuma-connection').on('click', function() {
                    var button = $(this);
                    var result = $('#tuma-connection-result');
                    var email = $('#woocommerce_tuma_payments_api_email').val();
                    var apiKey = $('#woocommerce_tuma_payments_api_key').val();

                    if (!email || !apiKey) {
                        result.html('<div style="color: red;">Please enter both API Email and API Key before testing.</div>');
                        return;
                    }

                    button.prop('disabled', true).text('Testing...');
                    result.html('<div style="color: #666;">Testing connection...</div>');

                    $.ajax({
                        url: ajaxurl,
                        type: 'POST',
                        data: {
                            action: 'tuma_test_connection',
                            email: email,
                            api_key: apiKey,
                            nonce: '<?php echo wp_create_nonce('tuma_test_connection'); ?>'
                        },
                        success: function(response) {
                            if (response.success) {
                                result.html('<div style="color: green; padding: 10px; background: #f0f8f0; border: 1px solid #4CAF50; border-radius: 4px;"><strong>✓ Connection Successful!</strong><br>Shop: ' + response.data.shop_name + '<br>Email: ' + response.data.shop_email + '</div>');
                            } else {
                                result.html('<div style="color: red; padding: 10px; background: #fff0f0; border: 1px solid #f44336; border-radius: 4px;"><strong>✗ Connection Failed</strong><br>' + response.data.message + '</div>');
                            }
                        },
                        error: function() {
                            result.html('<div style="color: red;">Connection test failed. Please try again.</div>');
                        },
                        complete: function() {
                            button.prop('disabled', false).text('Test Connection');
                        }
                    });
                });
            });
            </script>
            <?php
            return ob_get_clean();
        }

        /**
         * Reference table of the template variables, with click-to-insert
         * buttons that drop the variable into the message being edited.
         */
        public function generate_tuma_sms_placeholders_html($key, $data) {
            $field_key    = $this->get_field_key($key);
            $data         = wp_parse_args($data, array('title' => '', 'class' => '', 'description' => ''));
            $placeholders = self::sms_placeholder_help();

            ob_start();
            ?>
            <tr valign="top" class="<?php echo esc_attr($data['class']); ?>">
                <th scope="row" class="titledesc">
                    <label for="<?php echo esc_attr($field_key); ?>"><?php echo wp_kses_post($data['title']); ?></label>
                </th>
                <td class="forminp">
                    <table class="widefat striped tuma-placeholder-table" style="max-width:640px;">
                        <thead>
                            <tr>
                                <th style="width:170px;">Variable</th>
                                <th>Replaced with</th>
                                <th style="width:170px;">Example</th>
                            </tr>
                        </thead>
                        <tbody>
                        <?php foreach ($placeholders as $tag => $info) : ?>
                            <tr>
                                <td>
                                    <button type="button" class="button button-small tuma-placeholder-chip" data-token="{<?php echo esc_attr($tag); ?>}" title="Insert {<?php echo esc_attr($tag); ?>}">
                                        <code>{<?php echo esc_html($tag); ?>}</code>
                                    </button>
                                </td>
                                <td><?php echo esc_html($info[0]); ?></td>
                                <td><?php echo esc_html($info[1]); ?></td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                    <?php if (!empty($data['description'])) : ?>
                        <p class="description"><?php echo wp_kses_post($data['description']); ?></p>
                    <?php endif; ?>
                    <p class="description" id="tuma-placeholder-target">No message selected — click inside a message box below first.</p>
                </td>
            </tr>
            <?php
            return ob_get_clean();
        }

        public function generate_tuma_sync_products_button_html($key, $data) {
            $field_key = $this->get_field_key($key);
            $defaults  = array(
                'title'             => '',
                'disabled'          => false,
                'class'             => '',
                'css'               => '',
                'placeholder'       => '',
                'type'              => 'text',
                'desc_tip'          => false,
                'description'       => '',
                'custom_attributes' => array(),
            );

            $data = wp_parse_args($data, $defaults);

            ob_start();
            ?>
            <tr valign="top">
                <th scope="row" class="titledesc">
                    <label for="<?php echo esc_attr($field_key); ?>"><?php echo wp_kses_post($data['title']); ?></label>
                </th>
                <td class="forminp">
                    <div id="tuma-sync-products-status">
                        <button type="button" id="sync-tuma-products" class="button-secondary">Import POS to WooCommerce</button>
                        <button type="button" id="import-woo-products" class="button-primary" style="margin-left: 8px;">Import WooCommerce to POS</button>
                        <button type="button" id="tuma-repair-labels" class="button-secondary">Repair POS variation labels</button>
                        <p class="description">Repair linked sizes and colors without changing POS prices or stock.</p>
                        <div id="tuma-sync-result" style="margin-top: 10px;"></div>
                    </div>
                    <?php if (!empty($data['description'])) : ?>
                        <p class="description"><?php echo wp_kses_post($data['description']); ?></p>
                    <?php endif; ?>
                </td>
            </tr>
            <script type="text/javascript">
            jQuery(document).ready(function($) {
                $('#sync-tuma-products').on('click', function() {
                    var button = $(this);
                    var result = $('#tuma-sync-result');

                    button.prop('disabled', true).text('Syncing...');
                    result.html('<div style="color: #666;">Syncing products from Tuma POS... This may take a few minutes.</div>');

                    $.ajax({
                        url: ajaxurl,
                        type: 'POST',
                        data: {
                            action: 'tuma_sync_products',
                            nonce: '<?php echo wp_create_nonce('tuma_sync_products'); ?>'
                        },
                        success: function(response) {
                            if (response.success) {
                                result.html('<div style="color: green; padding: 10px; background: #f0f8f0; border: 1px solid #4CAF50; border-radius: 4px;"><strong>✓ Sync Completed!</strong><br>Products synced: ' + response.data.synced + '<br>Products updated: ' + response.data.updated + '<br>Products created: ' + response.data.created + '</div>');
                            } else {
                                result.html('<div style="color: red; padding: 10px; background: #fff0f0; border: 1px solid #f44336; border-radius: 4px;"><strong>✗ Sync Failed</strong><br>' + response.data.message + '</div>');
                            }
                        },
                        error: function() {
                            result.html('<div style="color: red;">Sync failed. Please try again.</div>');
                        },
                        complete: function() {
                            button.prop('disabled', false).text('Import POS to WooCommerce');
                        }
                    });
                });

                $('#tuma-repair-labels').on('click', function() {
                    const buttons = $('#tuma-sync-products-status button').prop('disabled', true);
                    const output = $('#tuma-sync-result').css('white-space', 'pre-line');
                    let synced = 0, skipped = 0, failures = [];
                    const report = (title) => output.text([title, 'Labels synced: ' + synced +
                        ' · Unlinked or empty: ' + skipped + ' · Failed batches: ' + failures.length]
                        .concat(failures.slice(0, 10)).join('\n'));
                    const finish = (message) => { report(message); buttons.prop('disabled', false); };
                    function repair(page) {
                        report('Checking linked variations…');
                        $.post(ajaxurl, {
                            action: 'tuma_repair_labels', page: page,
                            nonce: '<?php echo wp_create_nonce('tuma_repair_labels'); ?>'
                        }).done(function(response) {
                            if (!response || !response.success) {
                                finish(response && response.data && response.data.message || 'Repair stopped.');
                                return;
                            }
                            synced += response.data.synced;
                            skipped += response.data.skipped;
                            failures = failures.concat(response.data.errors);
                            if (response.data.more) repair(page + 1);
                            else finish(failures.length ? 'Repair finished with warnings.' : 'Repair complete.');
                        }).fail(function() { finish('Repair interrupted. It is safe to retry.'); });
                    }
                    repair(1);
                });

                $('#import-woo-products').on('click', function() {
                    var button = $(this);
                    var result = $('#tuma-sync-result');

                    button.prop('disabled', true).text('Importing...');
                    result.html('<div style="color: #666;">Importing WooCommerce products and stock into Tuma POS...</div>');

                    $.ajax({
                        url: ajaxurl,
                        type: 'POST',
                        data: {
                            action: 'tuma_import_products_to_pos',
                            nonce: '<?php echo wp_create_nonce('tuma_import_products_to_pos'); ?>'
                        },
                        success: function(response) {
                            if (response.success) {
                                var message = '<strong>✓ Import completed</strong><br>Products synced: ' + response.data.synced + '<br>Products created: ' + response.data.created + '<br>Products updated: ' + response.data.updated;
                                if (response.data.errors && response.data.errors.length) {
                                    message += '<br><strong>Warnings:</strong><br>' + response.data.errors.join('<br>');
                                }
                                result.html('<div style="color: green; padding: 10px; background: #f0f8f0; border: 1px solid #4CAF50; border-radius: 4px;">' + message + '</div>');
                            } else {
                                result.html('<div style="color: red; padding: 10px; background: #fff0f0; border: 1px solid #f44336; border-radius: 4px;"><strong>✗ Import failed</strong><br>' + response.data.message + '</div>');
                            }
                        },
                        error: function() {
                            result.html('<div style="color: red;">Import failed. Please try again.</div>');
                        },
                        complete: function() {
                            button.prop('disabled', false).text('Import WooCommerce to POS');
                        }
                    });
                });
            });
            </script>
            <?php
            return ob_get_clean();
        }

        /**
         * Render the settings screen and hide the Mobile Sasa credentials
         * until SMS notifications are enabled.
         */
        public function admin_options() {
            parent::admin_options();
            ?>
            <script type="text/javascript">
            jQuery(document).ready(function($) {
                var toggle = $('#woocommerce_tuma_payments_enable_sms');
                if (!toggle.length) {
                    return;
                }

                var rows = $('.tuma-sms-field').closest('tr');
                var headings = $('h3.tuma-sms-field');
                var headingDescriptions = headings.next('p');

                function refresh() {
                    var on = toggle.is(':checked');
                    rows.toggle(on);
                    headings.toggle(on);
                    headingDescriptions.toggle(on);
                }

                toggle.on('change', refresh);
                refresh();

                // --- SMS template helpers -----------------------------------
                var defaults = <?php echo wp_json_encode(array(
                    'woocommerce_tuma_payments_sms_customer_success_template' => self::default_sms_template('customer_success'),
                    'woocommerce_tuma_payments_sms_customer_failure_template' => self::default_sms_template('customer_failure'),
                    'woocommerce_tuma_payments_sms_admin_success_template'    => self::default_sms_template('admin_success'),
                    'woocommerce_tuma_payments_sms_admin_failure_template'    => self::default_sms_template('admin_failure'),
                )); ?>;
                var templates = $('textarea.tuma-sms-template');
                var target = null;
                var targetLabel = $('#tuma-placeholder-target');

                templates.each(function() {
                    var field = $(this);
                    var label = $('label[for="' + field.attr('id') + '"]').text();

                    field.attr('rows', 3).css('width', '100%');
                    field.after(
                        '<p class="description tuma-template-meta">' +
                        '<span class="tuma-template-count"></span>' +
                        ' &middot; <a href="#" class="tuma-template-reset">Restore default</a>' +
                        '</p>'
                    );
                    field.data('label', label);

                    function count() {
                        var len = field.val().length;
                        var parts = Math.max(1, Math.ceil(len / 160));
                        field.siblings('.tuma-template-meta').find('.tuma-template-count')
                            .text(len + ' characters (' + parts + ' SMS ' + (parts === 1 ? 'part' : 'parts') + ' before variables are filled in)');
                    }

                    field.on('input focus', count);
                    count();
                });

                templates.on('focus click keyup', function() {
                    target = this;
                    targetLabel.text('Inserting into: ' + $(this).data('label'));
                });

                $('.tuma-placeholder-chip').on('click', function() {
                    var token = $(this).data('token');
                    if (!target) {
                        targetLabel.text('Click inside a message box below, then pick a variable.');
                        return;
                    }

                    var start = target.selectionStart || 0;
                    var end = target.selectionEnd || 0;
                    var value = target.value;
                    target.value = value.slice(0, start) + token + value.slice(end);
                    target.selectionStart = target.selectionEnd = start + token.length;
                    target.focus();
                    $(target).trigger('input');
                });

                $(document).on('click', '.tuma-template-reset', function(e) {
                    e.preventDefault();
                    var field = $(this).closest('.tuma-template-meta').prev('textarea');
                    var id = field.attr('id');
                    if (defaults[id] !== undefined) {
                        field.val(defaults[id]).trigger('input').focus();
                    }
                });
            });
            </script>
            <style>
            .tuma-placeholder-table code { background: transparent; padding: 0; }
            .tuma-placeholder-chip { cursor: pointer; }
            .tuma-template-meta { margin-top: 4px; }
            </style>
            <?php
        }

        public function process_admin_options() {
            $saved = parent::process_admin_options();

            // Persist the effective value as well as clamping it at runtime, so
            // invalid/manual option edits cannot schedule outside 15-60 minutes.
            $settings = get_option('woocommerce_tuma_payments_settings', array());
            $requested_interval = isset($settings['product_sync_interval']) ? absint($settings['product_sync_interval']) : 30;
            $settings['product_sync_interval'] = (string) max(15, min(60, $requested_interval ?: 30));
            update_option('woocommerce_tuma_payments_settings', $settings);
            $this->settings = $settings;
            tuma_reschedule_product_sync();

            // Mobile Sasa credentials are only required when SMS is enabled
            if ('yes' === $this->get_option('enable_sms')) {
                $missing = array();
                if (!$this->get_option('mobilesasa_token')) {
                    $missing[] = 'API Token';
                }
                if (!$this->get_option('mobilesasa_sender_id')) {
                    $missing[] = 'Sender ID';
                }
                if (!$this->get_option('admin_number')) {
                    $missing[] = 'Admin Phone Number';
                }

                if ($missing) {
                    WC_Admin_Settings::add_error('Tuma Payments: SMS notifications are enabled but the following Mobile Sasa settings are missing: ' . implode(', ', $missing) . '.');
                } elseif (!$this->normalize_phone_number($this->get_option('admin_number'))) {
                    WC_Admin_Settings::add_error('Tuma Payments: The Admin Phone Number is not a valid Kenyan mobile number.');
                }

                $this->validate_sms_templates();
            }
            
            // Auto-test connection when saving if credentials are provided
            if ($this->get_option('api_email') && $this->get_option('api_key')) {
                $test_result = $this->test_api_connection($this->get_option('api_email'), $this->get_option('api_key'));
                if (!$test_result['success']) {
                    WC_Admin_Settings::add_error('Tuma Payments: ' . $test_result['message']);
                } else {
                    WC_Admin_Settings::add_message('Tuma Payments: Connection verified successfully for shop "' . $test_result['shop_name'] . '"');
                }
            }
            
            return $saved;
        }

        /**
         * Warn the admin about unknown placeholders so a typo like {ammount}
         * is not silently sent out in a live SMS.
         */
        private function validate_sms_templates() {
            $known = array_keys(self::sms_placeholder_help());
            $fields = array(
                'sms_customer_success_template' => 'Customer - Payment Successful',
                'sms_customer_failure_template' => 'Customer - Payment Failed',
                'sms_admin_success_template'    => 'Admin - Payment Successful',
                'sms_admin_failure_template'    => 'Admin - Payment Failed',
            );

            foreach ($fields as $key => $label) {
                $template = trim((string) $this->get_option($key));
                if ('' === $template) {
                    continue;
                }

                preg_match_all('/\{([a-z0-9_]+)\}/i', $template, $matches);
                $unknown = array_unique(array_diff($matches[1], $known));
                if ($unknown) {
                    WC_Admin_Settings::add_error(sprintf(
                        'Tuma Payments: The "%s" SMS template uses unknown placeholders: %s. Supported placeholders are %s.',
                        $label,
                        '{' . implode('}, {', $unknown) . '}',
                        '{' . implode('}, {', $known) . '}'
                    ));
                }
            }
        }

        private function test_api_connection($email, $api_key) {
            $auth_data = array(
                'email' => $email,
                'api_key' => $api_key
            );

            $response = wp_remote_post($this->api_base_url . '/auth/token', array(
                'headers' => array(
                    'Content-Type' => 'application/json',
                ),
                'body' => json_encode($auth_data),
                'timeout' => 30
            ));

            if (is_wp_error($response)) {
                return array(
                    'success' => false,
                    'message' => 'Connection error: ' . $response->get_error_message()
                );
            }

            $body = json_decode(wp_remote_retrieve_body($response), true);
            $status_code = wp_remote_retrieve_response_code($response);

            if ($status_code === 200 && isset($body['success']) && $body['success']) {
                return array(
                    'success' => true,
                    'shop_name' => $body['data']['shop']['name'],
                    'shop_email' => $body['data']['shop']['email']
                );
            } else if ($status_code === 403 && isset($body['error_code']) && $body['error_code'] === 'IPRS_VERIFICATION_REQUIRED') {
                return array(
                    'success' => false,
                    'message' => 'IPRS verification required. Please complete identity verification in your merchant portal.'
                );
            } else {
                return array(
                    'success' => false,
                    'message' => isset($body['message']) ? $body['message'] : 'Invalid credentials'
                );
            }
        }

        public function is_available() {
            // Check if the gateway is enabled
            if ('yes' !== $this->enabled) {
                return false;
            }

            // Check if required settings are configured
            if (empty($this->api_email) || empty($this->api_key)) {
                return false;
            }

            // Check if WooCommerce is active
            if (!class_exists('WooCommerce')) {
                return false;
            }

            // Only check cart on frontend checkout pages
            if (!is_admin() && (is_checkout() || is_checkout_pay_page())) {
                // Check if we have a valid cart with items
                if (WC()->cart && WC()->cart->is_empty()) {
                    return false;
                }

                // Check if the total is greater than 0
                if (WC()->cart && WC()->cart->get_total('') <= 0) {
                    return false;
                }
            }

            return true;
        }

        public function payment_scripts() {
            if (!is_admin() && (!is_checkout() && !is_checkout_pay_page() && !is_order_received_page())) {
                return;
            }

            wp_enqueue_script('tuma-payment-js', plugins_url('assets/payment.js', __FILE__), array('jquery'), TUMA_WC_VER, true);
            wp_enqueue_style('tuma-payment-css', plugins_url('assets/styles.css', __FILE__), array(), TUMA_WC_VER);
            
            // Add receipt URL like original M-Pesa plugin
            wp_add_inline_script('tuma-payment-js', 'var TUMA_RECEIPT_URL = "' . home_url('wc-api/tuma_receipt') . '"', 'before');
            wp_add_inline_script('tuma-payment-js', 'var TUMA_PDF_RECEIPT_URL = "' . esc_url_raw(home_url('wc-api/tuma_pdf_receipt')) . '"', 'before');
            
            // Localize script for AJAX
            wp_localize_script('tuma-payment-js', 'tuma_ajax', array(
                'ajax_url' => admin_url('admin-ajax.php'),
                'nonce' => wp_create_nonce('tuma_payment_status'),
                'check_status_url' => home_url('wc-api/tuma_status'),
                'status_delay_ms' => self::STATUS_FALLBACK_DELAY * 1000,
                'status_interval_ms' => self::STATUS_QUERY_INTERVAL * 1000,
            ));
        }

        /**
         * Show a PDF receipt action only after WooCommerce considers the order paid.
         */
        public function show_receipt_download($order) {
            if (is_numeric($order)) {
                $order = wc_get_order($order);
            }

            if (!$order || !$order->is_paid() || $order->get_payment_method() !== $this->id) {
                return;
            }

            echo '<p class="tuma-pdf-receipt-action"><a class="button" href="' . esc_url($this->receipt_download_url($order)) . '">Download payment receipt (PDF)</a></p>';
        }

        private function receipt_download_url($order) {
            return add_query_arg(array(
                'order' => $order->get_id(),
                'key'   => $order->get_order_key(),
            ), home_url('wc-api/tuma_pdf_receipt'));
        }

        /**
         * Serve a paid order receipt after validating ownership/order key.
         */
        public function download_pdf_receipt() {
            $order_id = isset($_GET['order']) ? absint($_GET['order']) : 0;
            $order_key = isset($_GET['key']) ? wc_clean(wp_unslash($_GET['key'])) : '';
            $order = wc_get_order($order_id);

            if (!$order || !$order->is_paid() || $order->get_payment_method() !== $this->id) {
                status_header(404);
                exit('Paid receipt not found.');
            }

            $customer_id = (int) $order->get_customer_id();
            $owns_order = $customer_id > 0 && get_current_user_id() === $customer_id;
            $valid_key = $order_key !== '' && hash_equals((string) $order->get_order_key(), (string) $order_key);
            $is_manager = current_user_can('manage_woocommerce');

            if (!$valid_key && !$owns_order && !$is_manager) {
                status_header(403);
                exit('You are not allowed to download this receipt.');
            }

            $items = array();
            foreach ($order->get_items() as $item) {
                $quantity = max(1, (int) $item->get_quantity());
                $total = (float) $item->get_total() + (float) $item->get_total_tax();
                $items[] = array(
                    'name'       => $item->get_name(),
                    'quantity'   => $quantity,
                    'unit_price' => $total / $quantity,
                    'total'      => $total,
                );
            }

            $paid_date = $order->get_date_paid() ?: $order->get_date_created();
            $customer_name = trim($order->get_formatted_billing_full_name());
            if ($customer_name === '') {
                $customer_name = 'Guest customer';
            }

            $pdf = Tuma_PDF_Receipt::generate(array(
                'store_name'     => get_bloginfo('name'),
                'store_url'      => home_url('/'),
                'order_number'   => $order->get_order_number(),
                'customer_name'  => $customer_name,
                'customer_email' => $order->get_billing_email(),
                'date'           => wc_format_datetime($paid_date, 'd M Y, H:i'),
                'currency'       => $order->get_currency(),
                'subtotal'       => max(0, (float) $order->get_total() - (float) $order->get_shipping_total() - (float) $order->get_shipping_tax()),
                'shipping'       => (float) $order->get_shipping_total() + (float) $order->get_shipping_tax(),
                'total'          => (float) $order->get_total(),
                'payment_method' => $order->get_payment_method_title(),
                'transaction_id' => $order->get_transaction_id() ?: ($order->get_meta('_tuma_mpesa_receipt') ?: 'Not available (status query)'),
                'items'          => $items,
            ));

            nocache_headers();
            header('Content-Type: application/pdf');
            header('Content-Disposition: attachment; filename="tuma-receipt-' . sanitize_file_name($order->get_order_number()) . '.pdf"');
            header('Content-Length: ' . strlen($pdf));
            echo $pdf;
            exit;
        }

        // Custom payment page display - like original M-Pesa plugin
        public function receipt_page($order_id) {
            $order = wc_get_order($order_id);
            
            if (!$order) {
                return;
            }

            $phone = $order->get_meta('_tuma_phone');
            $total = $order->get_total();
            
            echo '<div class="woocommerce-order">';
            echo '<h2>Complete Your M-Pesa Payment</h2>';
            
            // Payment instructions
            echo '<div style="background: #f8f9fa; border: 1px solid #dee2e6; border-radius: 5px; padding: 15px; margin: 20px 0;">';
            echo '<h3 style="margin-top: 0; color: #28a745;">Payment Instructions</h3>';
            echo '<ol style="margin: 10px 0; padding-left: 20px;">';
            echo '<li><strong>Check your phone:</strong> An M-Pesa STK push has been sent to <strong>' . esc_html($phone) . '</strong></li>';
            echo '<li><strong>Confirm the amount:</strong> KSh ' . number_format($total, 2) . '</li>';
            echo '<li><strong>Enter your M-Pesa PIN</strong> to authorize the payment</li>';
            echo '<li><strong>Wait for confirmation</strong> - Do not close this page</li>';
            echo '</ol>';
            echo '</div>';
            
            echo '<div id="tuma_receipt" style="padding: 15px; background: #fff3cd; border: 1px solid #ffeaa7; border-radius: 5px; margin: 20px 0;">Confirming receipt, please wait <span>.</span><span>.</span><span>.</span><span>.</span><span>.</span><span>.</span></div>';
            
            echo '<table id="renitiate-tuma-table" style="margin-top: 20px;">';
            echo '<tr>';
            echo '<td><button type="button" id="renitiate-tuma-button" class="button alt" style="background: #0073aa; color: white; padding: 10px 20px; border: none; border-radius: 3px; cursor: pointer;">Resend STK Push</button></td>';
            echo '</tr>';
            echo '</table>';
            
            // Hidden fields for JavaScript
            echo '<input type="hidden" id="current_order" value="' . esc_attr($order_id) . '" />';
            echo '<input type="hidden" id="current_order_key" value="' . esc_attr($order->get_order_key()) . '" />';
            echo '<input type="hidden" id="return_url" value="' . esc_url($order->get_checkout_order_received_url()) . '" />';
            echo '<input type="hidden" id="payment_method" value="tuma_payments" />';
            
            echo '</div>';
        }
    }
}

// Add the gateway to WooCommerce
function add_tuma_payments_gateway($gateways) {
    $gateways[] = 'WC_Tuma_Payments_Gateway';
    return $gateways;
}
add_filter('woocommerce_payment_gateways', 'add_tuma_payments_gateway');

// Ensure scheduled reconciliation can initialize the gateway during cron and
// Action Scheduler requests where payment gateways are not loaded beforehand.
add_action('tuma_reconcile_payment_status', function($order_id) {
    if (!function_exists('WC') || !WC()->payment_gateways()) {
        return;
    }

    $gateways = WC()->payment_gateways()->payment_gateways();
    if (isset($gateways['tuma_payments']) &&
        is_callable(array($gateways['tuma_payments'], 'reconcile_scheduled_payment'))) {
        $gateways['tuma_payments']->reconcile_scheduled_payment($order_id);
    }
});

// Make paid receipts available from My Account > Orders as well.
add_filter('woocommerce_my_account_my_orders_actions', function($actions, $order) {
    if ($order && $order->is_paid() && $order->get_payment_method() === 'tuma_payments') {
        $actions['tuma_pdf_receipt'] = array(
            'url'  => add_query_arg(array('order' => $order->get_id(), 'key' => $order->get_order_key()), home_url('wc-api/tuma_pdf_receipt')),
            'name' => 'Download receipt',
        );
    }
    return $actions;
}, 20, 2);

// Debug: Log available gateways at checkout
add_action('woocommerce_review_order_before_payment', function() {
    $available_gateways = WC()->payment_gateways()->get_available_payment_gateways();
    error_log('Tuma Debug: Available gateways at checkout: ' . print_r(array_keys($available_gateways), true));
    error_log('Tuma Debug: Cart needs payment: ' . (WC()->cart->needs_payment() ? 'YES' : 'NO'));
    error_log('Tuma Debug: Cart total: ' . WC()->cart->get_total(''));
});

// AJAX handler for connection testing
add_action('wp_ajax_tuma_test_connection', 'handle_tuma_test_connection');

function handle_tuma_test_connection() {
    // Verify nonce for security
    if (!wp_verify_nonce($_POST['nonce'], 'tuma_test_connection')) {
        wp_die('Security check failed');
    }

    $email = sanitize_email($_POST['email']);
    $api_key = sanitize_text_field($_POST['api_key']);

    if (empty($email) || empty($api_key)) {
        wp_send_json_error(array('message' => 'Email and API key are required'));
    }

    // Test the connection
    $auth_data = array(
        'email' => $email,
        'api_key' => $api_key
    );

    $response = wp_remote_post('https://api.tuma.co.ke/auth/token', array(
        'headers' => array(
            'Content-Type' => 'application/json',
        ),
        'body' => json_encode($auth_data),
        'timeout' => 30
    ));

    if (is_wp_error($response)) {
        wp_send_json_error(array('message' => 'Connection error: ' . $response->get_error_message()));
    }

    $body = json_decode(wp_remote_retrieve_body($response), true);
    $status_code = wp_remote_retrieve_response_code($response);

    if ($status_code === 200 && isset($body['success']) && $body['success']) {
        wp_send_json_success(array(
            'shop_name' => $body['data']['shop']['name'],
            'shop_email' => $body['data']['shop']['email']
        ));
    } else if ($status_code === 403 && isset($body['error_code']) && $body['error_code'] === 'IPRS_VERIFICATION_REQUIRED') {
        wp_send_json_error(array('message' => 'IPRS verification required. Please complete identity verification in your merchant portal.'));
    } else {
        wp_send_json_error(array('message' => isset($body['message']) ? $body['message'] : 'Invalid credentials'));
    }
}

// ============================================================================
// PRODUCT SYNC FUNCTIONALITY
// ============================================================================

// AJAX handler for manual product sync
add_action('wp_ajax_tuma_sync_products', 'handle_tuma_sync_products');

function handle_tuma_sync_products() {
    // Verify nonce for security
    if (!wp_verify_nonce($_POST['nonce'], 'tuma_sync_products')) {
        wp_die('Security check failed');
    }
    
    // Check user capabilities
    if (!current_user_can('manage_woocommerce')) {
        wp_send_json_error(array('message' => 'Permission denied'));
    }
    
    $result = tuma_sync_products_from_pos();
    
    if ($result['success']) {
        wp_send_json_success($result);
    } else {
        wp_send_json_error($result);
    }
}

// One-click initial migration from an existing WooCommerce catalog to Tuma POS.
add_action('wp_ajax_tuma_import_products_to_pos', 'handle_tuma_import_products_to_pos');

function handle_tuma_import_products_to_pos() {
    check_ajax_referer('tuma_import_products_to_pos', 'nonce');

    if (!current_user_can('manage_woocommerce')) {
        wp_send_json_error(array('message' => 'Permission denied'), 403);
    }

    $result = tuma_sync_products_to_pos();
    if ($result['success']) {
        wp_send_json_success($result);
    }
    wp_send_json_error($result);
}

/**
 * Push a complete WooCommerce catalog into Tuma POS.
 */
function tuma_sync_products_to_pos() {
    $token = tuma_get_api_token();
    if (!$token) {
        return array('success' => false, 'message' => 'Failed to authenticate with Tuma API. Check your credentials.');
    }

    $page = 1;
    $synced = 0;
    $created = 0;
    $updated = 0;
    $errors = array();

    do {
        $products = wc_get_products(array(
            'status' => array('publish', 'private', 'draft'),
            'type'   => array('simple', 'variable'),
            'limit'  => 100,
            'page'   => $page,
            'orderby' => 'ID',
            'order'  => 'ASC',
        ));

        foreach ($products as $product) {
            $result = tuma_sync_woocommerce_product_to_pos($product, $token, true);
            if ($result['success']) {
                $synced++;
                $result['created'] ? $created++ : $updated++;
            } else {
                $errors[] = esc_html($product->get_name() . ': ' . $result['message']);
            }
        }

        $page++;
    } while (count($products) === 100);

    return array(
        'success' => true,
        'synced'  => $synced,
        'created' => $created,
        'updated' => $updated,
        'errors'  => array_slice($errors, 0, 50),
    );
}

/**
 * Automatically create newly added website products in POS. The update hook is
 * a fallback for stores where WooCommerce fires the new-product hook before all
 * product fields have been persisted.
 */
add_action('woocommerce_new_product', 'tuma_sync_new_woocommerce_product_to_pos', 30, 2);
add_action('woocommerce_update_product', 'tuma_sync_new_woocommerce_product_to_pos', 30, 2);

function tuma_sync_new_woocommerce_product_to_pos($product_id, $product = null) {
    static $syncing = array();

    if (isset($syncing[$product_id])) {
        return;
    }

    $settings = get_option('woocommerce_tuma_payments_settings', array());
    $enabled = isset($settings['enable_pos_sync']) && $settings['enable_pos_sync'] === 'yes';
    $website_sync = !isset($settings['enable_website_product_sync']) || $settings['enable_website_product_sync'] === 'yes';
    if (!$enabled || !$website_sync) {
        return;
    }

    $product = $product instanceof WC_Product ? $product : wc_get_product($product_id);
    if (!$product || $product->is_type('variation') || $product->get_status() !== 'publish') {
        return;
    }

    $needs_sync = !$product->get_meta('_tuma_product_id');
    if (!$needs_sync && $product->is_type('variable')) {
        foreach ($product->get_children() as $variation_id) {
            $variation = wc_get_product($variation_id);
            if ($variation && !$variation->get_meta('_tuma_variant_id')) {
                $needs_sync = true;
                break;
            }
        }
    }
    if (!$needs_sync) {
        return;
    }

    $token = tuma_get_api_token();
    if (!$token) {
        error_log('Tuma website product sync: authentication failed for WooCommerce product ' . $product_id);
        return;
    }

    $syncing[$product_id] = true;
    $result = tuma_sync_woocommerce_product_to_pos($product, $token, false);
    unset($syncing[$product_id]);

    if (!$result['success']) {
        error_log('Tuma website product sync failed for product ' . $product_id . ': ' . $result['message']);
    }
}

/**
 * Create or update one WooCommerce product and its variations in Tuma POS.
 */
function tuma_sync_woocommerce_product_to_pos($product, $token, $force_update = false) {
    if (!$product || (!$product->is_type('simple') && !$product->is_type('variable'))) {
        return array('success' => false, 'created' => false, 'message' => 'Only simple and variable products are supported.');
    }

    $is_variable = $product->is_type('variable');
    $stock = $product->managing_stock() ? (int) $product->get_stock_quantity() : 0;
    if ($is_variable && !$product->managing_stock()) {
        $stock = 0;
        foreach ($product->get_children() as $variation_id) {
            $variation = wc_get_product($variation_id);
            if ($variation && $variation->managing_stock()) {
                $stock += max(0, (int) $variation->get_stock_quantity());
            }
        }
    }

    $sku = trim((string) $product->get_sku());
    $payload = array(
        'name'         => $product->get_name(),
        'sku'          => $sku !== '' ? $sku : tuma_generated_sku($product->get_id()),
        'price'        => (float) ($product->get_price() !== '' ? $product->get_price() : 0),
        'stock'        => max(0, $stock),
        'has_variants' => $is_variable,
        'is_active'    => $product->get_status() === 'publish',
        'api_channel'  => true,
    );

    $woo_variations = array();
    if ($is_variable) {
        $payload['variants'] = array();
        foreach ($product->get_children() as $variation_id) {
            $variation = wc_get_product($variation_id);
            if (!$variation) {
                continue;
            }
            $variant_sku = tuma_pos_variant_sku($variation);
            $woo_variations[$variant_sku] = $variation;
            $payload['variants'][] = array(
                'id'                => $variation->get_meta('_tuma_variant_id') ?: null,
                'sku'               => $variant_sku,
                'price'             => (float) ($variation->get_price() !== '' ? $variation->get_price() : $payload['price']),
                'stock'             => max(0, (int) ($variation->managing_stock() ? $variation->get_stock_quantity() : 0)),
                'is_active'         => $variation->get_status() === 'publish',
            ) + tuma_pos_label_fields($variation);
        }
    }

    $tuma_id = $product->get_meta('_tuma_product_id');
    if (!$tuma_id && $payload['sku'] !== '') {
        $matched = tuma_find_pos_product_by_sku($token, $payload['sku']);
        $tuma_id = $matched ? $matched['id'] : false;
    }

    $created = !$tuma_id;
    $endpoint = 'https://api.tuma.co.ke/products' . ($tuma_id ? '/' . rawurlencode($tuma_id) : '');
    $response = tuma_pos_api_request($endpoint, $token, $payload, $tuma_id ? 'PUT' : 'POST');

    // A parallel save can win the SKU race; resolve it to the existing POS item.
    if (!$response['success'] && !$tuma_id && $payload['sku'] !== '') {
        $matched = tuma_find_pos_product_by_sku($token, $payload['sku']);
        if ($matched) {
            $tuma_id = $matched['id'];
            $created = false;
            $response = tuma_pos_api_request('https://api.tuma.co.ke/products/' . rawurlencode($tuma_id), $token, $payload, 'PUT');
        }
    }

    if (!$response['success']) {
        return array('success' => false, 'created' => $created, 'message' => $response['message']);
    }

    if (!$tuma_id) {
        $tuma_id = $response['body']['data']['product']['id'] ?? null;
    }
    if (!$tuma_id) {
        return array('success' => false, 'created' => $created, 'message' => 'Tuma API did not return a product ID.');
    }

    $product->update_meta_data('_tuma_product_id', $tuma_id);
    $product->update_meta_data('_tuma_last_sync', current_time('mysql'));
    if ($is_variable) {
        $product->update_meta_data('_tuma_has_variants', 'yes');
    }
    $product->save_meta_data();

    if ($is_variable) {
        foreach (($response['body']['data']['product']['variants'] ?? array()) as $pos_variant) {
            $variant_sku = isset($pos_variant['sku']) ? (string) $pos_variant['sku'] : '';
            if ($variant_sku !== '' && isset($woo_variations[$variant_sku]) && !empty($pos_variant['id'])) {
                $woo_variations[$variant_sku]->update_meta_data('_tuma_variant_id', $pos_variant['id']);
                $woo_variations[$variant_sku]->update_meta_data('_tuma_last_sync', current_time('mysql'));
                $woo_variations[$variant_sku]->save_meta_data();
            }
        }
    }

    return array('success' => true, 'created' => $created, 'tuma_id' => $tuma_id);
}

function tuma_generated_sku($product_id) {
    return 'WC-' . strtoupper(substr(md5(home_url('/')), 0, 8)) . '-' . absint($product_id);
}

function tuma_find_pos_product_by_sku($token, $sku) {
    $response = wp_remote_get(add_query_arg(array('search' => $sku, 'limit' => 100), 'https://api.tuma.co.ke/products'), array(
        'headers' => array('Authorization' => 'Bearer ' . $token),
        'timeout' => 30,
    ));
    if (is_wp_error($response)) {
        return false;
    }
    $body = json_decode(wp_remote_retrieve_body($response), true);
    foreach (($body['data']['products'] ?? array()) as $item) {
        if (empty($item['is_variant']) && isset($item['sku']) && (string) $item['sku'] === (string) $sku) {
            return $item;
        }
    }
    return false;
}

function tuma_pos_api_request($url, $token, array $payload, $method) {
    $response = wp_remote_request($url, array(
        'method'  => $method,
        'headers' => array(
            'Authorization' => 'Bearer ' . $token,
            'Content-Type'  => 'application/json',
            'Accept'        => 'application/json',
        ),
        'body'    => wp_json_encode($payload),
        'timeout' => 45,
    ));
    if (is_wp_error($response)) {
        return array('success' => false, 'message' => $response->get_error_message(), 'body' => array());
    }
    $body = json_decode(wp_remote_retrieve_body($response), true);
    $status = wp_remote_retrieve_response_code($response);
    return array(
        'success' => $status >= 200 && $status < 300 && !empty($body['success']),
        'message' => $body['message'] ?? ('Tuma API returned HTTP ' . $status),
        'body'    => is_array($body) ? $body : array(),
        'status'  => $status,
    );
}

/**
 * Find an exact POS variant by SKU. GET /products returns variants as flattened
 * rows, including their parent_product_id.
 */
function tuma_find_pos_variant_by_sku($token, $sku) {
    if ($sku === '') {
        return false;
    }
    $response = wp_remote_get(add_query_arg(array('search' => $sku, 'limit' => 100), 'https://api.tuma.co.ke/products'), array(
        'headers' => array('Authorization' => 'Bearer ' . $token),
        'timeout' => 30,
    ));
    if (is_wp_error($response)) {
        return false;
    }
    $body = json_decode(wp_remote_retrieve_body($response), true);
    foreach (($body['data']['products'] ?? array()) as $item) {
        if (!empty($item['is_variant']) && isset($item['sku']) && (string) $item['sku'] === (string) $sku) {
            return $item;
        }
    }
    return false;
}

/**
 * Queue POS stock deductions for orders paid outside the Tuma POS Sales API.
 * The Sales API already manages its own stock, so those orders are excluded.
 */
add_action('woocommerce_payment_complete', 'tuma_queue_external_order_stock_sync', 20, 1);
add_action('woocommerce_order_status_processing', 'tuma_queue_external_order_stock_sync', 20, 1);
add_action('woocommerce_order_status_completed', 'tuma_queue_external_order_stock_sync', 20, 1);
add_action('tuma_sync_external_order_stock', 'tuma_sync_external_order_stock', 10, 1);

function tuma_order_stock_managed_by_pos_sale($order) {
    if ($order->get_meta('_tuma_pos_stock_managed') === 'yes') {
        return true;
    }
    $result_code = $order->get_meta('_tuma_result_code');
    return $order->get_meta('_tuma_pos_sync') === 'yes' && $result_code !== '' && intval($result_code) === 0;
}

function tuma_queue_external_order_stock_sync($order_id) {
    $settings = get_option('woocommerce_tuma_payments_settings', array());
    if (empty($settings['enable_pos_sync']) || $settings['enable_pos_sync'] !== 'yes') {
        return;
    }
    $order = wc_get_order(absint($order_id));
    if (!$order || $order->get_meta('_tuma_external_stock_synced') === 'yes') {
        return;
    }
    if (tuma_order_stock_managed_by_pos_sale($order)) {
        return;
    }
    if (!$order->is_paid() && !in_array($order->get_status(), array('processing', 'completed'), true)) {
        return;
    }
    tuma_schedule_external_order_stock_sync($order->get_id(), 5);
}

function tuma_schedule_external_order_stock_sync($order_id, $delay = 300) {
    $args = array(absint($order_id));
    $timestamp = time() + max(1, absint($delay));
    if (function_exists('as_schedule_single_action')) {
        if (!function_exists('as_has_scheduled_action') || !as_has_scheduled_action('tuma_sync_external_order_stock', $args, 'tuma-payments')) {
            as_schedule_single_action($timestamp, 'tuma_sync_external_order_stock', $args, 'tuma-payments');
        }
    } elseif (!wp_next_scheduled('tuma_sync_external_order_stock', $args)) {
        wp_schedule_single_event($timestamp, 'tuma_sync_external_order_stock', $args);
    }
}

function tuma_external_order_stock_target($item, $token) {
    $product = $item->get_product();
    if (!$product) {
        return array('success' => false, 'message' => 'WooCommerce product no longer exists.');
    }

    if ($product->is_type('variation')) {
        $parent = wc_get_product($product->get_parent_id());
        $parent_tuma_id = $parent ? $parent->get_meta('_tuma_product_id') : '';
        $variant_tuma_id = $product->get_meta('_tuma_variant_id');

        if (!$variant_tuma_id) {
            $matched = tuma_find_pos_variant_by_sku($token, trim((string) $product->get_sku()));
            if ($matched) {
                $variant_tuma_id = $matched['id'] ?? '';
                $parent_tuma_id = $parent_tuma_id ?: ($matched['parent_product_id'] ?? '');
                if ($variant_tuma_id) {
                    $product->update_meta_data('_tuma_variant_id', $variant_tuma_id);
                    $product->save_meta_data();
                }
                if ($parent && $parent_tuma_id && !$parent->get_meta('_tuma_product_id')) {
                    $parent->update_meta_data('_tuma_product_id', $parent_tuma_id);
                    $parent->save_meta_data();
                }
            }
        }
        if (!$variant_tuma_id) {
            return array('success' => false, 'message' => 'Variation is not linked to a Tuma POS variant.');
        }
        if ($parent_tuma_id) {
            return array('success' => true, 'product_id' => $parent_tuma_id, 'product_variant_id' => $variant_tuma_id);
        }
        return array('success' => true, 'product_id' => $variant_tuma_id);
    }

    $tuma_id = $product->get_meta('_tuma_product_id');
    if (!$tuma_id) {
        $matched = tuma_find_pos_product_by_sku($token, trim((string) $product->get_sku()));
        if ($matched) {
            $tuma_id = $matched['id'] ?? '';
            if ($tuma_id) {
                $product->update_meta_data('_tuma_product_id', $tuma_id);
                $product->save_meta_data();
            }
        }
    }
    return $tuma_id
        ? array('success' => true, 'product_id' => $tuma_id)
        : array('success' => false, 'message' => 'Product is not linked to Tuma POS.');
}

/**
 * Deduct POS inventory once per WooCommerce order line. API references make a
 * partial retry safe even if WordPress failed before saving the local marker.
 */
function tuma_sync_external_order_stock($order_id) {
    $order = wc_get_order(absint($order_id));
    $settings = get_option('woocommerce_tuma_payments_settings', array());
    if (!$order || empty($settings['enable_pos_sync']) || $settings['enable_pos_sync'] !== 'yes') {
        return;
    }
    if ($order->get_meta('_tuma_external_stock_synced') === 'yes' || tuma_order_stock_managed_by_pos_sale($order)) {
        return;
    }
    if (!$order->is_paid() && !in_array($order->get_status(), array('processing', 'completed'), true)) {
        return;
    }

    $lock_key = 'tuma_stock_sync_lock_' . $order->get_id();
    if (get_transient($lock_key)) {
        return;
    }
    set_transient($lock_key, 1, 2 * MINUTE_IN_SECONDS);

    $token = tuma_get_api_token();
    $errors = array();
    if (!$token) {
        $errors[] = 'Authentication failed.';
    } else {
        $site_key = substr(md5(home_url('/')), 0, 8);
        $gateway = $order->get_payment_method_title() ?: 'manual payment';
        foreach ($order->get_items('line_item') as $item_id => $item) {
            if ($item->get_meta('_tuma_pos_stock_adjusted') === 'yes') {
                continue;
            }
            $target = tuma_external_order_stock_target($item, $token);
            if (empty($target['success'])) {
                $errors[] = $item->get_name() . ': ' . ($target['message'] ?? 'Product mapping failed.');
                continue;
            }
            $reference = sprintf('wc-%s-%d-%d', $site_key, $order->get_id(), $item_id);
            $payload = array(
                'product_id'       => $target['product_id'],
                'adjustment_type'  => 'subtraction',
                'quantity'         => max(1, absint($item->get_quantity())),
                'reason'           => sprintf('WooCommerce order #%s completed via %s', $order->get_order_number(), $gateway),
                'reference_number' => $reference,
            );
            if (!empty($target['product_variant_id'])) {
                $payload['product_variant_id'] = $target['product_variant_id'];
            }
            $response = tuma_pos_api_request('https://api.tuma.co.ke/stock-adjustments', $token, $payload, 'POST');
            if (!$response['success']) {
                if (isset($response['status']) && intval($response['status']) === 401) {
                    delete_transient('tuma_api_token');
                }
                $errors[] = $item->get_name() . ': ' . $response['message'];
                continue;
            }
            $item->update_meta_data('_tuma_pos_stock_adjusted', 'yes');
            $item->update_meta_data('_tuma_pos_stock_adjustment_reference', $reference);
            $item->save();
        }
    }

    delete_transient($lock_key);
    if (!$errors) {
        $order->update_meta_data('_tuma_external_stock_synced', 'yes');
        $order->update_meta_data('_tuma_external_stock_synced_at', current_time('mysql'));
        $order->delete_meta_data('_tuma_external_stock_sync_error');
        $order->save();
        $order->add_order_note('Tuma POS stock adjusted for this external/manual WooCommerce payment.');
        return;
    }

    $attempts = absint($order->get_meta('_tuma_external_stock_sync_attempts')) + 1;
    $order->update_meta_data('_tuma_external_stock_sync_attempts', $attempts);
    $order->update_meta_data('_tuma_external_stock_sync_error', implode(' | ', array_slice($errors, 0, 10)));
    $order->save();
    error_log('Tuma external order stock sync failed for order ' . $order->get_id() . ': ' . implode(' | ', $errors));
    if ($attempts < 12) {
        tuma_schedule_external_order_stock_sync($order->get_id(), 5 * MINUTE_IN_SECONDS);
    } elseif ($order->get_meta('_tuma_external_stock_sync_failed_noted') !== 'yes') {
        $order->add_order_note('Tuma POS stock sync failed after 12 attempts: ' . implode(' | ', array_slice($errors, 0, 3)));
        $order->update_meta_data('_tuma_external_stock_sync_failed_noted', 'yes');
        $order->save();
    }
}

// Configurable stock/product sync (15-60 minutes, default 30).
add_filter('cron_schedules', 'tuma_add_product_sync_cron_schedule');
function tuma_add_product_sync_cron_schedule($schedules) {
    $minutes = tuma_product_sync_interval_minutes();
    $schedules['tuma_product_sync_custom'] = array(
        'interval' => $minutes * MINUTE_IN_SECONDS,
        'display'  => sprintf('Every %d minutes (Tuma product sync)', $minutes),
    );
    return $schedules;
}

function tuma_product_sync_interval_minutes() {
    $settings = get_option('woocommerce_tuma_payments_settings', array());
    $minutes = isset($settings['product_sync_interval']) ? absint($settings['product_sync_interval']) : 30;
    return max(15, min(60, $minutes ?: 30));
}

register_activation_hook(__FILE__, 'tuma_schedule_product_sync');
function tuma_schedule_product_sync() {
    tuma_reschedule_product_sync();
}

function tuma_reschedule_product_sync() {
    wp_clear_scheduled_hook('tuma_hourly_product_sync_event');
    $settings = get_option('woocommerce_tuma_payments_settings', array());
    if (isset($settings['enable_product_sync']) && $settings['enable_product_sync'] === 'yes') {
        wp_schedule_event(time() + MINUTE_IN_SECONDS, 'tuma_product_sync_custom', 'tuma_hourly_product_sync_event');
    }
}

// Migrates existing hourly schedules and restores a missing schedule after updates.
add_action('init', 'tuma_ensure_product_sync_schedule');
function tuma_ensure_product_sync_schedule() {
    $settings = get_option('woocommerce_tuma_payments_settings', array());
    $enabled = isset($settings['enable_product_sync']) && $settings['enable_product_sync'] === 'yes';
    $scheduled = wp_next_scheduled('tuma_hourly_product_sync_event');
    $schedule = $scheduled ? wp_get_schedule('tuma_hourly_product_sync_event') : false;

    if ($enabled && (!$scheduled || $schedule !== 'tuma_product_sync_custom')) {
        tuma_reschedule_product_sync();
    } elseif (!$enabled && $scheduled) {
        wp_clear_scheduled_hook('tuma_hourly_product_sync_event');
    }
}

register_deactivation_hook(__FILE__, 'tuma_clear_product_sync_schedule');
function tuma_clear_product_sync_schedule() {
    wp_clear_scheduled_hook('tuma_hourly_product_sync_event');
}

add_action('tuma_hourly_product_sync_event', 'tuma_scheduled_product_sync');
function tuma_scheduled_product_sync() {
    $settings = get_option('woocommerce_tuma_payments_settings', array());
    
    // Only sync if product sync is enabled
    if (isset($settings['enable_product_sync']) && $settings['enable_product_sync'] === 'yes') {
        tuma_sync_products_from_pos();
    }
}

/**
 * Get Tuma API token using gateway settings
 */
function tuma_get_api_token() {
    $settings = get_option('woocommerce_tuma_payments_settings', array());
    
    $email = isset($settings['api_email']) ? $settings['api_email'] : '';
    $api_key = isset($settings['api_key']) ? $settings['api_key'] : '';
    
    if (empty($email) || empty($api_key)) {
        return false;
    }
    
    // Check for cached token
    $token = get_transient('tuma_api_token');
    if ($token) {
        return $token;
    }
    
    $response = wp_remote_post('https://api.tuma.co.ke/auth/token', array(
        'body' => json_encode(array(
            'email'   => $email,
            'api_key' => $api_key
        )),
        'headers' => array('Content-Type' => 'application/json'),
        'timeout' => 20,
    ));
    
    if (is_wp_error($response)) {
        error_log('Tuma API auth error: ' . $response->get_error_message());
        return false;
    }
    
    $data = json_decode(wp_remote_retrieve_body($response), true);
    
    if (!empty($data['data']['token'])) {
        set_transient('tuma_api_token', $data['data']['token'], 3500);
        return $data['data']['token'];
    }
    
    return false;
}

/**
 * Sync products from Tuma POS to WooCommerce
 */
function tuma_sync_products_from_pos() {
    $token = tuma_get_api_token();
    
    if (!$token) {
        return array(
            'success' => false,
            'message' => 'Failed to authenticate with Tuma API. Check your credentials.'
        );
    }
    
    $page = 1;
    $has_next = true;
    $synced = 0;
    $created = 0;
    $updated = 0;
    $errors = array();
    
    while ($has_next) {
        $response = wp_remote_get(
            add_query_arg(array('page' => $page, 'limit' => 100), 'https://api.tuma.co.ke/products'),
            array(
                'headers' => array(
                    'Authorization' => 'Bearer ' . $token,
                ),
                'timeout' => 45,
            )
        );
        
        if (is_wp_error($response)) {
            $errors[] = 'API request failed: ' . $response->get_error_message();
            break;
        }
        
        $results = json_decode(wp_remote_retrieve_body($response), true);
        $status_code = wp_remote_retrieve_response_code($response);
        if ($status_code < 200 || $status_code >= 300) {
            return array(
                'success' => false,
                'message' => isset($results['message']) ? $results['message'] : 'Tuma API returned HTTP ' . $status_code,
                'synced' => $synced,
                'created' => $created,
                'updated' => $updated,
                'errors' => $errors,
            );
        }
        
        if (empty($results['data']['products'])) {
            break;
        }
        
        foreach ($results['data']['products'] as $item) {
            try {
                // Skip inactive products
                if (isset($item['is_active']) && !$item['is_active']) {
                    continue;
                }
                
                // Check if product has variants
                $has_variants = !empty($item['has_variants']) && !empty($item['variants']);
                
                if ($has_variants) {
                    // Handle variable product
                    $sync_result = tuma_sync_variable_product($item, $token);
                    if ($sync_result['success']) {
                        if ($sync_result['is_new']) {
                            $created++;
                        } else {
                            $updated++;
                        }
                        $synced++;
                    } else {
                        $errors[] = $sync_result['error'];
                    }
                } else {
                    // Handle simple product
                    $product_id = wc_get_product_id_by_sku($item['sku']);
                    $is_new = false;
                    
                    if ($product_id) {
                        $product = wc_get_product($product_id);
                        $updated++;
                    } else {
                        $product = new WC_Product_Simple();
                        $product->set_sku($item['sku']);
                        $is_new = true;
                        $created++;
                    }
                    
                    // Update product data
                    $product->set_name($item['name']);
                    $product->set_regular_price($item['price']);
                    
                    if (!empty($item['description'])) {
                        $product->set_description($item['description']);
                    }
                    
                    $product->set_manage_stock(true);
                    $product->set_stock_quantity($item['stock']);
                    $product->set_stock_status($item['stock'] > 0 ? 'instock' : 'outofstock');
                    $product->set_status('publish');
                    
                    // Store Tuma product ID for POS sync
                    $product->update_meta_data('_tuma_product_id', $item['id']);
                    $product->update_meta_data('_tuma_last_sync', current_time('mysql'));
                    
                    $saved_id = $product->save();
                    
                    // Download and set product image if available
                    if (!empty($item['image_url']) && $saved_id) {
                        $image_id = tuma_download_product_image($item['image_url'], $item['name']);
                        if ($image_id) {
                            set_post_thumbnail($saved_id, $image_id);
                        }
                    }
                    
                    $synced++;
                }
                
            } catch (Exception $e) {
                $errors[] = 'Error syncing product ' . ($item['sku'] ?? $item['name']) . ': ' . $e->getMessage();
                error_log('Tuma product sync error: ' . $e->getMessage());
            }
        }
        
        $has_next = isset($results['data']['pagination']['has_next']) ? $results['data']['pagination']['has_next'] : false;
        $page++;
        
        // Prevent timeout on large catalogs
        if ($page > 20) {
            break;
        }
    }
    
    // Log sync completion
    error_log(sprintf('Tuma product sync completed: %d synced, %d created, %d updated', $synced, $created, $updated));
    
    return array(
        'success' => true,
        'synced'  => $synced,
        'created' => $created,
        'updated' => $updated,
        'errors'  => $errors,
    );
}

/**
 * Sync a variable product with variants from Tuma POS to WooCommerce
 */
function tuma_sync_variable_product($item, $token) {
    try {
        // Find existing product by SKU or Tuma ID
        $product_id = null;
        
        if (!empty($item['sku'])) {
            $product_id = wc_get_product_id_by_sku($item['sku']);
        }
        
        // Also check by Tuma product ID
        if (!$product_id) {
            global $wpdb;
            $product_id = $wpdb->get_var($wpdb->prepare("
                SELECT post_id FROM $wpdb->postmeta
                WHERE meta_key = '_tuma_product_id'
                AND meta_value = %s
                LIMIT 1
            ", $item['id']));
        }
        
        $is_new = false;
        
        if ($product_id) {
            $product = wc_get_product($product_id);
            // If existing product is simple, we need to convert it to variable
            if ($product && !$product->is_type('variable')) {
                // Delete the simple product and create variable
                wp_delete_post($product_id, true);
                $product = new WC_Product_Variable();
                $is_new = true;
            } elseif (!$product) {
                $product = new WC_Product_Variable();
                $is_new = true;
            }
        } else {
            $product = new WC_Product_Variable();
            $is_new = true;
        }
        
        // Set basic product data
        $product->set_name($item['name']);
        if (!empty($item['sku'])) {
            $product->set_sku($item['sku']);
        }
        if (!empty($item['description'])) {
            $product->set_description($item['description']);
        }
        $product->set_status('publish');
        $product->set_catalog_visibility('visible');
        
        // Store Tuma product ID
        $product->update_meta_data('_tuma_product_id', $item['id']);
        $product->update_meta_data('_tuma_last_sync', current_time('mysql'));
        $product->update_meta_data('_tuma_has_variants', 'yes');
        
        // Save the parent product first
        $parent_id = $product->save();
        
        // Parse variation details to create attributes
        $attributes = array();
        $variation_data = array();
        
        foreach ($item['variants'] as $variant) {
            // Parse variation_details string like "Color:Red, Size:Large"
            $variant_attributes = array();
            if (!empty($variant['variation_details'])) {
                $details = explode(', ', $variant['variation_details']);
                foreach ($details as $detail) {
                    $parts = explode(':', $detail, 2);
                    if (count($parts) === 2) {
                        $attr_name = trim($parts[0]);
                        $attr_value = trim($parts[1]);
                        
                        // Build attributes array
                        if (!isset($attributes[$attr_name])) {
                            $attributes[$attr_name] = array();
                        }
                        if (!in_array($attr_value, $attributes[$attr_name])) {
                            $attributes[$attr_name][] = $attr_value;
                        }
                        
                        $variant_attributes[$attr_name] = $attr_value;
                    }
                }
            }
            
            $variation_data[] = array(
                'tuma_variant_id' => $variant['id'],
                'sku' => $variant['sku'] ?? '',
                'price' => $variant['price'] ?? $item['price'],
                'stock' => $variant['stock'] ?? 0,
                'attributes' => $variant_attributes,
            );
        }
        
        // Create/update product attributes
        $product_attributes = array();
        $position = 0;
        
        foreach ($attributes as $attr_name => $attr_values) {
            $attribute = new WC_Product_Attribute();
            $attribute->set_name($attr_name);
            $attribute->set_options($attr_values);
            $attribute->set_position($position);
            $attribute->set_visible(true);
            $attribute->set_variation(true);
            
            $product_attributes[] = $attribute;
            $position++;
        }
        
        $product->set_attributes($product_attributes);
        $product->save();
        
        // Get existing variations
        $existing_variations = $product->get_children();
        $processed_variation_ids = array();
        
        // Create/update variations
        foreach ($variation_data as $var_data) {
            $variation_id = null;
            
            // Try to find existing variation by SKU
            if (!empty($var_data['sku'])) {
                $variation_id = wc_get_product_id_by_sku($var_data['sku']);
            }
            
            // Or by Tuma variant ID
            if (!$variation_id) {
                global $wpdb;
                $variation_id = $wpdb->get_var($wpdb->prepare("
                    SELECT post_id FROM $wpdb->postmeta
                    WHERE meta_key = '_tuma_variant_id'
                    AND meta_value = %s
                    LIMIT 1
                ", $var_data['tuma_variant_id']));
            }
            
            if ($variation_id && in_array($variation_id, $existing_variations)) {
                $variation = wc_get_product($variation_id);
            } else {
                $variation = new WC_Product_Variation();
                $variation->set_parent_id($parent_id);
            }
            
            if (!empty($var_data['sku'])) {
                $variation->set_sku($var_data['sku']);
            }
            $variation->set_regular_price($var_data['price']);
            $variation->set_manage_stock(true);
            $variation->set_stock_quantity($var_data['stock']);
            $variation->set_stock_status($var_data['stock'] > 0 ? 'instock' : 'outofstock');
            $variation->set_status('publish');
            
            // Set variation attributes
            $var_attributes = array();
            foreach ($var_data['attributes'] as $attr_name => $attr_value) {
                $var_attributes[sanitize_title($attr_name)] = $attr_value;
            }
            $variation->set_attributes($var_attributes);
            
            // Store Tuma variant ID
            $variation->update_meta_data('_tuma_variant_id', $var_data['tuma_variant_id']);
            $variation->update_meta_data('_tuma_last_sync', current_time('mysql'));
            
            $saved_var_id = $variation->save();
            $processed_variation_ids[] = $saved_var_id;
        }
        
        // Delete variations that no longer exist in Tuma
        foreach ($existing_variations as $existing_var_id) {
            if (!in_array($existing_var_id, $processed_variation_ids)) {
                wp_delete_post($existing_var_id, true);
            }
        }
        
        // Sync data store to update variation data
        WC_Product_Variable::sync($parent_id);
        
        // Download and set product image if available
        if (!empty($item['image_url'])) {
            $image_id = tuma_download_product_image($item['image_url'], $item['name']);
            if ($image_id) {
                set_post_thumbnail($parent_id, $image_id);
            }
        }
        
        return array(
            'success' => true,
            'is_new' => $is_new,
            'product_id' => $parent_id,
        );
        
    } catch (Exception $e) {
        error_log('Tuma variable product sync error: ' . $e->getMessage());
        return array(
            'success' => false,
            'error' => 'Error syncing variable product ' . $item['name'] . ': ' . $e->getMessage(),
        );
    }
}

/**
 * Download and save product image
 */
function tuma_download_product_image($url, $name) {
    require_once(ABSPATH . 'wp-admin/includes/media.php');
    require_once(ABSPATH . 'wp-admin/includes/file.php');
    require_once(ABSPATH . 'wp-admin/includes/image.php');
    
    // Fix relative URLs
    if (!preg_match('/^https?:\/\//', $url)) {
        $url = 'https://api.tuma.co.ke' . $url;
    }
    
    // Check for existing image
    global $wpdb;
    $existing_id = $wpdb->get_var($wpdb->prepare("
        SELECT post_id FROM $wpdb->postmeta
        WHERE meta_key = '_tuma_image_url'
        AND meta_value = %s
        LIMIT 1
    ", $url));
    
    if ($existing_id) {
        return intval($existing_id);
    }
    
    // Fetch image
    $response = wp_remote_get($url, array(
        'timeout' => 30,
        'headers' => array('User-Agent' => 'Mozilla/5.0'),
    ));
    
    if (is_wp_error($response)) {
        error_log('Tuma image download failed: ' . $response->get_error_message());
        return false;
    }
    
    $body = wp_remote_retrieve_body($response);
    
    // Detect invalid response (HTML instead of image)
    if (strpos($body, '<html') !== false || empty($body)) {
        return false;
    }
    
    $tmp = wp_tempnam($url);
    file_put_contents($tmp, $body);
    
    // Handle filename
    $decoded_url = urldecode($url);
    $path = parse_url($decoded_url, PHP_URL_PATH);
    $filename = basename($path);
    
    if (!$filename || strpos($filename, '.') === false) {
        $filename = sanitize_title($name) . '.jpg';
    }
    
    $file_array = array(
        'name'     => sanitize_file_name($filename),
        'tmp_name' => $tmp
    );
    
    $id = media_handle_sideload($file_array, 0);
    
    if (is_wp_error($id)) {
        error_log('Tuma media upload failed: ' . $id->get_error_message());
        @unlink($tmp);
        return false;
    }
    
    update_post_meta($id, '_tuma_image_url', $url);
    
    return $id;
}

// Add POS sync status column to products list
add_filter('manage_edit-product_columns', 'tuma_add_product_sync_column');
function tuma_add_product_sync_column($columns) {
    $columns['tuma_sync'] = 'POS Sync';
    return $columns;
}

add_action('manage_product_posts_custom_column', 'tuma_product_sync_column_content', 10, 2);
function tuma_product_sync_column_content($column, $post_id) {
    if ($column === 'tuma_sync') {
        $product = wc_get_product($post_id);
        if ($product) {
            $tuma_id = $product->get_meta('_tuma_product_id');
            $last_sync = $product->get_meta('_tuma_last_sync');
            $has_variants = $product->get_meta('_tuma_has_variants');
            
            if ($tuma_id) {
                echo '<span style="color: green;">✓ Synced</span>';
                if ($has_variants === 'yes') {
                    echo '<br><small style="color: #0073aa;">Variable Product</small>';
                }
                if ($last_sync) {
                    echo '<br><small>' . esc_html($last_sync) . '</small>';
                }
            } else {
                // Check if this is a variation
                if ($product->is_type('variation')) {
                    $tuma_variant_id = $product->get_meta('_tuma_variant_id');
                    if ($tuma_variant_id) {
                        echo '<span style="color: green;">✓ Variant</span>';
                    } else {
                        echo '<span style="color: #999;">Not synced</span>';
                    }
                } else {
                    echo '<span style="color: #999;">Not synced</span>';
                }
            }
        }
    }
}
