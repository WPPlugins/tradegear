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
 * Every address it asks for is accounted for in the report. One the site does not serve
 * is a line of its own (a translated sitemap that is not there fails; a feed a shop
 * switched off is only noted), never a check quietly left out: with Yoast SEO or Rank
 * Math serving the sitemaps, the check used to drop every sitemap line and report a pass.
 * WordPress's sitemap address redirects to theirs, so redirects that stay on the site are
 * followed, and each language's first sitemap of pages is read as well as its index.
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
    /** Redirects followed per address, on the site only (WordPress's sitemap -> an SEO plugin's). */
    const REDIRECTS = 3;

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
                $checks[] = self::check(self::title($name, $config), self::ERROR, "fetch failed: $err");
            } elseif ((int)($r['status'] ?? 0) !== 200) {
                $checks[] = self::unserved($name, $r, $responses, $config);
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
            $checks[] = self::check(self::title('robots', $config),
                $bad === [] ? self::PASS : self::FAIL,
                $bad === [] ? 'plain text, no injected markup' : implode('; ', $bad));
        }

        if ($r = self::res($responses, 'feed')) {
            $bad = [];
            if (strpos(ltrim((string)$r['body']), '<?xml') !== 0) { $bad[] = 'does not start with the XML declaration'; }
            if (stripos($r['body'], 'sd-switch') !== false) { $bad[] = 'switcher injected'; }
            if (stripos($r['body'], 'hreflang') !== false) { $bad[] = 'hreflang cluster injected'; }
            $checks[] = self::check(self::title('feed', $config),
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
            $checks[] = self::check(self::title('en_sitemap', $config),
                $bad === [] ? self::PASS : self::FAIL,
                ($bad === [] ? 'declaration first, no language prefixes' : implode('; ', $bad)) . self::served_at($r));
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
                // An index lists sitemaps, not pages: the first sitemap of pages is read too.
                $detail = count($locs) . ' locs, all prefixed, declaration first';
                $pages_name = 'sitemap_' . $lang . '_pages';
                if (array_key_exists($pages_name, $responses)) {
                    $pages = $responses[$pages_name];
                    $where = self::path_of($pages);
                    if (!is_array($pages) || empty($pages['ok'])) {
                        $bad[] = "$where could not be read: " . (string)(is_array($pages) ? ($pages['error'] ?? '') : '');
                    } elseif ((int)($pages['status'] ?? 0) !== 200) {
                        $bad[] = "$where, the first sitemap it lists, answers HTTP " . (int)$pages['status'];
                    } else {
                        $page_locs = self::locs((string)$pages['body']);
                        $stray = 0;
                        foreach ($page_locs as $loc) {
                            if (strpos($loc, $home . '/' . $prefix . '/') !== 0) { $stray++; }
                        }
                        if ($stray > 0) { $bad[] = "$stray of " . count($page_locs) . " pages in $where missing the /$prefix/ prefix"; }
                        $detail .= '; ' . count($page_locs) . " pages in $where, all prefixed";
                    }
                }
                $checks[] = self::check(self::title('sitemap_' . $lang, $config),
                    $bad === [] ? self::PASS : self::FAIL,
                    ($bad === [] ? $detail : implode('; ', $bad)) . self::served_at($r));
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
            $checks[] = self::check(self::title('en_page', $config),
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
            $checks[] = self::check(self::title('page_' . $lang, $config),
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
        $home = rtrim((string)($config['home'] ?? ''), '/');
        $responses = [];
        foreach (self::urls($config) as $name => $url) {
            $responses[$name] = self::fetch_on_site($fetch, $url, $home);
        }
        // Each language's first sitemap of pages, when its sitemap is an index of sitemaps.
        foreach (self::enabled_languages($config) as $lang) {
            $index = self::res($responses, 'sitemap_' . $lang);
            if (!$index || stripos((string)$index['body'], '<sitemapindex') === false) { continue; }
            foreach (self::locs((string)$index['body']) as $loc) {
                $loc = html_entity_decode($loc, ENT_QUOTES | ENT_XML1, 'UTF-8');
                if (self::on_site($loc, $home)) {
                    $responses['sitemap_' . $lang . '_pages'] = self::fetch_on_site($fetch, $loc, $home);
                    break;
                }
            }
        }
        return self::analyze($responses, $config);
    }

    /**
     * $url fetched, following up to REDIRECTS redirects that stay on this site. The answer
     * carries the address it came from ('url') and the ones that redirected to it.
     */
    public static function fetch_on_site(callable $fetch, string $url, string $home): array
    {
        $hops = [];
        for ($i = 0; ; $i++) {
            $r = (array)$fetch($url);
            $r['url'] = $url;
            if ($hops) { $r['redirected_from'] = $hops; }
            $status = (int)($r['status'] ?? 0);
            $location = trim((string)($r['headers']['location'] ?? ''));
            if (empty($r['ok']) || $status < 300 || $status > 399 || $location === '' || $i >= self::REDIRECTS) { return $r; }
            $next = self::absolute($location, $url);
            if (!self::on_site($next, $home)) { return $r; }
            $hops[] = $url;
            $url = $next;
        }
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
        // WordPress hands the headers over as an object (Requests' case-insensitive
        // dictionary): cast to an array it is the object's own fields, not the headers, and
        // every header check (Location, X-Robots-Tag, X-SD-Translate) read nothing.
        if (is_object($raw) && method_exists($raw, 'getAll')) { $raw = $raw->getAll(); }
        if (is_array($raw)) {
            foreach ($raw as $k => $v) { $headers[strtolower((string)$k)] = is_array($v) ? implode(',', $v) : (string)$v; }
        }
        return [
            'ok'      => true,
            'status'  => (int)wp_remote_retrieve_response_code($res),
            'body'    => (string)wp_remote_retrieve_body($res),
            'headers' => $headers,
        ];
    }

    // --- helpers -------------------------------------------------------------

    /** The report's name for a planned address (the same name its pass or fail line has). */
    private static function title(string $name, array $config): string
    {
        if (preg_match('/^(sitemap|page)_(.+)$/', $name, $m)) {
            $lang = $m[2];
            $prefix = (string)($config['prefix_map'][$lang] ?? $lang);
            return $m[1] === 'sitemap'
                ? strtoupper($lang) . " sitemap locs prefixed with /$prefix/"
                : strtoupper($lang) . ' page: lang tag, self-canonical, indexability gate';
        }
        $titles = [
            'robots'     => 'robots.txt passes through untouched',
            'feed'       => 'feed passes through untouched',
            'en_sitemap' => 'EN sitemap unprefixed and clean',
            'en_page'    => 'EN page: switcher + hreflang cluster correct',
        ];
        return $titles[$name] ?? $name;
    }

    /**
     * The line for an address the site answered with something other than 200. A missing
     * translated sitemap or page fails; what a site may rightly not serve (robots.txt, a
     * feed, any sitemap at all) is noted and judged no further.
     */
    private static function unserved(string $name, array $r, array $responses, array $config): array
    {
        $status = (int)($r['status'] ?? 0);
        $where = self::path_of($r) . self::served_at($r, 'asked for at ');
        $answer = "$where answers HTTP $status";
        if ($status >= 300 && $status < 400) {
            $to = (string)($r['headers']['location'] ?? '');
            $answer .= $to !== '' ? " (a redirect to $to, not followed: off the site, or one of too many)" : ' (a redirect with no address)';
        }
        switch ($name) {
            case 'robots':
                return self::check(self::title($name, $config), self::SKIP, "$answer: nothing to check, crawlers treat the site as open");
            case 'feed':
                return self::check(self::title($name, $config), self::SKIP, "$answer: the site serves no feed");
            case 'en_sitemap':
                return self::check(self::title($name, $config), self::SKIP, "$answer: the site serves no sitemap there");
        }
        if (strpos($name, 'sitemap_') === 0) {
            if (!self::res($responses, 'en_sitemap')) {
                return self::check(self::title($name, $config), self::SKIP, "$answer, and so does the site's own sitemap");
            }
            return self::check(self::title($name, $config), self::FAIL,
                "$answer while the site's own sitemap is served: search engines find no sitemap of the translated pages");
        }
        return self::check(self::title($name, $config), self::FAIL, $answer);
    }

    /** The path of the address an answer came from. */
    private static function path_of($r): string
    {
        $url = is_array($r) ? (string)($r['url'] ?? '') : '';
        $path = (string)(wp_parse_url($url, PHP_URL_PATH) ?: '');
        return $path !== '' ? $path : ($url !== '' ? $url : 'the address');
    }

    /** ' (served at /sitemap_index.xml, redirected from /wp-sitemap.xml)' when a redirect was followed. */
    private static function served_at(array $r, string $lead = ''): string
    {
        $from = (array)($r['redirected_from'] ?? []);
        if (!$from) { return ''; }
        $first = (string)(wp_parse_url((string)$from[0], PHP_URL_PATH) ?: (string)$from[0]);
        return $lead === '' ? ' (served at ' . self::path_of($r) . ", redirected from $first)" : " ($lead$first)";
    }

    /** $location made absolute against the address that answered with it. */
    private static function absolute(string $location, string $base): string
    {
        if (preg_match('~^[a-z][a-z0-9+.-]*://~i', $location)) { return $location; }
        $parts = wp_parse_url($base);
        $origin = ($parts['scheme'] ?? 'https') . '://' . TradeGear_Rewriter::authority($parts);
        if (strpos($location, '//') === 0) { return ($parts['scheme'] ?? 'https') . ':' . $location; }
        if (strpos($location, '/') === 0) { return $origin . $location; }
        $dir = preg_replace('~/[^/]*$~', '/', (string)($parts['path'] ?? '/'));
        return $origin . $dir . $location;
    }

    /** Whether $url is on this site (same scheme-less authority as home). */
    private static function on_site(string $url, string $home): bool
    {
        $authority = TradeGear_Rewriter::authority(wp_parse_url($url));
        return $authority !== '' && $authority === TradeGear_Rewriter::authority(wp_parse_url($home));
    }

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