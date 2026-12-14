<?php
/**
 * Polylang pack: languages, post languages and translation links.
 *
 * Uses only Polylang's public API functions (pll_*). Undo works through two
 * journal types: the language of a post and the translation group of a post.
 *
 * @package TetherPress
 */

declare(strict_types=1);

namespace TetherPress\Packs;

use TetherPress\ChangeSet;
use TetherPress\Journal;
use WP_Error;
use WP_Post;

/**
 * Polylang.
 */
final class Polylang extends BasePack {

	public const TYPE_LANGUAGE = 'tetherpress-pll-language';
	public const TYPE_GROUP    = 'tetherpress-pll-group';

	/** Public API functions this pack needs. */
	private const API = array( 'pll_languages_list', 'pll_default_language', 'pll_get_post_language', 'pll_set_post_language', 'pll_get_post_translations', 'pll_save_post_translations', 'pll_is_translated_post_type' );

	public function id(): string {
		return 'polylang';
	}

	public function label(): string {
		return 'Polylang';
	}

	public function description(): string {
		return __( 'See the site\'s languages, set the language of a post, link translations and start a translation as a draft.', 'tetherpress' );
	}

	public function detect(): bool {
		return defined( 'POLYLANG_VERSION' ) && self::available();
	}

	/** Whether every API function this pack uses exists. */
	public static function available(): bool {
		foreach ( self::API as $function ) {
			if ( ! function_exists( $function ) ) {
				return false;
			}
		}
		return true;
	}

	protected function definitions(): array {
		$language = array(
			'type'        => 'string',
			'description' => 'Language code (slug) from tetherpress/polylang-list-languages, like en or fr.',
		);
		return array(
			'list-languages'     => array(
				'label'       => __( 'List languages', 'tetherpress' ),
				'description' => __( 'Languages set up in Polylang, the default language, and which content types are translated.', 'tetherpress' ),
				'input'       => Support::schema( array() ),
				'execute'     => array( $this, 'list_languages' ),
				'permission'  => static fn(): bool => current_user_can( 'edit_posts' ),
				'annotations' => array(
					'readonly'   => true,
					'idempotent' => true,
				),
			),
			'get-translations'   => array(
				'label'       => __( 'Get translations', 'tetherpress' ),
				'description' => __( 'The language of a post, its translations (one post per language) and the languages it is still missing.', 'tetherpress' ),
				'input'       => Support::schema( array( 'id' => Support::id_property() ), array( 'id' ) ),
				'execute'     => array( $this, 'get_translations' ),
				'permission'  => array( Support::class, 'can_edit_post' ),
				'annotations' => array(
					'readonly'   => true,
					'idempotent' => true,
				),
			),
			'set-language'       => array(
				'label'       => __( 'Set post language', 'tetherpress' ),
				'description' => __( 'Set the language of a post. Returns a change_id for tetherpress/undo.', 'tetherpress' ),
				'input'       => Support::schema(
					array(
						'id'       => Support::id_property(),
						'language' => $language,
						'dry_run'  => Support::dry_run_property(),
					),
					array( 'id', 'language' )
				),
				'execute'     => array( $this, 'set_language' ),
				'permission'  => array( Support::class, 'can_edit_post' ),
				'annotations' => array( 'idempotent' => true ),
			),
			'link-translations'  => array(
				'label'       => __( 'Link translations', 'tetherpress' ),
				'description' => __( 'Make posts translations of each other. Pass the whole group as {"en": 12, "fr": 34}; each post must already have that language. Posts that were in these groups but are not listed get unlinked. Returns a change_id for tetherpress/undo.', 'tetherpress' ),
				'input'       => Support::schema(
					array(
						'translations' => array(
							'type'                 => 'object',
							'additionalProperties' => array(
								'type'    => 'integer',
								'minimum' => 1,
							),
							'description'          => 'Language code => post id, at least two.',
						),
						'dry_run'      => Support::dry_run_property(),
					),
					array( 'translations' )
				),
				'execute'     => array( $this, 'link_translations' ),
				'permission'  => static function ( $input = array() ): bool {
					$ids = is_array( $input ) && is_array( $input['translations'] ?? null ) ? $input['translations'] : array();
					if ( ! $ids ) {
						return false;
					}
					foreach ( $ids as $id ) {
						if ( ! current_user_can( 'edit_post', (int) $id ) ) {
							return false;
						}
					}
					return true;
				},
				'annotations' => array( 'idempotent' => true ),
			),
			'create-translation' => array(
				'label'       => __( 'Create translation draft', 'tetherpress' ),
				'description' => __( 'Copy a post into a new draft in another language and link it as its translation. The copy keeps the original text: translate it next with tetherpress/update-post. Returns the new id and a change_id for tetherpress/undo.', 'tetherpress' ),
				'input'       => Support::schema(
					array(
						'id'       => Support::id_property( 'Post to translate.' ),
						'language' => $language,
						'status'   => array(
							'type'    => 'string',
							'enum'    => array( 'draft', 'pending' ),
							'default' => 'draft',
						),
						'dry_run'  => Support::dry_run_property(),
					),
					array( 'id', 'language' )
				),
				'execute'     => array( $this, 'create_translation' ),
				'permission'  => static function ( $input = array() ): bool {
					$id   = is_array( $input ) ? (int) ( $input['id'] ?? 0 ) : 0;
					$type = $id ? get_post_type_object( (string) get_post_type( $id ) ) : null;
					return $type && current_user_can( 'edit_post', $id ) && current_user_can( $type->cap->create_posts );
				},
				'annotations' => array(),
			),
		);
	}

