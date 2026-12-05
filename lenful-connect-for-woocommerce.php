<?php
/**
 * Plugin Name: Lenful Connect for WooCommerce
 * Description: Manually or automatically sync selected WooCommerce orders to Lenful V8, then monitor fulfillment, item tracking and gross profit.
 * Version: 0.3.0
 * Requires at least: 6.4
 * Requires PHP: 7.4
 * Requires Plugins: woocommerce
 * Text Domain: lenful-connect-for-woocommerce
 * License: GPLv2 or later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Author: Lenful
 */

defined('ABSPATH') || exit;

define('LENFUL_WOO_VERSION', '0.3.0');
define('LENFUL_WOO_DIR', plugin_dir_path(__FILE__));
require_once LENFUL_WOO_DIR . 'includes/class-lenful-woo-api.php';
require_once LENFUL_WOO_DIR . 'includes/class-lenful-woo-bridge.php';

add_action('before_woocommerce_init', static function () {
    if (class_exists('Automattic\\WooCommerce\\Utilities\\FeaturesUtil')) {
        \Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility('custom_order_tables', __FILE__, true);
    }
});

register_activation_hook(__FILE__, array('Lenful_Woo_Bridge', 'activate'));
register_deactivation_hook(__FILE__, array('Lenful_Woo_Bridge', 'deactivate'));
add_action('plugins_loaded', array('Lenful_Woo_Bridge', 'boot'), 20);
