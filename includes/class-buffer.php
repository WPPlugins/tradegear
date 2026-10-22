<?php
/**
 * TradeGear — output-buffer pipeline.
 *
 * TradeGear_Buffer::process() is the pure core the WordPress glue calls from
 * WordPress's template output buffer (the wp_template_enhancement_output_buffer
 * filter): extract segments, look up targets, swap recorded spans
 * (descending offsets, so earlier spans stay valid), then run the SEO
 * rewrites. With an empty translation map the BODY comes out byte-identical
 * to the input; only the head/SEO cluster (html lang, canonical, hreflang,
 * og:url/og:locale, robots meta, switcher) may differ — exactly the cluster
 * the Phase 0 identity gate normalises.
 */

if (!defined('ABSPATH')) { exit; }
if (!defined('TRADEGEAR_LOADED')) { header('HTTP/1.1 403 Forbidden'); exit; }

class TradeGear_Buffer
{
    const SERVE_STATUSES = ['machine', 'reviewed', 'imported'];

    /**
     * @param string $html raw English buffer
     * @param array  $ctx  keys: lang, mode, url (current prefixed URL), home,
     *                     prefix, url_unprefixed (path+query of the EN page),
     *                     indexable, debug, translations
     *                     (hash => ['target'=>, 'status'=>]), languages, config
     * @return array{html:string, misses:array, stats:array, headers:array}
     */
    public static function process(string $html, array $ctx): array
    {
        $t0 = microtime(true);
        $stats = ['segments' => 0, 'hits' => 0, 'misses' => 0, 'rejected' => 0, 'unlocatable' => 0];

        // Segments may be precomputed by the caller (it needs the hashes for
        // the store lookup before deciding anything) — never extract twice.
        $segments = isset($ctx['segments']) && is_array($ctx['segments'])
            ? $ctx['segments']
            : TradeGear_Extractor::extract($html, (array)($ctx['config'] ?? []));
        $stats['segments'] = count($segments);

        $translations = (array)($ctx['translations'] ?? []);
        $swappable = [];
        $misses = [];
        foreach ($segments as $seg) {
            $entry = $translations[$seg['h']] ?? null;
            $status = is_array($entry) ? (string)($entry['status'] ?? '') : '';
            $target = is_array($entry) ? ($entry['target'] ?? null) : null;
            if ($entry !== null && in_array($status, self::SERVE_STATUSES, true)
                && is_string($target) && $target !== '') {
                $seg['target'] = $target;
                $swappable[] = $seg;
                $stats['hits']++;
            } else {
                if ($status === 'rejected') {
                    $stats['rejected']++;
                } else {
                    $stats['misses']++;
                    $misses[] = ['h' => $seg['h'], 's' => mb_substr($seg['source'], 0, 2000), 'kind' => $seg['kind']];
                }
                if (!empty($seg['meta']['unlocatable'])) { $stats['unlocatable']++; }
            }
        }

        $debug = !empty($ctx['debug']);
        // Measure actual translation edits before SEO, the switcher or debug wrappers.
        $plain = self::apply($html, $swappable, false);
        $stats['translated'] = $plain !== $html;
        $out = $debug ? self::apply($html, $swappable, true) : $plain;

        $out = TradeGear_Rewriter::rewrite_html_tag($out, (string)$ctx['lang']);
        // Insert (not just rewrite) the canonical in live mode: without an
        // SEO plugin a translated page carries no canonical at all.
        $out = TradeGear_Rewriter::rewrite_canonical(
            $out, (string)$ctx['url'],
            (($ctx['mode'] ?? '') === 'live')
        );
        $out = TradeGear_Rewriter::rewrite_hreflang($out, $ctx);
        $out = TradeGear_Rewriter::rewrite_og($out, $ctx);
        $out = TradeGear_Rewriter::prefix_links($out, $ctx);
        $out = TradeGear_Rewriter::inject_switcher($out, $ctx);
        $noindex = (($ctx['mode'] ?? '') === 'test') || empty($ctx['indexable']);
        if ($noindex) {
            $out = TradeGear_Rewriter::inject_noindex($out);
        }

        $result = self::result($out, $misses, $stats, $t0, $ctx, $noindex);
        if ($debug) {
            $result['headers']['X-SD-Translate'] = sprintf(
                'mode=%s; lang=%s; segments=%d; hits=%d; misses=%d; rejected=%d; unlocatable=%d',
                $ctx['mode'] ?? '?', $ctx['lang'] ?? '?',
                $stats['segments'], $stats['hits'], $stats['misses'], $stats['rejected'], $stats['unlocatable']
            );
        }
        return $result;
    }

