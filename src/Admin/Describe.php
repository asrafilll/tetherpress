<?php
/**
 * Turns journal rows and activity-log rows into plain sentences for people:
 * "Edited page “About us”", "Changed the site tagline".
 *
 * @package TetherPress
 */

declare(strict_types=1);

namespace TetherPress\Admin;

final class Describe {

	public const FIELD_LABELS = array(
		'post_title'   => 'Title',
		'post_content' => 'Content',
		'post_excerpt' => 'Excerpt',
		'post_status'  => 'Status',
		'post_name'    => 'Link (slug)',
		'post_parent'  => 'Parent',
		'menu_order'   => 'Order',
	);

	public static function field_label( string $field ): string {
		$labels = array(
			'post_title'     => __( 'Title', 'tetherpress' ),
			'post_content'   => __( 'Content', 'tetherpress' ),
			'post_excerpt'   => __( 'Excerpt', 'tetherpress' ),
			'post_status'    => __( 'Status', 'tetherpress' ),
			'post_name'      => __( 'Link (slug)', 'tetherpress' ),
			'post_parent'    => __( 'Parent', 'tetherpress' ),
			'menu_order'     => __( 'Order', 'tetherpress' ),
			'post_date'      => __( 'Publish date', 'tetherpress' ),
			'post_author'    => __( 'Author', 'tetherpress' ),
			'post_password'  => __( 'Password', 'tetherpress' ),
			'comment_status' => __( 'Comments', 'tetherpress' ),
			'ping_status'    => __( 'Pingbacks', 'tetherpress' ),
		);
		return $labels[ $field ] ?? $field;
	}

	/** Lower-case singular name of a post type: "page", "post", "product". */
	public static function type_name( string $post_type ): string {
		$obj = get_post_type_object( $post_type );
		if ( ! $obj ) {
			return __( 'item', 'tetherpress' );
		}
		if ( 'attachment' === $post_type ) {
			return __( 'image', 'tetherpress' );
		}
		return function_exists( 'mb_strtolower' ) ? mb_strtolower( (string) $obj->labels->singular_name ) : strtolower( (string) $obj->labels->singular_name );
	}

	public static function post_title( int $id ): string {
		$post = get_post( $id );
		if ( ! $post ) {
			/* translators: %d: post id. */
			return sprintf( __( 'item #%d', 'tetherpress' ), $id );
		}
		$title = trim( wp_strip_all_tags( (string) $post->post_title ) );
		return '' === $title ? __( '(no title)', 'tetherpress' ) : $title;
	}

	public static function quote( string $text ): string {
		/* translators: %s: quoted text, keep the curly quotes. */
		return sprintf( __( '“%s”', 'tetherpress' ), $text );
	}

	public static function ability_label( string $name ): string {
		// wp_get_ability() warns about unknown names; history can name abilities that are gone.
		if ( function_exists( 'wp_has_ability' ) && wp_has_ability( $name ) ) {
			$ability = wp_get_ability( $name );
			if ( $ability ) {
				return AbilityList::label( $name, (string) $ability->get_label() );
			}
		}
		$short = str_contains( $name, '/' ) ? substr( $name, strpos( $name, '/' ) + 1 ) : $name;
		return ucfirst( str_replace( array( '-', '_' ), ' ', $short ) );
	}

	/** Name of the plugin or group an ability belongs to. */
	public static function provider( string $name ): string {
		if ( function_exists( 'wp_has_ability' ) && wp_has_ability( $name ) ) {
			$ability = wp_get_ability( $name );
			if ( $ability ) {
				$slug  = (string) $ability->get_category();
				$packs = \TetherPress\Packs\Packs::all();
				$pack  = str_starts_with( $slug, \TetherPress\Packs\Packs::CATEGORY_PREFIX ) ? substr( $slug, strlen( \TetherPress\Packs\Packs::CATEGORY_PREFIX ) ) : '';
				if ( isset( $packs[ $pack ] ) ) {
					return $packs[ $pack ]['label'];
				}
				if ( function_exists( 'wp_get_ability_category' ) ) {
					$cat = wp_get_ability_category( $slug );
					if ( $cat ) {
						return (string) $cat->get_label();
					}
				}
				if ( '' !== $slug ) {
					return ucwords( str_replace( array( '-', '_' ), ' ', $slug ) );
				}
			}
		}
		$ns = str_contains( $name, '/' ) ? strstr( $name, '/', true ) : $name;
		return ucwords( str_replace( array( '-', '_' ), ' ', (string) $ns ) );
	}

