<?php
/**
 * What the plugin registers with WordPress when it is loaded (PHP 8.4). The work is in plugin.php; nothing here loads the tool.
 */

declare(strict_types=1);

namespace ThreadSafeConnector;

if (!defined('ABSPATH')) {
    exit;
}

register_activation_hook(THREADSAFE_CONNECTOR_FILE, __NAMESPACE__ . '\\activate');
register_deactivation_hook(THREADSAFE_CONNECTOR_FILE, __NAMESPACE__ . '\\deactivate');

add_action('admin_menu', static function (): void {
    add_options_page('ThreadSafe Connector', 'ThreadSafe', 'manage_options', 'threadsafe-connector', __NAMESPACE__ . '\\render_page');
});

add_action('admin_notices', __NAMESPACE__ . '\\show_failure');
add_action('admin_notices', __NAMESPACE__ . '\\show_welcome');
add_filter('plugin_action_links_' . plugin_basename(THREADSAFE_CONNECTOR_FILE), __NAMESPACE__ . '\\action_links');
add_filter('update_plugins_www.the-loom.de', __NAMESPACE__ . '\\check_update', 10, 3);
add_filter('plugins_api', __NAMESPACE__ . '\\plugin_details', 10, 3);
add_filter('upgrader_pre_download', __NAMESPACE__ . '\\verified_download', 10, 4);