	/* ------------------------------------------------------------ reading */

	/**
	 * Languages: slug => name.
	 *
	 * @return array<string, string>
	 */
	private static function languages(): array {
		$slugs = (array) pll_languages_list( array( 'fields' => 'slug' ) );
		$names = (array) pll_languages_list( array( 'fields' => 'name' ) );
		$out   = array();
		foreach ( array_values( $slugs ) as $i => $slug ) {
			$out[ (string) $slug ] = (string) ( array_values( $names )[ $i ] ?? $slug );
		}
		return $out;
	}

	/** Language slug of a post, '' when it has none. */
	public static function post_language( int $id ): string {
		$lang = pll_get_post_language( $id, 'slug' );
		return is_string( $lang ) ? $lang : '';
	}

	/**
	 * Translation group of a post: language => post id, sorted by language. Empty when the post has no language.
	 *
	 * @return array<string, int>
	 */
	public static function group( int $id ): array {
		$group = array_map( 'intval', (array) pll_get_post_translations( $id ) );
		$group = array_filter( $group, static fn( int $member ): bool => $member > 0 );
		ksort( $group );
		return $group;
	}

	/** @return array<string, mixed>|WP_Error */
	public function list_languages() {
		if ( ! self::available() ) {
			return Support::unavailable( $this->label() );
		}
		$slugs   = (array) pll_languages_list( array( 'fields' => 'slug' ) );
		$names   = (array) pll_languages_list( array( 'fields' => 'name' ) );
		$locales = (array) pll_languages_list( array( 'fields' => 'locale' ) );
		$default = (string) pll_default_language( 'slug' );
		$out     = array();
		foreach ( array_values( $slugs ) as $i => $slug ) {
			$out[] = array(
				'slug'    => (string) $slug,
				'name'    => (string) ( array_values( $names )[ $i ] ?? '' ),
				'locale'  => (string) ( array_values( $locales )[ $i ] ?? '' ),
				'default' => $default === $slug,
			);
		}
		$types = array();
		foreach ( \TetherPress\Abilities\Posts::post_types() as $name => $type ) {
			if ( pll_is_translated_post_type( $name ) ) {
				$types[] = $name;
			}
		}
		return array(
			'languages'             => $out,
			'default'               => $default,
			'translated_post_types' => $types,
		);
	}

	/**
	 * @param array<string, mixed> $input Input.
	 * @return array<string, mixed>|WP_Error
	 */
	public function get_translations( array $input ) {
		if ( ! self::available() ) {
			return Support::unavailable( $this->label() );
		}
		$post = Support::post( (int) $input['id'] );
		if ( is_wp_error( $post ) ) {
			return $post;
		}
		return self::describe( $post );
	}