	/**
	 * Plain text from block markup, for diffs people can read.
	 *
	 * @param mixed $value Any stored value.
	 */
	public static function text( $value ): string {
		if ( is_array( $value ) || is_object( $value ) ) {
			// Never JSON for people: one "Name: value" line per entry, nested entries indented.
			return self::readable( $value );
		}
		if ( is_bool( $value ) ) {
			return $value ? __( 'Yes', 'tetherpress' ) : __( 'No', 'tetherpress' );
		}
		$value = (string) $value;
		$value = preg_replace( '/<!--.*?-->/s', '', $value ) ?? $value;
		$value = preg_replace( '#</(p|h[1-6]|li|div|blockquote|figure)>#i', "$0\n", $value ) ?? $value;
		$value = wp_strip_all_tags( $value );
		$value = html_entity_decode( $value, ENT_QUOTES, 'UTF-8' );
		$value = preg_replace( "/[ \t]+/", ' ', $value ) ?? $value;
		$value = preg_replace( "/\n\s*\n+/", "\n\n", $value ) ?? $value;
		return trim( $value );
	}

	/**
	 * A list or a set of named values as plain lines, like "Width: 300".
	 *
	 * @param mixed $value Array or object.
	 */
	public static function readable( $value, int $depth = 0 ): string {
		if ( is_object( $value ) ) {
			$value = get_object_vars( $value );
		}
		if ( ! is_array( $value ) ) {
			if ( null === $value || '' === $value ) {
				return __( '(empty)', 'tetherpress' );
			}
			return is_bool( $value ) ? ( $value ? __( 'Yes', 'tetherpress' ) : __( 'No', 'tetherpress' ) ) : self::text( $value );
		}
		if ( ! $value ) {
			return __( '(empty)', 'tetherpress' );
		}
		$pad   = str_repeat( '  ', $depth );
		$lines = array();
		$list  = array_is_list( $value );
		foreach ( $value as $key => $item ) {
			$label = $list ? '•' : ucfirst( str_replace( array( '_', '-' ), ' ', (string) $key ) ) . ':';
			if ( is_array( $item ) || is_object( $item ) ) {
				$lines[] = $pad . $label;
				$lines[] = self::readable( $item, $depth + 1 );
				continue;
			}
			$lines[] = $pad . $label . ' ' . self::readable( $item, $depth + 1 );
		}
		return implode( "\n", $lines );
	}

	/** The meta key part of a journal key "12:_thumbnail_id" (or the key itself). */
	public static function meta_key( string $key ): string {
		return preg_match( '/^\d+:(.+)$/s', $key, $m ) ? $m[1] : $key;
	}

	/** People's name for a custom field: "Featured image" for _thumbnail_id, "Seo title" style for the rest. */
	public static function meta_label( string $key ): string {
		$labels = array(
			'_thumbnail_id'            => __( 'Featured image', 'tetherpress' ),
			'_wp_page_template'        => __( 'Page template', 'tetherpress' ),
			'_wp_attachment_image_alt' => __( 'Alt text', 'tetherpress' ),
			'_wp_old_slug'             => __( 'Old link (slug)', 'tetherpress' ),
			'_yoast_wpseo_title'       => __( 'SEO title (Yoast)', 'tetherpress' ),
			'_yoast_wpseo_metadesc'    => __( 'Meta description (Yoast)', 'tetherpress' ),
			'_yoast_wpseo_focuskw'     => __( 'Focus keyphrase (Yoast)', 'tetherpress' ),
			'rank_math_title'          => __( 'SEO title (Rank Math)', 'tetherpress' ),
			'rank_math_description'    => __( 'Meta description (Rank Math)', 'tetherpress' ),
			'rank_math_focus_keyword'  => __( 'Focus keyword (Rank Math)', 'tetherpress' ),
		);
		if ( isset( $labels[ $key ] ) ) {
			return $labels[ $key ];
		}
		$plain = trim( str_replace( array( '_', '-' ), ' ', $key ) );
		return '' !== $plain ? ucfirst( $plain ) : $key;
	}

