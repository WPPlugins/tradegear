<?php
/**
 * WooCommerce order help: verified lookup, delivery status and the one permitted amendment.
 *
 * This is the merchant-side adapter. It resolves a reference through Woo CRUD, reads the order
 * through Woo (HPOS and legacy storage), submits that native snapshot to Spring, and — after
 * Spring has claimed and journaled a confirmed proposal — performs the exact frozen patch and
 * posts an authenticated result back. The browser never receives a Woo credential and the cloud
 * never calls a merchant URL.
 *
 * Cancellations, refunds, deletions, payment/fulfilment status and quantity/price changes have
 * no route here. The patch is allowlisted by the server and re-checked against this store before
 * the write; a generic field map cannot become one of those operations.
 */
if (!defined('ABSPATH')) { exit; }
if (!defined('TRADEGEAR_LOADED')) { exit; }

class TradeGear_Orders
{
    const ROUTE = 'sd-translate/v1';
    // The per-site key that signs "ask about this order" email links, fetched from the
    // assistant service by cron. Kept out of the autoloaded options.
    const LINK_OPTION = 'tradegear_order_link';
    // The service's answer about what this site may do. The workspace owns the switch; this
    // copy is refreshed hourly so a connection-code site follows it without a local checkbox.
    const CAPABILITIES_OPTION = 'tradegear_order_capabilities';

    /** Everything order help needs except the feature switch: a usable credential and Woo. */
    public static function credentials_ready(?array $cfg = null): bool
    {
        $cfg = $cfg ?? TradeGear_Assistant::config();
        return !empty($cfg['enabled'])
            && is_string($cfg['commerce_key'] ?? null) && strlen((string)$cfg['commerce_key']) >= 32
            && is_string($cfg['api_url'] ?? null) && strpos((string)$cfg['api_url'], 'https://') === 0
            && is_string($cfg['site_id'] ?? null) && preg_match('/^[a-zA-Z0-9_-]{1,80}$/D', (string)$cfg['site_id'])
            && class_exists('WooCommerce');
    }

    /** The workspace's lookup switch. Manual installations keep their local option. */
    public static function lookup_on(array $cfg): bool
    {
        if (TradeGear_Config::manual_connection()) { return !empty($cfg['orders_enabled']); }
        $capabilities = get_option(self::CAPABILITIES_OPTION, null);
        return is_array($capabilities) && ($capabilities['lookup'] ?? null) === true;
    }

    /** The workspace's amendment switch; it can never be on while lookup is off. */
    public static function amendments_on(array $cfg): bool
    {
        if (TradeGear_Config::manual_connection()) {
            return !empty($cfg['orders_enabled']) && !empty($cfg['amendments_enabled']);
        }
        $capabilities = get_option(self::CAPABILITIES_OPTION, null);
        return is_array($capabilities) && ($capabilities['lookup'] ?? null) === true
            && ($capabilities['amendments'] ?? null) === true;
    }

    public static function configured(?array $cfg = null): bool
    {
        $cfg = $cfg ?? TradeGear_Assistant::config();
        return self::credentials_ready($cfg) && self::lookup_on($cfg);
    }

    public static function public_config(array $cfg): array
    {
        return [
            'base' => rest_url(self::ROUTE . '/assistant/orders/'),
            'amendments' => self::amendments_on($cfg),
            'cutoff' => (string)($cfg['order_cutoff'] ?? 'before_dispatch'),
            'shopName' => html_entity_decode(get_bloginfo('name'), ENT_QUOTES, 'UTF-8'),
        ];
    }

    public static function register(): void
    {
        add_action('rest_api_init', [self::class, 'routes']);
        // A status change is enqueued, not sent inline: checkout and admin saves must not wait
        // on the assistant service. A missed event is harmless; the bounded reconciliation is
        // the next step that reads the canonical state.
        add_action('woocommerce_order_status_changed', [self::class, 'status_changed'], 10, 4);
        add_action('tradegear_order_event', [self::class, 'deliver_event'], 10, 4);
        // The link is built from a cached key only; an email must never wait on the network.
        add_action('woocommerce_email_after_order_table', [self::class, 'email_link'], 20, 4);
        add_action('tradegear_order_link_refresh', [self::class, 'refresh_link_key']);
        // Follow the workspace switch without an admin visit: one hourly read of the site's
        // capabilities refreshes both the feature state and the email-link key.
        add_action('init', [self::class, 'ensure_schedule']);
        // Ask for the key when the merchant is in the admin too, so the first customer email
        // after order help is switched on already carries the link.
        add_action('admin_init', [self::class, 'warm_link_key']);
    }

    public static function ensure_schedule(): void
    {
        if (!self::credentials_ready()) { return; }
        if (wp_next_scheduled('tradegear_order_link_refresh') === false) {
            wp_schedule_event(time(), 'hourly', 'tradegear_order_link_refresh');
        }
    }

    public static function warm_link_key(): void
    {
        if (self::credentials_ready()) {
            $capabilities = get_option(self::CAPABILITIES_OPTION, null);
            $fetched = is_array($capabilities) && is_int($capabilities['fetched'] ?? null)
                ? $capabilities['fetched'] : null;
            if ($fetched === null || time() - $fetched > 10 * 60) {
                // Never a blocking HTTP call in admin_init: cron does the read.
                wp_schedule_single_event(time(), 'tradegear_order_link_refresh');
            }
        }
        if (self::configured()) { self::link_key(time()); }
    }

