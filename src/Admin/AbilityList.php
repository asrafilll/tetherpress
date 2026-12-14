<?php
/**
 * Every registered ability, grouped by the plugin (category) that added it,
 * with its on/off state. Off switches live in tetherpress_disabled_abilities.
 *
 * @package TetherPress
 */

declare(strict_types=1);

namespace TetherPress\Admin;

use TetherPress\Gate;
use TetherPress\Packs\Packs;
use TetherPress\Settings;

final class AbilityList {

	private const KNOWN = 'tetherpress_known_abilities';

	/**
	 * TetherPress's own abilities, split by what they work on so the list stays short.
	 * Area => [ability name suffixes]. Abilities not listed land in "More tools".
	 */
	private const AREAS = array(
		'posts'      => array( 'list-posts', 'get-post', 'create-post', 'update-post', 'delete-post' ),
		'blocks'     => array( 'get-blocks', 'update-block', 'list-block-types' ),
		'media'      => array( 'list-media', 'get-media', 'upload-media', 'update-media', 'delete-media' ),
		'terms'      => array( 'list-terms', 'create-term', 'update-term', 'delete-term', 'assign-terms' ),
		'menus'      => array( 'list-menus', 'list-menu-items', 'add-menu-item', 'update-menu-item', 'delete-menu-item', 'reorder-menu-items' ),
		'comments'   => array( 'list-comments', 'moderate-comments', 'reply-to-comment', 'update-comment' ),
		'settings'   => array( 'site-info', 'get-options', 'update-options' ),
		'users'      => array( 'list-users', 'get-user' ),
		'extensions' => array( 'list-plugins', 'activate-plugin', 'deactivate-plugin', 'list-themes', 'switch-theme' ),
		'history'    => array( 'list-changes', 'undo' ),
	);

	/** Logo colours for groups, picked by name so they stay stable. */
	private const PALETTE = array( '#7F54B3', '#A4286A', '#0E7C86', '#C2410C', '#1D4ED8', '#047857', '#B45309', '#6D28D9', '#BE123C', '#0369A1' );

	/** @return array<int, array<string, mixed>> Abilities a person can switch, as plain arrays. */
	public static function abilities(): array {
		if ( ! function_exists( 'wp_get_abilities' ) ) {
			return array();
		}
		$disabled = Settings::disabled_abilities();
		$out      = array();
		foreach ( wp_get_abilities() as $ability ) {
			$name = (string) $ability->get_name();
			// mcp-adapter's dispatchers are never gated on their own; switching them does nothing.
			if ( str_starts_with( $name, 'mcp-adapter/' ) ) {
				continue;
			}
			$cat   = (string) $ability->get_category();
			$group = '' !== $cat ? $cat : (string) strstr( $name . '/', '/', true );
			if ( 'tetherpress' === $group ) {
				$group = 'tetherpress:' . self::area( $name );
			}
			$out[] = array(
				'name'        => $name,
				'label'       => self::label( $name, (string) $ability->get_label() ),
				'description' => (string) $ability->get_description(),
				'tier'        => Gate::tier( $name ),
				'enabled'     => ! in_array( $name, $disabled, true ),
				'group'       => $group,
			);
		}
		return $out;
	}

	/** @return array<string, mixed> */
	public static function all(): array {
		$abilities = self::abilities();
		$groups    = array();
		$tiers     = array(
			'read'   => 0,
			'write'  => 0,
			'manage' => 0,
		);
		$on_tiers  = $tiers;
		$on        = 0;

		foreach ( $abilities as $a ) {
			$g = $a['group'];
			if ( ! isset( $groups[ $g ] ) ) {
				$groups[ $g ] = self::group_info( $g, $a['name'] );
			}
			$groups[ $g ]['abilities'][] = $a;
			++$tiers[ $a['tier'] ];
			if ( $a['enabled'] ) {
				++$on;
				++$on_tiers[ $a['tier'] ];
			}
		}

		$order = array(
			'read'   => 0,
			'write'  => 1,
			'manage' => 2,
		);
		foreach ( $groups as &$group ) {
			usort( $group['abilities'], static fn( $x, $y ) => 0 !== ( $order[ $x['tier'] ] <=> $order[ $y['tier'] ] ) ? $order[ $x['tier'] ] <=> $order[ $y['tier'] ] : strcasecmp( $x['label'], $y['label'] ) );
			$group['on']    = count( array_filter( $group['abilities'], static fn( $a ) => $a['enabled'] ) );
			$group['total'] = count( $group['abilities'] );
		}
		unset( $group );

		$groups = array_values( $groups );
		// TetherPress areas first, in the order of AREAS; then other plugins by name.
		$rank = array_flip( array_map( static fn( $a ) => 'tetherpress:' . $a, array_merge( array_keys( self::AREAS ), array( 'other' ) ) ) );
		usort(
			$groups,
			static function ( $x, $y ) use ( $rank ) {
				$rx = $rank[ $x['id'] ] ?? 100;
				$ry = $rank[ $y['id'] ] ?? 100;
				return $rx !== $ry ? $rx <=> $ry : strcasecmp( $x['name'], $y['name'] );
			}
		);

		return array(
			'master'   => Settings::is_enabled(),
			'total'    => count( $abilities ),
			'on'       => $on,
			'tiers'    => $tiers,
			'on_tiers' => $on_tiers,
			'groups'   => $groups,
			'new'      => self::new_since_last_visit( $abilities, $groups ),
		);
	}

