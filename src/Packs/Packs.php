<?php
/**
 * Loads packs: built-in ones plus any added with the `tetherpress_packs` filter.
 *
 * A pack's abilities are registered only when its plugin is detected and an
 * administrator has not turned the pack off (Settings::packs_disabled()). Each
 * active pack gets its own ability category, `tetherpress-pack-<id>`, so the
 * admin screen and MCP discovery can group abilities by plugin.
 *
 * @package TetherPress
 */

declare(strict_types=1);

namespace TetherPress\Packs;

use TetherPress\Settings;

/**
 * Pack registry and loader.
 */
final class Packs {

	public const CATEGORY_PREFIX = 'tetherpress-pack-';

	public const STATUS_ACTIVE        = 'active';
	public const STATUS_NOT_INSTALLED = 'not_installed';
	public const STATUS_OFF           = 'off';

	/** @var array<string, Pack>|null Packs by id, built on first use. */
	private static ?array $packs = null;

	/** @var array<string, string> Problems found while loading packs, by pack id or class. For developers. */
	private static array $errors = array();

	/** Hooks the loader. Journal types are registered right away so undo works even after a plugin is switched off. */
	public static function register(): void {
		add_action( 'wp_abilities_api_categories_init', array( self::class, 'categories' ) );
		add_action( 'wp_abilities_api_init', array( self::class, 'abilities' ) );
		Types::register();
	}

	/**
	 * The built-in packs, by id.
	 *
	 * @return array<string, Pack>
	 */
	public static function builtin(): array {
		$out = array();
		foreach ( array( new Yoast(), new RankMath(), new SlimSeo(), new Polylang(), new WooCommerce(), new Acf(), new Kadence() ) as $pack ) {
			$out[ $pack->id() ] = $pack;
		}
		return $out;
	}

	/**
	 * Every known pack, by id: built-in plus third-party.
	 *
	 * @return array<string, Pack>
	 */
	public static function packs(): array {
		if ( null !== self::$packs ) {
			return self::$packs;
		}

		/**
		 * Filters the list of packs. Add your own with `$packs['my-pack'] = new My_Pack();`.
		 * Each value must implement TetherPress\Packs\Pack and its key should be its id.
		 *
		 * @param array<string, Pack> $packs Packs by id.
		 */
		$list = apply_filters( 'tetherpress_packs', self::builtin() );

		$packs = array();
		foreach ( is_array( $list ) ? $list : array() as $key => $pack ) {
			if ( ! $pack instanceof Pack ) {
				self::$errors[ (string) $key ] = 'Not a TetherPress\Packs\Pack.';
				continue;
			}
			try {
				$id = $pack->id();
			} catch ( \Throwable $e ) {
				self::$errors[ (string) $key ] = $e->getMessage();
				continue;
			}
			if ( ! preg_match( '/^[a-z0-9][a-z0-9-]{0,39}$/', $id ) ) {
				self::$errors[ (string) $key ] = sprintf( 'Invalid pack id "%s".', $id );
				continue;
			}
			if ( isset( $packs[ $id ] ) ) {
				self::$errors[ $id ] = 'Duplicate pack id; the first one is used.';
				continue;
			}
			$packs[ $id ] = $pack;
		}//end foreach
		self::$packs = $packs;
		return $packs;
	}

	/** Whether the pack's plugin is active. A pack that throws counts as not installed. */
	public static function detected( Pack $pack ): bool {
		try {
			return $pack->detect();
		} catch ( \Throwable $e ) {
			self::$errors[ $pack->id() ] = $e->getMessage();
			return false;
		}
	}

	/** Whether an administrator left the pack on. */
	public static function enabled( string $id ): bool {
		return ! in_array( $id, Settings::packs_disabled(), true );
	}

	/** active, not_installed or off. Not installed wins: there is nothing to turn on. */
	public static function status( Pack $pack ): string {
		if ( ! self::detected( $pack ) ) {
			return self::STATUS_NOT_INSTALLED;
		}
		return self::enabled( $pack->id() ) ? self::STATUS_ACTIVE : self::STATUS_OFF;
	}

