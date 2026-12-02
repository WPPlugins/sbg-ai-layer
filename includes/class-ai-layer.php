<?php
if (!defined('ABSPATH')) {
    exit;
}

/**
 * SBG AI Layer.
 */
class SBGAILA_AI_Layer
{
    public const OPT_CACHE = 'sbgaila_ai_layer_cache';
    public const OPT_BUILD_INFO = 'sbgaila_ai_layer_build_info';
    public const REBUILD_ERROR_STORAGE_ENGINE = 1001;

    private const LEGACY_OPT_CACHE = 'sbg_ai_layer_cache';
    private const LEGACY_OPT_BUILD_INFO = 'sbg_ai_layer_build_info';

    public const CRON_HOOK_RECUR = 'sbgaila_ai_layer_rebuild';
    public const CRON_HOOK_ONCE = 'sbgaila_ai_layer_rebuild_once';

    private const DEFAULT_EXCERPT_WORDS = 70;
    private const DEFAULT_EXCERPT_MAX_CHARS = 600;
    private const MAX_CONTENT_ITEMS = 2000;
    private const CONTENT_QUERY_BATCH_SIZE = 100;

    public static function features(): array
    {
        $features = [
            'remote_processing' => false,
            'advanced_indexing' => false,
            'license_required' => false,
        ];

        $filtered = apply_filters('sbgaila_ai_layer_features', $features);
        return is_array($filtered) ? $filtered : $features;
    }

    public function __construct()
    {
        add_action('init', [$this, 'add_rewrite_rules']);
        add_action('init', [$this, 'schedule_rebuild_if_version_changed']);
        add_filter('rewrite_rules_array', [$this, 'prioritize_sitemap_rewrite_rules'], 20);
        add_filter('option_rewrite_rules', [$this, 'prioritize_sitemap_rewrite_rules'], 20);
        add_action('init', [$this, 'extensions_init'], 20);

        add_filter('query_vars', [$this, 'register_query_vars']);
        add_action('template_redirect', [$this, 'handle_endpoints']);

        add_action(self::CRON_HOOK_RECUR, [$this, 'cron_rebuild']);
        add_action(self::CRON_HOOK_ONCE, [$this, 'cron_rebuild']);

        add_action('save_post', [$this, 'schedule_rebuild']);
        add_action('deleted_post', [$this, 'schedule_rebuild']);
        add_action('wp_update_nav_menu', [$this, 'schedule_rebuild']);
    }

    public function extensions_init(): void
    {
        do_action('sbgaila_ai_layer_init', $this);
    }

    public static function activate(): void
    {
        if (!wp_next_scheduled(self::CRON_HOOK_RECUR)) {
            wp_schedule_event(time() + 300, 'twicedaily', self::CRON_HOOK_RECUR);
        }

        $layer = new self();
        $layer->migrate_legacy_options();
        $layer->add_rewrite_rules();
        flush_rewrite_rules();

        if (!wp_next_scheduled(self::CRON_HOOK_ONCE)) {
            wp_schedule_single_event(time() + 120, self::CRON_HOOK_ONCE);
        }
    }

    public static function deactivate(): void
    {
        wp_clear_scheduled_hook(self::CRON_HOOK_RECUR);
        wp_clear_scheduled_hook(self::CRON_HOOK_ONCE);
        flush_rewrite_rules();
    }

    public function add_rewrite_rules(): void
    {
        add_rewrite_rule('^ai-discovery/?$', 'index.php?sbgaila_ai_endpoint=ai-discovery', 'top');
        add_rewrite_rule('^\.well-known/llm-index\.json$', 'index.php?sbgaila_ai_endpoint=llm-index', 'top');
        add_rewrite_rule('^\.well-known/llms\.txt$', 'index.php?sbgaila_ai_endpoint=llms-txt', 'top');
        add_rewrite_rule('^\.well-known/ai-sitemap\.xml$', 'index.php?sbgaila_ai_endpoint=ai-sitemap', 'top');
        add_rewrite_rule('^entities\.json$', 'index.php?sbgaila_ai_endpoint=entities', 'top');
        add_rewrite_rule('^knowledge\.graph\.jsonld$', 'index.php?sbgaila_ai_endpoint=knowledge-graph', 'top');

        // Backward-compatible root routes.
        add_rewrite_rule('^llms\.txt$', 'index.php?sbgaila_ai_endpoint=llms-txt', 'top');
        add_rewrite_rule('^ai-sitemap\.xml$', 'index.php?sbgaila_ai_endpoint=ai-sitemap', 'top');
    }

