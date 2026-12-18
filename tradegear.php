<?php
/**
 * Plugin Name: TradeGear – AI Translation & Multilingual Customer Assistant
 * Description: AI translation for your WordPress or WooCommerce site, and an assistant that answers customers in their own language. Connect with a code from your TradeGear dashboard.
 * Version:     1.2.6
 * Author:      TradeGear
 * Plugin URI:  https://app.tradegear.org/translations
 * Requires at least: 6.9
 * Requires PHP: 7.4
 * License: GPL-2.0-or-later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: tradegear
 *
 * Credentials live in the WordPress admin (Settings -> TradeGear) like any
 * hosted translation plugin. A deployment that manages its configuration in
 * code defines TRADEGEAR_* constants in wp-config.php or a must-use plugin
 * (see includes/class-config.php); the SD_TRANSLATE_* names earlier releases
 * documented still work.
 */

if (!defined('ABSPATH')) { exit; }
// Do not bootstrap twice if another package already loaded this code: this release, or an
// earlier one (before 0.13.0) that WordPress loaded first under its old directory name.
if (defined('TRADEGEAR_LOADED') || defined('SD_TRANSLATE_LOADED')) { return; }

define('TRADEGEAR_LOADED', true);
define('TRADEGEAR_FILE', __FILE__);
define('TRADEGEAR_VERSION', '1.2.6');

require_once __DIR__ . '/includes/class-config.php';
require_once __DIR__ . '/includes/class-diagnostics.php';
require_once __DIR__ . '/includes/class-testmode.php';
require_once __DIR__ . '/includes/class-extractor.php';
require_once __DIR__ . '/includes/class-buffer.php';
require_once __DIR__ . '/includes/class-rewriter.php';
require_once __DIR__ . '/includes/class-sitemap.php';
require_once __DIR__ . '/includes/class-router.php';
require_once __DIR__ . '/includes/class-store.php';
require_once __DIR__ . '/includes/class-ajax.php';
require_once __DIR__ . '/includes/class-client.php';
require_once __DIR__ . '/includes/class-admin.php';
require_once __DIR__ . '/includes/class-connect.php';
require_once __DIR__ . '/includes/class-lifecycle.php';
require_once __DIR__ . '/includes/class-seo-check.php';
require_once __DIR__ . '/includes/class-assistant.php';
require_once __DIR__ . '/includes/class-orders.php';
require_once __DIR__ . '/includes/class-assistant-sync.php';
require_once __DIR__ . '/includes/class-warm.php';


class TradeGear_Bootstrap
{
    /** @var array|null router match for this request (null = no language prefix) */
    private static $matched;
    /** @var array|null gate decision context when translating */
    private static $gate_ctx;
    /** @var bool whether this request is a fragment/API AJAX call */
    private static $is_ajax = false;
    /** @var bool a WooCommerce notice block is about to pass through wp_kses() */
    private static $notice_due = false;