	/** Area of a TetherPress ability, like "posts" or "menus". */
	private static function area( string $name ): string {
		$short = substr( $name, strlen( 'tetherpress/' ) );
		foreach ( self::AREAS as $area => $names ) {
			if ( in_array( $short, $names, true ) ) {
				return $area;
			}
		}
		return 'other';
	}

	/** Plain-English label for a TetherPress ability on this screen; other plugins' labels stay as they wrote them. */
	public static function label( string $name, string $fallback ): string {
		$labels = array(
			'tetherpress/list-posts'         => __( 'Find posts and pages', 'tetherpress' ),
			'tetherpress/get-post'           => __( 'Read a post or page', 'tetherpress' ),
			'tetherpress/create-post'        => __( 'Create posts and pages', 'tetherpress' ),
			'tetherpress/update-post'        => __( 'Edit posts and pages', 'tetherpress' ),
			'tetherpress/delete-post'        => __( 'Delete posts and pages', 'tetherpress' ),
			'tetherpress/get-blocks'         => __( 'Read the blocks on a page', 'tetherpress' ),
			'tetherpress/update-block'       => __( 'Edit one block on a page', 'tetherpress' ),
			'tetherpress/list-block-types'   => __( 'See which blocks are available', 'tetherpress' ),
			'tetherpress/list-media'         => __( 'Find images and files', 'tetherpress' ),
			'tetherpress/get-media'          => __( 'Read image and file details', 'tetherpress' ),
			'tetherpress/upload-media'       => __( 'Add images and files from a link', 'tetherpress' ),
			'tetherpress/update-media'       => __( 'Edit image details and alt text', 'tetherpress' ),
			'tetherpress/delete-media'       => __( 'Delete images and files', 'tetherpress' ),
			'tetherpress/list-terms'         => __( 'Read categories and tags', 'tetherpress' ),
			'tetherpress/create-term'        => __( 'Create categories and tags', 'tetherpress' ),
			'tetherpress/update-term'        => __( 'Edit categories and tags', 'tetherpress' ),
			'tetherpress/delete-term'        => __( 'Delete categories and tags', 'tetherpress' ),
			'tetherpress/assign-terms'       => __( 'Put posts in categories and tags', 'tetherpress' ),
			'tetherpress/list-menus'         => __( 'Read menus', 'tetherpress' ),
			'tetherpress/list-menu-items'    => __( 'Read the links in a menu', 'tetherpress' ),
			'tetherpress/add-menu-item'      => __( 'Add links to menus', 'tetherpress' ),
			'tetherpress/update-menu-item'   => __( 'Edit menu links', 'tetherpress' ),
			'tetherpress/delete-menu-item'   => __( 'Remove menu links', 'tetherpress' ),
			'tetherpress/reorder-menu-items' => __( 'Reorder menu links', 'tetherpress' ),
			'tetherpress/list-comments'      => __( 'Read comments', 'tetherpress' ),
			'tetherpress/moderate-comments'  => __( 'Approve, spam or trash comments', 'tetherpress' ),
			'tetherpress/reply-to-comment'   => __( 'Reply to comments', 'tetherpress' ),
			'tetherpress/update-comment'     => __( 'Edit comments', 'tetherpress' ),
			'tetherpress/site-info'          => __( 'Read basic site info', 'tetherpress' ),
			'tetherpress/get-options'        => __( 'Read site settings', 'tetherpress' ),
			'tetherpress/update-options'     => __( 'Change site settings', 'tetherpress' ),
			'tetherpress/list-users'         => __( 'See who has an account', 'tetherpress' ),
			'tetherpress/get-user'           => __( 'Read a user’s profile', 'tetherpress' ),
			'tetherpress/list-plugins'       => __( 'See installed plugins', 'tetherpress' ),
			'tetherpress/activate-plugin'    => __( 'Turn plugins on', 'tetherpress' ),
			'tetherpress/deactivate-plugin'  => __( 'Turn plugins off', 'tetherpress' ),
			'tetherpress/list-themes'        => __( 'See installed themes', 'tetherpress' ),
			'tetherpress/switch-theme'       => __( 'Switch the theme', 'tetherpress' ),
			'tetherpress/list-changes'       => __( 'Read the change history', 'tetherpress' ),
			'tetherpress/undo'               => __( 'Undo changes', 'tetherpress' ),
			// Built into WordPress 6.9 (category "site" and "user").
			'core/get-site-info'             => __( 'Read the site’s name, address and language', 'tetherpress' ),
			'core/get-environment-info'      => __( 'Read the server setup (PHP and database versions)', 'tetherpress' ),
			'core/get-user-info'             => __( 'Read who the app is signed in as', 'tetherpress' ),
		);
		return $labels[ $name ] ?? $fallback;
	}

