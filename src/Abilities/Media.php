<?php
/**
 * Media library: list, get, upload from a URL, update text fields, move to trash.
 *
 * @package TetherPress
 */

declare(strict_types=1);

namespace TetherPress\Abilities;

use TetherPress\ChangeSet;
use TetherPress\Journal;
use TetherPress\JournalTypes;
use WP_Error;
use WP_Post;

/**
 * Media abilities. Attachments are posts, so undo uses the built-in post and meta types.
 */
final class Media {

	private const ALT_KEY = '_wp_attachment_image_alt';

	/** Input field => post field for the text fields of an attachment. */
	private const TEXT_FIELDS = array(
		'title'       => 'post_title',
		'caption'     => 'post_excerpt',
		'description' => 'post_content',
	);

	/** Registers the abilities. */
	public static function register(): void {
		$item = self::item_schema();

		Registry::add(
			'tetherpress/list-media',
			__( 'List media', 'tetherpress' ),
			__( 'List files in the media library (images, video, audio, documents), newest first. Returns ids to use as featured images or in content.', 'tetherpress' ),
			Registry::schema(
				array(
					'search'     => array(
						'type'        => 'string',
						'description' => 'Words in the title, caption or file name.',
					),
					'media_type' => array(
						'type'    => 'string',
						'enum'    => array( 'any', 'image', 'video', 'audio', 'application', 'text' ),
						'default' => 'any',
					),
					'per_page'   => Shape::per_page(),
					'page'       => Shape::page(),
				)
			),
			array( self::class, 'list' ),
			static fn(): bool => current_user_can( 'upload_files' ),
			array(
				'readonly'   => true,
				'idempotent' => true,
			),
			Shape::paged( $item )
		);

		Registry::add(
			'tetherpress/get-media',
			__( 'Get media', 'tetherpress' ),
			__( 'Get one media file with its alt text, caption, description, size and image sizes.', 'tetherpress' ),
			Registry::schema( array( 'id' => Shape::id( 'Media id.' ) ), array( 'id' ) ),
			array( self::class, 'get' ),
			static fn( $input = array() ): bool => current_user_can( 'edit_post', (int) ( $input['id'] ?? 0 ) ),
			array(
				'readonly'   => true,
				'idempotent' => true,
			),
			self::detail_schema()
		);

		Registry::add(
			'tetherpress/upload-media',
			__( 'Upload media from URL', 'tetherpress' ),
			__( 'Download a file from a public URL into the media library, with title, alt text and caption. Returns the new media id and a change_id for tetherpress/undo (undo moves it to the trash).', 'tetherpress' ),
			Registry::schema(
				array(
					'url'         => array(
						'type'        => 'string',
						'format'      => 'uri',
						'description' => 'Public http(s) address of the file.',
					),
					'title'       => array( 'type' => 'string' ),
					'alt'         => array(
						'type'        => 'string',
						'description' => 'Alt text: what the image shows, for people who cannot see it.',
					),
					'caption'     => array( 'type' => 'string' ),
					'description' => array( 'type' => 'string' ),
					'filename'    => array(
						'type'        => 'string',
						'description' => 'File name to save as, like team-photo.jpg. Default: taken from the URL.',
					),
					'attach_to'   => array(
						'type'        => 'integer',
						'minimum'     => 1,
						'description' => 'Post id to attach the file to.',
					),
					'dry_run'     => Registry::dry_run_property(),
				),
				array( 'url' )
			),
			array( self::class, 'upload' ),
			static function ( $input = array() ): bool {
				$parent = (int) ( $input['attach_to'] ?? 0 );
				return current_user_can( 'upload_files' ) && ( ! $parent || current_user_can( 'edit_post', $parent ) );
			},
			array(),
			Shape::write_out( $item['properties'] + array( 'will_upload' => array( 'type' => 'object' ) ) )
		);

		Registry::add(
			'tetherpress/update-media',
			__( 'Update media', 'tetherpress' ),
			__( 'Change the title, alt text, caption or description of a media file. Only fields you pass change. Returns a change_id for tetherpress/undo.', 'tetherpress' ),
			Registry::schema(
				array(
					'id'          => Shape::id( 'Media id.' ),
					'title'       => array( 'type' => 'string' ),
					'alt'         => array( 'type' => 'string' ),
					'caption'     => array( 'type' => 'string' ),
					'description' => array( 'type' => 'string' ),
					'dry_run'     => Registry::dry_run_property(),
				),
				array( 'id' )
			),
			array( self::class, 'update' ),
			static fn( $input = array() ): bool => current_user_can( 'edit_post', (int) ( $input['id'] ?? 0 ) ),
			array( 'idempotent' => true ),
			Shape::write_out(
				$item['properties'] + array( 'changed' => array( 'type' => 'object' ) ),
				array( 'id', 'changed' )
			)
		);

		Registry::add(
			'tetherpress/delete-media',
			__( 'Delete media', 'tetherpress' ),
			__( 'Move a media file to the trash. The file stays on the server until the trash is emptied, and tetherpress/undo brings it back.', 'tetherpress' ),
			Registry::schema(
				array(
					'id'      => Shape::id( 'Media id.' ),
					'dry_run' => Registry::dry_run_property(),
				),
				array( 'id' )
			),
			array( self::class, 'delete' ),
			static fn( $input = array() ): bool => current_user_can( 'delete_post', (int) ( $input['id'] ?? 0 ) ),
			array( 'destructive' => true ),
			Shape::write_out(
				array(
					'id'     => array( 'type' => 'integer' ),
					'title'  => array( 'type' => 'string' ),
					'status' => array( 'type' => 'string' ),
				),
				array( 'id' )
			)
		);
	}

