<?php
/**
 * TradeGear — test mode + the single gate every other class asks.
 *
 * TradeGear_Gate::decide() is a pure function (table-tested) deciding whether THIS
 * request is translated. The gate covers everything the plugin does — not
 * just the swap: no link prefixing, no hreflang, no sitemap mirror, no AJAX
 * fragment translation, no tradegear_lang cookie unless the result is 'translate'.
 * The router rewrite has its own rule, TradeGear_Gate::routes(): only for a visitor
 * the plugin serves that language to.
 *
 * Gate table (plan §Test mode):
 *   mode  | path allowlisted | visitor authorised | result
 *   off   |        —          |         —           | passthrough
 *   test  |        no          |         —           | passthrough
 *   test  |       yes          |        no           | passthrough
 *   test  |       yes          |        yes           | translate
 *   live  | (minus excluded)   |         —           | translate
 *   live  | unprefixed (EN)    |         —           | switcher (EN pages keep the
 *   live  | unprefixed + excl. |         —           | passthrough  switcher + hreflang
 *                                                     so visitors can switch from
 *                                                     EN — Weglot parity; no content
 *                                                     translation, AJAX excluded)
 */

if (!defined('ABSPATH')) { exit; }
if (!defined('TRADEGEAR_LOADED')) { header('HTTP/1.1 403 Forbidden'); exit; }

class TradeGear_Gate
{
    const TRANSLATE   = 'translate';
    const SWITCHER    = 'switcher';    // EN page in live mode: no translation, switcher + hreflang only
    const PASSTHROUGH = 'passthrough';

    /**
     * @param string $mode        off | test | live
     * @param string $lang       language code being requested ('' when unknown)
     * @param string $path        UNPREFIXED request path ('/p/ovomaltine/…/'), or the
     *                            Referer path for AJAX fragment requests.
     * @param bool   $visitor_auth whether the visitor is authorised (admin, or holds
     *                            a valid tradegear_test cookie / token) — only meaningful in test mode.
     * @param bool   $is_ajax     fragment/API request (language context came from Referer/cookie)
     * @param array  $config      full config array
     */
    public static function decide(string $mode, string $lang, string $path, bool $visitor_auth, bool $is_ajax, array $config): string
    {
        if ($mode !== 'test' && $mode !== 'live') {
            return self::PASSTHROUGH;                       // off / unknown — kill switch
        }
        $path = '/' . ltrim((string)$path, '/');

        // Live mode, source-language (unprefixed) page: switcher + hreflang
        // only, so EN visitors can reach the translated pages (Weglot shows
        // its switcher on every page). AJAX fragments never carry one.
        if ($mode === 'live' && $lang === '') {
            if ($is_ajax) { return self::PASSTHROUGH; }
            if (self::excluded($path, $config)) { return self::PASSTHROUGH; }
            return self::SWITCHER;
        }

        // Language must be enabled (and, in test mode, in the test subset).
        $enabled = TradeGear_Config::enabled_languages($config);
        if ($lang === '' || !in_array($lang, $enabled, true)) {
            return self::PASSTHROUGH;
        }
        if ($mode === 'test' && !in_array($lang, (array)($config['test_languages'] ?? []), true)) {
            return self::PASSTHROUGH;
        }

        if ($mode === 'live') {
            if (self::excluded($path, $config)) {
                return self::PASSTHROUGH;
            }
            return self::TRANSLATE;
        }

        // mode === 'test': allowlisted path AND authorised visitor.
        if (!self::path_allowlisted($path, $config)) {
            return self::PASSTHROUGH;
        }
        if ($visitor_auth) {
            return self::TRANSLATE;
        }
        return self::PASSTHROUGH;
    }

    /**
     * Whether an address under a language prefix is the plugin's to route (strip the
     * prefix, so WordPress serves the page behind it). Only for a visitor the plugin
     * serves that language to: anyone in live mode, an authorised visitor in test mode.
     * Otherwise the address is left as it came and WordPress, or whatever else serves that
     * prefix (Weglot before a cutover), answers it as if the plugin were not there: a fresh
     * install in mode off answered every /es/… address with the English page.
     *
     * Live mode routes its excluded paths too: links on translated pages keep the prefix
     * (/es/checkout/), and the page behind it is served untranslated.
     */
    public static function routes(string $mode, string $lang, bool $visitor_auth, array $config): bool
    {
        if ($lang === '' || !in_array($lang, TradeGear_Config::enabled_languages($config), true)) { return false; }
        if ($mode === 'live') { return true; }
        return $mode === 'test' && $visitor_auth && in_array($lang, (array)($config['test_languages'] ?? []), true);
    }