    public static function status_changed($orderId, $from, $to, $order): void
    {
        if (!self::configured() || !($order instanceof WC_Order)) { return; }
        $modified = $order->get_date_modified();
        $stamp = $modified instanceof WC_DateTime ? $modified->getTimestamp() : time();
        $eventId = 'woo:' . (int)$orderId . ':' . (string)$to . ':' . (int)$stamp;
        $occurred = gmdate(DATE_ATOM, (int)$stamp);
        if (function_exists('wp_schedule_single_event')) {
            wp_schedule_single_event(time() + 5, 'tradegear_order_event',
                [(int)$orderId, (string)$to, $eventId, $occurred]);
        }
    }

    public static function deliver_event($orderId, $kind, $eventId, $occurred): void
    {
        if (!self::configured() || !function_exists('wc_get_order')) { return; }
        $order = wc_get_order((int)$orderId);
        if (!($order instanceof WC_Order)) { return; }
        self::call('commerce/events', [
            'eventId' => (string)$eventId, 'orderId' => (string)$order->get_id(),
            'kind' => (string)$kind, 'occurredAt' => (string)$occurred,
            'order' => self::snapshot($order),
        ]);
    }

    public static function routes(): void
    {
        $routes = [
            'start' => 'order_start', 'verify' => 'order_verify', 'summary' => 'order_summary',
            'amend' => 'order_amend', 'confirm' => 'order_confirm',
            'case-offer' => 'case_offer', 'case-accept' => 'case_accept',
            'case-status' => 'case_status', 'case-message' => 'case_message',
            'link' => 'order_link',
        ];
        foreach ($routes as $path => $method) {
            register_rest_route(self::ROUTE, '/assistant/orders/' . $path, [
                'methods' => 'POST',
                'callback' => [self::class, $method],
                'permission_callback' => [self::class, 'permission'],
            ]);
        }
    }

    public static function permission($request)
    {
        if (!self::configured()) {
            return new WP_Error('orders_off', __('Order help is not available.', 'tradegear'), ['status' => 503]);
        }
        return TradeGear_Assistant::permission($request);
    }

    /** The visitor's signed cookie and CSRF, the same proof the chat transport uses. */
    private static function session($request): string
    {
        $visitor = TradeGear_Assistant::visitor();
        if ($visitor === '' || !hash_equals(TradeGear_Assistant::csrf($visitor),
                (string)$request->get_header('x-sd-assistant-csrf'))) {
            return '';
        }
        return $visitor;
    }

    private static function limited(string $visitor, int $limit = 10, string $scope = 'orders'): bool
    {
        // One counter per action: a visitor who verifies an order must still be able to open a
        // case afterwards. Sharing one low counter made the later action look like abuse.
        return TradeGear_Assistant::rate_limit('orders-' . $scope . ':' . $visitor, $limit)
            && TradeGear_Assistant::rate_limit('orders-' . $scope . '-ip:'
                . sanitize_text_field(wp_unslash($_SERVER['REMOTE_ADDR'] ?? 'unknown')), $limit * 4);
    }

    private static function response(array $body, int $status = 200)
    {
        return new WP_REST_Response($body, $status, [
            'Cache-Control' => 'no-store, private', 'X-Content-Type-Options' => 'nosniff',
            'X-Robots-Tag' => 'noindex, nofollow',
        ]);
    }

    // ---- order journey ------------------------------------------------------------------

    public static function order_start($request)
    {
        $visitor = self::session($request);
        if ($visitor === '') { return self::response(['error' => __('Session expired. Reopen the chat.', 'tradegear')], 403); }
        if (!self::limited($visitor, 10, 'start')) { return self::response(['error' => __('Please wait before trying again.', 'tradegear')], 429); }
        $body = $request->get_json_params();
        $locator = is_array($body) && is_string($body['locator'] ?? null) ? trim($body['locator']) : '';
        $email = is_array($body) && is_string($body['email'] ?? null) ? trim($body['email']) : '';
        $language = is_array($body) && is_string($body['language'] ?? null) ? $body['language'] : 'en';
        if ($locator === '' || mb_strlen($locator) > 120 || $email === '' || mb_strlen($email) > 254
            || !is_email($email) || !TradeGear_Config::valid_language($language)) {
            return self::response(['error' => __('Check the order reference and email.', 'tradegear')], 400);
        }
        $order = self::find_order($locator);
        // The snapshot is evidence, not authority. If no exact order is found, Spring still
        // returns the same acknowledgement and this site learns nothing from the difference.
        if ($order instanceof WC_Order) { self::submit_snapshot($order); }
        [$status, $answer] = self::call('commerce/verifications', [
            'sessionId' => $visitor, 'locator' => $locator, 'email' => $email, 'language' => $language,
        ]);
        return self::respond($status, $answer);
    }

    /**
     * The cached signing key, or null when there is no usable one. A missing or stale key
     * asks cron for a refresh without making the caller wait; the caller simply omits the link.
     */
    public static function link_key(int $now): ?array
    {
        $saved = get_option(self::LINK_OPTION, null);
        $fetched = is_array($saved) && is_int($saved['fetched'] ?? null) ? $saved['fetched'] : null;
        $valid = is_array($saved) && $fetched !== null
            && is_string($saved['key'] ?? null) && preg_match('/^[0-9a-f]{64}$/D', $saved['key']) === 1
            && is_int($saved['days'] ?? null) && $saved['days'] >= 1 && $saved['days'] <= 60
            && $now - $fetched <= 7 * 86400;
        if (($fetched === null || $now - $fetched > 12 * 3600)
            && wp_next_scheduled('tradegear_order_link_refresh') === false) {
            // Scheduled for now: the next cron pass fetches the key before the next email.
            wp_schedule_single_event($now, 'tradegear_order_link_refresh');
        }
        return $valid ? $saved : null;
    }

