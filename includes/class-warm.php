<?php
/**
 * TradeGear — warm-up: ask for the whole website when a language arrives.
 *
 * Without it a page is translated only after someone opens it in the new language, and
 * that visitor reads English while the engine works. When a language becomes available
 * here — added, cleared, restored, or on the first connection — this shop asks for every
 * page's text itself, in the background:
 *
 *  - One render per page serves every language being warmed. Text is keyed by its source,
 *    so the worker fetches the source-language page (?tradegear_notrans=1: the plugin leaves it
 *    untouched, and page caches pass a query string through), extracts it once, and asks
 *    for each language's missing text. A page already translated costs no engine call.
 *  - Nothing waits for it. Whatever notices the language (the settings being saved, the
 *    scheduled check) records the work and sends one non-blocking request to admin-ajax.
 *    That request works for STEP_SECONDS, saves its place and sends the next. The
 *    scheduled check picks the work up again when a request is lost, or does a step
 *    itself when this host refuses requests to itself.
 *  - Once every page has been asked for, the worker collects the translations as the
 *    engine finishes them, so they are served without waiting for a visitor to set off
 *    the five-minute check. It stops when the engine has nothing left queued for those
 *    languages, or when it has shown no progress for a while: SETTLE_SECONDS for the first
 *    translations (a cold GPU, a queue ahead), SETTLE_IDLE between them after that. A whole
 *    shop can take the engine most of an hour, and that is not a reason to stop.
 *
 * Each language records the generation it was warmed at ("warmed:<lang>"), so a clear or
 * a removal that reset it warms it again, and nothing else does — except the engine asking:
 * a warm-up asked for this website (TradeGear's POST /warm) arrives with the configuration
 * pull as warm={lang: id}. The language is warmed again as if it had just arrived, and the
 * engine is told how it went (done, waited, refused, or not_served when this website does
 * not serve that language now). A lost answer is sent again by the next scheduled check.
 */

if (!defined('ABSPATH')) { exit; }
if (!defined('TRADEGEAR_LOADED')) { header('HTTP/1.1 403 Forbidden'); exit; }

class TradeGear_Warm
{
    const ACTION         = 'sd_translate_warm';
    const KEY_OPTION     = 'sd_translate_warm_key';
    const STATE          = 'warm';
    const MARK           = 'warmed:';
    const ASKED          = 'warm_asked';   // {"pending": {lang: {id, outcome?, pages?}}, "answered": {lang: id}}
    const LIMIT          = 1000;   // pages per warm-up (filter: sd_translate_warm_limit; 0 = off)
    const STEP_SECONDS   = 20;     // work per background request
    const PAGE_TIMEOUT   = 20;
    const STALE_SECONDS  = 90;     // no step for this long: the chain was lost
    const SETTLE_SECONDS = 2400;   // longest wait for the engine's first progress after the last page
    const SETTLE_IDLE    = 900;    // longest wait between signs of progress after that
    const SETTLE_PAUSE   = 15;     // between looks at the engine while it works

    /** @var bool */
    private static $check_at_shutdown = false;

    public static function register(): void
    {
        add_action('wp_ajax_nopriv_' . self::ACTION, [self::class, 'handle']);
        add_action('wp_ajax_' . self::ACTION, [self::class, 'handle']);
        // Every writer of the settings (pairing, the account's languages, the settings page)
        // goes through this option. Look once the request is done, when it holds its final
        // value: one configuration refresh writes it more than once.
        $changed = function () {
            if (self::$check_at_shutdown) { return; }
            self::$check_at_shutdown = true;
            add_action('shutdown', function () { self::kick(TradeGear_Bootstrap::config()); });
        };
        add_action('add_option_sd_translate', $changed, 10, 0);
        add_action('update_option_sd_translate', $changed, 10, 0);
    }

    public static function limit(): int
    {
        return max(0, (int)apply_filters('sd_translate_warm_limit', self::LIMIT));
    }