    /**
     * WordPress's native sitemap pattern also matches ai-sitemap.xml.
     * Ensure our exact routes are evaluated before that broader pattern.
     */
    public function prioritize_sitemap_rewrite_rules($rules)
    {
        if (!is_array($rules)) {
            return $rules;
        }

        $priority = [];
        foreach ([
            '^ai-sitemap\.xml$',
            '^\.well-known/ai-sitemap\.xml$',
        ] as $pattern) {
            if (isset($rules[$pattern])) {
                $priority[$pattern] = $rules[$pattern];
                unset($rules[$pattern]);
            }
        }

        return $priority + $rules;
    }

    public function register_query_vars($vars): array
    {
        if (!is_array($vars)) {
            $vars = [];
        }
        $vars[] = 'sbgaila_ai_endpoint';
        return $vars;
    }

    public function handle_endpoints(): void
    {
        $ep = get_query_var('sbgaila_ai_endpoint');
        if (empty($ep)) {
            return;
        }

        if (function_exists('nocache_headers')) {
            nocache_headers();
        }

        $cache = $this->get_cache_option();
        if (empty($cache) || ('ai-sitemap' === $ep && (empty($cache['ai_sitemap_xml']) || !is_string($cache['ai_sitemap_xml'])))) {
            $this->schedule_rebuild();
            status_header(503);
            header('Retry-After: 300');
            header('Content-Type: text/plain; charset=utf-8');
            echo 'AI layer is being generated. Try again shortly.';
            exit;
        }

        $filter_payload = function (string $endpoint, string $content_type, $body) use ($cache) {
            $payload = [
                'endpoint' => $endpoint,
                'content_type' => $content_type,
                'body' => $body,
                'cache' => $cache,
                'built_at_gmt' => $cache['_build_info']['built_at_gmt'] ?? null,
            ];

            $payload = apply_filters('sbgaila_ai_layer_endpoint_payload', $payload, $this);

            return (is_array($payload) && array_key_exists('body', $payload)) ? $payload['body'] : $body;
        };

        switch ($ep) {
            case 'ai-discovery':
                while (ob_get_level()) {
                    @ob_end_clean();
                }
                header('Content-Type: text/html; charset=utf-8');

                $html = $cache['ai_discovery_html'] ?? '<h1>AI Discovery</h1>';
                $html = apply_filters('sbgaila_ai_layer_output_ai_discovery_html', $html, $cache, $this);
                $html = $filter_payload('ai-discovery', 'text/html; charset=utf-8', $html);

                echo wp_kses_post(is_string($html) ? $html : '');
                exit;

            case 'llm-index':
                while (ob_get_level()) {
                    @ob_end_clean();
                }

                $data = $cache['llm_index'] ?? [];
                $data = apply_filters('sbgaila_ai_layer_output_llm_index', $data, $cache, $this);
                $json = wp_json_encode($data, JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);
                $json = $filter_payload('llm-index', 'application/json; charset=utf-8', $json);
                $json = is_string($json) ? $json : '{}';

                wp_send_json(json_decode($json, true), 200, JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);
                break;

            case 'llms-txt':
                while (ob_get_level()) {
                    @ob_end_clean();
                }
                header('Content-Type: text/plain; charset=utf-8');

                $txt = $cache['llms_txt'] ?? '';
                $txt = is_string($txt) ? $txt : '';
                $txt = apply_filters('sbgaila_ai_layer_output_llms_txt', $txt, $cache, $this);
                $txt = $filter_payload('llms-txt', 'text/plain; charset=utf-8', $txt);

                echo esc_html(is_string($txt) ? $txt : '');
                exit;

            case 'ai-sitemap':
                while (ob_get_level()) {
                    @ob_end_clean();
                }
                header('Content-Type: application/xml; charset=utf-8');

                $xml = $cache['ai_sitemap_xml'] ?? '';
                $xml = is_string($xml) ? $xml : '';
                $xml = str_replace(['<script/>', '<script></script>'], '', $xml);
                $xml = apply_filters('sbgaila_ai_layer_output_ai_sitemap_xml', $xml, $cache, $this);
                $xml = $filter_payload('ai-sitemap', 'application/xml; charset=utf-8', $xml);

                // Never report a successful sitemap when cache generation or an output filter returns no XML.
                if (!is_string($xml) || !$this->is_valid_ai_sitemap($xml)) {
                    status_header(503);
                    header('Content-Type: application/xml; charset=utf-8');
                    echo '<?xml version="1.0" encoding="UTF-8"?><error>AI sitemap temporarily unavailable</error>';
                    exit;
                }

                                // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- XML payload is internally generated for the sitemap response.
                echo is_string( $xml ) ? $xml : '';
                exit;

            case 'entities':
                while (ob_get_level()) {
                    @ob_end_clean();
                }

                $data = $cache['entities'] ?? [];
                $data = apply_filters('sbgaila_ai_layer_output_entities', $data, $cache, $this);
                $json = wp_json_encode($data, JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);
                $json = $filter_payload('entities', 'application/json; charset=utf-8', $json);
                $json = is_string($json) ? $json : '[]';

                wp_send_json(json_decode($json, true), 200, JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);
                break;

            case 'knowledge-graph':
                while (ob_get_level()) {
                    @ob_end_clean();
                }
                header('Content-Type: application/ld+json; charset=utf-8');

                $data = $cache['knowledge_graph'] ?? [];
                $data = apply_filters('sbgaila_ai_layer_output_knowledge_graph', $data, $cache, $this);
                $json = wp_json_encode($data, JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);
                $json = $filter_payload('knowledge-graph', 'application/ld+json; charset=utf-8', $json);

                                $decoded = json_decode( is_string( $json ) ? $json : '{}', true );
                if ( ! is_array( $decoded ) ) {
                    $decoded = [];
                }

                status_header(200);
                // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- JSON is encoded from the decoded payload.
                echo wp_json_encode( $decoded, JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT );
                exit;

            default:
                while (ob_get_level()) {
                    @ob_end_clean();
                }
                status_header(404);
                header('Content-Type: text/plain; charset=utf-8');
                echo esc_html__('SBG AI Layer: endpoint not found.', 'sbg-ai-layer');
                exit;
        }
    }

