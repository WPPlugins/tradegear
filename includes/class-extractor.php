<?php
/**
 * TradeGear — segment utilities + HTML extractor.
 *
 * THE CONTRACT (must match the Python engine byte-for-byte):
 *   normalise(s) = NFC, collapse every run of (ASCII whitespace + U+00A0)
 *                  to a single ASCII space, trim.
 *   hash(s)      = sha256( "en\x1f" . normalise(s) )  (hex; lang_from is always 'en')
 *
 * Byte-identity architecture: DOMDocument is a READ-ONLY analysis pass that
 * enumerates segments and locates each one's RAW byte span in the original
 * buffer. The document is never reserialized; swaps replace exact recorded
 * spans, so with zero translations the body is byte-identical to the input.
 *
 * Locating is entity-tolerant: a segment's source is textContent-level
 * (entities decoded), while the raw document may encode it as `&amp;`,
 * `&#038;`, `&ldquo;`, `&nbsp;`, … so the locator matches an alternation of
 * the known encodings. Scoped locates (title / meta / attributes / JSON)
 * include their surrounding markup in the pattern so a value can never be
 * matched in the wrong context. If a segment cannot be located it is kept
 * (still queued for the engine) but flagged unlocatable and never swapped.
 */

if (!defined('ABSPATH')) { exit; }
if (!defined('TRADEGEAR_LOADED')) { header('HTTP/1.1 403 Forbidden'); exit; }

if (!function_exists('tradegear_normalise')) {
    function tradegear_normalise(string $s): string
    {
        if (class_exists('Normalizer') && function_exists('normalizer_normalize')) {
            $n = Normalizer::normalize($s, Normalizer::FORM_C);
            if (is_string($n)) { $s = $n; }
        }
        // ASCII whitespace + U+00A0 NBSP collapse to one ASCII space.
        $s = preg_replace('/[ \t\r\n\f\v\x0B\x{00A0}]+/u', ' ', $s);
        return trim((string)$s);
    }
}

if (!function_exists('tradegear_hash')) {
    function tradegear_hash(string $source): string
    {
        return hash('sha256', "en\x1f" . tradegear_normalise($source));
    }
}

if (!function_exists('tradegear_trivial')) {
    /** Skip empty / ≤1-char / numeric-punctuation-currency-only strings. */
    function tradegear_trivial(string $source): bool
    {
        $t = trim($source);
        if ($t === '' || mb_strlen($t) <= 1) { return true; }
        if (preg_match('/^[\p{Nd}\p{P}\p{Sc}\s]+$/u', $t)) { return true; }
        return false;
    }
}

if (!function_exists('tradegear_is_price')) {
    /**
     * True for price-only strings: numbers with separators/ranges plus
     * currency tokens ("CHF18.00", "CHF18.00 – CHF30.00", "18,50"). These
     * must NEVER reach the model — it translates the currency ("CHF" ->
     * "francos") or drops the number outright (engine rejection
     * `numbers:18.00`). The digits stay digit-shaped in every language.
     */
    function tradegear_is_price(string $source): bool
    {
        $t = preg_replace('/[\p{Nd}\s.,\'’\-–—:\/]+/u', '', $source);
        if ($t === '') { return true; } // digits/punctuation only
        return preg_match('/^(?:CHF|EUR|USD|GBP|CHFs|CHFr|Fr|€|\$|£|fr\.?)$/iu', $t) === 1
            || preg_match('/^(?:CHF|EUR|USD|GBP|CHFr|Fr|€|\$|£)+$/iu', $t) === 1;
    }
}

if (!function_exists('tradegear_is_slug')) {
    /**
     * True for machine identifiers: WP slugs, filenames, CSS classes —
     * hyphen/underscore/dot-joined tokens without whitespace ("vg-bakery",
     * "product-photo-2024.jpg", "escargot-du-mont-d-or-8x2Kf9"). The model
     * happily translates inside them ("vg-bakery" -> "vg-panadería"),
     * corrupting slugs; a lone word without a separator ("Weight") is real
     * UI text and must stay translatable.
     */
    function tradegear_is_slug(string $source): bool
    {
        $t = trim($source);
        if ($t === '' || preg_match('/\s/u', $t)) { return false; }
        if (preg_match('/^[\p{L}\p{Nd}_.-]+$/u', $t) !== 1) { return false; }
        return preg_match('/[_.-]/', $t) === 1;
    }
}

if (!function_exists('tradegear_json_unescape')) {
    /**
     * Decode a raw JSON string VALUE (the bytes between the quotes) to its
     * real UTF-8 text. Segment sources must be the decoded meaning, not the
     * wire encoding: "é" in the source puts the model in an escaped
     * gibberish space, hashes into a space shared with nothing else, and
     * digits inside escapes ("2") trip the engine numbers validator.
     * Null when the bytes are not a valid JSON string body.
     */
    function tradegear_json_unescape(string $raw): ?string
    {
        $decoded = json_decode('"' . $raw . '"');
        return is_string($decoded) ? $decoded : null;
    }
}