    /** Languages this website serves right now, with the generation of their stored text. */
    public static function eligible(array $config): array
    {
        if (!in_array($config['mode'] ?? 'off', ['live', 'test'], true) || self::limit() === 0
            || empty($config['engine_url']) || empty($config['token'])) { return []; }
        $out = [];
        foreach (TradeGear_Config::enabled_languages($config) as $lang) {
            if ($config['mode'] === 'test' && !in_array($lang, (array)($config['test_languages'] ?? []), true)) { continue; }
            $out[$lang] = TradeGear_Store::generation($lang);
        }
        return $out;
    }

    /** The subset not yet warmed at its current generation. */
    public static function wanted(array $config): array
    {
        $out = [];
        foreach (self::eligible($config) as $lang => $generation) {
            if (TradeGear_Store::get_meta(self::MARK . $lang, '') !== (string)$generation) { $out[$lang] = $generation; }
        }
        return $out;
    }

    /** Record any language that needs warming. Returns the pending work ([] when none). */
    public static function reconcile(array $config): array
    {
        $wanted = self::wanted($config);
        $eligible = self::eligible($config);
        return self::update(function (array $state) use ($wanted, $eligible) {
            $langs = array_intersect_key((array)($state['langs'] ?? []), $eligible);
            $added = false;
            foreach ($wanted as $lang => $generation) {
                if (($langs[$lang] ?? null) !== $generation) { $langs[$lang] = $generation; $added = true; }
            }
            if (!$langs) { return []; }
            if ($added || !isset($state['epoch'])) {
                // Start the pages again: the ones already asked for were asked for other
                // languages. They cost a render each and no engine call for those.
                $state = ['epoch' => (int)($state['epoch'] ?? 0) + 1, 'paths' => null, 'total' => 0,
                    'crawled' => 0, 'phase' => 'crawl', 'settle_until' => 0, 'outstanding' => [], 'touched' => 0];
            }
            $state['langs'] = $langs;
            return $state;
        });
    }

    /** Settings changed or the scheduled check ran: start (or restart) the chain if needed. */
    public static function kick(array $config): void
    {
        $state = self::reconcile($config);
        if ($state && (int)($state['touched'] ?? 0) < time() - self::STALE_SECONDS) { self::start(); }
    }

    /**
     * The scheduled check (every five minutes): notice new languages, and keep a warm-up
     * going when its chain of requests broke — on a host that refuses requests to itself,
     * by doing a step here.
     */
    public static function tick(array $config): void
    {
        self::answer($config);
        $state = self::reconcile($config);
        $touched = (int)($state['touched'] ?? 0);
        if (!$state || $touched >= time() - self::STALE_SECONDS) { return; }
        // Started once and silent since: this is a background request already, so do a step
        // here before trying the chain again.
        if ($touched > 0 && !self::step($config)) { return; }
        self::start();
    }

    /** Stamped before sending, so a burst of saves sends one request; if it is lost, the
     *  scheduled check finds the stamp stale and takes over. */
    private static function start(): void
    {
        self::update(function (array $now) {
            if ($now) { $now['touched'] = time(); }
            return $now;
        });
        self::dispatch();
    }

    /** Fire the next step without waiting for it (the same way WordPress starts its cron). */
    public static function dispatch(): void
    {
        if (!function_exists('wp_remote_post') || !function_exists('admin_url')) { return; }
        wp_remote_post(admin_url('admin-ajax.php'), [
            'timeout'   => 0.01,
            'blocking'  => false,
            // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WordPress's own https_local_ssl_verify filter, for a request this site makes to itself.
            'sslverify' => apply_filters('https_local_ssl_verify', false),
            'body'      => ['action' => self::ACTION, 'key' => self::key()],
        ]);
    }