    public static function boot(): void
    {
        $config = self::config();

        // Admin page is always available (turn the layer on from the UI).
        if (is_admin()) { TradeGear_Admin::register(); }

        if (defined('DOING_CRON') && DOING_CRON) {
            return; // cron tick: only the CRON_HOOK action (registered below) runs
        }

        // WooCommerce's own endpoint (/?wc-ajax=get_refreshed_fragments, the mini-cart
        // refresh) only defines DOING_AJAX on 'init', after this runs, so it is recognised
        // by its query argument. Missing it served every translated page's cart refresh
        // in English.
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Only detects the request type; nothing is read from the value.
        self::$is_ajax = (defined('DOING_AJAX') && DOING_AJAX) || isset($_GET['wc-ajax']);

        $uri = esc_url_raw(wp_unslash($_SERVER['REQUEST_URI'] ?? '/'));
        $path = (string)(wp_parse_url($uri, PHP_URL_PATH) ?: '/');

        // ?tradegear_test=<token> handshake: cookie + clean redirect (test mode only).
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Public test-link authentication uses its own secret token, validated with hash_equals before setting the cookie.
        if ($config['mode'] === 'test' && isset($_GET['tradegear_test'])) {
            $url = rtrim($config['home'], '/') . $uri;
            // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Public test-link authentication uses its own secret token, validated with hash_equals before setting the cookie.
            $res = TradeGear_Testmode::handle_test_request(sanitize_text_field(wp_unslash($_GET['tradegear_test'])), $url, $config);
            if ($res !== null) {
                self::set_cookie($res['cookie']);
                wp_safe_redirect($res['redirect']);
                exit;
            }
        }

        // Router: strip /{prefix}/ from REQUEST_URI before anything looks at it, for a
        // visitor this plugin serves the language to. Anyone else's /es/… address reaches
        // WordPress as it came (see TradeGear_Gate::routes).
        $visitor_auth = TradeGear_Testmode::visitor_authorised($config);
        self::$matched = TradeGear_Router::match($path, $config);
        if (self::$matched !== null
            && !TradeGear_Gate::routes((string)$config['mode'], (string)self::$matched['lang'], $visitor_auth, $config)) {
            self::$matched = null;
        }
        $lang = self::$matched['lang'] ?? '';
        $unprefixed_path = self::$matched['path'] ?? $path;
        if (self::$matched !== null) {
            $q = (string)(wp_parse_url($uri, PHP_URL_QUERY) ?: '');
            $_SERVER['REQUEST_URI'] = $unprefixed_path . ($q !== '' ? '?' . $q : '');
        }

        // A fragment request goes to the unprefixed endpoint whatever page fired it: the
        // page that fired it (its Referer) gives the language and the path the gate judges.
        $gate_path = $unprefixed_path;
        if (self::$is_ajax && self::$matched === null) {
            [$lang, $gate_path] = TradeGear_Router::ajax_language(
                (string)wp_get_raw_referer(), sanitize_text_field(wp_unslash($_COOKIE['tradegear_lang'] ?? '')),
                $unprefixed_path, $config
            );
        }

        // Gate: the single decision covering everything below.
        $gate = TradeGear_Gate::decide(
            (string)$config['mode'], $lang, $gate_path,
            $visitor_auth, self::$is_ajax, $config
        );
        if ($gate === TradeGear_Gate::SWITCHER) {
            // EN page in live mode: buffer for switcher + hreflang only.
            // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Presentation-only flag; does not write settings or grant authorization.
            if (!empty($_GET['tradegear_notrans'])) { return; } // escape hatch
            self::$gate_ctx = ['lang' => $config['source_language'], 'config' => $config];
            self::filter_template_output('finish_switcher');
            return;
        }
        // Private cart/checkout bodies bypass translation, but Woo redirects must
        // keep the routed language (including checkout -> empty cart redirects).
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Presentation-only escape hatch.
        if (!empty($_GET['tradegear_notrans'])) { return; }
        if (self::$matched !== null) {
            add_filter('wp_redirect', [self::class, 'filter_wp_redirect'], 10, 2);
            $cookie = TradeGear_Router::lang_cookie($lang, sanitize_text_field(wp_unslash($_COOKIE['tradegear_lang'] ?? '')));
            if ($cookie !== null) { self::set_cookie($cookie); }
            // WooCommerce keeps the last cart fragments in the visitor's session storage and
            // replays them on the next page without asking; one key per language stops an
            // English mini-cart being replayed onto a Spanish page, and the reverse.
            $per_language = function ($key) use ($lang) { return (string)$key . '_' . $lang; };
            add_filter('woocommerce_cart_fragment_name', $per_language);
            add_filter('woocommerce_cart_hash_key', $per_language);
        }

        if ($gate !== TradeGear_Gate::TRANSLATE) { return; }

        if (self::$is_ajax) {
            // WooCommerce hands its AJAX HTML over as values: the cart fragments through its
            // fragment filters (last, so every other plugin's fragments are in), and the
            // notices as they are printed (see expect_notices).
            add_filter('woocommerce_add_to_cart_fragments', [self::class, 'translate_fragments'], PHP_INT_MAX);
            add_filter('woocommerce_update_order_review_fragments', [self::class, 'translate_fragments'], PHP_INT_MAX);
            add_filter('woocommerce_kses_notice_allowed_tags', [self::class, 'expect_notices'], PHP_INT_MAX);
            add_filter('pre_kses', [self::class, 'translate_notices'], 10, 1);
        } else {
            // The page: WordPress's own template output buffer (6.9+) hands over the
            // finished document. Its sitemaps render without a template and hand over
            // each entry instead.
            self::filter_template_output('finish_page');
            foreach (TradeGear_Sitemap::ENTRY_FILTERS as $hook) {
                add_filter($hook, [self::class, 'prefix_sitemap_entry']);
            }
            // Yoast SEO's and Rank Math's own sitemaps (they switch WordPress's off).
            add_filter(TradeGear_Sitemap::YOAST_INDEX_FILTER, [self::class, 'prefix_sitemap_entries']);
            foreach (TradeGear_Sitemap::PLUGIN_URL_FILTERS as $hook) {
                add_filter($hook, [self::class, 'prefix_sitemap_url_tag']);
            }
            foreach (TradeGear_Sitemap::PLUGIN_CACHE_FILTERS as $hook) {
                add_filter($hook, '__return_false', PHP_INT_MAX);
            }
            // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Only the names of the SEO plugins' sitemap query arguments are read, to recognise a sitemap request.
            if (TradeGear_Sitemap::is_sitemap_request($unprefixed_path, array_keys($_GET))) {
                add_filter(TradeGear_Sitemap::RANK_MATH_BASE_FILTER, [self::class, 'prefix_sitemap_base']);
            }
        }

        self::$gate_ctx = [
            'lang' => $lang,
            'config' => $config,
            // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only debugging is additionally restricted by the test-mode authorization gate.
            'debug' => isset($_GET['tradegear_debug']) && $visitor_auth,
        ];

        if ($config['mode'] === 'test') {
            // Never let any page cache serve a test response.
            if (function_exists('batcache_cancel')) { batcache_cancel(); }
            add_action('send_headers', [self::class, 'send_test_headers']);
        }
    }

