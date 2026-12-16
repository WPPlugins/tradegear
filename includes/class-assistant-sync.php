<?php
/**
 * Background knowledge synchronization: this shop's published pages and public
 * catalogue, pushed OUTWARD to the assistant. The assistant runs in the cloud
 * and cannot reach a shop on a private or .local host, so WordPress initiates.
 *
 * One rule shapes everything here: every push is the COMPLETE public snapshot.
 * An update is a changed document and a removal is an absent one, so a trashed
 * product, an unpublished page or a hook that never fired are all healed by the
 * next run. There is no delete call that could be missed. The assistant only
 * re-embeds documents whose text actually changed, so a full push is cheap.
 *
 * The credential is the site's SYNCHRONIZATION key: it can write knowledge and
 * nothing else. The administrator key never belongs on WordPress.
 */
if (!defined('ABSPATH')) { exit; }
if (!defined('TRADEGEAR_LOADED')) { exit; }

class TradeGear_Assistant_Sync
{
    const OPTION = 'sd_translate_assistant_sync';
    const STATUS = 'sd_translate_assistant_sync_status';
    const LOCK = 'sd_translate_assistant_sync_lock';
    const BUILD = 'sd_translate_assistant_sync_build';
    const HOOK = 'tradegear_assistant_sync';
    const HOOK_RECONCILE = 'tradegear_assistant_sync_reconcile';

    /** Many edits in a row (a bulk price change, an order burst moving stock) become one push. */
    const DEBOUNCE = 120;
    const RETRY = 900;
    const LOCK_STALE = 600;
    /**
     * How long one run may spend READING the shop before it saves its place and lets the next
     * tick carry on. A catalogue of a few thousand products does not fit in one PHP request,
     * and a run that died on the last page used to throw away everything it had read.
     */
    const BUILD_SECONDS = 20;
    /** A half-finished build older than this describes a shop that has moved on. Start again. */
    const BUILD_MAX_AGE = 3600;
    /** The assistant's contract: 8,000 characters a document, 1,000,000 a snapshot. */
    const MAX_TEXT = 8000;
    const CHUNK = 7500;
    const MAX_TITLE = 250;
    /** Enough to describe a size/colour matrix; past this the snapshot is mostly one product. */
    const MAX_VARIATIONS = 40;
    const MAX_CHARS = 1000000;
    /** Leftovers of a theme demo or an unapproved draft must never become an answer. */
    const DRAFT_MARKERS = ['lorem ipsum', 'xtemos.mail', 'modèle à faire valider'];

    public static function config(): array
    {
        $saved = get_option(self::OPTION, []);
        $cfg = array_merge(['enabled' => false, 'sync_key' => '', 'products' => true, 'pages' => true, 'exclude_page_ids' => []],
            is_array($saved) ? $saved : []);
        $sync_key = TradeGear_Config::constant_value('ASSISTANT_SYNC_KEY', ['SD_']);
        if ($sync_key !== null) { $cfg['sync_key'] = (string)$sync_key; }
        $cfg['exclude_page_ids'] = array_values(array_unique(array_filter(array_map('intval', (array)$cfg['exclude_page_ids']),
            function ($id) { return $id > 0; })));
        return $cfg;
    }

    /** The API URL and site ID are the assistant's own settings: one registration, one place to type it. */
    public static function configured(array $cfg): bool
    {
        $assistant = TradeGear_Assistant::config();
        return !empty($cfg['enabled']) && strlen((string)$cfg['sync_key']) >= 32
            && strpos((string)$assistant['api_url'], 'https://') === 0 && TradeGear_Assistant::origin((string)$assistant['api_url']) !== ''
            && preg_match('/^[a-zA-Z0-9_-]{1,80}$/D', (string)$assistant['site_id']);
    }

    /** Everything but the switch: this website can reach its assistant with its own key. */
    public static function connected(array $cfg): bool
    {
        return self::configured(array_merge($cfg, ['enabled' => true]));
    }

    /**
     * Business knowledge is switched off, and the assistant may still hold what it was given.
     *
     * Switching the feature off withdraws the knowledge, as the privacy policy says (it is kept
     * "until ... you switch the feature off"), not only the updates: so the next run sends the
     * same explicit empty snapshot as switching every source off, once, and keeps trying until
     * the assistant takes it. A website that never sent anything owes nothing and sends nothing.
     */
    public static function owes_clear(array $cfg, array $status): bool
    {
        if (!empty($cfg['enabled']) || !self::connected($cfg)) { return false; }
        $hash = (string)$status['hash'];
        return ($hash !== '' && $hash !== self::cleared_hash()) || (int)$status['documents'] > 0;
    }

    /** What the assistant holds once it has been told to forget everything. */
    private static function cleared_hash(): string
    {
        return hash('sha256', (string)wp_json_encode(['documents' => []]));
    }

    public static function register(): void
    {
        add_action(self::HOOK, [self::class, 'run']);
        add_action(self::HOOK_RECONCILE, [self::class, 'run']);
        // Config-file/automated installs must start syncing without an admin visit.
        add_action('init', [self::class, 'ensure_schedule']);
        add_action('admin_post_tradegear_assistant_sync_save', [self::class, 'save_settings']);

        // Pages and products: created, edited, published, unpublished, trashed, deleted.
        add_action('save_post', [self::class, 'on_post'], 20, 1);
        add_action('transition_post_status', [self::class, 'on_transition'], 20, 3);
        add_action('before_delete_post', [self::class, 'on_post'], 20, 1);
        // WooCommerce writes that do not pass through save_post (REST, imports, stock from orders).
        foreach (['woocommerce_new_product', 'woocommerce_update_product', 'woocommerce_trash_product',
                  'woocommerce_delete_product', 'woocommerce_product_set_stock_status',
                  'woocommerce_variation_set_stock_status', 'woocommerce_product_set_visibility'] as $hook) {
            add_action($hook, [self::class, 'mark_dirty'], 20, 0);
        }
    }

