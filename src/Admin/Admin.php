<?php
/**
 * wp-admin screens: menu pages, the React app, its REST API and the admin bar status.
 *
 * @package CordWP
 */

declare(strict_types=1);

namespace CordWP\Admin;

use CordWP\Settings;

final class Admin {

	public static function register(): void {
		add_action( 'admin_menu', array( Menu::class, 'register' ) );
		add_action( 'admin_enqueue_scripts', array( Assets::class, 'enqueue' ) );
		add_action( 'rest_api_init', array( RestController::class, 'register_routes' ) );
		add_action( 'admin_bar_menu', array( self::class, 'admin_bar' ), 100 );
		add_action( 'admin_enqueue_scripts', array( self::class, 'admin_bar_style' ) );
		add_filter( 'plugin_action_links_' . plugin_basename( CORDWP_FILE ), array( self::class, 'action_links' ) );
	}

	/**
	 * Whether to show the "AI access on / paused" indicator: in wp-admin only, and only to
	 * people who can change that switch (manage_options). Never on the front end.
	 */
	public static function show_admin_bar_status(): bool {
		return is_admin() && is_admin_bar_showing() && current_user_can( 'manage_options' );
	}

	/** "AI access on / paused" in the wp-admin bar for administrators. */
	public static function admin_bar( \WP_Admin_Bar $bar ): void {
		if ( ! self::show_admin_bar_status() ) {
			return;
		}
		$on = Settings::is_enabled();
		$bar->add_node(
			array(
				'id'     => 'cordwp-status',
				'parent' => 'top-secondary',
				'title'  => '<span class="cordwp-ab-dot" aria-hidden="true"></span><span class="cordwp-ab-label">' . esc_html( $on ? __( 'AI access on', 'cordwp' ) : __( 'AI access paused', 'cordwp' ) ) . '</span>',
				'href'   => admin_url( 'admin.php?page=' . Menu::SLUG ),
				'meta'   => array(
					'class' => $on ? 'cordwp-ab-on' : 'cordwp-ab-off',
					'title' => __( 'Open CordWP', 'cordwp' ),
				),
			)
		);
	}

	/** Styles for the indicator, enqueued on admin_enqueue_scripts as an inline style of a registered handle. */
	public static function admin_bar_style(): void {
		if ( ! self::show_admin_bar_status() ) {
			return;
		}
		wp_register_style( 'cordwp-admin-bar', false, array( 'admin-bar' ), CORDWP_VERSION );
		wp_enqueue_style( 'cordwp-admin-bar' );
		wp_add_inline_style(
			'cordwp-admin-bar',
			'#wpadminbar #wp-admin-bar-cordwp-status>.ab-item{display:flex;align-items:center;gap:6px}'
			. '#wpadminbar #wp-admin-bar-cordwp-status .cordwp-ab-label{background:#2C3338;border-radius:3px;padding:0 8px 0 21px;margin-left:-15px;line-height:22px;font-size:12px}'
			. '#wpadminbar #wp-admin-bar-cordwp-status .cordwp-ab-dot{width:7px;height:7px;border-radius:50%;background:#4AB866;position:relative;z-index:1;margin-left:8px}'
			. '#wpadminbar #wp-admin-bar-cordwp-status.cordwp-ab-off .cordwp-ab-dot{background:#D63638}'
			. '@media (max-width:782px){#wpadminbar #wp-admin-bar-cordwp-status{display:none}}'
		);
	}

	/**
	 * @param string[] $links
	 * @return string[]
	 */
	public static function action_links( array $links ): array {
		if ( current_user_can( 'edit_posts' ) ) {
			array_unshift( $links, '<a href="' . esc_url( admin_url( 'admin.php?page=' . Menu::SLUG ) ) . '">' . esc_html__( 'Open', 'cordwp' ) . '</a>' );
		}
		return $links;
	}
}
