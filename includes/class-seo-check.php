<?php
/**
 * TradeGear — SEO verification.
 *
 * The layer rewrites three document families differently (HTML pages, XML
 * sitemaps, everything-else passthrough), and each family has its own
 * contract. This class turns those contracts into a checklist the admin can
 * run with one button: it fetches representative URLs through the live
 * layer (loopback HTTP) and asserts what search engines will actually see.
 *
 *   TradeGear_SEO_Check::analyze($responses, $config)   pure: the assertions
 *   TradeGear_SEO_Check::run($config, $fetch)           loopback fetch + analyze
 *
 * The analyzer never calls WordPress, so the test suite pins every rule
 * without HTTP; run() is the thin transport wrapper (wp_remote_get).
 */

if (!defined('ABSPATH')) { exit; }
if (!defined('TRADEGEAR_LOADED')) { header('HTTP/1.1 403 Forbidden'); exit; }

class TradeGear_SEO_Check
{
    const PASS = 'pass';
    const FAIL = 'fail';
    const SKIP = 'skip';
    const ERROR = 'error';

    /**
     * The URL plan for a verification run: name => URL. Names are the
     * response keys analyze() expects.
     */
    public static function urls(array $config): array
    {
        $home = rtrim((string)($config['home'] ?? ''), '/');
        if ($home === '') { return []; }
        $plan = [
            'robots'     => $home . '/robots.txt',
            'feed'       => $home . '/feed/',
            'en_sitemap' => $home . '/wp-sitemap.xml',
            'en_page'    => $home . '/',
        ];
        foreach (self::enabled_languages($config) as $lang) {
            $prefix = (string)($config['prefix_map'][$lang] ?? $lang);
            $plan['sitemap_' . $lang] = $home . '/' . $prefix . '/wp-sitemap.xml';
            $plan['page_' . $lang]   = $home . '/' . $prefix . '/';
        }
        return $plan;
    }

