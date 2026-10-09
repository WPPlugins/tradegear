<?php
/**
 * TradeGear — SEO + link rewrites on the raw buffer (pure functions).
 *
 * Everything here is targeted regex/string surgery on the ORIGINAL bytes —
 * no reserialization — so the Phase 0 identity gate holds: with no
 * translations, only the cluster these functions own (html tag, canonical,
 * hreflang links, og:url/og:locale, robots meta, switcher) differs from the
 * input, and that cluster is exactly what the identity comparison normalises.
 */

if (!defined('ABSPATH')) { exit; }
if (!defined('TRADEGEAR_LOADED')) { header('HTTP/1.1 403 Forbidden'); exit; }

class TradeGear_Rewriter
{
    /** <html lang="en-US"> -> <html lang="es" translate="no"> */
    public static function rewrite_html_tag(string $html, string $lang): string
    {
        return preg_replace_callback(
            '/<html\b([^>]*)>/i',
            function ($m) use ($lang) {
                $attrs = $m[1];
                if (preg_match('/\blang\s*=\s*("[^"]*"|\'[^\']*\')/i', $attrs)) {
                    $attrs = preg_replace('/\blang\s*=\s*("[^"]*"|\'[^\']*\')/i', 'lang="' . self::esc($lang) . '"', $attrs, 1);
                } else {
                    $attrs = ' lang="' . self::esc($lang) . '"' . $attrs;
                }
                if (!preg_match('/\btranslate\s*=/i', $attrs)) {
                    $attrs .= ' translate="no"';
                }
                return '<html' . $attrs . '>';
            },
            $html, 1
        ) ?? $html;
    }

    /**
     * Is this a full HTML document? Only HTML gets the SEO cluster
     * (switcher, hreflang, canonical): plain-text documents (robots.txt,
     * …) and any XML (feeds, sitemaps) must pass through byte-identical.
     */
    public static function is_html_document(string $doc): bool
    {
        $probe = substr(ltrim($doc), 0, 2048);
        if ($probe === '') { return false; }
        if (stripos($probe, '<?xml') !== false) { return false; } // any XML declaration
        return stripos($probe, '<html') !== false;
    }

    /** Canonical -> the current (prefixed) URL: self-referential.
     *  With $insert_when_missing, a document that carries NO canonical at
     *  all (no SEO plugin installed) gets one injected before </head> —
     *  otherwise an indexable translated page would have no self-reference
     *  and search engines could consolidate it into the EN original. */
    public static function rewrite_canonical(string $html, string $url, bool $insert_when_missing = false): string
    {
        if ($url === '') { return $html; }
        $had = (bool)preg_match('/<link\b[^>]*\brel\s*=\s*["\']?canonical\b/i', $html);
        if ($had) {
            // Either attribute order.
            $out = preg_replace(
                '/(<link\b[^>]*rel="canonical"[^>]*href=")[^"]*(")/i',
                '${1}' . self::repl($url) . '${2}',
                $html, 1
            ) ?? $html;
            if ($out !== $html) { return $out; } // replaced: done
            return preg_replace(
                '/(<link\b[^>]*href=")[^"]*("[^>]*rel="canonical")/i',
                '${1}' . self::repl($url) . '${2}',
                $html, 1
            ) ?? $html;
        }
        if (!$insert_when_missing) { return $html; }
        $link = '<link rel="canonical" href="' . self::esc($url) . '" />' . "\n";
        $pos = stripos($html, '</head>');
        return ($pos === false)
            ? $link . $html
            : substr_replace($html, $link, $pos, 0);
    }

