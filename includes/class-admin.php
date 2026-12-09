<?php
/**
 * TradeGear — admin page (WP glue).
 *
 * Settings live in the 'sd_translate' option (layered under the optional
 * uploads config file's constants, which win). The page holds the engine
 * credentials like any hosted translation plugin (Weglot model), shows the
 * gate status, a copyable test link, token rotation, per-language store
 * counts, and the basic controls the rollout plan requires.
 */

if (!defined('ABSPATH')) { exit; }
if (!defined('TRADEGEAR_LOADED')) { header('HTTP/1.1 403 Forbidden'); exit; }

class TradeGear_Admin
{
    const CAP = 'manage_options';

    public static function register(): void
    {
        TradeGear_Store::ensure_schema(); // self-heal, once per schema version (see class-store.php)
        add_action('admin_menu', [self::class, 'menu']);
        add_filter('plugin_action_links_' . plugin_basename(TRADEGEAR_FILE), [self::class, 'action_links']);
        add_action('admin_init', [self::class, 'privacy_policy']);
        add_action('admin_post_sd_translate_save', [self::class, 'handle_save']);
        add_action('admin_post_tradegear_features', [self::class, 'handle_features']);
        add_action('admin_post_sd_translate_language', [self::class, 'handle_language']);
        add_action('admin_post_sd_translate_refresh', [self::class, 'handle_refresh']);
        add_action('admin_post_tradegear_seo_check', [self::class, 'handle_seo_check']);
    }

    public static function menu(): void
    {
        add_options_page(__('TradeGear', 'tradegear'), __('TradeGear', 'tradegear'), self::CAP, 'sd-translate', [self::class, 'render']);
    }

    /** Public navigation context only. Pairing codes and credentials never go in URLs. */
    public static function account_url(bool $signup = false): string
    {
        $dashboard = TradeGear_Config::dashboard_url();
        // A malformed configuration must not turn this into a relative URL that
        // resolves against wp-admin. Same fallback as TradeGear_Config::document_url().
        $origin = TradeGear_Assistant::origin($dashboard);
        $url = $signup ? ($origin !== '' ? $origin : 'https://app.tradegear.org') . '/translations' : $dashboard;
        $url = add_query_arg([
            'from' => 'wordpress',
            'site_url' => TradeGear_Assistant::origin(home_url('/')),
            'wp_admin' => admin_url('options-general.php?page=sd-translate'),
        ], $url);
        return $signup ? $url . '#signup' : $url;
    }

    public static function action_links(array $links): array
    {
        if (!current_user_can(self::CAP)) { return $links; }
        return array_merge([
            'settings' => '<a href="' . esc_url(self::account_url()) . '" target="_blank" rel="noopener noreferrer">' . esc_html__('Settings', 'tradegear') . '</a>',
            'setup' => '<a href="' . esc_url(admin_url('options-general.php?page=sd-translate')) . '">' . esc_html__('Plugin setup', 'tradegear') . '</a>',
        ], $links);
    }

    /** Suggested text for the site's privacy-policy editor, never published automatically. */
    public static function privacy_policy(): void
    {
        if (!function_exists('wp_add_privacy_policy_content')) { return; }
        // The provider's own documents are the ones to link to; a shop's notice should
        // describe what it enabled and point at them rather than copy them.
        $privacy = TradeGear_Config::document_url('privacy');
        $terms = TradeGear_Config::document_url('terms');
        $links = ($privacy === '' || $terms === '') ? '' : '<p>' . sprintf(
            /* translators: 1: URL of the provider's privacy policy, 2: URL of the provider's service terms. */
            __('Our service provider\'s privacy policy is at <a href="%1$s">%1$s</a> and its service terms at <a href="%2$s">%2$s</a>.', 'tradegear'),
            esc_url($privacy), esc_url($terms)
        ) . '</p>';
        wp_add_privacy_policy_content('TradeGear', wp_kses_post(
            __('<p>When enabled, TradeGear sends page text and URLs to its translation service. Its optional assistant sends chat messages, language and a random session identifier to its assistant service, and loads a hosted chat page when opened. If a visitor asks the shop to follow up through the assistant, their email address and relevant messages are sent to TradeGear so the shop can handle the request. If knowledge synchronization is enabled, public pages and visible products (including descriptions, prices and availability) are synchronized. Review and describe the services you actually enable.</p><p>The tradegear_lang cookie remembers a language for 30 days. A test link can set an tradegear_test authorization cookie. Opening chat can set an tradegear_assistant_visitor session cookie for up to seven days. Chat uses local hashed rate-limit counters. Deactivating the plugin sends the site identifier and a short reason to the translation service, which pauses this website there, and it pauses subscription billing so a paused period is not charged; activating it again reports the website as back on the same credentials. Deactivation preserves settings and translations and erases no remote data.</p>', 'tradegear') . '<p>' . __('TradeGear keeps a bounded technical log locally for seven days, without customer content or visitor identifiers. If the site administrator opts in to diagnostic sharing, technical event categories, HTTP statuses, plugin version and timestamps are sent to TradeGear and associated with this registered website in Google Cloud Logging. Diagnostic sharing is optional and can be turned off in Settings → TradeGear.', 'tradegear') . '</p>' . $links
        ));
    }