if (!function_exists('tradegear_decode_entities')) {
    function tradegear_decode_entities(string $raw): string
    {
        return html_entity_decode($raw, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    }
}

if (!function_exists('tradegear_risky_map')) {
    /** Decoded char => alternation of the raw encodings seen in WP output. */
    function tradegear_risky_map(): array
    {
        static $map = null;
        if ($map === null) {
            $map = [
                '&'   => '(?:&amp;|&#0?38;|&#x0?26;|&)',
                '"'   => '(?:&quot;|&#0?34;|")',
                '\''  => '(?:&#0?39;|&apos;|\')',
                '<'   => '(?:&lt;|&#0?60;|<)',
                '>'   => '(?:&gt;|&#0?62;|>)',
                '£'   => '(?:&pound;|&#0?163;|£)',
                '€'   => '(?:&euro;|&#8364;|€)',
                '“'   => '(?:&ldquo;|&#8220;|“)',
                '”'   => '(?:&rdquo;|&#8221;|”)',
                '‘'   => '(?:&lsquo;|&#8216;|‘)',
                '’'   => '(?:&rsquo;|&#8217;|’)',
                '«'   => '(?:&laquo;|&#0?171;|«)',
                '»'   => '(?:&raquo;|&#0?187;|»)',
                '…'   => '(?:&hellip;|&#8230;|…)',
                '–'   => '(?:&ndash;|&#8211;|–)',
                '—'   => '(?:&mdash;|&#8212;|—)',
                '°'   => '(?:&deg;|&#0?176;|°)',
                '©'   => '(?:&copy;|&#0?169;|©)',
                '®'   => '(?:&reg;|&#0?174;|®)',
                '™'   => '(?:&trade;|&#8482;|™)',
                '×'   => '(?:&times;|&#0?215;|×)',
                '·'   => '(?:&middot;|&#0?183;|·)',
                "\u{00A0}" => '(?:&nbsp;|&#0?160;|\x{00A0})',
            ];
        }
        return $map;
    }
}

if (!function_exists('tradegear_has_risky_chars')) {
    function tradegear_has_risky_chars(string $s): bool
    {
        return (bool)preg_match('/[&"\'<>£€“”‘’«»…–—°©®™×·\x{00A0}]/u', $s);
    }
}

if (!function_exists('tradegear_text_pattern')) {
    /** Tolerant regex body for a decoded source string (no delimiters). */
    function tradegear_text_pattern(string $source): string
    {
        $map = tradegear_risky_map();
        $pattern = '';
        $chunk = '';
        $len = mb_strlen($source);
        for ($i = 0; $i < $len; $i++) {
            $ch = mb_substr($source, $i, 1);
            if ($ch === "\n") {
                // The HTML parser folds CRLF; the raw document may hold \r\n.
                $pattern .= preg_quote($chunk, '/');
                $chunk = '';
                $pattern .= '(?:\r\n|\n|\r)';
            } elseif (isset($map[$ch])) {
                $pattern .= preg_quote($chunk, '/') . $map[$ch];
                $chunk = '';
            } else {
                $chunk .= $ch;
            }
        }
        $pattern .= preg_quote($chunk, '/');
        return $pattern;
    }
}

if (!function_exists('tradegear_entity_tolerant_pattern')) {
    /**
     * Fully entity-tolerant pattern body: EVERY character may appear raw or
     * as a numeric entity (decimal/hex, optional leading zero); risky chars
     * keep their named-entity alternation from the risky map. This is a
     * strict SUPERSET of tradegear_text_pattern() (same risky map, same \n
     * handling, plus numeric alternations for plain chars), so its earliest
     * match is the earliest raw-or-encoded occurrence in the buffer.
     * Needed for encoders that entity-encode plain ASCII (Woodmart emits
     * the price currency as "&#67;&#72;&#70;" — the literal "CHF" then only
     * exists later in JSON-LD, and a literal-first locate would jump the
     * cursor past the entire product form).
     * Returns null for sources too long to compile safely.
     */
    function tradegear_entity_tolerant_pattern(string $source): ?string
    {
        $chars = @preg_split('//u', $source, -1, PREG_SPLIT_NO_EMPTY);
        if (!$chars || count($chars) > 2000) { return null; }
        $map = tradegear_risky_map();
        $pattern = '';
        foreach ($chars as $ch) {
            if ($ch === "\n") {
                $pattern .= '(?:\r\n|\n|\r)';
            } elseif (isset($map[$ch])) {
                $pattern .= $map[$ch];
            } else {
                $ord = mb_ord($ch);
                // (?i:) scopes case-insensitivity to the hex digits only.
                $pattern .= '(?:' . preg_quote($ch, '/')
                    . '|&#0?' . $ord . ';|(?i:&#x0?' . dechex($ord) . ';))';
            }
        }
        return $pattern;
    }
}

if (!function_exists('tradegear_inside_tag')) {
    /**
     * True when byte offset $off sits inside a raw tag definition (a "<..."
     * not yet closed by ">" at $off). Text-part locates must never land
     * there: e.g. Woodmart pf-value links carry the category name in
     * data-title="..." just before the SAME text as the visible inner
     * text, and a raw search finds the attribute first — the swap would
     * then write into the attribute and leave the visible text raw.
     * The lookback window is bounded: real tags rarely exceed it, and no
     * bracket nearby means text (or an absurd tag we accept missing).
     */
    function tradegear_inside_tag(string $html, int $off): bool
    {
        $start = max(0, $off - 2048);
        $window = (string)substr($html, $start, $off - $start);
        $lt = strrpos($window, '<');
        $gt = strrpos($window, '>');
        if ($lt === false && $gt === false) { return false; }
        return $lt !== false && ($gt === false || $lt > $gt);
    }
}

if (!function_exists('tradegear_next_char_off')) {
    /**
     * Byte offset one CHARACTER after $pos (skipped matches re-enter the
     * search there). +1 BYTE can land mid-UTF-8-character, and a /u pattern
     * at an invalid start offset then aborts with PREG_BAD_UTF8_OFFSET —
     * silently killing the whole search instead of skipping one candidate.
     */
    function tradegear_next_char_off(string $html, int $pos): int
    {
        $b = ord($html[$pos]);
        $len = ($b < 0x80) ? 1 : (($b < 0xE0) ? 2 : (($b < 0xF0) ? 3 : 4));
        return $pos + $len;
    }
}

if (!function_exists('tradegear_locate_text')) {
    /**
     * Locate the raw span of a decoded source string at/after $cursor.
     * The cursor is monotonic and segments are emitted in DOM order, so the
     * EARLIEST match at/after the cursor is the true occurrence — a literal
     * match can be the wrong one when a nearer occurrence is
     * numeric-entity-encoded (see tradegear_entity_tolerant_pattern). The tolerant
     * pattern is a strict superset of the other paths, so it decides alone
     * when it can be built; literal strpos and the risky-chars regex remain
     * as fallbacks for sources too long / not compilable.
     * Matches landing inside a raw tag definition (an attribute value) are
     * skipped (see tradegear_inside_tag).
     * @return array{off:int,len:int}|null
     */
    function tradegear_locate_text(string $html, int $cursor, string $source): ?array
    {
        $source = (string)$source;
        if ($source === '') { return null; }
        $cursor = max($cursor, 0);
        $tolerant = tradegear_entity_tolerant_pattern($source);
        if ($tolerant !== null) {
            $pattern = '/(?:' . $tolerant . ')/u';
            if (@preg_match($pattern, '') !== false) { // bad UTF-8 guard
                $off = $cursor;
                while (preg_match($pattern, $html, $m, PREG_OFFSET_CAPTURE, $off)) {
                    $pos = (int)$m[0][1];
                    if (!tradegear_inside_tag($html, $pos)) {
                        return ['off' => $pos, 'len' => strlen($m[0][0])];
                    }
                    $off = tradegear_next_char_off($html, $pos); // inside a tag: keep searching
                }
                return null; // superset missed: no path can match
            }
        }
        // Fallbacks for non-tolerable sources (too long, invalid UTF-8).
        if (!tradegear_has_risky_chars($source) && strpos($source, "\n") === false) {
            $pos = strpos($html, $source, $cursor);
            while ($pos !== false && tradegear_inside_tag($html, $pos)) {
                $pos = strpos($html, $source, tradegear_next_char_off($html, $pos)); // inside a tag: keep searching
            }
            if ($pos !== false) { return ['off' => $pos, 'len' => strlen($source)]; }
            return null;
        }
        $pattern = '/(?:' . tradegear_text_pattern($source) . ')/u';
        if (@preg_match($pattern, '') === false) { return null; } // bad UTF-8 guard
        $off = $cursor;
        while (preg_match($pattern, $html, $m, PREG_OFFSET_CAPTURE, $off)) {
            $pos = (int)$m[0][1];
            if (!tradegear_inside_tag($html, $pos)) {
                return ['off' => $pos, 'len' => strlen($m[0][0])];
            }
            $off = tradegear_next_char_off($html, $pos); // inside a tag: keep searching
        }
        return null;
    }
}

if (!function_exists('tradegear_encode_target')) {
    /**
     * Re-encode a target string for insertion where $raw_span stood, matching
     * the entity style the raw span used. $context: 'body' keeps the source's
     * style; 'attr' forces the always-safe encodings (&amp; &quot; &lt;) so a
     * translation can never break out of the attribute.
     */
    function tradegear_encode_target(string $target, string $raw_span, string $context = 'body'): string
    {
        $amp_ent  = (bool)preg_match('/&(?:amp|#0?38|#x0?26);/i', $raw_span);
        $quot_ent = (bool)preg_match('/&(?:quot|#0?34);/i', $raw_span);
        $apos_ent = (bool)preg_match('/&(?:#0?39|apos);/i', $raw_span);
        $gt_ent   = (bool)preg_match('/&(?:gt|#0?62);/i', $raw_span);
        $lt_ent   = (bool)preg_match('/&(?:lt|#0?60);/i', $raw_span) || strpos($raw_span, '<') === false && strpos($target, '<') !== false && $context === 'attr';

        $force = ($context === 'attr');
        $out = '';
        $len = mb_strlen($target);
        for ($i = 0; $i < $len; $i++) {
            $ch = mb_substr($target, $i, 1);
            if ($ch === '&') {
                $out .= ($force || $amp_ent) ? '&amp;' : '&';
            } elseif ($ch === '"') {
                $out .= ($force || $quot_ent) ? '&quot;' : '"';
            } elseif ($ch === '\'') {
                $out .= ($force || $apos_ent) ? ($apos_ent && strpos($raw_span, '&#039;') !== false ? '&#039;' : ($apos_ent ? '&apos;' : '\'')) : '\'';
            } elseif ($ch === '<') {
                $out .= ($force || $lt_ent || $context === 'attr') ? '&lt;' : '<';
            } elseif ($ch === '>') {
                $out .= ($force || $gt_ent) ? '&gt;' : '>';
            } else {
                $out .= $ch;
            }
        }
        return $out;
    }
}

if (!function_exists('tradegear_json_encode_value')) {
    /** JSON-encode a target string value, matching the block's slash style.
     *  Returns the INNER value: segment spans exclude the quotes, so the
     *  replacement must too (json_encode always adds them). */
    function tradegear_json_encode_value(string $target, bool $escape_slashes): ?string
    {
        // JSON_HEX_TAG is load-bearing: the value goes back INSIDE an inline <script>
        // (JSON-LD, or a WooCommerce i18n global). Without it a translation containing
        // "</script>" closes the element early and the rest of it is parsed as markup,
        // whenever the block writes its slashes unescaped (as Yoast's does). Translations
        // are untrusted input here, so they are escaped here, whatever the block's style.
        $flags = JSON_UNESCAPED_UNICODE | JSON_HEX_TAG;
        if (!$escape_slashes) { $flags |= JSON_UNESCAPED_SLASHES; }
        $encoded = json_encode($target, $flags);
        if (!is_string($encoded) || strlen($encoded) < 2) { return null; } // null => caller skips the swap
        return substr($encoded, 1, -1);
    }
}

/**
 * The extractor. One document-order walk; segments carry absolute raw offsets.
 */
class TradeGear_Extractor
{
    const SKIP_TAGS = ['style', 'noscript', 'code', 'pre', 'textarea', 'svg', 'iframe', 'template'];
    const INLINE_TAGS = ['a', 'strong', 'em', 'b', 'i', 'span', 'br', 'sup', 'sub', 'small'];
    const ATTR_NAMES = ['alt', 'title', 'placeholder', 'aria-label'];
    const JSONLD_KEYS = ['name', 'description', 'alternateName'];
    const TRANSLATABLE_META = ['og:title', 'og:description', 'og:site_name', 'twitter:title', 'twitter:description', 'twitter:image:alt', 'description'];
    const BLOCK_MAX_CHARS = 600;

    /** JS globals whose i18n strings are translated (plan whitelist). */
    const JS_GLOBALS = [
        'wc_add_to_cart_params'    => [],
        'wc_cart_fragments_params' => [],
        'wc_single_product_params' => [],
        'woocommerce_params'       => [],
        'wc_checkout_params'       => [],
        'wc_address_i18n_params'   => [],
        'yith_wcwl_l10n'           => ['labels', 'added_to_cart_message'],
        'qodefGlobalVars'          => [],
    ];

    /** @var string */
    private $html;
    /** @var int */
    private $cursor = 0;
    /** @var array */
    public $segments = [];

    public static function extract(string $html, array $config = []): array
    {
        $doc = new DOMDocument();
        libxml_use_internal_errors(true);
        $loaded = $doc->loadHTML(
            '<?xml encoding="UTF-8"?>' . $html,
            LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD | LIBXML_NOWARNING | LIBXML_NOERROR
        );
        if (!$loaded || !$doc->documentElement) {
            return [];
        }
        $ex = new self($html);
        // Walk EVERY top-level node, not just documentElement: AJAX fragments
        // and other HTML snippets have no single root (with NOIMPLIED the
        // first <p> becomes the document element and its siblings would be
        // silently dropped — half of the fragment never reached the engine).
        foreach ($doc->childNodes as $child) {
            $ex->walk($child, $config);
        }
        return $ex->segments;
    }

    private function __construct(string $html)
    {
        $this->html = $html;
    }

    // ---- walk ---------------------------------------------------------------

    private function walk(DOMNode $node, array $config): void
    {
        if ($node->nodeType === XML_TEXT_NODE) {
            $this->visit_text($node, $config);
            return;
        }
        if ($node->nodeType !== XML_ELEMENT_NODE) {
            return; // comments etc: never extracted
        }
        /** @var DOMElement $node */
        $tag = $node->nodeName;

        if ($tag === 'script') {
            $type = strtolower((string)$node->getAttribute('type'));
            if (strpos($type, 'ld+json') !== false) {
                $this->extract_jsonld($node->textContent);
            } else {
                $this->extract_js_globals($node->textContent);
            }
            return;
        }
        if (in_array($tag, self::SKIP_TAGS, true)) {
            return;
        }
        if ($this->is_no_translate($node, $config)) {
            return;
        }

        // Attributes sit inside the open tag: strictly before any child in
        // raw order, so locate them before descending.
        $this->visit_attributes($node);

        if ($tag === 'title') {
            // <title> handled scoped, not as a bare text node.
            foreach ($node->childNodes as $child) {
                if ($child->nodeType === XML_TEXT_NODE) {
                    $this->add_scoped_text_segment($child->textContent, 'meta', 'title');
                }
            }
            return;
        }
        if ($tag === 'meta') {
            $this->visit_meta($node);
            return;
        }

        $block = $this->try_block($node);
        if ($block !== null) {
            $this->segments[] = $block;
            return;
        }

        foreach ($node->childNodes as $child) {
            $this->walk($child, $config);
        }
    }

    private function visit_text(DOMText $node, array $config): void
    {
        $source = $node->textContent;
        if (tradegear_trivial($source) || tradegear_is_price($source)) { return; }
        $loc = tradegear_locate_text($this->html, $this->cursor, $source);
        if ($loc === null) {
            $this->segments[] = ['kind' => 'text', 'source' => $source, 'h' => tradegear_hash($source), 'off' => -1, 'len' => 0, 'parts' => null, 'tags' => null, 'meta' => ['unlocatable' => true]];
            return;
        }
        $this->cursor = $loc['off'] + $loc['len'];
        $this->segments[] = ['kind' => 'text', 'source' => $source, 'h' => tradegear_hash($source), 'off' => $loc['off'], 'len' => $loc['len'], 'parts' => null, 'tags' => null, 'meta' => []];
    }

    /**
     * Attributes sit inside the open tag: strictly before any child in raw
     * order, so locate them before descending. Several whitelisted
     * attributes can share one element (e.g. aria-label + title); they are
     * located FIRST (no cursor advance) and emitted in RAW order so an
     * earlier attribute can never strand a later one behind the cursor.
     */
    private function visit_attributes(DOMElement $el): void
    {
        $tag = $el->nodeName;
        $names = [];
        foreach (self::ATTR_NAMES as $name) {
            if ($el->hasAttribute($name)) { $names[] = $name; }
        }
        $is_button = ($tag === 'button')
            || ($tag === 'input' && in_array(strtolower((string)$el->getAttribute('type')), ['submit', 'button'], true));
        if ($is_button && $el->hasAttribute('value')) {
            $names[] = 'value';
        }
        if (!$names) { return; }

        $found = [];
        foreach ($names as $name) {
            $source = (string)$el->getAttribute($name); // entities decoded by DOM
            // Slugs and prices in title/alt are identifiers and numerals —
            // translating them corrupts the identifier ("vg-bakery" ->
            // "vg-panadería") or the currency. They stay exactly as typed.
            if (tradegear_trivial($source) || tradegear_is_slug($source) || tradegear_is_price($source)) { continue; }
            // (?<![\w-]) so data-title can never satisfy the title pattern.
            $pattern = '/(?<![\w-])' . preg_quote($name, '/') . '\s*=\s*(["\'])(' . tradegear_text_pattern($source) . ')\1/u';
            if (@preg_match($pattern, '') === false) { continue; }
            if (preg_match($pattern, $this->html, $m, PREG_OFFSET_CAPTURE, max($this->cursor, 0))) {
                $found[(int)$m[2][1]] = ['name' => $name, 'source' => $source, 'off' => (int)$m[2][1], 'len' => strlen($m[2][0])];
            } else {
                $found[] = ['name' => $name, 'source' => $source, 'off' => -1, 'len' => 0]; // unlocatable: keep order
            }
        }
        // Emit located attributes in raw order; unlocatable ones trail.
        $unlocatable = [];
        $located = [];
        foreach ($found as $f) { if ($f['off'] < 0) { $unlocatable[] = $f; } else { $located[] = $f; } }
        usort($located, function ($a, $b) { return $a['off'] <=> $b['off']; });
        foreach ($located as $f) {
            $this->cursor = $f['off'] + $f['len'] + 1; // include the closing quote
            $this->segments[] = ['kind' => 'attr', 'source' => $f['source'], 'h' => tradegear_hash($f['source']),
                'off' => $f['off'], 'len' => $f['len'], 'parts' => null, 'tags' => null,
                'meta' => ['attr' => $f['name'], 'tag' => $el->nodeName]];
        }
        foreach ($unlocatable as $f) {
            $this->segments[] = ['kind' => 'attr', 'source' => $f['source'], 'h' => tradegear_hash($f['source']),
                'off' => -1, 'len' => 0, 'parts' => null, 'tags' => null,
                'meta' => ['attr' => $f['name'], 'tag' => $el->nodeName, 'unlocatable' => true]];
        }
    }

    private function visit_meta(DOMElement $el): void
    {
        $prop = (string)$el->getAttribute('property');
        $name = (string)$el->getAttribute('name');
        $key = $prop !== '' ? $prop : $name;
        if ($key === '' || !in_array($key, self::TRANSLATABLE_META, true)) { return; }
        $source = (string)$el->getAttribute('content');
        if (tradegear_trivial($source)) { return; }
        $this->add_scoped_text_segment($source, 'meta', $key);
    }

    /**
     * Scoped locate for a decoded string that must appear in a specific
     * container: <title>…</title> or <meta … key … content="…">.
     */
    private function add_scoped_text_segment(string $source, string $kind, string $container): void
    {
        if (tradegear_trivial($source)) { return; }
        if ($container === 'title') {
            $patterns = ['/<title[^>]*>\s*(' . tradegear_text_pattern($source) . ')\s*<\/title>/u'];
        } else {
            $c = '(?:property|name)=["\']' . preg_quote($container, '/') . '["\']';
            $patterns = [
                // property/name before content
                '/<meta\b[^>]*' . $c . '[^>]*content=(["\'])(' . tradegear_text_pattern($source) . ')\1[^>]*>/u',
                // content before property/name
                '/<meta\b[^>]*content=(["\'])(' . tradegear_text_pattern($source) . ')\1[^>]*' . $c . '[^>]*>/u',
            ];
        }
        $loc = null;
        foreach ($patterns as $pattern) {
            if (@preg_match($pattern, '') === false) { return; } // malformed pattern/UTF-8
            if (preg_match($pattern, $this->html, $m, PREG_OFFSET_CAPTURE, max($this->cursor, 0))) {
                $gi = count($m) - 1; // last group = the value
                $loc = ['off' => (int)$m[$gi][1], 'len' => strlen($m[$gi][0])];
                break;
            }
        }
        if ($loc === null) {
            $this->segments[] = ['kind' => $kind, 'source' => $source, 'h' => tradegear_hash($source), 'off' => -1, 'len' => 0, 'parts' => null, 'tags' => null, 'meta' => ['key' => $container, 'unlocatable' => true]];
            return;
        }
        $this->cursor = $loc['off'] + $loc['len'];
        $this->segments[] = ['kind' => $kind, 'source' => $source, 'h' => tradegear_hash($source), 'off' => $loc['off'], 'len' => $loc['len'], 'parts' => null, 'tags' => null, 'meta' => ['key' => $container]];
    }

    // ---- inline blocks -------------------------------------------------------

    /**
     * An element whose subtree is only text nodes + inline formatting tags
     * (a strong em b i span br sup sub small) and has ≥1 child ELEMENT becomes
     * ONE segment with the tag skeleton preserved, so the model sees whole
     * sentences. Returns the segment or null (caller descends instead).
     */
    private $block_canonical = '';
    private $block_tags = [];
    private $block_parts = [];
    /** @var array|null pending text part between two tags */
    private $block_cur = null;
    /**
     * Probe cursor for block building. Locates during a (possibly aborted)
     * block attempt advance ONLY this; $cursor moves when the block is
     * committed. Without this, an aborted attempt (e.g. an svg inside the
     * subtree) burns text occurrences and cascades unlocatability.
     */
    private $block_probe = 0;

    private function try_block(DOMElement $el): ?array
    {
        if (in_array($el->nodeName, ['html', 'body', 'head'], true)) { return null; }
        $hasElement = false;
        foreach ($el->childNodes as $c) {
            if ($c->nodeType === XML_ELEMENT_NODE) {
                $hasElement = true;
                break;
            }
        }
        if (!$hasElement) { return null; }

        $this->block_canonical = '';
        $this->block_tags = [];
        $this->block_parts = [];
        $this->block_cur = null;
        $this->block_probe = $this->cursor;
        $locatable = 0;
        if (!$this->build_block_inner($el, $locatable)) {
            return null; // subtree contains non-inline markup -> descend
        }
        // The part after the last tag (may be an empty placeholder).
        $this->block_tag_flush();
        $canonical = $this->block_canonical;
        $tags = $this->block_tags;
        $parts = $this->block_parts;
        if (count($parts) !== count($tags) + 1) { return null; } // structural invariant
        // Icon clusters and empty formatting shells (<span><a><span></span></a>
        // </span> & co) have tag skeletons but only whitespace between them:
        // nothing to translate, and no raw span could ever be located for them.
        // Reject so the caller descends (nested pure-markup children yield
        // nothing either — their text nodes are all trivial).
        $block_text = '';
        foreach ($parts as $p) { $block_text .= $p['src']; }
        if (tradegear_trivial($block_text)) { return null; }
        // Price-shaped blocks (<span>CHF</span>18.00) must not reach the
        // model either: descend instead — the child text nodes are prices /
        // digits and are skipped individually.
        if (tradegear_is_price($block_text)) { return null; }
        if (mb_strlen(tradegear_normalise($canonical)) > self::BLOCK_MAX_CHARS) { return null; }
        if (tradegear_trivial($canonical)) { return null; }

        $first = PHP_INT_MAX; $last = -1;
        foreach ($parts as $p) {
            if ($p['off'] >= 0) { $first = min($first, $p['off']); $last = max($last, $p['off'] + $p['len']); }
        }

        // A block with exactly ONE non-empty text part is all wrapper: the
        // model sees tag soup around a short string and regularly drops the
        // tags, so the tag_sequence validator rejects the whole thing
        // (<a><span>À propos de nous</span></a> — 43 such rejections on one
        // page). As a plain text segment the part needs no tag validation at
        // all: same source, same swap, none of the fragility.
        $nonempty = [];
        foreach ($parts as $p) {
            if (trim($p['src']) !== '') { $nonempty[] = $p; }
        }
        if (count($nonempty) === 1) {
            $p = $nonempty[0];
            if ($last >= 0) { $this->cursor = max($this->cursor, $this->block_probe); } // commit
            $meta = ['tag' => $el->nodeName];
            if ($p['off'] < 0) { $meta['unlocatable'] = true; }
            return ['kind' => 'text', 'source' => $p['src'], 'h' => tradegear_hash($p['src']),
                'off' => $p['off'], 'len' => $p['len'],
                'parts' => null, 'tags' => null, 'meta' => $meta];
        }

        $meta = ['tag' => $el->nodeName];
        if ($last < 0) { $meta['unlocatable'] = true; }
        if ($last >= 0) { $this->cursor = max($this->cursor, $this->block_probe); } // commit
        return ['kind' => 'block', 'source' => $canonical, 'h' => tradegear_hash($canonical),
            'off' => ($last < 0) ? -1 : $first, 'len' => ($last < 0) ? 0 : ($last - $first),
            'parts' => $parts, 'tags' => $tags, 'meta' => $meta];
    }

    /** Push the pending text part (empty placeholder when tags are adjacent), then the tag. */
    private function block_tag_flush(): void
    {
        $this->block_parts[] = $this->block_cur ?? ['src' => '', 'off' => -1, 'len' => 0];
        $this->block_cur = null;
    }

    private function block_tag(string $tag): void
    {
        $this->block_tag_flush();
        $this->block_tags[] = $tag;
        $this->block_canonical .= $tag;
    }

    /**
     * Recursively build the canonical inner representation (tags without
     * attributes) and locate each text part in the raw buffer. Returns false
     * when the subtree holds markup outside the inline set.
     */
    private function build_block_inner(DOMElement $el, int &$locatable): bool
    {
        foreach ($el->childNodes as $c) {
            if ($c->nodeType === XML_TEXT_NODE) {
                $src = $c->textContent;
                $part = ['src' => $src, 'off' => -1, 'len' => 0];
                if (trim($src) !== '') {
                    // Probe cursor only: an aborted attempt must not consume
                    // the occurrence (see $block_probe).
                    $loc = tradegear_locate_text($this->html, $this->block_probe, $src);
                    if ($loc !== null) {
                        $part['off'] = $loc['off'];
                        $part['len'] = $loc['len'];
                        $this->block_probe = $loc['off'] + $loc['len'];
                        $locatable++;
                    }
                }
                if ($this->block_cur === null) {
                    $this->block_cur = $part;
                } else {
                    // Adjacent text nodes are virtually impossible (the tree
                    // builder coalesces); merge defensively, keep first span.
                    $this->block_cur['src'] .= $src;
                }
                $this->block_canonical .= $src;
            } elseif ($c->nodeType === XML_ELEMENT_NODE) {
                /** @var DOMElement $c */
                if (!in_array($c->nodeName, self::INLINE_TAGS, true)) { return false; }
                // A whitelisted attribute on this inline element must not be
                // swallowed by the block: the aria-label on the <a> inside a
                // button wrapper (<div class="wd-add-btn"><a aria-label=
                // "Add to cart: …"><span>Add to cart</span></a>) was silently
                // lost, because a committed block never walks its children.
                // Bail so the caller descends and visit_attributes() runs.
                foreach (self::ATTR_NAMES as $sd_attr) {
                    if (!$c->hasAttribute($sd_attr)) { continue; }
                    $sd_attr_src = (string)$c->getAttribute($sd_attr);
                    if (!tradegear_trivial($sd_attr_src) && !tradegear_is_slug($sd_attr_src)
                        && !tradegear_is_price($sd_attr_src)) { return false; }
                }
                if ($c->nodeName === 'br') {
                    $this->block_tag('<br>');
                    continue; // no children
                }
                $this->block_tag('<' . $c->nodeName . '>');
                if (!$this->build_block_inner($c, $locatable)) { return false; }
                $this->block_tag('</' . $c->nodeName . '>');
            } else {
                // comments etc. inside a block: bail to stay byte-safe
                return false;
            }
        }
        return true;
    }

    /**
     * Recursively build the canonical inner representation (tags without
     * attributes) and locate each text part in the raw buffer. Returns false
     * when the subtree holds markup outside the inline set.
     */

    // ---- script payloads -------------------------------------------------------

    private function extract_jsonld(string $raw): void
    {
        if (trim($raw) === '' || $raw[0] !== '{') { return; }
        $escape_slashes = strpos($raw, '\/') !== false;
        $base = $this->script_content_offset($raw);
        if ($base < 0) { return; }
        $keys = implode('|', self::JSONLD_KEYS);
        $pattern = '/(?:^|[{,])\s*"(' . $keys . ')"\s*:\s*"((?:[^"\\\\]|\\\\.)*)"/u';
        if (!preg_match_all($pattern, $raw, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE)) { return; }
        foreach ($matches as $m) {
            $key = $m[1][0];
            $value = $m[2][0];
            // Source = the DECODED value: it hashes into the same space as
            // the og:description meta of the same text (one translation,
            // reused everywhere). off/len still cover the raw escaped span;
            // tradegear_json_encode_value re-encodes on swap.
            $source = tradegear_json_unescape($value) ?? $value;
            if (tradegear_trivial($source) || tradegear_is_slug($source)) { continue; }
            $off = $base + (int)$m[2][1];
            $this->cursor = $off + strlen($value);
            $this->segments[] = ['kind' => 'jsonld', 'source' => $source, 'h' => tradegear_hash($source), 'off' => $off, 'len' => strlen($value), 'parts' => null, 'tags' => null, 'meta' => ['key' => $key, 'json_slashes' => $escape_slashes]];
        }
    }

    /**
     * Absolute offset of a script's text content within the outer document.
     * The cursor was advanced past everything before this script, so probing
     * forward from there for the script's leading bytes finds THIS script.
     */
    private function script_content_offset(string $raw): int
    {
        $needle = ltrim($raw);
        if ($needle === '') { return -1; }
        $probe = substr($needle, 0, 120);
        $pos = strpos($this->html, $probe, max($this->cursor, 0));
        if ($pos === false) { return -1; }
        // $raw may have leading whitespace the probe skipped over.
        return (int)$pos - (strlen($raw) - strlen($needle));
    }

    private function extract_js_globals(string $raw): void
    {
        $base = $this->script_content_offset($raw);
        if ($base < 0) { return; }
        foreach (self::JS_GLOBALS as $global => $extra_keys) {
            if (strpos($raw, $global) === false) { continue; }
            if (!preg_match('/\b' . preg_quote($global, '/') . '\s*=\s*\{/u', $raw, $gm, PREG_OFFSET_CAPTURE)) { continue; }
            $open = (int)$gm[0][1] + strlen($gm[0][0]) - 1; // at the '{'
            $object = self::balanced_object($raw, $open);
            if ($object === null) { continue; }
            [$obj_raw, $obj_off] = $object;
            $obj_abs = $base + $obj_off;

            // i18n_* scalar values.
            $pattern = '/"(i18n_[a-z0-9_]+)"\s*:\s*"((?:[^"\\\\]|\\\\.)*)"/u';
            $this->collect_js_values($global, $obj_raw, $obj_abs, $pattern);

            // i18n_* arrays of strings.
            $arr_pattern = '/"(i18n_[a-z0-9_]+)"\s*:\s*\[((?:\s*"(?:[^"\\\\]|\\\\.)*"\s*,?)+)\]/u';
            if (preg_match_all($arr_pattern, $obj_raw, $arrs, PREG_SET_ORDER | PREG_OFFSET_CAPTURE)) {
                foreach ($arrs as $a) {
                    $key = $a[1][0];
                    $elems_raw = $a[2][0];
                    $elems_abs = $obj_abs + (int)$a[2][1];
                    if (preg_match_all('/"((?:[^"\\\\]|\\\\.)*)"/u', $elems_raw, $elems, PREG_SET_ORDER | PREG_OFFSET_CAPTURE)) {
                        foreach ($elems as $e) {
                            $value = $e[1][0];
                            if (tradegear_trivial($value)) { continue; }
                            $this->add_js_segment($global, $key, $value, $elems_abs + (int)$e[1][1]);
                        }
                    }
                }
            }

            // Per-global extra keys (yith labels.* and added_to_cart_message).
            foreach ($extra_keys as $extra) {
                if ($extra === 'labels') {
                    if (preg_match('/"labels"\s*:\s*\{/u', $obj_raw, $lm, PREG_OFFSET_CAPTURE)) {
                        $lopen = (int)$lm[0][1] + strlen($lm[0][0]) - 1;
                        $labels = self::balanced_object($obj_raw, $lopen);
                        if ($labels !== null) {
                            $this->collect_js_values($global, $labels[0], $obj_abs + $labels[1], '/"([a-z0-9_]+)"\s*:\s*"((?:[^"\\\\]|\\\\.)*)"/u');
                        }
                    }
                } elseif (preg_match('/"' . preg_quote($extra, '/') . '"\s*:\s*"((?:[^"\\\\]|\\\\.)*)"/u', $obj_raw, $em, PREG_OFFSET_CAPTURE)
                    && !tradegear_trivial($em[1][0])) {
                    $this->add_js_segment($global, $extra, $em[1][0], $obj_abs + (int)$em[1][1]);
                }
            }
        }
    }

    private function collect_js_values(string $global, string $obj_raw, int $obj_abs, string $pattern): void
    {
        if (!preg_match_all($pattern, $obj_raw, $ms, PREG_SET_ORDER | PREG_OFFSET_CAPTURE)) { return; }
        foreach ($ms as $m) {
            $key = $m[1][0];
            $value = $m[2][0];
            if (tradegear_trivial($value)) { continue; }
            $this->add_js_segment($global, $key, $value, $obj_abs + (int)$m[2][1]);
        }
    }

    private function add_js_segment(string $global, string $key, string $raw_value, int $abs_off): void
    {
        if ($abs_off <= 0) { return; }
        // Source = the decoded value (same reasoning as extract_jsonld);
        // the raw escaped span is what gets swapped via tradegear_json_encode_value.
        $source = tradegear_json_unescape($raw_value) ?? $raw_value;
        if (tradegear_trivial($source) || tradegear_is_slug($source)) { return; }
        // Only queue/swap values we can find in the outer document (offsets
        // are absolute already); advance the cursor past this value.
        $this->cursor = max($this->cursor, $abs_off + strlen($raw_value));
        $this->segments[] = ['kind' => 'js_i18n', 'source' => $source, 'h' => tradegear_hash($source), 'off' => $abs_off, 'len' => strlen($raw_value), 'parts' => null, 'tags' => null, 'meta' => ['global' => $global, 'key' => $key, 'json_slashes' => true]];
    }

    /**
     * From the position of an opening brace, scan to its balanced close,
     * respecting string literals. Returns [substring, offset] or null.
     */
    public static function balanced_object(string $s, int $open): ?array
    {
        $len = strlen($s);
        $depth = 0;
        $in_str = false;
        for ($i = $open; $i < $len; $i++) {
            $ch = $s[$i];
            if ($in_str) {
                if ($ch === '\\') { $i++; continue; }
                if ($ch === '"') { $in_str = false; }
                continue;
            }
            if ($ch === '"') { $in_str = true; }
            elseif ($ch === '{') { $depth++; }
            elseif ($ch === '}') {
                $depth--;
                if ($depth === 0) {
                    return [substr($s, $open, $i - $open + 1), $open];
                }
            }
        }
        return null;
    }

    // ---- skip rules ------------------------------------------------------------

    private function is_no_translate(DOMElement $el, array $config): bool
    {
        if (strtolower((string)$el->getAttribute('translate')) === 'no') { return true; }
        if ($el->hasAttribute('data-wg-notranslate') || $el->hasAttribute('data-sd-notranslate')) { return true; }
        $class = ' ' . strtolower((string)$el->getAttribute('class')) . ' ';
        if (strpos($class, ' notranslate ') !== false || strpos($class, ' wg-notranslate ') !== false) { return true; }
        foreach ((array)($config['no_translate_selectors'] ?? []) as $selector) {
            $selector = trim((string)$selector);
            if ($selector === '') { continue; }
            if ($selector[0] === '.') {
                if (strpos($class, ' ' . strtolower(substr($selector, 1)) . ' ') !== false) { return true; }
            } elseif ($selector[0] === '[' && substr($selector, -1) === ']') {
                if ($el->hasAttribute(substr($selector, 1, -1))) { return true; }
            }
        }
        return false;
    }
}