	/** @return array<string, mixed> */
	private static function describe( WP_Post $post ): array {
		$group = self::group( $post->ID );
		$items = array();
		foreach ( $group as $lang => $id ) {
			$member         = get_post( $id );
			$items[ $lang ] = array(
				'id'     => $id,
				'title'  => $member ? $member->post_title : '',
				'status' => $member ? $member->post_status : '',
			);
		}
		$languages = self::languages();
		return array(
			'id'           => $post->ID,
			'language'     => self::post_language( $post->ID ),
			'translations' => (object) $items,
			'missing'      => array_values( array_diff( array_keys( $languages ), array_keys( $group ) ) ),
			'translated'   => (bool) pll_is_translated_post_type( $post->post_type ),
		);
	}

	/* ------------------------------------------------------------ writing */

	/** @return true|WP_Error */
	private static function check_language( string $slug ) {
		if ( isset( self::languages()[ $slug ] ) ) {
			return true;
		}
		/* translators: 1: language code. 2: list of codes. */
		return Support::error( 'tetherpress_bad_language', sprintf( __( 'Unknown language "%1$s". Languages on this site: %2$s.', 'tetherpress' ), $slug, implode( ', ', array_keys( self::languages() ) ) ) );
	}

	/** @return true|WP_Error */
	private static function check_translated( WP_Post $post ) {
		if ( pll_is_translated_post_type( $post->post_type ) ) {
			return true;
		}
		/* translators: %s: content type. */
		return Support::error( 'tetherpress_not_translated', sprintf( __( 'Polylang does not translate the content type "%s" on this site.', 'tetherpress' ), $post->post_type ) );
	}

	/**
	 * Records the group of every post in $ids (and of their current group members) before a change.
	 *
	 * @param ChangeSet $cs  Change set.
	 * @param int[]     $ids Post ids.
	 */
	private static function record_groups( ChangeSet $cs, array $ids ): void {
		$all = array();
		foreach ( $ids as $id ) {
			$all[] = $id;
			$all   = array_merge( $all, array_values( self::group( $id ) ) );
		}
		foreach ( array_unique( $all ) as $id ) {
			$cs->capture( self::TYPE_GROUP, (string) $id );
		}
	}

	/**
	 * @param array<string, mixed> $input Input.
	 * @return array<string, mixed>|WP_Error
	 */
	public function set_language( array $input ) {
		if ( ! self::available() ) {
			return Support::unavailable( $this->label() );
		}
		$post = Support::post( (int) $input['id'] );
		if ( is_wp_error( $post ) ) {
			return $post;
		}
		$lang  = (string) $input['language'];
		$check = self::check_language( $lang );
		if ( true === $check ) {
			$check = self::check_translated( $post );
		}
		if ( is_wp_error( $check ) ) {
			return $check;
		}
		$old = self::post_language( $post->ID );
		if ( $old === $lang ) {
			return array(
				'dry_run' => ! empty( $input['dry_run'] ),
				'id'      => $post->ID,
				'changed' => array(),
				'message' => 'Nothing to change: the post already has that language.',
			);
		}
		$group = self::group( $post->ID );
		if ( isset( $group[ $lang ] ) && $group[ $lang ] !== $post->ID ) {
			/* translators: 1: post id. 2: language code. */
			return Support::error( 'tetherpress_language_taken', sprintf( __( 'Post %1$d is already the "%2$s" translation in this group. Link the translations differently first (tetherpress/polylang-link-translations).', 'tetherpress' ), $group[ $lang ], $lang ), 409 );
		}
		$diff = array(
			'language' => array(
				'before' => $old,
				'after'  => $lang,
			),
		);
		if ( ! empty( $input['dry_run'] ) ) {
			return array(
				'dry_run' => true,
				'id'      => $post->ID,
				'changed' => $diff,
			);
		}

		$id = $post->ID;
		return Journal::write(
			$this->name( 'set-language' ),
			static function ( ChangeSet $cs ) use ( $id, $lang, $diff, $post ) {
				self::record_groups( $cs, array( $id ) );
				$cs->capture( self::TYPE_LANGUAGE, (string) $id );
				pll_set_post_language( $id, $lang );
				clean_object_term_cache( $id, $post->post_type );
				if ( self::post_language( $id ) !== $lang ) {
					return Support::error( 'tetherpress_write_failed', __( 'Polylang did not save the language.', 'tetherpress' ), 500 );
				}
				return array(
					'dry_run' => false,
					'changed' => $diff,
				) + self::describe( $post );
			}
		);
	}

