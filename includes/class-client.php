<?php
/**
 * TradeGear — engine client (fire-and-forget lookups + poll).
 *
 * Misses are POSTed to the engine in a NON-BLOCKING request (timeout 0.05s)
 * so page latency never depends on the engine. Batches are capped at
 * lookup_batch (default 300) segments. Serving translations arrive via the
 * WP-Cron poll (sd_translate_poll, every 5 min) which pulls changes since
 * the stored version watermark and upserts them.
 */

if (!defined('ABSPATH')) { exit; }
if (!defined('TRADEGEAR_LOADED')) { header('HTTP/1.1 403 Forbidden'); exit; }

class TradeGear_Client
{
    const CRON_HOOK    = 'sd_translate_poll';
    const CRON_RECURRENCE = 'tradegear_five_minutes';
    const CONFIG_STATUS = 'sd_translate_config_status';

    private static function connection_fingerprint(array $config): string
    {
        return hash('sha256', wp_json_encode([
            $config['engine_url'] ?? '', $config['site'] ?? '', $config['token'] ?? '',
        ]));
    }

    /** A successful pull is distinct from merely having saved credentials. */
    public static function configuration_status(array $config): array
    {
        $saved = get_option(self::CONFIG_STATUS, []);
        if (!is_array($saved) || ($saved['connection'] ?? '') !== self::connection_fingerprint($config)) {
            return ['checked' => 0, 'success' => 0, 'state' => 'pending'];
        }
        return $saved;
    }

    private static function configuration_result(array $config, string $state, int $code = 0): bool
    {
        $status = self::configuration_status($config);
        $status['connection'] = self::connection_fingerprint($config);
        $status['checked'] = time();
        $status['state'] = $state;
        if ($state === 'ok') { $status['success'] = $status['checked']; }
        update_option(self::CONFIG_STATUS, $status, false);
        TradeGear_Diagnostics::record('configuration', $state, $code);
        return $state === 'ok';
    }

    /**
     * Queue misses at the engine: POST /lookup {site, lang, url, segments},
     * fire-and-forget. Returns the number of requests attempted.
     */
    public static function fire_lookup(string $lang, string $url, array $misses, array $config): int
    {
        $n = 0;
        foreach (self::lookup_requests($lang, $url, $misses, $config) as [$endpoint, $args]) {
            $response = wp_remote_post($endpoint, array_merge($args, [
                'timeout'  => 0.05,          // never block the page
                'blocking' => false,
            ]));
            // A non-blocking dispatch has no HTTP verdict; only immediate transport errors are known.
            if (is_wp_error($response)) { TradeGear_Diagnostics::record('translation_lookup', 'unavailable'); }
            $n++;
        }
        return $n;
    }

    /**
     * The warm-up's lookup: it runs in the background, so it waits for the answer. A
     * refusal (allowance used up, site paused, language removed) then stops the warm-up
     * instead of being repeated for every page. Returns the first status other than 200,
     * 200 when every batch was accepted, 0 when the engine could not be reached.
     */
    public static function lookup_now(string $lang, string $url, array $misses, array $config): int
    {
        $status = 200;
        foreach (self::lookup_requests($lang, $url, $misses, $config) as [$endpoint, $args]) {
            $res = wp_remote_post($endpoint, array_merge($args, ['timeout' => 15]));
            $code = is_wp_error($res) ? 0 : (int)wp_remote_retrieve_response_code($res);
            TradeGear_Diagnostics::record('translation_lookup', TradeGear_Diagnostics::outcome($code), $code);
            if ($code !== 200) { return $code; }
        }
        return $status;
    }