    /** Cron: read the site capabilities and cache the email-link key, or forget it. */
    public static function refresh_link_key(): void
    {
        // The credential check, not the feature check: this is how a connection-code site
        // learns whether the workspace has order help on.
        if (!self::credentials_ready()) { return; }
        [$status, $body] = self::call('commerce/capabilities', null, 'GET');
        if ($status === 200) {
            update_option(self::CAPABILITIES_OPTION, [
                'lookup' => ($body['lookup'] ?? null) === true,
                'amendments' => ($body['amendments'] ?? null) === true,
                'fetched' => time(),
            ], false);
        } elseif (in_array($status, [401, 403, 404], true)) {
            // The credential or the site is gone: order help is off, not merely unavailable.
            update_option(self::CAPABILITIES_OPTION,
                ['lookup' => false, 'amendments' => false, 'fetched' => time()], false);
            delete_option(self::LINK_OPTION);
            return;
        } else {
            return; // A transient failure never turns order help off or invalidates a key.
        }
        $link = is_array($body['orderLink'] ?? null) ? $body['orderLink'] : null;
        $key = is_string($link['key'] ?? null) ? $link['key'] : '';
        $days = $link['days'] ?? null;
        if (preg_match('/^[0-9a-f]{64}$/D', $key) === 1 && is_int($days) && $days >= 1 && $days <= 60) {
            update_option(self::LINK_OPTION,
                ['key' => $key, 'days' => $days, 'fetched' => time()], false);
            return;
        }
        // Links are not allowed for this site (any more): stop printing them.
        delete_option(self::LINK_OPTION);
    }

    /** The pinned token format. The service verifies it; this site only signs it. */
    public static function link_token(string $orderId, int $expires, string $key): string
    {
        $encoded = rtrim(strtr(base64_encode($orderId), '+/', '-_'), '=');
        $mac = hash_hmac('sha256', "order-link\nv1\n" . $orderId . "\n" . $expires, $key);
        return 'v1.' . $encoded . '.' . $expires . '.' . $mac;
    }

    /**
     * Adds the link to a customer email. This runs while an email is being sent, so it reads
     * only a cached key and never contacts the assistant service.
     */
    public static function email_link($order, $sent_to_admin, $plain_text, $email = null): void
    {
        if (!empty($sent_to_admin) || !self::configured() || !($order instanceof WC_Order)) { return; }
        $emailId = is_object($email) && isset($email->id) && is_string($email->id) ? $email->id : '';
        $allowed = apply_filters('tradegear_order_link_emails', ['customer_processing_order',
            'customer_completed_order', 'customer_on_hold_order', 'customer_invoice',
            'customer_note', 'customer_refunded_order', 'customer_partially_refunded_order']);
        if (!is_array($allowed) || !in_array($emailId, $allowed, true)) { return; }
        $now = time();
        $key = self::link_key($now);
        if ($key === null) { return; }
        $expires = $now + ((int)$key['days'] * 86400);
        // The token goes in the fragment: it never reaches web-server logs or link scanners.
        $url = home_url('/') . '#tradegear-order=' . self::link_token((string)$order->get_id(), $expires, $key['key']);
        if ($plain_text) {
            echo "\n" . esc_html__('Questions about this order? Ask here:', 'tradegear') . ' ' . esc_url_raw($url) . "\n";
            return;
        }
        echo '<p class="tradegear-order-link"><a href="' . esc_url($url) . '">'
            . esc_html__('Ask about this order', 'tradegear') . "</a></p>\n";
    }

    /**
     * Opens the order panel from an emailed link. The service decides whether the token is
     * valid; this site only replays a fresh snapshot so the answer is current. The reply never
     * depends on whether an order with that id exists here.
     */
    public static function order_link($request)
    {
        $visitor = self::session($request);
        if ($visitor === '') { return self::response(['error' => __('Session expired. Reopen the chat.', 'tradegear')], 403); }
        if (!self::limited($visitor, 10, 'link')) { return self::response(['error' => __('Please wait before trying again.', 'tradegear')], 429); }
        $body = $request->get_json_params();
        $token = is_array($body) && is_string($body['token'] ?? null) ? $body['token'] : '';
        $language = is_array($body) && is_string($body['language'] ?? null) ? $body['language'] : 'en';
        if (!preg_match('/^v1\.[A-Za-z0-9_-]{1,270}\.[0-9]{1,12}\.[0-9a-f]{64}$/D', $token)
            || !TradeGear_Config::valid_language($language)) {
            return self::response(['error' => __('This link is not valid. Enter your order details to get a code.', 'tradegear')], 400);
        }
        $parts = explode('.', $token);
        $id = base64_decode(strtr($parts[1], '-_', '+/'), true);
        $order = is_string($id) && $id !== '' && ctype_digit($id) && function_exists('wc_get_order')
            ? wc_get_order((int)$id) : null;
        // Evidence, not authority: a missing order is not reported back to the browser.
        if ($order instanceof WC_Order) { self::submit_snapshot($order); }
        [$status, $answer] = self::call('commerce/grants/email-link', [
            'sessionId' => $visitor, 'token' => $token, 'language' => $language,
        ]);
        return self::respond($status, $answer);
    }

