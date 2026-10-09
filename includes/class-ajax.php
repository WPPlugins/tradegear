<?php
/**
 * TradeGear — AJAX fragment translation (pure).
 *
 * WooCommerce hands over the HTML its AJAX responses carry as values: the cart
 * fragments (selector => HTML) through its fragment filters, and the printed
 * notices. Each string runs through the segment mini-pipeline; anything that is
 * not a non-empty string is left as it is — never break a customer's cart.
 */

if (!defined('ABSPATH')) { exit; }
if (!defined('TRADEGEAR_LOADED')) { header('HTTP/1.1 403 Forbidden'); exit; }

class TradeGear_Ajax
{
    /** The pieces worth translating: non-empty strings, keys kept. */
    public static function pieces(array $values): array
    {
        $pieces = [];
        foreach ($values as $key => $value) {
            if (is_string($value) && $value !== '') { $pieces[$key] = $value; }
        }
        return $pieces;
    }

    /**
     * @param array $pieces key => HTML (see pieces())
     * @param array $ctx    lang, translations (hash => ['target','status']), config
     * @return array the same keys, each value translated where the store has it
     */
    public static function translate_pieces(array $pieces, array $ctx): array
    {
        $translations = (array)($ctx['translations'] ?? []);
        $config = (array)($ctx['config'] ?? []);
        foreach ($pieces as $key => $html) {
            $pieces[$key] = self::translate_html($html, $translations, $config);
        }
        return $pieces;
    }

    /** The segments of every piece, as translate_html sees them (one entry per hash). */
    public static function segments(array $pieces, array $config): array
    {
        $segments = [];
        foreach ($pieces as $html) {
            foreach (TradeGear_Extractor::extract($html, $config) as $seg) { $segments[$seg['h']] = $seg; }
        }
        return array_values($segments);
    }

    /**
     * Segments with nothing servable yet, in the shape the lookup sends. A fragment's text is
     * often part of a larger block on the page itself (Woodmart's cart count sits inside the
     * cart link), so it has no translation of its own until it is asked for.
     */
    public static function misses(array $segments, array $translations): array
    {
        $misses = [];
        foreach ($segments as $seg) {
            $entry = $translations[$seg['h']] ?? null;
            $status = is_array($entry) ? (string)($entry['status'] ?? '') : '';
            if ($status === 'rejected') { continue; }
            if (is_array($entry) && in_array($status, TradeGear_Buffer::SERVE_STATUSES, true)
                && is_string($entry['target'] ?? null) && $entry['target'] !== '') { continue; }
            $misses[] = ['h' => $seg['h'], 's' => mb_substr($seg['source'], 0, 2000), 'kind' => $seg['kind']];
        }
        return $misses;
    }

    /** The mini-pipeline: extract, keep only segments we have targets for, swap. */
    public static function translate_html(string $html, array $translations, array $config): string
    {
        $segments = TradeGear_Extractor::extract($html, $config);
        if (!$segments) { return $html; }
        $swappable = [];
        foreach ($segments as $seg) {
            $entry = $translations[$seg['h']] ?? null;
            if (is_array($entry)
                && in_array((string)($entry['status'] ?? ''), TradeGear_Buffer::SERVE_STATUSES, true)
                && is_string($entry['target'] ?? null) && $entry['target'] !== '') {
                $seg['target'] = $entry['target'];
                $swappable[] = $seg;
            }
        }
        if (!$swappable) { return $html; }
        return TradeGear_Buffer::apply($html, $swappable, false);
    }
}