    /** POST /lookup {site, lang, source, url, segments} in batches of lookup_batch. */
    private static function lookup_requests(string $lang, string $url, array $misses, array $config): array
    {
        $engine = rtrim((string)($config['engine_url'] ?? ''), '/');
        $token = (string)($config['token'] ?? '');
        if ($engine === '' || $token === '' || !$misses) { return []; }
        if (!function_exists('wp_remote_post')) { return []; }

        $batch_max = max(1, (int)($config['lookup_batch'] ?? 300));
        $requests = [];
        foreach (array_chunk($misses, $batch_max) as $batch) {
            $body = wp_json_encode([
                'site'     => (string)($config['site'] ?? ''),
                'lang'     => $lang,
                'source'   => $config['source_language'] ?? 'en',
                'url'      => $url,
                'segments' => array_map(function ($m) {
                    return ['h' => $m['h'], 's' => $m['s'], 'kind' => $m['kind']];
                }, array_values($batch)),
            ]);
            if ($body === false) { continue; }
            $requests[] = [$engine . '/lookup', [
                'headers'   => [
                    'Content-Type'  => 'application/json',
                    'Authorization'  => 'Bearer ' . $token,
                ],
                'body'      => $body,
                'sslverify' => true,
            ]];
        }
        return $requests;
    }

    /** Text the engine still has queued for this website in a language; null when unknown. */
    public static function outstanding(array $config, string $lang): ?int
    {
        $engine = rtrim((string)($config['engine_url'] ?? ''), '/');
        $token = (string)($config['token'] ?? '');
        if ($engine === '' || $token === '' || !function_exists('wp_remote_get')) { return null; }
        $res = wp_remote_get(add_query_arg(['site' => (string)($config['site'] ?? ''), 'lang' => $lang], $engine . '/stats'), [
            'headers' => ['Authorization' => 'Bearer ' . $token], 'timeout' => 10, 'sslverify' => true,
        ]);
        if (is_wp_error($res) || (int)wp_remote_retrieve_response_code($res) !== 200) { return null; }
        $data = json_decode((string)wp_remote_retrieve_body($res), true);
        return is_array($data) && is_int($data['queued_outstanding'] ?? null) ? $data['queued_outstanding'] : null;
    }

    /**
     * Tell the engine how a warm-up it asked for went (POST /warm/report). Returns the HTTP
     * status, 0 when the engine could not be reached.
     */
    public static function report_warm(array $config, string $lang, string $id, string $outcome, ?int $pages): int
    {
        $engine = rtrim((string)($config['engine_url'] ?? ''), '/');
        $token = (string)($config['token'] ?? '');
        if ($engine === '' || $token === '' || !function_exists('wp_remote_post')) { return 0; }
        $body = ['site' => (string)($config['site'] ?? ''), 'lang' => $lang, 'id' => $id, 'outcome' => $outcome];
        if ($pages !== null) { $body['pages'] = $pages; }
        $res = wp_remote_post($engine . '/warm/report', [
            'headers' => ['Authorization' => 'Bearer ' . $token, 'Content-Type' => 'application/json'],
            'body' => wp_json_encode($body), 'timeout' => 10, 'sslverify' => true, 'redirection' => 0,
        ]);
        return is_wp_error($res) ? 0 : (int)wp_remote_retrieve_response_code($res);
    }

    /**
     * Cron tick: GET /changes?site&lang&since&limit=500 for each enabled
     * language; upsert items; persist the new version watermark. Returns
     * the number of items applied.
     */
    public static function poll_changes(array $config): int
    {
        $engine = rtrim((string)($config['engine_url'] ?? ''), '/');
        $token = (string)($config['token'] ?? '');
        if ($engine === '' || $token === '') { return 0; }
        if (!function_exists('wp_remote_get')) { return 0; }

        $applied = 0;
        foreach (TradeGear_Config::enabled_languages($config) as $lang) {
            $since = (int)TradeGear_Store::get_meta('version:' . $lang, '0');
            $more = true;
            $guard = 0;
            while ($more && $guard++ < 20) {
                $url = add_query_arg([
                    'site'  => (string)($config['site'] ?? ''),
                    'lang'  => $lang,
                    'since' => $since,
                    'generation' => TradeGear_Store::generation($lang),
                    'limit' => 500,
                ], $engine . '/changes');
                $res = wp_remote_get($url, [
                    'headers'  => ['Authorization' => 'Bearer ' . $token],
                    'timeout'  => 10,
                    'sslverify' => true,
                ]);
                $code = is_wp_error($res) ? 0 : (int)wp_remote_retrieve_response_code($res);
                if ($code !== 200) { TradeGear_Diagnostics::record('translation_poll', TradeGear_Diagnostics::outcome($code), $code); break; }
                $data = json_decode(wp_remote_retrieve_body($res), true);
                if (!is_array($data) || !isset($data['items']) || !is_array($data['items'])) { TradeGear_Diagnostics::record('translation_poll', 'invalid', 200); break; }
                $result = TradeGear_Store::apply_page($lang, $data);
                $applied += $result['written'];
                if (!$result['ok']) { TradeGear_Diagnostics::record('translation_poll', 'storage', 200); break; }
                TradeGear_Diagnostics::record('translation_poll', 'ok', 200);
                $next = $result['since'];
                if ($data['items'] && $next <= $since && empty($data['generation'])) { break; }
                $since = $next;
                $more = !empty($data['more']);
                if (!$data['items']) { break; }
            }
        }
        return $applied;
    }

