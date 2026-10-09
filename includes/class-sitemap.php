<?php
/**
 * TradeGear — XML sitemap rewriting (pure functions).
 *
 * A sitemap request for a translated language gets the SAME sitemap with
 * every <loc> prefixed with /{prefix}/ (the pages exist at those URLs), and
 * <lastmod> left untouched. WordPress's sitemaps hand over each entry through
 * their wp_sitemaps_*_entry filters; only same-host absolute URLs are rewritten.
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

    /** A sitemap entry with its 'loc' prefixed (see prefix_url); anything else unchanged. */
    public static function prefix_entry($entry, string $home, string $prefix)
    {
        if (!is_array($entry) || !isset($entry['loc']) || !is_string($entry['loc'])) { return $entry; }
        $entry['loc'] = self::prefix_url($entry['loc'], $home, $prefix);
        return $entry;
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
        return ($parts['scheme'] ?? 'https') . '://' . $host . $new_path . $q;
    }
}
