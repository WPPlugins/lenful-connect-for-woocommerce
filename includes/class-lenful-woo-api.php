<?php
/** Server-side Lenful Seller API client. Secrets must never reach browser JS or logs. */
defined('ABSPATH') || exit;

final class Lenful_Woo_Api {
    const OPTION = 'lenful_woo_settings';
    const BASE_URL = 'https://seller-v8.lenful.com';

    public static function settings() {
        $defaults = array(
            'base_url' => self::BASE_URL, 'key_encrypted' => '', 'store_id' => '',
            'auto_enabled' => false, 'only_paid' => true, 'statuses' => array('processing', 'completed'),
            'lookback_days' => 30, 'batch_size' => 10, 'min_total' => 0,
        );
        $s = wp_parse_args((array) get_option(self::OPTION, array()), $defaults);
        // base_url luôn dùng giá trị cố định, bỏ qua giá trị cũ nếu có
        $s['base_url'] = self::BASE_URL;
        return $s;
    }

    public static function encrypt($plaintext) {
        if (!function_exists('openssl_encrypt') || !function_exists('random_bytes')) {
            return new WP_Error('openssl_required', __('OpenSSL is required to store the API key securely.', 'lenful-connect-for-woocommerce'));
        }
        $key = hash('sha256', wp_salt('auth') . wp_salt('secure_auth'), true);
        $nonce = random_bytes(12);
        $tag = '';
        $encrypted = openssl_encrypt($plaintext, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $nonce, $tag);
        return $encrypted === false ? new WP_Error('encrypt_failed', 'Unable to encrypt API key.') : 'v1:' . base64_encode($nonce . $tag . $encrypted);
    }

    public static function decrypt($stored) {
        if (!is_string($stored) || strpos($stored, 'v1:') !== 0 || !function_exists('openssl_decrypt')) {
            return '';
        }
        $raw = base64_decode(substr($stored, 3), true);
        if (!is_string($raw) || strlen($raw) < 29) {
            return '';
        }
        $key = hash('sha256', wp_salt('auth') . wp_salt('secure_auth'), true);
        $plain = openssl_decrypt(substr($raw, 28), 'aes-256-gcm', $key, OPENSSL_RAW_DATA, substr($raw, 0, 12), substr($raw, 12, 16));
        return is_string($plain) ? $plain : '';
    }

    public static function configured() {
        $s = self::settings();
        return !empty($s['base_url']) && self::decrypt($s['key_encrypted']) !== '' && !empty($s['store_id']);
    }

    public static function endpoint($path) {
        $s = self::settings();
        $base = rtrim((string) $s['base_url'], '/');
        if (strpos($base, 'https://') !== 0) {
            return new WP_Error('invalid_url', 'Lenful API URL must use HTTPS.');
        }
        $url = $base . '/api/public/v1/' . ltrim($path, '/');
        // wp_http_validate_url() rejects loopback/internal SSRF destinations and unsafe URLs.
        if (!wp_http_validate_url($url)) {
            return new WP_Error('unsafe_url', 'Lenful API URL is invalid or points to a private host.');
        }
        return $url;
    }

    public static function call($method, $path, $body = null) {
        // Consent gate for EVERY request to Lenful: before a destination store is chosen only the store list (used by
        // "Test connection" / the Settings page once the administrator has saved an API key) may be requested. Everything
        // else (sending orders, status, tracking) needs a complete connection (key + store).
        if (ltrim((string) $path, '/') !== 'stores' && !self::configured()) {
            return new WP_Error('not_connected', 'Please configure the API key and destination store.');
        }
        $url = self::endpoint($path);
        if (is_wp_error($url)) {
            return $url;
        }
        $s = self::settings();
        $secret = self::decrypt($s['key_encrypted']);
        if ($secret === '') {
            return new WP_Error('missing_key', 'Save a valid API key in Settings first.');
        }
        $args = array(
            'method' => strtoupper($method), 'timeout' => 20, 'redirection' => 0,
            'sslverify' => true,
            'headers' => array('Authorization' => 'Bearer ' . $secret, 'Accept' => 'application/json'),
        );
        if (null !== $body) {
            $args['headers']['Content-Type'] = 'application/json; charset=utf-8';
            $args['body'] = wp_json_encode($body);
        }
        $response = wp_safe_remote_request($url, $args);
        if (is_wp_error($response)) {
            return new WP_Error('connection_failed', 'Could not reach Lenful. Check the API URL and SSL connection.');
        }
        $code = (int) wp_remote_retrieve_response_code($response);
        $payload = json_decode(wp_remote_retrieve_body($response), true);
        if ($code < 200 || $code >= 300 || !is_array($payload) || empty($payload['success'])) {
            $msg = is_array($payload) && isset($payload['message']) ? sanitize_text_field((string) $payload['message']) : 'Unexpected API response';
            return new WP_Error('lenful_api_' . $code, sprintf('Lenful API (%d): %s', $code, $msg));
        }
        return isset($payload['data']) && is_array($payload['data']) ? $payload['data'] : array();
    }