    /** Pull membership/reset watermarks before polling, even when serving is off. */
    public static function sync_configuration(array $config): bool
    {
        $engine = rtrim((string)($config['engine_url'] ?? ''), '/');
        $token = (string)($config['token'] ?? '');
        if (!$engine || !$token || !function_exists('wp_remote_get')) { return false; }
        $res = wp_remote_get(add_query_arg(['site' => $config['site']], $engine . '/config'), [
            'headers' => ['Authorization' => 'Bearer ' . $token], 'timeout' => 10, 'sslverify' => true,
            'redirection' => 0, 'limit_response_size' => 100000,
        ]);
        if (is_wp_error($res)) {
            return self::configuration_result($config, 'unavailable');
        }
        $code = (int)wp_remote_retrieve_response_code($res);
        if ($code !== 200) {
            return self::configuration_result($config, self::refusal($config, $code, wp_remote_retrieve_body($res)), $code);
        }
        $data = json_decode(wp_remote_retrieve_body($res), true);
        if (!is_array($data) || ($data['site'] ?? '') !== $config['site']
            || !is_array($data['languages'] ?? null) || !is_array($data['targets'] ?? null)) {
            return self::configuration_result($config, 'invalid', $code);
        }
        // Validate the whole response before allowing any local cache resets.
        foreach ($data['targets'] as $lang) {
            if (!is_string($lang) || !TradeGear_Config::valid_language($lang)) { return self::configuration_result($config, 'invalid', $code); }
        }
        foreach ($data['languages'] as $lang => $state) {
            if (!TradeGear_Config::valid_language((string)$lang) || !is_array($state)) { return self::configuration_result($config, 'invalid', $code); }
        }
        foreach ($data['languages'] as $lang => $state) {
            // Disable serving below, but retain local translations during the
            // engine's undo window (including an unconfirmed account change).
            if (!empty($state['removed']) && array_key_exists('purge_after', $state) && $state['purge_after'] !== null) { continue; }
            if (!TradeGear_Store::reset_language($lang, (int)($state['generation'] ?? 0))) { return self::configuration_result($config, 'storage', $code); }
        }
        $option = get_option('sd_translate', []);
        if (!is_array($option)) { $option = []; }
        $catalog = [];
        foreach ((array)($data['availableLanguages'] ?? []) as $language_code => $name) {
            if (TradeGear_Config::valid_language((string)$language_code) && is_string($name)) { $catalog[$language_code] = $name; }
        }
        $option['languages'] = $config['languages'];
        $option['available_languages'] = $catalog;
        $option['native_names'] = array_merge($config['native_names'], $catalog);
        // The plan travels with the configuration, so an upgrade takes the badge off the
        // switcher on the next pull without anyone re-pairing.
        if (is_string($data['plan'] ?? null) && TradeGear_Config::valid_plan($data['plan'])) { $option['plan'] = $data['plan']; }
        if (array_key_exists('branded', $data)) { $option['branded'] = ($data['branded'] === true); }
        foreach ($data['languages'] as $lang => $state) {
            if (!empty($state['removed'])) { unset($option['languages'][$lang]); }
        }
        update_option('sd_translate', $option);
        if (!empty($data['managed'])) {
            TradeGear_Config::apply_languages((string)($data['source'] ?? 'en'), $data['targets']);
        }
        // Warm-ups TradeGear asked this website for: warmed again, and answered (TradeGear_Warm).
        if (is_array($data['warm'] ?? null)) { TradeGear_Warm::asked($data['warm']); }
        return self::configuration_result($config, 'ok', $code);
    }

