<?php
/**
 * Site settings through an allowlist of safe, user-facing options.
 *
 * Only content-presentation settings are on the allowlist: title, tagline,
 * dates, reading, homepage, permalinks, discussion, media sizes, site icon.
 * The allowlist is filterable (`cordwp_allowed_options`). The denylist of
 * security-sensitive options (site address and anything named like a URL,
 * path or email, admin email, registration, default role, search engine
 * visibility, roles, plugins, themes, updates, keys and salts, cron, anything
 * named like a key, secret or token, and CordWP's own settings) is enforced
 * after the filter, so no filter can open those up.
 *
 * @package CordWP
 */

declare(strict_types=1);

namespace CordWP\Abilities;

use CordWP\ChangeSet;
use CordWP\Journal;
use WP_Error;

/**
 * Option abilities.
 */
final class Options {

	/** Never readable or writable through CordWP, whatever the filter says. */
	private const DENIED = array(
		'siteurl',
		'home',
		'admin_email',
		'new_admin_email',
		'admin_email_lifespan',
		'users_can_register',
		'default_role',
		'blog_public',
		'ping_sites',
		'moderation_notify',
		'comments_notify',
		'uploads_use_yearmonth_folders',
		'wp_page_for_privacy_policy',
		'active_plugins',
		'active_sitewide_plugins',
		'recently_activated',
		'uninstall_plugins',
		'auto_update_plugins',
		'auto_update_themes',
		'template',
		'stylesheet',
		'current_theme',
		'cron',
		'db_version',
		'initial_db_version',
		'upload_path',
		'upload_url_path',
		'mailserver_url',
		'mailserver_login',
		'mailserver_pass',
		'mailserver_port',
		'blog_charset',
		'html_type',
		'rewrite_rules',
		'wp_user_roles',
		'site_admins',
		'fresh_site',
		'can_compress_scripts',
		'secret',
	);

	/** Denied name patterns (case-insensitive). */
	private const DENIED_PATTERNS = array(
		'/(^|_)(key|keys|secret|secrets|token|tokens|salt|salts|password|passwd|pass|nonce|credentials?)$/i',
		'/^(auth|secure_auth|logged_in|nonce)_/i',
		'/(api_?key|secret|password|private_key|access_token|refresh_token)/i',
		'/^cordwp_/i',
		'/^_(site_)?transient_/i',
		'/user_roles$/i',
		'/^auto_(core_)?update/i',
		'/(^|_)(email|mail|url|uri|domain|host|path)s?($|_)/i',
	);

	/** Registers the abilities. */
	public static function register(): void {
		$can = static fn(): bool => current_user_can( 'manage_options' );

		Registry::add(
			'cordwp/get-options',
			__( 'Get site settings', 'cordwp' ),
			__( 'Read site settings such as title, tagline, time zone, date format, homepage and permalinks. Lists every setting cordwp/update-options can change.', 'cordwp' ),
			Registry::schema(
				array(
					'names' => array(
						'type'        => 'array',
						'items'       => array( 'type' => 'string' ),
						'description' => 'Only these settings. Default: all allowed settings.',
					),
				)
			),
			array( self::class, 'get' ),
			$can,
			array(
				'readonly'   => true,
				'idempotent' => true,
			),
			Shape::out(
				array(
					'options' => Shape::list_of(
						Shape::out(
							array(
								'name'  => array( 'type' => 'string' ),
								'label' => array( 'type' => 'string' ),
								'type'  => array( 'type' => 'string' ),
								'value' => array( 'type' => array( 'string', 'integer', 'boolean', 'null' ) ),
								'enum'  => Shape::list_of( array( 'type' => array( 'string', 'integer' ) ) ),
							),
							array( 'name', 'value' )
						)
					),
				),
				array( 'options' )
			)
		);

		Registry::add(
			'cordwp/update-options',
			__( 'Update site settings', 'cordwp' ),
			__( 'Change one or more site settings in one step, like {"blogname": "My shop", "posts_per_page": 12}. Only settings listed by cordwp/get-options. Returns a change_id for cordwp/undo.', 'cordwp' ),
			Registry::schema(
				array(
					'options' => array(
						'type'                 => 'object',
						'minProperties'        => 1,
						'additionalProperties' => array( 'type' => array( 'string', 'integer', 'boolean' ) ),
						'description'          => 'Setting name => new value.',
					),
					'dry_run' => Registry::dry_run_property(),
				),
				array( 'options' )
			),
			array( self::class, 'update' ),
			$can,
			array( 'idempotent' => true ),
			Shape::write_out(
				array(
					'changed' => Shape::list_of(
						Shape::out(
							array(
								'name'   => array( 'type' => 'string' ),
								'before' => array( 'type' => array( 'string', 'integer', 'boolean', 'null' ) ),
								'after'  => array( 'type' => array( 'string', 'integer', 'boolean', 'null' ) ),
							)
						)
					),
				),
				array( 'changed' )
			)
		);
	}

