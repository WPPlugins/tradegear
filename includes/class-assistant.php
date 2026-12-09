<?php
/** Public widget + same-origin transport. Assistant keys never reach the iframe. */
if (!defined('ABSPATH')) { exit; }
if (!defined('TRADEGEAR_LOADED')) { exit; }

class TradeGear_Assistant
{
    const OPTION = 'sd_translate_assistant';
    const COOKIE = 'tradegear_assistant_visitor';
    const VERSION = TRADEGEAR_VERSION;

    // Shared chat rules: these mirror src/connectors/core/chat_rules.py, and a test checks they match.
    const CHAT_PER_VISITOR_MINUTE = 10;
    const CHAT_PER_ADDRESS_MINUTE = 30;
    const SUPPORT_PER_VISITOR_MINUTE = 10;
    const SUPPORT_PER_ADDRESS_MINUTE = 60;
    const HANDOVERS_PER_VISITOR_HOUR = 6;
    const HANDOVERS_PER_SITE_HOUR = 60;
    const MAX_SOURCE_URL = 2048;

    public static function config(): array
    {
        $saved = get_option(self::OPTION, []);
        $cfg = array_merge([
            'enabled' => false, 'page_url' => '', 'site_id' => '', 'chat_key' => '',
            'commerce_key' => '', 'orders_enabled' => false, 'amendments_enabled' => false,
            'order_cutoff' => 'before_dispatch',
            'api_url' => 'https://assistant.tradegear.org',
        ], is_array($saved) ? $saved : []);
        foreach (['ASSISTANT_PAGE_URL'=>'page_url', 'ASSISTANT_API_URL'=>'api_url', 'ASSISTANT_SITE_ID'=>'site_id', 'ASSISTANT_CHAT_KEY'=>'chat_key'] as $suffix => $key) {
            $value = TradeGear_Config::constant_value($suffix, ['SD_']);
            if ($value !== null) { $cfg[$key] = (string)$value; }
        }
        return $cfg;
    }

    public static function origin(string $url): string
    {
        if (!preg_match('~^https?://[a-z0-9.-]+(?::[0-9]{1,5})?(?:/[^\s]*)?$~iD', $url)) { return ''; }
        $p = wp_parse_url($url);
        if (!$p || empty($p['host']) || isset($p['user']) || isset($p['pass'])) { return ''; }
        $scheme = strtolower($p['scheme']);
        $default = $scheme === 'http' ? 80 : 443;
        $port = isset($p['port']) ? (int)$p['port'] : null;
        return $scheme . '://' . strtolower($p['host']) . ($port !== null && $port !== $default ? ':' . $port : '');
    }

    /** A source link is shown only when it belongs to the site's own origin. */
    public static function source_allowed(string $url, string $home): bool
    {
        if (strlen($url) > self::MAX_SOURCE_URL) { return false; }
        if (preg_match('/[\s\x00-\x1f\x7f]/', $url)) { return false; }
        if (!preg_match('~^https?://~i', $url)) { return false; }
        $link = self::origin($url);
        $site = self::origin($home);
        if ($link === '' || $site === '') { return false; }
        if ($link === $site) { return true; }
        return strpos($site, 'http://') === 0 && substr_count($site, ':') === 1
            && $link === 'https://' . substr($site, 7);
    }

    public static function configured(array $cfg): bool
    {
        return !empty($cfg['enabled']) && self::origin((string)$cfg['page_url']) !== ''
            && self::origin((string)$cfg['api_url']) !== '' && strpos($cfg['api_url'], 'https://') === 0
            && preg_match('/^[a-zA-Z0-9_-]{1,80}$/D', (string)$cfg['site_id'])
            && strlen((string)$cfg['chat_key']) >= 32;
    }

    public static function register(): void
    {
        add_action('rest_api_init', [self::class, 'routes']);
        add_action('wp_enqueue_scripts', [self::class, 'enqueue']);
        add_action('wp_footer', [self::class, 'render_widget']);
        add_action('admin_post_tradegear_assistant_save', [self::class, 'save_settings']);
    }

    public static function language(): string
    {
        $lang = TradeGear_Bootstrap::current_language();
        return TradeGear_Config::valid_language($lang) ? $lang : 'en';
    }

