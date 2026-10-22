<?php
/** Bounded technical events; never accept free text, customer content or credentials. */
if (!defined('ABSPATH')) { exit; }
if (!defined('TRADEGEAR_LOADED')) { exit; }

class TradeGear_Diagnostics
{
    const OPTION = 'tradegear_diagnostics';
    const CONSENT = 'tradegear_diagnostics_consent';
    const DELIVERY = 'tradegear_diagnostics_delivery';
    const LOCK = 'tradegear_diagnostics_lock';
    const HOOK = 'tradegear_diagnostics_flush';
    const RECURRENCE = 'tradegear_diagnostics_quarter_hour';
    const MAX_EVENTS = 50;
    const MAX_AGE = 604800;
    const EVENTS = ['connection', 'configuration', 'translation_lookup', 'translation_poll', 'translation_rendered', 'chat', 'knowledge_sync'];
    const OUTCOMES = ['ok', 'unavailable', 'refused', 'invalid', 'pending', 'revoked', 'paused', 'storage'];

    /** @var callable|null Pure-test transport. Production always uses WordPress safe HTTP. */
    public static $transport;

    public static function register(): void
    {
        add_filter('cron_schedules', function ($schedules) {
            $schedules[self::RECURRENCE] = ['interval' => 900, 'display' => __('Every 15 minutes', 'tradegear')];
            return $schedules;
        });
        add_action('init', [self::class, 'schedule']);
        add_action(self::HOOK, [self::class, 'flush']);
        add_action('admin_post_tradegear_diagnostics', [self::class, 'handle']);
        add_action('admin_enqueue_scripts', [self::class, 'enqueue']);
    }

    public static function enqueue(string $hook): void
    {
        if ($hook !== 'settings_page_sd-translate' || !current_user_can('manage_options')) { return; }
        wp_enqueue_script('tradegear-diagnostics', plugins_url('assets/diagnostics.js', TRADEGEAR_FILE), [], TRADEGEAR_VERSION, true);
    }

    /** Explicit allowlist, never export configuration arrays or remote error bodies. */
    public static function setup_report(): array
    {
        $config = TradeGear_Config::load();
        $assistant = TradeGear_Assistant::config();
        $sync = TradeGear_Assistant_Sync::config();
        $mode = (string)($config['mode'] ?? 'off');
        return [
            'reportVersion' => 1, 'pluginVersion' => TRADEGEAR_VERSION,
            'generatedAt' => gmdate('Y-m-d\TH:i:s\Z'),
            'setup' => [
                'translationMode' => in_array($mode, ['off', 'test', 'live'], true) ? $mode : 'off',
                'enabledLanguages' => count(TradeGear_Config::enabled_languages($config)),
                'translationCredentialsPresent' => !empty($config['token']),
                'assistantEnabled' => !empty($assistant['enabled']),
                'assistantCredentialsPresent' => TradeGear_Assistant::configured($assistant),
                'knowledgeSyncEnabled' => !empty($sync['enabled']),
                'knowledgeCredentialsPresent' => TradeGear_Assistant_Sync::configured($sync),
                'diagnosticSharing' => self::consent(),
            ],
            'events' => array_values(array_filter(array_map([self::class, 'clean'], self::entries()))),
        ];
    }

    public static function consent(): bool
    {
        // WordPress reads scalar options back from the database as strings.
        return in_array(get_option(self::CONSENT, false), [true, '1', 1], true);
    }

    /** Only these five fields may leave WordPress. Revalidate even locally stored rows. */
    public static function clean($row): ?array
    {
        if (!is_array($row) || !in_array($row['event'] ?? null, self::EVENTS, true)
            || !in_array($row['outcome'] ?? null, self::OUTCOMES, true)
            || !is_int($row['httpStatus'] ?? null)
            || ($row['httpStatus'] !== 0 && ($row['httpStatus'] < 100 || $row['httpStatus'] > 599))
            || !is_string($row['version'] ?? null) || !preg_match('/^[0-9]{1,6}\.[0-9]{1,6}\.[0-9]{1,6}$/D', $row['version'])
            || !is_string($row['occurredAt'] ?? null) || !preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$/D', $row['occurredAt'])) {
            return null;
        }
        $when = strtotime($row['occurredAt']);
        if (!$when || gmdate('Y-m-d\TH:i:s\Z', $when) !== $row['occurredAt']
            || $when < time() - self::MAX_AGE || $when > time() + 300) { return null; }
        return array_intersect_key($row, array_flip(['event', 'outcome', 'httpStatus', 'version', 'occurredAt']));
    }

