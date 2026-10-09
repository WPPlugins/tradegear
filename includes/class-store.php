<?php
/**
 * TradeGear — translation store (wpdb-backed, wp_cache in front).
 *
 * One row per (site_lang, hash): source is kept for admin visibility and
 * debugging, target/status/version for serving. Lookup is ONE IN-query per
 * request; wp_cache is layered in front with short-TTL negative entries so
 * repeated misses (untranslated pages) don't hammer the DB under traffic.
 */

if (!defined('ABSPATH')) { exit; }
if (!defined('TRADEGEAR_LOADED')) { header('HTTP/1.1 403 Forbidden'); exit; }

class TradeGear_Store
{
    const TABLE      = 'tradegear_translations';
    const META_TABLE = 'tradegear_meta';
    /** The names before 0.13.0; an upgrade renames them in place (create_tables). */
    const LEGACY_TABLE      = 'sd_translations';
    const LEGACY_META_TABLE = 'sd_meta';
    /** Recorded in the sd_translate_schema option once the tables are current. */
    const SCHEMA_VERSION = '3';
    const NEG_TTL    = 60;     // negative-entry TTL
    const POS_TTL    = 3600;   // positive-entry TTL

    /** CREATE TABLE statements (run on boot, IF NOT EXISTS). */
    public static function schema(): array
    {
        global $wpdb;
        // Outside WordPress (CLI tests) $wpdb is unset; method_exists(null)
        // itself throws on PHP 8, so guard with isset first.
        $charset = (isset($wpdb) && is_object($wpdb) && defined('DB_CHARSET'))
            ? preg_replace('/[^a-zA-Z0-9_]/', '', (string)DB_CHARSET) : 'utf8mb4';
        $t  = '`' . str_replace('`', '``', self::table()) . '`';
        $mt = '`' . str_replace('`', '``', self::meta_table()) . '`';
        return [
            "CREATE TABLE IF NOT EXISTS {$t} (
                site_lang VARCHAR(24) NOT NULL,
                hash CHAR(64) NOT NULL,
                source MEDIUMTEXT NOT NULL,
                target MEDIUMTEXT NULL,
                status VARCHAR(16) NOT NULL DEFAULT 'queued',
                version BIGINT UNSIGNED NOT NULL DEFAULT 0,
                updated_at DATETIME NOT NULL,
                PRIMARY KEY (site_lang, hash),
                KEY idx_status (status)
            ) DEFAULT CHARACTER SET {$charset}",
            "CREATE TABLE IF NOT EXISTS {$mt} (
                meta_key VARCHAR(64) NOT NULL,
                meta_value LONGTEXT NOT NULL,
                PRIMARY KEY (meta_key)
            ) DEFAULT CHARACTER SET {$charset}",
        ];
    }

    public static function table(): string
    {
        global $wpdb;
        if (isset($wpdb->prefix)) { return $wpdb->prefix . self::TABLE; }
        return 'wp_' . self::TABLE;
    }

    public static function meta_table(): string
    {
        global $wpdb;
        if (isset($wpdb->prefix)) { return $wpdb->prefix . self::META_TABLE; }
        return 'wp_' . self::META_TABLE;
    }

    /**
     * Create the store tables if missing. Called from the activation hook
     * and (self-healing, cheap CREATE IF NOT EXISTS) whenever the admin
     * page registers — so an install that went live via an earlier version
     * without the hook still gets its tables.
     */
    public static function create_tables(): void
    {
        global $wpdb;
        if (!isset($wpdb) || !is_object($wpdb)) { return; }
        self::rename_legacy_tables();
        foreach (self::schema() as $sql) {
            // schema() quotes identifiers and allowlists the charset; no request data enters this DDL.
            // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLType.UnescapedVariables, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery -- Creating this plugin's own tables has no WordPress data API or cache.
            $wpdb->query($sql);
        }
        $schema = function_exists('get_option') ? (string)get_option('sd_translate_schema', '') : '';
        if ($schema !== '2' && $schema !== self::SCHEMA_VERSION
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.DirectDatabaseQuery.SchemaChange -- Versioned migration of the plugin's own translation table (a shorter column before schema 2).
            && $wpdb->query($wpdb->prepare('ALTER TABLE %i MODIFY site_lang VARCHAR(24) NOT NULL', self::table())) === false) {
            return;
        }
        if (function_exists('update_option')) { update_option('sd_translate_schema', self::SCHEMA_VERSION); }
    }

    /**
     * Admin requests self-heal the tables, but only until the current schema version is
     * recorded: after that no DDL runs on ordinary admin page loads.
     */
    public static function ensure_schema(): void
    {
        if (function_exists('get_option') && (string)get_option('sd_translate_schema', '') === self::SCHEMA_VERSION) { return; }
        self::create_tables();
    }

    /**
     * 0.13.0 renamed the tables. An upgraded install keeps every row: each old table is
     * renamed in place, once. When the new table already exists — the new package was
     * activated once before the old one was retired — an empty one is dropped and the old
     * table takes its place; one that already holds rows absorbs the old rows (its own win
     * on a clash) and the old table is dropped. Either way the old names disappear.
     */
    private static function rename_legacy_tables(): void
    {
        global $wpdb;
        if (!method_exists($wpdb, 'get_var') || !method_exists($wpdb, 'prepare')) { return; }
        $prefix = isset($wpdb->prefix) ? (string)$wpdb->prefix : 'wp_';
        $like = method_exists($wpdb, 'esc_like') ? [$wpdb, 'esc_like'] : 'strval';
        $exists = function (string $name) use ($wpdb, $like): bool {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Schema introspection of this plugin's own tables; nothing to cache.
            return $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $like($name))) === $name;
        };
        foreach ([self::LEGACY_TABLE => self::TABLE, self::LEGACY_META_TABLE => self::META_TABLE] as $old => $new) {
            $old_name = $prefix . $old;
            $new_name = $prefix . $new;
            if (!$exists($old_name)) { continue; }
            if ($exists($new_name)) {
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- One-time upgrade step on this plugin's own table.
                $rows = (int)$wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM %i', $new_name));
                if ($rows > 0) {
                    // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- One-time upgrade step on this plugin's own tables.
                    if ($wpdb->query($wpdb->prepare('INSERT IGNORE INTO %i SELECT * FROM %i', $new_name, $old_name)) === false) { continue; }
                    // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.DirectDatabaseQuery.SchemaChange -- The old table's rows were just merged.
                    $wpdb->query($wpdb->prepare('DROP TABLE %i', $old_name));
                    continue;
                }
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.DirectDatabaseQuery.SchemaChange -- Empty table created by an earlier activation; the old one takes its place.
                if ($wpdb->query($wpdb->prepare('DROP TABLE %i', $new_name)) === false) { continue; }
            }
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.DirectDatabaseQuery.SchemaChange -- One-time rename of this plugin's own table on upgrade; the rows are kept.
            $wpdb->query($wpdb->prepare('RENAME TABLE %i TO %i', $old_name, $new_name));
        }
    }

    /**
     * Fetch translations for a batch of hashes. wp_cache first (including
     * negative entries), then one IN-query for the remaining misses.
     * Returns hash => ['target' =>, 'status' =>] for rows found.
     */
    public static function load(string $lang, array $hashes): array
    {
        global $wpdb;
        return self::locked($lang, function () use ($lang, $hashes) {
        $out = [];
        $need = [];
        $generation = self::generation($lang);
        global $wpdb;
        foreach (array_unique($hashes) as $h) {
            $h = (string)$h;
            $cached = self::cache_get($lang, $h, $generation);
            if ($cached === false) { $need[] = $h; continue; }
            if ($cached !== null) { $out[$h] = $cached; } // negative entry => known miss
        }
        if ($need && isset($wpdb)) {
            $placeholders = implode(', ', array_fill(0, count($need), '%s'));
            // Only placeholder tokens are interpolated; every hash and the table identifier is prepared.
            // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- The variable-length list contains only %s placeholders, with a matching value per hash.
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Custom-table cache misses; cache is populated below.
            $rows = $wpdb->get_results($wpdb->prepare(
                "SELECT hash, target, status FROM %i WHERE site_lang = %s AND hash IN ($placeholders)",
                array_merge([self::table(), $lang], $need)
            ), ARRAY_A);
            // phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
            foreach ((array)$rows as $row) {
                $entry = ['target' => (string)$row['target'], 'status' => (string)$row['status']];
                $out[$row['hash']] = $entry;
                self::cache_set($lang, (string)$row['hash'], $entry, $generation);
            }
            $found = [];
            foreach ((array)$rows as $row) { $found[$row['hash']] = true; }
            foreach ($need as $h) {
                if (!isset($found[$h])) { self::cache_set($lang, $h, null, $generation); } // negative
            }
        }
        return $out;
        }, []);
    }

    /** Apply one changes?page (engine GET /changes?since=) item batch. */
    public static function upsert_changes(string $lang, array $items): int
    {
        global $wpdb;
        if (!$items || !isset($wpdb)) { return 0; }
        $t = self::table();
        $n = 0;
        $generation = self::generation($lang);
        foreach ($items as $item) {
            $h = (string)($item['h'] ?? '');
            if (!preg_match('/^[0-9a-f]{64}$/', $h)) { continue; }
            $target = ($item['t'] ?? null) !== null ? (string)$item['t'] : null;
            $status = (string)($item['status'] ?? 'queued');
            $version = (int)($item['version'] ?? 0);
            $source = (string)($item['s'] ?? '');
            // Existing source is NOT clobbered by an empty changes row.
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Read current source inside a serialized synchronization; a cached source could overwrite a newer edit.
            $existing = $wpdb->get_row($wpdb->prepare(
                'SELECT source FROM %i WHERE site_lang = %s AND hash = %s',
                $t, $lang, $h
            ), ARRAY_A);
            if ($existing && $source === '') { $source = (string)$existing['source']; }
            $now = function_exists('current_time') ? (string)current_time('mysql') : gmdate('Y-m-d H:i:s');
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Custom translation table write; the corresponding object-cache entry is updated below.
            $written = $wpdb->query($wpdb->prepare(
                'REPLACE INTO %i (site_lang, hash, source, target, status, version, updated_at)'
                . ' VALUES (%s, %s, %s, %s, %s, %d, %s)',
                $t, $lang, $h, $source, $target, $status, $version, $now
            ));
            if ($written === false) { break; }
            self::cache_set($lang, $h, ['target' => (string)$target, 'status' => $status], $generation);
            $n++;
        }
        return $n;
    }

    /** Serialize polling, resets and cache fills across PHP workers. */
    private static function locked(string $lang, callable $work, $fallback)
    {
        global $wpdb;
        if (!isset($wpdb)) { return $work(); }
        $key = 'tradegear_lock_' . md5(self::table() . ':' . $lang);
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Database advisory locks must execute on this connection and cannot be cached.
        $row = $wpdb->get_row($wpdb->prepare('SELECT GET_LOCK(%s, 2) AS acquired', $key), ARRAY_A);
        if (!$row || (int)$row['acquired'] !== 1) { return $fallback; }
        try { return $work(); }
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Release the database advisory lock on this connection.
        finally { $wpdb->get_row($wpdb->prepare('SELECT RELEASE_LOCK(%s) AS released', $key), ARRAY_A); }
    }

    public static function generation(string $lang): int
    {
        return (int)self::get_meta('generation:' . $lang, '0');
    }

    /** Called only while holding the language lock. Purge stored and cached targets. */
    private static function reset_locked(string $lang, int $generation): bool
    {
        global $wpdb;
        $old_generation = self::generation($lang);
        if ($generation <= $old_generation) { return true; }
        // Bound memory even for a large catalogue; deleting cached entries first
        // is safe because readers hold the same lock.
        $after = '';
        do {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Enumerate custom-table rows to invalidate every object-cache entry before a reset.
            $rows = $wpdb->get_results($wpdb->prepare('SELECT hash FROM %i WHERE site_lang = %s AND hash > %s ORDER BY hash LIMIT 500', self::table(), $lang, $after), ARRAY_A);
            if ($rows === null) { return false; }
            foreach ($rows as $row) {
                if (function_exists('wp_cache_delete')) { wp_cache_delete(self::ck($lang, $row['hash'], $old_generation), 'sd_translate'); }
                $after = $row['hash'];
            }
        } while (count($rows) === 500);
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Custom-table reset; object-cache entries were invalidated above.
        if ($wpdb->query($wpdb->prepare('DELETE FROM %i WHERE site_lang = %s', self::table(), $lang)) === false) { return false; }
        self::set_meta('version:' . $lang, '0');
        self::set_meta('generation:' . $lang, (string)$generation);
        // Includes negative cache entries, which have no database row.
        // Versioned keys make those unreachable immediately; they expire in 60s.
        return self::generation($lang) === $generation;
    }

    public static function reset_language(string $lang, int $generation): bool
    {
        return self::locked($lang, fn() => self::reset_locked($lang, $generation), false);
    }

    /** A delayed HTTP response from before a reset must never restore a batch. */
    public static function apply_page(string $lang, array $data): array
    {
        return self::locked($lang, function () use ($lang, $data) {
            $generation = (int)($data['generation'] ?? 0);
            if ($generation < self::generation($lang)
                || !self::reset_locked($lang, $generation)) { return ['written' => 0, 'ok' => false]; }
            $since = (int)self::get_meta('version:' . $lang, '0');
            $items = empty($data['removed']) ? $data['items'] : [];
            $written = self::upsert_changes($lang, $items);
            $ok = $written === count($items);
            if ($ok) {
                foreach ($items as $item) { $since = max($since, (int)($item['version'] ?? 0)); }
            }
            self::set_meta('version:' . $lang, (string)$since);
            return ['written' => $written, 'ok' => $ok, 'since' => $since];
        }, ['written' => 0, 'ok' => false]);
    }

    /** Remember the engine's version watermark for a language. */
    public static function set_meta(string $key, string $value): void
    {
        global $wpdb;
        if (!isset($wpdb)) { return; }
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Synchronization watermarks in the custom metadata table must remain authoritative across workers.
        $wpdb->query($wpdb->prepare(
            'REPLACE INTO %i (meta_key, meta_value) VALUES (%s, %s)',
            self::meta_table(), $key, $value
        ));
    }

    public static function get_meta(string $key, string $default = ''): string
    {
        global $wpdb;
        if (!isset($wpdb)) { return $default; }
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Read the authoritative synchronization watermark; caching would allow stale generations after reset.
        $row = $wpdb->get_row($wpdb->prepare(
            'SELECT meta_value FROM %i WHERE meta_key = %s', self::meta_table(), $key
        ), ARRAY_A);
        return $row ? (string)$row['meta_value'] : $default;
    }

    /** Row counts per status (admin status box). */
    public static function counts(string $lang): array
    {
        global $wpdb;
        if (!isset($wpdb)) { return []; }
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Administrator-only status query against the custom table; show current counts, not a stale snapshot.
        $rows = $wpdb->get_results($wpdb->prepare(
            'SELECT status, COUNT(*) AS n FROM %i WHERE site_lang = %s GROUP BY status',
            self::table(), $lang
        ), ARRAY_A);
        $out = [];
        foreach ((array)$rows as $r) { $out[$r['status']] = (int)$r['n']; }
        return $out;
    }

    private static function ck(string $lang, string $hash, int $generation): string
    {
        return 'tradegear:' . $lang . ':' . ($generation ? 'g' . $generation . ':' : '') . $hash;
    }

    /** @return array|false|null  entry | not-in-cache (false) | negative (null) */
    private static function cache_get(string $lang, string $hash, int $generation)
    {
        if (!function_exists('wp_cache_get')) { return false; }
        $v = wp_cache_get(self::ck($lang, $hash, $generation), 'sd_translate');
        if ($v === false) { return false; }
        return $v === '__miss__' ? null : $v;
    }

    /** $entry null records a negative entry (short TTL). */
    private static function cache_set(string $lang, string $hash, ?array $entry, int $generation): void
    {
        if (!function_exists('wp_cache_set')) { return; }
        if ($entry === null) {
            wp_cache_set(self::ck($lang, $hash, $generation), '__miss__', 'sd_translate', self::NEG_TTL);
        } else {
            wp_cache_set(self::ck($lang, $hash, $generation), $entry, 'sd_translate', self::POS_TTL);
        }
    }
}