	/**
	 * @param array<string, mixed> $input Input.
	 * @return array<string, mixed>|WP_Error
	 */
	public function link_translations( array $input ) {
		if ( ! self::available() ) {
			return Support::unavailable( $this->label() );
		}
		$map = array();
		foreach ( (array) $input['translations'] as $lang => $id ) {
			$map[ (string) $lang ] = (int) $id;
		}
		if ( count( $map ) < 2 ) {
			return Support::error( 'tetherpress_bad_value', __( 'Pass at least two posts, one per language.', 'tetherpress' ) );
		}
		if ( count( array_unique( $map ) ) !== count( $map ) ) {
			return Support::error( 'tetherpress_bad_value', __( 'Each post can appear only once.', 'tetherpress' ) );
		}
		$type = null;
		foreach ( $map as $lang => $id ) {
			$check = self::check_language( $lang );
			if ( is_wp_error( $check ) ) {
				return $check;
			}
			$post = Support::post( $id );
			if ( is_wp_error( $post ) ) {
				return $post;
			}
			$check = self::check_translated( $post );
			if ( is_wp_error( $check ) ) {
				return $check;
			}
			$has = self::post_language( $id );
			if ( $has !== $lang ) {
				/* translators: 1: post id. 2: its language. 3: requested language. */
				return Support::error( 'tetherpress_language_mismatch', sprintf( __( 'Post %1$d has the language "%2$s", not "%3$s". Set its language first with tetherpress/polylang-set-language.', 'tetherpress' ), $id, '' === $has ? 'none' : $has, $lang ), 409 );
			}
			if ( null !== $type && $type !== $post->post_type ) {
				return Support::error( 'tetherpress_bad_value', __( 'Translations must all be the same content type.', 'tetherpress' ) );
			}
			$type = $post->post_type;
		}//end foreach
		ksort( $map );

		// Predicted result for every post involved: listed posts get the new group, others end up alone.
		$involved = array();
		foreach ( $map as $id ) {
			$involved[ $id ] = self::group( $id );
			foreach ( $involved[ $id ] as $member ) {
				$involved[ $member ] = $involved[ $member ] ?? self::group( $member );
			}
		}
		$diff     = array();
		$unlinked = array();
		foreach ( $involved as $id => $before ) {
			if ( in_array( $id, $map, true ) ) {
				$after = $map;
			} else {
				$lang       = self::post_language( $id );
				$after      = '' === $lang ? array() : array( $lang => $id );
				$unlinked[] = $id;
			}
			if ( $before !== $after ) {
				$diff[ (string) $id ] = array(
					'before' => (object) $before,
					'after'  => (object) $after,
				);
			}
		}
		if ( ! $diff ) {
			return array(
				'dry_run' => ! empty( $input['dry_run'] ),
				'changed' => array(),
				'message' => 'Nothing to change: these posts are already linked exactly like that.',
			);
		}
		if ( ! empty( $input['dry_run'] ) ) {
			return array(
				'dry_run'  => true,
				'changed'  => $diff,
				'unlinked' => $unlinked,
			);
		}

		return Journal::write(
			$this->name( 'link-translations' ),
			static function ( ChangeSet $cs ) use ( $map, $diff, $unlinked, $involved ) {
				self::record_groups( $cs, array_keys( $involved ) );
				pll_save_post_translations( $map );
				foreach ( array_keys( $involved ) as $id ) {
					clean_object_term_cache( $id, (string) get_post_type( $id ) );
				}
				$saved = self::group( (int) reset( $map ) );
				if ( $saved !== $map ) {
					return Support::error( 'tetherpress_write_failed', __( 'Polylang did not link the translations as asked.', 'tetherpress' ), 500 );
				}
				return array(
					'dry_run'      => false,
					'changed'      => $diff,
					'unlinked'     => $unlinked,
					'translations' => (object) $saved,
				);
			}
		);
	}