    /**
     * $callback filters the finished HTML document through WordPress's template output
     * buffer. WordPress starts that buffer just before it includes the template; a theme
     * that prints the whole page inside the template_include filter instead (Woodmart's
     * layout builder does, for its product pages) leaves nothing to include, and the
     * buffer never starts. So the same buffer is started as the template is chosen, once.
     */
    private static function filter_template_output(string $callback): void
    {
        add_filter('wp_template_enhancement_output_buffer', [self::class, $callback]);
        add_filter('template_include', [self::class, 'start_template_buffer'], PHP_INT_MIN);
    }

    /**
     * template_include, first: WordPress's own buffer start (its callback, its flush at
     * shutdown), moved ahead of the theme. Taking WordPress's later start away keeps it to
     * one buffer; a site that removed that start (it streams its pages) gets none.
     */
    public static function start_template_buffer($template)
    {
        if (function_exists('wp_start_template_enhancement_output_buffer')
            && remove_action('wp_before_include_template', 'wp_start_template_enhancement_output_buffer', 1000)) {
            // Elementor disables native enhancements on every frontend page. TradeGear
            // needs that native buffer on its eligible pages, even when Elementor is
            // building the template. Suspend only Elementor's known blanket opt-out
            // during startup; other site/plugin opt-outs still decide normally.
            $elementor_opt_out = defined('ELEMENTOR_VERSION')
                && remove_filter('wp_should_output_buffer_template_for_enhancement', '__return_false', 1);
            try {
                wp_start_template_enhancement_output_buffer();
            } finally {
                if ($elementor_opt_out) {
                    add_filter('wp_should_output_buffer_template_for_enhancement', '__return_false', 1);
                }
            }
        }
        return $template;
    }

    public static function config(): array
    {
        $config = TradeGear_Config::load();
        if (function_exists('home_url')) {
            $config['home'] = rtrim((string)home_url('/'), '/');
        } else {
            $config['home'] = 'https://localhost';
        }
        // An empty site key means "identify me by my own domain". That is the
        // default, because a hand-typed key drifts: this install shipped with
        // 'swiss-dreams' and filed 485 of its own segments under another
        // business's namespace. The domain cannot drift — it is who is calling.
        if (trim((string)($config['site'] ?? '')) === '') {
            $config['site'] = TradeGear_Config::domain_key($config['home']);
        }
        return $config;
    }

