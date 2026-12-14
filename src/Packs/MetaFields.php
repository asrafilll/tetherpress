<?php
/**
 * Reads and writes groups of post meta fields (SEO plugins store their per-post data this way).
 *
 * A field spec maps one input field to the meta keys it touches:
 *
 *     'title' => array(
 *         'keys'  => array( '_my_title' ),
 *         'read'  => fn( array $stored ) => (string) ( $stored['_my_title'] ?? '' ),
 *         'write' => fn( $value, array $pending, int $post_id ) => array( '_my_title' => $value ), // null deletes
 *     )
 *
 * `write` receives the values pending so far, so several fields can share one meta key
 * (an array) and may return a WP_Error. The diff and the dry run come from the same
 * code path as the real write.
 *
 * @package TetherPress
 */

declare(strict_types=1);

namespace TetherPress\Packs;

use TetherPress\ChangeSet;
use TetherPress\Journal;
use WP_Error;

/**
 * Generic meta field get / update with journal, dry run, diff and read-back.
 */
final class MetaFields {

	/**
	 * Raw stored values (unserialized), null when the key has no row.
	 *
	 * @param int      $post_id Post id.
	 * @param string[] $keys    Meta keys.
	 * @return array<string, mixed>
	 */
	public static function stored( int $post_id, array $keys ): array {
		wp_cache_delete( $post_id, 'post_meta' );
		$out = array();
		foreach ( array_unique( $keys ) as $key ) {
			$out[ $key ] = metadata_exists( 'post', $post_id, $key ) ? get_post_meta( $post_id, $key, true ) : null;
		}
		return $out;
	}

	/**
	 * @param array<string, array<string, mixed>> $specs Field specs.
	 * @return string[]
	 */
	private static function keys( array $specs ): array {
		$keys = array();
		foreach ( $specs as $spec ) {
			$keys = array_merge( $keys, (array) $spec['keys'] );
		}
		return array_values( array_unique( $keys ) );
	}

	/**
	 * Current output values of every field.
	 *
	 * @param int                                 $post_id Post id.
	 * @param array<string, array<string, mixed>> $specs   Field specs.
	 * @return array<string, mixed>
	 */
	public static function read( int $post_id, array $specs ): array {
		$stored = self::stored( $post_id, self::keys( $specs ) );
		$out    = array();
		foreach ( $specs as $field => $spec ) {
			$out[ $field ] = ( $spec['read'] )( $stored );
		}
		return $out;
	}

	/**
	 * Validates, previews or writes the fields present in $input.
	 *
	 * @param string                              $ability      Ability name for the journal.
	 * @param int                                 $post_id      Post id (already checked for edit_post).
	 * @param array<string, array<string, mixed>> $specs        Field specs.
	 * @param array<string, mixed>                $input        Ability input.
	 * @param callable|null                       $can_advanced Returns whether the user may change fields marked 'advanced'.
	 * @return array<string, mixed>|WP_Error
	 */
	public static function update( string $ability, int $post_id, array $specs, array $input, ?callable $can_advanced = null ) {
		$dry_run = ! empty( $input['dry_run'] );
		$keys    = self::keys( $specs );
		$stored  = self::stored( $post_id, $keys );
		$pending = $stored;
		$asked   = array();

		foreach ( $specs as $field => $spec ) {
			if ( ! array_key_exists( $field, $input ) ) {
				continue;
			}
			if ( ! empty( $spec['advanced'] ) && null !== $can_advanced && ! $can_advanced() ) {
				/* translators: %s: field name. */
				return Support::forbidden( sprintf( __( 'Your role may not change %s on this site (the SEO plugin keeps advanced settings for editors and administrators).', 'tetherpress' ), $field ) );
			}
			$write = ( $spec['write'] )( $input[ $field ], $pending, $post_id );
			if ( is_wp_error( $write ) ) {
				return $write;
			}
			$pending         = array_merge( $pending, (array) $write );
			$asked[ $field ] = true;
		}

		if ( ! $asked ) {
			return Support::error( 'tetherpress_nothing_to_change', __( 'Pass at least one field to change.', 'tetherpress' ) );
		}

		$diff   = array();
		$expect = array();
		foreach ( $specs as $field => $spec ) {
			$before           = ( $spec['read'] )( $stored );
			$after            = ( $spec['read'] )( $pending );
			$expect[ $field ] = $after;
			if ( $before !== $after ) {
				$diff[ $field ] = array(
					'before' => Support::clip( $before ),
					'after'  => Support::clip( $after ),
				);
			}
		}
		$changes = array();
		foreach ( $keys as $key ) {
			if ( serialize( $pending[ $key ] ) !== serialize( $stored[ $key ] ) ) { // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- Exact comparison.
				$changes[ $key ] = $pending[ $key ];
			}
		}

		if ( ! $diff || ! $changes ) {
			return array(
				'dry_run' => $dry_run,
				'id'      => $post_id,
				'changed' => array(),
				'message' => 'Nothing to change: the values you passed match what is saved.',
			);
		}
		if ( $dry_run ) {
			return array(
				'dry_run' => true,
				'id'      => $post_id,
				'changed' => $diff,
			);
		}

		return Journal::write(
			$ability,
			static function ( ChangeSet $cs ) use ( $post_id, $changes, $diff, $specs, $expect ) {
				foreach ( $changes as $key => $value ) {
					$cs->meta_before( 'post', $post_id, $key );
					if ( null === $value ) {
						delete_post_meta( $post_id, $key );
					} else {
						update_post_meta( $post_id, $key, wp_slash( $value ) );
					}
				}
				$saved    = self::read( $post_id, $specs );
				$adjusted = array();
				foreach ( array_keys( $diff ) as $field ) {
					if ( $saved[ $field ] !== $expect[ $field ] ) {
						$adjusted[] = array(
							'field' => $field,
							'asked' => Support::clip( $expect[ $field ] ),
							'saved' => Support::clip( $saved[ $field ] ),
							'why'   => 'The SEO plugin changed the value when saving.',
						);
					}
				}
				$out = array(
					'dry_run' => false,
					'id'      => $post_id,
					'changed' => $diff,
					'saved'   => $saved,
				);
				if ( $adjusted ) {
					$out['adjusted'] = $adjusted;
				}
				return $out;
			}
		);
	}