	/**
	 * @return array<string, mixed>
	 */
	private static function item_schema(): array {
		return Shape::out(
			array(
				'id'          => array( 'type' => 'integer' ),
				'title'       => array( 'type' => 'string' ),
				'filename'    => array( 'type' => 'string' ),
				'mime_type'   => array( 'type' => 'string' ),
				'url'         => array( 'type' => 'string' ),
				'alt'         => array( 'type' => 'string' ),
				'caption'     => array( 'type' => 'string' ),
				'description' => array( 'type' => 'string' ),
				'date'        => Shape::maybe( 'string' ),
				'width'       => Shape::maybe( 'integer' ),
				'height'      => Shape::maybe( 'integer' ),
				'attached_to' => array( 'type' => 'integer' ),
				'edit_url'    => array( 'type' => 'string' ),
			),
			array( 'id', 'title', 'mime_type', 'url' )
		);
	}

	/**
	 * @return array<string, mixed>
	 */
	private static function detail_schema(): array {
		$schema                         = self::item_schema();
		$schema['properties']['bytes']  = Shape::maybe( 'integer' );
		$schema['properties']['status'] = array( 'type' => 'string' );
		$schema['properties']['sizes']  = Shape::list_of(
			Shape::out(
				array(
					'name'   => array( 'type' => 'string' ),
					'url'    => array( 'type' => 'string' ),
					'width'  => array( 'type' => 'integer' ),
					'height' => array( 'type' => 'integer' ),
				)
			)
		);
		return $schema;
	}

	/**
	 * @param array<string, mixed> $input Input.
	 * @return array<string, mixed>
	 */
	public static function list( array $input = array() ): array {
		$type  = (string) ( $input['media_type'] ?? 'any' );
		$query = new \WP_Query(
			array(
				'post_type'      => 'attachment',
				'post_status'    => 'inherit',
				'post_mime_type' => 'any' === $type ? '' : $type,
				's'              => (string) ( $input['search'] ?? '' ),
				'posts_per_page' => (int) ( $input['per_page'] ?? 20 ),
				'paged'          => (int) ( $input['page'] ?? 1 ),
				'orderby'        => 'date',
				'order'          => 'DESC',
				'perm'           => 'readable',
			)
		);
		$items = array();
		foreach ( $query->posts as $post ) {
			if ( $post instanceof WP_Post ) {
				$items[] = self::item( $post );
			}
		}
		return array(
			'total' => (int) $query->found_posts,
			'pages' => (int) $query->max_num_pages,
			'items' => $items,
		);
	}

	/**
	 * @param array<string, mixed> $input Input.
	 * @return array<string, mixed>|WP_Error
	 */
	public static function get( array $input ) {
		$post = self::attachment( (int) $input['id'] );
		if ( is_wp_error( $post ) ) {
			return $post;
		}
		$out  = self::item( $post );
		$meta = wp_get_attachment_metadata( $post->ID );
		$file = get_attached_file( $post->ID );

		$out['status'] = $post->post_status;
		$out['bytes']  = is_array( $meta ) && isset( $meta['filesize'] ) ? (int) $meta['filesize'] : ( $file && file_exists( $file ) ? (int) filesize( $file ) : null );
		$out['sizes']  = array();
		if ( is_array( $meta ) && ! empty( $meta['sizes'] ) && is_array( $meta['sizes'] ) ) {
			foreach ( array_keys( $meta['sizes'] ) as $size ) {
				$src = wp_get_attachment_image_src( $post->ID, (string) $size );
				if ( $src ) {
					$out['sizes'][] = array(
						'name'   => (string) $size,
						'url'    => (string) $src[0],
						'width'  => (int) $src[1],
						'height' => (int) $src[2],
					);
				}
			}
		}
		return $out;
	}