    public static function test_link(array $config): string
    {
        $token = (string)($config['test_token'] ?? '');
        if ($token === '') { return ''; }
        $home = (string)($config['home'] ?? '');
        $enabled = TradeGear_Config::enabled_languages($config);
        $lang = (string)($enabled[0] ?? '');
        if ($lang === '') { return ''; }
        $prefix = (string)($config['prefix_map'][$lang] ?? $lang);
        $path = (string)(($config['test_paths'] ?? ['/'])[0] ?? '/');
        return rtrim($home, '/') . '/' . $prefix . $path . '?tradegear_test=' . $token;
    }

    public static function handle_save(): void
    {
        if (!current_user_can(self::CAP)) { wp_die(esc_html__('Forbidden', 'tradegear')); }
        check_admin_referer('sd_translate_save');

        $option = get_option('sd_translate', []);
        if (!is_array($option)) { $option = []; }

        $mode = sanitize_text_field(wp_unslash($_POST['mode'] ?? 'off'));
        $option['mode'] = in_array($mode, ['off', 'test', 'live'], true) ? $mode : 'off';

        $option['test_access'] = (sanitize_text_field(wp_unslash($_POST['test_access'] ?? '')) === 'admins') ? 'admins' : 'admins+link';

        $paths = sanitize_textarea_field(wp_unslash($_POST['test_paths'] ?? ''));
        $option['test_paths'] = array_values(array_filter(array_map('trim', preg_split('/\r?\n/', $paths))));

        $langs = map_deep(wp_unslash((array)($_POST['languages'] ?? [])), 'sanitize_text_field');
        $clean = [];
        $config = TradeGear_Config::load();
        foreach (array_keys($config['languages']) as $code) {
            $clean[$code] = [
                'enabled'   => !empty($config['account_managed']) || !empty($langs[$code]['enabled']),
                'indexable' => !empty($langs[$code]['indexable']),
            ];
        }
        $option['languages'] = $clean;
        $option['show_credit'] = !empty($_POST['show_credit']);

        if (!empty($_POST['rotate_token'])) {
            $option['test_token'] = TradeGear_Testmode::make_token();
        }

        if (TradeGear_Config::manual_connection()) {
            // Custom deployments only. Normal setup gets credentials from pairing.
            // URL + site are ordinary settings; the API token is paste-to-set and
            // never rendered back (blank submit keeps the stored one).
            $engine_url = trim(sanitize_text_field(wp_unslash($_POST['engine_url'] ?? '')));
            if (isset($_POST['engine_url'])) { $option['engine_url'] = $engine_url === '' ? '' : rtrim(esc_url_raw($engine_url, ['https', 'http']), '/'); }

            // Empty is meaningful now (= identify by domain), so it must be
            // saved rather than skipped as an accidental blank.
            if (isset($_POST['site'])) { $option['site'] = trim(sanitize_text_field(wp_unslash($_POST['site']))); }

            $api_token = trim(sanitize_text_field(wp_unslash($_POST['api_token'] ?? '')));
            if ($api_token !== '') { $option['token'] = $api_token; }
        }

        update_option('sd_translate', $option);
        wp_safe_redirect(add_query_arg('page', 'sd-translate', admin_url('options-general.php')) . '&updated=1');
        exit;
    }

    public static function handle_refresh(): void
    {
        if (!current_user_can(self::CAP)) { wp_die(esc_html__('Forbidden', 'tradegear')); }
        check_admin_referer('sd_translate_refresh');
        $ok = TradeGear_Client::sync_configuration(TradeGear_Bootstrap::config());
        set_transient('sd_translate_notice', $ok ? 'Account settings and translation resets synchronized.'
            : 'Unable to refresh. Check the connection; existing settings were kept.', 60);
        wp_safe_redirect(admin_url('options-general.php?page=sd-translate'));
        exit;
    }

    public static function handle_language(): void
    {
        if (!current_user_can(self::CAP)) { wp_die(esc_html__('Forbidden', 'tradegear')); }
        check_admin_referer('sd_translate_language');
        $operation = sanitize_text_field(wp_unslash($_POST['operation'] ?? ''));
        if ($operation !== 'add' && empty($_POST['confirm_delete'])) { wp_die(esc_html__('Confirm deletion before continuing.', 'tradegear')); }
        $result = TradeGear_Client::language_action(TradeGear_Bootstrap::config(), strtolower(trim(sanitize_text_field(wp_unslash($_POST['language'] ?? '')))), $operation);
        $message = $result['error'] ?? (!empty($result['purgeAfter'])
            ? 'Language turned off. Translations are retained for 12 hours; add the language again before then to restore them.'
            : (!empty($result['cachePending'])
            ? 'Batch deleted. Engine memory cleanup will retry at the next settings refresh.'
            : 'Language updated. The selected translation batch and local targets were cleared where requested.'));
        set_transient('sd_translate_notice', $message, 60);
        wp_safe_redirect(admin_url('options-general.php?page=sd-translate'));
        exit;
    }