    public static function current_language(): string
    {
        return (string)(self::$matched['lang'] ?? self::config()['source_language']);
    }

    public static function current_prefix(): string
    {
        return (string)(self::$matched['prefix'] ?? '');
    }

    /**
     * Template output filter for source-language pages in live mode: no content
     * translation — just the floating switcher + the hreflang cluster, so
     * EN visitors can reach the translated pages (Weglot parity).
     */
    public static function finish_switcher(string $html): string
    {
        $ctx = self::$gate_ctx ?? [];
        if ($ctx === []) { return $html; }
        // Only full HTML documents carry the switcher + hreflang cluster.
        // Plain-text (robots.txt) and XML (feeds, sitemaps) documents must
        // pass through byte-identical — search engines and feed readers
        // parse those strictly, and an injected meta/link breaks them.
        if (!TradeGear_Rewriter::is_html_document($html)) { return $html; }
        $config = (array)$ctx['config'];
        // Switcher offers every ENABLED language (indexability is a
        // hreflang/search-engine rule, not a visitor rule — that filtering
        // lives inside rewrite_hreflang).
        $languages = [];
        foreach ((array)($config['languages'] ?? []) as $code => $meta) {
            if (!empty($meta['enabled'])) { $languages[$code] = $meta; }
        }
        $rctx = [
            'lang'       => $config['source_language'],
            'mode'       => 'live',
            'url'        => self::current_url($config),
            'home'       => (string)$config['home'],
            'prefix_map' => (array)($config['prefix_map'] ?? []),
            'languages'  => $languages,
            'source_language' => $config['source_language'],
            'native_names' => (array)($config['native_names'] ?? []),
            'branded'    => TradeGear_Config::show_credit($config),
            'brand_url'  => TradeGear_Config::landing_url((string)($config['engine_url'] ?? '')),
        ];
        $out = TradeGear_Rewriter::rewrite_hreflang($html, $rctx);
        $out = TradeGear_Rewriter::inject_switcher($out, $rctx);
        self::send_headers(['X-SD-Translate' => 'switcher']);
        return $out;
    }

    /** Template output filter for translated HTML pages. */
    public static function finish_page(string $html): string
    {
        $ctx = self::$gate_ctx ?? [];
        if ($ctx === []) { return $html; }
        $config = (array)$ctx['config'];
        $lang = (string)$ctx['lang'];

        // WordPress only hands over HTML; anything else (a theme template printing
        // XML, say) passes through byte-identical.
        if (!TradeGear_Rewriter::is_html_document($html)) { return $html; }

        $url = self::current_url($config);
        // Extract once: the caller needs the hashes before the store lookup,
        // the buffer re-uses the segments (never extracts twice).
        $segments = TradeGear_Extractor::extract($html, $config);
        $hashes = [];
        foreach ($segments as $seg) { $hashes[] = $seg['h']; }
        $translations = TradeGear_Store::load($lang, $hashes);

        $lang_meta = (array)($config['languages'][$lang] ?? []);
        $out = TradeGear_Buffer::process($html, [
            'lang'       => $lang,
            'source_language' => $config['source_language'],
            'segments'   => $segments,
            'mode'       => (string)$config['mode'],
            'url'        => $url,
            'home'       => (string)$config['home'],
            'prefix'     => (string)(self::$matched['prefix'] ?? ''),
            'prefix_map' => (array)($config['prefix_map'] ?? []),
            'url_unprefixed' => (string)(self::$matched['path'] ?? ''),
            'indexable'  => !empty($lang_meta['indexable']),
            'locale'     => (string)($config['locale_map'][$lang] ?? ''),
            'native_names' => (array)($config['native_names'] ?? []),
            'languages'  => (array)($config['languages'] ?? []),
            'branded'    => TradeGear_Config::show_credit($config),
            'brand_url'  => TradeGear_Config::landing_url((string)($config['engine_url'] ?? '')),
            'debug'      => !empty($ctx['debug']),
            'translations' => $translations,
            'config'     => $config,
        ]);
        if (!empty($out['misses'])) {
            // Part of this page is still English. A page cache keeping it would serve that
            // for hours after the translations arrive; the headers say so to proxies and
            // CDNs, and these tell the WordPress page caches that read them.
            // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- DONOTCACHEPAGE is the page-cache plugins' convention (WP Super Cache, W3 Total Cache, batcache), read by them; not a constant of ours.
            if (!defined('DONOTCACHEPAGE')) { define('DONOTCACHEPAGE', true); }
            if (function_exists('batcache_cancel')) { batcache_cancel(); }
            if (!empty($config['engine_url']) && !empty($config['token'])) {
                TradeGear_Client::fire_lookup($lang, $url, $out['misses'], $config);
            }
        }
        if (($config['mode'] ?? '') === 'live' && !empty($out['stats']['translated'])
            && (!http_response_code() || http_response_code() === 200)) {
            TradeGear_Diagnostics::record('translation_rendered', 'ok', 200);
        }
        self::send_headers($out['headers']);
        return $out['html'];
    }

