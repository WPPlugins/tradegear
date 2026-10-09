<?php
/**
 * TradeGear — configuration loader.
 *
 * Layered config: built-in defaults <- wp option 'sd_translate' (admin
 * page) <- constants defined in wp-config.php or a must-use plugin
 * (TRADEGEAR_*, or the SD_TRANSLATE_* names earlier releases documented;
 * a constant wins over the saved option).
 *
 * The merge itself is a pure function so tests can exercise it without
 * WordPress.
 */

if (!defined('ABSPATH')) { exit; }
if (!defined('TRADEGEAR_LOADED')) { header('HTTP/1.1 403 Forbidden'); exit; }

class TradeGear_Config
{
    /** Hosted customers connect once; custom deployments may opt into manual fields. */
    public static function manual_connection(): bool
    {
        return defined('TRADEGEAR_MANUAL_CONNECTION') && TRADEGEAR_MANUAL_CONNECTION === true;
    }

    /** Built-in defaults. Everything is overridable. */
    /** Host of a URL, lowercased and without 'www.' — the site key an install
     *  reports when none is pinned. Matches the engine's is_domain_key/
     *  _bare_host rule so the two never disagree about identity. */
    public static function domain_key(string $home): string
    {
        $host = (string)(wp_parse_url(trim($home), PHP_URL_HOST) ?: '');
        if ($host === '') {
            $host = preg_replace('~[/?#].*$~', '', trim($home)) ?? '';
        }
        $host = strtolower(trim($host));
        return strpos($host, 'www.') === 0 ? substr($host, 4) : $host;
    }

    /** Public credit is an owner's local opt-in, independent of their plan. */
    public static function show_credit(array $config): bool
    {
        return !empty($config['show_credit']);
    }

    public static function defaults(): array
    {
        return [
            // Empty = identify this install by its own domain (resolved in
            // TradeGear_Bootstrap::config from home_url). Set a value only to pin a
            // legacy namespace; see docs/translation-layer-plan.md.
            'site'                 => '',
            'source_language'      => 'en',
            'account_managed'      => false,
            // Set by pairing and refreshed by every /config pull: the plan the account is
            // on, and its branding metadata. Public credit requires a separate local opt-in.
            'plan'                 => '',
            'branded'              => false,
            'show_credit'          => false,
            'available_languages'  => [],
            'engine_url'           => '',           // e.g. https://dash.example.com/api/translate
            'token'                => '',           // bearer token for the engine
            'mode'                 => 'off',        // off | test | live (off = kill switch)
            // Languages: code => ['enabled' =>, 'indexable' =>]. A disabled
            // language is never routed or translated; a non-indexable one is
            // served with noindex + no hreflang entry (new-language rollout).
            'languages'            => [
                'es' => ['enabled' => true,  'indexable' => false],
                'fr' => ['enabled' => false, 'indexable' => false],
                'de' => ['enabled' => false, 'indexable' => false],
                'it' => ['enabled' => false, 'indexable' => false],
            ],
            // URL prefix per language. Dev coexistence: es -> xes so Weglot
            // keeps serving the real /es/ until cutover.
            'prefix_map'           => ['es' => 'es', 'fr' => 'fr', 'de' => 'de', 'it' => 'it'],
            // Test-mode scope (unprefixed paths; exact or trailing wildcard).
            'test_paths'           => ['/'],
            'test_access'          => 'admins+link', // admins | admins+link
            'test_languages'       => ['es'],
            'test_token'           => '',           // secret for the ?tradegear_test= handshake
            // Gate-level path exclusions (live mode).
            'excluded_paths'       => ['/wp-admin', '/wp-login.php', '/wp-json', '/checkout'],
            // Link/form prefixing exclusions (substrings).
            'link_exclusions'      => ['wp-admin', 'wp-login', 'wp-json', 'wc-ajax', 'wp-content', 'feed'],
            // Extra no-translate CSS selectors (in addition to the built-ins).
            'no_translate_selectors'=> [],
            // Locale + native names for hreflang/og:locale and the switcher.
            'locale_map'           => ['en' => 'en_US', 'es' => 'es_ES', 'fr' => 'fr_FR', 'de' => 'de_DE', 'it' => 'it_IT'],
            'native_names'         => ['en' => 'English', 'es' => 'Español', 'fr' => 'Français', 'de' => 'Deutsch', 'it' => 'Italiano'],
            'lookup_batch'         => 300,          // segments per engine lookup call
        ];
    }