    /** admin-ajax: one step, then the next request if work remains. */
    public static function handle(): void
    {
        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- A request from this site to itself, authenticated by its own stored key; there is no user.
        $key = isset($_POST['key']) ? sanitize_text_field(wp_unslash($_POST['key'])) : '';
        if ($key === '' || !hash_equals(self::key(), $key)) { wp_die('', '', ['response' => 403]); }
        // The sender hung up at once; the work must not stop with it.
        ignore_user_abort(true);
        if (self::step(TradeGear_Bootstrap::config())) { self::dispatch(); }
        wp_die('', '', ['response' => 200]);
    }

    /**
     * One step: ask for pages until the budget is spent, or, once every page has been
     * asked for, collect what the engine has finished. Returns whether work remains.
     */
    public static function step(array $config, int $budget = self::STEP_SECONDS): bool
    {
        if (!self::lock('run', 0)) { return true; }   // a step is running; it sends the next
        try {
            $state = self::update(function (array $state) {
                if ($state) { $state['touched'] = time(); }
                return $state;
            });
            if (!$state) { return false; }
            $epoch = (int)$state['epoch'];
            $langs = array_intersect_key((array)$state['langs'], self::eligible($config));
            $paths = is_array($state['paths']) ? $state['paths'] : null;
            $crawled = 0;
            if ($paths === null) {
                $paths = self::paths($config);
                $state['total'] = count($paths);
            }
            $phase = (string)$state['phase'];
            $settle_until = (int)$state['settle_until'];
            $outstanding = (array)$state['outstanding'];
            $finished = [];
            $deadline = time() + $budget;

            while ($phase === 'crawl' && $paths && $langs && time() < $deadline) {
                $path = (string)array_shift($paths);
                $crawled++;
                foreach (self::warm_page($config, $path, array_diff_key($langs, $finished)) as $lang => $code) {
                    $finished[$lang] = $code;   // refused: every further page would be too
                }
                if (!array_diff_key($langs, $finished)) { $paths = []; }
            }
            if ($phase === 'crawl' && (!$paths || !$langs)) {
                $phase = 'settle';
                $settle_until = time() + self::SETTLE_SECONDS;
            }
            if ($phase === 'settle' && time() < $deadline) {
                $moved = false;
                foreach (array_diff_key($langs, $finished) as $lang => $generation) {
                    $left = TradeGear_Client::outstanding($config, $lang);
                    if ($left === null) { continue; }
                    $moved = $moved || !array_key_exists($lang, $outstanding) || $outstanding[$lang] !== $left;
                    if (array_key_exists($lang, $outstanding) && $left < $outstanding[$lang]) {
                        $settle_until = max($settle_until, time() + self::SETTLE_IDLE);   // still working
                    }
                    $outstanding[$lang] = $left;
                    if ($left === 0) { $finished[$lang] = 'done'; }
                }
                // Collect only when the engine finished something since the last look.
                if ($moved) { TradeGear_Client::poll_changes($config); }
                if (time() >= $settle_until) {
                    foreach ($langs as $lang => $generation) { $finished[$lang] = $finished[$lang] ?? 'waited'; }
                } elseif (array_diff_key($langs, $finished)) {
                    sleep(max(0, min((int)apply_filters('sd_translate_warm_pause', self::SETTLE_PAUSE), $deadline - time())));
                }
            }
            $closed = [];
            $left = self::update(function (array $now) use ($epoch, $langs, $paths, $crawled, $phase, $settle_until,
                $outstanding, $finished, $state, &$closed) {
                // A language added meanwhile restarted the pages: this step's place is stale.
                if (!$now || (int)($now['epoch'] ?? 0) !== $epoch) { return $now; }
                $now['paths'] = $paths;
                $now['total'] = (int)$state['total'];
                $now['crawled'] = (int)($now['crawled'] ?? 0) + $crawled;
                $now['phase'] = $phase;
                $now['settle_until'] = $settle_until;
                $now['outstanding'] = $outstanding;
                $now['touched'] = time();
                foreach ($now['langs'] as $lang => $generation) {
                    $gone = !array_key_exists($lang, $langs);
                    if ($gone || (isset($finished[$lang]) && $generation === $langs[$lang])) {
                        if (!$gone) {
                            TradeGear_Store::set_meta(self::MARK . $lang, (string)$generation);
                            $closed[$lang] = $finished[$lang];
                        }
                        unset($now['langs'][$lang]);
                    }
                }
                return $now['langs'] ? $now : [];
            });
            if ($closed) { self::finished($closed, (int)$state['total'], $config); }
            return $left !== [];
        } finally {
            self::unlock('run');
        }
    }