    public static function order_verify($request)
    {
        $visitor = self::session($request);
        if ($visitor === '') { return self::response(['error' => __('Session expired. Reopen the chat.', 'tradegear')], 403); }
        if (!self::limited($visitor, 10, 'verify')) { return self::response(['error' => __('Please wait before trying again.', 'tradegear')], 429); }
        $body = $request->get_json_params();
        $challenge = is_array($body) && is_string($body['challenge'] ?? null) ? trim($body['challenge']) : '';
        $code = is_array($body) && is_string($body['code'] ?? null) ? trim($body['code']) : '';
        if ($challenge === '' || strlen($challenge) > 200 || !preg_match('/^[0-9]{4,10}$/D', $code)) {
            return self::response(['error' => __('Check the verification code.', 'tradegear')], 400);
        }
        [$status, $answer] = self::call('commerce/verifications/' . rawurlencode($challenge) . '/verify', [
            'sessionId' => $visitor, 'code' => $code,
        ]);
        return self::respond($status, $answer);
    }

    public static function order_summary($request)
    {
        $visitor = self::session($request);
        if ($visitor === '') { return self::response(['error' => __('Session expired. Reopen the chat.', 'tradegear')], 403); }
        $body = $request->get_json_params();
        $grant = is_array($body) && is_string($body['grant'] ?? null) ? trim($body['grant']) : '';
        $orderId = is_array($body) && is_string($body['orderId'] ?? null) ? trim($body['orderId']) : '';
        if ($grant === '' || $orderId === '') { return self::response(['error' => __('Verify the order again.', 'tradegear')], 400); }
        $order = function_exists('wc_get_order') ? wc_get_order((int)$orderId) : null;
        if ($order instanceof WC_Order) { self::submit_snapshot($order); }
        [$status, $answer] = self::call('commerce/orders/' . rawurlencode($grant) . '/summary',
            ['sessionId' => $visitor]);
        return self::respond($status, $answer);
    }

    public static function order_amend($request)
    {
        $visitor = self::session($request);
        if ($visitor === '') { return self::response(['error' => __('Session expired. Reopen the chat.', 'tradegear')], 403); }
        if (!self::limited($visitor, 10, 'amend')) { return self::response(['error' => __('Please wait before trying again.', 'tradegear')], 429); }
        $body = $request->get_json_params();
        $grant = is_array($body) && is_string($body['grant'] ?? null) ? trim($body['grant']) : '';
        $orderId = is_array($body) && is_string($body['orderId'] ?? null) ? trim($body['orderId']) : '';
        $fields = is_array($body) && is_array($body['fields'] ?? null) ? $body['fields'] : null;
        if ($grant === '' || $orderId === '' || !is_array($fields)) {
            return self::response(['error' => __('Choose an address to correct.', 'tradegear')], 400);
        }
        $order = function_exists('wc_get_order') ? wc_get_order((int)$orderId) : null;
        if ($order instanceof WC_Order) { self::submit_snapshot($order); }
        [$status, $answer] = self::call('commerce/orders/' . rawurlencode($grant) . '/amendments', [
            'sessionId' => $visitor, 'fields' => $fields,
        ]);
        return self::respond($status, $answer);
    }

    public static function order_confirm($request)
    {
        $visitor = self::session($request);
        if ($visitor === '') { return self::response(['error' => __('Session expired. Reopen the chat.', 'tradegear')], 403); }
        if (!self::limited($visitor, 10, 'confirm')) { return self::response(['error' => __('Please wait before trying again.', 'tradegear')], 429); }
        $body = $request->get_json_params();
        $proposal = is_array($body) && is_string($body['proposal'] ?? null) ? trim($body['proposal']) : '';
        $token = is_array($body) && is_string($body['confirmation'] ?? null) ? $body['confirmation'] : '';
        $key = is_array($body) && is_string($body['idempotencyKey'] ?? null) ? trim($body['idempotencyKey']) : '';
        if ($proposal === '' || $token === '' || !preg_match('/^[a-zA-Z0-9_-]{8,128}$/D', $key)) {
            return self::response(['error' => __('Confirm the exact change shown to you.', 'tradegear')], 400);
        }
        [$status, $answer] = self::call('commerce/amendments/' . rawurlencode($proposal) . '/confirm', [
            'sessionId' => $visitor, 'confirmation' => $token, 'idempotencyKey' => $key,
        ]);
        if ($status === 200 && in_array($answer['status'] ?? '', ['executing', 'outcome_unknown'], true)) {
            $answer = self::execute($proposal);
        }
        return self::respond($status, $answer);
    }

    // ---- case journey -------------------------------------------------------------------