    public static function entries(): array
    {
        $saved = get_option(self::OPTION, []);
        $rows = [];
        foreach (is_array($saved) ? array_slice($saved, -self::MAX_EVENTS) : [] as $row) {
            $clean = self::clean($row);
            if ($clean !== null) { $rows[] = $clean + ['sent' => !empty($row['sent'])]; }
        }
        return $rows;
    }

    /** Best effort only. This never makes a network call or changes feature behaviour. */
    public static function record(string $event, string $outcome, int $status = 0): void
    {
        try {
            $row = self::clean(['event' => $event, 'outcome' => $outcome, 'httpStatus' => $status,
                'version' => TRADEGEAR_VERSION, 'occurredAt' => gmdate('Y-m-d\TH:i:s\Z')]);
            if ($row === null) { return; }
            $rows = self::entries();
            foreach (array_reverse($rows) as $previous) {
                if (strtotime($previous['occurredAt']) < time() - 300) { break; }
                if ($previous['event'] === $event && $previous['outcome'] === $outcome && $previous['httpStatus'] === $status) { return; }
            }
            $rows[] = $row + ['sent' => false];
            update_option(self::OPTION, array_slice($rows, -self::MAX_EVENTS), false);
        } catch (Throwable $ignored) { /* Diagnostics must never break translation or chat. */ }
    }

    public static function outcome(int $status): string
    {
        if ($status >= 200 && $status < 300) { return 'ok'; }
        if ($status === 401 || $status === 403) { return 'revoked'; }
        if ($status === 428 || $status === 409) { return 'pending'; }
        if ($status >= 400 && $status < 500) { return 'refused'; }
        return 'unavailable';
    }

    private static function destination(): array
    {
        $assistant = TradeGear_Assistant::config();
        $sync = TradeGear_Assistant_Sync::config();
        $origin = TradeGear_Assistant::origin((string)($assistant['api_url'] ?? ''));
        if (strpos($origin, 'https://') !== 0 || empty($assistant['site_id'])
            || strlen((string)($sync['sync_key'] ?? '')) < 32) { return []; }
        return [$origin . '/api/plugin-diagnostics', (string)$assistant['site_id'], (string)$sync['sync_key']];
    }

    public static function schedule(): void
    {
        // Physical expiry also happens on quiet sites whenever WordPress runs again.
        $rows = self::entries();
        if (get_option(self::OPTION, []) !== $rows) { update_option(self::OPTION, $rows, false); }
        if (!self::consent() || !self::destination()) { self::unschedule(); return; }
        if (!wp_next_scheduled(self::HOOK)) { wp_schedule_event(time() + 900, self::RECURRENCE, self::HOOK); }
    }

    public static function unschedule(): void { wp_clear_scheduled_hook(self::HOOK); }

    public static function set_consent(bool $enabled): void
    {
        update_option(self::CONSENT, $enabled, false);
        if (!$enabled) {
            // Do not revive previously pending uploads after consent is revoked.
            $rows = self::entries();
            foreach ($rows as &$row) { $row['sent'] = true; }
            unset($row);
            update_option(self::OPTION, $rows, false);
        }
        self::schedule();
    }

    public static function clear(): void
    {
        delete_option(self::OPTION);
        delete_option(self::DELIVERY);
    }

    /** Runs only in background WP-Cron. A rejected/failed upload remains bounded for retry. */
    public static function flush(): void
    {
        if (!self::consent() || !($destination = self::destination())) { return; }
        // Prevent overlapping cron workers. A dead worker's lease expires in one minute.
        $lease = get_option(self::LOCK, 0);
        if (is_numeric($lease) && (int)$lease < time()) { delete_option(self::LOCK); }
        if (!add_option(self::LOCK, time() + 60, '', false)) { return; }
        try {
            $batch = [];
            foreach (self::entries() as $row) {
                if (empty($row['sent'])) { $batch[] = self::clean($row); }
                if (count($batch) === 20) { break; }
            }
            if (!$batch) { return; }
            [$url, $site, $key] = $destination;
            $call = self::$transport ?? 'wp_safe_remote_post';
            $response = $call($url, ['timeout' => 5, 'redirection' => 0, 'sslverify' => true,
                'limit_response_size' => 4096,
                'headers' => ['Content-Type' => 'application/json', 'Authorization' => 'Bearer ' . $key, 'X-Site-Id' => $site],
                'body' => wp_json_encode(['events' => $batch])]);
            $code = is_wp_error($response) ? 0 : (int)wp_remote_retrieve_response_code($response);
            $body = $code === 200 ? json_decode((string)wp_remote_retrieve_body($response), true) : null;
            $accepted = is_array($body) && ($body['accepted'] ?? null) === count($batch);
            update_option(self::DELIVERY, ['checked' => time(), 'httpStatus' => $code, 'accepted' => $accepted], false);
            if (!$accepted || !self::consent()) { return; }
            // Re-read so events recorded while the HTTP call ran are retained.
            $rows = self::entries();
            foreach ($rows as &$row) {
                if (in_array(self::clean($row), $batch, true)) { $row['sent'] = true; }
            }
            unset($row);
            update_option(self::OPTION, $rows, false);
        } catch (Throwable $ignored) {
            update_option(self::DELIVERY, ['checked' => time(), 'httpStatus' => 0, 'accepted' => false], false);
        } finally { delete_option(self::LOCK); }
    }