    /**
     * Automatic plugin updates do not run activation hooks. Compare the version
     * of the last successfully published cache to the installed plugin version.
     */
    public function schedule_rebuild_if_version_changed(): void
    {
        $cache = $this->get_cache_option();
        $built_version = $cache['_build_info']['plugin_version'] ?? '';
        $installed_version = defined('SBGAILA_AI_LAYER_VERSION') ? SBGAILA_AI_LAYER_VERSION : '';

        if ($installed_version !== '' && $built_version !== $installed_version) {
            $this->schedule_rebuild();
        }
    }

    public function schedule_rebuild(): void
    {
        if (!wp_next_scheduled(self::CRON_HOOK_ONCE)) {
            wp_schedule_single_event(time() + 120, self::CRON_HOOK_ONCE);
        }
    }

    public function cron_rebuild(): void
    {
        try {
            $this->rebuild_cache();
        } catch (Throwable $e) {
            error_log('SBG AI Layer: scheduled cache rebuild failed: ' . $e->getMessage());
            do_action('sbgaila_ai_layer_debug_log', ['message' => $e->getMessage()]);
            $this->schedule_rebuild();
        }
    }

    public function rebuild_cache(): void
    {
        global $wpdb;
        $table = $wpdb->get_row($wpdb->prepare('SHOW TABLE STATUS WHERE Name = %s', $wpdb->options), ARRAY_A);
        $engine = is_array($table) ? ($table['Engine'] ?? '') : '';
        if (!in_array($engine, ['InnoDB', 'MyISAM'], true)) {
            throw new RuntimeException(
                'AI layer cache requires an InnoDB or MyISAM options table; storage engine is unsupported or could not be detected.',
                self::REBUILD_ERROR_STORAGE_ENGINE
            );
        }

        $lock = 'sbgaila_ai_layer_rebuild_lock';
        $started = time();
        $token = $started . ':' . bin2hex(random_bytes(8));
        if (!add_option($lock, $token, '', false)) {
            $existing = get_option($lock, '');
            $timestamp = is_string($existing) ? (int) $existing : (int) $existing;
            if ($timestamp <= 0 || $timestamp > $started - 600) {
                throw new RuntimeException('AI layer rebuild already in progress.');
            }

            // Delete only the lock value we inspected; another process may have replaced it.
            $deleted = $wpdb->delete($wpdb->options, ['option_name' => $lock, 'option_value' => $existing], ['%s', '%s']);
            if (1 !== $deleted) {
                throw new RuntimeException('AI layer rebuild already in progress.');
            }
            wp_cache_delete($lock, 'options');
            // A terminated MyISAM rebuild may have left its private candidate.
            if (preg_match('/^\d+:[a-f0-9]{16}$/D', (string) $existing)) {
                delete_option('sbgaila_ai_layer_candidate_' . str_replace(':', '_', $existing));
            }
            if (!add_option($lock, $token, '', false)) {
                throw new RuntimeException('AI layer rebuild already in progress.');
            }
        }

        try {
            $data = $this->build_ai_layer();
            $data = apply_filters('sbgaila_ai_layer_cache_data', $data, $this);
            if (!is_array($data) || !isset($data['ai_sitemap_xml']) || !is_string($data['ai_sitemap_xml']) || !$this->is_valid_ai_sitemap($data['ai_sitemap_xml'])) {
                throw new RuntimeException('Generated AI sitemap is invalid.');
            }
    
            if ('MyISAM' === $engine) {
                $this->publish_myisam_cache($data, $lock, $token);
            } else {
                if (false === $wpdb->query('START TRANSACTION')) {
                    throw new RuntimeException('Could not start AI layer cache transaction.');
                }
                try {
                    $owner = $wpdb->get_var($wpdb->prepare(
                        "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s FOR UPDATE",
                        $lock
                    ));
                    if ($owner !== $token) {
                        throw new RuntimeException('AI layer rebuild lock was lost.');
                    }

                    $serialized = maybe_serialize($data);
                    $written = $wpdb->query($wpdb->prepare(
                        "INSERT INTO {$wpdb->options} (option_name, option_value, autoload)
                         VALUES (%s, %s, 'off')
                         ON DUPLICATE KEY UPDATE option_value = VALUES(option_value)",
                        self::OPT_CACHE,
                        $serialized
                    ));
                    if (false === $written) {
                        throw new RuntimeException('AI layer cache could not be persisted.');
                    }
                    $stored = $wpdb->get_var($wpdb->prepare(
                        "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s",
                        self::OPT_CACHE
                    ));
                    if ($stored !== $serialized) {
                        throw new RuntimeException('AI layer cache could not be persisted.');
                    }
                    if (false === $wpdb->query('COMMIT')) {
                        throw new RuntimeException('Could not commit AI layer cache transaction.');
                    }
                    wp_cache_delete(self::OPT_CACHE, 'options');
                    wp_cache_delete('notoptions', 'options');
                    wp_cache_delete('alloptions', 'options');
                } catch (Throwable $e) {
                    $wpdb->query('ROLLBACK');
                    wp_cache_delete(self::OPT_CACHE, 'options');
                    wp_cache_delete('notoptions', 'options');
                    wp_cache_delete('alloptions', 'options');
                    throw $e;
                }
            }
            delete_option(self::LEGACY_OPT_CACHE);
    
            $info = $data['_build_info'] ?? [];
            update_option(self::OPT_BUILD_INFO, $info, false);
            delete_option(self::LEGACY_OPT_BUILD_INFO);
    
            do_action('sbgaila_ai_layer_cache_rebuilt', $data, $info, $this);
    

        } finally {
            // Compare and delete in one statement; never release a replacement owner's lock.
            $wpdb->delete($wpdb->options, ['option_name' => $lock, 'option_value' => $token], ['%s', '%s']);
            wp_cache_delete($lock, 'options');
            wp_cache_delete('notoptions', 'options');
            wp_cache_delete('alloptions', 'options');
        }
    }