	/** People's name for a site setting TetherPress can change; the option name for anything else. */
	public static function option_label( string $key ): string {
		$labels = array(
			'blogname'                     => __( 'Site title', 'tetherpress' ),
			'blogdescription'              => __( 'Tagline', 'tetherpress' ),
			'timezone_string'              => __( 'Time zone', 'tetherpress' ),
			'date_format'                  => __( 'Date format', 'tetherpress' ),
			'time_format'                  => __( 'Time format', 'tetherpress' ),
			'start_of_week'                => __( 'Week starts on', 'tetherpress' ),
			'WPLANG'                       => __( 'Site language', 'tetherpress' ),
			'posts_per_page'               => __( 'Posts per page', 'tetherpress' ),
			'posts_per_rss'                => __( 'Posts in the feed', 'tetherpress' ),
			'rss_use_excerpt'              => __( 'Feed shows excerpts', 'tetherpress' ),
			'show_on_front'                => __( 'Your homepage shows', 'tetherpress' ),
			'page_on_front'                => __( 'Homepage', 'tetherpress' ),
			'page_for_posts'               => __( 'Posts page', 'tetherpress' ),
			'permalink_structure'          => __( 'Permalinks', 'tetherpress' ),
			'category_base'                => __( 'Category base', 'tetherpress' ),
			'tag_base'                     => __( 'Tag base', 'tetherpress' ),
			'default_comment_status'       => __( 'Allow comments on new posts', 'tetherpress' ),
			'default_ping_status'          => __( 'Allow pingbacks on new posts', 'tetherpress' ),
			'comment_moderation'           => __( 'Hold every comment for approval', 'tetherpress' ),
			'comment_previously_approved'  => __( 'Comment author must have an approved comment', 'tetherpress' ),
			'require_name_email'           => __( 'Commenters must give name and email', 'tetherpress' ),
			'comment_registration'         => __( 'Only registered users can comment', 'tetherpress' ),
			'close_comments_for_old_posts' => __( 'Close comments on old posts', 'tetherpress' ),
			'close_comments_days_old'      => __( 'Close comments after (days)', 'tetherpress' ),
			'thread_comments'              => __( 'Threaded comments', 'tetherpress' ),
			'page_comments'                => __( 'Split comments into pages', 'tetherpress' ),
			'comments_per_page'            => __( 'Comments per page', 'tetherpress' ),
			'show_avatars'                 => __( 'Show avatars', 'tetherpress' ),
			'blog_public'                  => __( 'Search engines may index the site', 'tetherpress' ),
			'default_category'             => __( 'Default category', 'tetherpress' ),
			'site_icon'                    => __( 'Site icon', 'tetherpress' ),
			'thumbnail_size_w'             => __( 'Thumbnail width', 'tetherpress' ),
			'thumbnail_size_h'             => __( 'Thumbnail height', 'tetherpress' ),
			'medium_size_w'                => __( 'Medium image width', 'tetherpress' ),
			'medium_size_h'                => __( 'Medium image height', 'tetherpress' ),
			'large_size_w'                 => __( 'Large image width', 'tetherpress' ),
			'large_size_h'                 => __( 'Large image height', 'tetherpress' ),
		);
		return $labels[ $key ] ?? $key;
	}