    /** A core sitemap entry, its loc under this language's prefix. */
    public static function prefix_sitemap_entry($entry)
    {
        $config = (array)((self::$gate_ctx ?? [])['config'] ?? []);
        $prefix = (string)(self::$matched['prefix'] ?? '');
        if ($config === [] || $prefix === '') { return $entry; }
        return TradeGear_Sitemap::prefix_entry($entry, (string)$config['home'], $prefix);
    }

    /** Yoast SEO's sitemap index links, each loc under this language's prefix. */
    public static function prefix_sitemap_entries($entries)
    {
        $config = (array)((self::$gate_ctx ?? [])['config'] ?? []);
        $prefix = (string)(self::$matched['prefix'] ?? '');
        if ($config === [] || $prefix === '') { return $entries; }
        return TradeGear_Sitemap::prefix_entries($entries, (string)$config['home'], $prefix);
    }

    /** One rendered <url> of Yoast SEO's or Rank Math's sitemaps, its loc under this language's prefix. */
    public static function prefix_sitemap_url_tag($xml)
    {
        $config = (array)((self::$gate_ctx ?? [])['config'] ?? []);
        $prefix = (string)(self::$matched['prefix'] ?? '');
        if ($config === [] || $prefix === '') { return $xml; }
        return TradeGear_Sitemap::prefix_url_tag($xml, (string)$config['home'], $prefix);
    }

    /** Rank Math's sitemap base address, under this language's prefix. */
    public static function prefix_sitemap_base($base)
    {
        return TradeGear_Sitemap::prefix_base($base, (string)(self::$matched['prefix'] ?? ''));
    }

    /** WooCommerce cart fragments (selector => HTML), translated. */
    public static function translate_fragments($fragments)
    {
        if (!is_array($fragments)) { return $fragments; }
        return array_replace($fragments, self::translate_ajax(TradeGear_Ajax::pieces($fragments)));
    }

    /**
     * wc_kses_notice() asks for its allowed tags, then runs wp_kses() over the notice: once
     * per message, then once over the whole printed block. Only the next wp_kses() call is
     * a notice.
     */
    public static function expect_notices($tags)
    {
        self::$notice_due = true;
        return $tags;
    }

    /**
     * pre_kses: the printed notice block (the one carrying WooCommerce's notice classes) is
     * translated as a page would translate it, before kses sanitises the result. Single
     * messages pass through, so nothing is translated twice; every other wp_kses() call is
     * untouched.
     */
    public static function translate_notices($content)
    {
        if (!self::$notice_due) { return $content; }
        self::$notice_due = false;
        if (!is_string($content) || !preg_match('/class="[^"]*\bwoocommerce-(?:error|message|info)\b/', $content)) {
            return $content;
        }
        return self::translate_ajax(['notices' => $content])['notices'] ?? $content;
    }