    /**
     * Warm-ups the engine asked for, from the configuration pull ({lang: id}). Each new one
     * makes its language wanted again; one already taken or already answered changes nothing.
     */
    public static function asked(array $requests): void
    {
        $fresh = [];
        foreach ($requests as $lang => $id) {
            $lang = (string)$lang;
            if (!TradeGear_Config::valid_language($lang) || !is_string($id) || !preg_match('/^[A-Za-z0-9_-]{8,64}$/', $id)) { continue; }
            $fresh[$lang] = $id;
        }
        if (!$fresh) { return; }
        self::update_asked(function (array $asked) use ($fresh) {
            foreach ($fresh as $lang => $id) {
                if (($asked['pending'][$lang]['id'] ?? '') === $id || ($asked['answered'][$lang] ?? '') === $id) { continue; }
                $asked['pending'][$lang] = ['id' => $id];
                TradeGear_Store::set_meta(self::MARK . $lang, '');   // not warmed at any generation: wanted again
            }
            return $asked;
        });
    }

    /** Languages a step just finished ('done', 'waited', or the HTTP status that refused them). */
    private static function finished(array $closed, int $pages, array $config): void
    {
        $asked = self::update_asked(function (array $asked) use ($closed, $pages) {
            foreach ($closed as $lang => $how) {
                if (!isset($asked['pending'][$lang]) || isset($asked['pending'][$lang]['outcome'])) { continue; }
                $asked['pending'][$lang]['outcome'] = is_int($how) ? 'refused' : (string)$how;
                $asked['pending'][$lang]['pages'] = $pages;
            }
            return $asked;
        });
        if (!empty($asked['pending'])) { self::answer($config); }
    }

    /**
     * Tell the engine how each warm-up it asked for went. A language this website does not
     * serve now is answered at once; one still warming waits. An answer the engine took, or
     * refused for good, is not sent again; one that was lost is, at the next check.
     */
    public static function answer(array $config): void
    {
        $asked = self::load_asked();
        if (empty($asked['pending'])) { return; }
        $eligible = self::eligible($config);
        $running = (array)(self::load()['langs'] ?? []);
        $sent = [];
        foreach ((array)$asked['pending'] as $lang => $request) {
            $outcome = $request['outcome'] ?? null;
            if ($outcome === null && !array_key_exists($lang, $eligible)) { $outcome = 'not_served'; }
            // Warmed again since it was asked for, by a step that did not note it.
            if ($outcome === null && !array_key_exists($lang, $running)
                && TradeGear_Store::get_meta(self::MARK . $lang, '') === (string)$eligible[$lang]) { $outcome = 'done'; }
            if ($outcome === null) { continue; }
            $code = TradeGear_Client::report_warm($config, (string)$lang, (string)$request['id'], (string)$outcome,
                isset($request['pages']) ? (int)$request['pages'] : null);
            if ($code === 200 || ($code >= 400 && $code < 500 && !in_array($code, [408, 429], true))) {
                $sent[$lang] = (string)$request['id'];
            }
        }
        if (!$sent) { return; }
        self::update_asked(function (array $asked) use ($sent) {
            foreach ($sent as $lang => $id) {
                if (($asked['pending'][$lang]['id'] ?? '') === $id) { unset($asked['pending'][$lang]); }
                $asked['answered'][$lang] = $id;
            }
            return $asked;
        });
    }