	/**
	 * An error written for the AI app, as a person reads it in Activity: the sentences that
	 * tell the app which tool to call next, or what to tell its user, are left out.
	 */
	public static function for_people( string $detail ): string {
		$detail = trim( $detail );
		$parts  = preg_split( '/(?<=[.!?])\s+/u', $detail );
		if ( ! is_array( $parts ) || count( $parts ) < 2 ) {
			return $detail;
		}
		$keep = array( array_shift( $parts ) );
		foreach ( $parts as $sentence ) {
			if ( preg_match( '#tetherpress/|^(Call|Tell the user|Do not retry|Try once more|Other tools still work|If the request names)#i', $sentence ) ) {
				continue;
			}
			$keep[] = $sentence;
		}
		return implode( ' ', $keep );
	}

	public static function status_label( string $status ): string {
		$obj = get_post_status_object( $status );
		return $obj ? (string) $obj->label : $status;
	}

	public static function clip( string $text, int $max = 48 ): string {
		$text = trim( preg_replace( '/\s+/', ' ', $text ) ?? $text );
		if ( function_exists( 'mb_strlen' ) && mb_strlen( $text ) > $max ) {
			return rtrim( mb_substr( $text, 0, $max - 1 ) ) . '…';
		}
		return $text;
	}

	/**
	 * Sentence, detail line and icon for one change set.
	 *
	 * @param array<string, mixed>             $set  change_id, ability, user_id, created_at, undone…
	 * @param array<int, array<string, mixed>> $rows Normalised rows (object_type, object_id, key, existed, before, after, fields).
	 * @return array{title: string, detail: string, icon: string, object: array<string, mixed>|null}
	 */
	public static function change( array $set, array $rows ): array {
		$ability = (string) ( $set['ability'] ?? '' );
		$posts   = array_values( array_filter( $rows, static fn( $r ) => 'post' === $r['object_type'] ) );
		$options = array_values( array_filter( $rows, static fn( $r ) => 'option' === $r['object_type'] ) );
		$metas   = array_values( array_filter( $rows, static fn( $r ) => str_starts_with( (string) $r['object_type'], 'meta:' ) ) );

		// One post touched: the common case.
		if ( 1 === count( $posts ) ) {
			$row  = $posts[0];
			$id   = (int) $row['object_id'];
			$post = get_post( $id );
			$type = $post ? self::type_name( $post->post_type ) : __( 'item', 'tetherpress' );
			// The title right after the change, so an undone rename still reads the way it was done.
			$after_title = is_array( $row['after'] ?? null ) ? trim( wp_strip_all_tags( (string) ( $row['after']['post_title'] ?? '' ) ) ) : '';
			$title       = self::quote( '' !== $after_title ? $after_title : self::post_title( $id ) );
			$obj         = self::object_links( $id );

			if ( empty( $row['existed'] ) ) {
				$status = is_array( $row['after'] ?? null ) ? (string) ( $row['after']['post_status'] ?? '' ) : ( $post ? $post->post_status : '' );
				$icon   = $post && 'attachment' === $post->post_type ? 'media' : 'create';
				return array(
					/* translators: 1: post type name, 2: quoted title. */
					'title'  => 'draft' === $status ? sprintf( __( 'Created draft %2$s', 'tetherpress' ), $type, $title ) : sprintf( __( 'Created %1$s %2$s', 'tetherpress' ), $type, $title ),
					/* translators: %s: post type name. */
					'detail' => sprintf( __( 'New %s', 'tetherpress' ), $type ),
					'icon'   => $icon,
					'object' => $obj,
				);
			}

			$changed = array_values( array_diff( array_keys( self::post_field_changes( $row ) ), array( 'post_date_gmt', 'post_modified', 'post_modified_gmt' ) ) );
			$after   = self::post_field_changes( $row );
			if ( isset( $after['post_status'] ) && 'trash' === $after['post_status']['after'] ) {
				return array(
					/* translators: 1: post type name, 2: quoted title. */
					'title'  => sprintf( __( 'Moved %1$s %2$s to the trash', 'tetherpress' ), $type, $title ),
					'detail' => __( 'Can be restored from the trash', 'tetherpress' ),
					'icon'   => 'trash',
					'object' => $obj,
				);
			}
			$labels = array_map( static fn( $f ) => strtolower( self::field_label( $f ) ), $changed );
			if ( count( $metas ) ) {
				$labels[] = _n( 'a custom field', 'custom fields', count( $metas ), 'tetherpress' );
			}
			$detail = $labels ? ucfirst( wp_sprintf( '%l', $labels ) ) : self::ability_label( $ability );
			return array(
				/* translators: 1: post type name, 2: quoted title. */
				'title'  => sprintf( __( 'Edited %1$s %2$s', 'tetherpress' ), $type, $title ),
				'detail' => $detail,
				'icon'   => $post && 'attachment' === $post->post_type ? 'media' : 'edit',
				'object' => $obj,
			);
		}//end if

		if ( count( $posts ) > 1 ) {
			return array(
				/* translators: %d: number of items. */
				'title'  => sprintf( _n( 'Changed %d item', 'Changed %d items', count( $posts ), 'tetherpress' ), count( $posts ) ),
				'detail' => self::ability_label( $ability ),
				'icon'   => 'edit',
				'object' => null,
			);
		}

		if ( 1 === count( $options ) && ! $metas ) {
			$row   = $options[0];
			$key   = (string) $row['key'];
			$named = array(
				'blogdescription' => __( 'Changed the site tagline', 'tetherpress' ),
				'blogname'        => __( 'Changed the site title', 'tetherpress' ),
				'page_on_front'   => __( 'Changed the home page', 'tetherpress' ),
				'show_on_front'   => __( 'Changed what the home page shows', 'tetherpress' ),
			);
			/* translators: %s: setting name. */
			$title  = $named[ $key ] ?? sprintf( __( 'Changed the setting %s', 'tetherpress' ), self::quote( self::option_label( $key ) ) );
			$before = self::value( $row['before'] ?? null );
			$after  = self::value( $row['after'] ?? null );
			$detail = empty( $row['existed'] ) ? __( 'New setting', 'tetherpress' ) : self::ability_label( $ability );
			if ( is_string( $before ) && is_string( $after ) && empty( $set['undone'] ) ) {
				$detail = self::quote( self::clip( $before, 40 ) ) . ' → ' . self::quote( self::clip( $after, 40 ) );
			}
			return array(
				'title'  => $title,
				'detail' => $detail,
				'icon'   => 'setting',
				'object' => null,
			);
		}//end if

		if ( $metas && ! $options ) {
			$row = $metas[0];
			$id  = (int) $row['object_id'];
			return array(
				/* translators: 1: field name, 2: quoted title. */
				'title'  => sprintf( __( 'Changed %1$s on %2$s', 'tetherpress' ), self::quote( self::meta_label( self::meta_key( (string) $row['key'] ) ) ), self::quote( self::post_title( $id ) ) ),
				'detail' => count( $metas ) > 1
					/* translators: %d: number of custom fields. */
					? sprintf( _n( '%d custom field', '%d custom fields', count( $metas ), 'tetherpress' ), count( $metas ) )
					: __( 'Custom field', 'tetherpress' ),
				'icon'   => 'edit',
				'object' => 'meta:post' === $row['object_type'] ? self::object_links( $id ) : null,
			);
		}

		// One other object (a category, a comment, a menu link): the journal's own label names it.
		$objects = array_values( array_filter( $rows, static fn( $r ) => ! str_starts_with( (string) $r['object_type'], 'meta:' ) ) );
		if ( 1 === count( $objects ) && '' !== $objects[0]['label'] ) {
			$row   = $objects[0];
			$label = function_exists( 'mb_strtolower' ) ? mb_strtolower( mb_substr( $row['label'], 0, 1 ) ) . mb_substr( $row['label'], 1 ) : lcfirst( $row['label'] );
			if ( empty( $row['existed'] ) ) {
				/* translators: %s: what was created, e.g. category “Promo”. */
				$title = sprintf( __( 'Created %s', 'tetherpress' ), $label );
			} elseif ( null === ( $row['after'] ?? null ) ) {
				/* translators: %s: what was deleted, e.g. category “Promo”. */
				$title = sprintf( __( 'Deleted %s', 'tetherpress' ), $label );
			} else {
				/* translators: %s: what was changed, e.g. category “Promo”. */
				$title = sprintf( __( 'Changed %s', 'tetherpress' ), $label );
			}
			return array(
				'title'  => $title,
				'detail' => self::ability_label( $ability ),
				'icon'   => null === ( $row['after'] ?? null ) && ! empty( $row['existed'] ) ? 'trash' : 'edit',
				'object' => null,
			);
		}

		return array(
			'title'  => self::ability_label( $ability ),
			/* translators: %d: number of things changed. */
			'detail' => sprintf( _n( '%d thing changed', '%d things changed', max( 1, count( $rows ) ), 'tetherpress' ), max( 1, count( $rows ) ) ),
			'icon'   => 'setting',
			'object' => null,
		);
	}