	/**
	 * Packs that load in this request, by id.
	 *
	 * @return array<string, Pack>
	 */
	public static function active(): array {
		return array_filter( self::packs(), static fn( Pack $pack ): bool => self::STATUS_ACTIVE === self::status( $pack ) );
	}

	/**
	 * Every pack with its status, for the admin screen and site-info.
	 *
	 * @return array<string, array{id: string, label: string, description: string, status: string, detected: bool, enabled: bool, category: string, abilities: string[]}>
	 */
	public static function all(): array {
		$out = array();
		foreach ( self::packs() as $id => $pack ) {
			$status = self::status( $pack );
			try {
				$abilities = array_values( array_map( 'strval', $pack->abilities() ) );
			} catch ( \Throwable $e ) {
				self::$errors[ $id ] = $e->getMessage();
				$abilities           = array();
			}
			$out[ $id ] = array(
				'id'          => $id,
				'label'       => $pack->label(),
				'description' => $pack->description(),
				'status'      => $status,
				'detected'    => self::STATUS_NOT_INSTALLED !== $status,
				'enabled'     => self::enabled( $id ),
				'category'    => self::category( $id ),
				'abilities'   => $abilities,
			);
		}
		return $out;
	}

	/** Ability category of a pack. */
	public static function category( string $id ): string {
		return self::CATEGORY_PREFIX . $id;
	}

	/** Registers one category per active pack. Runs on `wp_abilities_api_categories_init`. */
	public static function categories(): void {
		foreach ( self::active() as $id => $pack ) {
			wp_register_ability_category(
				self::category( $id ),
				array(
					/* translators: %s: plugin name, like Yoast SEO. */
					'label'       => sprintf( __( '%s (TetherPress pack)', 'tetherpress' ), $pack->label() ),
					'description' => $pack->description(),
				)
			);
		}
	}

	/** Registers the abilities of every active pack. Runs on `wp_abilities_api_init`. A failing pack is skipped. */
	public static function abilities(): void {
		foreach ( self::active() as $id => $pack ) {
			try {
				$pack->register();
			} catch ( \Throwable $e ) {
				self::$errors[ $id ] = $e->getMessage();
			}
		}
	}

	/**
	 * Registers one pack ability, public to MCP and the REST API, in the pack's category.
	 * Third-party packs call this from their register() method.
	 *
	 * @param Pack                 $pack The pack that owns the ability.
	 * @param string               $name Ability name, like my-plugin/do-thing.
	 * @param array<string, mixed> $args label, description, input_schema, execute_callback,
	 *                                   permission_callback (no side effects), optional
	 *                                   output_schema and annotations (readonly, destructive, idempotent).
	 */
	public static function ability( Pack $pack, string $name, array $args ): void {
		$annotations = (array) ( $args['annotations'] ?? array() );
		unset( $args['annotations'] );

		$meta             = (array) ( $args['meta'] ?? array() );
		$args['meta']     = array_merge(
			$meta,
			array(
				'annotations'  => $annotations + array(
					'readonly'    => false,
					'destructive' => false,
					'idempotent'  => false,
				),
				'show_in_rest' => true,
				'mcp'          => array(
					'public' => true,
					'type'   => 'tool',
				),
				'tetherpress'  => array( 'pack' => $pack->id() ),
			)
		);
		$args['category'] = self::category( $pack->id() );

		wp_register_ability( $name, $args );
	}

	/**
	 * Problems found while loading packs (bad ids, exceptions), for developers.
	 *
	 * @return array<string, string>
	 */
	public static function errors(): array {
		return self::$errors;
	}

	/**
	 * Forgets the cached pack list, so the filter runs again.
	 *
	 * @internal For tests.
	 */
	public static function reset(): void {
		self::$packs  = null;
		self::$errors = array();
	}
}