    public static function case_offer($request)
    {
        $visitor = self::session($request);
        if ($visitor === '') { return self::response(['error' => __('Session expired. Reopen the chat.', 'tradegear')], 403); }
        if (!self::limited($visitor, 3, 'case')) { return self::response(['error' => __('Please wait before asking again.', 'tradegear')], 429); }
        $body = $request->get_json_params();
        $subject = is_array($body) && is_string($body['subject'] ?? null) ? trim($body['subject']) : '';
        $issue = is_array($body) && is_string($body['issue'] ?? null) ? trim($body['issue']) : '';
        $language = is_array($body) && is_string($body['language'] ?? null) ? $body['language'] : 'en';
        $transcript = is_array($body) && is_array($body['transcript'] ?? null) ? $body['transcript'] : [];
        $grant = is_array($body) && is_string($body['grant'] ?? null) ? trim($body['grant']) : '';
        $reference = is_array($body) && is_string($body['orderReference'] ?? null) ? trim($body['orderReference']) : '';
        if ($subject === '' || $issue === '' || mb_strlen($subject) > 200 || mb_strlen($issue) > 8000
            || strlen($grant) > 200 || strlen($reference) > 200
            || !TradeGear_Config::valid_language($language)) {
            return self::response(['error' => __('Describe the problem first.', 'tradegear')], 400);
        }
        [$status, $answer] = self::call('support/offers', array_filter([
            'sessionId' => $visitor, 'conversationId' => hash('sha256', $visitor),
            'subject' => $subject, 'issue' => $issue, 'language' => $language,
            'transcript' => array_slice(array_values($transcript), -12),
            'grant' => $grant ?: null,
            'orderReference' => $reference ?: null,
        ], static fn($value) => $value !== null));
        return self::respond($status, $answer);
    }

    public static function case_accept($request)
    {
        $visitor = self::session($request);
        if ($visitor === '') { return self::response(['error' => __('Session expired. Reopen the chat.', 'tradegear')], 403); }
        $body = $request->get_json_params();
        $offer = is_array($body) && is_string($body['offer'] ?? null) ? trim($body['offer']) : '';
        $contact = is_array($body) && is_string($body['contact'] ?? null) ? trim($body['contact']) : '';
        $consent = is_array($body) && ($body['consent'] ?? false) === true;
        $key = is_array($body) && is_string($body['idempotencyKey'] ?? null) ? trim($body['idempotencyKey']) : '';
        if ($offer === '' || !is_email($contact) || !$consent || !preg_match('/^[a-zA-Z0-9_-]{8,128}$/D', $key)) {
            return self::response(['error' => __('Enter a contact email and agree to open a case.', 'tradegear')], 400);
        }
        [$status, $answer] = self::call('support/offers/' . rawurlencode($offer) . '/accept', [
            'sessionId' => $visitor, 'contact' => $contact, 'consent' => true, 'idempotencyKey' => $key,
        ]);
        return self::respond($status, $answer);
    }

    public static function case_status($request)
    {
        $visitor = self::session($request);
        if ($visitor === '') { return self::response(['error' => __('Session expired. Reopen the chat.', 'tradegear')], 403); }
        $body = $request->get_json_params();
        $grant = is_array($body) && is_string($body['grant'] ?? null) ? trim($body['grant']) : '';
        if ($grant === '') { return self::response(['error' => __('Reopen the case from your confirmation.', 'tradegear')], 400); }
        [$status, $answer] = self::call('support/cases/' . rawurlencode($grant) . '/status', ['sessionId' => $visitor]);
        return self::respond($status, $answer);
    }

    public static function case_message($request)
    {
        $visitor = self::session($request);
        if ($visitor === '') { return self::response(['error' => __('Session expired. Reopen the chat.', 'tradegear')], 403); }
        if (!self::limited($visitor, 10, 'case-message')) { return self::response(['error' => __('Please wait before sending again.', 'tradegear')], 429); }
        $body = $request->get_json_params();
        $grant = is_array($body) && is_string($body['grant'] ?? null) ? trim($body['grant']) : '';
        $message = is_array($body) && is_string($body['message'] ?? null) ? trim($body['message']) : '';
        $key = is_array($body) && is_string($body['idempotencyKey'] ?? null) ? trim($body['idempotencyKey']) : '';
        if ($grant === '' || $message === '' || mb_strlen($message) > 8000
            || !preg_match('/^[a-zA-Z0-9_-]{8,128}$/D', $key)) {
            return self::response(['error' => __('Write a message first.', 'tradegear')], 400);
        }
        [$status, $answer] = self::call('support/cases/' . rawurlencode($grant) . '/messages', [
            'sessionId' => $visitor, 'message' => $message, 'idempotencyKey' => $key,
        ]);
        return self::respond($status, $answer);
    }

    // ---- Woo adapter --------------------------------------------------------------------

    private static function find_order(string $locator): ?WC_Order
    {
        if (!function_exists('wc_get_order') || !class_exists('WC_Order')) { return null; }
        $locator = trim($locator);
        if ($locator === '') { return null; }
        if (ctype_digit($locator)) {
            $order = wc_get_order((int)$locator);
            if ($order instanceof WC_Order) { return $order; }
        }
        if (!function_exists('wc_get_orders')) { return null; }
        // Common custom order-number plugins store the displayed reference in their own meta.
        // The search below also finds it where Woo indexes the number; these keys cover the
        // installations where it does not. The exact number comparison is still required.
        foreach (['_order_number', '_order_number_formatted', '_alg_wc_custom_order_number',
                  '_wc_custom_order_number', '_wcj_custom_order_number'] as $meta) {
            $byMeta = wc_get_orders([
                'limit' => 2, 'return' => 'objects',
                'meta_query' => [['key' => $meta, 'value' => $locator, 'compare' => '=']],
            ]);
            if (is_array($byMeta)) {
                foreach ($byMeta as $order) {
                    if ($order instanceof WC_Order
                        && strcasecmp(trim((string)$order->get_order_number()), $locator) === 0) {
                        return $order;
                    }
                }
            }
        }
        $orders = wc_get_orders([
            'limit' => 50, 'search' => $locator, 'return' => 'objects',
            'orderby' => 'date', 'order' => 'DESC',
        ]);
        if (!is_array($orders)) { return null; }
        foreach ($orders as $order) {
            if ($order instanceof WC_Order && strcasecmp(trim((string)$order->get_order_number()), $locator) === 0) {
                return $order;
            }
        }
        return null;
    }