    public static function enqueue(): void
    {
        if (!self::configured(self::config()) || is_admin() || is_feed()) { return; }
        $base = plugins_url('assets/', TRADEGEAR_FILE);
        wp_enqueue_style('sd-assistant', $base . 'assistant.css', [], self::VERSION);
        wp_enqueue_script('sd-assistant', $base . 'assistant.js', [], self::VERSION, true);
        if (TradeGear_Orders::configured(self::config())) {
            wp_enqueue_style('sd-order-panel', $base . 'order-panel.css', ['sd-assistant'], self::VERSION);
            wp_enqueue_script('sd-order-panel', $base . 'order-panel.js', ['sd-assistant'], self::VERSION, true);
        }
    }

    public static function render_widget(): void
    {
        $cfg = self::config();
        if (!self::configured($cfg) || is_admin() || is_feed()) { return; }
        $translation = TradeGear_Bootstrap::config();
        $public = [
            'pageUrl' => $cfg['page_url'], 'origin' => self::origin(home_url('/')),
            'sessionUrl' => rest_url('sd-translate/v1/assistant/session'),
            'chatUrl' => rest_url('sd-translate/v1/assistant/chat'),
            'supportUrl' => rest_url('sd-translate/v1/assistant/support'),
            'language' => self::language(), 'prefixMap' => $translation['prefix_map'],
            'prefix' => TradeGear_Bootstrap::current_prefix(),
            'fallbackLabels' => [__('Connecting to the shop…', 'tradegear'), __('The chat could not connect. Please try again.', 'tradegear'), __('Try again', 'tradegear')],
        ];
        $labels = ['en'=>__('Ask the shop', 'tradegear'), 'fr'=>'Une question ?', 'es'=>'¿Necesitas ayuda?', 'de'=>'Fragen zum Shop?', 'it'=>'Serve aiuto?'];
        ?>
        <div id="sd-assistant" class="notranslate" translate="no" data-sd-notranslate
             data-config="<?php echo esc_attr(wp_json_encode($public)); ?>">
            <div id="sd-assistant-panel" role="dialog" aria-label="<?php echo esc_attr(($labels[self::language()] ?? $labels['en'])); ?>" hidden>
                <iframe id="sd-assistant-frame" title="<?php echo esc_attr(($labels[self::language()] ?? $labels['en'])); ?>"
                    referrerpolicy="no-referrer" sandbox="allow-scripts allow-same-origin"></iframe>
                <?php if (TradeGear_Orders::configured($cfg)) { TradeGear_Orders::render_panel(self::language()); } ?>
            </div>
            <button id="sd-assistant-launcher" type="button" aria-expanded="false" aria-controls="sd-assistant-panel">
                <svg viewBox="0 0 24 24" width="21" height="21" fill="none" aria-hidden="true"><path d="M4 4h16v12h-8l-6 4v-4H4V4Z" stroke="currentColor" stroke-width="1.6" stroke-linejoin="round"/><path d="M8 8h8M8 12h5" stroke="currentColor" stroke-width="1.6" stroke-linecap="round"/></svg>
                <span><?php echo esc_html(($labels[self::language()] ?? $labels['en'])); ?></span>
            </button>
        </div>
        <?php
    }

    public static function routes(): void
    {
        foreach (['session' => 'start_session', 'chat' => 'chat', 'support' => 'support'] as $path => $method) {
            register_rest_route('sd-translate/v1', '/assistant/' . $path, [
                'methods' => 'POST', 'callback' => [self::class, $method],
                'permission_callback' => [self::class, 'permission'],
            ]);
        }
    }

    public static function permission($request)
    {
        if (!self::configured(self::config())) { return new WP_Error('assistant_off', __('Assistant unavailable.', 'tradegear'), ['status'=>503]); }
        // Enforce origin even if WordPress's general REST CORS policy permits it.
        $origin = (string)$request->get_header('origin');
        $home = self::origin(home_url('/'));
        if ($origin !== $home || $request->get_header('x-sd-assistant') !== '1'
            || stripos((string)$request->get_header('content-type'), 'application/json') !== 0) {
            return new WP_Error('assistant_origin', __('Forbidden.', 'tradegear'), ['status'=>403]);
        }
        if (strlen($request->get_body()) > 20000) { return new WP_Error('assistant_size', __('Message too large.', 'tradegear'), ['status'=>413]); }
        return true;
    }