	/**
	 * Fields that differ between before and after for a post row.
	 *
	 * @param array<string, mixed> $row
	 * @return array<string, array{before: mixed, after: mixed}>
	 */
	public static function post_field_changes( array $row ): array {
		$out = array();
		if ( ! empty( $row['fields'] ) && is_array( $row['fields'] ) ) {
			foreach ( $row['fields'] as $field => $pair ) {
				if ( is_int( $field ) && is_array( $pair ) && isset( $pair['field'] ) ) {
					$field = (string) $pair['field'];
				}
				$pair = (array) $pair;
				$b    = $pair['before'] ?? null;
				$a    = $pair['after'] ?? null;
				if ( (string) wp_json_encode( $b ) !== (string) wp_json_encode( $a ) ) {
					$out[ (string) $field ] = array(
						'before' => $b,
						'after'  => $a,
					);
				}
			}
			return $out;
		}
		$before = is_array( $row['before'] ?? null ) ? $row['before'] : array();
		$after  = is_array( $row['after'] ?? null ) ? $row['after'] : null;
		if ( null === $after ) {
			$post = get_post( (int) $row['object_id'] );
			if ( ! $post ) {
				return array();
			}
			$after = array();
			foreach ( \TetherPress\JournalTypes::POST_FIELDS as $f ) {
				$after[ $f ] = $post->{$f};
			}
		}
		foreach ( \TetherPress\JournalTypes::POST_FIELDS as $f ) {
			if ( ! array_key_exists( $f, $before ) ) {
				continue;
			}
			if ( (string) ( $after[ $f ] ?? '' ) !== (string) $before[ $f ] ) {
				$out[ $f ] = array(
					'before' => $before[ $f ],
					'after'  => $after[ $f ] ?? '',
				);
			}
		}
		return $out;
	}

