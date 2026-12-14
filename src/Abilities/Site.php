<?php
/**
 * tetherpress/site-info
 *
 * @package TetherPress
 */

declare(strict_types=1);

namespace TetherPress\Abilities;

final class Site {

	public static function register(): void {
		Registry::add(
			'tetherpress/site-info',
			__( 'Site info', 'tetherpress' ),
			__( 'Basic facts about this WordPress site: name, URL, WordPress version, language, theme, content types and (for admins) active plugins. Call this first.', 'tetherpress' ),
			Registry::schema( array() ),
			array( self::class, 'execute' ),
			static fn(): bool => current_user_can( 'edit_posts' ),
			array(
				'readonly'   => true,
				'idempotent' => true,
			)
		);
	}

	/** @return array<string, mixed> */
	public static function execute(): array {
		global $wp_version;
		$theme = wp_get_theme();

		$types = array();
		foreach ( Posts::post_types() as $type ) {
			$types[] = array(
				'name'  => $type->name,
				'label' => $type->label,
			);
		}

		$info = array(
			'name'        => get_bloginfo( 'name' ),
			'description' => get_bloginfo( 'description' ),
			'url'         => home_url( '/' ),
			'wordpress'   => $wp_version,
			'language'    => get_locale(),
			'timezone'    => wp_timezone_string(),
			'theme'       => array(
				'name'        => $theme->get( 'Name' ),
				'version'     => $theme->get( 'Version' ),
				'block_theme' => $theme->is_block_theme(),
			),
			'post_types'  => $types,
			'tetherpress' => array(
				'version'    => TETHERPRESS_VERSION,
				'turned_off' => \TetherPress\Settings::disabled_abilities(),
				'packs'      => self::packs(),
				'note'       => 'Every write is recorded. Use tetherpress/list-changes to see changes and tetherpress/undo to revert one.',
			),
		);

		if ( current_user_can( 'activate_plugins' ) ) {
			if ( ! function_exists( 'get_plugins' ) ) {
				require_once ABSPATH . 'wp-admin/includes/plugin.php';
			}
			$plugins = array();
			foreach ( get_plugins() as $file => $data ) {
				if ( is_plugin_active( $file ) ) {
					$plugins[] = array(
						'name'    => $data['Name'],
						'version' => $data['Version'],
					);
				}
			}
			$info['active_plugins'] = $plugins;
		}

		return $info;
	}

	/**
	 * Active plugin packs and their abilities (reach them through mcp-adapter-execute-ability).
	 *
	 * @return array<int, array{id: string, label: string, abilities: string[]}>
	 */
	private static function packs(): array {
		$out = array();
		foreach ( \TetherPress\Packs\Packs::all() as $pack ) {
			if ( \TetherPress\Packs\Packs::STATUS_ACTIVE === $pack['status'] ) {
				$out[] = array(
					'id'        => $pack['id'],
					'label'     => $pack['label'],
					'abilities' => $pack['abilities'],
				);
			}
		}
		return $out;
	}
}