    /** Signed server-issued visitor identity; arbitrary browser session IDs are ignored. */
    public static function cookie_value(string $id, int $expires, string $secret): string
    {
        $payload = $id . '.' . $expires;
        return $payload . '.' . hash_hmac('sha256', $payload, $secret);
    }

    public static function visitor_from_cookie(string $cookie, string $secret, int $now): string
    {
        if (!preg_match('/^([a-f0-9]{48})\.([0-9]{10})\.([a-f0-9]{64})$/D', $cookie, $m)) { return ''; }
        if ((int)$m[2] <= $now || (int)$m[2] > $now + 604800) { return ''; }
        return hash_equals(self::cookie_value($m[1], (int)$m[2], $secret), $cookie) ? $m[1] : '';
    }

    public static function visitor(): string
    {
        return self::visitor_from_cookie(sanitize_text_field(wp_unslash($_COOKIE[self::COOKIE] ?? '')), wp_salt('auth'), time());
    }

    public static function csrf(string $visitor): string
    {
        return hash_hmac('sha256', 'assistant-csrf:' . $visitor, wp_salt('nonce'));
    }

    private static function response(array $body, int $status = 200)
    {
        return new WP_REST_Response($body, $status, ['Cache-Control'=>'no-store, private', 'X-Content-Type-Options'=>'nosniff']);
    }

    public static function start_session($request)
    {
        $visitor = self::visitor();
        if ($visitor === '') {
            $visitor = bin2hex(random_bytes(24));
            setcookie(self::COOKIE, self::cookie_value($visitor, time()+604800, wp_salt('auth')), [
                'expires'=>time()+604800, 'path'=>'/', 'secure'=>is_ssl(), 'httponly'=>true, 'samesite'=>'Lax',
            ]);
        }
        return self::response(['csrf'=>self::csrf($visitor), 'conversation'=>hash('sha256', $visitor),
            'shopName'=>html_entity_decode(get_bloginfo('name'), ENT_QUOTES, 'UTF-8')]);
    }

    /** Atomic fixed-window counter, using WP's expiring transient option rows. */
    public static function rate_limit(string $identity, int $limit, int $window = 60): bool
    {
        global $wpdb;
        $key = 'tradegear_rate_' . hash_hmac('sha256', $identity . ':' . (string)floor(time()/$window), wp_salt('auth'));
        add_option('_transient_timeout_' . $key, time() + 2 * $window, '', false);
        add_option('_transient_' . $key, 0, '', false);
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Atomic conditional increment; option APIs cannot prevent concurrent requests exceeding the rate limit. No cached counter is read.
        $updated = $wpdb->query($wpdb->prepare(
            "UPDATE {$wpdb->options} SET option_value = CAST(option_value AS UNSIGNED) + 1 WHERE option_name = %s AND CAST(option_value AS UNSIGNED) < %d",
            '_transient_' . $key, $limit
        ));
        return $updated === 1;
    }

    private static function upstream(string $path, array $body, int $timeout)
    {
        $cfg = self::config();
        return wp_remote_post(rtrim($cfg['api_url'], '/') . $path, [
            'timeout'=>$timeout, 'redirection'=>0, 'sslverify'=>true, 'limit_response_size'=>100000,
            'headers'=>['Content-Type'=>'application/json', 'Authorization'=>'Bearer ' . $cfg['chat_key'], 'X-Site-Id'=>$cfg['site_id']],
            'body'=>wp_json_encode($body),
        ]);
    }

    private static function valid_id($value): bool
    {
        return is_string($value) && preg_match('/^[a-zA-Z0-9_-]{16,80}$/D', $value) === 1;
    }