	/**
	 * @param array<string, mixed> $input Input.
	 * @return array<string, mixed>|WP_Error
	 */
	public static function upload( array $input ) {
		$url = trim( (string) $input['url'] );
		if ( ! preg_match( '#^https?://#i', $url ) || ! wp_http_validate_url( $url ) ) {
			return Shape::bad( 'tetherpress_bad_url', __( 'Use a public http or https address. Addresses on private networks are refused.', 'tetherpress' ) );
		}
		$parent = (int) ( $input['attach_to'] ?? 0 );
		if ( $parent && ! get_post( $parent ) ) {
			return Shape::bad( 'tetherpress_bad_parent', __( 'The post to attach to does not exist.', 'tetherpress' ) );
		}

		$name = self::filename( (string) ( $input['filename'] ?? '' ), $url );
		if ( '' !== $name && pathinfo( $name, PATHINFO_EXTENSION ) && ! wp_check_filetype( $name )['type'] ) {
			return Shape::bad( 'tetherpress_bad_file_type', __( 'This site does not accept that file type.', 'tetherpress' ) );
		}

		$text = array();
		foreach ( array( 'title', 'alt', 'caption', 'description' ) as $field ) {
			if ( isset( $input[ $field ] ) ) {
				$text[ $field ] = (string) $input[ $field ];
			}
		}

		if ( ! empty( $input['dry_run'] ) ) {
			return array(
				'dry_run'     => true,
				'will_upload' => array(
					'url'       => $url,
					'filename'  => $name,
					'attach_to' => $parent,
				) + $text,
			);
		}

		if ( ! function_exists( 'media_handle_sideload' ) ) {
			require_once ABSPATH . 'wp-admin/includes/file.php';
			require_once ABSPATH . 'wp-admin/includes/media.php';
			require_once ABSPATH . 'wp-admin/includes/image.php';
		}

		$tmp = download_url( $url, 30 );
		if ( is_wp_error( $tmp ) ) {
			/* translators: %s: error message. */
			return new WP_Error( 'tetherpress_download_failed', sprintf( __( 'Could not download the file: %s', 'tetherpress' ), $tmp->get_error_message() ), array( 'status' => 400 ) );
		}
		$size = (int) filesize( $tmp );
		if ( $size > wp_max_upload_size() ) {
			wp_delete_file( $tmp );
			/* translators: %s: size limit like 8 MB. */
			return Shape::bad( 'tetherpress_too_big', sprintf( __( 'The file is bigger than this site allows (%s).', 'tetherpress' ), size_format( wp_max_upload_size() ) ) );
		}
		$name = self::name_with_extension( $name, $tmp );

		$files  = array();
		$result = Journal::write(
			'tetherpress/upload-media',
			static function ( ChangeSet $cs ) use ( $tmp, $name, $parent, $text, &$files ) {
				$post_data = array();
				foreach ( self::TEXT_FIELDS as $in => $field ) {
					if ( isset( $text[ $in ] ) ) {
						$post_data[ $field ] = $text[ $in ];
					}
				}
				$id = media_handle_sideload(
					array(
						'name'     => $name,
						'tmp_name' => $tmp,
					),
					$parent,
					$text['title'] ?? null,
					$post_data
				);
				if ( is_wp_error( $id ) ) {
					return $id;
				}
				$cs->post_created( (int) $id );
				$files = self::files_of( (int) $id );
				if ( isset( $text['alt'] ) ) {
					update_post_meta( (int) $id, self::ALT_KEY, wp_slash( sanitize_text_field( $text['alt'] ) ) );
				}
				clean_post_cache( (int) $id );
				$saved = self::item( get_post( (int) $id ) );
				return array( 'dry_run' => false ) + $saved + self::adjusted( $saved, $text );
			}
		);

		if ( file_exists( $tmp ) ) {
			wp_delete_file( $tmp );
		}
		if ( is_wp_error( $result ) ) {
			// The database rolled back; remove files that were already moved into uploads.
			foreach ( $files as $file ) {
				wp_delete_file( $file );
			}
		}
		return $result;
	}