    /**
     * MyISAM cannot roll back writes. Stage and verify privately, then publish
     * one row conditionally on both the candidate bytes and current lock.
     */
    private function publish_myisam_cache(array $data, string $lock, string $token): void
    {
        global $wpdb;
        $candidate = 'sbgaila_ai_layer_candidate_' . str_replace(':', '_', $token);
        $serialized = maybe_serialize($data);
        try {
            // A stale worker must not create a candidate after losing ownership.
            $staged = $wpdb->query($wpdb->prepare(
                "INSERT INTO {$wpdb->options} (option_name, option_value, autoload)
                 SELECT %s, %s, 'off' FROM {$wpdb->options} AS lock_row
                 WHERE lock_row.option_name = %s AND BINARY lock_row.option_value = BINARY %s",
                $candidate,
                $serialized,
                $lock,
                $token
            ));
            if (1 !== $staged || $wpdb->get_var($wpdb->prepare(
                "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s",
                $candidate
            )) !== $serialized) {
                throw new RuntimeException('AI layer cache candidate could not be verified.');
            }

            // MyISAM serializes this statement's reads and write at table level.
            // The live row is untouched unless both predicates still match.
            $written = $wpdb->query($wpdb->prepare(
                "INSERT INTO {$wpdb->options} (option_name, option_value, autoload)
                 SELECT %s, staged.option_value, 'off'
                 FROM {$wpdb->options} AS staged
                 JOIN {$wpdb->options} AS lock_row ON lock_row.option_name = %s
                 WHERE staged.option_name = %s
                   AND BINARY staged.option_value = BINARY %s
                   AND BINARY lock_row.option_value = BINARY %s
                 ON DUPLICATE KEY UPDATE option_value = VALUES(option_value)",
                self::OPT_CACHE,
                $lock,
                $candidate,
                $serialized,
                $token
            ));
            if (false === $written) {
                throw new RuntimeException('AI layer cache could not be persisted.');
            }

            // Zero affected rows may mean an unchanged cache or a failed predicate.
            // Verify all three rows in one read before accepting either outcome.
            $verified = $wpdb->get_var($wpdb->prepare(
                "SELECT 1 FROM {$wpdb->options} AS published
                 JOIN {$wpdb->options} AS staged ON staged.option_name = %s
                 JOIN {$wpdb->options} AS lock_row ON lock_row.option_name = %s
                 WHERE published.option_name = %s
                   AND BINARY published.option_value = BINARY staged.option_value
                   AND BINARY staged.option_value = BINARY %s
                   AND BINARY lock_row.option_value = BINARY %s",
                $candidate,
                $lock,
                self::OPT_CACHE,
                $serialized,
                $token
            ));
            if ('1' !== (string) $verified) {
                throw new RuntimeException('AI layer cache publication could not be verified or rebuild lock was lost.');
            }
        } finally {
            // This row is unique to the rebuild, including after a lock transfer.
            // It was inserted directly, so do not depend on WordPress option caches.
            $wpdb->delete($wpdb->options, ['option_name' => $candidate], ['%s']);
            wp_cache_delete($candidate, 'options');
            wp_cache_delete(self::OPT_CACHE, 'options');
            wp_cache_delete('notoptions', 'options');
            wp_cache_delete('alloptions', 'options');
        }
    }