    /** Where a warm-up stands, for the settings page. */
    public static function progress(): array
    {
        $state = self::load();
        if (!$state) { return []; }
        return ['languages' => array_keys((array)$state['langs']), 'phase' => (string)$state['phase'],
            'crawled' => (int)$state['crawled'], 'total' => (int)$state['total']];
    }

    /**
     * Ask for one page's missing text in each language. Returns the languages the engine
     * refused (allowance used up, site paused, language removed), with the status.
     */
    private static function warm_page(array $config, string $path, array $langs): array
    {
        if (!$langs) { return []; }
        $res = wp_remote_get(add_query_arg('tradegear_notrans', '1', rtrim((string)$config['home'], '/') . $path), [
            'timeout'             => self::PAGE_TIMEOUT,
            'redirection'         => 2,
            // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WordPress's own https_local_ssl_verify filter, for a request this site makes to itself.
            'sslverify'           => apply_filters('https_local_ssl_verify', false),
            'user-agent'          => 'sd-translate-warmer',
            'limit_response_size' => 4 * 1024 * 1024,
        ]);
        if (is_wp_error($res) || (int)wp_remote_retrieve_response_code($res) !== 200) { return []; }
        $html = (string)wp_remote_retrieve_body($res);
        if (!TradeGear_Rewriter::is_html_document($html)) { return []; }
        $segments = TradeGear_Extractor::extract($html, $config);
        if (!$segments) { return []; }
        $hashes = [];
        foreach ($segments as $seg) { $hashes[] = $seg['h']; }
        $page = (string)(wp_parse_url($path, PHP_URL_PATH) ?: '/');
        $refused = [];
        foreach ($langs as $lang => $generation) {
            if (TradeGear_Gate::decide((string)$config['mode'], (string)$lang, $page, true, false, $config) !== TradeGear_Gate::TRANSLATE) { continue; }
            $misses = TradeGear_Ajax::misses($segments, TradeGear_Store::load((string)$lang, $hashes));
            if (!$misses) { continue; }
            $code = TradeGear_Client::lookup_now((string)$lang, self::language_url($config, (string)$lang, $path), $misses, $config);
            if ($code >= 400 && $code < 500 && !in_array($code, [400, 408, 429], true)) { $refused[$lang] = $code; }
        }
        return $refused;
    }

    public static function language_url(array $config, string $lang, string $path): string
    {
        $prefix = trim((string)($config['prefix_map'][$lang] ?? $lang), '/');
        return rtrim((string)$config['home'], '/') . '/' . $prefix . $path;
    }

