<?php
if (!defined('ABSPATH')) {
    exit;
}

/**
 * Admin settings for SBG AI Layer.
 */
class SBGAILA_Admin_Settings
{
    /** @var SBGAILA_AI_Layer */
    private $layer;

    /**
     * Pro product URL.
     */
    private const PRO_PRODUCT_URL = 'https://solutionsbybg.com/product/sbg-ai-layer-pro-single-site/';

    public function __construct(SBGAILA_AI_Layer $layer)
    {
        $this->layer = $layer;

        add_action('admin_menu', [$this, 'menu']);
        add_action('admin_post_sbgaila_ai_rebuild', [$this, 'handle_rebuild']);
        add_action('admin_post_sbgaila_ai_dismiss_upgrade_notice', [$this, 'handle_dismiss_upgrade_notice']);
        add_action('admin_notices', [$this, 'render_upgrade_notice']);
    }

    private function is_pro_active(): bool
    {
        if (defined('SBG_AI_LAYER_PRO_VERSION')) {
            return true;
        }

        if (!function_exists('is_plugin_active')) {
            require_once ABSPATH . 'wp-admin/includes/plugin.php';
        }

        if (function_exists('is_plugin_active') && is_plugin_active('sbg-ai-layer-pro/sbg-ai-layer-pro.php')) {
            return true;
        }

        if (
            is_multisite()
            && function_exists('is_plugin_active_for_network')
            && is_plugin_active_for_network('sbg-ai-layer-pro/sbg-ai-layer-pro.php')
        ) {
            return true;
        }

        return false;
    }

    private function pro_product_url(): string
    {
        return self::PRO_PRODUCT_URL;
    }

    public function menu(): void
    {
        add_options_page(
            __('SBG AI Layer', 'sbg-ai-layer'),
            __('SBG AI Layer', 'sbg-ai-layer'),
            'manage_options',
            'sbg-ai-layer',
            [$this, 'render']
        );
    }

