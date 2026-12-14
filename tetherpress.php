<?php
/**
 * Plugin Name:       TetherPress
 * Plugin URI:        https://github.com/asrafilll/tetherpress
 * Description:       Open-source MCP server for WordPress. Any AI agent can work on your site with scoped access, a full change history and one-call undo.
 * Version:           1.0.0
 * Requires at least: 6.9
 * Requires PHP:      8.1
 * Author:            Asrafil Rizal
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       tetherpress
 * Domain Path:       /languages
 *
 * @package TetherPress
 */

declare(strict_types=1);

defined( 'ABSPATH' ) || exit;

define( 'TETHERPRESS_VERSION', '1.0.0' );
define( 'TETHERPRESS_FILE', __FILE__ );
define( 'TETHERPRESS_DIR', plugin_dir_path( __FILE__ ) );

// Translations load just in time (WordPress 4.6+): language packs from
// translate.wordpress.org land in wp-content/languages/plugins/ and need no
// load_plugin_textdomain() call. languages/tetherpress.pot is the template.

$tetherpress_autoload = __DIR__ . '/vendor/autoload_packages.php';

if ( ! is_readable( $tetherpress_autoload ) ) {
	add_action(
		'admin_notices',
		static function (): void {
			echo '<div class="notice notice-error"><p>' . esc_html__( 'TetherPress is missing its vendor folder. Run "composer install" or install a release zip.', 'tetherpress' ) . '</p></div>';
		}
	);
	return;
}

require_once $tetherpress_autoload;

register_activation_hook( __FILE__, array( \TetherPress\Install::class, 'activate' ) );
register_deactivation_hook(
	__FILE__,
	static function (): void {
		\TetherPress\Install::deactivate();
		\TetherPress\OAuth\OAuth::deactivate();
	}
);
add_action( 'plugins_loaded', array( \TetherPress\Plugin::class, 'boot' ) );