	/* ------------------------------------------------------- spec builders */

	/**
	 * A plain text field stored in one key ('' deletes it).
	 *
	 * @return array<string, mixed>
	 */
	public static function text( string $key ): array {
		return array(
			'keys'  => array( $key ),
			'read'  => static fn( array $s ): string => is_scalar( $s[ $key ] ?? null ) ? (string) $s[ $key ] : '',
			'write' => static function ( $value ) use ( $key ): array {
				$value = Support::text( $value );
				return array( $key => '' === $value ? null : $value );
			},
		);
	}

	/**
	 * A URL field stored in one key ('' deletes it).
	 *
	 * @return array<string, mixed>
	 */
	public static function url( string $key, string $label ): array {
		return array(
			'keys'  => array( $key ),
			'read'  => static fn( array $s ): string => is_scalar( $s[ $key ] ?? null ) ? (string) $s[ $key ] : '',
			'write' => static function ( $value ) use ( $key, $label ) {
				$url = Support::url( $value, $label );
				if ( is_wp_error( $url ) ) {
					return $url;
				}
				return array( $key => '' === $url ? null : $url );
			},
		);
	}

	/**
	 * An image stored as an attachment id key plus a URL key (0 deletes both).
	 *
	 * @return array<string, mixed>
	 */
	public static function image( string $id_key, string $url_key, string $label ): array {
		return array(
			'keys'  => array( $id_key, $url_key ),
			'read'  => static fn( array $s ): int => (int) ( is_scalar( $s[ $id_key ] ?? null ) ? $s[ $id_key ] : 0 ),
			'write' => static function ( $value ) use ( $id_key, $url_key, $label ) {
				$id = Support::image_id( $value, $label );
				if ( is_wp_error( $id ) ) {
					return $id;
				}
				if ( 0 === $id ) {
					return array(
						$id_key  => null,
						$url_key => null,
					);
				}
				return array(
					$id_key  => (string) $id,
					$url_key => (string) wp_get_attachment_url( $id ),
				);
			},
		);
	}

	/**
	 * A primary category stored as a term id (0 deletes it).
	 *
	 * @return array<string, mixed>
	 */
	public static function primary_category( string $key ): array {
		return array(
			'keys'  => array( $key ),
			'read'  => static fn( array $s ): int => (int) ( is_scalar( $s[ $key ] ?? null ) ? $s[ $key ] : 0 ),
			'write' => static function ( $value, array $pending, int $post_id ) use ( $key ) {
				$term = Support::primary_category( $post_id, $value );
				if ( is_wp_error( $term ) ) {
					return $term;
				}
				return array( $key => 0 === $term ? null : (string) $term );
			},
		);
	}
}
