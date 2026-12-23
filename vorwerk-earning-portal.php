<?php
/**
 * Plugin Name:       Vorwerk Earning Portal
 * Description:       Studio Owner / Advisor Earning Programs (TM7): enrollment, serial-number sales, rewards, email-OTP login.
 * Version:           2.12.0
 * Requires PHP:      7.4
 * Requires at least: 5.8
 * Tested up to:      7.1
 * Update URI:        https://github.com/sevenseas85/earning_program_wp_plugin
 * License:           GPL-2.0-or-later
 * Text Domain:       vorwerk-earning-portal
 * Domain Path:       /languages
 */

defined('ABSPATH') || exit;

define('VW_EP_VERSION', '2.12.0');
define('VW_EP_FILE', __FILE__);
define('VW_EP_DIR', plugin_dir_path(__FILE__));
define('VW_EP_URL', plugin_dir_url(__FILE__));

// PSR-4 style autoloader: Vorwerk\Portal\Foo\Bar -> includes/Foo/Bar.php
spl_autoload_register(static function (string $class): void {
    $prefix = 'Vorwerk\\Portal\\';
    if (strncmp($class, $prefix, strlen($prefix)) !== 0) {
        return;
    }
    $file = VW_EP_DIR . 'includes/' . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
    if (is_readable($file)) {
        require $file;
    }
});

register_activation_hook(__FILE__, ['Vorwerk\\Portal\\Plugin', 'activate']);
register_deactivation_hook(__FILE__, ['Vorwerk\\Portal\\Plugin', 'deactivate']);

if (version_compare(PHP_VERSION, '7.4', '>=')) {
    Vorwerk\Portal\Plugin::boot();
} else {
    add_action('admin_notices', static function (): void {
        echo '<div class="notice notice-error"><p>Vorwerk Earning Portal requires PHP 7.4 or newer.</p></div>';
    });
}