    /**
     * What a refused refresh means for the owner. Only the engine's own reason codes
     * are trusted: a revocation is `credential_unknown`, which the engine sends only when
     * the accounts service has said no site holds this credential. Everything else — an
     * outage, a proxy's error page, a reason this plugin does not know — stays
     * "unavailable", because telling an owner to reconnect when nothing was revoked
     * sends them to fix the wrong thing.
     */
    private static function refusal(array $config, int $code, string $body): string
    {
        $reason = json_decode($body, true);
        $reason = is_array($reason) && is_string($reason['code'] ?? null) ? $reason['code'] : '';
        if ($code === 401 && $reason === 'credential_unknown') { return 'revoked'; }
        if ($code === 403 && $reason === 'site_paused') {
            // Only a switched-off plugin pauses a site, and this poll runs only while the
            // plugin is on, so the resume signal sent at activation was lost. Send it again.
            TradeGear_Lifecycle::resume($config);
            return 'paused';
        }
        return 'unavailable';
    }

    /** Manual installations manage membership here; paired ones use the dashboard. */
    public static function language_action(array $config, string $lang, string $operation): array
    {
        if ($lang === ($config['source_language'] ?? 'en') || !TradeGear_Config::valid_language($lang) || !in_array($operation, ['add', 'clear', 'remove'], true)) {
            return ['error' => 'Invalid language action.'];
        }
        if (!empty($config['account_managed']) && $operation !== 'clear') {
            return ['error' => 'Manage account languages in the TradeGear dashboard.'];
        }
        $res = wp_remote_post(rtrim($config['engine_url'], '/') . '/language', [
            'headers' => ['Authorization' => 'Bearer ' . $config['token'], 'Content-Type' => 'application/json'],
            'body' => wp_json_encode(['site' => $config['site'], 'lang' => $lang, 'operation' => $operation]),
            'timeout' => 20, 'sslverify' => true,
        ]);
        if (is_wp_error($res)) { return ['error' => 'The engine is unavailable; no local settings changed.']; }
        $data = json_decode(wp_remote_retrieve_body($res), true);
        if (wp_remote_retrieve_response_code($res) !== 200 || !is_array($data)) {
            return ['error' => 'The engine refused this action. Refresh the connection and try again.'];
        }
        if ($operation !== 'add' && empty($data['purgeAfter']) && !TradeGear_Store::reset_language($lang, (int)($data['generation'] ?? 0))) {
            return ['error' => 'Engine cleared. Local cleanup is pending; refresh settings to retry.'];
        }
        $option = get_option('sd_translate', []);
        if (!is_array($option)) { $option = []; }
        $option['languages'] = $config['languages'];
        if ($operation === 'remove') { unset($option['languages'][$lang]); }
        if ($operation === 'add') { $option['languages'][$lang] = ['enabled' => true, 'indexable' => false]; }
        update_option('sd_translate', $option);
        return $data;
    }

    /** Pull settings for configured sites even while local translation serving is off. */
    public static function schedule(): void
    {
        if (!function_exists('wp_next_scheduled') || !function_exists('wp_schedule_event')) { return; }
        $next = wp_next_scheduled(self::CRON_HOOK);
        // 0.13.0 renamed the five-minute interval: an event still on the old name would run
        // once and never be rescheduled, so it is replaced.
        if ($next && function_exists('wp_get_schedule') && function_exists('wp_clear_scheduled_hook')
            && wp_get_schedule(self::CRON_HOOK) !== self::CRON_RECURRENCE) {
            wp_clear_scheduled_hook(self::CRON_HOOK);
            $next = false;
        }
        if (!$next) {
            $ts = function_exists('time') ? time() : strtotime('now');
            wp_schedule_event($ts + 300, self::CRON_RECURRENCE, self::CRON_HOOK);
        }
    }
}
