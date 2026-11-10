<?php
/**
 * TradeGear — self-service connection to the hosted service.
 *
 * The shop admin pastes one short-lived connection code from the TradeGear
 * dashboard; the plugin exchanges it server-to-server for this site's real
 * credentials and fills the three settings sections automatically. Domain
 * proof is part of the exchange: TradeGear fetches the challenge served by
 * this WordPress (the REST route below), so only a shop that actually runs
 * this plugin on the claimed domain can complete pairing.
 *
 * Wire format (POST {pairing}/pair/v1/connect, body {"code","origin"}):
 *   200 {"assistant":{siteId,chatKey,syncKey,apiUrl},"translation":{engineUrl,siteKey,token},"languages":{...}}
 *   428 {"status":"challenge_required","challenge":...}  — write the challenge, retry
 *   403 wrong site for this code · 404 unknown/expired/consumed code · 409 origin taken
 */
if (!defined('ABSPATH')) { exit; }
if (!defined('TRADEGEAR_LOADED')) { exit; }

class TradeGear_Connect
{
    const OPTION_PAIRING = 'sd_translate_pairing_url';
    const OPTION_CHALLENGE = 'sd_translate_connect_challenge';
    const DEFAULT_PAIRING = 'https://assistant.tradegear.org';

    /** @var callable|null test seam: replaces wp_remote_request in the pure suite. */
    public static $transport;

    public static function register(): void
    {
        add_action('rest_api_init', [self::class, 'routes']);
        add_action('admin_post_tradegear_connect', [self::class, 'handle']);
    }

    public static function pairing_url(): string
    {
        $configured = TradeGear_Config::constant_value('PAIRING_URL');
        if ($configured !== null) { return rtrim((string)$configured, '/'); }
        $saved = (string)get_option(self::OPTION_PAIRING, '');
        $url = $saved !== '' ? $saved : (string)(TradeGear_Assistant::config()['api_url'] ?? '');
        $origin = TradeGear_Assistant::origin($url);
        return $origin !== '' ? rtrim($origin, '/') : self::DEFAULT_PAIRING;
    }

    // ---- the challenge route ---------------------------------------------------------

    public static function routes(): void
    {
        register_rest_route('sd-translate/v1', '/connect/challenge', [
            'methods' => 'GET',
            'callback' => [self::class, 'serve_challenge'],
            'permission_callback' => '__return_true',
        ]);
    }

    /** What the REST route answers. Public by design: the challenge is worthless
     *  without the single-use code only the shop admin holds. */
    public static function challenge_payload(): array
    {
        return ['token' => (string)get_option(self::OPTION_CHALLENGE, '')];
    }

    public static function serve_challenge()
    {
        return new WP_REST_Response(self::challenge_payload(), 200, ['Cache-Control' => 'no-store']);
    }

    // ---- the exchange -------------------------------------------------------------

    /** One round trip against the pairing endpoint. ['status'=>int, 'body'=>array|null]; status 0 = unreachable. */
    public static function request(string $url, array $body): array
    {
        $call = self::$transport ?? 'wp_remote_request';
        $response = $call($url, [
            'method' => 'POST', 'timeout' => 30, 'redirection' => 0, 'sslverify' => true,
            'limit_response_size' => 20000,
            'headers' => ['Content-Type' => 'application/json'],
            'body' => wp_json_encode($body),
        ]);
        if (is_wp_error($response)) { return ['status' => 0, 'body' => null]; }
        $code = (int)wp_remote_retrieve_response_code($response);
        $data = json_decode((string)wp_remote_retrieve_body($response), true);
        return ['status' => $code, 'body' => is_array($data) ? $data : null];
    }

    /**
     * The protocol state machine. A 428 hands over the challenge to serve on this
     * domain; it is written and the exchange retried immediately once, so a shop
     * with the plugin active completes in one press of the button. A second 428
     * means the challenge route is not reachable from outside yet (caching, DNS,
     * a staging firewall) — the challenge stays served and the admin can retry.
     */
    public static function pair(string $pairing_url, string $origin, string $code): array
    {
        $endpoint = rtrim($pairing_url, '/') . '/pair/v1/connect';
        $attempt = self::request($endpoint, ['code' => $code, 'origin' => $origin]);
        if ($attempt['status'] === 428 && is_array($attempt['body'])
            && is_string($attempt['body']['challenge'] ?? null) && $attempt['body']['challenge'] !== '') {
            update_option(self::OPTION_CHALLENGE, $attempt['body']['challenge']);
            $attempt = self::request($endpoint, ['code' => $code, 'origin' => $origin]);
        }
        return $attempt;
    }