    /** The native read. Nothing here is inferred from a status word alone. */
    private static function snapshot(WC_Order $order): array
    {
        $status = (string)$order->get_status();
        $fulfilment = 'unknown';
        if (in_array($status, ['pending', 'on-hold'], true)) { $fulfilment = 'unfulfilled'; }
        elseif ($status === 'processing') { $fulfilment = 'processing'; } // not proof the address is still open
        elseif ($status === 'completed') { $fulfilment = 'fulfilled'; }
        elseif (in_array($status, ['cancelled', 'refunded', 'failed'], true)) { $fulfilment = 'closed'; }

        $tracking = [];
        $dispatched = null;
        $delivered = null;
        $items = $order->get_meta('_wc_shipment_tracking_items', true);
        if (is_array($items)) {
            foreach ($items as $item) {
                if (!is_array($item)) { continue; }
                $shipped = self::iso($item['date_shipped'] ?? null);
                $arrived = self::iso($item['date_delivered'] ?? null);
                if ($shipped !== null) { $dispatched = $dispatched ?? $shipped; }
                if ($arrived !== null) { $delivered = $arrived; }
                $tracking[] = [
                    'carrier' => (string)($item['tracking_provider'] ?? ''),
                    'number' => (string)($item['tracking_number'] ?? ''),
                    'url' => (string)($item['tracking_link'] ?? ''),
                    'updatedAt' => $shipped,
                ];
            }
        }
        $handedOff = self::iso($order->get_meta('_tradegear_handoff_at', true));
        if ($dispatched !== null || $delivered !== null) { $fulfilment = 'dispatched'; }

        $name = trim(((string)$order->get_shipping_first_name()) . ' ' . ((string)$order->get_shipping_last_name()));
        if ($name === '') { $name = trim(((string)$order->get_billing_first_name()) . ' ' . ((string)$order->get_billing_last_name())); }
        $modified = $order->get_date_modified();
        $version = $modified ? $modified->date(DATE_ATOM) : (string)$order->get_id();
        return [
            'orderId' => (string)$order->get_id(),
            'reference' => (string)$order->get_order_number(),
            'email' => (string)$order->get_billing_email(),
            'provider' => 'woo',
            'status' => $status,
            'fulfilment' => $fulfilment,
            'handedOffAt' => $handedOff,
            'dispatchedAt' => $dispatched,
            'deliveredAt' => $delivered,
            'tracking' => $tracking,
            'shippingAddress' => [
                'name' => $name,
                'address1' => (string)$order->get_shipping_address_1(),
                'address2' => (string)$order->get_shipping_address_2(),
                'city' => (string)$order->get_shipping_city(),
                'state' => (string)$order->get_shipping_state(),
                'postcode' => (string)$order->get_shipping_postcode(),
                'country' => (string)$order->get_shipping_country(),
            ],
            'providerVersion' => $version,
        ];
    }

    private static function submit_snapshot(WC_Order $order): bool
    {
        [$status] = self::call('commerce/orders/snapshot', ['order' => self::snapshot($order)]);
        return $status === 200;
    }

    private static function sameAddress(array $before, array $current): bool
    {
        foreach (['name', 'address1', 'address2', 'city', 'state', 'postcode', 'country'] as $field) {
            if (strcasecmp(trim((string)($before[$field] ?? '')), trim((string)($current[$field] ?? ''))) !== 0) {
                return false;
            }
        }
        return true;
    }

    private static function iso($value): ?string
    {
        if ($value === null || $value === '' || $value === false) { return null; }
        if ($value instanceof WC_DateTime) { return $value->date(DATE_ATOM); }
        if (is_numeric($value)) { return gmdate(DATE_ATOM, (int)$value); }
        $time = strtotime((string)$value);
        return $time === false ? null : gmdate(DATE_ATOM, $time);
    }

    // ---- execution journal --------------------------------------------------------------