    private function get_cache_option(): array
    {
        $cache = get_option( self::OPT_CACHE, [] );

        if ( ! is_array( $cache ) || empty( $cache ) ) {
            $legacy_cache = get_option( self::LEGACY_OPT_CACHE, [] );
            if ( is_array( $legacy_cache ) ) {
                $cache = $legacy_cache;
            }
        }

        return is_array( $cache ) ? $cache : [];
    }

    private function migrate_legacy_options(): void
    {
        $legacy_cache = get_option( self::LEGACY_OPT_CACHE, null );
        if ( null !== $legacy_cache && false === get_option( self::OPT_CACHE, false ) ) {
            update_option( self::OPT_CACHE, $legacy_cache, false );
        }

        $legacy_build_info = get_option( self::LEGACY_OPT_BUILD_INFO, null );
        if ( null !== $legacy_build_info && false === get_option( self::OPT_BUILD_INFO, false ) ) {
            update_option( self::OPT_BUILD_INFO, $legacy_build_info, false );
        }
    }

    private function should_exclude_post($post): bool
    {
        if (!$post || empty($post->ID) || !empty($post->post_password)) {
            return true;
        }

        if (get_post_meta($post->ID, '_yoast_wpseo_meta-robots-noindex', true) === '1') {
            return true;
        }

        $slug = get_post_field('post_name', $post->ID);
        if (is_string($slug) && preg_match('/(^|-)404(\b|$)/i', $slug)) {
            return true;
        }

        $title = get_the_title($post->ID);
        $hay = strtolower(trim((string) $slug . ' ' . (string) $title));
        $deny = [
            'cart', 'checkout', 'my account', 'account', 'login', 'logout',
            'privacy', 'terms', 'refund', 'wpforms', 'thank you', 'subscribe',
            'unsubscribe', 'opt-out', 'confirmation', 'payment', 'invoice',
            'donate', 'donation', 'quote', 'estimate', 'booking', 'appointment',
            'maintenance', 'coming soon',
        ];

        foreach ($deny as $word) {
            if (strpos($hay, $word) !== false) {
                return true;
            }
        }

        return false;
    }

    private function categorize_post($post): string
    {
        $post_type = get_post_type($post);
        if ($post_type === 'post') {
            return 'blog';
        }
        if ($post_type === 'page') {
            return 'page';
        }
        return 'other';
    }

    private function get_machine_site_description(): string
    {
        $desc = (string) get_bloginfo('description');
        $desc = (string) apply_filters('sbgaila_ai_layer_site_description', $desc);
        if (trim($desc) === '') {
            $desc = 'Business website and services information.';
        }
        return $desc;
    }