    /** Path matches a live-mode exclusion (exact or self-or-child prefix). */
    private static function excluded(string $path, array $config): bool
    {
        foreach ((array)($config['excluded_paths'] ?? []) as $excl) {
            $excl = '/' . trim((string)$excl, '/');
            if ($excl !== '/' && ($path === $excl || strpos($path, $excl . '/') === 0)) {
                return true;
            }
        }
        return false;
    }

    /** Exact match or trailing-wildcard match against test_paths (unprefixed). */
    public static function path_allowlisted(string $path, array $config): bool
    {
        $path = '/' . ltrim($path, '/');
        foreach ((array)($config['test_paths'] ?? []) as $rule) {
            $rule = trim((string)$rule);
            if ($rule === '') { continue; }
            if (substr($rule, -2) === '/*') {
                $prefix = rtrim(substr($rule, 0, -2), '/'); // rule already carries its leading '/'
                if ($prefix === '') { return true; }          // '/*' = whole site
                if ($path === $prefix || strpos($path, $prefix . '/') === 0) { return true; }
            } elseif (rtrim($rule, '/') === rtrim($path, '/')) {
                return true; // trailing-slash-insensitive exact match
            }
        }
        return false;
    }

    /** Test-mode responses are never cacheable and never indexable. */
    public static function test_headers(): array
    {
        return [
            'Cache-Control' => 'no-store, private',
            'X-Robots-Tag'  => 'noindex',
        ];
    }
}

class TradeGear_Testmode
{
    const COOKIE   = 'tradegear_test';
    const EXPIRY_S = 7 * 86400;

    public static function token_ok(string $token, array $config): bool
    {
        $expected = (string)($config['test_token'] ?? '');
        return $expected !== '' && $token !== '' && hash_equals($expected, $token);
    }

    public static function cookie_ok($cookie_value, array $config): bool
    {
        return self::token_ok((string)$cookie_value, $config);
    }

    public static function make_token(): string
    {
        try {
            return bin2hex(random_bytes(16));
        } catch (Exception $e) {
            return bin2hex(uniqid('', true) . microtime());
        }
    }

    /**
     * Pure description of the ?tradegear_test=<token> handshake. Returns null when the
     * token is wrong (no cookie, no redirect), otherwise the cookie + redirect
     * the glue applies. The redirect strips ?tradegear_test so the URL is clean.
     */
    public static function handle_test_request(string $token, string $current_url, array $config): ?array
    {
        if (!self::token_ok($token, $config)) {
            return null;
        }
        $clean = self::strip_query_param($current_url, 'tradegear_test');
        return [
            'redirect' => $clean,
            'cookie'   => [
                'name'     => self::COOKIE,
                'value'     => (string)$config['test_token'],
                'expires'   => time() + self::EXPIRY_S,
                'path'      => '/',
                'httponly'  => true,
                'samesite'  => 'Lax',
            ],
        ];
    }

    /** Remove one query parameter from a URL (pure). */
    public static function strip_query_param(string $url, string $param): string
    {
        $parts = wp_parse_url($url);
        if (empty($parts['query'])) { return $url; }
        parse_str($parts['query'], $query);
        unset($query[$param]);
        // Keep the port: dropping it sent a test-link visitor on :8443 to another site.
        $rebuild = $parts['scheme'] . '://' . ($parts['host'] ?? '')
            . (isset($parts['port']) ? ':' . (int)$parts['port'] : '')
            . ($parts['path'] ?? '');
        if ($query) { $rebuild .= '?' . http_build_query($query); }
        return $rebuild;
    }

    /**
     * Is THIS visitor authorised to see test output?
     * admins always; the test link's cookie when test_access allows it.
     */
    public static function visitor_authorised(array $config): bool
    {
        if (function_exists('current_user_can') && current_user_can('manage_options')) {
            return true;
        }
        if (($config['test_access'] ?? '') === 'admins') {
            return false; // cookie alone is not enough in admins-only mode
        }
        if (empty($_COOKIE[self::COOKIE])) { return false; }
        return self::cookie_ok(sanitize_text_field(wp_unslash($_COOKIE[self::COOKIE])), $config);
    }
}