    // ---- change detection ------------------------------------------------------

    public static function on_post($post_id): void
    {
        $post = get_post((int)$post_id);
        if ($post) { self::on_transition('', '', $post); }
    }

    public static function on_transition($new, $old, $post): void
    {
        if (!is_object($post)) { return; }
        $type = (string)($post->post_type ?? '');
        $cfg = self::config();
        $relevant = (in_array($type, ['product', 'product_variation'], true) && !empty($cfg['products']))
            || ($type === 'page' && !empty($cfg['pages']) && !in_array((int)$post->ID, $cfg['exclude_page_ids'], true));
        if ($relevant) { self::mark_dirty(); }
    }

    /** Something changed. Do nothing now: schedule ONE background run, and let further changes join it. */
    public static function mark_dirty(): void
    {
        $cfg = self::config();
        if (!self::configured($cfg) && !self::owes_clear($cfg, self::status())) { return; }
        if (!wp_next_scheduled(self::HOOK)) { wp_schedule_single_event(time() + self::DEBOUNCE, self::HOOK); }
    }

    /** The safety net for whatever no hook reported: a plugin writing straight to the database, a missed cron. */
    public static function ensure_schedule(): void
    {
        $cfg = self::config();
        $on = self::configured($cfg);
        $next = wp_next_scheduled(self::HOOK_RECONCILE);
        if (!$on) {
            if (!self::owes_clear($cfg, self::status())) { self::unschedule(); return; }
            // Switched off with knowledge still at the assistant: no weekly check, and one run
            // to withdraw it — or the retry a failed withdrawal already scheduled.
            wp_clear_scheduled_hook(self::HOOK_RECONCILE);
            if (!wp_next_scheduled(self::HOOK)) { wp_schedule_single_event(time() + self::DEBOUNCE, self::HOOK); }
            return;
        }
        // Upgrade existing installations too: merely changing the recurrence on
        // new events would leave every installed twice-daily job untouched.
        if ($next && wp_get_schedule(self::HOOK_RECONCILE) !== 'weekly') {
            wp_clear_scheduled_hook(self::HOOK_RECONCILE);
            $next = false;
        }
        if (!$next) {
            $last = (int)self::status()['last_success'];
            wp_schedule_event(max(time() + 300, $last + 7 * DAY_IN_SECONDS), 'weekly', self::HOOK_RECONCILE);
        }
    }

    public static function unschedule(): void
    {
        wp_clear_scheduled_hook(self::HOOK);
        wp_clear_scheduled_hook(self::HOOK_RECONCILE);
    }

    // ---- the snapshot ------------------------------------------------------------