	/**
	 * @param array<string, mixed> $input Input.
	 * @return array<string, mixed>|WP_Error
	 */
	public function create_translation( array $input ) {
		if ( ! self::available() ) {
			return Support::unavailable( $this->label() );
		}
		$source = Support::post( (int) $input['id'] );
		if ( is_wp_error( $source ) ) {
			return $source;
		}
		$lang  = (string) $input['language'];
		$check = self::check_language( $lang );
		if ( true === $check ) {
			$check = self::check_translated( $source );
		}
		if ( is_wp_error( $check ) ) {
			return $check;
		}
		$type = get_post_type_object( $source->post_type );
		if ( ! $type || ! current_user_can( $type->cap->create_posts ) ) {
			return Support::forbidden( __( 'You cannot create this content type. Tell the user that someone with more rights in WordPress, like an administrator, has to do this.', 'tetherpress' ) );
		}
		$from = self::post_language( $source->ID );
		if ( '' === $from ) {
			return Support::error( 'tetherpress_no_language', __( 'The post has no language yet. Set it first with tetherpress/polylang-set-language.', 'tetherpress' ), 409 );
		}
		$group = self::group( $source->ID );
		if ( isset( $group[ $lang ] ) ) {
			/* translators: 1: language code. 2: post id. */
			return Support::error( 'tetherpress_translation_exists', sprintf( __( 'This post already has a "%1$s" translation: post %2$d.', 'tetherpress' ), $lang, $group[ $lang ] ), 409 );
		}
		$status = (string) ( $input['status'] ?? 'draft' );
		$plan   = array(
			'post_type' => $source->post_type,
			'title'     => $source->post_title,
			'language'  => $lang,
			'status'    => $status,
			'copied'    => array( 'title', 'content', 'excerpt', 'featured image', 'categories and tags (their translations where they exist)' ),
		);
		if ( ! empty( $input['dry_run'] ) ) {
			return array(
				'dry_run'     => true,
				'will_create' => $plan,
			);
		}

		return Journal::write(
			$this->name( 'create-translation' ),
			static function ( ChangeSet $cs ) use ( $source, $lang, $status, $group ) {
				self::record_groups( $cs, array( $source->ID ) );

				$parent = 0;
				if ( $source->post_parent && function_exists( 'pll_get_post' ) ) {
					$parent = (int) pll_get_post( $source->post_parent, $lang );
				}
				$data = array(
					'post_type'      => $source->post_type,
					'post_title'     => $source->post_title,
					'post_content'   => $source->post_content,
					'post_excerpt'   => $source->post_excerpt,
					'post_status'    => $status,
					'post_parent'    => $parent,
					'menu_order'     => $source->menu_order,
					'comment_status' => $source->comment_status,
					'ping_status'    => $source->ping_status,
				);
				$id   = function_exists( 'pll_insert_post' ) ? pll_insert_post( wp_slash( $data ), $lang ) : wp_insert_post( wp_slash( $data ), true );
				if ( is_wp_error( $id ) ) {
					return $id;
				}
				$id = (int) $id;
				if ( ! $id ) {
					return Support::error( 'tetherpress_write_failed', __( 'WordPress did not create the post. Nothing was changed. Try once more; if it fails again, tell the user.', 'tetherpress' ), 500 );
				}
				$cs->post_created( $id );
				if ( self::post_language( $id ) !== $lang ) {
					pll_set_post_language( $id, $lang );
				}

				$thumb = (int) get_post_thumbnail_id( $source );
				if ( $thumb ) {
					set_post_thumbnail( $id, $thumb );
				}
				self::copy_terms( $source, $id, $lang );

				$translations          = $group ? $group : array( self::post_language( $source->ID ) => $source->ID );
				$translations[ $lang ] = $id;
				pll_save_post_translations( $translations );
				clean_object_term_cache( $id, $source->post_type );
				clean_object_term_cache( $source->ID, $source->post_type );

				$saved = get_post( $id );
				return array(
					'dry_run'      => false,
					'id'           => $id,
					'language'     => self::post_language( $id ),
					'status'       => $saved ? $saved->post_status : $status,
					'translations' => (object) self::group( $id ),
					'edit_url'     => get_edit_post_link( $id, 'raw' ),
					'next'         => 'The draft still has the original text. Translate the title, content and excerpt with tetherpress/update-post.',
				);
			}
		);
	}