	/**
	 * Built-in allowlist: name => spec (label, type string|int|bool|enum, plus enum, min, max).
	 *
	 * @return array<string, array<string, mixed>>
	 */
	private static function defaults(): array {
		return array(
			'blogname'                     => array(
				'label' => 'Site title',
				'type'  => 'string',
			),
			'blogdescription'              => array(
				'label' => 'Tagline',
				'type'  => 'string',
			),
			'timezone_string'              => array(
				'label' => 'Time zone (like Europe/Amsterdam or UTC)',
				'type'  => 'timezone',
			),
			'date_format'                  => array(
				'label' => 'Date format (PHP date letters, like F j, Y)',
				'type'  => 'string',
			),
			'time_format'                  => array(
				'label' => 'Time format (like g:i a)',
				'type'  => 'string',
			),
			'start_of_week'                => array(
				'label' => 'Week starts on (0 = Sunday, 1 = Monday …)',
				'type'  => 'int',
				'min'   => 0,
				'max'   => 6,
			),
			'WPLANG'                       => array(
				'label' => 'Site language (installed locale like de_DE, empty = English)',
				'type'  => 'locale',
			),
			'posts_per_page'               => array(
				'label' => 'Posts per blog page',
				'type'  => 'int',
				'min'   => 1,
				'max'   => 100,
			),
			'posts_per_rss'                => array(
				'label' => 'Posts in the feed',
				'type'  => 'int',
				'min'   => 1,
				'max'   => 100,
			),
			'rss_use_excerpt'              => array(
				'label' => 'Feed shows excerpts only',
				'type'  => 'bool',
			),
			'show_on_front'                => array(
				'label' => 'Homepage shows',
				'type'  => 'enum',
				'enum'  => array( 'posts', 'page' ),
			),
			'page_on_front'                => array(
				'label' => 'Homepage page id (when show_on_front is page)',
				'type'  => 'page',
			),
			'page_for_posts'               => array(
				'label' => 'Blog page id (when show_on_front is page)',
				'type'  => 'page',
			),
			'permalink_structure'          => array(
				'label' => 'Permalink structure (like /%postname%/; empty = plain)',
				'type'  => 'permalink',
			),
			'category_base'                => array(
				'label' => 'Category URL base',
				'type'  => 'permalink',
			),
			'tag_base'                     => array(
				'label' => 'Tag URL base',
				'type'  => 'permalink',
			),
			'default_comment_status'       => array(
				'label' => 'Comments on new posts',
				'type'  => 'enum',
				'enum'  => array( 'open', 'closed' ),
			),
			'default_ping_status'          => array(
				'label' => 'Pingbacks on new posts',
				'type'  => 'enum',
				'enum'  => array( 'open', 'closed' ),
			),
			'comment_moderation'           => array(
				'label' => 'Hold every comment for approval',
				'type'  => 'bool',
			),
			'comment_previously_approved'  => array(
				'label' => 'Auto-approve authors with an approved comment',
				'type'  => 'bool',
			),
			'require_name_email'           => array(
				'label' => 'Comment authors must give name and email',
				'type'  => 'bool',
			),
			'comment_registration'         => array(
				'label' => 'Only logged-in users may comment',
				'type'  => 'bool',
			),
			'close_comments_for_old_posts' => array(
				'label' => 'Close comments on old posts',
				'type'  => 'bool',
			),
			'close_comments_days_old'      => array(
				'label' => 'Close comments after this many days',
				'type'  => 'int',
				'min'   => 1,
				'max'   => 3650,
			),
			'thread_comments'              => array(
				'label' => 'Threaded (nested) comments',
				'type'  => 'bool',
			),
			'page_comments'                => array(
				'label' => 'Split comments into pages',
				'type'  => 'bool',
			),
			'comments_per_page'            => array(
				'label' => 'Comments per page',
				'type'  => 'int',
				'min'   => 1,
				'max'   => 500,
			),
			'show_avatars'                 => array(
				'label' => 'Show avatars',
				'type'  => 'bool',
			),
			'default_category'             => array(
				'label' => 'Default post category id',
				'type'  => 'category',
			),
			'site_icon'                    => array(
				'label' => 'Site icon media id (0 = none)',
				'type'  => 'image',
			),
			'thumbnail_size_w'             => array(
				'label' => 'Thumbnail width (px)',
				'type'  => 'int',
				'min'   => 0,
				'max'   => 5000,
			),
			'thumbnail_size_h'             => array(
				'label' => 'Thumbnail height (px)',
				'type'  => 'int',
				'min'   => 0,
				'max'   => 5000,
			),
			'medium_size_w'                => array(
				'label' => 'Medium image width (px)',
				'type'  => 'int',
				'min'   => 0,
				'max'   => 5000,
			),
			'medium_size_h'                => array(
				'label' => 'Medium image height (px)',
				'type'  => 'int',
				'min'   => 0,
				'max'   => 5000,
			),
			'large_size_w'                 => array(
				'label' => 'Large image width (px)',
				'type'  => 'int',
				'min'   => 0,
				'max'   => 10000,
			),
			'large_size_h'                 => array(
				'label' => 'Large image height (px)',
				'type'  => 'int',
				'min'   => 0,
				'max'   => 10000,
			),
		);
	}