    private static function result(string $html, array $misses, array $stats, float $t0, array $ctx, bool $noindex): array
    {
        $headers = [
            'Server-Timing' => 'sdtr;dur=' . round((microtime(true) - $t0) * 1000, 1),
        ];
        if (($ctx['mode'] ?? '') === 'test') {
            foreach (TradeGear_Gate::test_headers() as $k => $v) { $headers[$k] = $v; }
        }
        if ($noindex && ($ctx['mode'] ?? '') !== 'test') {
            $headers['X-Robots-Tag'] = 'noindex';
        }
        if ($misses && ($ctx['mode'] ?? '') === 'live') {
            // Still partly English: never stored by a shared cache, so the translated page
            // is what gets cached once it is complete (WordPress's own no-cache set).
            $headers['Cache-Control'] = 'no-cache, must-revalidate, max-age=0, no-store, private';
            $headers['X-LiteSpeed-Cache-Control'] = 'no-cache';
        }
        return ['html' => $html, 'misses' => $misses, 'stats' => $stats, 'headers' => $headers];
    }

    /**
     * Swap translations into the raw buffer at the spans recorded during
     * extraction. Replacements are applied at descending offsets; overlaps
     * (a defensive impossibility) are skipped.
     */
    public static function apply(string $html, array $swappable, bool $debug): string
    {
        $replacements = [];
        foreach ($swappable as $seg) {
            $target = (string)$seg['target'];
            $kind = $seg['kind'];
            if ($seg['off'] < 0) { continue; } // unlocatable: never swap

            if ($kind === 'block') {
                $block_reps = self::block_replacements($html, $seg, $target);
                if ($block_reps === null) { continue; }
                if ($debug) {
                    // Wrap the whole block region: parts are inside it, so
                    // build the region content first, then make one atomic
                    // replacement.
                    $region = self::apply_replacements(substr($html, $seg['off'], $seg['len']), self::relativize($block_reps, $seg['off']));
                    $replacements[] = [
                        'off' => $seg['off'], 'len' => $seg['len'],
                        'text' => self::debug_wrap($region, $seg['h'], 'hit'),
                    ];
                } else {
                    foreach ($block_reps as $r) { $replacements[] = $r; }
                }
                continue;
            }

            $raw_span = substr($html, $seg['off'], $seg['len']);
            if ($kind === 'attr' || $kind === 'meta') {
                $rep = tradegear_encode_target($target, $raw_span, 'attr');
            } elseif ($kind === 'jsonld' || $kind === 'js_i18n') {
                $rep = tradegear_json_encode_value($target, (bool)($seg['meta']['json_slashes'] ?? false));
                if ($rep === null) { continue; }
            } else {
                $rep = tradegear_encode_target($target, $raw_span, 'body');
            }
            if ($debug && ($kind === 'text')) {
                $rep = self::debug_wrap($rep, $seg['h'], 'hit');
            }
            $replacements[] = ['off' => $seg['off'], 'len' => $seg['len'], 'text' => $rep];
        }
        return self::apply_replacements($html, $replacements);
    }

    private static function debug_wrap(string $inner, string $hash, string $status): string
    {
        return '<sd-seg data-sd-seg="' . substr($hash, 0, 8) . '" data-sd-status="' . $status . '">' . $inner . '</sd-seg>';
    }

