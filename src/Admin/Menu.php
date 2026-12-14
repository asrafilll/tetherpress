<?php
/**
 * Menu pages. Every submenu opens the same React app at its own route.
 *
 * @package TetherPress
 */

declare(strict_types=1);

namespace TetherPress\Admin;

final class Menu {

	public const SLUG = 'tetherpress';

	/** @var string[] Hook suffixes of our pages, for asset loading. */
	private static array $hooks = array();

	/**
	 * Submenu slug => route, title and capability.
	 *
	 * @return array<string, array{route: string, title: string, cap: string}>
	 */
	public static function pages(): array {
		return array(
			self::SLUG                => array(
				'route' => '/',
				'title' => __( 'Home', 'tetherpress' ),
				'cap'   => 'edit_posts',
			),
			self::SLUG . '-connect'   => array(
				'route' => '/connect',
				'title' => __( 'Connect an AI', 'tetherpress' ),
				'cap'   => Access::connect_capability(),
			),
			self::SLUG . '-activity'  => array(
				'route' => '/activity',
				'title' => __( 'Activity', 'tetherpress' ),
				'cap'   => 'edit_posts',
			),
			self::SLUG . '-abilities' => array(
				'route' => '/abilities',
				'title' => __( 'Abilities', 'tetherpress' ),
				'cap'   => 'manage_options',
			),
			self::SLUG . '-apps'      => array(
				'route' => '/apps',
				'title' => __( 'Connected apps', 'tetherpress' ),
				'cap'   => 'manage_options',
			),
			self::SLUG . '-settings'  => array(
				'route' => '/settings',
				'title' => __( 'Settings', 'tetherpress' ),
				'cap'   => 'manage_options',
			),
		);
	}

	public static function register(): void {
		self::$hooks[] = (string) add_menu_page(
			__( 'TetherPress', 'tetherpress' ),
			__( 'TetherPress', 'tetherpress' ),
			'edit_posts',
			self::SLUG,
			array( self::class, 'render' ),
			self::icon(),
			58
		);

		foreach ( self::pages() as $slug => $page ) {
			self::$hooks[] = (string) add_submenu_page(
				self::SLUG,
				$page['title'] . ' ‹ ' . __( 'TetherPress', 'tetherpress' ),
				$page['title'],
				$page['cap'],
				$slug,
				array( self::class, 'render' )
			);
		}

		add_filter( 'admin_body_class', array( self::class, 'body_class' ) );
	}

	/** @return string[] */
	public static function hooks(): array {
		return array_values( array_filter( self::$hooks ) );
	}

	public static function is_our_screen(): bool {
		$page = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification
		return isset( self::pages()[ $page ] );
	}

	public static function current_route(): string {
		$page = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification
		return self::pages()[ $page ]['route'] ?? '/';
	}

	public static function body_class( string $classes ): string {
		return self::is_our_screen() ? $classes . ' tetherpress-admin' : $classes;
	}

	public static function render(): void {
		echo '<hr class="wp-header-end" hidden />';
		echo '<div id="tetherpress-root" data-route="' . esc_attr( self::current_route() ) . '">';
		echo '<noscript><p style="padding:24px">' . esc_html__( 'TetherPress needs JavaScript to show this page.', 'tetherpress' ) . '</p></noscript>';
		echo '</div>';
	}

	/** Filled sparkle mark; WordPress recolours it to match the admin colour scheme. */
	private static function icon(): string {
		$svg = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 20 20"><path fill="black" d="M8 1.5l1.7 4.6 4.6 1.7-4.6 1.7L8 14.1 6.3 9.5 1.7 7.8l4.6-1.7zM15 11l.95 2.3 2.3.95-2.3.95L15 17.5l-.95-2.3-2.3-.95 2.3-.95z"/></svg>';
		return 'data:image/svg+xml;base64,' . base64_encode( $svg ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
	}
}