	/**
	 * A journal value as people think of it: an option's value, a single meta value.
	 *
	 * @param mixed $value Journal before/after state.
	 * @return mixed
	 */
	public static function value( $value ) {
		if ( is_array( $value ) && array_key_exists( 'value', $value ) && array_key_exists( 'autoload', $value ) ) {
			return maybe_unserialize( (string) $value['value'] );
		}
		if ( is_array( $value ) && array_is_list( $value ) && 1 === count( $value ) && is_string( $value[0] ) ) {
			return maybe_unserialize( $value[0] );
		}
		return $value;
	}

	/** @return array<string, string>|null */
	public static function object_links( int $id ): ?array {
		$post = get_post( $id );
		if ( ! $post ) {
			return null;
		}
		$view = 'trash' === $post->post_status ? '' : (string) get_permalink( $post );
		if ( in_array( $post->post_status, array( 'draft', 'pending', 'future', 'auto-draft' ), true ) ) {
			$view = (string) get_preview_post_link( $post );
		}
		return array(
			'id'       => (string) $id,
			'title'    => self::post_title( $id ),
			'type'     => self::type_name( $post->post_type ),
			'view_url' => $view,
			'edit_url' => current_user_can( 'edit_post', $id ) ? (string) get_edit_post_link( $id, 'raw' ) : '',
			'status'   => $post->post_status,
		);
	}