    /**
     * Applies the exact confirmed patch once. The option row is the durable claim: a PHP
     * restart or a repeated request finds it and does not write again. A write that cannot be
     * read back is reported as unknown, never as a success and never retried blindly.
     */
    private static function execute(string $actionId): array
    {
        [$status, $action] = self::call('commerce/amendments/' . rawurlencode($actionId), null, 'GET');
        if ($status !== 200) { return $action; }
        if (in_array($action['status'] ?? '', ['succeeded', 'failed', 'rejected', 'expired'], true)) { return $action; }
        $patch = is_array($action['patch'] ?? null) ? $action['patch'] : [];
        $orderId = (int)($action['orderId'] ?? 0);
        if ($orderId < 1 || !$patch) { return $action; }

        $journal = 'tradegear_order_exec_' . preg_replace('/[^a-zA-Z0-9_-]/', '', $actionId);
        if (get_option($journal, null) !== null) {
            // A previous request claimed the write. Its outcome may be unknown because PHP
            // stopped after the claim; read the order back and let Spring reconcile. Never
            // apply the patch again here.
            $existing = function_exists('wc_get_order') ? wc_get_order($orderId) : null;
            if ($existing instanceof WC_Order) { self::submit_snapshot($existing); }
            [$reconciled, $answer] = self::call('commerce/amendments/' . rawurlencode($actionId) . '/reconcile', []);
            return $reconciled === 200 ? $answer : self::status($actionId);
        }
        if (!add_option($journal, 'executing', '', false)) {
            // Another request won the claim between the read and the add; its result is authoritative.
            return self::status($actionId);
        }

        $order = function_exists('wc_get_order') ? wc_get_order($orderId) : null;
        if (!($order instanceof WC_Order)) {
            update_option($journal, 'unknown', false);
            self::report($actionId, 'unknown', null, 'The order could not be read before the change');
            return self::status($actionId);
        }
        $current = self::snapshot($order);
        if (!in_array($current['fulfilment'], ['unfulfilled'], true)
            || $current['handedOffAt'] !== null || $current['dispatchedAt'] !== null || $current['deliveredAt'] !== null) {
            update_option($journal, 'failed', false);
            self::report($actionId, 'failed', null, 'The order is no longer open for an address correction');
            return self::status($actionId);
        }
        // The preview is only valid for the address it showed. If the merchant (or another
        // request) has corrected the address since then, this proposal must not overwrite it.
        $before = is_array($action['before'] ?? null) ? $action['before'] : [];
        if ($before && !self::sameAddress($before, $current['shippingAddress'])) {
            update_option($journal, 'failed', false);
            self::report($actionId, 'failed', null, 'The order address changed after the preview');
            return self::status($actionId);
        }
        try {
            if (isset($patch['name'])) {
                $parts = preg_split('/\s+/', trim((string)$patch['name']), 2);
                $order->set_shipping_first_name((string)($parts[0] ?? ''));
                $order->set_shipping_last_name((string)($parts[1] ?? ''));
            }
            if (isset($patch['address1'])) { $order->set_shipping_address_1((string)$patch['address1']); }
            if (isset($patch['address2'])) { $order->set_shipping_address_2((string)$patch['address2']); }
            if (isset($patch['city'])) { $order->set_shipping_city((string)$patch['city']); }
            if (isset($patch['state'])) { $order->set_shipping_state((string)$patch['state']); }
            if (isset($patch['postcode'])) { $order->set_shipping_postcode((string)$patch['postcode']); }
            $order->save();
        } catch (\Throwable $failed) {
            update_option($journal, 'unknown', false);
            self::report($actionId, 'unknown', null, 'The shop did not confirm whether the change was saved');
            return self::status($actionId);
        }
        $readback = function_exists('wc_get_order') ? wc_get_order($orderId) : null;
        if (!($readback instanceof WC_Order)) {
            update_option($journal, 'unknown', false);
            self::report($actionId, 'unknown', null, 'The change could not be read back');
            return self::status($actionId);
        }
        self::submit_snapshot($readback);
        $after = self::snapshot($readback);
        $applied = true;
        foreach ($patch as $field => $value) {
            if ($field === 'name') {
                $applied = $applied && strcasecmp(trim((string)$after['shippingAddress']['name']), trim((string)$value)) === 0;
            } elseif (($after['shippingAddress'][$field] ?? null) === null
                || strcasecmp(trim((string)$after['shippingAddress'][$field]), trim((string)$value)) !== 0) {
                $applied = false;
            }
        }
        $outcome = $applied ? 'succeeded' : 'unknown';
        update_option($journal, $outcome, false);
        $receipt = 'woo-order-' . $orderId . '-' . ($after['providerVersion'] ?? '');
        self::report($actionId, $outcome, $applied ? $receipt : null,
            $applied ? null : 'The saved order does not show every requested address field');
        return self::status($actionId);
    }

    private static function report(string $actionId, string $outcome, ?string $receipt, ?string $detail): void
    {
        self::call('commerce/executions', array_filter([
            'actionId' => $actionId, 'outcome' => $outcome,
            'receipt' => $receipt, 'detail' => $detail,
        ], static fn($value) => $value !== null));
    }

    private static function status(string $actionId): array
    {
        [$status, $answer] = self::call('commerce/amendments/' . rawurlencode($actionId), null, 'GET');
        return $status === 200 ? $answer : ['status' => 'outcome_unknown', 'failure' => 'The shop is still checking'];
    }

    // ---- transport ----------------------------------------------------------------------

    /**
     * The plugin's server-to-server call to Spring. It uses the commerce credential minted at
     * pairing, never the chat/sync key, and only ever the configured assistant URL.
     */
    private static function call(string $suffix, ?array $payload = null, string $method = 'POST'): array
    {
        $cfg = TradeGear_Assistant::config();
        // Credentials, not the feature switch: the capabilities read itself must work while the
        // workspace has order help off (or before this site has heard from it at all).
        if (!self::credentials_ready($cfg)) { return [503, ['error' => __('Order help is not available.', 'tradegear')]]; }
        $url = rtrim((string)$cfg['api_url'], '/') . '/site/v1/' . $suffix;
        $args = [
            'method' => $method, 'timeout' => 20, 'redirection' => 0, 'sslverify' => true,
            'limit_response_size' => 100000,
            'headers' => [
                'Content-Type' => 'application/json',
                'Authorization' => 'Bearer ' . (string)$cfg['commerce_key'],
                'X-Site-Id' => (string)$cfg['site_id'],
            ],
        ];
        if ($payload !== null) { $args['body'] = wp_json_encode($payload); }
        $response = wp_remote_request($url, $args);
        if (is_wp_error($response)) { return [503, ['error' => __('The shop could not reach the order service.', 'tradegear')]]; }
        $status = (int)wp_remote_retrieve_response_code($response);
        $body = json_decode(wp_remote_retrieve_body($response), true);
        return [$status, is_array($body) ? $body : []];
    }