    /**
     * Assert the SEO contracts against fetched responses.
     *
     * $responses: name => ['ok' => bool, 'status' => int, 'body' => string,
     *            'headers' => array (lowercased names), 'error' => string].
     * $config:   needs mode, home, prefix_map, languages.
     *
     * @return array{result: string, checks: array<int, array{name:string,status:string,detail:string}>}
     */
    public static function analyze(array $responses, array $config): array
    {
        $checks = [];
        $mode = (string)($config['mode'] ?? '');
        $home = rtrim((string)($config['home'] ?? ''), '/');

        // The layer (switcher path included) only runs in live mode — in
        // test/off mode these URLs are served by WordPress untouched, so the
        // verification would assert nothing.
        if ($mode !== 'live') {
            foreach (array_keys(self::urls(array_merge($config, ['home' => $home ?: 'x']))) as $name) {
                $checks[] = self::check($name, self::SKIP, "layer inactive (mode=$mode) — run in live mode");
            }
            return ['result' => self::SKIP, 'checks' => $checks];
        }

        foreach (self::urls($config) as $name => $url) {
            $r = $responses[$name] ?? null;
            if (!is_array($r) || empty($r['ok'])) {
                $err = is_array($r) ? (string)($r['error'] ?? '') : 'not fetched';
                $checks[] = self::check($name, self::ERROR, "fetch failed: $err");
            }
        }

        // --- passthrough family: plain text / XML that must be byte-clean ---
        if ($r = self::res($responses, 'robots')) {
            $bad = [];
            foreach (['<meta', 'hreflang', 'sd-switch'] as $needle) {
                if (stripos($r['body'], $needle) !== false) { $bad[] = "contains '$needle'"; }
            }
            if (!empty($r['headers']['x-sd-translate'])) { $bad[] = 'carries the X-SD-Translate header'; }
            if (stripos($r['body'], 'user-agent:') === false) { $bad[] = 'no User-agent: directive left'; }
            $checks[] = self::check('robots.txt passes through untouched',
                $bad === [] ? self::PASS : self::FAIL,
                $bad === [] ? 'plain text, no injected markup' : implode('; ', $bad));
        }

        if ($r = self::res($responses, 'feed')) {
            $bad = [];
            if (strpos(ltrim((string)$r['body']), '<?xml') !== 0) { $bad[] = 'does not start with the XML declaration'; }
            if (stripos($r['body'], 'sd-switch') !== false) { $bad[] = 'switcher injected'; }
            if (stripos($r['body'], 'hreflang') !== false) { $bad[] = 'hreflang cluster injected'; }
            $checks[] = self::check('feed passes through untouched',
                $bad === [] ? self::PASS : self::FAIL,
                $bad === [] ? 'XML declaration first, no injected markup' : implode('; ', $bad));
        }

        // --- sitemap family: EN unprefixed, /{prefix}/ locs rewritten ---
        if ($r = self::res($responses, 'en_sitemap')) {
            $bad = [];
            if (stripos($r['body'], '<meta') !== false) { $bad[] = 'meta markup injected'; }
            $prefixes = self::prefixes($config);
            foreach (self::locs((string)$r['body']) as $loc) {
                foreach ($prefixes as $p) {
                    if (strpos($loc, $home . '/' . $p . '/') === 0) { $bad[] = "loc unexpectedly prefixed: $loc"; break 2; }
                }
            }
            $checks[] = self::check('EN sitemap unprefixed and clean',
                $bad === [] ? self::PASS : self::FAIL,
                $bad === [] ? 'declaration first, no language prefixes' : implode('; ', $bad));
        }

        foreach (self::enabled_languages($config) as $lang) {
            $prefix = (string)($config['prefix_map'][$lang] ?? $lang);
            if ($r = self::res($responses, 'sitemap_' . $lang)) {
                $bad = [];
                $body = (string)$r['body'];
                if (strpos(ltrim($body), '<?xml') !== 0) { $bad[] = 'does not start with the XML declaration (markup before it?)'; }
                if (stripos($body, '<meta') !== false) { $bad[] = 'meta markup injected'; }
                $locs = self::locs($body);
                $unprefixed = 0;
                foreach ($locs as $loc) {
                    if (strpos($loc, $home . '/' . $prefix . '/') !== 0) { $unprefixed++; }
                }
                if ($unprefixed > 0) { $bad[] = "$unprefixed of " . count($locs) . " locs missing the /$prefix/ prefix"; }
                if (count($locs) === 0) { $bad[] = 'no <loc> entries found'; }
                $checks[] = self::check(strtoupper($lang) . " sitemap locs prefixed with /$prefix/",
                    $bad === [] ? self::PASS : self::FAIL,
                    $bad === [] ? count($locs) . ' locs, all prefixed, declaration first' : implode('; ', $bad));
            }
        }

        // --- HTML family: EN switcher/hreflang, translated page cluster ---
        $indexable = [];
        foreach (self::enabled_languages($config) as $lang) {
            if (!empty($config['languages'][$lang]['indexable'])) { $indexable[] = $lang; }
        }

        if ($r = self::res($responses, 'en_page')) {
            $body = (string)$r['body'];
            $bad = [];
            if (!TradeGear_Rewriter::is_html_document($body)) { $bad[] = 'not recognised as an HTML document'; }
            if (stripos($body, 'sd-switch') === false) { $bad[] = 'no switcher injected'; }
            // Only <link> elements are the search-engine-facing cluster; the
            // switcher's <a hreflang> anchors legitimately offer every
            // enabled language regardless of indexability.
            preg_match_all('/<link\b[^>]*\bhreflang="([^"]+)"/', $body, $m);
            $langs_seen = array_values(array_unique($m[1] ?? []));
            $allowed = array_merge([$config['source_language'] ?? 'en', 'x-default'], $indexable);
            foreach ($langs_seen as $hl) {
                if (!in_array($hl, $allowed, true)) {
                    $bad[] = "hreflang references non-indexable '$hl'";
                }
            }
            if (!in_array('x-default', $langs_seen, true)) { $bad[] = 'no x-default in the hreflang cluster'; }
            if (in_array($config['source_language'] ?? 'en', $langs_seen, true) === false) { $bad[] = 'no source-language hreflang (self-reference missing)'; }
            if (preg_match('/<link\b[^>]*\bhreflang="x-default"[^>]*\bhref="([^"]*)"/', $body, $m2)
                && rtrim((string)$m2[1], '/') !== rtrim($home . '/', '/')) {
                $bad[] = 'x-default does not point at the EN URL';
            }
            if (stripos($body, 'noindex') !== false) { $bad[] = 'EN page carries a noindex'; }
            $checks[] = self::check('EN page: switcher + hreflang cluster correct',
                $bad === [] ? self::PASS : self::FAIL,
                $bad === [] ? 'cluster: en + x-default + ' . implode(',', $indexable) : implode('; ', $bad));
        }

        foreach (self::enabled_languages($config) as $lang) {
            if (!($r = self::res($responses, 'page_' . $lang))) { continue; }
            $body = (string)$r['body'];
            $url = (string)self::urls($config)['page_' . $lang];
            $bad = [];
            if (!TradeGear_Rewriter::is_html_document($body)) { $bad[] = 'not recognised as an HTML document'; }
            if (!preg_match('/<html\b[^>]*\blang="' . preg_quote($lang, '/') . '"/i', $body)) {
                $bad[] = "html lang attribute is not \"$lang\"";
            }
            $canonical = null;
            if (preg_match('/<link\b[^>]*\brel="canonical"[^>]*\bhref="([^"]*)"/i', $body, $m)) { $canonical = $m[1]; }
            elseif (preg_match('/<link\b[^>]*\bhref="([^"]*)"[^>]*\brel="canonical"/i', $body, $m)) { $canonical = $m[1]; }
            if ($canonical === null) { $bad[] = 'no canonical link'; }
            elseif (rtrim($canonical, '/') !== rtrim($url, '/')) { $bad[] = "canonical is not self-referential ($canonical)"; }
            $noindex_meta = (stripos($body, 'noindex') !== false);
            $noindex_hdr = !empty($r['headers']['x-robots-tag'])
                && stripos((string)$r['headers']['x-robots-tag'], 'noindex') !== false;
            $indexable_lang = !empty($config['languages'][$lang]['indexable']);
            if ($indexable_lang && ($noindex_meta || $noindex_hdr)) {
                $bad[] = 'indexable language is served a noindex';
            }
            if (!$indexable_lang && !$noindex_meta && !$noindex_hdr) {
                $bad[] = 'non-indexable language missing its noindex gate';
            }
            $checks[] = self::check(strtoupper($lang) . ' page: lang tag, self-canonical, indexability gate',
                $bad === [] ? self::PASS : self::FAIL,
                $bad === [] ? ('cluster correct, ' . ($indexable_lang ? 'indexable' : 'noindex-gated')) : implode('; ', $bad));
        }

        $statuses = array_column($checks, 'status');
        $result = self::PASS;
        if (in_array(self::FAIL, $statuses, true) || in_array(self::ERROR, $statuses, true)) {
            $result = self::FAIL;
        } elseif (!in_array(self::PASS, $statuses, true)) { $result = self::SKIP; }
        return ['result' => $result, 'checks' => $checks];
    }

