<?php
/**
 * TradeGear — URL router (pure functions + thin WP glue in the loader).
 *
 * No WordPress rewrite rules: at muplugins_loaded the REQUEST_URI is
 * physically stripped of its /{prefix}/ segment, so core + plugins + cache
 * all see (and cache) the English URL. Only when the gate says translate do
 * we re-prefix outbound redirects and links.
 */

if (!defined('ABSPATH')) { exit; }
if (!defined('TRADEGEAR_LOADED')) { header('HTTP/1.1 403 Forbidden'); exit; }

class TradeGear_Router
{
    /**
     * Pure: match a request path against the enabled language prefixes.
     * Returns ['lang' =>, 'prefix' =>, 'path' => unprefixed path] or null.
     */
    public static function match(string $path, array $config): ?array
    {
        $path = '/' . ltrim($path, '/');
        if ($path === '/' || $path === '') { return null; } // '/' is never a language
        foreach ((array)($config['prefix_map'] ?? []) as $lang => $prefix) {
            $prefix = trim((string)$prefix, '/');
            if ($prefix === '') { continue; }
            // Only match ENABLED languages (a disabled language's prefix is
            // not ours to serve — e.g. Weglot still owns /es/ pre-cutover).
            $meta = (array)($config['languages'][$lang] ?? []);
            if (empty($meta['enabled'])) { continue; }
            if ($path === '/' . $prefix) {
                return ['lang' => (string)$lang, 'prefix' => $prefix, 'path' => '/'];
            }
            if (strpos($path, '/' . $prefix . '/') === 0) {
                $rest = substr($path, strlen($prefix) + 1);
                return ['lang' => (string)$lang, 'prefix' => $prefix, 'path' => '/' . ltrim($rest, '/')];
            }
        }
        return null;
    }

    /**
     * Pure: wp_redirect filter — re-add the language prefix to same-host
     * redirect targets so a translated visitor stays in their language.
     */
    public static function prefix_redirect(string $location, array $matched, array $config): string
    {
        if ($matched === null || empty($matched['lang'])) { return $location; }
        $prefix = trim((string)($matched['prefix'] ?? ''), '/');
        if ($prefix === '') { return $location; }

        $parts = wp_parse_url($location);
        if (isset($parts['host'])) {
            // Absolute URL: only prefix redirects to this site (same host and port).
            $home_authority = TradeGear_Rewriter::authority(wp_parse_url((string)($config['home'] ?? '')));
            if ($home_authority === '' || TradeGear_Rewriter::authority($parts) !== $home_authority) {
                return $location;
            }
        }
        // Relative path (most WP redirects): '/x' -> '/{prefix}/x'
        $path = ($parts['path'] ?? '');
        $query = isset($parts['query']) ? '?' . $parts['query'] : '';
        if ($path !== '' && $path[0] === '/') {
            if ($path === '/' . $prefix || strpos($path, '/' . $prefix . '/') === 0) {
                return $location; // already prefixed
            }
            // Whole segments, as for links: a substring match kept a redirect to
            // /products/bird-feeder/ in English under the 'feed' exclusion.
            if (TradeGear_Rewriter::served_as_file($path)
                || TradeGear_Rewriter::path_excluded($path, (array)($config['link_exclusions'] ?? []))) { return $location; }
            if (isset($parts['host'])) {
                return $parts['scheme'] . '://' . TradeGear_Rewriter::authority($parts) . '/' . $prefix . $path . $query;
            }
            return '/' . $prefix . $path . $query;
        }
        return $location;
    }

    /**
     * Pure: the tradegear_lang cookie value to set for a translated request, or null.
     * SameSite=Lax, path /, 30 days — set ONLY when the gate says translate
     * (never on passthrough), so no cookie is ever written for EN traffic.
     */
    public static function lang_cookie(string $lang, string $existing_cookie): ?array
    {
        if ($lang === '') { return null; }
        if (hash_equals($lang, $existing_cookie)) { return null; } // unchanged
        return [
            'name'     => 'tradegear_lang',
            'value'    => $lang,
            'expires'  => time() + 30 * 86400,
            'path'     => '/',
            'httponly' => false,
            'samesite' => 'Lax',
        ];
    }

    /**
     * Pure: language for an AJAX fragment request — the page that fired it
     * (its Referer) decides; the remembered language only when there is no
     * Referer at all. A source-language page's Referer means the source
     * language even for a visitor who once chose Spanish, or the English
     * page's mini-cart would be refreshed in Spanish.
     */
    public static function ajax_language(string $referer, string $cookie_lang, string $cookie_path, array $config): array
    {
        $path = (string)(wp_parse_url($referer, PHP_URL_PATH) ?: '');
        $m = self::match($path, $config);
        if ($m !== null) { return [$m['lang'], $m['path']]; }
        if ($referer !== '') { return ['', '/' . ltrim($path, '/')]; }
        if ($cookie_lang !== '' && in_array($cookie_lang, TradeGear_Config::enabled_languages($config), true)) {
            return [$cookie_lang, '/' . ltrim($cookie_path, '/')];
        }
        return ['', ''];
    }
}