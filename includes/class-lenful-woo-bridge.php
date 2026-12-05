<?php
/** WooCommerce administration UI, manual sync, safe background sync and tracking/profit viewer. */
defined('ABSPATH') || exit;

final class Lenful_Woo_Bridge {
    const AUTO_HOOK = 'lenful_woo_auto_scan';
    const SINGLE_HOOK = 'lenful_woo_auto_single';
    /** Nonce action carried by the header "Refresh" link (GET `lf_refresh=1`); without a valid nonce the link is ignored. */
    const REFRESH_STATUS_NONCE = 'lenful_woo_refresh_status';
    /** Per-user one-shot flag (60 s) set by handle_refresh_link() and consumed by the next Orders page render. */
    const FORCE_REFRESH_TRANSIENT = 'lenful_woo_force_status_';

    public static function boot() {
        if (!class_exists('WooCommerce')) {
            add_action('admin_notices', static function () {
                if (current_user_can('activate_plugins')) {
                    echo '<div class="notice notice-warning"><p>Lenful Connect requires WooCommerce to be active.</p></div>';
                }
            });
            return;
        }
        add_action('admin_menu', array(__CLASS__, 'admin_menu'));
        add_action('admin_enqueue_scripts', array(__CLASS__, 'assets'));
        add_action('admin_post_lenful_woo_save', array(__CLASS__, 'save'));
        add_action('admin_post_lenful_woo_check', array(__CLASS__, 'check'));
        add_action('admin_post_lenful_woo_single', array(__CLASS__, 'single'));
        add_action('admin_post_lenful_woo_bulk', array(__CLASS__, 'bulk'));
        add_action('admin_post_lenful_woo_refresh', array(__CLASS__, 'refresh'));
        add_action('admin_init', array(__CLASS__, 'handle_refresh_link'));
        add_filter('cron_schedules', array(__CLASS__, 'cron_schedules'));
        add_action(self::AUTO_HOOK, array(__CLASS__, 'auto_scan'));
        add_action(self::SINGLE_HOOK, array(__CLASS__, 'auto_single'));
        add_action('woocommerce_payment_complete', array(__CLASS__, 'payment_completed'), 10, 1);
        add_action('woocommerce_order_status_changed', array(__CLASS__, 'status_changed'), 10, 3);
        add_action('init', array(__CLASS__, 'schedule'), 25);
    }

    public static function activate() {
        if (!get_option('lenful_woo_source_shop_id')) {
            add_option('lenful_woo_source_shop_id', 'woo-' . str_replace('-', '', wp_generate_uuid4()), '', false);
        }
    }

    public static function deactivate() {
        wp_clear_scheduled_hook(self::AUTO_HOOK);
        wp_clear_scheduled_hook(self::SINGLE_HOOK);
        if (function_exists('as_unschedule_all_actions')) {
            as_unschedule_all_actions(self::AUTO_HOOK, array(), 'lenful-woo');
            as_unschedule_all_actions(self::SINGLE_HOOK, array(), 'lenful-woo');
        }
    }

    public static function cron_schedules($schedules) {
        $schedules['lenful_five_minutes'] = array('interval' => 300, 'display' => 'Every five minutes');
        return $schedules;
    }

    public static function schedule() {
        if (function_exists('as_has_scheduled_action') && function_exists('as_schedule_recurring_action')) {
            if (!as_has_scheduled_action(self::AUTO_HOOK, array(), 'lenful-woo')) {
                as_schedule_recurring_action(time() + 60, 300, self::AUTO_HOOK, array(), 'lenful-woo', true);
            }
            wp_clear_scheduled_hook(self::AUTO_HOOK);
        } elseif (!wp_next_scheduled(self::AUTO_HOOK)) {
            wp_schedule_event(time() + 60, 'lenful_five_minutes', self::AUTO_HOOK);
        }
    }

    public static function payment_completed($order_id) {
        self::queue_order($order_id);
    }

    public static function status_changed($order_id, $old, $new) {
        unset($old, $new);
        self::queue_order($order_id);
    }

    private static function queue_order($order_id) {
        $config = Lenful_Woo_Api::settings();
        if (empty($config['auto_enabled']) || !Lenful_Woo_Api::configured()) {
            return;
        }
        $order = wc_get_order($order_id);
        if (!$order || !self::passes_auto_filter($order, $config)) {
            return;
        }
        if (function_exists('as_enqueue_async_action')) {
            as_enqueue_async_action(self::SINGLE_HOOK, array((int) $order_id), 'lenful-woo', true);
        } elseif (!wp_next_scheduled(self::SINGLE_HOOK, array((int) $order_id))) {
            wp_schedule_single_event(time() + 20, self::SINGLE_HOOK, array((int) $order_id));
        }
    }

    private static function passes_auto_filter($order, $config) {
        if (!empty($config['only_paid']) && !$order->is_paid()) {
            return false;
        }
        if (!in_array($order->get_status(), (array) $config['statuses'], true)) {
            return false;
        }
        if ((float) $order->get_total() < (float) $config['min_total']) {
            return false;
        }
        $created = $order->get_date_created();
        if (!$created || $created->getTimestamp() < (time() - (int) $config['lookback_days'] * DAY_IN_SECONDS)) {
            return false;
        }
        return true;
    }

    public static function auto_single($order_id) {
        $config = Lenful_Woo_Api::settings();
        if (empty($config['auto_enabled']) || !Lenful_Woo_Api::configured()) {
            return;
        }
        $order = wc_get_order((int) $order_id);
        if ($order && self::passes_auto_filter($order, $config)) {
            self::sync_order($order, true);
        }
    }

    public static function auto_scan() {
        if (!Lenful_Woo_Api::configured()) {
            return;
        }
        $config = Lenful_Woo_Api::settings();
        // ① INTAKE đơn mới — CHỈ khi bật auto-sync (hành vi cũ giữ nguyên). Tắt auto ⇒ KHÔNG đẩy đơn mới vào Lenful.
        if (!empty($config['auto_enabled']) && !get_transient('lenful_woo_scan_lock')) {
            set_transient('lenful_woo_scan_lock', 1, 4 * MINUTE_IN_SECONDS);
            try {
                $page = max(1, (int) get_option('lenful_woo_scan_page', 1));
                $limit = max(1, min(10, (int) $config['batch_size']));
                $orders = wc_get_orders(array(
                    'type' => 'shop_order', 'status' => (array) $config['statuses'],
                    'date_created' => '>' . (time() - (int) $config['lookback_days'] * DAY_IN_SECONDS),
                    'orderby' => 'date', 'order' => 'DESC', 'limit' => $limit,
                    'page' => $page, 'return' => 'objects',
                ));
                if (!$orders) {
                    update_option('lenful_woo_scan_page', 1, false);
                } else {
                    foreach ($orders as $order) {
                        if (self::passes_auto_filter($order, $config)) {
                            self::sync_order($order, true);
                        }
                    }
                    update_option('lenful_woo_scan_page', $page + 1, false);
                }
            } finally {
                delete_transient('lenful_woo_scan_lock');
            }
        }
        // ② REFRESH tracking cho đơn ĐÃ sync — chạy BẤT KỂ auto-sync bật/tắt (chỉ cập nhật đơn cũ, KHÔNG đẩy đơn mới).
        self::refresh_synced_tracking_batch($config);
    }

    /** Khoảng nghỉ tối thiểu giữa hai lần refresh tracking cùng một đơn — chống dội API khi cron chạy 5'/lần. */
    const TRACK_REFRESH_MIN_SECONDS = 1800; // 30 phút

    /**
     * **Làm mới tracking THẬT cho một lô nhỏ đơn đã sync** (độc lập với công tắc intake). Bị chặn trần nhiều lớp để
     * dù có 1000+ đơn Woo cũng không dội API: khoá job riêng + con trỏ trang + lô ≤5 + mỗi đơn tối thiểu 30'/lần.
     * Chỉ quét đơn CÓ `_lenful_inbox_id` thuộc ĐÚNG store đang cấu hình. `refresh_order` tự lo: chưa linked ⇒ chỉ
     * gọi status (phát hiện linked mới), KHÔNG gọi /trackings; đã linked ⇒ kéo tracking + events thật. Không data giả.
     */
    public static function refresh_synced_tracking_batch($config) {
        if (empty($config['store_id']) || get_transient('lenful_woo_track_lock')) {
            return;
        }
        set_transient('lenful_woo_track_lock', 1, 4 * MINUTE_IN_SECONDS);
        try {
            $page = max(1, (int) get_option('lenful_woo_track_page', 1));
            $orders = wc_get_orders(array(
                'type' => 'shop_order', 'limit' => 5, 'page' => $page,
                'orderby' => 'date', 'order' => 'DESC', 'return' => 'objects',
                // CHỈ đơn đã có inbox id đúng store (đơn đã sync) — không quét toàn bộ đơn Woo.
                'meta_query' => array(array('key' => '_lenful_store_id', 'value' => (string) $config['store_id'])),
            ));
            if (!$orders) {
                update_option('lenful_woo_track_page', 1, false);
                return;
            }
            $now = time();
            foreach ($orders as $order) {
                // Gác phạm vi NGAY trong vòng lặp — phòng khi `wc_get_orders` bỏ qua `meta_query` ở bản lưu CỔ ĐIỂN
                // (không HPOS): phải đúng store đang cấu hình + đã có inbox id TRƯỚC khi gọi API nào. Vẫn chặn 5/lần.
                if ((string) $order->get_meta('_lenful_store_id', true) !== (string) $config['store_id']
                    || !$order->get_meta('_lenful_inbox_id', true)) {
                    continue;
                }
                // Cooldown RIÊNG cho tracking (`_lenful_last_tracking_check_at`) — KHÔNG dùng dấu status-verify (bị
                // `status_for_orders` làm mới mỗi lần xem dashboard ⇒ sẽ bỏ đói refresh nền mãi) cũng không dùng dấu
                // last-refreshed. Đặt dấu trên MỌI lần thử (kể cả lỗi) để API sập cũng chỉ bị gọi lại sau 30 phút.
                // Nút "Sync tracking" tay đi THẲNG `refresh_order`, KHÔNG qua đây, nên luôn chạy ngay (bỏ qua cooldown).
                $checked = (int) strtotime((string) $order->get_meta('_lenful_last_tracking_check_at', true));
                if ($checked && ($now - $checked) < self::TRACK_REFRESH_MIN_SECONDS) {
                    continue;
                }
                $order->update_meta_data('_lenful_last_tracking_check_at', gmdate('c'));
                $result = self::refresh_order($order);
                if (is_wp_error($result)) {
                    // Lỗi API THẬT: refresh_order đã giữ nguyên cache cũ (return sớm). Ghi vết lỗi, KHÔNG báo thành công giả.
                    $order->update_meta_data('_lenful_last_tracking_error', sanitize_text_field($result->get_error_message()));
                } else {
                    $order->delete_meta_data('_lenful_last_tracking_error');
                }
                $order->save(); // luôn lưu để dấu cooldown bền kể cả khi refresh_order return sớm (vd mã linked lỗi)
            }
            update_option('lenful_woo_track_page', $page + 1, false);
        } finally {
            delete_transient('lenful_woo_track_lock');
        }
    }

    public static function sync_order($order, $automatic = false) {
        if (!Lenful_Woo_Api::configured()) {
            return new WP_Error('not_connected', 'Please configure the API key and destination store.');
        }
        $config = Lenful_Woo_Api::settings();
        $existing = (string) $order->get_meta('_lenful_inbox_id', true);
        $existing_store = (string) $order->get_meta('_lenful_store_id', true);
        if ($existing && $existing_store === $config['store_id']) {
            return array('id' => $existing, 'status' => (string) $order->get_meta('_lenful_sync_status', true), 'already_synced' => true);
        }
        if ($existing && $existing_store !== $config['store_id']) {
            return new WP_Error('store_mismatch', 'This Woo order was already synced to another Lenful store. Please resolve the mapping in Lenful.');
        }
        $lock_key = 'lenful_woo_sync_' . $order->get_id();
        if (get_transient($lock_key)) {
            return new WP_Error('busy', 'Sync is already running for this order.');
        }
        set_transient($lock_key, 1, 45);
        try {
            $payload = Lenful_Woo_Api::intake_payload($order);
            if (is_wp_error($payload)) {
                return $payload;
            }
            $result = Lenful_Woo_Api::call('POST', 'stores/' . rawurlencode($config['store_id']) . '/channel-orders/intake', $payload);
            if (is_wp_error($result)) {
                if ($automatic) {
                    self::log_issue($order->get_id(), $result);
                }
                return $result;
            }
            if (empty($result['id']) || (string) ($result['external_order_id'] ?? '') !== (string) $order->get_id()) {
                return new WP_Error('invalid_ack', 'Lenful did not confirm the matching order ID.');
            }
            $order->update_meta_data('_lenful_inbox_id', sanitize_text_field($result['id']));
            $order->update_meta_data('_lenful_store_id', $config['store_id']);
            $order->update_meta_data('_lenful_sync_status', sanitize_text_field($result['status'] ?? 'received'));
            $order->update_meta_data('_lenful_linked_order_id', sanitize_text_field($result['linked_order_id'] ?? ''));
            $order->update_meta_data('_lenful_last_synced_at', gmdate('c'));
            $order->save();
            return $result;
        } finally {
            delete_transient($lock_key);
        }
    }