    /**
     * Replace the existing hreflang cluster (Weglot emits en/es on EN pages
     * today). Live mode + indexable: our full cluster — en, every enabled
     * indexable language, x-default=en. Test mode: strip the cluster entirely
     * (test URLs must never be referenced from any hreflang).
     */
    public static function rewrite_hreflang(string $html, array $ctx): string
    {
        $cluster_re = '/[ \t]*<link\b[^>]*\bhreflang="[^"]*"[^>]*\/?>\r?\n?/';
        $insert_at = null;
        if (preg_match($cluster_re, $html, $m, PREG_OFFSET_CAPTURE)) {
            $insert_at = (int)$m[0][1];
        }
        $html = preg_replace($cluster_re, '', $html) ?? $html;

        if (($ctx['mode'] ?? '') !== 'live') {
            return $html; // test mode: no hreflang entries at all
        }
        $langs = [];
        $enabled = (array)($ctx['languages'] ?? []);
        foreach ($enabled as $code => $meta) {
            if (!empty($meta['enabled']) && !empty($meta['indexable'])) { $langs[] = (string)$code; }
        }
        $source = (string)($ctx['source_language'] ?? 'en');
        if (($ctx['lang'] ?? '') !== $source && !in_array($ctx['lang'] ?? '', $langs, true)) {
            // Current language not indexable yet (new-language rollout):
            // its own pages get no cluster pointing at them. 'en' is the
            // source language on unprefixed pages — always allowed.
            return $html;
        }

        $urls = self::language_urls($ctx);
        // Cluster references only INDEXABLE languages (search engines must
        // not see non-indexable rollout languages here); the switcher still
        // offers every enabled one — a visitor may use a noindexed page.
        $cluster = '<link rel="alternate" hreflang="' . self::esc($source) . '" href="' . self::esc($urls[$source]) . '"/>' . "\n";
        foreach ((array)($ctx['languages'] ?? []) as $code => $meta) {
            if (!empty($meta['indexable']) && isset($urls[$code])) {
                $cluster .= '<link rel="alternate" hreflang="' . self::esc((string)$code) . '" href="' . self::esc($urls[$code]) . '"/>' . "\n";
            }
        }
        $cluster .= '<link rel="alternate" hreflang="x-default" href="' . self::esc($urls[$source]) . '"/>' . "\n";

        if ($insert_at === null) {
            // No previous cluster: insert before </head> (or at the start).
            $pos = strpos($html, '</head>');
            if ($pos === false) { $pos = 0; }
            return substr_replace($html, $cluster, $pos, 0);
        }
        return substr_replace($html, $cluster, min($insert_at, strlen($html)), 0);
    }

    /** Map: 'en' + each enabled language => this page's URL in that language. */
    public static function language_urls(array $ctx): array
    {
        $unprefixed = self::strip_prefix_from_url(
            (string)($ctx['url'] ?? ''),
            (array)($ctx['prefix_map'] ?? [])
        );
        $home = rtrim((string)($ctx['home'] ?? ''), '/');
        $map = (array)($ctx['prefix_map'] ?? []);
        $urls = [(string)($ctx['source_language'] ?? 'en') => $unprefixed];
        foreach ((array)($ctx['languages'] ?? []) as $code => $meta) {
            if (empty($meta['enabled'])) { continue; }
            $prefix = (string)($map[$code] ?? $code);
            $urls[$code] = $home . '/' . $prefix . self::path_of($unprefixed);
        }
        return $urls;
    }

    private static function path_of(string $url): string
    {
        $parts = wp_parse_url($url);
        $path = ($parts['path'] ?? '/');
        $q = isset($parts['query']) ? '?' . $parts['query'] : '';
        return ($path === '' ? '/' : $path) . $q;
    }

    public static function strip_prefix_from_url(string $url, array $prefix_map): string
    {
        $parts = wp_parse_url($url);
        // The port is part of the site: a shop on :8443 dropped to :443 is another site.
        $host = ($parts['scheme'] ?? 'https') . '://' . self::authority($parts);
        $path = $parts['path'] ?? '/';
        $q = isset($parts['query']) ? '?' . $parts['query'] : '';
        foreach ($prefix_map as $prefix) {
            $prefix = trim((string)$prefix, '/');
            if ($prefix === '') { continue; }
            if ($path === '/' . $prefix . '/') { return $host . '/' . $q; }
            if ($path === '/' . $prefix) { return $host . '/' . $q; }
            if (strpos($path, '/' . $prefix . '/') === 0) {
                return $host . substr($path, strlen($prefix) + 1) . $q;
            }
        }
        return $url;
    }

    /** host[:port] of parsed URL parts, lowercased: what makes two URLs the same site. */
    public static function authority($parts): string
    {
        if (!is_array($parts)) { return ''; }
        $host = strtolower((string)($parts['host'] ?? ''));
        return isset($parts['port']) ? $host . ':' . (int)$parts['port'] : $host;
    }

    /** og:url -> current URL, og:locale -> per-language locale. */
    public static function rewrite_og(string $html, array $ctx): string
    {
        $url = (string)($ctx['url'] ?? '');
        $locale = (string)($ctx['locale'] ?? '');
        if ($url !== '') {
            $html = preg_replace(
                '/(<meta\b[^>]*property="og:url"[^>]*content=")[^"]*(")/i',
                '${1}' . self::repl($url) . '${2}',
                $html, 1
            ) ?? $html;
            $html = preg_replace(
                '/(<meta\b[^>]*content=")[^"]*("[^>]*property="og:url")/i',
                '${1}' . self::repl($url) . '${2}',
                $html, 1
            ) ?? $html;
        }
        if ($locale !== '') {
            $html = preg_replace(
                '/(<meta\b[^>]*property="og:locale"[^>]*content=")[^"]*(")/i',
                '${1}' . self::repl($locale) . '${2}',
                $html, 1
            ) ?? $html;
        }
        return $html;
    }