	/**
	 * @param array<string, mixed> $input Input.
	 * @return array<string, mixed>|WP_Error
	 */
	public static function update( array $input ) {
		$post = self::attachment( (int) $input['id'] );
		if ( is_wp_error( $post ) ) {
			return $post;
		}
		$id      = $post->ID;
		$data    = array();
		$diff    = array();
		$asked   = array();
		$alt_new = null;
		foreach ( self::TEXT_FIELDS as $in => $field ) {
			if ( ! array_key_exists( $in, $input ) ) {
				continue;
			}
			$new = (string) $input[ $in ];
			if ( $new !== (string) $post->{$field} ) {
				$data[ $field ] = $new;
				$asked[ $in ]   = $new;
				$diff[ $in ]    = array(
					'before' => Shape::clip( (string) $post->{$field} ),
					'after'  => Shape::clip( $new ),
				);
			}
		}
		if ( array_key_exists( 'alt', $input ) ) {
			$old = (string) get_post_meta( $id, self::ALT_KEY, true );
			$new = sanitize_text_field( (string) $input['alt'] );
			if ( $new !== $old ) {
				$alt_new      = $new;
				$asked['alt'] = (string) $input['alt'];
				$diff['alt']  = array(
					'before' => $old,
					'after'  => $new,
				);
			}
		}

		if ( ! $diff ) {
			return array(
				'dry_run' => ! empty( $input['dry_run'] ),
				'id'      => $id,
				'changed' => (object) array(),
				'message' => 'Nothing to change: the values you passed match what is saved.',
			) + self::item( $post );
		}
		if ( ! empty( $input['dry_run'] ) ) {
			return array(
				'dry_run' => true,
				'id'      => $id,
				'changed' => $diff,
			);
		}

		return Journal::write(
			'tetherpress/update-media',
			static function ( ChangeSet $cs ) use ( $id, $data, $alt_new, $diff, $asked ) {
				if ( null !== $alt_new ) {
					$cs->meta_before( 'post', $id, self::ALT_KEY );
					update_post_meta( $id, self::ALT_KEY, wp_slash( $alt_new ) );
				}
				if ( $data ) {
					$cs->post_before( $id );
					$saved = wp_update_post( wp_slash( $data + array( 'ID' => $id ) ), true );
					if ( is_wp_error( $saved ) ) {
						return $saved;
					}
				}
				clean_post_cache( $id );
				$item = self::item( get_post( $id ) );
				return array(
					'dry_run' => false,
					'changed' => $diff,
				) + $item + self::adjusted( $item, $asked );
			}
		);
	}

	/**
	 * @param array<string, mixed> $input Input.
	 * @return array<string, mixed>|WP_Error
	 */
	public static function delete( array $input ) {
		$post = self::attachment( (int) $input['id'] );
		if ( is_wp_error( $post ) ) {
			return $post;
		}
		if ( 'trash' === $post->post_status ) {
			return Shape::bad( 'tetherpress_already_trashed', __( 'This file is already in the trash.', 'tetherpress' ) );
		}
		$id = $post->ID;
		if ( ! empty( $input['dry_run'] ) ) {
			return array(
				'dry_run' => true,
				'id'      => $id,
				'title'   => $post->post_title,
				'status'  => 'trash',
				'message' => 'Will move this file to the trash.',
			);
		}
		return Journal::write(
			'tetherpress/delete-media',
			static function ( ChangeSet $cs ) use ( $id ) {
				foreach ( array_merge( JournalTypes::TRASH_META, array( '_wp_old_slug' ) ) as $key ) {
					$cs->meta_before( 'post', $id, $key );
				}
				$cs->post_before( $id );
				$done = JournalTypes::post_remove( (string) $id );
				if ( is_wp_error( $done ) ) {
					return $done;
				}
				clean_post_cache( $id );
				$post = get_post( $id );
				return array(
					'dry_run' => false,
					'id'      => $id,
					'title'   => $post ? $post->post_title : '',
					'status'  => $post ? $post->post_status : 'trash',
					'message' => 'Moved to the trash. The file stays on the server until the trash is emptied.',
				);
			}
		);
	}