    private static function log_issue($order_id, $error) {
        if (function_exists('wc_get_logger')) {
            wc_get_logger()->warning('Lenful sync failed for Woo order #' . (int) $order_id . ': ' . sanitize_text_field($error->get_error_code()), array('source' => 'lenful-woo'));
        }
    }

    public static function status_for_orders($orders, $force = false) {
        if (!Lenful_Woo_Api::configured() || !$orders) {
            return;
        }
        $ids = array_map(static function ($order) { return (string) $order->get_id(); }, $orders);
        $config = Lenful_Woo_Api::settings();
        $cache_key = 'lenful_order_status_' . md5($config['store_id'] . implode(',', $ids));
        if (!$force && get_transient($cache_key)) {
            return;
        }
        foreach (array_chunk($ids, 100) as $chunk) {
            $response = Lenful_Woo_Api::call('POST', 'stores/' . rawurlencode($config['store_id']) . '/channel-orders/status', array(
                'source_platform' => 'woocommerce', 'source_shop_id' => Lenful_Woo_Api::shop_id(), 'external_order_ids' => $chunk,
            ));
            if (is_wp_error($response)) {
                set_transient('lenful_woo_status_error', $response->get_error_message(), 120);
                return;
            }
            $by_id = array();
            foreach ((array) ($response['items'] ?? array()) as $entry) {
                if (is_array($entry) && isset($entry['external_order_id'])) {
                    $by_id[(string) $entry['external_order_id']] = $entry;
                }
            }
            foreach ($orders as $order) {
                $order_id = (string) $order->get_id();
                if (!in_array($order_id, $chunk, true)) {
                    continue;
                }
                if (isset($by_id[$order_id])) {
                    $entry = $by_id[$order_id];
                    $order->update_meta_data('_lenful_inbox_id', sanitize_text_field($entry['id'] ?? ''));
                    $order->update_meta_data('_lenful_store_id', sanitize_text_field($entry['store_id'] ?? ''));
                    $order->update_meta_data('_lenful_sync_status', sanitize_text_field($entry['status'] ?? 'received'));
                    $order->update_meta_data('_lenful_linked_order_id', sanitize_text_field($entry['linked_order_id'] ?? ''));
                    $order->update_meta_data('_lenful_last_verified_at', gmdate('c'));
                    $order->save();
                } elseif ((string) $order->get_meta('_lenful_store_id', true) === $config['store_id']) {
                    foreach (array('_lenful_inbox_id', '_lenful_sync_status', '_lenful_linked_order_id', '_lenful_order_cache', '_lenful_tracking_cache', '_lenful_event_cache') as $key) {
                        $order->delete_meta_data($key);
                    }
                    $order->save();
                }
            }
        }
        set_transient($cache_key, true, 90);
    }

    public static function refresh_order($order) {
        if (!Lenful_Woo_Api::configured()) {
            return new WP_Error('not_connected', 'Connect Lenful (API key and destination store) before refreshing tracking.');
        }
        self::status_for_orders(array($order), true);
        $linked = (string) $order->get_meta('_lenful_linked_order_id', true);
        if (!$linked) {
            return array('linked' => false);
        }
        if (!preg_match('/^[0-9a-f-]{36}$/i', $linked)) {
            return new WP_Error('invalid_order', 'Lenful returned an invalid linked order ID.');
        }
        $detail = Lenful_Woo_Api::call('GET', 'orders/' . $linked);
        if (is_wp_error($detail)) {
            return $detail;
        }
        $trackings = Lenful_Woo_Api::call('GET', 'orders/' . $linked . '/trackings');
        if (is_wp_error($trackings)) {
            return $trackings;
        }
        $events = Lenful_Woo_Api::call('GET', 'orders/' . $linked . '/tracking-events?limit=500&page=1');
        $order->update_meta_data('_lenful_order_cache', $detail);
        $order->update_meta_data('_lenful_tracking_cache', (array) ($trackings['items'] ?? array()));
        $order->update_meta_data('_lenful_event_cache', is_wp_error($events) ? array('available' => false, 'items' => array()) : array('available' => true, 'items' => (array) ($events['items'] ?? array()), 'total' => (int) ($events['total'] ?? 0)));
        $order->update_meta_data('_lenful_last_refreshed_at', gmdate('c'));
        $order->save();
        return array('linked' => true, 'timeline_available' => !is_wp_error($events));
    }

    private static function capability() {
        return current_user_can('manage_woocommerce');
    }

    private static function auth($nonce_action) {
        if (!self::capability()) {
            wp_die(esc_html__('You do not have permission to manage WooCommerce orders.', 'lenful-connect-for-woocommerce'), '', array('response' => 403));
        }
        check_admin_referer($nonce_action);
    }

    /* ── Request input helpers: scalar-only, unslashed, then sanitized ── */

    /** Unslash + sanitize a text value. Arrays/objects (e.g. `?q[]=x`) become an empty string instead of being coerced. */
    private static function text_param($value) {
        return is_scalar($value) ? sanitize_text_field(wp_unslash((string) $value)) : '';
    }

    /** Unslash + sanitize a key-like value (lowercase `a-z0-9_-`). Non-scalars become ''. */
    private static function key_param($value) {
        return is_scalar($value) ? sanitize_key(wp_unslash((string) $value)) : '';
    }

    /** Unslash + absint. Non-scalars (arrays) become 0 instead of `absint(array) === 1`. */
    private static function int_param($value) {
        return is_scalar($value) ? absint(wp_unslash((string) $value)) : 0;
    }

    /** Value of a settings sub-field only when it is a scalar; otherwise the default. */
    private static function scalar_field($raw, $key, $default) {
        return isset($raw[$key]) && is_scalar($raw[$key]) ? $raw[$key] : $default;
    }

    /**
     * `?lf_refresh=1` forces a status re-check (an outbound request + local meta writes). It is honoured ONLY for a user who can
     * manage WooCommerce AND presents a valid nonce (the header "Refresh" link carries one). A missing/invalid nonce is ignored:
     * the page renders as a normal view and nothing is forced.
     */
    private static function force_status_refresh_requested() {
        // phpcs:disable WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- `lf_refresh` is only a presence flag; the nonce below is verified before it is honoured and read through text_param() (unslash + sanitize).
        if (empty($_GET['lf_refresh']) || !self::capability()) {
            return false;
        }
        $nonce = self::text_param($_GET['_wpnonce'] ?? '');
        // phpcs:enable WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
        return $nonce !== '' && false !== wp_verify_nonce($nonce, self::REFRESH_STATUS_NONCE);
    }

    /**
     * `admin_init` (runs before any output): turns the nonce-protected header "Refresh" link into a ONE-SHOT flag and redirects
     * to the same page WITHOUT `lf_refresh`/`_wpnonce`, so a reload, a bookmark or a pagination/filter link can never force the
     * re-check again. A missing/invalid nonce or a user without `manage_woocommerce` changes nothing.
     */
    public static function handle_refresh_link() {
        if (!self::force_status_refresh_requested()) {
            return;
        }
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- the nonce was verified by force_status_refresh_requested() above; `page` is only compared with a constant.
        if (self::key_param($_GET['page'] ?? '') !== 'lenful-woo-orders') {
            return;
        }
        set_transient(self::FORCE_REFRESH_TRANSIENT . get_current_user_id(), 1, 60);
        wp_safe_redirect(self::clean_list_url());
        exit;
    }

    /** True once after the redirect above (the flag is consumed), so the forced re-check runs exactly one time per click. */
    private static function take_forced_refresh() {
        $key = self::FORCE_REFRESH_TRANSIENT . get_current_user_id();
        if (!get_transient($key)) {
            return false;
        }
        delete_transient($key);
        return true;
    }

    /** Current admin URL (same filters/page) without the one-shot refresh parameters; base for every list link. */
    private static function clean_list_url() {
        return remove_query_arg(array('lf_refresh', '_wpnonce'));
    }

    /** Sanitized, allow-listed list filters from the read-only GET query (bookmarkable; no state change). */
    private static function list_filters() {
        // phpcs:disable WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.ValidatedSanitizedInput.MissingUnslash -- read-only list filters; every value is unslashed, sanitized and allow-listed by the *_param() helpers and the checks below.
        $status = preg_replace('/^wc-/', '', self::key_param($_GET['woo_status'] ?? ''));
        $payment = self::key_param($_GET['payment'] ?? 'all');
        $sync = self::key_param($_GET['sync'] ?? 'all');
        $from = self::text_param($_GET['from'] ?? '');
        $to = self::text_param($_GET['to'] ?? '');
        $query = self::text_param($_GET['q'] ?? '');
        $page = max(1, self::int_param($_GET['paged'] ?? 1));
        // phpcs:enable WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.ValidatedSanitizedInput.MissingUnslash
        $known_statuses = array_map(static function ($code) { return str_replace('wc-', '', $code); }, array_keys(wc_get_order_statuses()));
        $date = '/^\d{4}-\d{2}-\d{2}$/';
        return array(
            'page' => $page,
            'status' => in_array($status, $known_statuses, true) ? $status : '',
            'payment' => in_array($payment, array('all', 'paid', 'unpaid'), true) ? $payment : 'all',
            'sync' => in_array($sync, array('all', 'synced', 'unsynced', 'sync_failed'), true) ? $sync : 'all',
            'from' => preg_match($date, $from) ? $from : '',
            'to' => preg_match($date, $to) ? $to : '',
            'q' => $query,
        );
    }

    private static function redirect($page, $notice, $detail = '') {
        if ($detail) {
            set_transient('lenful_woo_notice_' . get_current_user_id(), wp_strip_all_tags($detail), 60);
        }
        wp_safe_redirect(add_query_arg(array('page' => $page, 'lenful_notice' => $notice), admin_url('admin.php')));
        exit;
    }