	/** Copies terms to the new post: translated terms where Polylang has them, the same terms for untranslated taxonomies. */
	private static function copy_terms( WP_Post $source, int $target, string $lang ): void {
		foreach ( get_object_taxonomies( $source->post_type ) as $taxonomy ) {
			if ( in_array( $taxonomy, array( 'language', 'post_translations' ), true ) ) {
				continue;
			}
			$terms = wp_get_object_terms( $source->ID, $taxonomy, array( 'fields' => 'ids' ) );
			if ( is_wp_error( $terms ) || ! $terms ) {
				continue;
			}
			$ids        = array();
			$translated = function_exists( 'pll_is_translated_taxonomy' ) && pll_is_translated_taxonomy( $taxonomy );
			foreach ( $terms as $term_id ) {
				if ( ! $translated ) {
					$ids[] = (int) $term_id;
				} elseif ( function_exists( 'pll_get_term' ) ) {
					$tr = (int) pll_get_term( (int) $term_id, $lang );
					if ( $tr ) {
						$ids[] = $tr;
					}
				}
			}
			if ( $ids ) {
				wp_set_object_terms( $target, $ids, $taxonomy );
			}
		}//end foreach
	}

	/* ----------------------------------------------------- journal types */

	/** Registers the two journal types. Safe to call when Polylang is not active. */
	public static function register_types(): void {
		$can   = static function ( string $key ) {
			if ( ! self::available() ) {
				return Support::unavailable( 'Polylang' );
			}
			$id = (int) $key;
			if ( ! get_post( $id ) ) {
				/* translators: %d: post id. */
				return Support::error( 'tetherpress_missing_post', sprintf( __( 'Post %d no longer exists, so this change cannot be undone.', 'tetherpress' ), $id ) );
			}
			return current_user_can( 'edit_post', $id ) ? true : Support::forbidden();
		};
		$flush = static function ( string $key ): void {
			clean_object_term_cache( (int) $key, (string) get_post_type( (int) $key ) );
		};

		Journal::register_type(
			self::TYPE_LANGUAGE,
			array(
				'current' => static function ( string $key ): ?string {
					if ( ! get_post( (int) $key ) ) {
						return null;
					}
					if ( ! self::available() ) {
						throw new \RuntimeException( 'Polylang is not active.' );
					}
					return self::post_language( (int) $key );
				},
				'restore' => static function ( string $key, $before ) {
					$id = (int) $key;
					if ( '' === (string) $before ) {
						wp_delete_object_term_relationships( $id, 'language' );
					} else {
						pll_set_post_language( $id, (string) $before );
					}
					clean_object_term_cache( $id, (string) get_post_type( $id ) );
					return true;
				},
				'remove'  => static function ( string $key ) {
					wp_delete_object_term_relationships( (int) $key, 'language' );
					return true;
				},
				/* translators: %s: post label. */
				'label'   => static fn( string $key ): string => sprintf( __( 'Language of %s', 'tetherpress' ), \TetherPress\JournalTypes::post_label( $key ) ),
				'can'     => $can,
				'flush'   => $flush,
			)
		);

		Journal::register_type(
			self::TYPE_GROUP,
			array(
				'current' => static function ( string $key ): ?array {
					if ( ! get_post( (int) $key ) ) {
						return null;
					}
					if ( ! self::available() ) {
						throw new \RuntimeException( 'Polylang is not active.' );
					}
					return self::group( (int) $key );
				},
				'restore' => static function ( string $key, $before ) {
					$id     = (int) $key;
					$before = array_map( 'intval', is_array( $before ) ? $before : array() );
					if ( count( $before ) > 1 ) {
						pll_save_post_translations( $before );
					} else {
						// The post was on its own: take it out of its current group, leaving the others linked.
						$others = array_filter( self::group( $id ), static fn( int $member ): bool => $member !== $id );
						if ( $others ) {
							pll_save_post_translations( $others );
						}
					}
					clean_object_term_cache( $id, (string) get_post_type( $id ) );
					return true;
				},
				'remove'  => static fn(): bool => true,
				/* translators: %s: post label. */
				'label'   => static fn( string $key ): string => sprintf( __( 'Translations of %s', 'tetherpress' ), \TetherPress\JournalTypes::post_label( $key ) ),
				'can'     => $can,
				'flush'   => $flush,
			)
		);
	}
}