    private function get_ai_layer_post_ids(): array
    {
        $ids = [];
        $paged = 1;
        $limit = (int) apply_filters('sbgaila_ai_layer_content_limit', self::MAX_CONTENT_ITEMS, $this);
        $batch_size = (int) apply_filters('sbgaila_ai_layer_content_query_batch_size', self::CONTENT_QUERY_BATCH_SIZE, $this);

        if ($limit < 1) {
            $limit = self::MAX_CONTENT_ITEMS;
        }

        if ($batch_size < 1) {
            $batch_size = self::CONTENT_QUERY_BATCH_SIZE;
        }

        $batch_size = min($batch_size, 200);

        while (count($ids) < $limit) {
            $remaining = $limit - count($ids);
            $per_page = min($batch_size, $remaining);

            $query = new WP_Query([
                'post_type'              => ['page', 'post'],
                'post_status'            => 'publish',
                'has_password'           => false,
                'fields'                 => 'ids',
                'posts_per_page'         => $per_page,
                'paged'                  => $paged,
                'orderby'                => 'modified',
                'order'                  => 'DESC',
                'no_found_rows'          => true,
                'ignore_sticky_posts'    => true,
                'update_post_meta_cache' => false,
                'update_post_term_cache' => false,
            ]);

            if (empty($query->posts) || !is_array($query->posts)) {
                break;
            }

            foreach ($query->posts as $post_id) {
                $ids[] = (int) $post_id;
            }

            if (count($query->posts) < $per_page) {
                break;
            }

            $paged++;
        }

        wp_reset_postdata();

        return $ids;
    }

    private function build_ai_layer(): array
    {
        $post_ids = $this->get_ai_layer_post_ids();

        $site = [
            'name' => get_bloginfo('name'),
            'url' => home_url('/'),
            'description' => $this->get_machine_site_description(),
            'generated_at' => gmdate('c'),
            'plugin_version' => defined('SBGAILA_AI_LAYER_VERSION') ? SBGAILA_AI_LAYER_VERSION : '0.0.0',
        ];

        $urls = [];
        foreach ($post_ids as $post_id) {
            $post = get_post($post_id);

            if (!$post instanceof WP_Post || $this->should_exclude_post($post)) {
                continue;
            }

            $category = $this->categorize_post($post);
            $urls[] = [
                'url' => get_permalink($post),
                'title' => html_entity_decode(
                    wp_strip_all_tags(get_the_title($post)),
                    ENT_QUOTES | ENT_HTML5,
                    'UTF-8'
                ),
                'excerpt' => $this->build_ai_excerpt($post, $category, $site),
                'modified' => get_post_modified_time('c', true, $post),
                'category' => $category,
                'post_type' => $post->post_type,
            ];
        }

        $llm_index = [
            'name' => $site['name'] . ' AI Layer Index',
            'site' => $site,
            'resources' => [
                ['name' => 'AI Discovery', 'url' => home_url('/ai-discovery'), 'type' => 'text/html'],
                ['name' => 'LLM Index', 'url' => home_url('/.well-known/llm-index.json'), 'type' => 'application/json'],
                ['name' => 'LLMs Manifest', 'url' => home_url('/llms.txt'), 'type' => 'text/plain'],
                ['name' => 'AI Sitemap', 'url' => home_url('/.well-known/ai-sitemap.xml'), 'type' => 'application/xml'],
                ['name' => 'Entities', 'url' => home_url('/entities.json'), 'type' => 'application/json'],
                ['name' => 'Knowledge Graph', 'url' => home_url('/knowledge.graph.jsonld'), 'type' => 'application/ld+json'],
            ],
            'content' => $urls,
        ];

        $llms_txt = $this->build_llms_txt($site);
        $ai_sitemap_xml = $this->build_ai_sitemap($urls);
        $entities = $this->build_entities_minimal($site);
        $knowledge_graph = $this->build_knowledge_graph_minimal($site);

        $entities = apply_filters('sbgaila_ai_layer_schema_output', $entities, 'entities', $site, $this);
        $knowledge_graph = apply_filters('sbgaila_ai_layer_schema_output', $knowledge_graph, 'knowledge_graph', $site, $this);

        $ai_discovery_html = $this->build_ai_discovery_html($site);

        $build_info = [
            'built_at_gmt' => gmdate('c'),
            'url_count' => is_array($urls) ? count($urls) : 0,
            'entity_count' => is_array($entities) ? count($entities) : 0,
            'plugin_version' => $site['plugin_version'],
        ];

        return [
            'llm_index' => $llm_index,
            'llms_txt' => $llms_txt,
            'ai_sitemap_xml' => $ai_sitemap_xml,
            'entities' => $entities,
            'knowledge_graph' => $knowledge_graph,
            'ai_discovery_html' => $ai_discovery_html,
            '_build_info' => $build_info,
        ];
    }