    public static function save() {
        self::auth('lenful_woo_save');
        // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- nonce already verified by self::auth() -> check_admin_referer() above; every sub-field below is sanitized/validated individually before use.
        $raw = isset($_POST['lenful']) && is_array($_POST['lenful']) ? wp_unslash($_POST['lenful']) : array();
        $old = Lenful_Woo_Api::settings();
        $key_encrypted = $old['key_encrypted'];
        $new_key = is_string($raw['api_key'] ?? null) ? trim($raw['api_key']) : '';
        if ($new_key !== '') {
            if (strlen($new_key) > 2048) {
                self::redirect('lenful-woo-settings', 'error', 'API key is too long.');
            }
            $key_encrypted = Lenful_Woo_Api::encrypt($new_key);
            if (is_wp_error($key_encrypted)) {
                self::redirect('lenful-woo-settings', 'error', $key_encrypted->get_error_message());
            }
        }
        if (!$key_encrypted) {
            self::redirect('lenful-woo-settings', 'error', 'Please enter your API key.');
        }
        $valid_statuses = array_keys(wc_get_order_statuses());
        $statuses = array_map(static function ($status) { return str_replace('wc-', '', $status); }, array_intersect(array_map('sanitize_text_field', (array) ($raw['statuses'] ?? array())), $valid_statuses));
        if (!$statuses) {
            $statuses = array('processing', 'completed');
        }
        $options = array(
            'base_url' => Lenful_Woo_Api::BASE_URL, 'key_encrypted' => $key_encrypted,
            'store_id' => sanitize_text_field((string) self::scalar_field($raw, 'store_id', '')),
            'auto_enabled' => !empty($raw['auto_enabled']),
            'only_paid' => !empty($raw['only_paid']),
            'statuses' => $statuses,
            'lookback_days' => max(1, min(365, absint(self::scalar_field($raw, 'lookback_days', 30)))),
            'batch_size' => max(1, min(10, absint(self::scalar_field($raw, 'batch_size', 10)))),
            'min_total' => max(0, (float) self::scalar_field($raw, 'min_total', 0)),
        );
        if ($options['store_id'] && !preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $options['store_id'])) {
            self::redirect('lenful-woo-settings', 'error', 'Invalid Lenful store selection. Please test the connection first.');
        }
        if ($new_key !== '') {
            delete_transient('lenful_woo_stores');
        }
        update_option(Lenful_Woo_Api::OPTION, $options, false);
        update_option('lenful_woo_scan_page', 1, false);
        self::redirect('lenful-woo-settings', 'saved');
    }

    public static function check() {
        self::auth('lenful_woo_check');
        delete_transient('lenful_woo_stores');
        $stores = Lenful_Woo_Api::stores();
        if (is_wp_error($stores)) {
            self::redirect('lenful-woo-settings', 'error', $stores->get_error_message());
        }
        self::redirect('lenful-woo-settings', 'connected', sprintf('Connected successfully. %d Lenful stores found.', count($stores)));
    }

    public static function single() {
        self::auth('lenful_woo_single');
        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce already verified by self::auth() -> check_admin_referer() above.
        $order_id = self::int_param($_POST['order_id'] ?? 0);
        $order = wc_get_order($order_id);
        if (!$order) {
            self::redirect('lenful-woo-orders', 'error', 'Order not found.');
        }
        $result = self::sync_order($order);
        self::redirect('lenful-woo-orders', is_wp_error($result) ? 'error' : 'synced', is_wp_error($result) ? $result->get_error_message() : 'Synced to the Lenful store inbox. Find it in Lenful V8: Team -> Stores -> Sync orders (Dong bo don). It is NOT in the Order List until you select and create a fulfillment order from the inbox.');
    }

    public static function bulk() {
        self::auth('lenful_woo_bulk');
        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce already verified by self::auth() -> check_admin_referer() above.
        $ids = isset($_POST['order_ids']) && is_array($_POST['order_ids']) ? array_values(array_unique(array_map(static function ($value) { return self::int_param($value); }, $_POST['order_ids']))) : array();
        if (count($ids) > 20) {
            self::redirect('lenful-woo-orders', 'error', 'Select no more than 20 orders per bulk operation to respect Lenful API limits.');
        }
        $ok = $failed = 0;
        foreach ($ids as $id) {
            $order = wc_get_order($id);
            if (!$order) {
                $failed++;
                continue;
            }
            $result = self::sync_order($order);
            is_wp_error($result) ? $failed++ : $ok++;
        }
        self::redirect('lenful-woo-orders', $failed ? 'partial' : 'synced', sprintf('Sync completed: %d successful, %d failed. Successful orders are in the Lenful store inbox (Team -> Stores -> Sync orders), not the Order List, until you create a fulfillment order from the inbox. Review orders with errors and retry.', $ok, $failed));
    }

    public static function refresh() {
        self::auth('lenful_woo_refresh');
        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce already verified by self::auth() -> check_admin_referer() above.
        $order = wc_get_order(self::int_param($_POST['order_id'] ?? 0));
        if (!$order) {
            self::redirect('lenful-woo-orders', 'error', 'Order not found.');
        }
        $result = self::refresh_order($order);
        $uid = get_current_user_id();
        if (is_wp_error($result)) {
            // Lỗi API THẬT: giữ nguyên cache cũ (refresh_order đã return sớm trước khi ghi đè), báo lỗi trung thực.
            $code = 'error';
            set_transient('lenful_woo_notice_' . $uid, $result->get_error_message(), 60);
        } elseif (empty($result['linked'])) {
            // Chưa gắn đơn fulfillment ⇒ KHÔNG có tracking. KHÔNG báo "đã cập nhật" (sai sự thật) — nói rõ còn ở inbox.
            $code = 'synced';
            set_transient('lenful_woo_notice_' . $uid, 'This order is still in the Lenful store inbox (Team -> Stores -> Sync orders) awaiting fulfillment. No carrier tracking exists yet.', 60);
        } else {
            $events = (array) $order->get_meta('_lenful_event_cache', true);
            $n_events = (int) ($events['total'] ?? count((array) ($events['items'] ?? array())));
            $n_tracks = count((array) $order->get_meta('_lenful_tracking_cache', true));
            $code = 'refreshed';
            set_transient('lenful_woo_notice_' . $uid, sprintf('Tracking refreshed from Lenful: %d tracking number(s), %d carrier event(s).', $n_tracks, $n_events) . (empty($result['timeline_available']) ? ' Event timeline is unavailable from this Lenful server.' : ''), 60);
        }
        $target = add_query_arg(array('page' => 'lenful-woo-order', 'order_id' => $order->get_id(), 'lenful_notice' => $code), admin_url('admin.php'));
        wp_safe_redirect($target);
        exit;
    }

    public static function admin_menu() {
        add_menu_page('Lenful Connect', 'Lenful Connect', 'manage_woocommerce', 'lenful-woo-orders', array(__CLASS__, 'orders_page'), 'dashicons-cloud', 56);
        add_submenu_page('lenful-woo-orders', 'Order Dashboard', 'Orders & Tracking', 'manage_woocommerce', 'lenful-woo-orders', array(__CLASS__, 'orders_page'));
        add_submenu_page('lenful-woo-orders', 'Settings', 'Connection & Auto-sync', 'manage_woocommerce', 'lenful-woo-settings', array(__CLASS__, 'settings_page'));
        add_submenu_page(null, 'Order Details', 'Order Details', 'manage_woocommerce', 'lenful-woo-order', array(__CLASS__, 'order_page'));
    }

    public static function assets($hook) {
        if (strpos($hook, 'lenful-woo') === false) {
            return;
        }
        wp_enqueue_style('lenful-woo', plugins_url('assets/admin.css', LENFUL_WOO_DIR . 'lenful-connect-for-woocommerce.php'), array(), LENFUL_WOO_VERSION);
        wp_enqueue_script('lenful-woo', plugins_url('assets/admin.js', LENFUL_WOO_DIR . 'lenful-connect-for-woocommerce.php'), array(), LENFUL_WOO_VERSION, true);
    }

    /* ── UI rendering ── */

    private static function notice() {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only: selects which already-rendered notice text to show, no state change.
        $code = self::key_param($_GET['lenful_notice'] ?? '');
        if (!in_array($code, array('saved', 'connected', 'synced', 'refreshed', 'partial', 'error'), true)) {
            $code = '';
        }
        $detail = get_transient('lenful_woo_notice_' . get_current_user_id());
        delete_transient('lenful_woo_notice_' . get_current_user_id());
        if (!$code) { return; }
        $message = $detail ?: array('saved' => 'Settings saved.', 'connected' => 'Connection is valid.', 'synced' => 'Synced to the Lenful store inbox (Team -> Stores -> Sync orders), not the Order List until you create a fulfillment order from it.', 'refreshed' => 'Latest data refreshed.', 'partial' => 'Bulk sync completed with some errors. Successful orders are in the store inbox (Team -> Stores -> Sync orders).', 'error' => 'An error occurred.')[$code] ?? 'Finished.';
        $kind = $code === 'error' ? 'error' : ($code === 'partial' ? 'warning' : 'success');
        echo '<div class="lf-alert-banner lf-alert-' . esc_attr($kind) . '">' .
             '<span>' . ($kind === 'error' ? '<strong>Error:</strong> ' : ($kind === 'warning' ? '<strong>Warning:</strong> ' : '')) . esc_html($message) . '</span>' .
             '<button type="button" class="lf-alert-dismiss" aria-label="Dismiss">&times;</button></div>';
    }

    /** Allowed HTML elements and attributes for inline SVG icons, used by wp_kses() in svg_icon(). */
    private static function svg_kses_allowed() {
        static $allowed = null;
        if ( $allowed === null ) {
            $allowed = array(
                'svg'      => array( 'class' => true, 'width' => true, 'height' => true, 'viewbox' => true, 'xmlns' => true, 'fill' => true, 'stroke' => true, 'stroke-width' => true, 'stroke-linecap' => true, 'stroke-linejoin' => true ),
                'path'     => array( 'd' => true ),
                'rect'     => array( 'x' => true, 'y' => true, 'width' => true, 'height' => true, 'rx' => true ),
                'circle'   => array( 'cx' => true, 'cy' => true, 'r' => true ),
                'polyline' => array( 'points' => true ),
            );
        }
        return $allowed;
    }

    private static function svg_icon($name) {
        $icons = array(
            'copy' => '<svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="9" y="9" width="13" height="13" rx="2"/><path d="M5 15H4a2 2 0 01-2-2V4a2 2 0 012-2h9a2 2 0 012 2v1"/></svg>',
            'truck' => '<svg width="10" height="10" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><path d="M14 18V6a2 2 0 00-2-2H4a2 2 0 00-2 2v11a1 1 0 001 1h1"/><path d="M15 18h2"/><path d="M14 18H9.9"/><path d="M14 8h2.5l3 3.5V18h-1"/><circle cx="7.5" cy="18.5" r="1.5"/><circle cx="19.5" cy="18.5" r="1.5"/></svg>',
            'refresh' => '<svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M21 12a9 9 0 11-9-9c2.52 0 4.93 1 6.74 2.74L21 8"/><path d="M21 3v5h-5"/></svg>',
            'settings' => '<svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M12.22 2h-.44a2 2 0 00-2 2v.18a2 2 0 01-1 1.73l-.43.25a2 2 0 01-2 0l-.15-.08a2 2 0 00-2.73.73l-.22.38a2 2 0 00.73 2.73l.15.1a2 2 0 011 1.72v.51a2 2 0 01-1 1.74l-.15.09a2 2 0 00-.73 2.73l.22.38a2 2 0 002.73.73l.15-.08a2 2 0 012 0l.43.25a2 2 0 011 1.73V20a2 2 0 002 2h.44a2 2 0 002-2v-.18a2 2 0 011-1.73l.43-.25a2 2 0 012 0l.15.08a2 2 0 002.73-.73l.22-.39a2 2 0 00-.73-2.73l-.15-.08a2 2 0 01-1-1.74v-.5a2 2 0 011-1.74l.15-.09a2 2 0 00.73-2.73l-.22-.38a2 2 0 00-2.73-.73l-.15.08a2 2 0 01-2 0l-.43-.25a2 2 0 01-1-1.73V4a2 2 0 00-2-2z"/><circle cx="12" cy="12" r="3"/></svg>',
            'help' => '<svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="10"/><path d="M9.09 9a3 3 0 015.83 1c0 2-3 3-3 3"/><path d="M12 17h.01"/></svg>',
            'eye' => '<svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M2.062 12.348a1 1 0 010-.696 10.75 10.75 0 0119.876 0 1 1 0 010 .696 10.75 10.75 0 01-19.876 0"/><circle cx="12" cy="12" r="3"/></svg>',
            'history' => '<svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M3 12a9 9 0 1018 0 9 9 0 00-18 0"/><polyline points="12,7 12,12 15,15"/></svg>',
            'close' => '<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M18 6L6 18"/><path d="M6 6l12 12"/></svg>',
            'search' => '<svg class="lf-search-icon" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><circle cx="11" cy="11" r="8"/><path d="M21 21l-4.35-4.35"/></svg>',
            'external' => '<svg width="10" height="10" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><path d="M15 3h6v6"/><path d="M10 14L21 3"/><path d="M18 13v6a2 2 0 01-2 2H5a2 2 0 01-2-2V8a2 2 0 012-2h6"/></svg>',
        );
        return wp_kses( $icons[$name] ?? '', self::svg_kses_allowed() );
    }

    private static function header($title, $subtitle) {
        $configured = Lenful_Woo_Api::configured();
        $conn_class = $configured ? 'lf-conn-ok' : 'lf-conn-off';
        $conn_label = $configured ? 'Connected' : 'Not connected';
        echo '<div class="wrap lenful-woo">';
        echo '<h1 class="screen-reader-text">' . esc_html($title) . '</h1>';
        echo '<div class="lf-topbar">' .
             '<div class="lf-topbar-left">' .
             '<img class="lf-logo" src="' . esc_url(plugins_url('assets/lenful-logo.svg', LENFUL_WOO_DIR . 'lenful-connect-for-woocommerce.php')) . '" alt="Lenful">' .
             '<div><span class="lf-topbar-title">' . esc_html($title) . '</span><p class="lf-subtitle">' . esc_html($subtitle) . '</p></div>' .
             '</div>' .
             '<div class="lf-topbar-right">' .
             '<span class="lf-conn ' . esc_attr($conn_class) . '"><span class="lf-dot"></span>' . esc_html($conn_label) . '</span>' .
             // phpcs:disable WordPress.Security.EscapeOutput.OutputNotEscaped -- svg_icon() escapes through wp_kses() with an SVG-only allowlist; wp_kses_post() would strip SVG tags.
             '<a class="lf-btn" href="' . esc_url(wp_nonce_url(admin_url('admin.php?page=lenful-woo-orders&lf_refresh=1'), self::REFRESH_STATUS_NONCE)) . '">' . self::svg_icon('refresh') . ' Refresh</a>' .
             '<a class="lf-btn" href="' . esc_url(admin_url('admin.php?page=lenful-woo-settings')) . '">' . self::svg_icon('settings') . ' Settings</a>' .
             '<button type="button" class="lf-btn" data-lf-help>' . self::svg_icon('help') . ' Docs</button>' .
             // phpcs:enable WordPress.Security.EscapeOutput.OutputNotEscaped
             '<span class="lf-version">v' . esc_html(LENFUL_WOO_VERSION) . '</span>' .
             '</div></div>';
        echo '<div class="lf-main">';
        self::notice();
    }

    private static function footer() {
        echo '</div>'; // close .lf-main
        // Help modal
        echo '<div id="lf-help-modal" class="lf-modal" hidden role="dialog" aria-modal="true" aria-labelledby="lf-help-title"><div class="lf-modal-card"><button type="button" class="lf-modal-close" data-lf-help-close aria-label="Close">&times;</button><h2 id="lf-help-title">Orders & Tracking guide</h2><p>Sync sends the WooCommerce order to the Lenful inbox. It does not create a paid fulfillment order or debit the wallet.</p><p>After Lenful links the inbox record to a fulfillment order, use Refresh to load current tracking, carrier events, and USD cost data.</p><p class="lf-muted">Tracking history is shown only when the connected Lenful server returns it. No demo orders or fabricated webhook events are added.</p></div></div>';
        echo '<div class="lf-footnote">Lenful Connect stores credentials encrypted, syncs orders only after an API acknowledgement, and does not create or charge fulfillment orders automatically.</div>';
        echo '</div>'; // close .lenful-woo wrap
    }

    /* ── Helpers ── */

    private static function filter_orders() {
        $filters = self::list_filters();
        $page = $filters['page'];
        $status = $filters['status'];
        $payment = $filters['payment'];
        $sync = $filters['sync'];
        $from = $filters['from'];
        $to = $filters['to'];
        $query = strtolower(trim($filters['q']));
        $args = array('type' => 'shop_order', 'status' => $status ?: 'any', 'orderby' => 'date', 'order' => 'DESC', 'limit' => 200, 'return' => 'objects');
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $from) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $to)) {
            $args['date_created'] = $from . '...' . $to;
        } elseif (preg_match('/^\d{4}-\d{2}-\d{2}$/', $from)) {
            $args['date_created'] = '>=' . strtotime($from);
        } elseif (preg_match('/^\d{4}-\d{2}-\d{2}$/', $to)) {
            $args['date_created'] = '<=' . (strtotime($to) + DAY_IN_SECONDS - 1);
        }
        $needs_local_scan = $payment !== 'all' || $sync !== 'all' || $query !== '';
        if (!$needs_local_scan) {
            $args['limit'] = 20;
            $args['page'] = $page;
            $args['paginate'] = true;
            $result = wc_get_orders($args);
            return array(
                'orders' => is_object($result) && isset($result->orders) ? $result->orders : array(),
                'total' => is_object($result) && isset($result->total) ? (int) $result->total : 0,
                'page' => $page, 'capped' => false,
            );
        }
        $candidates = wc_get_orders($args);
        $matched = array();
        foreach ($candidates as $order) {
            if ($payment === 'paid' && !$order->is_paid()) { continue; }
            if ($payment === 'unpaid' && $order->is_paid()) { continue; }
            $sync_state = self::sync_state($order);
            if ($sync !== 'all' && $sync !== $sync_state) { continue; }
            if ($query !== '' && !self::matches_query($order, $query)) { continue; }
            $matched[] = $order;
        }
        return array('orders' => array_slice($matched, ($page - 1) * 20, 20), 'total' => count($matched), 'page' => $page, 'capped' => count($candidates) >= 200);
    }

    private static function matches_query($order, $query) {
        $fields = array((string) $order->get_id(), (string) $order->get_order_number(), $order->get_billing_email(), trim($order->get_billing_first_name() . ' ' . $order->get_billing_last_name()), (string) $order->get_meta('_lenful_sync_status', true), (string) $order->get_meta('_lenful_linked_order_id', true));
        foreach ($order->get_items('line_item') as $item) {
            $fields[] = $item->get_name();
            $product = $item->get_product();
            if ($product) { $fields[] = $product->get_sku(); }
        }
        foreach ((array) $order->get_meta('_lenful_tracking_cache', true) as $track) {
            if (is_array($track)) { $fields[] = $track['tracking_number'] ?? ''; }
        }
        foreach ($fields as $field) {
            if (stripos((string) $field, $query) !== false) { return true; }
        }
        return false;
    }

    private static function amount($cents) {
        return esc_html( '$' . number_format( ( (float) $cents ) / 100, 2 ) );
    }

    private static function sync_state($order) {
        $status = strtolower((string) $order->get_meta('_lenful_sync_status', true));
        if (!$order->get_meta('_lenful_inbox_id', true)) {
            return in_array($status, array('failed', 'error'), true) ? 'sync_failed' : 'unsynced';
        }
        return 'synced';
    }

    private static function wc_status_class($status) {
        $map = array(
            'completed' => 'lf-b-completed', 'processing' => 'lf-b-processing',
            'pending' => 'lf-b-pending', 'on-hold' => 'lf-b-on-hold',
            'cancelled' => 'lf-b-cancelled', 'refunded' => 'lf-b-refunded',
        );
        return $map[$status] ?? 'lf-b-pending';
    }

    private static function payment_badge($order) {
        $paid = $order->is_paid();
        return '<span class="lf-badge ' . ($paid ? 'lf-b-paid' : 'lf-b-unpaid') . '">' . ($paid ? 'Paid' : 'Unpaid') . '</span>';
    }

    private static function woo_status_badge($order) {
        $status = $order->get_status();
        $labels = function_exists('wc_get_order_statuses') ? wc_get_order_statuses() : array();
        $label = $labels['wc-' . $status] ?? ucfirst($status);
        return '<span class="lf-badge ' . esc_attr(self::wc_status_class($status)) . '">' . esc_html($label) . '</span>';
    }

    private static function sync_status_badge($order) {
        $state = self::sync_state($order);
        $map = array(
            'synced' => array('Synced', 'lf-b-synced'),
            'sync_failed' => array('Sync failed', 'lf-b-failed'),
            'unsynced' => array('Not synced', 'lf-b-unsynced'),
        );
        $entry = $map[$state] ?? $map['unsynced'];
        return '<span class="lf-badge ' . esc_attr($entry[1]) . '">' . esc_html($entry[0]) . '</span>';
    }

    private static function tracking_pill($order) {
        $tracking = null;
        foreach ((array) $order->get_meta('_lenful_tracking_cache', true) as $candidate) {
            if (is_array($candidate) && !empty($candidate['tracking_number']) && !empty($candidate['is_current'])) {
                $tracking = $candidate;
                break;
            }
        }
        if (!$tracking) { return ''; }
        $number = (string) $tracking['tracking_number'];
        $status = (string) ($tracking['status'] ?? 'Tracking');
        return '<a class="lf-track-pill" href="#" data-open-drawer="' . esc_attr($order->get_id()) . '" title="' . esc_attr($number) . '">' .
               self::svg_icon('truck') .
               '<span class="lf-track-dot"></span>' .
               esc_html(substr($number, -8)) .
               '</a>';
    }

    private static function price_stats($order) {
        $data = (array) $order->get_meta('_lenful_order_cache', true);
        if (!isset($data['revenue_total']) || $order->get_currency() !== 'USD' || ($data['currency'] ?? 'USD') !== 'USD') {
            return array(null, null, null);
        }
        $cost = (int) $data['revenue_total'];
        $sale_cents = (int) round(((float) $order->get_total()) * 100);
        $profit = $sale_cents - $cost;
        return array($cost, $profit, $sale_cents > 0 ? round(100 * $profit / $sale_cents, 1) : null);
    }

    private static function margin_class($margin) {
        if ($margin === null) { return ''; }
        if ($margin < 0) { return 'lf-margin-neg'; }
        if ($margin < 20) { return 'lf-margin-low'; }
        if ($margin < 45) { return 'lf-margin-mid'; }
        return 'lf-margin-high';
    }

    private static function product_cell($order) {
        $items = $order->get_items('line_item');
        $count = count($items);
        $total_qty = 0;
        foreach ($items as $item) { $total_qty += (int) $item->get_quantity(); }

        // Thumbnails (up to 3)
        $thumbs_html = '<div class="lf-thumbs">';
        $shown = 0;
        foreach ($items as $item) {
            if ($shown >= 3) { break; }
            $product = $item->get_product();
            $img = $product && $product->get_image_id() ? wp_get_attachment_image_url($product->get_image_id(), 'thumbnail') : '';
            if ($img) {
                $thumbs_html .= '<img src="' . esc_url($img) . '" alt="" width="40" height="40" loading="lazy">';
                $shown++;
            }
        }
        if ($shown === 0) {
            $thumbs_html .= '<span class="lf-thumb-placeholder"></span>';
        }
        $thumbs_html .= '</div>';

        $first = reset($items);
        $first_name = $first ? $first->get_name() : 'No items';

        $html = '<div class="lf-products-row">' . $thumbs_html .
                '<span class="lf-product-name">' . esc_html($first_name) . '</span>' .
                '<span class="lf-product-qty">' . $total_qty . ' pcs</span>';

        if ($count > 1) {
            $html .= '<button type="button" class="lf-expand-btn" data-label-closed="+' . ($count - 1) . '">+' . ($count - 1) . '</button>';
        }
        $html .= '</div>';

        // Expanded items (hidden by default)
        if ($count > 1) {
            $html .= '<div class="lf-expanded-items" style="display:none">';
            foreach (array_slice($items, 1) as $item) {
                $product = $item->get_product();
                $sku = $product ? $product->get_sku() : '';
                $img = $product && $product->get_image_id() ? wp_get_attachment_image_url($product->get_image_id(), 'thumbnail') : '';
                $html .= '<div class="lf-expanded-item">';
                if ($img) { $html .= '<img src="' . esc_url($img) . '" alt="" width="24" height="24" loading="lazy">'; }
                $html .= '<strong>' . esc_html($item->get_name()) . '</strong><span class="lf-muted"> x' . (int) $item->get_quantity() . ($sku ? ' &middot; ' . esc_html($sku) : '') . '</span></div>';
            }
            $html .= '</div>';
        }
        return $html;
    }

    private static function tracking_groups($order) {
        $groups = array();
        foreach ((array) $order->get_meta('_lenful_tracking_cache', true) as $t) {
            if (!is_array($t)) { continue; }
            $id = (string) ($t['order_item_id'] ?? '');
            if ($id !== '') { $groups[$id][] = $t; }
        }
        return $groups;
    }

    private static function latest_event($order, $tracking) {
        $events = (array) $order->get_meta('_lenful_event_cache', true);
        foreach ((array) ($events['items'] ?? array()) as $event) {
            if (($event['order_item_id'] ?? '') === ($tracking['order_item_id'] ?? '') && ($event['tracking_number'] ?? '') === ($tracking['tracking_number'] ?? '')) {
                return (string) (!empty($event['description']) ? $event['description'] : ($event['stage'] ?? ''));
            }
        }
        return (string) ($tracking['status'] ?? '');
    }

    /** True when any item group carries a current (genuine) tracking. */
    private static function has_current_tracking($groups) {
        foreach ((array) $groups as $tracks) {
            foreach ((array) $tracks as $t) {
                if (!empty($t['is_current'])) { return true; }
            }
        }
        return false;
    }

    private static function render_drawer_content($order) {
        $detail = (array) $order->get_meta('_lenful_order_cache', true);
        $groups = self::tracking_groups($order);
        $events = (array) $order->get_meta('_lenful_event_cache', true);
        list($cost, $profit, $margin) = self::price_stats($order);
        $linked = (string) $order->get_meta('_lenful_linked_order_id', true);
        $synced_at = $order->get_meta('_lenful_last_synced_at', true);

        $html = '';

        // ── Tab 1: Tracking ──
        $html .= '<div class="lf-drawer-panel is-active" data-panel="tracking">';
        if (!$order->get_meta('_lenful_inbox_id', true)) {
            $html .= '<p class="lf-muted" style="padding:20px 0;text-align:center">Not synced to Lenful yet.</p>';
        } elseif (!$linked) {
            $html .= '<p class="lf-muted" style="padding:20px 0;text-align:center">Synced to inbox, awaiting fulfillment link. No tracking data yet.</p>';
        } else {
            // Shipment cards per tracking
            $all_trackings = array();
            foreach ($groups as $item_id => $tracks) {
                foreach ($tracks as $t) {
                    if (!empty($t['is_current'])) { $all_trackings[] = $t; }
                }
            }
            if (empty($all_trackings)) {
                $html .= '<p class="lf-muted" style="padding:20px 0;text-align:center">No active tracking assigned yet.</p>';
            }
            foreach ($all_trackings as $t) {
                $tn = (string) ($t['tracking_number'] ?? '');
                $carrier = (string) ($t['carrier'] ?? 'Carrier');
                $status_raw = strtolower((string) ($t['status'] ?? ''));
                $stage_index = strpos($status_raw, 'delivered') !== false ? 3 : (strpos($status_raw, 'out for delivery') !== false ? 2 : (strpos($status_raw, 'transit') !== false ? 1 : 0));
                $stages = array('Info received', 'In transit', 'Out for delivery', 'Delivered');

                $html .= '<div class="lf-shipment-card">';
                $html .= '<h3>' . esc_html($carrier) . '</h3>';
                if (!empty($detail['code'])) { $html .= '<p>Lenful: <strong>' . esc_html($detail['code']) . '</strong></p>'; }
                $html .= '<p>Tracking: <strong style="font-family:\'Courier New\',monospace">' . esc_html($tn) . '</strong> <button type="button" class="lf-copy-btn" data-copy="' . esc_attr($tn) . '" title="Copy">' . self::svg_icon('copy') . '</button></p>';
                $html .= '<a class="lf-track-external" href="' . esc_url('https://t.17track.net/en#nums=' . rawurlencode($tn)) . '" target="_blank" rel="noopener">Open in 17TRACK ' . self::svg_icon('external') . '</a>';

                // Stage bar
                $html .= '<div class="lf-stagebar">';
                foreach ($stages as $si => $sl) {
                    $html .= '<span class="' . ($si <= $stage_index ? 'is-done' : '') . '"><i></i>' . esc_html($sl) . '</span>';
                }
                $html .= '</div>';

                // Events timeline
                $track_events = array();
                foreach ((array) ($events['items'] ?? array()) as $ev) {
                    if (($ev['tracking_number'] ?? '') === $tn) { $track_events[] = $ev; }
                }
                if ($track_events) {
                    $html .= '<ol class="lf-timeline">';
                    foreach ($track_events as $ev) {
                        $html .= '<li><time>' . esc_html($ev['event_time'] ?? '') . '</time><strong>' . esc_html($ev['description'] ?? $ev['stage'] ?? 'Event') . '</strong><span>' . esc_html($ev['location'] ?? '') . '</span></li>';
                    }
                    $html .= '</ol>';
                } elseif (empty($events['available'])) {
                    $html .= '<p class="lf-muted">Event timeline unavailable from this Lenful server.</p>';
                } else {
                    $html .= '<p class="lf-muted">No carrier scan events received yet.</p>';
                }
                $html .= '</div>'; // .lf-shipment-card
            }

            // Customer card
            $name = trim($order->get_billing_first_name() . ' ' . $order->get_billing_last_name());
            $email = $order->get_billing_email();
            $phone = $order->get_billing_phone();
            $addr = implode(', ', array_filter(array(
                $order->get_shipping_address_1(), $order->get_shipping_address_2(),
                $order->get_shipping_city(), $order->get_shipping_state(),
                $order->get_shipping_postcode(), $order->get_shipping_country()
            )));
            if ($name || $email || $addr) {
                $html .= '<dl class="lf-customer-card">';
                if ($name) { $html .= '<dt>Recipient</dt><dd>' . esc_html($name) . '</dd>'; }
                if ($email) { $html .= '<dt>Email</dt><dd>' . esc_html($email) . '</dd>'; }
                if ($phone) { $html .= '<dt>Phone</dt><dd>' . esc_html($phone) . '</dd>'; }
                if ($addr) { $html .= '<dt>Address</dt><dd>' . esc_html($addr) . '</dd>'; }
                $html .= '</dl>';
            }
        }
        $html .= '</div>'; // end tracking panel

        // ── Tab 2: Items & Financials ──
        $html .= '<div class="lf-drawer-panel" data-panel="items">';
        // Financial summary cards
        $html .= '<div class="lf-financial-grid">';
        $html .= '<div class="lf-fin-card"><span>Revenue</span><strong>' . wp_kses_post($order->get_formatted_order_total()) . '</strong></div>';
        $html .= '<div class="lf-fin-card"><span>Fulfill cost</span><strong>' . ($cost !== null ? self::amount($cost) : '&mdash;') . '</strong></div>';
        $html .= '<div class="lf-fin-card"><span>Gross profit</span><strong class="' . ($profit !== null && $profit < 0 ? 'lf-loss' : 'lf-profit') . '">' . ($profit !== null ? ($profit >= 0 ? '+' : '') . self::amount($profit) : '&mdash;') . '</strong></div>';
        $html .= '<div class="lf-fin-card"><span>Margin</span><strong>' . ($margin !== null ? esc_html($margin) . '%' : '&mdash;') . '</strong></div>';
        $html .= '</div>';

        // Items list
        $html .= '<div class="lf-drawer-items">';
        foreach ($order->get_items('line_item') as $item) {
            $product = $item->get_product();
            $img = $product && $product->get_image_id() ? wp_get_attachment_image_url($product->get_image_id(), 'thumbnail') : '';
            $sku = $product ? $product->get_sku() : '';
            $html .= '<div class="lf-drawer-item">';
            if ($img) { $html .= '<img src="' . esc_url($img) . '" alt="" width="40" height="40" loading="lazy">'; }
            $html .= '<div class="lf-drawer-item-info"><strong>' . esc_html($item->get_name()) . '</strong><small>SKU: ' . esc_html($sku ?: 'N/A') . ' &middot; Qty: ' . (int) $item->get_quantity() . ' &middot; ' . wp_kses_post(wc_price($item->get_total())) . '</small></div></div>';
        }
        $html .= '</div>';
        if ($order->get_currency() !== 'USD') {
            $html .= '<p class="lf-muted" style="margin-top:8px">Profit comparison unavailable: Woo order is ' . esc_html($order->get_currency()) . ', Lenful charges USD.</p>';
        }
        $html .= '</div>'; // end items panel

        // ── Tab 3: Sync Logs ──
        $html .= '<div class="lf-drawer-panel" data-panel="logs">';
        $html .= '<div class="lf-logs">';
        // WC import
        $html .= '<div class="lf-log-entry"><span class="lf-log-dot info"></span><div><span class="lf-log-event">WooCommerce order created</span><span class="lf-log-detail">Order #' . esc_html($order->get_order_number()) . '</span><span class="lf-log-time">' . esc_html($order->get_date_created() ? $order->get_date_created()->date_i18n('M j, Y H:i') : 'Unknown') . '</span></div></div>';
        // Sync
        if ($synced_at) {
            $html .= '<div class="lf-log-entry"><span class="lf-log-dot success"></span><div><span class="lf-log-event">Synced to Lenful inbox</span><span class="lf-log-detail">Status: ' . esc_html($order->get_meta('_lenful_sync_status', true) ?: 'received') . '</span><span class="lf-log-time">' . esc_html($synced_at) . '</span></div></div>';
        }
        // Linked
        if ($linked) {
            $html .= '<div class="lf-log-entry"><span class="lf-log-dot success"></span><div><span class="lf-log-event">Linked to fulfillment order</span><span class="lf-log-detail">' . esc_html($detail['code'] ?? $linked) . '</span></div></div>';
        }
        // Last refresh
        $refreshed = $order->get_meta('_lenful_last_refreshed_at', true);
        if ($refreshed) {
            $html .= '<div class="lf-log-entry"><span class="lf-log-dot info"></span><div><span class="lf-log-event">Tracking data refreshed</span><span class="lf-log-time">' . esc_html($refreshed) . '</span></div></div>';
        }
        $html .= '</div>';
        $html .= '<p class="lf-muted" style="margin-top:12px">Request bodies and credentials are not rendered or stored by this extension.</p>';
        $html .= '</div>'; // end logs panel

        return $html;
    }

    /* ── Pages ── */

    public static function settings_page() {
        if (!self::capability()) {
            return;
        }
        $s = Lenful_Woo_Api::settings();
        self::header('Settings', 'Connect your store to Lenful in 2 steps.');
        $stores = !empty($s['key_encrypted']) ? Lenful_Woo_Api::stores() : array();
        $has_key = !empty($s['key_encrypted']);
        $has_store = !empty($s['store_id']);
        $is_connected = Lenful_Woo_Api::configured();

        echo '<div class="lf-columns">';

        // ── Main column ──
        echo '<section class="lf-panel">';

        // Connection status card
        if ($is_connected) {
            echo '<div class="lf-alert-banner lf-alert-success"><span><strong>Connected</strong> &mdash; Your WooCommerce store is linked to Lenful. Orders can be synced.</span></div>';
        } elseif ($has_key && !$has_store) {
            echo '<div class="lf-alert-banner lf-alert-warning"><span><strong>Almost there</strong> &mdash; API key saved. Select your store below and save again.</span></div>';
        }

        // Step 1: API Key
        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '">';
        echo '<input type="hidden" name="action" value="lenful_woo_save">';
        wp_nonce_field('lenful_woo_save');

        echo '<div class="lf-section"><span class="lf-step">1</span><div><h2>Paste your API key</h2><p>Log in to <a href="https://seller-v8.lenful.com" target="_blank" rel="noopener"><strong>seller-v8.lenful.com</strong></a> &rarr; click your avatar (top-right) &rarr; <strong>Profile</strong> &rarr; <strong>API Keys</strong> &rarr; Create key &rarr; copy it.</p></div></div>';
        echo '<p class="lf-muted lf-disclosure"><strong>Data sharing.</strong> Saving an API key connects this site to the Lenful Fulfillment API (seller-v8.lenful.com), a third-party service. When you sync an order, Lenful receives the order ID, recipient name, shipping address, phone number, customer note, product SKU / title / quantity and the order&rsquo;s admin URL &mdash; not the customer email or payment details. After you select a store, the plugin also checks Lenful in the background for the status and tracking of orders you already synced. See &ldquo;External services&rdquo; in the plugin readme for details, Terms of Service and Privacy Policy.</p>';

        echo '<label class="lf-label">API key';
        if ($has_key) {
            echo ' <span class="lf-muted">&check; Saved securely &middot; leave blank to keep current key</span>';
        }
        echo '<input type="password" name="lenful[api_key]" autocomplete="new-password" placeholder="' . ($has_key ? 'Leave blank to keep current key' : 'Paste your Lenful API key here') . '">';
        echo '</label>';

        // Step 2: Store selection (only if key exists)
        echo '<div class="lf-divider"></div>';
        echo '<div class="lf-section"><span class="lf-step">2</span><div><h2>Select your store</h2><p>' . ($has_key ? 'Choose which Lenful store receives your WooCommerce orders.' : 'Save your API key first, then your stores will appear here.') . '</p></div></div>';

        echo '<label class="lf-label">Lenful store<select name="lenful[store_id]" ' . (!$has_key ? 'disabled' : '') . '><option value="">Select a store</option>';
        if (is_array($stores)) {
            foreach ($stores as $store) {
                $id = (string) ($store['id'] ?? '');
                echo '<option value="' . esc_attr($id) . '" ' . selected($s['store_id'], $id, false) . '>' . esc_html(($store['name'] ?? $id) . ' · ' . ($store['platform'] ?? '')) . '</option>';
            }
        }
        echo '</select></label>';
        if (is_wp_error($stores)) {
            echo '<p class="lf-alert">Could not load stores: ' . esc_html($stores->get_error_message()) . '. Check your API key and try again.</p>';
        }

        // Auto-sync toggle (simple)
        echo '<div class="lf-divider"></div>';
        echo '<h2>Automatic sync</h2>';
        echo '<label class="lf-check"><input type="checkbox" name="lenful[auto_enabled]" value="1" ' . checked(!empty($s['auto_enabled']), true, false) . '><span><strong>Automatically sync new orders</strong><small>New paid orders in Processing or Completed status are sent to Lenful every 5 minutes. Already synced orders are never duplicated. Turning this off only stops sending new orders: once a store is selected, the plugin still checks Lenful in the background for the status and tracking of orders you already synced. To stop all order and tracking communication, clear the store selection above and save (while an API key is saved, this page still contacts Lenful to list your stores), or deactivate the plugin.</small></span></label>';

        // Advanced settings (collapsed by default)
        echo '<details style="margin-top:8px"><summary style="font-size:11px;font-weight:600;color:var(--lf-muted);cursor:pointer;margin-bottom:8px">Advanced sync settings</summary>';
        echo '<label class="lf-check"><input type="checkbox" name="lenful[only_paid]" value="1" ' . checked(!empty($s['only_paid']), true, false) . '><span><strong>Paid orders only</strong><small>Skip orders that WooCommerce does not consider paid.</small></span></label>';
        echo '<p class="lf-label">Allowed WooCommerce statuses</p><div class="lf-statusgrid">';
        foreach (wc_get_order_statuses() as $code => $label) {
            $value = str_replace('wc-', '', $code);
            echo '<label><input type="checkbox" name="lenful[statuses][]" value="' . esc_attr($code) . '" ' . checked(in_array($value, (array) $s['statuses'], true), true, false) . '> ' . esc_html($label) . '</label>';
        }
        echo '</div>';
        echo '<div class="lf-formgrid"><label class="lf-label">Look back (days)<input type="number" min="1" max="365" name="lenful[lookback_days]" value="' . esc_attr($s['lookback_days']) . '"></label><label class="lf-label">Batch size (per scan)<input type="number" min="1" max="10" name="lenful[batch_size]" value="' . esc_attr($s['batch_size']) . '"></label><label class="lf-label">Min order total ($)<input type="number" step="0.01" min="0" name="lenful[min_total]" value="' . esc_attr($s['min_total']) . '"></label></div>';
        echo '</details>';

        // Save + test buttons
        echo '<div style="display:flex;gap:8px;align-items:center;margin-top:18px">';
        echo '<button class="button button-primary lf-primary" style="margin:0">Save settings</button>';
        echo '</form>';
        echo '<form class="lf-check-form" method="post" action="' . esc_url(admin_url('admin-post.php')) . '" style="margin:0"><input type="hidden" name="action" value="lenful_woo_check">';
        wp_nonce_field('lenful_woo_check');
        echo '<button class="button button-secondary" ' . (!$has_key ? 'disabled' : '') . '>Test connection</button></form></div>';

        echo '</section>';

        // ── Sidebar: About Lenful ──
        echo '<aside class="lf-panel lf-aside">';

        // Lenful branding
        echo '<div class="lf-branding">';
        echo '<img class="lf-branding-logo" src="' . esc_url(plugins_url('assets/lenful-logo.svg', LENFUL_WOO_DIR . 'lenful-connect-for-woocommerce.php')) . '" alt="Lenful logo" width="140">';
        echo '<p class="lf-branding-subtitle">Print-on-Demand &amp; Dropship Fulfillment</p>';
        echo '</div>';

        echo '<p style="font-size:12px;line-height:1.6;color:var(--lf-ink)">Lenful is a full-service POD/dropship fulfillment platform. We handle printing, quality control, packaging, and worldwide shipping &mdash; so you can focus on designing products and growing your brand.</p>';

        echo '<div style="display:grid;grid-template-columns:1fr 1fr;gap:8px;margin:14px 0">';
        echo '<div style="text-align:center;padding:10px;background:var(--lf-soft);border-radius:8px;border:1px solid var(--lf-border)"><strong style="font-size:16px;display:block">500+</strong><span style="font-size:10px;color:var(--lf-muted)">Products</span></div>';
        echo '<div style="text-align:center;padding:10px;background:var(--lf-soft);border-radius:8px;border:1px solid var(--lf-border)"><strong style="font-size:16px;display:block">Worldwide</strong><span style="font-size:10px;color:var(--lf-muted)">Shipping</span></div>';
        echo '<div style="text-align:center;padding:10px;background:var(--lf-soft);border-radius:8px;border:1px solid var(--lf-border)"><strong style="font-size:16px;display:block">3&ndash;5 days</strong><span style="font-size:10px;color:var(--lf-muted)">Production</span></div>';
        echo '<div style="text-align:center;padding:10px;background:var(--lf-soft);border-radius:8px;border:1px solid var(--lf-border)"><strong style="font-size:16px;display:block">24/7</strong><span style="font-size:10px;color:var(--lf-muted)">Support</span></div>';
        echo '</div>';

        echo '<div class="lf-divider"></div>';

        echo '<h2 style="font-size:13px">Quick setup</h2>';
        echo '<ol class="lf-guide">';
        echo '<li><strong>Get your API key</strong><span>Log in at <a href="https://seller-v8.lenful.com" target="_blank" rel="noopener">seller-v8.lenful.com</a>, go to <strong>Profile &rarr; API Keys</strong>, and create a new key.</span></li>';
        echo '<li><strong>Paste &amp; save</strong><span>Paste the key above and click <strong>Save settings</strong>. Your stores will load automatically.</span></li>';
        echo '<li><strong>Select store &amp; save again</strong><span>Pick the store that matches this WooCommerce site, then save.</span></li>';
        echo '<li><strong>Start syncing</strong><span>Go to <strong>Orders &amp; Tracking</strong> and sync orders manually, or enable auto-sync above.</span></li>';
        echo '</ol>';

        echo '<div class="lf-divider"></div>';

        echo '<p style="font-size:11px;text-align:center"><a href="https://lenful.com" target="_blank" rel="noopener" style="color:#4f46e5;font-weight:600;text-decoration:none">lenful.com</a> &middot; <a href="https://seller-v8.lenful.com" target="_blank" rel="noopener" style="color:#4f46e5;font-weight:600;text-decoration:none">Seller Dashboard</a></p>';
        echo '<p class="lf-muted" style="font-size:10px;text-align:center;margin-top:6px">Don&rsquo;t have a Lenful account? <a href="https://seller-v8.lenful.com/register" target="_blank" rel="noopener" style="color:#4f46e5">Sign up free &rarr;</a></p>';

        echo '</aside></div>';
        self::footer();
    }

    public static function orders_page() {
        if (!self::capability()) { return; }
        self::header('Orders & Tracking', 'Manage your WooCommerce orders and synchronize them with Lenful fulfillment.');
        $view = self::filter_orders();
        // The forced re-check is a one-shot flag set by handle_refresh_link() (valid nonce + capability, then a clean redirect); otherwise this is a normal, cached view.
        self::status_for_orders($view['orders'], self::take_forced_refresh());
        $count_synced = $count_ready = $count_failed = 0;
        foreach ($view['orders'] as $order) {
            $state = self::sync_state($order);
            if ($state === 'synced') { $count_synced++; }
            elseif ($state === 'sync_failed') { $count_failed++; }
            elseif ($order->is_paid()) { $count_ready++; }
        }
        $auto = Lenful_Woo_Api::settings();

        // Alerts
        if (!Lenful_Woo_Api::configured()) {
            echo '<div class="lf-setup-card"><div class="lf-setup-icon"><span class="dashicons dashicons-cloud"></span></div><div class="lf-setup-body"><h3>Connect to Lenful</h3><p>Add your API key and select a destination store to start syncing orders to Lenful fulfillment.</p><a class="lf-btn-primary" href="' . esc_url(admin_url('admin.php?page=lenful-woo-settings')) . '">Open settings</a></div></div>';
        }
        $error = get_transient('lenful_woo_status_error');
        if ($error) { echo '<div class="lf-alert-banner lf-alert-error"><span><strong>Error:</strong> ' . esc_html($error) . '</span><button type="button" class="lf-alert-dismiss">&times;</button></div>'; delete_transient('lenful_woo_status_error'); }

        // KPI strip
        echo '<div class="lf-kpis">';
        echo '<div class="lf-kpi"><div><div class="lf-kpi-label">Total Orders</div><div class="lf-kpi-value">' . (int) $view['total'] . '</div></div><div class="lf-kpi-icon indigo"><span class="dashicons dashicons-cart"></span></div></div>';
        echo '<div class="lf-kpi"><div><div class="lf-kpi-label">Ready to Sync</div><div class="lf-kpi-value">' . (int) $count_ready . '</div></div><div class="lf-kpi-icon emerald"><span class="dashicons dashicons-upload"></span></div></div>';
        echo '<div class="lf-kpi"><div><div class="lf-kpi-label">Synced</div><div class="lf-kpi-value">' . (int) $count_synced . '</div></div><div class="lf-kpi-icon blue"><span class="dashicons dashicons-cloud-saved"></span></div></div>';
        echo '<div class="lf-kpi"><div><div class="lf-kpi-label">Sync Failed</div><div class="lf-kpi-value">' . (int) $count_failed . '</div></div><div class="lf-kpi-icon ' . ($count_failed > 0 ? 'rose' : 'slate') . '"><span class="dashicons dashicons-warning"></span></div></div>';
        echo '</div>';

        // Auto-sync status
        echo '<div class="lf-autosync-bar">';
        echo '<span class="lf-autosync-status ' . (!empty($auto['auto_enabled']) ? 'is-on' : 'is-off') . '"><span class="lf-dot"></span>' . (!empty($auto['auto_enabled']) ? 'Auto-sync active' : 'Auto-sync off') . '</span>';
        echo !empty($auto['auto_enabled']) ? '<span class="lf-muted">New paid orders sync every 5 min</span>' : '<a class="lf-autosync-link" href="' . esc_url(admin_url('admin.php?page=lenful-woo-settings')) . '">Enable in settings &rarr;</a>';
        echo '</div>';

        // Quick filter tabs
        $filters = self::list_filters();
        $sync_p = $filters['sync'];
        $pay_p = $filters['payment'];
        $active_tab = 'all';
        if ($sync_p === 'synced') { $active_tab = 'synced'; }
        elseif ($sync_p === 'sync_failed') { $active_tab = 'failed'; }
        elseif ($sync_p === 'unsynced' && $pay_p === 'paid') { $active_tab = 'ready'; }
        $tab_base = admin_url('admin.php');
        echo '<nav class="lf-tabs" role="tablist">';
        foreach (array(
            'all' => array('All orders', add_query_arg('page', 'lenful-woo-orders', $tab_base)),
            'ready' => array('Ready to sync', add_query_arg(array('page' => 'lenful-woo-orders', 'sync' => 'unsynced', 'payment' => 'paid'), $tab_base)),
            'synced' => array('Synced', add_query_arg(array('page' => 'lenful-woo-orders', 'sync' => 'synced'), $tab_base)),
            'failed' => array('Failed', add_query_arg(array('page' => 'lenful-woo-orders', 'sync' => 'sync_failed'), $tab_base)),
        ) as $tk => $td) {
            echo '<a class="lf-tab' . ($active_tab === $tk ? ' is-active' : '') . '" href="' . esc_url($td[1]) . '" role="tab">' . esc_html($td[0]) . '</a>';
        }
        echo '</nav>';

        // Filter bar
        $get_q = $filters['q'];
        $get_woo_status = $filters['status'];
        $get_payment = $filters['payment'];
        $get_sync = $filters['sync'];
        $get_from = $filters['from'];
        $get_to = $filters['to'];
        echo '<div class="lf-filterbar"><form method="get">';
        echo '<input type="hidden" name="page" value="lenful-woo-orders">';
        // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- svg_icon() returns wp_kses()-sanitized SVG markup.
        echo '<div class="lf-search-wrap">' . self::svg_icon('search') . '<input type="text" name="q" placeholder="Search order #, customer, SKU, tracking..." value="' . esc_attr($get_q) . '"></div>';
        echo '<select name="woo_status"><option value="">All statuses</option>';
        foreach (wc_get_order_statuses() as $value => $label) {
            $value = str_replace('wc-', '', $value);
            echo '<option value="' . esc_attr($value) . '" ' . selected($get_woo_status, $value, false) . '>' . esc_html($label) . '</option>';
        }
        echo '</select>';
        echo '<select name="payment"><option value="all">All payments</option><option value="paid" ' . selected($get_payment, 'paid', false) . '>Paid</option><option value="unpaid" ' . selected($get_payment, 'unpaid', false) . '>Unpaid</option></select>';
        echo '<select name="sync"><option value="all">All sync</option><option value="synced" ' . selected($get_sync, 'synced', false) . '>Synced</option><option value="unsynced" ' . selected($get_sync, 'unsynced', false) . '>Not synced</option><option value="sync_failed" ' . selected($get_sync, 'sync_failed', false) . '>Failed</option></select>';
        echo '<input type="date" name="from" value="' . esc_attr($get_from) . '" title="From date">';
        echo '<span class="lf-date-sep">&ndash;</span>';
        echo '<input type="date" name="to" value="' . esc_attr($get_to) . '" title="To date">';
        echo '<div class="lf-filter-actions"><button class="lf-btn-primary" type="submit">Filter</button><a class="lf-btn-secondary" href="' . esc_url(admin_url('admin.php?page=lenful-woo-orders')) . '">Reset</a></div>';
        echo '</form>';

        // Active filter chips
        $chips = array('q' => $get_q, 'woo_status' => $get_woo_status, 'payment' => $get_payment, 'sync' => $get_sync, 'from' => $get_from, 'to' => $get_to);
        $chip_labels = array('q' => 'Search', 'woo_status' => 'Status', 'payment' => 'Payment', 'sync' => 'Sync', 'from' => 'From', 'to' => 'To');
        $active = array();
        foreach ($chips as $key => $val) {
            if ($val !== '' && !(in_array($key, array('payment', 'sync'), true) && $val === 'all')) {
                $active[] = '<span class="lf-chip">' . esc_html($chip_labels[$key] . ': ' . $val) . ' <a class="lf-chip-x" href="' . esc_url(remove_query_arg($key, self::clean_list_url())) . '">&times;</a></span>';
            }
        }
        if ($active) {
            echo '<div class="lf-chips"><span class="lf-chips-label">Active:</span>' . wp_kses_post( implode('', $active) ) . '<a class="lf-chip-clear" href="' . esc_url(admin_url('admin.php?page=lenful-woo-orders')) . '">Clear all</a></div>';
        }
        echo '</div>'; // .lf-filterbar

        if ($view['capped']) { echo '<div class="lf-alert-banner lf-alert-info"><span>Showing latest 200 matching orders. Narrow the date range for older orders.</span></div>'; }

        // Table section
        echo '<div class="lf-table-section">';

        // Toolbar
        echo '<form id="lf-bulk" method="post" action="' . esc_url(admin_url('admin-post.php')) . '">';
        echo '<input type="hidden" name="action" value="lenful_woo_bulk">';
        wp_nonce_field('lenful_woo_bulk');
        echo '<div class="lf-toolbar"><div class="lf-toolbar-left">';
        echo '<label><input type="checkbox" id="lf-select-all"> Select all</label>';
        echo '<span class="lf-sep">&middot;</span>';
        echo '<span>Showing <strong>' . (int) count($view['orders']) . '</strong> of ' . (int) $view['total'] . '</span>';
        echo '<span id="lf-selected-count" class="lf-selected-badge lf-selected-idle">Selected: 0</span>';
        // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- svg_icon() returns wp_kses()-sanitized SVG markup.
        echo '<button type="submit" id="lf-bulk-sync-btn" class="lf-btn-primary" disabled ' . (!Lenful_Woo_Api::configured() ? 'disabled' : '') . '>' . self::svg_icon('refresh') . ' <span class="lf-bulk-label">Sync selected</span></button>';
        echo '</div></div>';

        // Table
        echo '<div class="lf-table-wrap"><table class="lf-table"><thead><tr>';
        echo '<th style="width:32px"></th><th>Order & Customer</th><th>Statuses & Tracking</th><th>Products</th><th style="text-align:right">Financials</th><th style="text-align:right;width:120px">Actions</th>';
        echo '</tr></thead><tbody>';

        foreach ($view['orders'] as $order) {
            $oid = (int) $order->get_id();
            $sync_s = self::sync_state($order);
            list($cost, $profit, $margin) = self::price_stats($order);
            $detail_url = add_query_arg(array('page' => 'lenful-woo-order', 'order_id' => $oid), admin_url('admin.php'));
            $customer = trim($order->get_billing_first_name() . ' ' . $order->get_billing_last_name());

            echo '<tr data-order-id="' . (int) $oid . '" ' . ($sync_s === 'synced' ? 'data-synced="1"' : '') . '>';

            // Checkbox
            echo '<td><input type="checkbox" class="lf-order-select" name="order_ids[]" value="' . (int) $oid . '"></td>';

            // Order & customer
            echo '<td><div class="lf-cell-order"><div>';
            echo '<div class="lf-cell-order-info"><a class="lf-order-id" href="#" data-open-drawer="' . (int) $oid . '">#' . esc_html($order->get_order_number()) . '</a>';
            // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- svg_icon() returns wp_kses()-sanitized SVG markup.
            echo '<button type="button" class="lf-copy-btn" data-copy="' . esc_attr($order->get_order_number()) . '" title="Copy order #">' . self::svg_icon('copy') . '</button></div>';
            echo '<div class="lf-cell-customer">' . esc_html($customer ?: $order->get_billing_email()) . '</div>';
            echo '<div class="lf-cell-date">' . esc_html($order->get_date_created() ? $order->get_date_created()->date_i18n('M j, Y') : '') . '</div>';
            echo '</div></div></td>';

            // Statuses & tracking — payment_badge()/woo_status_badge()/sync_status_badge()/tracking_pill() escape every dynamic fragment via esc_html()/esc_attr() internally before returning.
            echo '<td><div class="lf-badges">';
            echo wp_kses_post( self::payment_badge($order) );
            echo wp_kses_post( self::woo_status_badge($order) );
            echo wp_kses_post( self::sync_status_badge($order) );
            echo '</div>';
            $pill = self::tracking_pill($order);
            if ($pill) { echo '<div style="margin-top:3px">' . wp_kses_post( $pill ) . '</div>'; }
            echo '</td>';

            echo '<td>' . wp_kses_post( self::product_cell($order) ) . '</td>';

            // Financials — amount() only formats an already-validated int cents value as "$x.xx", no user input.
            echo '<td class="lf-cell-money">';
            echo '<span class="lf-money-sale">' . wp_kses_post($order->get_formatted_order_total()) . '</span>';
            echo '<span class="lf-money-sep">/</span>';
            // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
            echo '<span class="lf-money-cost">' . ($cost !== null ? self::amount($cost) : '&mdash;') . '</span>';
            if ($margin !== null) {
                // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
                echo '<div class="lf-money-margin ' . esc_attr(self::margin_class($margin)) . '">' . ($profit >= 0 ? '+' : '') . self::amount($profit) . ' &middot; ' . esc_html($margin) . '%</div>';
            }
            echo '</td>';

            // Actions
            echo '<td><div class="lf-cell-actions">';
            if ($sync_s !== 'synced') {
                echo '<button type="submit" form="lf-single-' . (int) $oid . '" class="lf-sync-btn ' . ($sync_s === 'sync_failed' ? 'retry' : 'sync') . ' lf-single-sync" ' . (!Lenful_Woo_Api::configured() ? 'disabled' : '') . '>' . ($sync_s === 'sync_failed' ? 'Retry' : 'Sync') . '</button>';
            } else {
                // Đơn đã ở inbox Lenful (linked hay chưa): kéo tracking THẬT từ Lenful (refresh_order). Chưa linked ⇒ báo còn ở inbox.
                echo '<button type="submit" form="lf-refresh-' . (int) $oid . '" class="lf-sync-btn sync lf-single-refresh" ' . (!Lenful_Woo_Api::configured() ? 'disabled' : '') . '>Sync tracking</button>';
            }
            // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- svg_icon() returns wp_kses()-sanitized SVG markup.
            echo '<a class="lf-icon-btn" href="#" data-open-drawer="' . (int) $oid . '" title="Details & Tracking">' . self::svg_icon('eye') . '</a>';
            // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- svg_icon() returns wp_kses()-sanitized SVG markup.
            echo '<a class="lf-icon-btn" href="' . esc_url($detail_url) . '" title="Full detail page">' . self::svg_icon('external') . '</a>';
            echo '</div></td>';

            echo '</tr>';
        }

        if (!$view['orders']) {
            echo '<tr><td colspan="6"><div class="lf-empty"><h3>No orders found</h3><p>Try a wider date range or different status filters.</p></div></td></tr>';
        }
        echo '</tbody></table></div>';
        echo '</form>'; // close #lf-bulk

        // Single sync forms (outside table)
        foreach ($view['orders'] as $order) {
            $oid = (int) $order->get_id();
            echo '<form id="lf-single-' . (int) $oid . '" method="post" action="' . esc_url(admin_url('admin-post.php')) . '" style="display:none"><input type="hidden" name="action" value="lenful_woo_single"><input type="hidden" name="order_id" value="' . (int) $oid . '">';
            wp_nonce_field('lenful_woo_single');
            echo '</form>';
            // Form "Sync tracking" cho đơn đã sync (dùng lại handler refresh có sẵn: nonce + capability + refresh_order).
            echo '<form id="lf-refresh-' . (int) $oid . '" method="post" action="' . esc_url(admin_url('admin-post.php')) . '" style="display:none"><input type="hidden" name="action" value="lenful_woo_refresh"><input type="hidden" name="order_id" value="' . (int) $oid . '">';
            wp_nonce_field('lenful_woo_refresh');
            echo '</form>';
        }

        // Pagination
        $pages = max(1, (int) ceil($view['total'] / 20));
        $page_base = self::clean_list_url();
        if ($pages > 1) {
            echo '<div class="lf-pagination">';
            echo '<span>Page <strong>' . (int) $view['page'] . '</strong> of <strong>' . (int) $pages . '</strong></span>';
            echo '<div class="lf-page-btns">';
            if ($view['page'] > 1) {
                echo '<a class="lf-page-btn" href="' . esc_url(add_query_arg('paged', $view['page'] - 1, $page_base)) . '">&laquo; Prev</a>';
            }
            for ($i = max(1, $view['page'] - 2); $i <= min($pages, $view['page'] + 2); $i++) {
                echo '<a class="lf-page-btn ' . ($view['page'] === $i ? 'is-active' : '') . '" href="' . esc_url(add_query_arg('paged', $i, $page_base)) . '">' . (int) $i . '</a>';
            }
            if ($view['page'] < $pages) {
                echo '<a class="lf-page-btn" href="' . esc_url(add_query_arg('paged', $view['page'] + 1, $page_base)) . '">Next &raquo;</a>';
            }
            echo '</div></div>';
        }
        echo '</div>'; // .lf-table-section

        // Drawer overlay (rendered once, JS populates content)
        echo '<div id="lf-drawer-overlay" class="lf-drawer-overlay">';
        echo '<div class="lf-drawer"><div class="lf-drawer-header">';
        echo '<div class="lf-drawer-header-top"><div><h2 class="lf-drawer-title">Order Details</h2><p class="lf-drawer-sub">Tracking, items, and sync history</p></div>';
        // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- svg_icon() returns wp_kses()-sanitized SVG markup.
        echo '<button type="button" class="lf-drawer-close" aria-label="Close drawer">' . self::svg_icon('close') . '</button></div>';
        echo '<div class="lf-drawer-tabs">';
        // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- svg_icon() returns wp_kses()-sanitized SVG markup.
        echo '<button type="button" class="lf-drawer-tab is-active" data-lf-tab="tracking">' . self::svg_icon('truck') . ' Tracking</button>';
        echo '<button type="button" class="lf-drawer-tab" data-lf-tab="items">Items & Financials</button>';
        // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- svg_icon() returns wp_kses()-sanitized SVG markup.
        echo '<button type="button" class="lf-drawer-tab" data-lf-tab="logs">' . self::svg_icon('history') . ' Sync Logs</button>';
        echo '</div></div>';
        echo '<div class="lf-drawer-body"></div>';
        echo '</div></div>';

        foreach ($view['orders'] as $order) {
            echo '<div id="lf-drawer-data-' . (int) $order->get_id() . '" style="display:none">' . wp_kses_post( self::render_drawer_content($order) ) . '</div>';
        }

        self::footer();
    }

    public static function order_page() {
        if (!self::capability()) { return; }
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only detail page, no state change.
        $order = wc_get_order(self::int_param($_GET['order_id'] ?? 0));
        if (!$order) { wp_die('Order not found'); }
        self::header('Order #' . $order->get_order_number(), 'Tracking, items, cost and sync details for this order.');
        $detail = (array) $order->get_meta('_lenful_order_cache', true);
        $groups = self::tracking_groups($order);
        $events = (array) $order->get_meta('_lenful_event_cache', true);
        list($cost, $profit, $margin) = self::price_stats($order);
        $go_back = admin_url('admin.php?page=lenful-woo-orders');
        $customer = trim($order->get_billing_first_name() . ' ' . $order->get_billing_last_name());
        $linked = (string) $order->get_meta('_lenful_linked_order_id', true);

        echo '<p><a class="lf-btn-secondary" href="' . esc_url($go_back) . '">&larr; Back to orders</a></p>';

        // Status badges row
        echo '<div style="display:flex;align-items:center;gap:8px;flex-wrap:wrap;margin-bottom:12px">';
        echo wp_kses_post( self::payment_badge($order) . self::woo_status_badge($order) . self::sync_status_badge($order) );
        if ($customer) { echo '<span class="lf-muted">&middot; ' . esc_html($customer) . '</span>'; }
        echo '<span class="lf-muted">&middot; ' . esc_html($order->get_date_created() ? $order->get_date_created()->date_i18n('M j, Y H:i') : '') . '</span>';
        echo '</div>';

        // Financial KPIs
        echo '<div class="lf-financial-grid" style="margin-bottom:12px">';
        echo '<div class="lf-fin-card"><span>WC Revenue</span><strong>' . wp_kses_post($order->get_formatted_order_total()) . '</strong></div>';
        // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- amount() returns esc_html()-escaped plain text.
        echo '<div class="lf-fin-card"><span>Lenful Cost (USD)</span><strong>' . ($cost !== null ? self::amount($cost) : '&mdash;') . '</strong></div>';
        // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- amount() returns esc_html()-escaped plain text.
        echo '<div class="lf-fin-card"><span>Gross Profit</span><strong class="' . ($profit !== null && $profit < 0 ? 'lf-loss' : 'lf-profit') . '">' . ($profit !== null ? ($profit >= 0 ? '+' : '') . self::amount($profit) : '&mdash;') . '</strong></div>';
        echo '<div class="lf-fin-card"><span>Margin</span><strong>' . ($margin !== null ? esc_html($margin) . '%' : '&mdash;') . '</strong></div>';
        echo '</div>';

        if ($order->get_currency() !== 'USD') { echo '<div class="lf-alert-banner lf-alert-info"><span>Profit comparison unavailable: Woo order is ' . esc_html($order->get_currency()) . ' while Lenful charges USD.</span></div>'; }

        // Refresh bar
        echo '<div style="display:flex;align-items:center;justify-content:space-between;gap:8px;flex-wrap:wrap;margin-bottom:12px;padding:8px 12px;background:var(--lf-soft);border:1px solid var(--lf-border);border-radius:8px;font-size:12px">';
        echo '<span class="lf-muted">Synced: ' . esc_html($order->get_meta('_lenful_last_synced_at', true) ?: '&mdash;') . ' &middot; Refreshed: ' . esc_html($order->get_meta('_lenful_last_refreshed_at', true) ?: 'Never') . '</span>';
        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" style="margin:0"><input type="hidden" name="action" value="lenful_woo_refresh"><input type="hidden" name="order_id" value="' . (int) $order->get_id() . '">';
        wp_nonce_field('lenful_woo_refresh');
        // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- svg_icon() returns wp_kses()-sanitized SVG markup.
        echo '<button class="lf-btn-primary" ' . (!Lenful_Woo_Api::configured() ? 'disabled' : '') . '>' . self::svg_icon('refresh') . ' Refresh tracking</button></form></div>';

        if (!$order->get_meta('_lenful_inbox_id', true)) {
            echo '<div class="lf-panel" style="text-align:center;padding:40px"><h3>Not synced</h3><p class="lf-muted">Select this order from the Orders dashboard to sync it to Lenful.</p></div>';
            self::footer();
            return;
        }
        if (!$linked) {
            echo '<div class="lf-alert-banner lf-alert-info"><span>Synced to Lenful inbox, awaiting fulfillment link. No item tracking or cost exists yet.</span></div>';
            self::footer();
            return;
        }

        // Tabs
        echo '<nav style="display:flex;gap:16px;border-bottom:1px solid var(--lf-border);margin-bottom:16px">';
        echo '<button type="button" class="lf-drawer-tab is-active" data-lf-page-tab="tracking">Tracking</button>';
        echo '<button type="button" class="lf-drawer-tab" data-lf-page-tab="financials">Items & Financials</button>';
        echo '<button type="button" class="lf-drawer-tab" data-lf-page-tab="history">API & Sync Logs</button>';
        echo '</nav>';

        // Tab 1: Tracking
        echo '<section id="lf-tab-tracking" class="lf-tab-panel">';
        $ship = isset($detail['shipping_method_code']) && $detail['shipping_method_code'] !== null ? 'Method #' . $detail['shipping_method_code'] : 'Not assigned';
        echo '<div class="lf-panel" style="margin-bottom:12px"><p><strong>Lenful order:</strong> ' . esc_html($detail['code'] ?? '') . ' <span class="lf-muted">&middot; ' . esc_html($detail['workflow_status'] ?? '') . ' &middot; ' . esc_html($detail['payment_status'] ?? '') . '</span></p><p><strong>Shipping:</strong> ' . esc_html($ship) . '</p></div>';

        foreach ((array) ($detail['items'] ?? array()) as $item) {
            $id = (string) ($item['id'] ?? '');
            $trackings = $groups[$id] ?? array();
            // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- amount() returns esc_html()-escaped plain text.
            echo '<div class="lf-shipment-card" style="margin-bottom:12px"><h3>' . esc_html($item['product_name'] ?? 'Product') . '</h3><p class="lf-muted">SKU: ' . esc_html($item['sku'] ?? '') . ' &middot; Qty: ' . (int) ($item['quantity'] ?? 0) . ' &middot; ' . (isset($item['item_revenue']) ? self::amount($item['item_revenue']) : '&mdash;') . '</p>';
            if (!$trackings) { echo '<p class="lf-muted">No tracking assigned to this item.</p>'; }
            foreach ($trackings as $t) {
                $tn = (string) ($t['tracking_number'] ?? '');
                $carrier = (string) ($t['carrier'] ?? 'Carrier');
                $status_raw = strtolower((string) ($t['status'] ?? ''));
                $stage_index = strpos($status_raw, 'delivered') !== false ? 3 : (strpos($status_raw, 'out for delivery') !== false ? 2 : (strpos($status_raw, 'transit') !== false ? 1 : 0));
                $stages = array('Info received', 'In transit', 'Out for delivery', 'Delivered');

                echo '<div style="margin-top:10px;padding-top:10px;border-top:1px solid var(--lf-border)">';
                // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- svg_icon() returns wp_kses()-sanitized SVG markup.
                echo '<p><strong>' . esc_html($carrier) . '</strong> &middot; <span style="font-family:monospace">' . esc_html($tn) . '</span> <button type="button" class="lf-copy-btn" data-copy="' . esc_attr($tn) . '">' . self::svg_icon('copy') . '</button> ' . (empty($t['is_current']) ? '<span class="lf-badge lf-b-unsynced">Previous</span>' : '<span class="lf-badge lf-b-synced">Active</span>') . '</p>';
                echo '<div class="lf-stagebar">';
                foreach ($stages as $si => $sl) { echo '<span class="' . ($si <= $stage_index ? 'is-done' : '') . '"><i></i>' . esc_html($sl) . '</span>'; }
                echo '</div>';
                // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- svg_icon() returns wp_kses()-sanitized SVG markup.
                echo '<p><a class="lf-track-external" href="' . esc_url('https://t.17track.net/en#nums=' . rawurlencode($tn)) . '" target="_blank" rel="noopener">Open in 17TRACK ' . self::svg_icon('external') . '</a></p>';

                $track_events = array_values(array_filter((array) ($events['items'] ?? array()), static function ($ev) use ($id, $tn) { return ($ev['order_item_id'] ?? '') === $id && ($ev['tracking_number'] ?? '') === $tn; }));
                if (empty($events['available'])) { echo '<p class="lf-muted">Event timeline unavailable from this Lenful server.</p>'; }
                elseif (!$track_events) { echo '<p class="lf-muted">No carrier scan events yet.</p>'; }
                else {
                    echo '<ol class="lf-timeline">';
                    foreach ($track_events as $ev) {
                        echo '<li><time>' . esc_html($ev['event_time'] ?? '') . '</time><strong>' . esc_html($ev['description'] ?? $ev['stage'] ?? 'Event') . '</strong><span>' . esc_html($ev['location'] ?? '') . '</span></li>';
                    }
                    echo '</ol>';
                }
                echo '</div>';
            }
            echo '</div>'; // .lf-shipment-card
        }
        if (self::sync_state($order) === 'synced' && !self::has_current_tracking($groups)) { echo '<p class="lf-muted">No active tracking has been assigned by Lenful yet.</p>'; }
        echo '</section>';

        // Tab 2: Items & Financials
        echo '<section id="lf-tab-financials" class="lf-tab-panel" hidden>';
        echo '<div class="lf-drawer-items" style="margin-bottom:12px">';
        foreach ($order->get_items('line_item') as $item) {
            $product = $item->get_product();
            $img = $product && $product->get_image_id() ? wp_get_attachment_image_url($product->get_image_id(), 'thumbnail') : '';
            $sku = $product ? $product->get_sku() : '';
            echo '<div class="lf-drawer-item">';
            if ($img) { echo '<img src="' . esc_url($img) . '" alt="" width="40" height="40" loading="lazy">'; }
            echo '<div class="lf-drawer-item-info"><strong>' . esc_html($item->get_name()) . '</strong><small>SKU: ' . esc_html($sku ?: 'N/A') . ' &middot; Qty: ' . (int) $item->get_quantity() . ' &middot; ' . wp_kses_post(wc_price($item->get_total())) . '</small></div></div>';
        }
        echo '</div>';
        echo '<p class="lf-muted">Cost and margin are shown only for USD orders linked to a real Lenful fulfillment order.</p>';
        echo '</section>';

        // Tab 3: Logs
        echo '<section id="lf-tab-history" class="lf-tab-panel" hidden>';
        echo '<div class="lf-logs">';
        echo '<div class="lf-log-entry"><span class="lf-log-dot info"></span><div><span class="lf-log-event">WooCommerce order created</span><span class="lf-log-detail">Order #' . esc_html($order->get_order_number()) . '</span><span class="lf-log-time">' . esc_html($order->get_date_created() ? $order->get_date_created()->date_i18n('M j, Y H:i') : 'Unknown') . '</span></div></div>';
        $synced_at = $order->get_meta('_lenful_last_synced_at', true);
        if ($synced_at) {
            echo '<div class="lf-log-entry"><span class="lf-log-dot success"></span><div><span class="lf-log-event">Synced to Lenful inbox</span><span class="lf-log-detail">Status: ' . esc_html($order->get_meta('_lenful_sync_status', true) ?: 'received') . '</span><span class="lf-log-time">' . esc_html($synced_at) . '</span></div></div>';
        }
        if ($linked) {
            echo '<div class="lf-log-entry"><span class="lf-log-dot success"></span><div><span class="lf-log-event">Linked to fulfillment order</span><span class="lf-log-detail">' . esc_html($detail['code'] ?? $linked) . '</span></div></div>';
        }
        $refreshed_at = $order->get_meta('_lenful_last_refreshed_at', true);
        if ($refreshed_at) {
            echo '<div class="lf-log-entry"><span class="lf-log-dot info"></span><div><span class="lf-log-event">Tracking data refreshed</span><span class="lf-log-time">' . esc_html($refreshed_at) . '</span></div></div>';
        }
        echo '</div>';
        echo '<p class="lf-muted" style="margin-top:12px">Request bodies and credentials are not rendered by this extension. Server errors remain in the WooCommerce logger.</p>';
        echo '</section>';

        if (empty($events['available'])) { echo '<div class="lf-alert-banner lf-alert-info" style="margin-top:12px"><span>This V8 installation does not return tracking-event history. Update V8 for complete timelines.</span></div>'; }
        if (isset($events['total']) && count((array) ($events['items'] ?? array())) < (int) $events['total']) { echo '<div class="lf-alert-banner lf-alert-info" style="margin-top:8px"><span>This order has more than 500 scan events. Only the first 500 are displayed.</span></div>'; }
        self::footer();
    }
}
