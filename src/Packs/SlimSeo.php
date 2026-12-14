<?php
/**
 * Slim SEO pack: per-post title, description, noindex and canonical.
 *
 * Slim SEO keeps these in one post meta array, `slim_seo` (registered with
 * register_meta), and drops empty entries; the meta row goes away when nothing is set.
 *
 * @package TetherPress
 */

declare(strict_types=1);

namespace TetherPress\Packs;

use WP_Error;

/**
 * Slim SEO.
 */
final class SlimSeo extends BasePack {

	private const KEY = 'slim_seo';

	public function id(): string {
		return 'slimseo';
	}

	public function label(): string {
		return 'Slim SEO';
	}

	public function description(): string {
		return __( 'Read and change Slim SEO titles, descriptions, noindex and canonical URLs.', 'tetherpress' );
	}

	public function detect(): bool {
		return defined( 'SLIM_SEO_VER' );
	}

	protected function definitions(): array {
		return array(
			'get-seo'    => array(
				'label'       => __( 'Get Slim SEO fields', 'tetherpress' ),
				'description' => __( 'Slim SEO fields of one post: title, description, noindex and canonical URL. Empty means Slim SEO generates it.', 'tetherpress' ),
				'input'       => Support::schema( array( 'id' => Support::id_property() ), array( 'id' ) ),
				'execute'     => array( $this, 'get' ),
				'permission'  => array( Support::class, 'can_edit_post' ),
				'annotations' => array(
					'readonly'   => true,
					'idempotent' => true,
				),
			),
			'update-seo' => array(
				'label'       => __( 'Update Slim SEO fields', 'tetherpress' ),
				'description' => __( 'Change Slim SEO fields of one post. Only fields you pass change; empty text clears a field. Returns a diff and a change_id for tetherpress/undo.', 'tetherpress' ),
				'input'       => Support::schema(
					array(
						'id'          => Support::id_property(),
						'title'       => array( 'type' => 'string' ),
						'description' => array( 'type' => 'string' ),
						'noindex'     => array(
							'type'        => 'boolean',
							'description' => 'true hides the page from search engines.',
						),
						'canonical'   => array(
							'type'        => 'string',
							'description' => 'Canonical URL, empty for the default.',
						),
						'dry_run'     => Support::dry_run_property(),
					),
					array( 'id' )
				),
				'execute'     => array( $this, 'update' ),
				'permission'  => array( Support::class, 'can_edit_post' ),
				'annotations' => array( 'idempotent' => true ),
			),
		);
	}

	/**
	 * The stored array, or an empty one.
	 *
	 * @param array<string, mixed> $stored Stored meta values.
	 * @return array<string, mixed>
	 */
	private static function data( array $stored ): array {
		return is_array( $stored[ self::KEY ] ?? null ) ? $stored[ self::KEY ] : array();
	}

	/**
	 * One entry of the array as a field. Empty values are removed, like Slim SEO does on save.
	 *
	 * @param string   $entry    Array key.
	 * @param callable $convert  Input value => stored value or WP_Error.
	 * @param callable $out      Stored value => output.
	 * @return array<string, mixed>
	 */
	private static function entry( string $entry, callable $convert, callable $out ): array {
		return array(
			'keys'  => array( self::KEY ),
			'read'  => static fn( array $s ) => $out( self::data( $s )[ $entry ] ?? null ),
			'write' => static function ( $value, array $pending ) use ( $entry, $convert ) {
				$stored = $convert( $value );
				if ( is_wp_error( $stored ) ) {
					return $stored;
				}
				$data = self::data( $pending );
				if ( empty( $stored ) ) {
					unset( $data[ $entry ] );
				} else {
					$data[ $entry ] = $stored;
				}
				return array( self::KEY => $data ? $data : null );
			},
		);
	}

	/**
	 * Field specs.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	public static function specs(): array {
		$string = static fn( $v ): string => is_scalar( $v ) ? (string) $v : '';
		return array(
			'title'       => self::entry( 'title', array( Support::class, 'text' ), $string ),
			'description' => self::entry( 'description', array( Support::class, 'text' ), $string ),
			'noindex'     => self::entry( 'noindex', static fn( $v ): int => $v ? 1 : 0, static fn( $v ): bool => ! empty( $v ) ),
			'canonical'   => self::entry( 'canonical', static fn( $v ) => Support::url( $v, 'canonical' ), $string ),
		);
	}

	/**
	 * @param array<string, mixed> $input Input.
	 * @return array<string, mixed>|WP_Error
	 */
	public function get( array $input ) {
		$post = Support::post( (int) $input['id'] );
		if ( is_wp_error( $post ) ) {
			return $post;
		}
		return array(
			'id'    => $post->ID,
			'title' => $post->post_title,
			'seo'   => MetaFields::read( $post->ID, self::specs() ),
		);
	}

	/**
	 * @param array<string, mixed> $input Input.
	 * @return array<string, mixed>|WP_Error
	 */
	public function update( array $input ) {
		$post = Support::post( (int) $input['id'] );
		if ( is_wp_error( $post ) ) {
			return $post;
		}
		return MetaFields::update( $this->name( 'update-seo' ), $post->ID, self::specs(), $input );
	}
}
