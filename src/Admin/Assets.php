<?php
/**
 * Loads the admin app on TetherPress screens only.
 *
 * @package TetherPress
 */

declare(strict_types=1);

namespace TetherPress\Admin;

use TetherPress\Settings;

final class Assets {

	public const HANDLE = 'tetherpress-admin';

	public static function enqueue( string $hook ): void {
		if ( ! Menu::is_our_screen() ) {
			return;
		}

		$asset_file = TETHERPRESS_DIR . 'build/index.asset.php';
		if ( ! is_readable( $asset_file ) ) {
			add_action( 'admin_notices', array( self::class, 'notice_missing_build' ) );
			return;
		}
		$asset = require $asset_file;
		$url   = plugins_url( 'build/', TETHERPRESS_FILE );

		wp_enqueue_script( self::HANDLE, $url . 'index.js', $asset['dependencies'], $asset['version'], true );
		if ( is_readable( TETHERPRESS_DIR . 'build/index.css' ) ) {
			wp_enqueue_style( self::HANDLE, $url . 'index.css', array(), $asset['version'] );
		}
		wp_set_script_translations( self::HANDLE, 'tetherpress', TETHERPRESS_DIR . 'languages' );

		wp_add_inline_script( self::HANDLE, 'window.tetherpressAdmin = ' . wp_json_encode( self::boot_data() ) . ';', 'before' );

		// Full-bleed layout: our header runs edge to edge like the design.
		wp_add_inline_style(
			self::HANDLE,
			'.tetherpress-admin #wpcontent{padding-left:0}'
			. '.tetherpress-admin #wpbody-content{padding-bottom:0}'
			. '.tetherpress-admin #wpfooter{display:none}'
			. '.tetherpress-admin #wpbody-content>.notice,.tetherpress-admin #wpbody-content>.error,.tetherpress-admin #wpbody-content>.updated{margin:12px 20px}'
			. '.tetherpress-admin #wpbody-content .screen-reader-shortcut{display:none}'
			. '.tetherpress-admin{background:#F6F7F9}'
		);
	}

	/** @return array<string, mixed> */
	public static function boot_data(): array {
		$user  = wp_get_current_user();
		$pages = array();
		foreach ( Menu::pages() as $slug => $page ) {
			$pages[ $page['route'] ] = $slug;
		}
		return array(
			'route'    => Menu::current_route(),
			'pages'    => $pages,
			'adminUrl' => admin_url(),
			'version'  => defined( 'TETHERPRESS_VERSION' ) ? TETHERPRESS_VERSION : '',
			'enabled'  => Settings::is_enabled(),
			'site'     => array(
				'name'   => get_bloginfo( 'name' ),
				'url'    => home_url( '/' ),
				'mcpUrl' => rest_url( 'mcp/tetherpress' ),
			),
			'user'     => array(
				'id'         => (int) $user->ID,
				'name'       => $user->display_name,
				'isAdmin'    => Access::is_admin(),
				'canConnect' => Access::can_connect(),
			),
		);
	}

	public static function notice_missing_build(): void {
		echo '<div class="notice notice-error"><p>' . esc_html__( 'TetherPress is missing its admin files. Run "npm install && npm run build" or install a release zip.', 'tetherpress' ) . '</p></div>';
	}
}