    /**
     * This website's pages, most visited kinds first: home, pages, product categories,
     * products, post categories, posts, then other public content. Tags are left out (thin
     * pages, many of them); a visitor who opens one still gets it translated.
     */
    public static function paths(array $config): array
    {
        $limit = self::limit();
        if ($limit === 0) { return []; }
        $home = rtrim((string)$config['home'], '/');
        $urls = [$home . '/'];
        $types = function_exists('get_post_types') ? array_values(array_diff(get_post_types(['public' => true]), ['attachment'])) : ['page', 'post'];
        $taxonomies = function_exists('get_taxonomies') ? array_values(get_taxonomies(['public' => true, 'hierarchical' => true])) : [];
        $order = [['post', 'page'], ['term', 'product_cat'], ['post', 'product'], ['term', 'category'], ['post', 'post']];
        foreach ($types as $type) { $order[] = ['post', $type]; }
        foreach ($taxonomies as $taxonomy) { $order[] = ['term', $taxonomy]; }
        $seen = [];
        foreach ($order as [$kind, $name]) {
            if (isset($seen[$kind . ':' . $name])) { continue; }
            $seen[$kind . ':' . $name] = true;
            $room = $limit - count($urls);
            if ($room <= 0) { break; }
            if ($kind === 'post' && in_array($name, $types, true)) {
                $posts = get_posts(['post_type' => $name, 'post_status' => 'publish', 'has_password' => false,
                    'posts_per_page' => $room, 'paged' => 1, 'orderby' => $name === 'page' ? 'menu_order' : 'date',
                    'order' => $name === 'page' ? 'ASC' : 'DESC', 'update_post_meta_cache' => false,
                    'update_post_term_cache' => false]);
                foreach ((array)$posts as $post) { $urls[] = (string)get_permalink($post); }
            } elseif ($kind === 'term' && in_array($name, $taxonomies, true) && function_exists('get_terms')) {
                $terms = get_terms(['taxonomy' => $name, 'hide_empty' => true, 'number' => $room]);
                if (is_wp_error($terms)) { continue; }
                foreach ((array)$terms as $term) {
                    $link = get_term_link($term);
                    if (!is_wp_error($link)) { $urls[] = (string)$link; }
                }
            }
        }
        $paths = [];
        foreach ($urls as $url) {
            if ($url !== $home && strpos($url, $home . '/') !== 0) { continue; }   // another host
            $path = substr($url, strlen($home));
            $path = $path === '' ? '/' : $path;
            $bare = (string)(wp_parse_url($path, PHP_URL_PATH) ?: '/');
            if (TradeGear_Rewriter::served_as_file($bare)
                || TradeGear_Rewriter::path_excluded($bare, (array)($config['link_exclusions'] ?? []))) { continue; }
            $paths[$path] = true;
        }
        return array_slice(array_keys($paths), 0, $limit);
    }

    private static function key(): string
    {
        $key = (string)get_option(self::KEY_OPTION, '');
        if (strlen($key) < 32) {
            $key = TradeGear_Testmode::make_token();
            update_option(self::KEY_OPTION, $key, false);
        }
        return $key;
    }

    private static function load(): array
    {
        $state = json_decode(TradeGear_Store::get_meta(self::STATE, ''), true);
        return is_array($state) && !empty($state['langs']) ? $state : [];
    }

    private static function load_asked(): array
    {
        $asked = json_decode(TradeGear_Store::get_meta(self::ASKED, ''), true);
        $asked = is_array($asked) ? $asked : [];
        return ['pending' => (array)($asked['pending'] ?? []), 'answered' => (array)($asked['answered'] ?? [])];
    }

    /** The engine's requests, read-modify-written under their own short lock. */
    private static function update_asked(callable $change): array
    {
        if (!self::lock('asked', 5)) { return self::load_asked(); }
        try {
            $asked = $change(self::load_asked());
            TradeGear_Store::set_meta(self::ASKED, (string)wp_json_encode($asked));
            return $asked;
        } finally {
            self::unlock('asked');
        }
    }

    /** Read-modify-write under a short lock, so a step and a new language cannot lose each other's change. */
    private static function update(callable $change): array
    {
        if (!self::lock('state', 5)) { return self::load(); }
        try {
            $state = $change(self::load());
            TradeGear_Store::set_meta(self::STATE, $state ? (string)wp_json_encode($state) : '');
            return $state;
        } finally {
            self::unlock('state');
        }
    }

    private static function lock_name(string $name): string
    {
        return 'tradegear_warm_' . $name . '_' . md5(TradeGear_Store::meta_table());
    }

    private static function lock(string $name, int $wait): bool
    {
        global $wpdb;
        if (!isset($wpdb)) { return true; }
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Database advisory locks must execute on this connection and cannot be cached.
        $row = $wpdb->get_row($wpdb->prepare('SELECT GET_LOCK(%s, %d) AS acquired', self::lock_name($name), $wait), ARRAY_A);
        return $row && (int)$row['acquired'] === 1;
    }

    private static function unlock(string $name): void
    {
        global $wpdb;
        if (!isset($wpdb)) { return; }
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Release the database advisory lock on this connection.
        $wpdb->get_row($wpdb->prepare('SELECT RELEASE_LOCK(%s) AS released', self::lock_name($name)), ARRAY_A);
    }
}