    private function build_ai_discovery_html(array $site): string
    {
        $links = [
            ['name' => 'LLM Index', 'url' => esc_url(home_url('/.well-known/llm-index.json'))],
            ['name' => 'LLMs Manifest', 'url' => esc_url(home_url('/llms.txt'))],
            ['name' => 'AI Sitemap', 'url' => esc_url(home_url('/.well-known/ai-sitemap.xml'))],
            ['name' => 'Entities', 'url' => esc_url(home_url('/entities.json'))],
            ['name' => 'Knowledge Graph', 'url' => esc_url(home_url('/knowledge.graph.jsonld'))],
        ];

        $html = "<!doctype html>\n<html lang=\"en\">\n<head>\n";
        $html .= "  <meta charset=\"utf-8\" />\n";
        $html .= "  <meta name=\"viewport\" content=\"width=device-width, initial-scale=1\" />\n";
        $html .= '  <title>' . esc_html($site['name']) . " — AI Discovery</title>\n";
        $html .= "</head>\n<body style=\"font-family: system-ui, -apple-system, Segoe UI, Arial, sans-serif; max-width: 860px; margin: 40px auto; padding: 0 16px; line-height: 1.6;\">\n";
        $html .= '  <h1>' . esc_html($site['name']) . " — AI Discovery</h1>\n";
        $html .= '  <p>' . esc_html__('This page provides discovery links to the official machine-readable AI layer for this site.', 'sbg-ai-layer') . "</p>\n";
        $html .= '  <h2>' . esc_html__('Resources', 'sbg-ai-layer') . "</h2>\n";
        $html .= "  <ul>\n";
        foreach ($links as $link) {
            $html .= '    <li><a href="' . esc_url($link['url']) . '">' . esc_html($link['name']) . "</a></li>\n";
        }
        $html .= "  </ul>\n";
        $html .= "</body>\n</html>";

        return $html;
    }

    private function build_llms_txt(array $site): string
    {
        $lines = [];
        $lines[] = '# llms.txt - ' . $site['name'];
        $lines[] = '# Generated: ' . $site['generated_at'];
        $lines[] = '';
        $lines[] = 'User-agent: *';
        $lines[] = 'Disallow: /wp-admin/';
        $lines[] = 'Allow: /wp-admin/admin-ajax.php';
        $lines[] = '';
        $sitemap_url = $this->get_verified_sitemap_url();
        if ($sitemap_url !== '') {
            $lines[] = 'Sitemap: ' . $sitemap_url;
        }
        $lines[] = 'AI-Sitemap: ' . home_url('/.well-known/ai-sitemap.xml');
        $lines[] = 'LLM-Index: ' . home_url('/.well-known/llm-index.json');

        return implode("\n", $lines) . "\n";
    }

    /**
     * Find a real WordPress sitemap rather than assuming an SEO plugin is installed.
     * Only runs when rebuilding the AI layer cache, not on every endpoint request.
     */
    private function get_verified_sitemap_url(): string
    {
        $candidates = apply_filters(
            'sbgaila_ai_layer_sitemap_candidates',
            [home_url('/sitemap_index.xml'), home_url('/wp-sitemap.xml')],
            $this
        );

        if (!is_array($candidates)) {
            return '';
        }

        foreach ($candidates as $url) {
            if (!is_string($url) || $url === '') {
                continue;
            }

            $response = wp_safe_remote_get($url, [
                'timeout' => 3,
                'redirection' => 3,
                'limit_response_size' => 1048576,
            ]);

            if (is_wp_error($response) || wp_remote_retrieve_response_code($response) !== 200) {
                continue;
            }

            $xml = wp_remote_retrieve_body($response);
            $xml = preg_replace('/^\\xEF\\xBB\\xBF/', '', $xml);
            if (!is_string($xml) || !preg_match(
                '/^\\s*(?:<\\?xml[^>]*\\?>\\s*)?<(?:[\\w.-]+:)?(sitemapindex|urlset)(?:\\s|>)/i',
                $xml,
                $match
            )) {
                continue;
            }

            if (function_exists('simplexml_load_string')) {
                $previous = libxml_use_internal_errors(true);
                $parsed = simplexml_load_string($xml, 'SimpleXMLElement', LIBXML_NONET);
                libxml_clear_errors();
                libxml_use_internal_errors($previous);

                if ($parsed === false) {
                    continue;
                }
            } elseif (!preg_match('/<\\/(?:[\\w.-]+:)?' . preg_quote($match[1], '/') . '\\s*>\\s*$/i', $xml)) {
                continue;
            }

            return $url;
        }

        return '';
    }

    private function is_valid_ai_sitemap(string $xml): bool
    {
        if ('' === trim($xml)) {
            return false;
        }

        if (class_exists('DOMDocument')) {
            $previous = libxml_use_internal_errors(true);
            $document = new DOMDocument();
            try {
                return $document->loadXML($xml, LIBXML_NONET)
                    && $document->documentElement
                    && 'urlset' === $document->documentElement->localName
                    && 'http://www.sitemaps.org/schemas/sitemap/0.9' === $document->documentElement->namespaceURI;
            } finally {
                libxml_clear_errors();
                libxml_use_internal_errors($previous);
            }
        }

        // Reject obviously incomplete output when the XML extension is unavailable.
        return (bool) preg_match('~^\\s*(?:<\\?xml[^>]*\\?>\\s*)?<urlset\\b[^>]*>.*</urlset>\\s*(?:<!--[\\s\\S]*?-->\\s*)*$~s', $xml);
    }