    /** Settings -> TradeGear: "Run SEO verification" — loopback fetch + contract checks. */
    public static function handle_seo_check(): void
    {
        if (!current_user_can(self::CAP)) { wp_die(esc_html__('Forbidden', 'tradegear')); }
        check_admin_referer('tradegear_seo_check');
        $report = TradeGear_SEO_Check::run(TradeGear_Bootstrap::config());
        $report['time'] = current_time('mysql');
        set_transient('tradegear_seo_report', $report, 30 * MINUTE_IN_SECONDS);
        wp_safe_redirect(admin_url('options-general.php?page=sd-translate') . '&seo_check=1');
        exit;
    }

    public static function render(): void
    {
        $config = TradeGear_Bootstrap::config();
        if (!TradeGear_Config::manual_connection()) { self::render_simple($config); return; }
        $counts = [];
        foreach (TradeGear_Config::enabled_languages($config) as $lang) {
            $counts[$lang] = TradeGear_Store::counts($lang);
        }
        $link = self::test_link($config);
        ?>
        <div class="wrap">
        <h1><?php esc_html_e('TradeGear', 'tradegear'); ?></h1>
        <p><?php esc_html_e('Manage your languages, translation preferences and subscription in your TradeGear dashboard. Connect this plugin and enable its features here in WordPress.', 'tradegear'); ?></p>
        <p><a class="button button-primary" href="<?php echo esc_url(self::account_url()); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e('Open dashboard', 'tradegear'); ?></a>
        <a class="button" href="<?php echo esc_url(self::account_url(true)); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e('Create a TradeGear account', 'tradegear'); ?></a></p>
        <div class="notice notice-info inline"><p><strong><?php esc_html_e('External service:', 'tradegear'); ?></strong>
        <?php esc_html_e('Connecting sends this site\'s origin and connection code to TradeGear. Enabling translation sends page text and URLs; enabling knowledge synchronization sends the selected public pages and products. If you turn on order help in your TradeGear dashboard, the details of an order are sent when a customer asks about it. Opening chat loads the hosted TradeGear page; messages are sent through this site to the assistant service. Features stay off until you enable them.', 'tradegear'); ?></p>
        <p><?php esc_html_e('Review the plugin readme\'s external-services section and your provider\'s terms and privacy policy before connecting. Hosted service:', 'tradegear'); ?> <a href="<?php echo esc_url(TradeGear_Config::document_url('service')); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e('TradeGear service and account information', 'tradegear'); ?></a>.</p></div>
        <?php $notice = get_transient('sd_translate_notice'); if ($notice): ?>
        <div class="notice notice-info"><p><?php echo esc_html($notice); ?></p></div>
        <?php endif; ?>
        <?php TradeGear_Connect::render_settings(); ?>
        <?php TradeGear_Diagnostics::render(); ?>
        <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
            <input type="hidden" name="action" value="sd_translate_refresh">
            <?php wp_nonce_field('sd_translate_refresh'); submit_button(__('Refresh account settings', 'tradegear'), 'secondary', 'submit', false); ?>
        </form>
        <h2><?php esc_html_e('Translation', 'tradegear'); ?></h2>
        <p><?php esc_html_e('Mode:', 'tradegear'); ?> <strong><?php echo esc_html($config['mode']); ?></strong> —
        <em><?php esc_html_e('off', 'tradegear'); ?></em> <?php esc_html_e('kills everything;', 'tradegear'); ?> <em><?php esc_html_e('test', 'tradegear'); ?></em> <?php esc_html_e('serves allowlisted paths to authorised visitors;', 'tradegear'); ?>
        <em><?php esc_html_e('live', 'tradegear'); ?></em> <?php esc_html_e('translates for everyone (minus excluded paths).', 'tradegear'); ?></p>
        <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
            <input type="hidden" name="action" value="sd_translate_save">
            <?php wp_nonce_field('sd_translate_save'); ?>
            <table class="form-table">
                <tr><th><?php esc_html_e('Mode', 'tradegear'); ?></th><td>
                    <?php foreach (['off', 'test', 'live'] as $m): ?>
                    <label><input type="radio" name="mode" value="<?php echo esc_attr($m); ?>"
                        <?php checked($config['mode'], $m); ?>> <?php echo esc_html($m); ?></label><?php esc_html_e('  ', 'tradegear'); ?>
                    <?php endforeach; ?>
                </td></tr>
                <tr><th><?php esc_html_e('Optional credit', 'tradegear'); ?></th><td>
                    <label><input type="checkbox" name="show_credit" value="1" <?php checked(!empty($config['show_credit'])); ?>>
                    <?php esc_html_e('Show a Powered by TradeGear link in the language switcher', 'tradegear'); ?></label>
                </td></tr>
                <tr><th><?php esc_html_e('Test access', 'tradegear'); ?></th><td>
                    <label><input type="radio" name="test_access" value="admins+link"
                        <?php checked($config['test_access'], 'admins+link'); ?>> <?php esc_html_e('admins + secret link', 'tradegear'); ?></label><?php esc_html_e('  ', 'tradegear'); ?>
                    <label><input type="radio" name="test_access" value="admins"
                        <?php checked($config['test_access'], 'admins'); ?>> <?php esc_html_e('admins only', 'tradegear'); ?></label>
                </td></tr>
                <tr><th><?php esc_html_e('Test paths', 'tradegear'); ?><br><em><?php esc_html_e('one per line, /path/* allowed', 'tradegear'); ?></em></th><td>
                    <textarea name="test_paths" rows="4" class="large-text"><?php
                        echo esc_textarea(implode("\n", (array)$config['test_paths'])); ?></textarea>
                </td></tr>
                <tr><th><?php esc_html_e('Languages', 'tradegear'); ?></th><td>
                    <?php foreach ($config['languages'] as $code => $meta): ?>
                    <?php if (!empty($config['account_managed'])): ?>
                    <strong><?php echo esc_html($config['native_names'][$code] ?? strtoupper($code)); ?></strong> <?php esc_html_e('— enabled in account ', 'tradegear'); ?>
                    <?php else: ?>
                    <label><input type="checkbox" name="languages[<?php echo esc_attr($code); ?>][enabled]" value="1"
                        <?php checked(!empty($meta['enabled'])); ?>> <?php echo esc_html(strtoupper($code)); ?> <?php esc_html_e('enabled', 'tradegear'); ?></label>&nbsp;
                    <?php endif; ?>
                    <label><input type="checkbox" name="languages[<?php echo esc_attr($code); ?>][indexable]" value="1"
                        <?php checked(!empty($meta['indexable'])); ?>> <?php esc_html_e('indexable', 'tradegear'); ?></label><br>
                    <?php endforeach; ?>
                </td></tr>
                <tr><th><?php esc_html_e('Test link', 'tradegear'); ?></th><td>
                    <?php if ($link): ?>
                    <input type="text" readonly class="large-text" value="<?php echo esc_attr($link); ?>">

                    <?php else: ?>
                    <em><?php esc_html_e('No test link generated yet.', 'tradegear'); ?></em>
                    <?php endif; ?>
                </td></tr>
                <tr><th><?php esc_html_e('Test token', 'tradegear'); ?></th><td><label><input type="checkbox" name="rotate_token" value="1"> <?php esc_html_e('Generate / rotate test link (invalidates old links)', 'tradegear'); ?></label></td></tr>
                <tr><th><?php esc_html_e('Store', 'tradegear'); ?></th><td>
                    <?php foreach ($counts as $lang => $c): ?>
                    <strong><?php echo esc_html(strtoupper($lang)); ?></strong>:
                    <?php foreach ($c as $status => $n): echo esc_html("$status=$n "); endforeach; ?>
                    <?php endforeach; ?>
                </td></tr>
            </table>
            <?php if (TradeGear_Config::manual_connection()): ?>
            <details data-sd-advanced><summary><?php esc_html_e('Advanced connection settings', 'tradegear'); ?></summary>
            <p><?php esc_html_e('Pairing fills these values automatically. Optional config-file constants override saved values.', 'tradegear'); ?></p>
            <table class="form-table">
                <tr><th><?php esc_html_e('Engine', 'tradegear'); ?></th><td>
                    <?php $sd_auto_site = TradeGear_Config::domain_key(
                        function_exists('home_url') ? (string)home_url('/') : ''
                    ); ?>
                    <label><?php esc_html_e('Site key', 'tradegear'); ?><br>
                    <input type="text" name="site" value="<?php echo esc_attr($config['site']); ?>"
                        placeholder="<?php echo esc_attr($sd_auto_site); ?>" class="regular-text"></label><br>
                    <p class="description"><?php esc_html_e('Leave blank to identify this site by its own domain (', 'tradegear'); ?><code><?php echo esc_html($sd_auto_site); ?></code><?php esc_html_e('). Only set a value to pin a legacy namespace — a hand-typed key that does not match this site files its translations under another site\'s content.', 'tradegear'); ?></p><br>
                    <label><?php esc_html_e('Engine URL', 'tradegear'); ?><br>
                    <input type="text" name="engine_url" value="<?php echo esc_attr($config['engine_url']); ?>"
                        placeholder="https://dashboard.example.com/api/translate" class="regular-text"></label><br><br>
                    <label><?php esc_html_e('API token', 'tradegear'); ?><br>
                    <input type="password" name="api_token" autocomplete="new-password"
                        placeholder="<?php echo !empty($config['token']) ? esc_attr__('configured — paste a new one to rotate', 'tradegear') : esc_attr__('paste the TRANSLATION_API_TOKEN', 'tradegear'); ?>"
                        class="regular-text"></label>
                    <p class="description"><?php esc_html_e('Currently:', 'tradegear'); ?> <strong><?php echo !empty($config['token']) ? esc_attr__('configured', 'tradegear') : esc_attr__('not set', 'tradegear'); ?></strong> <?php esc_html_e('— Supplied by pairing, or your legacy engine configuration. Leave blank to keep the stored token.', 'tradegear'); ?></p>
                    <?php if (empty($config['engine_url']) || empty($config['token'])): ?>
                    <p class="description"><?php esc_html_e('The layer stays dormant until site + URL + token are all set.', 'tradegear'); ?></p>
                    <?php endif; ?>
                </td></tr>
            </table></details>
            <?php endif; ?>
            <?php submit_button(); ?>
        </form>

        <details data-sd-language-batches><summary><?php esc_html_e('Translation batches', 'tradegear'); ?></summary>
        <p><?php esc_html_e('Clear deletes all stored translations for this language, including reviewed and imported text. New visits can regenerate them. Remove stops translating now and retains the batch for 12 hours. Add the language back within that window to keep it. Other languages, assistant knowledge and existing invoices are preserved.', 'tradegear'); ?></p>
        <?php foreach ($config['languages'] as $code => $meta): ?>
        <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
            <input type="hidden" name="action" value="sd_translate_language">
            <input type="hidden" name="language" value="<?php echo esc_attr($code); ?>">
            <?php wp_nonce_field('sd_translate_language'); ?>
            <p><strong><?php echo esc_html(strtoupper($code)); ?></strong>
            <label><input type="checkbox" name="confirm_delete" value="1" required> <?php esc_html_e('Confirm deletion of this language\'s translations', 'tradegear'); ?></label>
            <button class="button" name="operation" value="clear"><?php esc_html_e('Clear translations', 'tradegear'); ?></button>
            <?php if (empty($config['account_managed'])): ?>
            <button class="button" name="operation" value="remove"><?php esc_html_e('Remove language', 'tradegear'); ?></button>
            <?php endif; ?></p>
        </form>
        <?php endforeach; ?>
        <?php if (empty($config['account_managed'])): ?>
        <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
            <input type="hidden" name="action" value="sd_translate_language">
            <input type="hidden" name="operation" value="add">
            <?php wp_nonce_field('sd_translate_language'); ?>
            <label><?php esc_html_e('Language code', 'tradegear'); ?> <input name="language" list="sd-available-languages" placeholder="pt-br" required pattern="[a-z]{2,3}(-[a-z0-9]{2,8}){0,2}" maxlength="24"></label>
            <datalist id="sd-available-languages"><?php foreach ($config['available_languages'] as $code => $name): ?>
                <option value="<?php echo esc_attr($code); ?>"><?php echo esc_html($name); ?></option>
            <?php endforeach; ?></datalist>
            <button class="button"><?php esc_html_e('Add language', 'tradegear'); ?></button>
        </form>
        <?php else: ?><p><?php esc_html_e('Add and remove languages in your account dashboard.', 'tradegear'); ?></p><?php endif; ?>
        </details>
        <?php TradeGear_Assistant::render_settings(); ?>
        <?php TradeGear_Assistant_Sync::render_settings(); ?>
        <h2><?php esc_html_e('SEO verification', 'tradegear'); ?></h2>
        <p><?php esc_html_e('Fetches robots.txt, the feed, the source and translated sitemaps and sample pages through the live layer and checks what search engines will see: clean passthrough, prefixed sitemap locs, self-canonical translated pages, correct hreflang cluster, indexability gates.', 'tradegear'); ?></p>
        <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
            <input type="hidden" name="action" value="tradegear_seo_check">
            <?php wp_nonce_field('tradegear_seo_check'); ?>
            <?php submit_button(__('Run SEO verification', 'tradegear'), 'secondary', 'submit', false); ?>
        </form>
        <?php $report = get_transient('tradegear_seo_report'); if (is_array($report)): ?>
        <h3><?php esc_html_e('Result:', 'tradegear'); ?> <?php echo esc_html(strtoupper((string)$report['result'])); ?>
            <em><?php echo esc_html((string)($report['time'] ?? '')); ?></em></h3>
        <table class="widefat striped">
            <thead><tr><th><?php esc_html_e('Status', 'tradegear'); ?></th><th><?php esc_html_e('Check', 'tradegear'); ?></th><th><?php esc_html_e('Detail', 'tradegear'); ?></th></tr></thead>
            <tbody>
            <?php foreach ((array)$report['checks'] as $c): ?>
                <tr>
                    <td><?php echo esc_html((string)$c['status']); ?></td>
                    <td><?php echo esc_html((string)$c['name']); ?></td>
                    <td><?php echo esc_html((string)$c['detail']); ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
        <?php endif; ?>
        </div>
        <?php
    }