    public static function handle(): void
    {
        if (!current_user_can('manage_options')) { wp_die(esc_html__('Forbidden', 'tradegear')); }
        check_admin_referer('tradegear_diagnostics');
        if (!empty($_POST['diagnostics_clear'])) { self::clear(); }
        else { self::set_consent(!empty($_POST['diagnostics_share'])); }
        wp_safe_redirect(admin_url('options-general.php?page=sd-translate#tradegear-diagnostics'));
        exit;
    }

    public static function render(): void
    {
        ?>
        <details id="tradegear-diagnostics" data-tradegear-diagnostics>
        <summary><?php esc_html_e('Troubleshooting and diagnostics', 'tradegear'); ?></summary>
        <p><?php esc_html_e('This site keeps up to 50 technical events for seven days. Repeated events are suppressed. No page text, chat messages, email addresses, visitor identifiers or keys are recorded.', 'tradegear'); ?></p>
        <p><button type="button" class="button" data-tradegear-copy-report><?php esc_html_e('Copy setup report', 'tradegear'); ?></button></p>
        <p class="description"><?php esc_html_e('Copy this report to share with support. It contains setup flags and recent technical events, without URLs, keys or customer content. Copying does not upload anything.', 'tradegear'); ?></p>
        <label for="tradegear-setup-report"><?php esc_html_e('Setup report', 'tradegear'); ?></label>
        <textarea id="tradegear-setup-report" data-tradegear-setup-report readonly rows="8" style="width:100%" aria-describedby="tradegear-copy-status"><?php echo esc_textarea(wp_json_encode(self::setup_report(), JSON_PRETTY_PRINT)); ?></textarea>
        <p id="tradegear-copy-status" role="status" aria-live="polite" data-copied="<?php esc_attr_e('Setup report copied.', 'tradegear'); ?>" data-manual="<?php esc_attr_e('Select and copy the report below.', 'tradegear'); ?>"></p>
        <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
            <input type="hidden" name="action" value="tradegear_diagnostics">
            <?php wp_nonce_field('tradegear_diagnostics'); ?>
            <p><label><input type="checkbox" name="diagnostics_share" value="1" <?php checked(self::consent()); ?>> <?php esc_html_e('Share technical diagnostics with TradeGear to help resolve setup and service errors', 'tradegear'); ?></label></p>
            <p class="description"><?php esc_html_e('Optional, off by default. After connection, recent and future event categories, HTTP status codes, plugin version and timestamps are sent in background batches, linked to your registered website in Google Cloud Logging. We also keep first-use dates and the latest technical failure for that website until its record is erased. No Google credentials are installed on WordPress. Turning sharing off stops future uploads; already delivered events follow the service’s log retention policy.', 'tradegear'); ?></p>
            <?php submit_button(__('Save diagnostics preference', 'tradegear'), 'secondary'); ?>
            <button class="button" name="diagnostics_clear" value="1"><?php esc_html_e('Clear local diagnostics', 'tradegear'); ?></button>
        </form>
        <?php $delivery = get_option(self::DELIVERY, []); if (!empty($delivery['checked'])): ?>
        <p role="status"><?php echo !empty($delivery['accepted']) ? esc_html__('Last background upload accepted.', 'tradegear') : esc_html__('Last background upload failed; pending events will be retried.', 'tradegear'); ?> <?php echo esc_html('HTTP ' . (int)$delivery['httpStatus']); ?></p>
        <?php endif; ?>
        <pre data-tradegear-diagnostic-log style="max-height:240px;overflow:auto;white-space:pre-wrap"><?php echo esc_html(wp_json_encode(self::entries(), JSON_PRETTY_PRINT)); ?></pre>
        </details>
        <?php
    }
}