    /** Writes the three credential options from a 200 body. False when the body does
     *  not carry a complete assistant credential set (never half-apply a response). */
    public static function apply(array $body): bool
    {
        $assistant = $body['assistant'] ?? null;
        if (!is_array($assistant)
            || !is_string($assistant['siteId'] ?? null) || $assistant['siteId'] === ''
            || !is_string($assistant['chatKey'] ?? null) || strlen($assistant['chatKey']) < 32
            || !is_string($assistant['syncKey'] ?? null) || strlen($assistant['syncKey']) < 32
            || !is_string($assistant['apiUrl'] ?? null) || strpos($assistant['apiUrl'], 'https://') !== 0) {
            return false;
        }
        $a = TradeGear_Assistant::config();
        if (is_string($assistant['pageUrl'] ?? null) && TradeGear_Assistant::origin($assistant['pageUrl']) !== '') {
            $a['page_url'] = $assistant['pageUrl'];
        }
        $a['site_id'] = $assistant['siteId'];
        $a['chat_key'] = $assistant['chatKey'];
        $a['api_url'] = rtrim($assistant['apiUrl'], '/');
        // A connection is a set of credentials. A server that predates order help sends no
        // commerce key, and the plugin must not keep using one from a previous connection.
        $a['commerce_key'] = is_string($assistant['commerceKey'] ?? null)
            && strlen((string)$assistant['commerceKey']) >= 32 ? (string)$assistant['commerceKey'] : '';
        update_option(TradeGear_Assistant::OPTION, $a, false);

        $sync = TradeGear_Assistant_Sync::config();
        $sync['sync_key'] = $assistant['syncKey'];
        update_option(TradeGear_Assistant_Sync::OPTION, $sync, false);

        // Translation credentials arrive only when the site's package includes them
        // (assistant-only sites keep whatever engine settings they already have).
        $translation = $body['translation'] ?? null;
        if (is_array($translation) && is_string($translation['token'] ?? null) && $translation['token'] !== ''
            && is_string($translation['siteKey'] ?? null) && $translation['siteKey'] !== ''
            && is_string($translation['engineUrl'] ?? null) && strpos($translation['engineUrl'], 'https://') === 0) {
            $sd = get_option('sd_translate', []);
            if (!is_array($sd)) { $sd = []; }
            $sd['token'] = $translation['token'];
            $sd['site'] = $translation['siteKey'];
            $sd['engine_url'] = rtrim($translation['engineUrl'], '/');
            // Retain plan metadata. Only the local show_credit setting grants permission
            // to display a public credit; pairing must never opt the owner in.
            $plan = $body['plan'] ?? null;
            if (is_array($plan) && is_string($plan['id'] ?? null) && TradeGear_Config::valid_plan($plan['id'])) {
                $sd['plan'] = $plan['id'];
                $sd['branded'] = (($plan['branded'] ?? false) === true);
            }
            update_option('sd_translate', $sd);
        }
        $languages = $body['languages'] ?? [];
        if (is_string($languages['source'] ?? null) && is_array($languages['targets'] ?? null)) {
            TradeGear_Config::apply_languages($languages['source'], $languages['targets']);
        }
        delete_option(self::OPTION_CHALLENGE);
        return true;
    }

    // ---- administration ---------------------------------------------------------------