    public static function stores() {
        $stored = get_transient('lenful_woo_stores');
        if (is_array($stored)) {
            return $stored;
        }
        $result = self::call('GET', 'stores');
        if (is_wp_error($result)) {
            return $result;
        }
        $items = isset($result['items']) && is_array($result['items']) ? $result['items'] : array();
        set_transient('lenful_woo_stores', $items, 5 * MINUTE_IN_SECONDS);
        return $items;
    }

    public static function shop_id() {
        $value = get_option('lenful_woo_source_shop_id', '');
        if (!is_string($value) || $value === '') {
            // Immutable identity across URL/domain changes; retained on deactivation.
            $value = 'woo-' . str_replace('-', '', wp_generate_uuid4());
            add_option('lenful_woo_source_shop_id', $value, '', false);
        }
        return $value;
    }

    private static function limit($value, $limit) {
        return function_exists('mb_substr') ? mb_substr((string) $value, 0, $limit) : substr((string) $value, 0, $limit);
    }

    public static function intake_payload($order) {
        $name = trim($order->get_shipping_first_name() . ' ' . $order->get_shipping_last_name());
        if ($name === '') {
            $name = trim($order->get_billing_first_name() . ' ' . $order->get_billing_last_name());
        }
        $address = array(
            'name' => self::limit($name, 200),
            'line1' => self::limit($order->get_shipping_address_1() ?: $order->get_billing_address_1(), 100),
            'line2' => self::limit($order->get_shipping_address_2() ?: $order->get_billing_address_2(), 100),
            'city' => self::limit($order->get_shipping_city() ?: $order->get_billing_city(), 100),
            'state_code' => self::limit($order->get_shipping_state() ?: $order->get_billing_state(), 100),
            'postal' => self::limit($order->get_shipping_postcode() ?: $order->get_billing_postcode(), 32),
            'country_code' => strtoupper($order->get_shipping_country() ?: $order->get_billing_country()),
            'phone' => self::limit($order->get_shipping_phone() ?: $order->get_billing_phone(), 40),
        );
        if (!$address['name'] || !$address['line1'] || !$address['city'] || !preg_match('/^[A-Z]{2}$/', $address['country_code'])) {
            return new WP_Error('missing_address', 'The order is missing the recipient name, street, city or country required by Lenful.');
        }
        $lines = array();
        foreach ($order->get_items('line_item') as $line) {
            if (count($lines) >= 200) {
                return new WP_Error('too_many_items', 'Lenful supports at most 200 lines per imported order.');
            }
            $product = $line->get_product();
            $sku = $product ? $product->get_sku() : '';
            $lines[] = array(
                'sku' => self::limit((string) $sku, 128),
                'title' => self::limit($line->get_name(), 500),
                'quantity' => max(1, (int) $line->get_quantity()),
            );
        }
        if (!$lines) {
            return new WP_Error('empty_order', 'The order has no products to sync.');
        }
        $payload = array(
            'source_platform' => 'woocommerce',
            'source_shop_id' => self::shop_id(),
            'external_order_id' => (string) $order->get_id(),
            'shipping_address' => $address,
            'source_lines' => $lines,
            'items' => array(),
            'buyer_note' => self::limit((string) $order->get_customer_note(), 1000),
        );
        // Bằng chứng "cùng site" cho Lenful (chỉ để nhận ra cùng một đơn khi store Woo cũng được kết nối REST): URL đơn trong admin của CHÍNH site này.
        // Tuỳ chọn + tương thích ngược: thiếu/không phải https ⇒ bỏ qua và Lenful sẽ không gộp khoá (fail-closed).
        if (method_exists($order, 'get_edit_order_url')) {
            $order_url = (string) $order->get_edit_order_url();
            if (strpos($order_url, 'https://') === 0 && strlen($order_url) <= 2048) {
                $payload['order_url'] = $order_url;
            }
        }
        return $payload;
    }
}