    public static function chat($request)
    {
        $visitor = self::visitor();
        if ($visitor === '' || !hash_equals(self::csrf($visitor), (string)$request->get_header('x-sd-assistant-csrf'))) {
            return self::response(['error'=>__('Session expired. Reopen the chat.', 'tradegear')], 403);
        }
        $body = $request->get_json_params();
        $message = is_array($body) && is_string($body['message'] ?? null) ? trim($body['message']) : '';
        $request_id = is_array($body) && is_string($body['requestId'] ?? null) ? $body['requestId'] : '';
        $language = is_array($body) && is_string($body['language'] ?? null) ? $body['language'] : '';
        if ($message === '' || mb_strlen($message) > 4000 || !self::valid_id($request_id)
            // Language membership belongs to the registered assistant site. Keep the
            // bridge compatible with account-managed languages and regional codes.
            || !TradeGear_Config::valid_language($language)) {
            return self::response(['error'=>__('Invalid message.', 'tradegear')], 400);
        }
        if (!self::rate_limit('visitor:' . $visitor, self::CHAT_PER_VISITOR_MINUTE)
            || !self::rate_limit('ip:' . sanitize_text_field(wp_unslash($_SERVER['REMOTE_ADDR'] ?? 'unknown')), self::CHAT_PER_ADDRESS_MINUTE)) {
            return self::response(['error'=>__('Please wait a minute before sending another message.', 'tradegear')], 429);
        }
        $upstream = self::upstream('/api/chat', ['message'=>$message, 'sessionId'=>$visitor,
            'requestId'=>$request_id, 'language'=>$language, 'supportOutcomes'=>true], 55);
        if (is_wp_error($upstream)) {
            TradeGear_Diagnostics::record('chat', 'unavailable');
            return self::response(['error'=>__('Assistant temporarily unavailable.', 'tradegear')], 503);
        }
        $status = (int)wp_remote_retrieve_response_code($upstream);
        if ($status !== 200) { TradeGear_Diagnostics::record('chat', TradeGear_Diagnostics::outcome($status), $status); }
        if ($status === 402) {
            // The subscription stopped covering this site (canceled, or its included replies
            // are used up). Visitors get a friendly door-closed message, never billing talk.
            return self::response(['error'=>__('The shop assistant is taking a break. Please email or call the shop instead.', 'tradegear')], 402);
        }
        if ($status === 400) {
            // The assistant refuses the request itself, and the one thing it can refuse here is the
            // language: this website no longer answers in it (a language removed in the dashboard
            // stops at once, while translated pages may still be served). Asking again cannot help,
            // so the visitor is told plainly rather than invited to retry.
            return self::response(['error'=>__('The shop assistant does not answer in this language.', 'tradegear'), 'code'=>'language'], 400);
        }
        $data = json_decode(wp_remote_retrieve_body($upstream), true);
        if ($status !== 200 || !is_array($data) || !is_string($data['reply'] ?? null)) {
            if ($status === 200) { TradeGear_Diagnostics::record('chat', 'invalid', 200); }
            return self::response(['error'=>__('Assistant temporarily unavailable.', 'tradegear')], in_array($status, [409,429], true) ? $status : 503);
        }
        $sources = [];
        foreach ((array)($data['sources'] ?? []) as $source) {
            if (is_array($source) && is_string($source['url'] ?? null) && is_string($source['title'] ?? null)
                && self::source_allowed($source['url'], home_url('/'))) {
                $sources[] = ['title'=>$source['title'], 'url'=>$source['url']];
            }
        }
        TradeGear_Diagnostics::record('chat', 'ok', 200);
        $reply = ['reply'=>$data['reply'], 'sources'=>$sources];
        if (($data['outcome'] ?? '') === 'needs_human') {
            $offer = self::upstream('/api/chat/support/offer', [
                'sessionId'=>$visitor, 'issue'=>$message, 'requestId'=>$request_id,
            ], 4);
            if (!is_wp_error($offer) && (int)wp_remote_retrieve_response_code($offer) === 200) {
                $result = json_decode(wp_remote_retrieve_body($offer), true);
                if (self::valid_id($result['offerId'] ?? null)) {
                    $reply['supportOffer'] = $result['offerId'];
                }
            }
        }
        return self::response($reply);
    }