    /** Visible text only: scripts and styles are dropped whole, not just their tags. */
    public static function visible_text(string $html): string
    {
        $html = preg_replace('~<(script|style|noscript|template|svg)\b[^>]*>.*?</\1\s*>~is', ' ', $html) ?? '';
        $html = preg_replace('~<(br|/p|/div|/li|/h[1-6]|/tr|/td|/th)\b[^>]*>~i', ' ', $html) ?? '';
        $text = html_entity_decode(wp_strip_all_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        return trim(preg_replace('~[\s\x{00a0}]+~u', ' ', $text) ?? '');
    }

    /** Split at sentence ends, so a long policy page becomes several documents instead of being refused. */
    public static function chunks(string $text, int $limit = self::CHUNK): array
    {
        if (mb_strlen($text) <= self::MAX_TEXT) { return [$text]; }
        $parts = []; $current = '';
        foreach (preg_split('~(?<=[.!?…])\s+~u', $text) ?: [$text] as $sentence) {
            while (mb_strlen($sentence) > $limit) {          // one sentence longer than a chunk: hard split
                if ($current !== '') { $parts[] = $current; $current = ''; }
                $parts[] = mb_substr($sentence, 0, $limit);
                $sentence = mb_substr($sentence, $limit);
            }
            if ($current !== '' && mb_strlen($current) + 1 + mb_strlen($sentence) > $limit) { $parts[] = $current; $current = ''; }
            $current = $current === '' ? $sentence : $current . ' ' . $sentence;
        }
        if ($current !== '') { $parts[] = $current; }
        return $parts;
    }

    private static function same_host(string $url): bool
    {
        return $url !== '' && TradeGear_Assistant::origin($url) !== '' && TradeGear_Assistant::origin($url) === TradeGear_Assistant::origin(home_url('/'));
    }

    private static function title(string $title): string
    {
        $title = trim(html_entity_decode(wp_strip_all_tags($title), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        return mb_strlen($title) > self::MAX_TITLE ? mb_substr($title, 0, self::MAX_TITLE - 1) . '…' : $title;
    }

    /**
     * @return array{0: array<int,array{id:string,title:string,url:string,text:string}>, 1: array<int,string>}
     *         the documents, and a human-readable note for everything deliberately left out
     */
    public static function build(array $cfg): array
    {
        $built = self::build_step($cfg, 0);
        return [$built[0], $built[1]];
    }

    /** Where a partial build got to, or a fresh start if there is none (or it has gone stale). */
    private static function build_state(): array
    {
        $saved = get_option(self::BUILD, []);
        if (!is_array($saved) || empty($saved['started']) || !isset($saved['stage'])
            || time() - (int)$saved['started'] > self::BUILD_MAX_AGE) {
            return ['started' => time(), 'stage' => 'pages', 'cursor' => 1, 'documents' => [], 'skipped' => [], 'undescribed' => []];
        }
        if (!isset($saved['undescribed'])) { $saved['undescribed'] = []; }   // started by an older version
        return $saved;
    }

    /**
     * Read the shop a batch at a time, resuming where the last run stopped.
     *
     * The snapshot contract is unchanged — the assistant is only ever sent a COMPLETE picture,
     * because a partial PUT would read as "everything else was deleted". What is resumable is
     * the READING: a shop too large to walk inside one PHP request saves its cursor and the
     * documents it has so far, and the next tick carries on instead of starting from nothing.
     *
     * @param float $budget seconds this run may spend reading, or 0 to finish however long it takes
     * @return array{0: array<int,array<string,string>>, 1: array<int,string>, 2: bool, 3: array<int,array{id:int,title:string}>}
     *         documents, notes, finished, and the products that have no description
     */
    public static function build_step(array $cfg, float $budget): array
    {
        $state = self::build_state();
        $deadline = $budget > 0 ? microtime(true) + $budget : 0.0;
        $skip = self::excluded_page_ids($cfg);

        for ($guard = 0; $guard < 2000; $guard++) {
            if ($state['stage'] === 'pages') {
                if (empty($cfg['pages'])) { $state['stage'] = 'products'; $state['cursor'] = 1; continue; }
                $batch = get_posts(['post_type' => 'page', 'post_status' => 'publish', 'has_password' => false,
                    'posts_per_page' => 200, 'paged' => (int)$state['cursor'], 'orderby' => 'ID', 'order' => 'ASC']);
                $batch = is_array($batch) ? $batch : [];
                foreach ($batch as $post) {
                    if (!is_object($post) || in_array((int)$post->ID, $skip, true)) { continue; }
                    foreach (self::page_documents($post, $state['skipped']) as $doc) { $state['documents'][] = $doc; }
                }
                if (count($batch) < 200) { $state['stage'] = 'products'; $state['cursor'] = 1; }
                else { $state['cursor'] = (int)$state['cursor'] + 1; }
            } elseif ($state['stage'] === 'products') {
                if (empty($cfg['products']) || !function_exists('wc_get_products')) { $state['stage'] = 'done'; continue; }
                $batch = wc_get_products(['status' => 'publish', 'limit' => 100, 'page' => (int)$state['cursor'],
                    'orderby' => 'ID', 'order' => 'ASC']);
                $batch = is_array($batch) ? $batch : [];
                foreach ($batch as $product) {
                    foreach (self::product_documents($product, $state['skipped'], $state['undescribed']) as $doc) { $state['documents'][] = $doc; }
                }
                if (count($batch) < 100) { $state['stage'] = 'done'; }
                else { $state['cursor'] = (int)$state['cursor'] + 1; }
            } else {
                break;
            }
            if ($deadline > 0 && $state['stage'] !== 'done' && microtime(true) >= $deadline) {
                update_option(self::BUILD, $state, false);
                return [$state['documents'], $state['skipped'], false, $state['undescribed']];
            }
        }
        delete_option(self::BUILD);
        return [$state['documents'], $state['skipped'], true, $state['undescribed']];
    }

    /** How far a partial build has got, for the settings screen. */
    public static function build_progress(): array
    {
        $saved = get_option(self::BUILD, []);
        if (!is_array($saved) || empty($saved['started'])) { return ['building' => false, 'documents' => 0, 'stage' => '']; }
        return ['building' => true, 'documents' => count((array)($saved['documents'] ?? [])),
            'stage' => (string)($saved['stage'] ?? '')];
    }

    /**
     * One published page as knowledge, split if it is long.
     *
     * @return array<int,array{id:string,title:string,url:string,text:string}>
     */
    private static function page_documents($post, array &$skipped): array
    {
        $id = (int)$post->ID;
        // Published means public knowledge. The query already asks for that; this re-check is for
        // a plugin that filters the query and hands back something else.
        if (($post->post_type ?? '') !== 'page' || ($post->post_status ?? '') !== 'publish' || ($post->post_password ?? '') !== '') { return []; }
        $url = (string)get_permalink($post);
        if (!self::same_host($url)) { $skipped[] = "page $id: link is not on this shop"; return []; }
        // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WordPress's own the_content filter is applied so the text matches what a visitor reads.
        $text = self::visible_text((string)apply_filters('the_content', (string)$post->post_content));
        if ($text === '') { $skipped[] = "page $id: no visible text"; return []; }
        $lower = mb_strtolower($text);
        foreach (self::DRAFT_MARKERS as $marker) {
            if (mb_strpos($lower, $marker) !== false) { $skipped[] = "page $id: still contains demo or draft content"; return []; }
        }
        $title = self::title((string)$post->post_title);
        if ($title === '') { $skipped[] = "page $id: no title"; return []; }
        $documents = [];
        foreach (self::chunks($text) as $n => $part) {
            $documents[] = ['id' => 'page-' . $id . ($n ? '-' . ($n + 1) : ''), 'title' => $title, 'url' => $url, 'text' => $part];
        }
        return $documents;
    }

    /**
     * The operator's exclusions, plus the pages that are machinery rather than content: a cart,
     * a checkout and an account area say nothing a visitor could ask about, and rendering them
     * outside a shopper's session yields forms and "your cart is empty". Drafts, private,
     * scheduled and trashed pages are simply not "publish", so the query never returns them.
     */
    private static function excluded_page_ids(array $cfg): array
    {
        $skip = $cfg['exclude_page_ids'];
        if (function_exists('wc_get_page_id')) {
            foreach (['cart', 'checkout', 'myaccount'] as $system) { $skip[] = (int)wc_get_page_id($system); }
        }
        return $skip;
    }

    /**
     * Exactly what a visitor can see in the catalogue: never a hidden, private or
     * password-protected product.
     *
     * Returns a LIST, because a long description used to be cut off at 8,000 characters with
     * an ellipsis and the rest simply never reached the assistant — which then answered from
     * half a product page without knowing it. Products chunk the same way pages do.
     *
     * Every chunk repeats the identity line (name, price, stock) rather than only the first.
     * Retrieval hands the model whichever chunks match, and a chunk that opens mid-sentence
     * about an unnamed thing is not an answer anyone can ground.
     *
     * @return array<int,array{id:string,title:string,url:string,text:string}>
     */
    private static function product_documents($product, array &$skipped, array &$undescribed): array
    {
        if (!is_object($product)) { return []; }
        $id = (int)$product->get_id();
        if (!$product->is_visible() || (string)$product->get_post_password() !== '') { return []; }
        $url = (string)$product->get_permalink();
        if (!self::same_host($url)) { $skipped[] = "product $id: link is not on this shop"; return []; }
        $name = self::title((string)$product->get_name());
        if ($name === '') { $skipped[] = "product $id: no name"; return []; }
        $price = self::visible_text((string)$product->get_price_html());   // the price as the shop itself renders it
        $identity = [$name . '.'];
        if ($price !== '') { $identity[] = 'Price: ' . $price . '.'; }
        $identity[] = 'Stock: ' . ($product->is_in_stock() ? 'in stock' : 'currently not in stock') . '.';
        $header = implode(' ', $identity);

        $body = [];
        foreach (self::variations($product, $id, $skipped) as $line) { $body[] = $line; }
        foreach (self::product_facts($product) as $line) { $body[] = $line; }
        $described = false;
        foreach ([(string)$product->get_short_description(), (string)$product->get_description()] as $html) {
            // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WordPress's own the_content filter is applied so the text matches what a visitor reads.
            $text = self::visible_text((string)apply_filters('the_content', $html));
            if ($text !== '') { $body[] = rtrim($text, '.') . '.'; $described = true; }
        }
        if (!$described) { $undescribed[] = ['id' => $id, 'title' => $name]; }
        $text = trim($header . ' ' . implode(' ', $body));
        if (mb_strlen($text) <= self::MAX_TEXT) {
            return [['id' => 'product-' . $id, 'title' => $name, 'url' => $url, 'text' => $text]];
        }
        $documents = [];
        // Chunk the body only; the header is prepended to each part, so no part costs its
        // whole budget to the identity line either.
        foreach (self::chunks(implode(' ', $body), self::CHUNK - mb_strlen($header) - 1) as $n => $part) {
            $documents[] = ['id' => 'product-' . $id . ($n ? '-' . ($n + 1) : ''), 'title' => $name,
                'url' => $url, 'text' => $header . ' ' . $part];
        }
        return $documents;
    }

    /**
     * The public facts WooCommerce already shows on a product page: its categories, its tags and
     * the attributes marked "visible on the product page". Nothing is invented, and a fact that
     * cannot be read on this WooCommerce version is simply left out.
     *
     * @return array<int,string> short statements, one per line
     */
    private static function product_facts($product): array
    {
        $lines = [];
        $categories = self::term_names($product, 'get_category_ids', 'product_cat');
        if ($categories) { $lines[] = 'Categories: ' . implode(', ', $categories) . '.'; }
        $tags = self::term_names($product, 'get_tag_ids', 'product_tag');
        if ($tags) { $lines[] = 'Tags: ' . implode(', ', $tags) . '.'; }
        if (!method_exists($product, 'get_attributes')) { return $lines; }

        $attributes = 0;
        foreach ((array)$product->get_attributes() as $attribute) {
            if ($attributes >= 10) { break; }
            if (!is_object($attribute) || !method_exists($attribute, 'get_visible') || !method_exists($attribute, 'get_variation')
                || $attribute->get_visible() !== true || $attribute->get_variation() === true) { continue; }
            $values = self::attribute_values($attribute, $product);
            if (!$values) { continue; }
            $label = '';
            if (method_exists($attribute, 'get_name') && function_exists('wc_attribute_label')) {
                $label = self::visible_text((string)wc_attribute_label((string)$attribute->get_name(), $product));
            }
            if ($label === '') { continue; }
            $lines[] = rtrim($label, '.') . ': ' . implode(', ', $values) . '.';
            $attributes++;
        }
        return $lines;
    }

    /** A product's public term names, in the shop's own words, without duplicates. */
    private static function term_names($product, string $method, string $taxonomy): array
    {
        if (!method_exists($product, $method) || !function_exists('get_term')) { return []; }
        $names = [];
        foreach ((array)$product->$method() as $term_id) {
            $term = get_term($term_id, $taxonomy);
            if (!is_object($term) || !isset($term->name)) { continue; }
            $name = self::visible_text((string)$term->name);
            if ($name !== '' && !in_array($name, $names, true)) { $names[] = $name; }
        }
        return array_slice($names, 0, 20);
    }

    /** One attribute's options as a shopper reads them; taxonomy attributes store ids, not names. */
    private static function attribute_values($attribute, $product): array
    {
        if (method_exists($attribute, 'is_taxonomy') && $attribute->is_taxonomy()) {
            if (!method_exists($attribute, 'get_name') || !method_exists($product, 'get_id')
                || !function_exists('wc_get_product_terms')) { return []; }
            $options = wc_get_product_terms((int)$product->get_id(), (string)$attribute->get_name(), ['fields' => 'names']);
        } else {
            $options = method_exists($attribute, 'get_options') ? $attribute->get_options() : [];
        }
        $values = [];
        foreach ((array)$options as $option) {
            $value = self::visible_text((string)$option);
            if ($value !== '' && !in_array($value, $values, true)) { $values[] = $value; }
        }
        return array_slice($values, 0, 20);
    }

    /**
     * A variable product's options, as a shopper would read them off the page. Without these,
     * "do you have it in 500g?" and "how much is the large one?" are unanswerable from a
     * snapshot that only carries the parent's price range.
     */
    private static function variations($product, int $id, array &$skipped): array
    {
        if (!method_exists($product, 'is_type') || !$product->is_type('variable')
            || !method_exists($product, 'get_children') || !function_exists('wc_get_product')) { return []; }
        $children = array_values((array)$product->get_children());
        $lines = [];
        foreach (array_slice($children, 0, self::MAX_VARIATIONS) as $child) {
            $variation = wc_get_product($child);
            if (!is_object($variation) || !method_exists($variation, 'get_price_html')) { continue; }
            $label = function_exists('wc_get_formatted_variation')
                ? self::visible_text((string)wc_get_formatted_variation($variation, true)) : '';
            if ($label === '') { continue; }
            $variation_price = self::visible_text((string)$variation->get_price_html());
            $lines[] = 'Option: ' . rtrim($label, '.') . ($variation_price !== '' ? ' — ' . $variation_price : '')
                . ' — ' . (method_exists($variation, 'is_in_stock') && $variation->is_in_stock()
                    ? 'in stock' : 'currently not in stock') . '.';
        }
        if (count($children) > self::MAX_VARIATIONS) {
            // Said out loud rather than silently dropped, so the operator can see the ceiling.
            $skipped[] = sprintf('product %d: %d options, only the first %d are described',
                $id, count($children), self::MAX_VARIATIONS);
        }
        return $lines;
    }

    // ---- the push ------------------------------------------------------------------

    /** What the settings screens say about knowledge while the feature is switched off ('' when on). */
    public static function withdrawal_note(array $cfg, array $status): string
    {
        if (!empty($cfg['enabled']) || !self::connected($cfg)) { return ''; }
        if (self::owes_clear($cfg, $status)) {
            return __('Business knowledge is off. The assistant will be asked to forget this website\'s content at the next scheduled run.', 'tradegear');
        }
        return (string)$status['hash'] === self::cleared_hash()
            ? __('Business knowledge is off, and the assistant has forgotten this website\'s content.', 'tradegear') : '';
    }

    public static function status(): array
    {
        $saved = get_option(self::STATUS, []);
        return array_merge(['last_attempt' => 0, 'last_success' => 0, 'documents' => 0, 'products' => 0, 'pages' => 0,
            'hash' => '', 'error' => '', 'skipped' => [], 'undescribed_count' => 0, 'undescribed' => [],
            'unchanged_since' => 0, 'building' => 0], is_array($saved) ? $saved : []);
    }

    private static function lock(): bool
    {
        if (add_option(self::LOCK, (string)time(), '', false)) { return true; }
        if (time() - (int)get_option(self::LOCK, 0) < self::LOCK_STALE) { return false; }
        delete_option(self::LOCK);                       // a run that died mid-way must not block sync forever
        return (bool)add_option(self::LOCK, (string)time(), '', false);
    }

    /** Whether any kind of content is permitted to become knowledge. */
    public static function has_source(array $cfg): bool
    {
        return !empty($cfg['products']) || !empty($cfg['pages']);
    }

    /** The explicit clear-all: an empty snapshot, sent only because no source is switched on. */
    private static function clear(array $cfg, array $status): array
    {
        $body = wp_json_encode(['documents' => []]);
        $hash = self::cleared_hash();
        if ($hash === $status['hash'] && $status['error'] === '') { return $status; }   // already cleared
        $assistant = TradeGear_Assistant::config();
        $response = wp_remote_request(rtrim($assistant['api_url'], '/') . '/api/knowledge', [
            'method' => 'PUT', 'timeout' => 30, 'redirection' => 0, 'sslverify' => true, 'limit_response_size' => 20000,
            'headers' => ['Content-Type' => 'application/json', 'Authorization' => 'Bearer ' . $cfg['sync_key'], 'X-Site-Id' => $assistant['site_id']],
            'body' => $body,
        ]);
        if (is_wp_error($response)) { return self::fail($status, 'The assistant could not be reached to clear its knowledge. It will be retried.', [], 'unavailable'); }
        $code = (int)wp_remote_retrieve_response_code($response);
        $data = json_decode((string)wp_remote_retrieve_body($response), true);
        if ($code !== 200 || !is_array($data) || (int)($data['documents'] ?? -1) !== 0) {
            return self::fail($status, 'The assistant did not accept clearing its knowledge. (HTTP ' . $code . ')', [], $code === 200 ? 'invalid' : TradeGear_Diagnostics::outcome($code), $code);
        }
        $status = array_merge($status, ['last_success' => time(), 'documents' => 0, 'products' => 0, 'pages' => 0,
            'hash' => $hash, 'error' => '', 'skipped' => [], 'unchanged_since' => 0]);
        update_option(self::STATUS, $status, false);
        TradeGear_Diagnostics::record('knowledge_sync', 'ok', $code);
        return $status;
    }

    private static function fail(array $status, string $error, array $skipped, string $outcome = 'refused', int $code = 0): array
    {
        TradeGear_Diagnostics::record('knowledge_sync', $outcome, $code);
        $status['error'] = $error; $status['skipped'] = $skipped;
        update_option(self::STATUS, $status, false);
        if (!wp_next_scheduled(self::HOOK)) { wp_schedule_single_event(time() + self::RETRY, self::HOOK); }
        return $status;
    }

    /**
     * @param bool $confirmed Reserved for supervised maintenance through PHP/CLI.
     *                        No HTTP action can request a forced run.
     */
    public static function run($confirmed = false): array
    {
        $confirmed = $confirmed === true;                // cron passes its own args; only a literal true counts
        $cfg = self::config();
        $status = self::status();
        $withdraw = self::owes_clear($cfg, $status);
        if (!self::configured($cfg) && !$withdraw) { return $status; }
        if (!self::lock()) { return $status; }
        try {
            $status['last_attempt'] = time();
            // A maintenance operator is watching and has confirmed THIS run, so
            // it finishes in one request — a confirmation cannot be carried across ticks. A
            // background run takes its budget and resumes on the next one.
            // The owner switched every source off: that is a decision, not a symptom, so the
            // assistant is told to forget everything it was given rather than keep answering from
            // content the shop has withdrawn. Missing content with a source still on is refused below.
            // Business knowledge switched off is the same decision for every source at once.
            if ($withdraw || !self::has_source($cfg)) { return self::clear($cfg, $status); }
            $budget = $confirmed ? 0 : (float)apply_filters('sd_translate_assistant_build_seconds', self::BUILD_SECONDS);
            [$documents, $skipped, $complete, $undescribed] = self::build_step($cfg, $budget);
            if (!$complete) {
                // Nothing is sent until the picture is complete: a partial snapshot would read
                // to the assistant as "everything else was deleted".
                $status['building'] = count($documents);
                $status['skipped'] = $skipped;
                $status['undescribed_count'] = count($undescribed);
                $status['undescribed'] = array_slice($undescribed, 0, 5);
                update_option(self::STATUS, $status, false);
                if (!wp_next_scheduled(self::HOOK)) { wp_schedule_single_event(time() + 1, self::HOOK); }
                return $status;
            }
            $status['building'] = 0;
            $count = count($documents);
            $characters = 0;
            foreach ($documents as $doc) { $characters += mb_strlen($doc['text']); }

            // An empty or collapsed snapshot is far more likely WooCommerce being deactivated or a
            // database hiccup than a shop that deleted its catalogue. Pushing it would leave the
            // assistant with nothing to answer from, so a background run refuses and says why.
            if ($count === 0) { return self::fail($status, 'Nothing to synchronize: no published page or visible product was found. The assistant keeps its previous knowledge.', $skipped); }
            if (!$confirmed && $status['documents'] >= 10 && $count * 2 < $status['documents']) {
                return self::fail($status, sprintf('This run would remove %d of %d documents. Nothing was sent. Check catalogue availability and content exclusions; contact support if this reduction is intended.',
                    $status['documents'] - $count, $status['documents']), $skipped);
            }
            if ($characters > self::MAX_CHARS) { return self::fail($status, 'The published content exceeds 1,000,000 characters. Exclude the largest pages.', $skipped); }

            $body = wp_json_encode(['documents' => $documents]);
            $hash = hash('sha256', (string)$body);
            if (!$confirmed && $hash === $status['hash'] && $status['error'] === '') {
                $status['unchanged_since'] = $status['unchanged_since'] ?: time();   // nothing changed: no snapshot
                // Tell the service the content was checked, at most every six hours, so the
                // assistant's knowledge is not labelled stale merely because nothing changed.
                if (time() - (int)($status['checked_at'] ?? 0) >= 6 * HOUR_IN_SECONDS) {
                    $assistant = TradeGear_Assistant::config();
                    $response = wp_remote_request(rtrim($assistant['api_url'], '/') . '/api/knowledge/checked', [
                        'method' => 'POST', 'timeout' => 10, 'redirection' => 0, 'sslverify' => true, 'limit_response_size' => 20000,
                        'headers' => ['Content-Type' => 'application/json', 'Authorization' => 'Bearer ' . $cfg['sync_key'], 'X-Site-Id' => $assistant['site_id']],
                        'body' => '{}',
                    ]);
                    // A failed note changes nothing: the snapshot is still correct, and the next
                    // unchanged run tries again without showing the merchant an error.
                    if (!is_wp_error($response) && (int)wp_remote_retrieve_response_code($response) === 200) {
                        $status['checked_at'] = time();
                    }
                }
                $status['skipped'] = $skipped;
                $status['undescribed_count'] = count($undescribed);
                $status['undescribed'] = array_slice($undescribed, 0, 5);
                update_option(self::STATUS, $status, false);
                return $status;
            }

            $assistant = TradeGear_Assistant::config();
            $response = wp_remote_request(rtrim($assistant['api_url'], '/') . '/api/knowledge', [
                'method' => 'PUT', 'timeout' => 30, 'redirection' => 0, 'sslverify' => true, 'limit_response_size' => 20000,
                'headers' => ['Content-Type' => 'application/json', 'Authorization' => 'Bearer ' . $cfg['sync_key'], 'X-Site-Id' => $assistant['site_id']],
                'body' => $body,
            ]);
            if (is_wp_error($response)) { return self::fail($status, 'The assistant could not be reached. It will be retried.', $skipped, 'unavailable'); }
            $code = (int)wp_remote_retrieve_response_code($response);
            $data = json_decode((string)wp_remote_retrieve_body($response), true);
            if ($code !== 200 || !is_array($data) || (int)($data['documents'] ?? -1) !== $count) {
                // The assistant words its own 4xx reasons for an operator (limits, invalid documents).
                // Anything else, and every 5xx, stays generic: an upstream error page is not for display.
                $reason = ($code >= 400 && $code < 500 && is_array($data) && is_string($data['error'] ?? null))
                    ? mb_substr(wp_strip_all_tags($data['error']), 0, 200) : 'The assistant did not accept the synchronization.';
                return self::fail($status, $reason . ' (HTTP ' . $code . ')', $skipped, $code === 200 ? 'invalid' : TradeGear_Diagnostics::outcome($code), $code);
            }
            $products = 0;
            foreach ($documents as $doc) { $products += strpos($doc['id'], 'product-') === 0 ? 1 : 0; }
            $status = array_merge($status, ['last_success' => time(), 'documents' => $count, 'products' => $products,
                'pages' => $count - $products, 'hash' => $hash, 'error' => '', 'skipped' => $skipped,
                'undescribed_count' => count($undescribed), 'undescribed' => array_slice($undescribed, 0, 5), 'unchanged_since' => 0]);
            update_option(self::STATUS, $status, false);
            TradeGear_Diagnostics::record('knowledge_sync', 'ok', 200);
            return $status;
        } finally {
            delete_option(self::LOCK);
        }
    }

    // ---- administration -------------------------------------------------------------

    public static function save_settings(): void
    {
        if (!current_user_can('manage_options')) { wp_die(esc_html__('Forbidden', 'tradegear')); }
        check_admin_referer('tradegear_assistant_sync_save');
        $cfg = self::config();
        $previous = $cfg;
        $cfg['enabled'] = !empty($_POST['sync_enabled']);
        $cfg['products'] = !empty($_POST['sync_products']);
        $cfg['pages'] = !empty($_POST['sync_pages']);
        $cfg['exclude_page_ids'] = array_values(array_filter(array_map('intval', preg_split('~[\s,]+~', sanitize_text_field(wp_unslash($_POST['sync_exclude_page_ids'] ?? ''))) ?: [])));
        if (TradeGear_Config::manual_connection()) {
            $key = trim(sanitize_text_field(wp_unslash($_POST['sync_key'] ?? '')));
            if (!empty($_POST['sync_clear_key'])) { $cfg['sync_key'] = ''; }
            elseif ($key !== '') { $cfg['sync_key'] = $key; }
        }
        if ($cfg['enabled'] && !self::configured($cfg)) { wp_die(esc_html__('Connect this website using a fresh code from your TradeGear dashboard before enabling knowledge synchronization.', 'tradegear')); }
        update_option(self::OPTION, $cfg, false);
        self::ensure_schedule();
        if ($cfg !== $previous) { self::mark_dirty(); }
        wp_safe_redirect(admin_url('options-general.php?page=sd-translate&assistant_sync_saved=1'));
        exit;
    }

    public static function render_settings(): void
    {
        $cfg = self::config(); $status = self::status(); $fmt = get_option('date_format') . ' ' . get_option('time_format'); ?>
        <h2><?php esc_html_e('Assistant knowledge', 'tradegear'); ?></h2>
        <p><?php esc_html_e('Public pages and the catalogue are checked weekly. Published content changes also queue an automatic update. Unchanged content is not sent again. Synchronization runs through WordPress scheduled tasks.', 'tradegear'); ?></p>
        <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
            <input type="hidden" name="action" value="tradegear_assistant_sync_save">
            <?php wp_nonce_field('tradegear_assistant_sync_save'); ?>
            <table class="form-table">
                <tr><th><?php esc_html_e('Background synchronization', 'tradegear'); ?></th><td><label><input type="checkbox" name="sync_enabled" value="1" <?php checked(!empty($cfg['enabled'])); ?>> <?php esc_html_e('Keep the assistant\'s knowledge current', 'tradegear'); ?></label></td></tr>

                <tr><th><?php esc_html_e('Catalogue', 'tradegear'); ?></th><td><label><input type="checkbox" name="sync_products" value="1" <?php checked(!empty($cfg['products'])); ?>> <?php esc_html_e('Include every published product that is visible in the catalogue', 'tradegear'); ?></label><p class="description"><?php esc_html_e('Name, price, stock status and description. Hidden, private and password-protected products are never sent.', 'tradegear'); ?></p></td></tr>
                <tr><th><?php esc_html_e('Pages', 'tradegear'); ?></th><td><label><input type="checkbox" name="sync_pages" value="1" <?php checked(!empty($cfg['pages'])); ?>> <?php esc_html_e('Include every published page', 'tradegear'); ?></label><p class="description"><?php esc_html_e('Publishing a page makes it assistant knowledge, and unpublishing removes it. Drafts, private and password-protected pages are never sent, nor are the cart, checkout and account pages. The assistant quotes what it is given, so keep unfinished pages as drafts.', 'tradegear'); ?></p></td></tr>
                <tr><th><label for="sync_exclude_page_ids"><?php esc_html_e('Excluded page IDs', 'tradegear'); ?></label></th><td><input class="regular-text" id="sync_exclude_page_ids" name="sync_exclude_page_ids" value="<?php echo esc_attr(implode(', ', $cfg['exclude_page_ids'])); ?>"><p class="description"><?php esc_html_e('Optional, comma-separated: published pages the assistant should not use.', 'tradegear'); ?></p></td></tr>
            </table>
            <?php if (TradeGear_Config::manual_connection()): ?>
            <details><summary><?php esc_html_e('Advanced synchronization credential', 'tradegear'); ?></summary><table class="form-table">
                <tr><th><?php esc_html_e('Site synchronization key', 'tradegear'); ?></th><td><input type="password" name="sync_key" class="regular-text" autocomplete="new-password" placeholder="<?php echo $cfg['sync_key'] !== '' ? esc_attr__('Configured — leave blank to keep', 'tradegear') : esc_attr__('Paste the site synchronization key', 'tradegear'); ?>"><p class="description"><?php esc_html_e('The synchronization key only. It can update knowledge and nothing else. Never paste the administrator key here.', 'tradegear'); ?></p><label><input type="checkbox" name="sync_clear_key" value="1"> <?php esc_html_e('Remove the saved key', 'tradegear'); ?></label></td></tr>
            </table></details>
            <?php endif; ?>
            <?php submit_button(__('Save knowledge settings', 'tradegear')); ?>
        </form>
        <h3><?php esc_html_e('Status', 'tradegear'); ?></h3>
        <?php if (!empty($cfg['enabled']) && !self::configured($cfg)): ?><div class="notice notice-error inline"><p><strong><?php esc_html_e('Knowledge synchronization is not connected.', 'tradegear'); ?></strong> <?php esc_html_e('Reconnect this website using a fresh code from your TradeGear dashboard. Products and pages cannot reach the assistant until this is connected.', 'tradegear'); ?></p></div><?php endif; ?>
        <?php if (!empty($cfg['enabled']) && self::configured($cfg) && !self::has_source($cfg)): ?><div class="notice notice-warning inline"><p><?php esc_html_e('Neither the catalogue nor pages are included, so the assistant has been asked to forget what it knew about this website and cannot answer from it until one is switched back on.', 'tradegear'); ?></p></div><?php endif; ?>
        <?php $withdrawn = self::withdrawal_note($cfg, $status); if ($withdrawn !== ''): ?><div class="notice notice-info inline"><p><?php echo esc_html($withdrawn); ?></p></div><?php endif; ?>
        <?php if ($status['error'] !== ''): ?><div class="notice notice-error inline"><p><strong><?php esc_html_e('Last run failed:', 'tradegear'); ?></strong> <?php echo esc_html($status['error']); ?></p></div><?php endif; ?>
        <p><?php if ($status['last_success']): ?><?php esc_html_e('Last synchronized', 'tradegear'); ?> <strong><?php echo esc_html(wp_date($fmt, (int)$status['last_success'])); ?></strong>: <?php echo (int)$status['documents']; ?> <?php esc_html_e('documents (', 'tradegear'); ?><?php echo (int)$status['products']; ?> <?php esc_html_e('products,', 'tradegear'); ?> <?php echo (int)$status['pages']; ?> <?php esc_html_e('page sections).', 'tradegear'); ?><?php if ($status['unchanged_since']): ?> <?php esc_html_e('Checked since, nothing had changed.', 'tradegear'); ?><?php endif; ?><?php else: ?><?php esc_html_e('Not synchronized yet.', 'tradegear'); ?><?php endif; ?></p>
        <?php if ($status['skipped']): ?><p><?php esc_html_e('Left out deliberately:', 'tradegear'); ?></p><ul style="list-style:disc;margin-left:2em"><?php foreach ((array)$status['skipped'] as $note): ?><li><?php echo esc_html((string)$note); ?></li><?php endforeach; ?></ul><?php endif; ?>
        <?php if ((int)$status['undescribed_count'] > 0): ?>
        <?php $undescribed = array_slice((array)$status['undescribed'], 0, 5); ?>
        <p><?php /* translators: %d: number of products with no description */ echo esc_html(sprintf(_n('%d product has no description, so the assistant knows only its name, price, stock, variations, categories, tags and visible attributes:',
            '%d products have no description, so the assistant knows only their name, price, stock, variations, categories, tags and visible attributes:',
            (int)$status['undescribed_count'], 'tradegear'), (int)$status['undescribed_count'])); ?></p>
        <ul style="list-style:disc;margin-left:2em"><?php foreach ($undescribed as $item): ?><li><?php
            $edit = function_exists('get_edit_post_link') ? (string)get_edit_post_link((int)($item['id'] ?? 0), 'raw') : '';
            if ($edit !== ''): ?><a href="<?php echo esc_url($edit); ?>"><?php echo esc_html((string)($item['title'] ?? '')); ?></a><?php
            else: echo esc_html((string)($item['title'] ?? '')); endif; ?></li><?php endforeach; ?></ul>
        <?php if ((int)$status['undescribed_count'] > count($undescribed)): ?><p><?php /* translators: %d: number of further products with no description */ echo esc_html(sprintf(__('and %d more.', 'tradegear'), (int)$status['undescribed_count'] - count($undescribed))); ?></p><?php endif; ?>
        <p><?php esc_html_e('Add a description to help the assistant answer.', 'tradegear'); ?></p>
        <?php endif; ?>
        <?php
    }
}
