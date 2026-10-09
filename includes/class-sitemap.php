<?php
/**
 * TradeGear — XML sitemap rewriting (pure functions).
 *
 * A sitemap request for a translated language gets the SAME sitemap with
 * every <loc> prefixed with /{prefix}/ (the pages exist at those URLs), and
 * <lastmod> left untouched. WordPress's sitemaps hand over each entry through
 * their wp_sitemaps_*_entry filters; only same-host absolute URLs are rewritten.
 *
 * Yoast SEO and Rank Math switch WordPress's sitemaps off and serve their own, which
 * those filters never see. Their own filters do the same job: the index's child
 * sitemaps (Yoast's index links, Rank Math's sitemap base address) and each page's
 * <url> as it is rendered, the home page's and every other provider's included. Their
 * sitemap caches are keyed by sitemap, not by language, so a translated sitemap skips them.
 */

if (!defined('ABSPATH')) { exit; }
if (!defined('TRADEGEAR_LOADED')) { header('HTTP/1.1 403 Forbidden'); exit; }

class TradeGear_Sitemap
{
    /** The core sitemap filters whose entry carries a 'loc'. */
    const ENTRY_FILTERS = [
        'wp_sitemaps_index_entry',
        'wp_sitemaps_posts_entry',
        'wp_sitemaps_posts_show_on_front_entry',
        'wp_sitemaps_taxonomies_entry',
        'wp_sitemaps_users_entry',
    ];

    /** Yoast SEO's filters: the index's child sitemaps, and each rendered <url>. */
    const YOAST_INDEX_FILTER = 'wpseo_sitemap_index_links';
    /** Each page's rendered <url> element, in Yoast SEO and in Rank Math. */
    const PLUGIN_URL_FILTERS = ['wpseo_sitemap_url', 'rank_math/sitemap/url'];
    /** Whether the SEO plugins may serve a sitemap from their cache. */
    const PLUGIN_CACHE_FILTERS = ['wpseo_enable_xml_sitemap_transient_caching', 'rank_math/sitemap/enable_caching'];
    /** Rank Math's sitemap base address, which its index builds its child sitemaps from. */
    const RANK_MATH_BASE_FILTER = 'rank_math/sitemap/base_url';

    /** A sitemap entry with its 'loc' prefixed (see prefix_url); anything else unchanged. */
    public static function prefix_entry($entry, string $home, string $prefix)
    {
        if (!is_array($entry) || !isset($entry['loc']) || !is_string($entry['loc'])) { return $entry; }
        $entry['loc'] = self::prefix_url($entry['loc'], $home, $prefix);
        return $entry;
    }

    /** A list of sitemap entries (Yoast's index links), each prefixed as prefix_entry does. */
    public static function prefix_entries($entries, string $home, string $prefix)
    {
        if (!is_array($entries)) { return $entries; }
        foreach ($entries as $key => $entry) { $entries[$key] = self::prefix_entry($entry, $home, $prefix); }
        return $entries;
    }

    /**
     * A rendered <url> element with its <loc> prefixed. Its <image:loc> entries are the
     * site's files, which have no language, and stay as they are. The address is still
     * escaped for XML here; prefixing changes only its path.
     */
    public static function prefix_url_tag($xml, string $home, string $prefix)
    {
        if (!is_string($xml)) { return $xml; }
        return preg_replace_callback('~<loc>([^<]*)</loc>~', function ($m) use ($home, $prefix) {
            return '<loc>' . self::prefix_url($m[1], $home, $prefix) . '</loc>';
        }, $xml) ?? $xml;
    }

    /**
     * Rank Math's sitemap base ('' or 'index.php/', what it adds to home_url() before a
     * sitemap's name) with the language prefix in front, so its index lists /{prefix}/
     * child sitemaps.
     */
    public static function prefix_base($base, string $prefix)
    {
        $prefix = trim($prefix, '/');
        if (!is_string($base) || $prefix === '') { return $base; }
        return $prefix . '/' . ltrim($base, '/');
    }

    /**
     * Whether a request (its unprefixed path and query arguments) is for an SEO plugin's
     * sitemap or its stylesheet: /sitemap_index.xml, /post-sitemap2.xml, /main-sitemap.xsl,
     * or ?sitemap=… without pretty permalinks. Rank Math reads its sitemap base for other
     * addresses too (a front page's pagination links), so that filter is limited to these.
     */
    public static function is_sitemap_request(string $path, array $query_keys): bool
    {
        if (preg_match('~/[^/]*sitemap[^/]*\.(?:xml|xsl)$~i', $path)) { return true; }
        return (bool)array_intersect(['sitemap', 'xsl', 'yoast-sitemap-xsl'], $query_keys);
    }

    /**
     * $url with /{prefix}/ in front of its path. $home is the site's EN home
     * (scheme://host) used to recognise our own URLs; external, relative and
     * already-prefixed URLs come back unchanged.
     */
    public static function prefix_url(string $url, string $home, string $prefix): string
    {
        $prefix = trim($prefix, '/');
        if ($prefix === '') { return $url; }
        $host = wp_parse_url($home, PHP_URL_HOST);
        if (!$host) { return $url; }
        $parts = wp_parse_url(trim($url));
        if (empty($parts['host']) || strcasecmp($parts['host'], $host) !== 0) {
            return $url; // external or non-absolute: untouched
        }
        $path = $parts['path'] ?? '/';
        if ($path === '') { $path = '/'; }
        if ($path === '/' . $prefix || strpos($path, '/' . $prefix . '/') === 0) {
            return $url; // already prefixed
        }
        $new_path = ($path === '/') ? '/' . $prefix . '/' : '/' . $prefix . $path;
        $q = isset($parts['query']) ? '?' . $parts['query'] : '';
        $port = isset($parts['port']) ? ':' . (int)$parts['port'] : '';
        return ($parts['scheme'] ?? 'https') . '://' . $host . $port . $new_path . $q;
    }
}