    /**
     * AJAX HTML pieces (key => HTML), translated from the store; what is missing is asked
     * for, as a page does, against the page that fired the request.
     */
    private static function translate_ajax(array $pieces): array
    {
        $ctx = self::$gate_ctx ?? [];
        if ($ctx === [] || $pieces === []) { return $pieces; }
        $config = (array)$ctx['config'];
        $lang = (string)$ctx['lang'];   // the prefix, or the page that fired the request (boot)
        if ($lang === '') { return $pieces; }
        $segments = TradeGear_Ajax::segments($pieces, $config);
        if (!$segments) { return $pieces; }
        $hashes = [];
        foreach ($segments as $seg) { $hashes[] = $seg['h']; }
        $translations = TradeGear_Store::load($lang, $hashes);
        $misses = TradeGear_Ajax::misses($segments, $translations);
        if ($misses && !empty($config['engine_url']) && !empty($config['token'])) {
            $page = (string)wp_get_raw_referer();
            $same_site = TradeGear_Rewriter::authority(wp_parse_url($page)) === TradeGear_Rewriter::authority(wp_parse_url((string)$config['home']));
            TradeGear_Client::fire_lookup($lang, $same_site ? $page : self::current_url($config), $misses, $config);
        }
        return TradeGear_Ajax::translate_pieces($pieces, [
            'lang' => $lang, 'translations' => $translations, 'config' => $config,
        ]);
    }

    public static function filter_wp_redirect(string $location, int $status): string
    {
        // Re-add the language prefix to same-host redirects (wp_redirect filter).
        if (self::$matched === null) { return $location; }
        $config = self::config();
        return TradeGear_Router::prefix_redirect($location, self::$matched, $config);
    }

    private static function current_url(array $config): string
    {
        $home = rtrim((string)$config['home'], '/');
        // Note: the unprefixed REQUEST_URI may already carry the query.
        $uri = esc_url_raw(wp_unslash($_SERVER['REQUEST_URI'] ?? '/'));
        $uri_path = (string)(wp_parse_url($uri, PHP_URL_PATH) ?: '/');
        $uri_q = (string)(wp_parse_url($uri, PHP_URL_QUERY) ?: '');
        if (self::$matched !== null) {
            return $home . '/' . self::$matched['prefix'] . ($uri_path === '/' ? '/' : $uri_path)
                . ($uri_q !== '' ? '?' . $uri_q : '');
        }
        return $home . $uri_path . ($uri_q !== '' ? '?' . $uri_q : '');
    }

    /** Test-mode responses are never cached or indexed (send_headers action). */
    public static function send_test_headers(): void
    {
        self::send_headers(TradeGear_Gate::test_headers());
    }

    private static function send_headers(array $headers): void
    {
        if (!function_exists('header')) { return; }
        if (!empty($headers['Cache-Control'])) { header('Cache-Control: ' . $headers['Cache-Control']); }
        if (!empty($headers['X-LiteSpeed-Cache-Control'])) { header('X-LiteSpeed-Cache-Control: ' . $headers['X-LiteSpeed-Cache-Control']); }
        if (!empty($headers['X-Robots-Tag'])) { header('X-Robots-Tag: ' . $headers['X-Robots-Tag']); }
        if (!empty($headers['X-SD-Translate'])) { header('X-SD-Translate: ' . $headers['X-SD-Translate']); }
        if (!empty($headers['Server-Timing'])) { header('Server-Timing: ' . $headers['Server-Timing']); }
    }

    /**
     * The language switcher's style and script, registered the WordPress way on every
     * public page in live or test mode; the switcher markup itself is added to the page by
     * TradeGear_Rewriter::inject_switcher, and both files are inert without it.
     */
    public static function enqueue_switcher(): void
    {
        $config = self::config();
        if (($config['mode'] ?? 'off') === 'off' || is_admin() || is_feed()) { return; }
        if (!TradeGear_Config::enabled_languages($config)) { return; }
        $base = plugins_url('assets/', TRADEGEAR_FILE);
        wp_enqueue_style('tradegear-switcher', $base . 'switcher.css', [], TRADEGEAR_VERSION);
        // Deferred: the markup it drives is injected after every footer script (see above).
        wp_enqueue_script('tradegear-switcher', $base . 'switcher.js', [], TRADEGEAR_VERSION, ['strategy' => 'defer', 'in_footer' => true]);
        // The debug overlay's outlines (test mode + ?tradegear_debug=1, see boot).
        if (!empty((self::$gate_ctx ?? [])['debug'])) {
            wp_enqueue_style('tradegear-debug', $base . 'debug.css', [], TRADEGEAR_VERSION);
        }
    }