    /** Prefix same-host/relative a[href] + form[action] with /{prefix}. */
    public static function prefix_links(string $html, array $ctx): string
    {
        $home = (string)($ctx['home'] ?? '');
        $prefix = trim((string)($ctx['prefix'] ?? ''), '/');
        if ($prefix === '') { return $html; }
        // The page pipeline passes the whole config rather than each key: without this
        // fallback no exclusion applied there, and /wp-content/ image links were prefixed
        // into 404s on every translated page.
        $exclusions = (array)($ctx['link_exclusions'] ?? ($ctx['config']['link_exclusions'] ?? []));
        $home_authority = self::authority(wp_parse_url($home));

        return preg_replace_callback(
            '/<(a|form)\b([^>]*?\b(?:href|action)\s*=\s*)(["\'])([^"\']*)(["\'])/i',
            function ($m) use ($prefix, $exclusions, $home_authority) {
                $url = $m[4];
                $path = $url;
                $base = ''; // scheme://host[:port] of same-site absolute URLs, '' otherwise
                if (preg_match('~^([a-z][a-z0-9+.-]*)://([^/]+)(/.*)?$~i', $url, $u)) {
                    // Same site means same host AND port; a link to the shop's own
                    // host:port was treated as external and stayed in English.
                    if (self::authority(wp_parse_url($u[1] . '://' . $u[2])) !== $home_authority) { return $m[0]; } // external
                    $base = $u[1] . '://' . $u[2];
                    $path = '/' . ltrim(($u[3] ?? ''), '/');
                } elseif (substr($url, 0, 2) === '//' || $url === '') {
                    return $m[0];
                } elseif ($url[0] === '#' || preg_match('~^(mailto|tel|javascript|data|callto|sms):~i', $url)) {
                    return $m[0];
                } elseif ($url[0] !== '/') {
                    return $m[0]; // document-relative: leave alone
                }
                $path_only = wp_parse_url($path, PHP_URL_PATH) ?? $path;
                // Whole path SEGMENTS only, plus the "segment.extension" form so
                // 'wp-login' still excludes /wp-login.php. A raw substring match
                // would quietly drop real content: 'feed' would swallow
                // /products/bird-feeder/, leaving it linked in English forever.
                if (self::served_as_file($path_only) || self::path_excluded($path_only, $exclusions)) { return $m[0]; }
                if ($path === '/' || $path_only === '/') {
                    $new_path = '/' . $prefix . '/';
                } elseif (strpos($path, '/' . $prefix . '/') === 0 || $path === '/' . $prefix) {
                    return $m[0]; // already prefixed
                } else {
                    $new_path = '/' . $prefix . $path;
                }
                return '<' . $m[1] . $m[2] . $m[3] . $base . $new_path . $m[5];
            },
            $html
        ) ?? $html;
    }

    /**
     * Paths WordPress serves as files, never through its router, so a language prefix on one
     * is a 404 whatever the settings say: a product's review form posted to
     * /es/wp-comments-post.php. Root-level PHP scripts and the three WordPress directories;
     * checked apart from link_exclusions because a saved exclusion list replaces the default.
     */
    public static function served_as_file(string $path): bool
    {
        return (bool)preg_match('~^/(?:[^/]+\.php$|wp-(?:admin|includes|content)(?:/|$))~i', $path);
    }

    /**
     * True when any path SEGMENT is an exclusion, or is one followed by a
     * delimiter: '.' keeps /wp-login.php out, '=' keeps /wc-ajax=x out. The
     * delimiter is what makes this safe — a plain "contains" would swallow
     * /products/bird-feeder/ under the 'feed' exclusion, and a plain prefix
     * would swallow /feeding-guide/, both of them real content that would
     * then stay linked in English on every translated page.
     */
    public static function path_excluded(string $path, array $exclusions): bool
    {
        $segments = array_values(array_filter(explode('/', $path), function ($s) { return $s !== ''; }));
        foreach ($exclusions as $excl) {
            $excl = trim(trim((string)$excl), '/');
            if ($excl === '') { continue; }
            foreach ($segments as $segment) {
                if ($segment === $excl) { return true; }
                if (strncmp($segment, $excl, strlen($excl)) === 0
                    && in_array(substr($segment, strlen($excl), 1), ['.', '='], true)) { return true; }
            }
        }
        return false;
    }

    /** Attribute-safe escape. Plain PHP, so the standalone test harness
     *  (wordpress/sd-translate/tests) needs no WordPress shim for it. */
    private static function esc(string $v): string
    {
        return htmlspecialchars($v, ENT_QUOTES, 'UTF-8');
    }

    /** esc() for a preg_replace replacement string, where $ and \\ would be read as references. */
    private static function repl(string $v): string
    {
        return addcslashes(self::esc($v), '\\$');
    }