	/**
	 * Name and description of a TetherPress area group.
	 *
	 * @return array{0: string, 1: string}
	 */
	private static function area_info( string $area ): array {
		$areas = array(
			'posts'      => array( __( 'Posts and pages', 'tetherpress' ), __( 'Write, edit and tidy your content', 'tetherpress' ) ),
			'blocks'     => array( __( 'Blocks', 'tetherpress' ), __( 'Single blocks inside a post or page', 'tetherpress' ) ),
			'media'      => array( __( 'Media', 'tetherpress' ), __( 'Images and files in the Media Library', 'tetherpress' ) ),
			'terms'      => array( __( 'Categories and tags', 'tetherpress' ), __( 'How your posts are grouped', 'tetherpress' ) ),
			'menus'      => array( __( 'Menus', 'tetherpress' ), __( 'The links in your site’s menus', 'tetherpress' ) ),
			'comments'   => array( __( 'Comments', 'tetherpress' ), __( 'What visitors write under your posts', 'tetherpress' ) ),
			'settings'   => array( __( 'Site settings', 'tetherpress' ), __( 'Site title, tagline and other settings', 'tetherpress' ) ),
			'users'      => array( __( 'Users', 'tetherpress' ), __( 'People with an account (read only)', 'tetherpress' ) ),
			'extensions' => array( __( 'Plugins and themes', 'tetherpress' ), __( 'Turn plugins on or off and switch themes', 'tetherpress' ) ),
			'history'    => array( __( 'History and undo', 'tetherpress' ), __( 'What AI apps changed, and taking it back', 'tetherpress' ) ),
		);
		return $areas[ $area ] ?? array( __( 'More TetherPress tools', 'tetherpress' ), '' );
	}

