<?php
/**
 * Plugin Name: SBG AI Layer
 * Plugin URI: https://solutionsbybg.com/
 * Description: Adds AI discovery and machine-readable AI endpoints to help modern crawlers understand your WordPress site.
 * Version: 2.1.6
 * Author: Solutions By BG
 * Requires at least: 6.0
 * Tested up to: 6.9
 * Requires PHP: 7.4
 * Text Domain: sbg-ai-layer
 * Domain Path: /languages
 * License: GPL v2 or later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 */

if (!defined('ABSPATH')) {
    exit;
}

define('SBGAILA_AI_LAYER_VERSION', '2.1.6');
define('SBGAILA_AI_LAYER_PATH', plugin_dir_path(__FILE__));
define('SBGAILA_AI_LAYER_URL', plugin_dir_url(__FILE__));

require_once SBGAILA_AI_LAYER_PATH . 'includes/class-ai-layer.php';
require_once SBGAILA_AI_LAYER_PATH . 'includes/class-admin-settings.php';

register_activation_hook(__FILE__, ['SBGAILA_AI_Layer', 'activate']);
register_deactivation_hook(__FILE__, ['SBGAILA_AI_Layer', 'deactivate']);

$GLOBALS['sbgaila_ai_layer'] = new SBGAILA_AI_Layer();
$GLOBALS['sbgaila_ai_layer_admin_settings'] = new SBGAILA_Admin_Settings( $GLOBALS['sbgaila_ai_layer'] );

/**
 * Allow extensions, such as a Pro add-on, to bootstrap after the Free core loads.
 */
do_action('sbgaila_ai_layer_loaded', $GLOBALS['sbgaila_ai_layer']);
