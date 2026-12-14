<?php
/**
 * wp-admin screens: menu pages, the React app, its REST API and the admin bar status.
 *
 * @package TetherPress
 */

declare(strict_types=1);

namespace TetherPress\Admin;

use TetherPress\Settings;

final class Admin {

	public static function register(): void {
		add_action( 'admin_menu', array( Menu::class, 'register' ) );
		add_action( 'admin_enqueue_scripts', array( Assets::class, 'enqueue' ) );
		add_action( 'rest_api_init', array( RestController::class, 'register_routes' ) );
		add_action( 'admin_bar_menu', array( self::class, 'admin_bar' ), 100 );
		add_action( 'admin_head', array( self::class, 'admin_bar_style' ) );
		add_action( 'wp_head', array( self::class, 'admin_bar_style' ) );
		add_filter( 'plugin_action_links_' . plugin_basename( TETHERPRESS_FILE ), array( self::class, 'action_links' ) );
	}

	/** "AI access on / paused" in the admin bar, so the state is visible everywhere. */
	public static function admin_bar( \WP_Admin_Bar $bar ): void {
		if ( ! is_admin_bar_showing() || ! current_user_can( 'edit_posts' ) ) {
			return;
		}
		$on = Settings::is_enabled();
		$bar->add_node(
			array(
				'id'     => 'tetherpress-status',
				'parent' => 'top-secondary',
				'title'  => '<span class="tp-ab-dot" aria-hidden="true"></span><span class="tp-ab-label">' . esc_html( $on ? __( 'AI access on', 'tetherpress' ) : __( 'AI access paused', 'tetherpress' ) ) . '</span>',
				'href'   => admin_url( 'admin.php?page=' . Menu::SLUG ),
				'meta'   => array(
					'class' => $on ? 'tp-ab-on' : 'tp-ab-off',
					'title' => __( 'Open TetherPress', 'tetherpress' ),
				),
			)
		);
	}

	public static function admin_bar_style(): void {
		if ( ! is_admin_bar_showing() || ! current_user_can( 'edit_posts' ) ) {
			return;
		}
		echo '<style id="tetherpress-admin-bar">'
			. '#wpadminbar #wp-admin-bar-tetherpress-status>.ab-item{display:flex;align-items:center;gap:6px}'
			. '#wpadminbar #wp-admin-bar-tetherpress-status .tp-ab-label{background:#2C3338;border-radius:3px;padding:0 8px 0 21px;margin-left:-15px;line-height:22px;font-size:12px}'
			. '#wpadminbar #wp-admin-bar-tetherpress-status .tp-ab-dot{width:7px;height:7px;border-radius:50%;background:#4AB866;position:relative;z-index:1;margin-left:8px}'
			. '#wpadminbar #wp-admin-bar-tetherpress-status.tp-ab-off .tp-ab-dot{background:#D63638}'
			. '@media (max-width:782px){#wpadminbar #wp-admin-bar-tetherpress-status{display:none}}'
			. '</style>';
	}

	/**
	 * @param string[] $links
	 * @return string[]
	 */
	public static function action_links( array $links ): array {
		if ( current_user_can( 'edit_posts' ) ) {
			array_unshift( $links, '<a href="' . esc_url( admin_url( 'admin.php?page=' . Menu::SLUG ) ) . '">' . esc_html__( 'Open', 'tetherpress' ) . '</a>' );
		}
		return $links;
	}
}