    private function build_ai_sitemap(array $urls): string
    {
        $xml = "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n";
        $xml .= "<urlset xmlns=\"http://www.sitemaps.org/schemas/sitemap/0.9\">\n";

        foreach ($urls as $item) {
            $loc = isset($item['url']) ? esc_url($item['url']) : '';
            if ($loc === '') {
                continue;
            }
            $lastmod = isset($item['modified']) ? esc_html($item['modified']) : '';
            $xml .= "  <url>\n";
            $xml .= "    <loc>{$loc}</loc>\n";
            if ($lastmod !== '') {
                $xml .= "    <lastmod>{$lastmod}</lastmod>\n";
            }
            $xml .= "  </url>\n";
        }

        $xml .= "</urlset>\n";
        return $xml;
    }

    private function build_entities_minimal(array $site): array
    {
        return [
            [
                'id' => home_url('/#org'),
                'type' => 'Organization',
                'name' => $site['name'],
                'url' => home_url('/'),
            ],
        ];
    }

    private function build_knowledge_graph_minimal(array $site): array
    {
        return [
            '@context' => 'https://schema.org',
            '@graph' => [
                [
                    '@id' => home_url('/#org'),
                    '@type' => 'Organization',
                    'name' => $site['name'],
                    'url' => home_url('/'),
                ],
            ],
        ];
    }

    private function build_ai_excerpt($post, string $category, array $site): string
    {
        $excerpt = get_post_field('post_excerpt', $post);
        $raw = (is_string($excerpt) && trim($excerpt) !== '') ? $excerpt : (string) get_post_field('post_content', $post);

        $raw = preg_replace('~<script\b[^>]*>.*?</script>~is', ' ', $raw);
        $raw = preg_replace('~<style\b[^>]*>.*?</style>~is', ' ', $raw);
        $raw = preg_replace('/\[(vc_[^\]]+)\]/i', ' ', $raw);
        $raw = preg_replace('/\[(\/vc_[^\]]+)\]/i', ' ', $raw);

        if (function_exists('strip_shortcodes')) {
            $raw = strip_shortcodes($raw);
        }

        $raw = $this->strip_divi_shortcodes((string) $raw);
        $raw = wp_strip_all_tags((string) $raw, true);
        $raw = html_entity_decode($raw, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $raw = preg_replace('/\s+/u', ' ', $raw);
        $raw = trim((string) $raw);

        $max_words = (int) apply_filters('sbgaila_ai_layer_excerpt_words', self::DEFAULT_EXCERPT_WORDS, $category, $post, $site, $this);
        $max_chars = (int) apply_filters('sbgaila_ai_layer_excerpt_max_chars', self::DEFAULT_EXCERPT_MAX_CHARS, $category, $post, $site, $this);

        if ($max_words > 0) {
            $raw = wp_trim_words($raw, $max_words, '…');
        }

        if ($max_chars > 0 && function_exists('mb_strlen') && function_exists('mb_substr') && mb_strlen($raw) > $max_chars) {
            $raw = mb_substr($raw, 0, $max_chars);
            $raw = rtrim($raw) . '…';
        } elseif ($max_chars > 0 && strlen($raw) > $max_chars) {
            $raw = substr($raw, 0, $max_chars);
            $raw = rtrim($raw) . '…';
        }

        return $raw;
    }

    private function strip_divi_shortcodes(string $content): string
    {
        if (false === stripos($content, '[et_pb_') && false === stripos($content, '[/et_pb_')) {
            return $content;
        }

        preg_match_all('/\[(?:\/)?(et_pb_[a-z0-9_]+)(?=[\s\]\/])/i', $content, $matches);
        $tags = array_values(array_unique(array_map('strtolower', $matches[1] ?? [])));

        if (!empty($tags) && function_exists('get_shortcode_regex')) {
            $pattern = get_shortcode_regex($tags);

            do {
                $cleaned = preg_replace_callback(
                    '/' . $pattern . '/is',
                    static function (array $shortcode): string {
                        return $shortcode[1] . ' ' . ($shortcode[5] ?? '') . ' ' . $shortcode[6];
                    },
                    $content
                );

                if (!is_string($cleaned) || $cleaned === $content) {
                    break;
                }

                $content = $cleaned;
            } while (true);
        }

        return (string) preg_replace('/\[(?:\/\s*)?et_pb_[a-z0-9_]+(?:\s[^\]]*)?\/?\]/i', ' ', $content);
    }

}