    public static function handle_features(): void
    {
        if (!current_user_can(self::CAP)) { wp_die(esc_html__('Forbidden', 'tradegear')); }
        check_admin_referer('tradegear_features');
        // Sanitized inside save_features; keep the helper usable by integration tests.
        $error = self::save_features(wp_unslash($_POST));
        if ($error !== '') { wp_die(esc_html($error)); }
        set_transient('sd_translate_notice', __('Website settings saved. Background tasks run automatically.', 'tradegear'), 60);
        wp_safe_redirect(admin_url('options-general.php?page=sd-translate'));
        exit;
    }

    /**
     * Save the feature choices this page owns, and nothing else.
     *
     * The options are read raw and only these keys are written back, so a submitted field can
     * never set a credential (pairing owns those), and a config-file constant —
     * SD_ASSISTANT_SYNC_KEY and its siblings — is never copied into the database by a page
     * save. Split from the handler so tests can drive it without the redirect.
     */
    public static function save_features(array $input): string
    {
        $translation = get_option('sd_translate', []);
        if (!is_array($translation)) { $translation = []; }
        $assistant = get_option(TradeGear_Assistant::OPTION, []);
        if (!is_array($assistant)) { $assistant = []; }
        $sync = get_option(TradeGear_Assistant_Sync::OPTION, []);
        if (!is_array($sync)) { $sync = []; }
        $mode = sanitize_text_field($input['mode'] ?? 'off');
        $translation['mode'] = in_array($mode, ['off', 'test', 'live'], true) ? $mode : 'off';
        $translation['show_credit'] = !empty($input['show_credit']);
        $translation['test_access'] = sanitize_text_field((string)($input['test_access'] ?? '')) === 'admins' ? 'admins' : 'admins+link';
        $translation['test_paths'] = array_values(array_filter(array_map('trim', preg_split('/\r?\n/',
            sanitize_textarea_field($input['test_paths'] ?? '')))));
        if (!empty($input['rotate_token'])) { $translation['test_token'] = TradeGear_Testmode::make_token(); }
        $assistant['enabled'] = !empty($input['assistant_enabled']);
        $sync['enabled'] = !empty($input['sync_enabled']);
        $sync['products'] = !empty($input['sync_products']);
        $sync['pages'] = !empty($input['sync_pages']);
        $sync['exclude_page_ids'] = array_values(array_unique(array_filter(array_map('intval', preg_split('~[\s,]+~',
            sanitize_text_field($input['sync_exclude_page_ids'] ?? '')) ?: []), function ($id) { return $id > 0; })));
        if ($assistant['enabled'] && !TradeGear_Assistant::configured(array_merge(TradeGear_Assistant::config(), ['enabled' => true]))) {
            return __('Connect this website before enabling the assistant.', 'tradegear');
        }
        if ($sync['enabled'] && !TradeGear_Assistant_Sync::configured(array_merge(TradeGear_Assistant_Sync::config(), ['enabled' => true]))) {
            return __('Connect this website before enabling knowledge synchronization.', 'tradegear');
        }
        $sync_before = TradeGear_Assistant_Sync::config();
        // 'sd_translate' is read on every request, so it stays autoloaded — as every other
        // writer of this option leaves it.
        update_option('sd_translate', $translation);
        update_option(TradeGear_Assistant::OPTION, $assistant, false);
        update_option(TradeGear_Assistant_Sync::OPTION, $sync, false);
        TradeGear_Assistant_Sync::ensure_schedule();
        // Saving the page is not a way to ask for a synchronization: only a real change to the
        // knowledge choices queues one, which is why the manual control could be removed.
        if (TradeGear_Assistant_Sync::config() !== $sync_before) { TradeGear_Assistant_Sync::mark_dirty(); }
        return '';
    }