    /** Floating bottom-right dropdown switcher (Weglot's placement).
     *
     * Deliberately NOT theme-aware: the switcher sits on the site's own page,
     * which is light regardless of the visitor's OS setting, so honouring
     * prefers-color-scheme would paint a dark chip onto a light page.
     *
     * The injected CSS is defensive — it restates font, margin, padding,
     * border, background and text-decoration — because this lands inside an
     * arbitrary theme (Qode/Elementor) whose bare `button`/`a`/`li` rules
     * would otherwise bleed in.
     */
    public static function inject_switcher(string $html, array $ctx): string
    {
        $urls = self::language_urls($ctx);
        $names = (array)($ctx['native_names'] ?? []);
        $current = (string)($ctx['lang'] ?? '');

        $globe = '<svg class="sd-switch-globe" width="18" height="18" viewBox="0 0 24 24"'
            . ' fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round"'
            . ' stroke-linejoin="round" aria-hidden="true" focusable="false">'
            . '<circle cx="12" cy="12" r="9"/><path d="M3 12h18"/>'
            . '<path d="M12 3c2.5 2.7 3.8 5.7 3.8 9s-1.3 6.3-3.8 9c-2.5-2.7-3.8-5.7-3.8-9s1.3-6.3 3.8-9z"/>'
            . '</svg>';
        $chevron = '<svg class="sd-switch-arrow" width="13" height="13" viewBox="0 0 24 24"'
            . ' fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round"'
            . ' stroke-linejoin="round" aria-hidden="true" focusable="false">'
            . '<path d="M6 9l6 6 6-6"/></svg>';
        $tick = '<svg width="14" height="14" viewBox="0 0 24 24" fill="none"'
            . ' stroke="currentColor" stroke-width="2.6" stroke-linecap="round"'
            . ' stroke-linejoin="round" aria-hidden="true" focusable="false">'
            . '<path d="M4 12.5l5 5 11-11"/></svg>';

        $items = '';
        foreach ($urls as $code => $u) {
            $name = (string)($names[$code] ?? $code);
            $is_current = ($code === $current);
            // Attribute ORDER is pinned by tests/test_rewriter.php, which
            // matches on 'class="sd-current" hreflang="..." href="..."'.
            // Anything new goes AFTER href.
            $cls = $is_current ? ' class="sd-current"' : '';
            $items .= '<li><a' . $cls . ' hreflang="' . self::esc((string)$code) . '"'
                . ' href="' . self::esc($u) . '"'
                . ' lang="' . self::esc((string)$code) . '"'
                . ($is_current ? ' aria-current="true"' : '') . '>'
                . '<span class="sd-switch-tick" aria-hidden="true">' . $tick . '</span>'
                . '<span class="sd-switch-name">' . self::esc($name) . '</span>'
                . '</a></li>';
        }
        $label = self::esc((string)($names[$current] ?? $current));

        // The Free plan's switcher carries our badge (the paid plans' is the shop's own). It
        // sits above the pill, inside the no-translate block, and links to the product page.
        $branded = !empty($ctx['branded']);
        $brand = $branded
            ? '<a class="sd-switch-brand" href="' . self::esc((string)($ctx['brand_url'] ?? 'https://app.tradegear.org/translations?ref=widget')) . '"'
              . ' target="_blank" rel="noopener nofollow">Translated by <strong>TradeGear</strong></a>'
            : '';

        $block = '<div class="sd-switch" data-sd-notranslate translate="no">'
            . $brand
            . '<button type="button" class="sd-switch-btn" aria-haspopup="true"'
            . ' aria-expanded="false" aria-controls="sd-switch-list"'
            . ' aria-label="Language: ' . $label . '">'
            . $globe
            . '<span class="sd-switch-current">' . $label . '</span>'
            . $chevron
            . '</button>'
            . '<ul class="sd-switch-list" id="sd-switch-list" hidden'
            . ' aria-label="Choose a language">' . $items . '</ul>'
            . '</div>';
        $pos = strpos($html, '</body>');
        if ($pos === false) { return $html . $block; }
        return substr_replace($html, $block, $pos, 0);
    }

    /** <meta name="robots" content="noindex"> for test mode / non-indexable languages. */
    public static function inject_noindex(string $html): string
    {
        if (preg_match('/<meta\b[^>]*name="robots"/i', $html)) {
            return preg_replace(
                '/(<meta\b[^>]*name="robots"[^>]*content=")[^"]*(")/i',
                '${1}noindex${2}',
                $html, 1
            ) ?? $html;
        }
        $meta = '<meta name="robots" content="noindex">' . "\n";
        if (preg_match('/<head\b[^>]*>/i', $html, $m, PREG_OFFSET_CAPTURE)) {
            $off = (int)$m[0][1] + strlen($m[0][0]);
            return substr_replace($html, $meta, $off, 0);
        }
        return $meta . $html;
    }
}