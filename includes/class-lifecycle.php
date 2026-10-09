<?php
/**
 * Telling the service when this shop switches the plugin off, and when it comes back.
 *
 * WordPress fires the deactivation hook only on a real deactivation — an administrator
 * or WP-CLI turning the plugin off. Plugin UPDATES replace the files silently, with the
 * hook suppressed, so an update never lands here. That is what makes it safe to act at
 * once: this is only ever called when someone really switched the plugin off.
 *
 * The call is short and blocking (2 seconds) rather than fire-and-forget like the
 * lookup batch: a state change wants an answer, and the admin is already waiting on a
 * page reload. When the engine cannot be reached the marker below still records that
 * the shop left, and the engine's own retry queue carries the signal, so nothing is
 * lost by returning quickly.
 *
 * Deliberately its own option rather than a key inside the `sd_translate` settings
 * array: that array is rewritten by the settings screen and merged against defaults on
 * every load, and a marker that a settings save can drop is not a marker.
 */

if (!defined('ABSPATH')) { exit; }

class TradeGear_Lifecycle
{
    /** Set on deactivation, cleared on activation. Its presence IS the memory that the
     *  service was told this shop is away — which is what makes a first activation, or
     *  an update, say nothing at all. */
    const MARKER = 'sd_translate_deactivated';

    /** Never make the admin wait longer than this on a page load. */
    const TIMEOUT = 2;

    /** Injectable for tests: callable($url, $args) with wp_remote_post's shape. */
    public static $transport;

    /** The plugin was switched off. */
    public static function deactivated(): void
    {
        update_option(self::MARKER, time(), false);
        self::signal('deactivate', 'deactivated');
    }

    /** The plugin is back. Reports only a shop that was actually reported as away. */
    public static function activated(): void
    {
        if (get_option(self::MARKER, null) === null) {
            return;
        }
        delete_option(self::MARKER);
        self::signal('activate', 'activated');
    }

    /** Deleted without ever being re-activated: sharper reason, same signal. */
    public static function uninstalled(): void
    {
        update_option(self::MARKER, time(), false);
        self::signal('deactivate', 'uninstalled');
    }

    /**
     * The plugin is running but the engine still has this shop paused: the signal sent on
     * activation never landed (the engine was unreachable, and activation had already
     * cleared the marker). The configuration poll calls this when the engine answers
     * `site_paused`, so a lost resume heals on the next scheduled refresh.
     */
    public static function resume(array $config): bool
    {
        return self::signal('activate', 'activated', $config);
    }

    /** Whether this shop is currently recorded as having left. */
    public static function reported_away(): bool
    {
        return get_option(self::MARKER, null) !== null;
    }

    /**
     * One call to the engine. Swallows every failure.
     *
     * A shop switching the plugin off must not be held up by our own service being
     * unreachable, and there is nothing useful to show the admin if it is: the engine
     * records the pause locally and retries the accounts half on its next drain tick.
     *
     * @return bool whether the engine answered
     */
    private static function signal(string $action, string $reason, ?array $config = null): bool
    {
        $config = $config ?? TradeGear_Bootstrap::config();
        $engine = rtrim((string)($config['engine_url'] ?? ''), '/');
        $token = (string)($config['token'] ?? '');
        $site = (string)($config['site'] ?? '');
        if ($engine === '' || $token === '' || $site === '') {
            return false;   // nothing is connected: there is nothing to pause
        }
        if (self::$transport === null && !function_exists('wp_remote_post')) {
            return false;
        }
        $body = wp_json_encode(['site' => $site, 'reason' => $reason]);
        if (!is_string($body)) {
            return false;
        }
        $call = self::$transport ?? 'wp_remote_post';
        // engine_url already ends at the blueprint prefix (…/api/translate) — the same base
        // /config, /changes and /lookup hang off. Never append the prefix again.
        $response = $call($engine . '/' . $action, [
            'method' => 'POST',
            'timeout' => self::TIMEOUT,
            'redirection' => 0,
            'sslverify' => true,
            'limit_response_size' => 20000,
            'headers' => [
                'Content-Type' => 'application/json',
                'Authorization' => 'Bearer ' . $token,
            ],
            'body' => $body,
        ]);
        if (is_wp_error($response)) {
            return false;
        }
        $code = (int)wp_remote_retrieve_response_code($response);
        // 4xx is the engine saying "not this shop" (a legacy key, a site this
        // deployment does not know): settled, and asking again will not change it.
        // 5xx is the engine failing: the marker stays and the next activation or the
        // engine's own retry carries it.
        return $code > 0 && $code < 500;
    }
}