    private static function render_simple(array $config): void
    {
        $assistant = TradeGear_Assistant::config();
        $sync = TradeGear_Assistant_Sync::config();
        $status = TradeGear_Assistant_Sync::status();
        $next = wp_next_scheduled(TradeGear_Assistant_Sync::HOOK_RECONCILE);
        $fmt = get_option('date_format') . ' ' . get_option('time_format');
        // A paired chat launcher is not proof that the assistant has business knowledge.
        // Keep sharing opt-in, but make the missing setup visible before visitors find it.
        $knowledge_notice = '';
        if (!empty($assistant['enabled'])) {
            if (empty($sync['enabled'])) {
                $knowledge_notice = __('Your assistant needs business knowledge to answer visitors. Enable Business knowledge below and save your website settings to share public content.', 'tradegear');
            } elseif (empty($sync['products']) && empty($sync['pages'])) {
                $knowledge_notice = __('Your assistant has no selected knowledge sources. Choose published products or pages under Advanced and save your website settings.', 'tradegear');
            } elseif (empty($status['last_success'])) {
                $knowledge_notice = $status['error'] !== ''
                    ? __('Your assistant is not ready to answer visitors: the first knowledge synchronization failed. See Knowledge status below; WordPress will retry automatically.', 'tradegear')
                    : __('Your assistant is preparing its business knowledge in the background. It will be ready to answer visitors after the first successful synchronization.', 'tradegear');
            } elseif (empty($status['documents'])) {
                $knowledge_notice = __('Your assistant has no public content to answer from. Check your published products, pages and content exclusions below.', 'tradegear');
            }
        }
        ?>
        <div class="wrap" data-tradegear-simple>
        <h1><?php esc_html_e('TradeGear', 'tradegear'); ?></h1>
        <p><?php esc_html_e('Manage languages, translations and your plan in the dashboard. Choose which features this website shares with TradeGear below.', 'tradegear'); ?></p>
        <p><a class="button button-primary" href="<?php echo esc_url(self::account_url()); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e('Open dashboard', 'tradegear'); ?></a>
        <a class="button" href="<?php echo esc_url(self::account_url(true)); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e('Create an account', 'tradegear'); ?></a></p>
        <?php $notice = get_transient('sd_translate_notice'); if ($notice): ?>
        <div class="notice notice-info"><p><?php echo esc_html($notice); ?></p></div>
        <?php endif; ?>
        <?php TradeGear_Connect::render_settings(true); ?>
        <?php TradeGear_Diagnostics::render(); ?>
        <?php if ($knowledge_notice !== ''): ?>
        <div class="notice notice-warning" data-tradegear-assistant-readiness role="status"><p><?php echo esc_html($knowledge_notice); ?></p></div>
        <?php endif; ?>
        <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
            <input type="hidden" name="action" value="tradegear_features">
            <?php wp_nonce_field('tradegear_features'); ?>
            <h2><?php esc_html_e('Website features', 'tradegear'); ?></h2>
            <table class="form-table">
                <tr><th><label for="tradegear-mode"><?php esc_html_e('Translation', 'tradegear'); ?></label></th><td>
                    <select id="tradegear-mode" name="mode">
                    <?php foreach (['off' => __('Off', 'tradegear'), 'test' => __('Preview', 'tradegear'), 'live' => __('Live', 'tradegear')] as $value => $label): ?>
                        <option value="<?php echo esc_attr($value); ?>" <?php selected($config['mode'], $value); ?>><?php echo esc_html($label); ?></option>
                    <?php endforeach; ?></select>
                    <p class="description"><?php esc_html_e('Live translates public pages for visitors. Preview limits access using the advanced options below.', 'tradegear'); ?></p>
                    <?php $warm = TradeGear_Warm::progress(); if ($warm):
                        $names = implode(', ', array_map(function ($code) use ($config) { return (string)($config['native_names'][$code] ?? $code); }, $warm['languages'])); ?>
                    <p class="description" data-tradegear-warm><?php echo esc_html($warm['phase'] === 'crawl'
                        /* translators: 1: language names, 2: pages asked for so far, 3: pages in total */
                        ? sprintf(__('Translating the whole website into %1$s in the background: %2$d of %3$d pages so far.', 'tradegear'), $names, $warm['crawled'], $warm['total'])
                        /* translators: %s: language names */
                        : sprintf(__('Translating the whole website into %s in the background: collecting the last translations.', 'tradegear'), $names)); ?></p>
                    <?php endif; ?>
                </td></tr>
                <tr><th><?php esc_html_e('Customer assistant', 'tradegear'); ?></th><td><label><input type="checkbox" name="assistant_enabled" value="1" <?php checked(!empty($assistant['enabled'])); ?>> <?php esc_html_e('Show the chat launcher', 'tradegear'); ?></label></td></tr>
                <tr><th><?php esc_html_e('Business knowledge', 'tradegear'); ?></th><td><label><input type="checkbox" name="sync_enabled" value="1" <?php checked(!empty($sync['enabled'])); ?>> <?php esc_html_e('Automatically share public pages and catalogue content with the assistant', 'tradegear'); ?></label>
                    <p class="description"><?php esc_html_e('Weekly full check, plus automatic updates when content changes. Unchanged content is not sent again.', 'tradegear'); ?></p>
                </td></tr>
                <?php if (class_exists('WooCommerce')): $ordersReady = TradeGear_Orders::credentials_ready($assistant); ?>
                <tr><th><?php esc_html_e('Order help', 'tradegear'); ?></th><td>
                    <?php if (!$ordersReady): ?>
                    <p><?php esc_html_e('Reconnect this website from your TradeGear dashboard to create the order credential.', 'tradegear'); ?></p>
                    <?php elseif (TradeGear_Orders::configured($assistant)): ?>
                    <p><?php esc_html_e('Order help is on. Customers can check an order from the chat, and order emails carry an “Ask about this order” link. When a customer asks about an order, this website sends that order’s details to TradeGear. Switch it off in your TradeGear dashboard, under Orders and support.', 'tradegear'); ?></p>
                    <?php else: ?>
                    <p><?php esc_html_e('Order help is off. Switch it on in your TradeGear dashboard, under Orders and support; this website picks up the change within an hour. When it is on, this website sends an order’s details to TradeGear when a customer asks about that order.', 'tradegear'); ?></p>
                    <?php endif; ?>
                </td></tr>
                <?php endif; ?>
            </table>
            <details data-tradegear-advanced><summary><?php esc_html_e('Advanced: content exclusions, preview and optional credit', 'tradegear'); ?></summary>
            <table class="form-table">
                <tr><th><?php esc_html_e('Knowledge sources', 'tradegear'); ?></th><td>
                    <label><input type="checkbox" name="sync_products" value="1" <?php checked(!empty($sync['products'])); ?>> <?php esc_html_e('Published products visible in the catalogue', 'tradegear'); ?></label><br>
                    <label><input type="checkbox" name="sync_pages" value="1" <?php checked(!empty($sync['pages'])); ?>> <?php esc_html_e('Published pages', 'tradegear'); ?></label>
                    <p class="description"><?php esc_html_e('Private content, hidden products, cart, checkout and account pages are excluded.', 'tradegear'); ?></p>
                </td></tr>
                <tr><th><label for="tradegear-exclusions"><?php esc_html_e('Exclude page IDs', 'tradegear'); ?></label></th><td><input id="tradegear-exclusions" name="sync_exclude_page_ids" value="<?php echo esc_attr(implode(', ', $sync['exclude_page_ids'])); ?>" class="regular-text"></td></tr>
                <tr><th><?php esc_html_e('Preview access', 'tradegear'); ?></th><td>
                    <label><input type="radio" name="test_access" value="admins" <?php checked($config['test_access'], 'admins'); ?>> <?php esc_html_e('Administrators only', 'tradegear'); ?></label><br>
                    <label><input type="radio" name="test_access" value="admins+link" <?php checked($config['test_access'], 'admins+link'); ?>> <?php esc_html_e('Administrators and visitors with the preview link', 'tradegear'); ?></label>
                </td></tr>
                <tr><th><label for="tradegear-paths"><?php esc_html_e('Preview paths', 'tradegear'); ?></label></th><td><textarea id="tradegear-paths" name="test_paths" rows="3" class="large-text"><?php echo esc_textarea(implode("\n", (array)$config['test_paths'])); ?></textarea><p class="description"><?php esc_html_e('One path per line. /path/* includes its subpages.', 'tradegear'); ?></p></td></tr>
                <tr><th><?php esc_html_e('Preview link', 'tradegear'); ?></th><td>
                    <?php $link = self::test_link($config); if ($link): ?><input class="large-text" readonly value="<?php echo esc_attr($link); ?>"><?php endif; ?>
                    <label><input type="checkbox" name="rotate_token" value="1"> <?php esc_html_e('Generate a new link and invalidate the old link', 'tradegear'); ?></label>
                </td></tr>
                <tr><th><?php esc_html_e('Optional credit', 'tradegear'); ?></th><td><label><input type="checkbox" name="show_credit" value="1" <?php checked(!empty($config['show_credit'])); ?>> <?php esc_html_e('Show a Powered by TradeGear link', 'tradegear'); ?></label></td></tr>
            </table></details>
            <p class="description"><?php esc_html_e('Translation sends page text and URLs. Chat loads a hosted page and forwards visitor messages. Knowledge includes public descriptions, prices and availability. Enable only the features you want to share with TradeGear.', 'tradegear'); ?></p>
            <?php submit_button(__('Save website settings', 'tradegear')); ?>
        </form>
        <h2><?php esc_html_e('Knowledge status', 'tradegear'); ?></h2>
        <?php if ($status['last_success']): ?><p><?php esc_html_e('Last synchronized:', 'tradegear'); ?> <?php echo esc_html(wp_date($fmt, (int)$status['last_success'])); ?> · <?php echo (int)$status['documents']; ?> <?php esc_html_e('documents', 'tradegear'); ?></p>
        <?php else: ?><p><?php esc_html_e('No completed synchronization yet.', 'tradegear'); ?></p><?php endif; ?>
        <?php $withdrawn = TradeGear_Assistant_Sync::withdrawal_note($sync, $status); if ($withdrawn !== ''): ?><p role="status"><?php echo esc_html($withdrawn); ?></p><?php endif; ?>
        <?php if (!empty($sync['enabled']) && $next): ?><p><?php esc_html_e('Next weekly check:', 'tradegear'); ?> <?php echo esc_html(wp_date($fmt, (int)$next)); ?>. <?php esc_html_e('Runs when WordPress scheduled tasks are triggered.', 'tradegear'); ?></p><?php endif; ?>
        <?php if ($status['error'] !== ''): ?><p role="status"><?php echo esc_html($status['error']); ?></p><?php endif; ?>
        <details><summary><?php esc_html_e('Service and privacy information', 'tradegear'); ?></summary>
        <p><?php esc_html_e('TradeGear is an external service. Review the readme’s external-services section and your provider’s terms and privacy policy. Connecting sends this website’s origin and connection code for verification. Settings refresh automatically once connected; content sharing follows your feature choices above.', 'tradegear'); ?></p>
        <p><a href="<?php echo esc_url(TradeGear_Config::document_url('service')); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e('TradeGear service and account information', 'tradegear'); ?></a></p>
        </details>
        <p class="description" data-tradegear-service-links>
            <a href="<?php echo esc_url(self::account_url()); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e('Your account', 'tradegear'); ?></a> ·
            <a href="<?php echo esc_url(TradeGear_Config::document_url('privacy')); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e('Privacy policy', 'tradegear'); ?></a> ·
            <a href="<?php echo esc_url(TradeGear_Config::document_url('terms')); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e('Service terms', 'tradegear'); ?></a> ·
            <a href="<?php echo esc_url('mailto:' . TradeGear_Config::CONTACT_EMAIL); ?>"><?php esc_html_e('Contact', 'tradegear'); ?></a>
        </p>
        </div>
        <?php
    }
}