    public static function render_status(bool $compact = false): void
    {
        $translation = TradeGear_Bootstrap::config();
        $assistant = TradeGear_Assistant::config();
        $sync = TradeGear_Assistant_Sync::config();
        $ready = [
            __('Translation', 'tradegear') => !empty($translation['engine_url']) && !empty($translation['token']),
            __('Chat', 'tradegear') => TradeGear_Assistant::configured(array_merge($assistant, ['enabled' => true])),
            __('Knowledge synchronization', 'tradegear') => TradeGear_Assistant_Sync::configured(array_merge($sync, ['enabled' => true])),
        ];
        $status = TradeGear_Client::configuration_status($translation);
        ?>
        <div data-tradegear-connection>
        <p><strong><?php esc_html_e('Website:', 'tradegear'); ?></strong> <?php echo esc_html(TradeGear_Assistant::origin(home_url('/'))); ?></p>
        <ul><?php foreach ($ready as $label => $configured): ?>
            <li><?php echo esc_html($label); ?>: <?php echo $configured ? esc_html__('connection saved', 'tradegear') : esc_html__('not connected', 'tradegear'); ?></li>
        <?php endforeach; ?></ul>
        <p><?php esc_html_e('Languages and plan settings refresh automatically from your account every five minutes when WordPress scheduled tasks run.', 'tradegear'); ?></p>
        <?php if (!$compact): ?>
        <?php if ($status['success']): ?>
            <p><?php esc_html_e('Account settings last received:', 'tradegear'); ?> <?php echo esc_html(wp_date(get_option('date_format') . ' ' . get_option('time_format'), (int)$status['success'])); ?></p>
        <?php else: ?>
            <p><?php esc_html_e('Account settings have not been refreshed for this connection yet.', 'tradegear'); ?></p>
        <?php endif; ?>
        <?php endif; ?>
        <?php if ($status['state'] === 'revoked'): ?>
            <p role="status"><?php esc_html_e('TradeGear no longer accepts this website\'s connection: it was disconnected or replaced in your TradeGear dashboard. Existing settings were kept. Create a new connection code in the dashboard and connect again.', 'tradegear'); ?></p>
        <?php elseif ($status['state'] === 'paused'): ?>
            <p role="status"><?php esc_html_e('TradeGear still had this website paused from when the plugin was switched off. The plugin has asked TradeGear to resume it; this message clears once a refresh succeeds.', 'tradegear'); ?></p>
        <?php elseif (!in_array($status['state'], ['pending', 'ok'], true)): ?>
            <p role="status"><?php esc_html_e('The latest account refresh failed. Existing settings were kept. Automatic refresh will retry; reconnect if the problem persists.', 'tradegear'); ?></p>
        <?php endif; ?>
        </div>
        <?php
    }

    /** The redirect verdict for an exchange result, without the redirect itself. */
    public static function redirect_key(array $result): string
    {
        if ($result['status'] === 200 && is_array($result['body']) && self::apply($result['body'])) {
            // Credentials changed: push the catalogue so the assistant is not answering from yesterday's shop.
            TradeGear_Assistant_Sync::mark_dirty();
            TradeGear_Diagnostics::record('connection', 'ok', 200);
            return 'ok';
        }
        $meaning = [404 => 'bad_code', 403 => 'wrong_site', 428 => 'challenge_pending', 409 => 'taken', 0 => 'unreachable'];
        TradeGear_Diagnostics::record('connection', $result['status'] === 200 ? 'invalid' : TradeGear_Diagnostics::outcome((int)$result['status']), (int)$result['status']);
        return $meaning[$result['status']] ?? 'failed';
    }

    public static function handle(): void
    {
        if (!current_user_can('manage_options')) { wp_die(esc_html__('Forbidden', 'tradegear')); }
        check_admin_referer('tradegear_connect');
        $code = trim(sanitize_text_field(wp_unslash($_POST['tradegear_connect_code'] ?? '')));
        $pairing = TradeGear_Config::manual_connection() ? trim(sanitize_text_field(wp_unslash($_POST['tradegear_connect_pairing_url'] ?? ''))) : '';
        $origin = TradeGear_Assistant::origin((string)home_url('/'));
        $endpoint = TradeGear_Assistant::origin($pairing !== '' ? $pairing : self::pairing_url());
        if ($origin === '' || $endpoint === '' || strpos($origin, 'https://') !== 0
            || !preg_match('/^[A-Za-z0-9_-]{16,128}$/D', $code)) {
            TradeGear_Diagnostics::record('connection', 'invalid');
            wp_safe_redirect(admin_url('options-general.php?page=sd-translate&connect=bad_input'));
            exit;
        }
        if ($pairing !== '' && $endpoint !== '') { update_option(self::OPTION_PAIRING, $endpoint, false); }
        $result = self::pair($endpoint, $origin, $code);
        wp_safe_redirect(admin_url('options-general.php?page=sd-translate&connect=' . self::redirect_key($result)));
        exit;
    }