	/**
	 * Allowed options after the filter, minus anything denied.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	public static function allowed(): array {
		/**
		 * Filters the settings agents may read and change.
		 *
		 * Return name => spec (label, type: string|int|bool|enum, enum, min, max), or a plain
		 * list of names (handled as text). Security-sensitive options stay refused anyway.
		 *
		 * @param array<string|int, mixed> $options Allowed options.
		 */
		$filtered = (array) apply_filters( 'cordwp_allowed_options', self::defaults() );
		$out      = array();
		foreach ( $filtered as $name => $spec ) {
			if ( is_int( $name ) ) {
				$name = (string) $spec;
				$spec = array();
			}
			$name = (string) $name;
			if ( '' === $name || self::is_denied( $name ) ) {
				continue;
			}
			$spec         = is_array( $spec ) ? $spec : array();
			$out[ $name ] = $spec + array(
				'label' => $name,
				'type'  => 'string',
			);
		}
		return $out;
	}

	/** Whether an option is security-sensitive (refused whatever the allowlist says). */
	public static function is_denied( string $name ): bool {
		global $wpdb;
		if ( in_array( strtolower( $name ), self::DENIED, true ) || $wpdb->prefix . 'user_roles' === $name ) {
			return true;
		}
		foreach ( self::DENIED_PATTERNS as $pattern ) {
			if ( preg_match( $pattern, $name ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * @param array<string, mixed> $input Input.
	 * @return array<string, mixed>|WP_Error
	 */
	public static function get( array $input = array() ) {
		$allowed = self::allowed();
		$names   = isset( $input['names'] ) ? array_map( 'strval', (array) $input['names'] ) : array_keys( $allowed );
		$refused = array_diff( $names, array_keys( $allowed ) );
		if ( $refused ) {
			return self::refused( $refused );
		}
		$out = array();
		foreach ( $names as $name ) {
			$spec  = $allowed[ $name ];
			$entry = array(
				'name'  => $name,
				'label' => (string) $spec['label'],
				'type'  => self::public_type( (string) $spec['type'] ),
				'value' => self::read( $name, $spec ),
			);
			if ( 'enum' === $spec['type'] && ! empty( $spec['enum'] ) ) {
				$entry['enum'] = array_values( (array) $spec['enum'] );
			}
			$out[] = $entry;
		}
		return array( 'options' => $out );
	}

	/**
	 * @param array<string, mixed> $input Input.
	 * @return array<string, mixed>|WP_Error
	 */
	public static function update( array $input ) {
		$allowed = self::allowed();
		$asked   = (array) $input['options'];
		$refused = array_diff( array_map( 'strval', array_keys( $asked ) ), array_keys( $allowed ) );
		if ( $refused ) {
			return self::refused( $refused );
		}

		$values = array();
		foreach ( $asked as $name => $value ) {
			$clean = self::validate( (string) $name, $allowed[ $name ], $value, $asked );
			if ( is_wp_error( $clean ) ) {
				return $clean;
			}
			$values[ (string) $name ] = $clean;
		}

		$changed = array();
		foreach ( $values as $name => $value ) {
			$before = self::read( $name, $allowed[ $name ] );
			if ( (string) $before !== (string) $value ) {
				$changed[] = array(
					'name'   => $name,
					'before' => $before,
					'after'  => $value,
				);
			}
		}
		if ( ! $changed ) {
			return array(
				'dry_run' => ! empty( $input['dry_run'] ),
				'changed' => array(),
				'message' => 'Nothing to change: the values you passed match what is saved.',
			);
		}
		if ( ! empty( $input['dry_run'] ) ) {
			return array(
				'dry_run' => true,
				'changed' => $changed,
			);
		}

		return Journal::write(
			'cordwp/update-options',
			static function ( ChangeSet $cs ) use ( $changed, $allowed ) {
				global $wp_rewrite;
				$flush = false;
				foreach ( $changed as $change ) {
					$name = $change['name'];
					$cs->option_before( $name );
					if ( 'permalink' === $allowed[ $name ]['type'] ) {
						$flush = true;
						if ( 'permalink_structure' === $name ) {
							$wp_rewrite->set_permalink_structure( (string) $change['after'] );
						} elseif ( 'category_base' === $name ) {
							$wp_rewrite->set_category_base( (string) $change['after'] );
						} elseif ( 'tag_base' === $name ) {
							$wp_rewrite->set_tag_base( (string) $change['after'] );
						}
					} else {
						update_option( $name, $change['after'] );
					}
				}
				if ( $flush ) {
					// The stored rules belong to the old structure; undo puts them back with it.
					$cs->option_before( 'rewrite_rules' );
					flush_rewrite_rules( false );
				}

				$saved    = array();
				$adjusted = array();
				foreach ( $changed as $change ) {
					$now     = self::read( $change['name'], $allowed[ $change['name'] ] );
					$saved[] = array(
						'name'   => $change['name'],
						'before' => $change['before'],
						'after'  => $now,
					);
					if ( (string) $now !== (string) $change['after'] ) {
						$adjusted[] = array(
							'field' => $change['name'],
							'asked' => $change['after'],
							'saved' => $now,
							'why'   => 'WordPress cleaned this value when saving.',
						);
					}
				}
				return array(
					'dry_run' => false,
					'changed' => $saved,
				) + ( $adjusted ? array( 'adjusted' => $adjusted ) : array() );
			}
		);
	}

	/**
	 * Validates and cleans one value. Runs WordPress's own sanitize_option() last.
	 *
	 * @param string               $name  Option.
	 * @param array<string, mixed> $spec  Spec.
	 * @param mixed                $value Asked value.
	 * @param array<string, mixed> $batch Every value in this call (for related checks).
	 * @return string|int|WP_Error
	 */
	private static function validate( string $name, array $spec, $value, array $batch ) {
		/* translators: 1: option name, 2: reason. */
		$bad  = static fn( string $why ) => Shape::bad( 'cordwp_bad_option', sprintf( __( 'Setting %1$s: %2$s', 'cordwp' ), $name, $why ) );
		$type = (string) $spec['type'];

		if ( in_array( $type, array( 'int', 'page', 'category', 'image' ), true ) ) {
			if ( ! is_int( $value ) && ! ( is_string( $value ) && preg_match( '/^\d+$/', $value ) ) ) {
				return $bad( __( 'use a whole number.', 'cordwp' ) );
			}
			$value = (int) $value;
		}

		switch ( $type ) {
			case 'bool':
				if ( is_bool( $value ) ) {
					$value = $value ? 1 : 0;
				} elseif ( in_array( (string) $value, array( '0', '1' ), true ) ) {
					$value = (int) $value;
				} else {
					return $bad( __( 'use true or false.', 'cordwp' ) );
				}
				break;
			case 'int':
				if ( ( isset( $spec['min'] ) && $value < (int) $spec['min'] ) || ( isset( $spec['max'] ) && $value > (int) $spec['max'] ) ) {
					/* translators: 1: minimum, 2: maximum. */
					return $bad( sprintf( __( 'use a number from %1$d to %2$d.', 'cordwp' ), (int) ( $spec['min'] ?? 0 ), (int) ( $spec['max'] ?? PHP_INT_MAX ) ) );
				}
				break;
			case 'enum':
				if ( ! in_array( (string) $value, array_map( 'strval', (array) ( $spec['enum'] ?? array() ) ), true ) ) {
					/* translators: %s: allowed values. */
					return $bad( sprintf( __( 'use one of: %s.', 'cordwp' ), implode( ', ', (array) $spec['enum'] ) ) );
				}
				$value = (string) $value;
				break;
			case 'page':
				if ( $value ) {
					$page = get_post( $value );
					if ( ! $page || 'page' !== $page->post_type || 'publish' !== $page->post_status ) {
						return $bad( __( 'use the id of a published page.', 'cordwp' ) );
					}
				}
				break;
			case 'category':
				if ( ! term_exists( $value, 'category' ) ) {
					return $bad( __( 'use the id of an existing category.', 'cordwp' ) );
				}
				break;
			case 'image':
				if ( $value && ! wp_attachment_is_image( $value ) ) {
					return $bad( __( 'use the id of an image in the media library, or 0.', 'cordwp' ) );
				}
				break;
			case 'timezone':
				$value = (string) $value;
				if ( 'UTC' !== $value && ! in_array( $value, timezone_identifiers_list(), true ) ) {
					return $bad( __( 'use a time zone name like Europe/Amsterdam, America/New_York or UTC.', 'cordwp' ) );
				}
				break;
			case 'locale':
				$value = (string) $value;
				if ( '' !== $value && 'en_US' !== $value && ! in_array( $value, get_available_languages(), true ) ) {
					/* translators: %s: installed locales. */
					return $bad( sprintf( __( 'that language is not installed. Installed: %s.', 'cordwp' ), implode( ', ', array_merge( array( 'en_US' ), get_available_languages() ) ) ) );
				}
				$value = 'en_US' === $value ? '' : $value;
				break;
			case 'permalink':
				$value = (string) $value;
				if ( 'permalink_structure' === $name && '' !== $value && ! preg_match( '/%[a-z_]+%/', $value ) ) {
					return $bad( __( 'include at least one tag like %postname%, or pass an empty string for plain links.', 'cordwp' ) );
				}
				break;
			default:
				if ( ! is_scalar( $value ) ) {
					return $bad( __( 'use text.', 'cordwp' ) );
				}
				$value = (string) $value;
		}//end switch

		if ( 'show_on_front' === $name && 'page' === $value ) {
			$front = (int) ( $batch['page_on_front'] ?? get_option( 'page_on_front' ) );
			if ( ! $front ) {
				return $bad( __( 'choose a homepage first: pass page_on_front with a published page id.', 'cordwp' ) );
			}
		}

		$clean = sanitize_option( $name, $value );
		return is_int( $value ) ? (int) $clean : (string) $clean;
	}

	/**
	 * Current value of an allowed option, typed.
	 *
	 * @param string               $name Option.
	 * @param array<string, mixed> $spec Spec.
	 * @return string|int|null
	 */
	private static function read( string $name, array $spec ) {
		$value = get_option( $name, null );
		if ( null === $value ) {
			return null;
		}
		if ( in_array( (string) $spec['type'], array( 'int', 'bool', 'page', 'category', 'image' ), true ) ) {
			return is_numeric( $value ) ? (int) $value : 0;
		}
		return is_scalar( $value ) ? (string) $value : null;
	}

	/** Type name shown to agents. */
	private static function public_type( string $type ): string {
		$map = array(
			'int'       => 'integer',
			'page'      => 'integer',
			'category'  => 'integer',
			'image'     => 'integer',
			'bool'      => 'boolean (0 or 1)',
			'timezone'  => 'string',
			'locale'    => 'string',
			'permalink' => 'string',
		);
		return $map[ $type ] ?? $type;
	}

	/**
	 * @param string[] $names Refused names.
	 */
	private static function refused( array $names ): WP_Error {
		$denied = array_filter( $names, array( self::class, 'is_denied' ) );
		$msg    = $denied
			/* translators: %s: option names. */
			? sprintf( __( 'These settings are protected and cannot be read or changed by AI apps: %s.', 'cordwp' ), implode( ', ', $denied ) )
			/* translators: %s: option names. */
			: sprintf( __( 'Not an allowed setting: %s. cordwp/get-options lists the settings you can use.', 'cordwp' ), implode( ', ', $names ) );
		return new WP_Error( 'cordwp_option_refused', $msg, array( 'status' => $denied ? 403 : 400 ) );
	}
}
