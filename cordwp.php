<?php
/**
 * Plugin Name:       CordWP
 * Plugin URI:        https://github.com/asrafilll/tetherpress
 * Description:       Open-source MCP server for WordPress. AI apps work on your content as the user who connected them, with a change history and one-click undo for most changes.
 * Version:           1.1.0
 * Requires at least: 6.9
 * Requires PHP:      8.1
 * Author:            Asrafil Rizal
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       cordwp
 * Domain Path:       /languages
 *
 * @package CordWP
 */

declare(strict_types=1);

defined( 'ABSPATH' ) || exit;

define( 'CORDWP_VERSION', '1.1.0' );
define( 'CORDWP_FILE', __FILE__ );
define( 'CORDWP_DIR', plugin_dir_path( __FILE__ ) );

// Translations load just in time (WordPress 4.6+): language packs from
// translate.wordpress.org land in wp-content/languages/plugins/ and need no
// load_plugin_textdomain() call. languages/cordwp.pot is the template.

$cordwp_autoload = __DIR__ . '/vendor/autoload_packages.php';

if ( ! is_readable( $cordwp_autoload ) ) {
	add_action(
		'admin_notices',
		static function (): void {
			// Only on the Plugins screen, to people who manage plugins.
			$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
			if ( ! $screen || 'plugins' !== $screen->id || ! current_user_can( 'activate_plugins' ) ) {
				return;
			}
			echo '<div class="notice notice-error"><p>' . esc_html__( 'CordWP is missing its vendor folder. Run "composer install" or install a release zip.', 'cordwp' ) . '</p></div>';
		}
	);
	return;
}

require_once $cordwp_autoload;

register_activation_hook( __FILE__, array( \CordWP\Install::class, 'activate' ) );
register_deactivation_hook(
	__FILE__,
	static function (): void {
		\CordWP\Install::deactivate();
		\CordWP\OAuth\OAuth::deactivate();
	}
);
add_action( 'plugins_loaded', array( \CordWP\Plugin::class, 'boot' ) );