    public static function render_settings(bool $compact = false): void
    {
        $messages = [
            'ok' => __('Connected. Your credentials are saved. Choose a translation mode below and enable the assistant and knowledge synchronization when you are ready. Connecting does not turn these features on automatically.', 'tradegear'),
            'bad_code' => __('Unknown or expired code. Generate a fresh connection code in the TradeGear dashboard — each code works once, for 15 minutes.', 'tradegear'),
            'wrong_site' => __('Wrong site. This connection code was issued for a different website.', 'tradegear'),
            'challenge_pending' => __('Domain check pending. The challenge is now served on this site; press Connect again in a moment. If it keeps failing, make sure this site is reachable from the public internet on its own domain.', 'tradegear'),
            'taken' => __('Already connected elsewhere. That website origin is connected to another TradeGear workspace. Disconnect it there first.', 'tradegear'),
            'unreachable' => __('TradeGear could not be reached. Please try again shortly.', 'tradegear'),
            'bad_input' => __('Paste the connection code from the TradeGear dashboard. This site must be reachable over HTTPS.', 'tradegear'),
            'failed' => __('Connection failed. Nothing was changed. Try again with a fresh connection code from your dashboard.', 'tradegear'),
        ];
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only, allowlisted notice after the nonce-protected connection POST; never changes settings.
        $key = isset($_GET['connect']) ? sanitize_key(wp_unslash($_GET['connect'])) : '';
        if (isset($messages[$key])) {
            echo '<div class="notice ' . ($key === 'ok' ? 'notice-success' : 'notice-error') . ' inline"><p>' . esc_html($messages[$key]) . '</p></div>';
        }
        ?>
        <h2 id="tradegear-connect"><?php esc_html_e('Connection', 'tradegear'); ?></h2>
        <?php self::render_status($compact); ?>
        <?php if ($compact):
            $translation = TradeGear_Bootstrap::config();
            $assistant = TradeGear_Assistant::config();
            $connected = (!empty($translation['engine_url']) && !empty($translation['token']))
                || TradeGear_Assistant::configured(array_merge($assistant, ['enabled' => true])); ?>
        <details data-tradegear-pairing <?php if (!$connected) { echo 'open'; } ?>>
        <summary><?php echo $connected ? esc_html__('Reconnect website', 'tradegear') : esc_html__('Connect this website', 'tradegear'); ?></summary>
        <?php endif; ?>
        <ol><li><?php esc_html_e('Create an account or open your dashboard above, then add this website and choose its languages.', 'tradegear'); ?></li>
        <li><?php esc_html_e('On your website card, choose Connect this website. Copy the code, then use Return to WordPress setup to come back here.', 'tradegear'); ?></li>
        <li><?php esc_html_e('Paste the code below and press Connect. Then enable the features you want on this site.', 'tradegear'); ?></li></ol>
        <p><?php esc_html_e('Connect once with a code from your dashboard. TradeGear verifies this website and automatically supplies its service addresses and keys for translation, chat and knowledge synchronization. You do not need to copy individual keys. Codes expire after 15 minutes.', 'tradegear'); ?></p>
        <p class="description"><?php esc_html_e('Connecting sends this website’s origin and connection code to TradeGear for verification. Content sharing starts only when you enable the features below.', 'tradegear'); ?></p>
        <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
            <input type="hidden" name="action" value="tradegear_connect">
            <?php wp_nonce_field('tradegear_connect'); ?>
            <table class="form-table">
                <tr><th><?php esc_html_e('Connection code', 'tradegear'); ?></th><td>
                    <input type="text" name="tradegear_connect_code" class="regular-text" autocomplete="off"
                        placeholder="<?php esc_attr_e('Paste the code from the TradeGear dashboard', 'tradegear'); ?>">
                    <p class="description"><?php esc_html_e('TradeGear dashboard → your website →', 'tradegear'); ?> <em><?php esc_html_e('Connect this website', 'tradegear'); ?></em>.</p>
                </td></tr>
                <?php if (TradeGear_Config::manual_connection()): ?>
                <tr><th><?php esc_html_e('Custom deployment', 'tradegear'); ?></th><td><details><summary><?php esc_html_e('Advanced connection settings', 'tradegear'); ?></summary>
                    <input type="text" name="tradegear_connect_pairing_url" class="regular-text"
                        value="<?php echo esc_attr(self::pairing_url()); ?>" placeholder="<?php echo esc_attr(self::DEFAULT_PAIRING); ?>">
                    <p class="description"><?php esc_html_e('Configured automatically for the hosted service. TRADEGEAR_PAIRING_URL in wp-config.php overrides this value.', 'tradegear'); ?></p></details>
                </td></tr>
                <?php endif; ?>
            </table>
            <?php submit_button(__('Connect', 'tradegear'), 'primary', 'submit', false); ?>
        </form>
        <?php if ($compact): ?></details><?php endif; ?>
        <?php
    }
}