    /** Do not forward a raw provider/database body; only the statuses the UI knows. */
    private static function respond(int $status, array $body)
    {
        $allowed = [200, 400, 403, 404, 409, 410, 429, 503];
        if (!in_array($status, $allowed, true)) {
            return self::response(['error' => __('Order help is temporarily unavailable.', 'tradegear')], 503);
        }
        if (!isset($body['error']) && in_array($status, [400, 403, 404, 409, 410, 429, 503], true)) {
            $body = ['error' => __('That order step could not be completed.', 'tradegear')] + $body;
        }
        return self::response($body, $status);
    }

    // ---- rendered panel -----------------------------------------------------------------

    public static function render_panel(string $language): void
    {
        ?>
        <div id="sd-order-help" class="sd-orders notranslate" translate="no" data-sd-notranslate>
            <button id="sd-order-open" type="button" class="sd-order-open"><?php esc_html_e('Track an order', 'tradegear'); ?></button>
            <section id="sd-order-card" class="sd-order-card" aria-live="polite" hidden>
                <h2 class="sd-order-title"><?php esc_html_e('Order help', 'tradegear'); ?></h2>
                <form id="sd-order-start" class="sd-order-form">
                    <label><?php esc_html_e('Order reference', 'tradegear'); ?><input type="text" name="locator" autocomplete="off" maxlength="120" required></label>
                    <label><?php esc_html_e('Email used for the order', 'tradegear'); ?><input type="email" name="email" autocomplete="email" maxlength="254" required></label>
                    <button type="submit" class="sd-order-primary"><?php esc_html_e('Send verification code', 'tradegear'); ?></button>
                </form>
                <form id="sd-order-code" class="sd-order-form" hidden>
                    <label><?php esc_html_e('Verification code', 'tradegear'); ?><input type="text" name="code" inputmode="numeric" autocomplete="one-time-code" maxlength="10" required></label>
                    <button type="submit" class="sd-order-primary"><?php esc_html_e('Verify order', 'tradegear'); ?></button>
                </form>
                <div id="sd-order-summary" class="sd-order-summary" hidden></div>
                <form id="sd-order-amend" class="sd-order-form" hidden>
                    <h3><?php esc_html_e('Correct the shipping address', 'tradegear'); ?></h3>
                    <p class="sd-order-note"><?php esc_html_e('Only the address you confirm is changed. The order must not have been handed to fulfilment.', 'tradegear'); ?></p>
                    <label><?php esc_html_e('Address line 1', 'tradegear'); ?><input type="text" name="address1" maxlength="240"></label>
                    <label><?php esc_html_e('Address line 2', 'tradegear'); ?><input type="text" name="address2" maxlength="240"></label>
                    <label><?php esc_html_e('City', 'tradegear'); ?><input type="text" name="city" maxlength="240"></label>
                    <label><?php esc_html_e('State / region', 'tradegear'); ?><input type="text" name="state" maxlength="240"></label>
                    <label><?php esc_html_e('Postcode', 'tradegear'); ?><input type="text" name="postcode" maxlength="240"></label>
                    <button type="submit" class="sd-order-primary"><?php esc_html_e('Show exact change', 'tradegear'); ?></button>
                </form>
                <div id="sd-order-preview" class="sd-order-preview" hidden></div>
                <div id="sd-order-case" class="sd-order-case" hidden>
                    <h3><?php esc_html_e('Ask the shop for help', 'tradegear'); ?></h3>
                    <p class="sd-order-note"><?php esc_html_e('A person can review this case. Your order will be linked only after you agree.', 'tradegear'); ?></p>
                    <label><?php esc_html_e('Contact email', 'tradegear'); ?><input id="sd-order-contact" type="email" maxlength="254" autocomplete="email"></label>
                    <label class="sd-order-check"><input id="sd-order-consent" type="checkbox"> <?php esc_html_e('I agree to open a support case for this order', 'tradegear'); ?></label>
                    <button id="sd-order-case-open" type="button" class="sd-order-primary"><?php esc_html_e('Open a case', 'tradegear'); ?></button>
                    <div id="sd-order-case-status" class="sd-order-case-status" hidden></div>
                    <form id="sd-order-case-message" class="sd-order-form" hidden>
                        <label><?php esc_html_e('Add a message', 'tradegear'); ?><textarea name="message" maxlength="8000" rows="3"></textarea></label>
                        <button type="submit" class="sd-order-primary"><?php esc_html_e('Send message', 'tradegear'); ?></button>
                    </form>
                </div>
                <p id="sd-order-error" class="sd-order-error" role="status" hidden></p>
                <button id="sd-order-close" type="button" class="sd-order-link"><?php esc_html_e('Close order help', 'tradegear'); ?></button>
            </section>
        </div>
        <?php
    }
}