    /**
     * Pure merge: defaults <- $option (wp option array) <- $constants
     * (extracted from the config file, see sd_translate_config_values()).
     */
    public static function merge(array $defaults, array $option = [], array $constants = []): array
    {
        $cfg = $defaults;
        foreach (array_merge($option, $constants) as $k => $v) {
            if ($k === 'languages') {
                $langs = [];
                foreach ((array)$v as $code => $meta) {
                    if (!self::valid_language((string)$code)) { continue; }
                    if (!is_array($meta)) { $meta = ['enabled' => (bool)$meta, 'indexable' => false]; }
                    $langs[$code] = array_merge($langs[$code] ?? ['enabled' => false, 'indexable' => false], $meta);
                }
                $cfg['languages'] = $langs;
            } elseif ($k === 'prefix_map' || $k === 'test_paths' || $k === 'test_languages'
                || $k === 'excluded_paths' || $k === 'link_exclusions' || $k === 'no_translate_selectors') {
                $cfg[$k] = array_values((array)$v);
                if ($k === 'prefix_map') { $cfg[$k] = (array)$v; }
            } elseif (array_key_exists($k, $cfg) || in_array($k, ['site', 'engine_url', 'token', 'mode', 'test_access', 'test_token'], true)) {
                $cfg[$k] = $v;
            }
        }
        foreach ($cfg['languages'] as $code => $meta) {
            if (!isset($cfg['prefix_map'][$code])) { $cfg['prefix_map'][$code] = $code; }
        }
        if (!self::valid_language((string)$cfg['source_language'])) { $cfg['source_language'] = 'en'; }
        unset($cfg['languages'][$cfg['source_language']]);
        $cfg['mode'] = in_array($cfg['mode'], ['off', 'test', 'live'], true) ? $cfg['mode'] : 'off';
        $cfg['test_access'] = in_array($cfg['test_access'], ['admins', 'admins+link'], true) ? $cfg['test_access'] : 'admins';
        return $cfg;
    }

    /**
     * A configuration constant: TRADEGEAR_<suffix>, else the name an earlier release
     * documented (SD_TRANSLATE_<suffix>, or another legacy prefix). Null when neither is defined.
     */
    public static function constant_value(string $suffix, array $legacy_prefixes = ['SD_TRANSLATE_'])
    {
        foreach (array_merge(['TRADEGEAR_'], $legacy_prefixes) as $prefix) {
            if (defined($prefix . $suffix)) { return constant($prefix . $suffix); }
        }
        return null;
    }

    /**
     * Values defined as constants (wp-config.php or a must-use plugin), if present.
     * Array-shaped constants are JSON strings.
     */
    public static function config_file_values(): array
    {
        $values = [];
        $string_keys = [
            'SITE' => 'site',
            'SOURCE_LANGUAGE' => 'source_language',
            'ENGINE_URL' => 'engine_url',
            'API_TOKEN' => 'token',
            'MODE' => 'mode',
            'TEST_ACCESS' => 'test_access',
            'TEST_TOKEN' => 'test_token',
        ];
        foreach ($string_keys as $suffix => $key) {
            $value = self::constant_value($suffix);
            if ($value !== null && $value !== '') { $values[$key] = $value; }
        }
        $json_keys = [
            'LANGUAGES' => 'languages',
            'PREFIX_MAP' => 'prefix_map',
            'TEST_PATHS' => 'test_paths',
            'TEST_LANGUAGES' => 'test_languages',
            'EXCLUDED_PATHS' => 'excluded_paths',
        ];
        foreach ($json_keys as $suffix => $key) {
            $value = self::constant_value($suffix);
            if ($value !== null) {
                $decoded = json_decode((string)$value, true);
                if (is_array($decoded)) { $values[$key] = $decoded; }
            }
        }
        return $values;
    }