	/**
	 * The attachment, or an error.
	 *
	 * @return WP_Post|WP_Error
	 */
	private static function attachment( int $id ) {
		$post = get_post( $id );
		if ( ! $post || 'attachment' !== $post->post_type ) {
			return Shape::not_found( __( 'Media file not found. tetherpress/list-media lists the ids.', 'tetherpress' ) );
		}
		return $post;
	}

	/**
	 * Public shape of one attachment.
	 *
	 * @return array<string, mixed>
	 */
	private static function item( ?WP_Post $post ): array {
		if ( ! $post ) {
			return array(
				'id'        => 0,
				'title'     => '',
				'mime_type' => '',
				'url'       => '',
			);
		}
		$meta = wp_get_attachment_metadata( $post->ID );
		$file = (string) get_post_meta( $post->ID, '_wp_attached_file', true );
		$date = get_post_datetime( $post );
		return array(
			'id'          => $post->ID,
			'title'       => $post->post_title,
			'filename'    => wp_basename( $file ),
			'mime_type'   => (string) $post->post_mime_type,
			'url'         => (string) wp_get_attachment_url( $post->ID ),
			'alt'         => (string) get_post_meta( $post->ID, self::ALT_KEY, true ),
			'caption'     => $post->post_excerpt,
			'description' => $post->post_content,
			'date'        => $date ? $date->format( DATE_ATOM ) : null,
			'width'       => is_array( $meta ) && isset( $meta['width'] ) ? (int) $meta['width'] : null,
			'height'      => is_array( $meta ) && isset( $meta['height'] ) ? (int) $meta['height'] : null,
			'attached_to' => (int) $post->post_parent,
			'edit_url'    => (string) get_edit_post_link( $post->ID, 'raw' ),
		);
	}

	/**
	 * Fields WordPress saved differently from what was asked.
	 *
	 * @param array<string, mixed>  $saved Saved item.
	 * @param array<string, string> $asked Asked text fields.
	 * @return array<string, mixed>
	 */
	private static function adjusted( array $saved, array $asked ): array {
		$adjusted = array();
		foreach ( $asked as $field => $value ) {
			if ( isset( $saved[ $field ] ) && (string) $saved[ $field ] !== $value ) {
				$adjusted[] = array(
					'field' => $field,
					'asked' => Shape::clip( $value ),
					'saved' => Shape::clip( (string) $saved[ $field ] ),
					'why'   => 'WordPress cleaned this value when saving (for example, removed HTML).',
				);
			}
		}
		return $adjusted ? array( 'adjusted' => $adjusted ) : array();
	}

	/** File name from the input, else from the URL path. */
	private static function filename( string $asked, string $url ): string {
		$name = '' !== trim( $asked ) ? $asked : wp_basename( (string) wp_parse_url( $url, PHP_URL_PATH ) );
		$name = sanitize_file_name( urldecode( $name ) );
		return '' === $name || '.' === $name[0] ? '' : $name;
	}

	/** Adds an extension from the image bytes when the name has no usable one. */
	private static function name_with_extension( string $name, string $tmp ): string {
		if ( '' !== $name && wp_check_filetype( $name )['type'] ) {
			return $name;
		}
		$mime = (string) wp_get_image_mime( $tmp );
		$ext  = '';
		foreach ( wp_get_mime_types() as $exts => $type ) {
			if ( $type === $mime ) {
				$ext = explode( '|', $exts )[0];
				break;
			}
		}
		$base = '' !== $name ? (string) pathinfo( $name, PATHINFO_FILENAME ) : 'download';
		return '' !== $ext ? $base . '.' . $ext : ( '' !== $name ? $name : 'download' );
	}

	/**
	 * Paths of an attachment's file and its generated sizes.
	 *
	 * @return string[]
	 */
	private static function files_of( int $id ): array {
		$file = get_attached_file( $id );
		if ( ! $file ) {
			return array();
		}
		$files = array( $file );
		$meta  = wp_get_attachment_metadata( $id );
		if ( is_array( $meta ) && ! empty( $meta['sizes'] ) && is_array( $meta['sizes'] ) ) {
			foreach ( $meta['sizes'] as $size ) {
				if ( is_array( $size ) && ! empty( $size['file'] ) ) {
					$files[] = path_join( dirname( $file ), (string) $size['file'] );
				}
			}
		}
		$original = is_array( $meta ) ? (string) ( ( (array) $meta )['original_image'] ?? '' ) : '';
		if ( '' !== $original ) {
			$files[] = path_join( dirname( $file ), $original );
		}
		return $files;
	}
}