    /** @param array $reps ['off','len','text'] sorted descending by off */
    public static function apply_replacements(string $html, array $reps): string
    {
        usort($reps, function ($a, $b) { return $b['off'] <=> $a['off']; });
        $applied_to = PHP_INT_MAX;
        foreach ($reps as $r) {
            if ($r['off'] < 0) { continue; }
            if ($r['off'] + $r['len'] > $applied_to) { continue; } // overlap guard
            $html = substr_replace($html, (string)$r['text'], (int)$r['off'], (int)$r['len']);
            $applied_to = $r['off'];
        }
        return $html;
    }

    private static function relativize(array $reps, int $base): array
    {
        $out = [];
        foreach ($reps as $r) {
            $out[] = ['off' => $r['off'] - $base, 'len' => $r['len'], 'text' => $r['text']];
        }
        return $out;
    }

    /**
     * A block segment is swapped part-for-part: the raw inline TAGS are kept
     * byte-for-byte (attributes, classes, links survive) and only the text
     * between them is replaced, aligned by the tag skeleton. Returns the list
     * of part replacements, or null when the target's tag sequence does not
     * match the source's (engine-side validation failure) — the whole block
     * is then left untranslated.
     */
    public static function block_replacements(string $html, array $seg, string $target): ?array
    {
        $split = self::split_block_target($target, (array)$seg['tags']);
        if ($split === null) { return null; }
        $parts = (array)$seg['parts'];
        if (count($parts) !== count($split)) { return null; }
        $reps = [];
        foreach ($parts as $i => $part) {
            if ($part['off'] < 0) { continue; }               // empty/whitespace part: raw stays
            $tp = $split[$i];
            if ($tp === $part['src']) { continue; }           // unchanged
            $raw_span = substr($html, $part['off'], $part['len']);
            $reps[] = ['off' => (int)$part['off'], 'len' => (int)$part['len'], 'text' => tradegear_encode_target($tp, $raw_span, 'body')];
        }
        return $reps;
    }

    /**
     * Split a block target into its text parts using the EXPECTED ordered tag
     * sequence. Returns the parts (count = tags + 1, empties included) or
     * null on any tag mismatch.
     */
    public static function split_block_target(string $target, array $tags): ?array
    {
        $names = [];
        foreach ($tags as $t) { $names[] = preg_quote(trim($t, '</>'), '/'); }
        $alt = implode('|', array_values(array_unique($names)));
        $tag_re = '/<(\/?)(' . $alt . ')(?:\s[^>]*)?\/?>/u';
        if (!preg_match_all($tag_re, $target, $m, PREG_SET_ORDER | PREG_OFFSET_CAPTURE)) {
            return null;
        }
        if (count($m) !== count($tags)) { return null; }
        $parts = [];
        $pos = 0;
        foreach ($m as $i => $tm) {
            $expected = $tags[$i];
            $expected_name = trim($expected, '</>');
            $is_close_expected = (substr($expected, 0, 2) === '</');
            $tag_name = $tm[2][0];
            $is_close = ($tm[1][0] === '/');
            if (mb_strtolower($tag_name) !== mb_strtolower($expected_name)) { return null; }
            if ($expected_name === 'br') {
                if ($is_close) { return null; } // </br> is never expected
            } elseif ($is_close !== $is_close_expected) {
                return null;
            }
            $part = substr($target, $pos, (int)$tm[0][1] - $pos);
            // Markup the skeleton did not account for must never slip into a
            // part as pseudo-text (it would be injected into the page).
            if (strpos($part, '<') !== false) { return null; }
            $parts[] = $part;
            $pos = (int)$tm[0][1] + strlen($tm[0][0]);
        }
        $tail = substr($target, $pos);
        if (strpos($tail, '<') !== false) { return null; }
        $parts[] = $tail;
        return $parts;
    }
}