    private static function set_cookie(array $spec): void
    {
        if (!function_exists('setcookie')) { return; }
        setcookie($spec['name'], $spec['value'], [
            'expires'  => $spec['expires'],
            'path'     => $spec['path'],
            'secure'   => $spec['secure'] ?? (function_exists('is_ssl') && is_ssl()),
            'httponly' => $spec['httponly'] ?? false,
            'samesite' => $spec['samesite'] ?? 'Lax',
        ]);
    }
}

// Boot on 'plugins_loaded', NOT at include time: pluggable functions
// (wp_get_current_user, wp_safe_redirect — used by the gate and the test
// handshake) only exist once pluggable.php loads, which happens between the
// plugin includes and this hook. The hook still fires before the theme,
// WP's routing and any output, so the router rewrite stays ahead of
// everything that matters (Weglot itself boots here too).
if (!defined('TRADEGEAR_TEST')) {
    TradeGear_Assistant::register();
    TradeGear_Orders::register();
    TradeGear_Assistant_Sync::register();
    TradeGear_Connect::register();
    TradeGear_Diagnostics::register();
    TradeGear_Warm::register();
    // 'tradegear_five_minutes' is not a stock WP interval — without this filter
    // wp_schedule_event() silently refuses to schedule the poll.
    add_filter('cron_schedules', function ($schedules) {
        if (!is_array($schedules)) { $schedules = []; }
        $schedules['tradegear_five_minutes'] = ['interval' => 300, 'display' => 'Every 5 Minutes'];
        return $schedules;
    });
    add_action('plugins_loaded', [TradeGear_Bootstrap::class, 'boot']);
    // WooCommerce order storage (HPOS): orders are read and changed only through WooCommerce's
    // own API (wc_get_order, WC_Order_Query, WC_Order), so either storage works. Declaring it
    // stops WooCommerce flagging the plugin as incompatible.
    add_action('before_woocommerce_init', function () {
        if (class_exists('\Automattic\WooCommerce\Utilities\FeaturesUtil')) {
            \Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility('custom_order_tables', __FILE__, true);
        }
    });
    add_action('wp_enqueue_scripts', [TradeGear_Bootstrap::class, 'enqueue_switcher']);
    add_action(TradeGear_Client::CRON_HOOK, function () {
        TradeGear_Client::sync_configuration(TradeGear_Bootstrap::config());
        TradeGear_Client::poll_changes(TradeGear_Bootstrap::config());
        // A language that arrived (or was reset) gets the whole website asked for.
        TradeGear_Warm::tick(TradeGear_Bootstrap::config());
    });
    add_action('init', function () {
        // Lazy: only touch the scheduler once the engine is configured.
        $config = TradeGear_Bootstrap::config();
        if (!empty($config['engine_url']) && !empty($config['token'])) {
            TradeGear_Client::schedule();
        }
    });
    // Deactivating the plugin 404s every translated URL. Clear the cron events, then
    // tell the service: it stops serving this shop and stops billing it, and putting
    // the plugin back resumes both on the credentials the shop already has. See
    // TradeGear_Lifecycle for why the call is short and blocking.
    register_deactivation_hook(__FILE__, function () {
        if (function_exists('wp_clear_scheduled_hook')) {
            wp_clear_scheduled_hook(TradeGear_Client::CRON_HOOK);
            wp_clear_scheduled_hook('tradegear_order_link_refresh');
            TradeGear_Assistant_Sync::unschedule();
            TradeGear_Diagnostics::unschedule();
        }
        TradeGear_Lifecycle::deactivated();
    });
    // Activation creates the store tables (also self-healed on admin requests), and
    // tells the service only when this shop was previously reported as away.
    register_activation_hook(__FILE__, function () {
        TradeGear_Store::create_tables();
        TradeGear_Lifecycle::activated();
    });
}