	/**
	 * Sentence for an activity-log row that has no journal entry: failures, plugin tools, reads.
	 *
	 * @param array<string, mixed> $row
	 * @return array{title: string, detail: string, icon: string, kind: string, action: string, target: string, object: array<string, mixed>|null}
	 */
	public static function audit( array $row ): array {
		$name   = (string) ( $row['ability'] ?? '' );
		$label  = self::ability_label( $name );
		$lc     = function_exists( 'mb_strtolower' ) ? mb_strtolower( mb_substr( $label, 0, 1 ) ) . mb_substr( $label, 1 ) : lcfirst( $label );
		$input  = is_array( $row['input'] ?? null ) ? $row['input'] : json_decode( (string) ( $row['input'] ?? '' ), true );
		$input  = is_array( $input ) ? $input : array();
		$target = '';
		$object = null;
		foreach ( array( 'id', 'post_id', 'product_id' ) as $k ) {
			if ( isset( $input[ $k ] ) && is_numeric( $input[ $k ] ) && get_post( (int) $input[ $k ] ) ) {
				$target = self::quote( self::post_title( (int) $input[ $k ] ) );
				$object = self::object_links( (int) $input[ $k ] );
				break;
			}
		}
		if ( '' === $target && ! empty( $input['title'] ) && is_string( $input['title'] ) ) {
			$target = self::quote( self::clip( $input['title'], 60 ) );
		}
		$status = (string) ( $row['status'] ?? '' );
		$detail = self::for_people( (string) ( $row['detail'] ?? '' ) );

		if ( in_array( $status, array( 'error', 'denied' ), true ) ) {
			if ( 'denied' === $status && '' === $detail ) {
				$detail = __( 'This was turned off on your site. Nothing changed.', 'tetherpress' );
			} elseif ( '' === $detail ) {
				$detail = __( 'Something went wrong. Nothing changed.', 'tetherpress' );
			} elseif ( ! preg_match( '/nothing (was )?changed/i', $detail ) ) {
				$detail = rtrim( $detail, '. ' ) . '. ' . __( 'Nothing changed.', 'tetherpress' );
			}
			return array(
				/* translators: 1: action, e.g. "update post", 2: quoted target (may be empty). */
				'title'  => trim( sprintf( __( 'Tried to %1$s %2$s', 'tetherpress' ), $lc, $target ) ),
				'detail' => $detail,
				'icon'   => 'failed',
				'kind'   => 'failed',
				'action' => $lc,
				'target' => $target,
				'object' => $object,
			);
		}

		if ( 'read' === ( $row['tier'] ?? '' ) ) {
			return array(
				/* translators: %s: tool name. */
				'title'  => trim( sprintf( __( 'Looked at: %s', 'tetherpress' ), $label ) . ( $target ? ' ' . $target : '' ) ),
				'detail' => __( 'Only read, nothing changed', 'tetherpress' ),
				'icon'   => 'read',
				'kind'   => 'read',
				'action' => $lc,
				'target' => $target,
				'object' => $object,
			);
		}

		return array(
			/* translators: 1: quoted tool name, 2: plugin name. */
			'title'  => sprintf( __( 'Ran %1$s from %2$s', 'tetherpress' ), self::quote( $label ), self::provider( $name ) ),
			'detail' => __( 'Plugin tool, can’t be undone', 'tetherpress' ),
			'icon'   => 'plugin',
			'kind'   => 'no_undo',
			'action' => $lc,
			'target' => $target,
			'object' => $object,
		);
	}
}