    /** Full load with the wp option + config file layered over defaults. */
    public static function load(): array
    {
        $option = [];
        if (function_exists('get_option')) {
            $option = get_option('sd_translate', []);
            if (!is_array($option)) { $option = []; }
        }
        return self::merge(self::defaults(), $option, self::config_file_values());
    }

    public static function valid_plan(string $plan): bool
    {
        return (bool)preg_match('/^[a-z]{1,32}$/D', $plan);
    }

    public static function valid_language(string $code): bool
    {
        return strlen($code) <= 24 && (bool)preg_match('/^[a-z]{2,3}(?:-[a-z0-9]{2,8}){0,2}$/D', $code);
    }

    public static function dashboard_url(): string
    {
        $configured = self::constant_value('DASHBOARD_URL');
        if ($configured !== null) { return (string)$configured; }
        $engine = self::load()['engine_url'];
        $origin = TradeGear_Assistant::origin((string)$engine);
        return ($origin !== '' ? $origin : 'https://app.tradegear.org') . '/app';
    }

    /** Where the badge on a Free plan's switcher sends a visitor: the product page on the
     *  engine's own origin, so a self-hosted engine never advertises ours. */
    public static function landing_url(string $engine_url): string
    {
        $origin = TradeGear_Assistant::origin($engine_url);
        return ($origin !== '' ? $origin : 'https://app.tradegear.org') . '/translations?ref=widget';
    }

    /** The public TradeGear documents, on whichever origin this site is configured for.
     *  A fixed allowlist — a caller names a document, never a path — so nothing that
     *  reaches this can send an administrator anywhere else. An unknown name returns ''
     *  rather than a link to somewhere plausible. The paths match src/legal.py, which
     *  serves them. */
    /** Where an owner writes to TradeGear (the readme and the settings page say it). */
    const CONTACT_EMAIL = 'info.tradegear@gmail.com';

    public static function document_url(string $document): string
    {
        $paths = [
            'privacy' => '/translations/privacy',
            'terms' => '/translations/terms',
            'service' => '/translations',
        ];
        if (!isset($paths[$document])) { return ''; }
        $origin = TradeGear_Assistant::origin(self::dashboard_url());
        return ($origin !== '' ? $origin : 'https://app.tradegear.org') . $paths[$document];
    }

    /** Apply account membership, retaining local SEO choices. Missing languages
     * are removed, never merged back from built-in defaults. */
    public static function apply_languages(string $source, array $targets, bool $managed = true): void
    {
        $cfg = get_option('sd_translate', []);
        if (!is_array($cfg)) { $cfg = []; }
        $old = self::load()['languages'];
        $next = [];
        foreach ($targets as $code) {
            if (!is_string($code) || !self::valid_language($code) || $code === $source) { continue; }
            $next[$code] = ['enabled' => true, 'indexable' => !empty($old[$code]['indexable'])];
        }
        $cfg['languages'] = $next;
        if (self::valid_language($source)) { $cfg['source_language'] = $source; }
        $cfg['account_managed'] = $managed;
        $cfg['test_languages'] = array_keys($next);
        update_option('sd_translate', $cfg);
    }

    /** Enabled language codes in canonical order. */
    public static function enabled_languages(array $cfg): array
    {
        $out = [];
        foreach ($cfg['languages'] as $code => $meta) {
            if (!empty($meta['enabled'])) { $out[] = $code; }
        }
        return $out;
    }
}