    public function handle_rebuild(): void
    {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('You are not allowed to perform this action.', 'sbg-ai-layer'));
        }

        check_admin_referer('sbgaila_ai_rebuild');

        $ok = '1';
        $reason = '';

        try {
            $this->layer->rebuild_cache();
        } catch (Throwable $e) {
            $ok = '0';
            if ($e instanceof RuntimeException && $e->getCode() === SBGAILA_AI_Layer::REBUILD_ERROR_STORAGE_ENGINE) {
                $reason = 'storage_engine';
            }
            error_log('SBG AI Layer: manual cache rebuild failed: ' . $e->getMessage());

            do_action(
                'sbgaila_ai_layer_debug_log',
                [
                    'message' => $e->getMessage(),
                    'file'    => $e->getFile(),
                    'line'    => $e->getLine(),
                ]
            );
        }

        wp_safe_redirect(
            add_query_arg(
                [
                    'page'    => 'sbg-ai-layer',
                    'rebuilt' => '1',
                    'ok'      => $ok,
                    'reason'  => $reason,
                ],
                admin_url('options-general.php')
            )
        );
        exit;
    }

    public function handle_dismiss_upgrade_notice(): void
    {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('You are not allowed to perform this action.', 'sbg-ai-layer'));
        }

        check_admin_referer('sbgaila_ai_dismiss_upgrade_notice');

        update_option('sbgaila_ai_layer_upgrade_notice_dismissed', 1);

        wp_safe_redirect(
            add_query_arg(
                [
                    'page' => 'sbg-ai-layer',
                ],
                admin_url('options-general.php')
            )
        );
        exit;
    }

    public function render_upgrade_notice(): void
    {
        if (!current_user_can('manage_options')) {
            return;
        }

        if ($this->is_pro_active()) {
            return;
        }

        if (get_option('sbgaila_ai_layer_upgrade_notice_dismissed')) {
            return;
        }

        if (!function_exists('get_current_screen')) {
            return;
        }

        $screen = get_current_screen();

        if (!$screen || $screen->id !== 'settings_page_sbg-ai-layer') {
            return;
        }

        echo '<div class="notice notice-info">';
        echo '<p>';
        echo esc_html__(
            'SBG AI Layer Pro adds advanced AI enrichment, remote analysis, and automation features on top of the free discovery layer.',
            'sbg-ai-layer'
        );
        echo ' ';
        echo '<a href="' . esc_url($this->pro_product_url()) . '" target="_blank" rel="noopener noreferrer">';
        echo esc_html__('Learn more about Pro', 'sbg-ai-layer');
        echo '</a>';
        echo '</p>';

        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" style="margin-top: 8px;">';
        wp_nonce_field('sbgaila_ai_dismiss_upgrade_notice');
        echo '<input type="hidden" name="action" value="sbgaila_ai_dismiss_upgrade_notice" />';
        submit_button(__('Dismiss', 'sbg-ai-layer'), 'secondary small', 'submit', false);
        echo '</form>';
        echo '</div>';
    }

    private function endpoints(): array
    {
        return [
            __('AI Discovery (HTML)', 'sbg-ai-layer')       => home_url('/ai-discovery'),
            __('LLM Index (JSON)', 'sbg-ai-layer')          => home_url('/.well-known/llm-index.json'),
            __('LLMs Manifest (TXT)', 'sbg-ai-layer')       => home_url('/llms.txt'),
            __('AI Sitemap (XML)', 'sbg-ai-layer')          => home_url('/.well-known/ai-sitemap.xml'),
            __('Entities (JSON)', 'sbg-ai-layer')           => home_url('/entities.json'),
            __('Knowledge Graph (JSON-LD)', 'sbg-ai-layer') => home_url('/knowledge.graph.jsonld'),
        ];
    }

    private function build_info(): array
    {
        $info = get_option( SBGAILA_AI_Layer::OPT_BUILD_INFO, [] );

        if ( ! is_array( $info ) || empty( $info ) ) {
            $legacy_info = get_option( 'sbg_ai_layer_build_info', [] );
            if ( is_array( $legacy_info ) ) {
                $info = $legacy_info;
            }
        }

        return is_array( $info ) ? $info : [];
    }

    public function render(): void
    {
        if (!current_user_can('manage_options')) {
            return;
        }

        $rebuilt = filter_input(INPUT_GET, 'rebuilt', FILTER_SANITIZE_FULL_SPECIAL_CHARS);
        $ok      = filter_input(INPUT_GET, 'ok', FILTER_SANITIZE_FULL_SPECIAL_CHARS);
        $reason  = filter_input(INPUT_GET, 'reason', FILTER_SANITIZE_FULL_SPECIAL_CHARS);

        $endpoints     = $this->endpoints();
        $info          = $this->build_info();
        $is_pro_active = $this->is_pro_active();

        echo '<div class="wrap">';
        echo '<h1>' . esc_html__('SBG AI Layer', 'sbg-ai-layer') . '</h1>';

        if ($rebuilt === '1') {
            if ($ok === '1') {
                echo '<div class="notice notice-success"><p>' . esc_html__('Cache rebuilt.', 'sbg-ai-layer') . '</p></div>';
            } elseif ($reason === 'storage_engine') {
                echo '<div class="notice notice-error"><p>' . esc_html__('Rebuild failed: the WordPress options table must use InnoDB or MyISAM. Ask your hosting provider or plugin support to check the storage engine and PHP error log.', 'sbg-ai-layer') . '</p></div>';
            } else {
                echo '<div class="notice notice-error"><p>' . esc_html__('Rebuild failed. Check your PHP error log or contact plugin support.', 'sbg-ai-layer') . '</p></div>';
            }
        }

        echo '<h2>' . esc_html__('Endpoints', 'sbg-ai-layer') . '</h2>';
        echo '<p>' . esc_html__(
                'These endpoints are generated by the plugin and provide machine-readable discovery data for AI systems, search tools, and other crawlers.',
                'sbg-ai-layer'
            ) . '</p>';

        echo '<table class="widefat striped" style="max-width: 1000px;">';
        echo '<thead><tr><th>' . esc_html__('Resource', 'sbg-ai-layer') . '</th><th>' . esc_html__('URL', 'sbg-ai-layer') . '</th></tr></thead>';
        echo '<tbody>';

        foreach ($endpoints as $name => $url) {
            echo '<tr>';
            echo '<td>' . esc_html($name) . '</td>';
            echo '<td><a href="' . esc_url($url) . '" target="_blank" rel="noopener noreferrer">' . esc_html($url) . '</a></td>';
            echo '</tr>';
        }

        echo '</tbody>';
        echo '</table>';

        echo '<h2>' . esc_html__('Rebuild', 'sbg-ai-layer') . '</h2>';
        echo '<p>' . esc_html__(
                'The plugin rebuilds its cache automatically after content changes and on a twice-daily schedule. Use this button when you want an immediate refresh.',
                'sbg-ai-layer'
            ) . '</p>';
        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '">';
        echo '<input type="hidden" name="action" value="sbgaila_ai_rebuild" />';
        wp_nonce_field('sbgaila_ai_rebuild');
        submit_button(__('Rebuild cache now', 'sbg-ai-layer'));
        echo '</form>';

        if (!empty($info)) {
            echo '<h2>' . esc_html__('Last build', 'sbg-ai-layer') . '</h2>';
            echo '<table class="widefat striped" style="max-width: 600px;"><tbody>';

            foreach ($info as $k => $v) {
                if (is_array($v) || is_object($v)) {
                    continue;
                }

                echo '<tr><td style="width: 220px;">' . esc_html((string) $k) . '</td><td>' . esc_html((string) $v) . '</td></tr>';
            }

            echo '</tbody></table>';
        }

        echo '<h2>' . esc_html__('Installer notes', 'sbg-ai-layer') . '</h2>';
        echo '<ol>';
        echo '<li>' . esc_html__(
                'After activation, visit Settings → Permalinks and click Save once if your server does not automatically pick up rewrite rules.',
                'sbg-ai-layer'
            ) . '</li>';
        echo '<li>' . esc_html__(
                'If your robots.txt is managed by another plugin, make sure it does not block /llms.txt, /.well-known/llm-index.json, or your sitemap.',
                'sbg-ai-layer'
            ) . '</li>';
        echo '</ol>';

        echo '<p style="margin-top: 18px;">' . wp_kses(
                sprintf(
                /* translators: 1: action hook name, 2: filter hook name */
                    __('Extensions can integrate using the <code>%1$s</code> action and the <code>%2$s</code> filter.', 'sbg-ai-layer'),
                    'sbgaila_ai_layer_loaded',
                    'sbgaila_ai_layer_features'
                ),
                ['code' => []]
            ) . '</p>';

        if (!$is_pro_active) {
            echo '<hr />';
            echo '<h2>' . esc_html__('Upgrade to Pro', 'sbg-ai-layer') . '</h2>';
            echo '<p>' . esc_html__(
                    'The free plugin gives your site a clean AI discovery layer. SBG AI Layer Pro adds advanced enrichment and automation to help modern AI systems understand your content more deeply.',
                    'sbg-ai-layer'
                ) . '</p>';

            echo '<ul style="list-style: disc; padding-left: 20px;">';
            echo '<li>' . esc_html__('Remote AI enrichment for deeper content analysis', 'sbg-ai-layer') . '</li>';
            echo '<li>' . esc_html__('Expanded knowledge graph and semantic output generation', 'sbg-ai-layer') . '</li>';
            echo '<li>' . esc_html__('Automated optimization insights and crawl-shaping support', 'sbg-ai-layer') . '</li>';
            echo '<li>' . esc_html__('Artifact generation designed for AI discovery workflows', 'sbg-ai-layer') . '</li>';
            echo '<li>' . esc_html__('Ongoing platform improvements and feature updates', 'sbg-ai-layer') . '</li>';
            echo '</ul>';

            echo '<p>';
            echo '<a href="' . esc_url($this->pro_product_url()) . '" target="_blank" rel="noopener noreferrer" class="button button-primary">';
            echo esc_html__('Learn more about Pro', 'sbg-ai-layer');
            echo '</a>';
            echo '</p>';
        }

        echo '</div>';
    }
}