    /** Fetch the plan with wp_remote_get and analyze. $fetch overrides transport (tests). */
    public static function run(array $config, ?callable $fetch = null): array
    {
        $fetch = $fetch ?: [self::class, 'wp_fetch'];
        $responses = [];
        foreach (self::urls($config) as $name => $url) {
            $responses[$name] = $fetch($url);
        }
        return self::analyze($responses, $config);
    }

    /** Default transport: loopback HTTP via WordPress, normalised for analyze(). */
    public static function wp_fetch(string $url): array
    {
        if (!function_exists('wp_remote_get')) {
            return ['ok' => false, 'error' => 'wp_remote_get unavailable'];
        }
        $res = wp_remote_get($url, ['timeout' => 10, 'redirection' => 0, 'sslverify' => true]);
        if (is_wp_error($res)) {
            return ['ok' => false, 'error' => (string)$res->get_error_message()];
        }
        $headers = [];
        $raw = wp_remote_retrieve_headers($res);
        if ($raw) {
            foreach ((array)$raw as $k => $v) { $headers[strtolower((string)$k)] = is_array($v) ? implode(',', $v) : (string)$v; }
        }
        return [
            'ok'      => true,
            'status'  => (int)wp_remote_retrieve_response_code($res),
            'body'    => (string)wp_remote_retrieve_body($res),
            'headers' => $headers,
        ];
    }

    // --- helpers -------------------------------------------------------------

    private static function res(array $responses, string $name): ?array
    {
        $r = $responses[$name] ?? null;
        if (!is_array($r) || empty($r['ok']) || (int)($r['status'] ?? 0) !== 200) { return null; }
        return $r;
    }

    private static function enabled_languages(array $config): array
    {
        $out = [];
        foreach ((array)($config['languages'] ?? []) as $code => $meta) {
            if (!empty($meta['enabled'])) { $out[] = (string)$code; }
        }
        return $out;
    }

    private static function prefixes(array $config): array
    {
        $out = [];
        foreach (self::enabled_languages($config) as $lang) {
            $out[] = (string)($config['prefix_map'][$lang] ?? $lang);
        }
        return $out;
    }

    /** @return string[] every <loc> value in a sitemap document */
    private static function locs(string $xml): array
    {
        if (!preg_match_all('/<loc>(.*?)<\/loc>/s', $xml, $m)) { return []; }
        return array_map('trim', $m[1]);
    }

    private static function check(string $name, string $status, string $detail): array
    {
        return ['name' => $name, 'status' => $status, 'detail' => $detail];
    }
}