	/** @return array<string, mixed> */
	private static function group_info( string $slug, string $sample ): array {
		if ( str_starts_with( $slug, 'tetherpress:' ) ) {
			list( $name, $desc ) = self::area_info( substr( $slug, strlen( 'tetherpress:' ) ) );
			return array(
				'id'          => $slug,
				'name'        => $name,
				'description' => $desc,
				'provider'    => 'TetherPress',
				'letter'      => strtoupper( function_exists( 'mb_substr' ) ? mb_substr( $name, 0, 1 ) : substr( $name, 0, 1 ) ),
				'color'       => '#5B5BF0',
				'abilities'   => array(),
			);
		}
		$name = '';
		$desc = '';
		$pack = '';
		// A TetherPress pack: show the plugin's name ("Yoast SEO"), not the category label.
		if ( str_starts_with( $slug, Packs::CATEGORY_PREFIX ) ) {
			$packs = Packs::all();
			$id    = substr( $slug, strlen( Packs::CATEGORY_PREFIX ) );
			if ( isset( $packs[ $id ] ) ) {
				$pack = $id;
				$name = $packs[ $id ]['label'];
				$desc = $packs[ $id ]['description'];
			}
		}
		// WordPress's own categories describe themselves for developers; say it plainly.
		$core = array(
			'site' => array( __( 'WordPress site info', 'tetherpress' ), __( 'Built into WordPress: the site’s name, address and setup', 'tetherpress' ) ),
			'user' => array( __( 'Your WordPress account', 'tetherpress' ), __( 'Built into WordPress: who the app is signed in as', 'tetherpress' ) ),
		);
		if ( '' === $name && isset( $core[ $slug ] ) && str_starts_with( $sample, 'core/' ) ) {
			list( $name, $desc ) = $core[ $slug ];
		}
		if ( '' === $name && function_exists( 'wp_get_ability_category' ) ) {
			$cat = wp_get_ability_category( $slug );
			if ( $cat ) {
				$name = (string) $cat->get_label();
				$desc = (string) $cat->get_description();
			}
		}
		if ( '' === $name ) {
			$name = Describe::provider( $sample );
		}
		$color = self::PALETTE[ abs( crc32( $slug ) ) % count( self::PALETTE ) ];
		return array(
			'id'          => $slug,
			'name'        => $name,
			'description' => $desc,
			'provider'    => '',
			'pack'        => $pack,
			'letter'      => strtoupper( function_exists( 'mb_substr' ) ? mb_substr( $name, 0, 1 ) : substr( $name, 0, 1 ) ),
			'color'       => $color,
			'abilities'   => array(),
		);
	}

	/**
	 * Groups that gained abilities since an admin last looked, for the "New plugin found" notice.
	 *
	 * @param array<int, array<string, mixed>> $abilities
	 * @param array<int, array<string, mixed>> $groups
	 * @return array<int, array<string, mixed>>
	 */
	private static function new_since_last_visit( array $abilities, array $groups ): array {
		$names = array_column( $abilities, 'name' );
		$known = get_option( self::KNOWN, null );
		if ( ! is_array( $known ) ) {
			update_option( self::KNOWN, $names, false );
			return array();
		}
		$fresh = array_diff( $names, $known );
		if ( ! $fresh ) {
			return array();
		}
		$by_group = array();
		foreach ( $abilities as $a ) {
			if ( in_array( $a['name'], $fresh, true ) ) {
				$by_group[ $a['group'] ][] = $a;
			}
		}
		// One notice per plugin: TetherPress's own areas count as one plugin.
		$out = array();
		foreach ( $groups as $g ) {
			if ( empty( $by_group[ $g['id'] ] ) ) {
				continue;
			}
			$key  = '' !== $g['provider'] ? $g['provider'] : $g['id'];
			$name = '' !== $g['provider'] ? $g['provider'] : $g['name'];
			if ( ! isset( $out[ $key ] ) ) {
				$out[ $key ] = array(
					'group'  => $g['id'],
					'groups' => array(),
					'name'   => $name,
					'count'  => 0,
				);
			}
			$out[ $key ]['groups'][] = $g['id'];
			$out[ $key ]['count']   += count( $by_group[ $g['id'] ] );
		}
		return array_values( $out );
	}

	public static function mark_seen(): void {
		update_option( self::KNOWN, array_column( self::abilities(), 'name' ), false );
	}

	/**
	 * Switch one ability, one group, or everything.
	 *
	 * @param array<string, mixed> $req name | group | all, and enabled.
	 */
	public static function toggle( array $req ): void {
		$enabled   = ! empty( $req['enabled'] );
		$abilities = self::abilities();
		$targets   = array();
		if ( ! empty( $req['all'] ) ) {
			$targets = array_column( $abilities, 'name' );
		} elseif ( ! empty( $req['group'] ) ) {
			foreach ( $abilities as $a ) {
				if ( $a['group'] === $req['group'] ) {
					$targets[] = $a['name'];
				}
			}
		} elseif ( ! empty( $req['name'] ) ) {
			$targets = in_array( $req['name'], array_column( $abilities, 'name' ), true ) ? array( (string) $req['name'] ) : array();
		}

		$disabled = Settings::disabled_abilities();
		$disabled = $enabled ? array_diff( $disabled, $targets ) : array_unique( array_merge( $disabled, $targets ) );
		update_option( 'tetherpress_disabled_abilities', array_values( $disabled ) );
	}
}