    public static function support($request)
    {
        $visitor = self::visitor();
        if ($visitor === '' || !hash_equals(self::csrf($visitor), (string)$request->get_header('x-sd-assistant-csrf'))) {
            return self::response(['error'=>__('Session expired. Reopen the chat.', 'tradegear')], 403);
        }
        $body = $request->get_json_params();
        $action = $body['action'] ?? '';
        $invalid = ['error'=>__('Invalid support request.', 'tradegear')];
        $payload = ['sessionId'=>$visitor];
        if ($action === 'accept') {
            $email = is_string($body['email'] ?? null) ? trim($body['email']) : '';
            if (!self::valid_id($body['offerId'] ?? null) || !self::valid_id($body['requestId'] ?? null)
                || ($body['consent'] ?? false) !== true || strlen($email) > 254 || !is_email($email)) {
                return self::response($invalid, 400);
            }
            $payload += ['offerId'=>$body['offerId'], 'email'=>$email, 'consent'=>true, 'requestId'=>$body['requestId']];
        } elseif ($action === 'status' || $action === 'message') {
            if (!self::valid_id($body['caseGrant'] ?? null)) {
                return self::response($invalid, 400);
            }
            $payload['caseGrant'] = $body['caseGrant'];
            if ($action === 'message') {
                $message = is_string($body['message'] ?? null) ? trim($body['message']) : '';
                if ($message === '' || mb_strlen($message) > 4000 || !self::valid_id($body['requestId'] ?? null)) {
                    return self::response($invalid, 400);
                }
                $payload += ['message'=>$message, 'requestId'=>$body['requestId']];
            }
        } else {
            return self::response($invalid, 400);
        }
        $ip = sanitize_text_field(wp_unslash($_SERVER['REMOTE_ADDR'] ?? 'unknown'));
        if (!self::rate_limit('support:visitor:' . $visitor, self::SUPPORT_PER_VISITOR_MINUTE)
            || !self::rate_limit('support:ip:' . $ip, self::SUPPORT_PER_ADDRESS_MINUTE)) {
            return self::response(['error'=>__('Please wait a minute before trying again.', 'tradegear')], 429);
        }
        if ($action === 'accept'
            && (!self::rate_limit('support:handover:visitor:' . $visitor, self::HANDOVERS_PER_VISITOR_HOUR, 3600)
                || !self::rate_limit('support:handover:site', self::HANDOVERS_PER_SITE_HOUR, 3600))) {
            return self::response(['error'=>__('Please wait before trying again.', 'tradegear')], 429);
        }
        $upstream = self::upstream('/api/chat/support/' . $action, $payload, 9);
        $status = is_wp_error($upstream) ? 503 : (int)wp_remote_retrieve_response_code($upstream);
        if ($status === 200) {
            $result = json_decode(wp_remote_retrieve_body($upstream), true);
            if (is_array($result)) { return self::response($result); }
        }
        return self::response(['error'=>__('Could not complete the support request.', 'tradegear')],
            in_array($status, [400,403,404,409,410,429], true) ? $status : 503);
    }

    public static function save_settings(): void
    {
        if (!current_user_can('manage_options')) { wp_die(esc_html__('Forbidden', 'tradegear')); }
        check_admin_referer('tradegear_assistant_save');
        $cfg = self::config();
        $cfg['enabled'] = !empty($_POST['assistant_enabled']);
        $cfg['orders_enabled'] = !empty($_POST['assistant_orders_enabled']);
        // An amendment is a write; it cannot be enabled while lookup is off.
        $cfg['amendments_enabled'] = $cfg['orders_enabled'] && !empty($_POST['assistant_amendments_enabled']);
        $cfg['order_cutoff'] = 'before_dispatch';
        if (TradeGear_Config::manual_connection()) {
            foreach (['page_url','api_url','site_id'] as $field) {
                if (isset($_POST['assistant_' . $field])) { $cfg[$field] = trim(sanitize_text_field(wp_unslash($_POST['assistant_' . $field]))); }
            }
            $key = trim(sanitize_text_field(wp_unslash($_POST['assistant_chat_key'] ?? '')));
            if (!empty($_POST['assistant_clear_key'])) { $cfg['chat_key'] = ''; }
            elseif ($key !== '') { $cfg['chat_key'] = $key; }
        }
        if ($cfg['enabled'] && !self::configured($cfg)) { wp_die(esc_html__('Connect this website using a fresh code from your TradeGear dashboard before enabling the assistant.', 'tradegear')); }
        update_option(self::OPTION, $cfg, false);
        wp_safe_redirect(admin_url('options-general.php?page=sd-translate&assistant_saved=1'));
        exit;
    }

    public static function render_settings(): void
    {
        $cfg = self::config(); ?>
        <h2><?php esc_html_e('Shop assistant', 'tradegear'); ?></h2>
        <p><?php esc_html_e('The chatbox is a page on TradeGear, opened inside this plugin’s launcher. Site credentials stay on WordPress.', 'tradegear'); ?></p>
        <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
            <input type="hidden" name="action" value="tradegear_assistant_save">
            <?php wp_nonce_field('tradegear_assistant_save'); ?>
            <table class="form-table">
                <tr><th><?php esc_html_e('Chat launcher', 'tradegear'); ?></th><td><label><input type="checkbox" name="assistant_enabled" value="1" <?php checked(!empty($cfg['enabled'])); ?>> <?php esc_html_e('Enable the shop assistant', 'tradegear'); ?></label></td></tr>
                <tr><th><?php esc_html_e('Order help', 'tradegear'); ?></th><td>
                    <label><input type="checkbox" name="assistant_orders_enabled" value="1" <?php checked(!empty($cfg['orders_enabled'])); ?>> <?php esc_html_e('Let customers verify an order and see its delivery status', 'tradegear'); ?></label>
                    <p class="description"><?php esc_html_e('Order help needs an updated connection from your TradeGear dashboard. It is shown only to the visitor after a code sent to the email on the order is confirmed.', 'tradegear'); ?></p>
                    <label><input type="checkbox" name="assistant_amendments_enabled" value="1" <?php checked(!empty($cfg['amendments_enabled'])); ?>> <?php esc_html_e('Allow shipping-address corrections before dispatch', 'tradegear'); ?></label>
                    <p class="description"><?php esc_html_e('Only addresses can be amended, only before the order is handed to fulfilment, and only after the customer confirms the exact before/after change. Cancellations, refunds and payment changes are never available here.', 'tradegear'); ?></p>
                    <?php if (empty($cfg['commerce_key'])): ?><p class="description"><strong><?php esc_html_e('Reconnect this website from your TradeGear dashboard to create the order credential.', 'tradegear'); ?></strong></p><?php endif; ?>
                </td></tr>
            </table>
            <?php if (TradeGear_Config::manual_connection()): ?>
            <details><summary><?php esc_html_e('Advanced connection settings (filled by your connection code)', 'tradegear'); ?></summary><table class="form-table">
                <?php foreach (['page_url'=>__('TradeGear chatbox URL', 'tradegear'), 'api_url'=>__('Assistant API URL', 'tradegear'), 'site_id'=>__('Registered assistant site ID', 'tradegear')] as $key=>$label): ?>
                <tr><th><label for="assistant_<?php echo esc_attr($key); ?>"><?php echo esc_html($label); ?></label></th><td><input class="regular-text" id="assistant_<?php echo esc_attr($key); ?>" name="assistant_<?php echo esc_attr($key); ?>" value="<?php echo esc_attr($cfg[$key]); ?>"></td></tr>
                <?php endforeach; ?>
                <tr><th><?php esc_html_e('Site chat key', 'tradegear'); ?></th><td><input type="password" name="assistant_chat_key" class="regular-text" autocomplete="new-password" placeholder="<?php echo $cfg['chat_key'] !== '' ? esc_attr__('Configured — leave blank to keep', 'tradegear') : esc_attr__('Paste the site chat key', 'tradegear'); ?>"><p class="description"><?php esc_html_e('Use the chat key, not the administrator key.', 'tradegear'); ?></p><label><input type="checkbox" name="assistant_clear_key" value="1"> <?php esc_html_e('Remove the saved key', 'tradegear'); ?></label></td></tr>
            </table>
            </details>
            <?php endif; ?>
            <?php submit_button(__('Save assistant settings', 'tradegear')); ?>
        </form>
        <?php
    }
}
