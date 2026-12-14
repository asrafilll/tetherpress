<?php
/**
 * Yoast SEO pack: per-post SEO fields, scores and the site title separator.
 *
 * Uses Yoast's documented post meta keys (prefix `_yoast_wpseo_`) and the
 * `wpseo_titles` option through WPSEO_Options when it is available.
 *
 * @package TetherPress
 */

declare(strict_types=1);

namespace TetherPress\Packs;

use TetherPress\ChangeSet;
use TetherPress\Journal;
use WP_Error;

/**
 * Yoast SEO.
 */
final class Yoast extends BasePack {

	private const PREFIX = '_yoast_wpseo_';

	public function id(): string {
		return 'yoast';
	}

	public function label(): string {
		return 'Yoast SEO';
	}

	public function description(): string {
		return __( 'Read and change Yoast SEO titles, descriptions, focus keyphrases, social previews and robots settings.', 'tetherpress' );
	}

	public function detect(): bool {
		return defined( 'WPSEO_VERSION' );
	}

	protected function definitions(): array {
		$fields = array(
			'id'                  => Support::id_property(),
			'title'               => array(
				'type'        => 'string',
				'description' => 'SEO title. Yoast variables like %%title%% %%sep%% %%sitename%% work. Empty clears it.',
			),
			'description'         => array(
				'type'        => 'string',
				'description' => 'Meta description. Empty clears it.',
			),
			'focus_keyphrase'     => array( 'type' => 'string' ),
			'canonical'           => array(
				'type'        => 'string',
				'description' => 'Canonical URL, empty for the default.',
			),
			'noindex'             => array(
				'type'        => array( 'boolean', 'null' ),
				'description' => 'true hides the page from search engines, false shows it, null uses the site default.',
			),
			'nofollow'            => array(
				'type'        => 'boolean',
				'description' => 'true asks search engines not to follow links on the page.',
			),
			'og_title'            => array( 'type' => 'string' ),
			'og_description'      => array( 'type' => 'string' ),
			'og_image_id'         => array(
				'type'        => 'integer',
				'minimum'     => 0,
				'description' => 'Media library image id for Facebook and other social previews. 0 clears it.',
			),
			'twitter_title'       => array( 'type' => 'string' ),
			'twitter_description' => array( 'type' => 'string' ),
			'twitter_image_id'    => array(
				'type'    => 'integer',
				'minimum' => 0,
			),
			'primary_category'    => array(
				'type'        => 'integer',
				'minimum'     => 0,
				'description' => 'Category id. Must be one of the post\'s categories. 0 clears it.',
			),
			'dry_run'             => Support::dry_run_property(),
		);

		return array(
			'get-seo'              => array(
				'label'       => __( 'Get Yoast SEO fields', 'tetherpress' ),
				'description' => __( 'Yoast SEO fields of one post (title, description, focus keyphrase, robots, canonical, social, primary category) with its SEO and readability scores.', 'tetherpress' ),
				'input'       => Support::schema( array( 'id' => Support::id_property() ), array( 'id' ) ),
				'execute'     => array( $this, 'get' ),
				'permission'  => array( Support::class, 'can_edit_post' ),
				'annotations' => array(
					'readonly'   => true,
					'idempotent' => true,
				),
			),
			'update-seo'           => array(
				'label'       => __( 'Update Yoast SEO fields', 'tetherpress' ),
				'description' => __( 'Change Yoast SEO fields of one post. Only fields you pass change. Returns a diff and a change_id for tetherpress/undo.', 'tetherpress' ),
				'input'       => Support::schema( $fields, array( 'id' ) ),
				'execute'     => array( $this, 'update' ),
				'permission'  => array( Support::class, 'can_edit_post' ),
				'annotations' => array( 'idempotent' => true ),
			),
			'get-site-settings'    => array(
				'label'       => __( 'Get Yoast SEO site settings', 'tetherpress' ),
				'description' => __( 'The title separator Yoast uses in SEO titles, and the separators you can choose.', 'tetherpress' ),
				'input'       => Support::schema( array() ),
				'execute'     => array( $this, 'get_site' ),
				'permission'  => static fn(): bool => current_user_can( 'manage_options' ),
				'annotations' => array(
					'readonly'   => true,
					'idempotent' => true,
				),
			),
			'update-site-settings' => array(
				'label'       => __( 'Update Yoast SEO site settings', 'tetherpress' ),
				'description' => __( 'Change the title separator (%%sep%%) used in SEO titles across the site. Returns a change_id for tetherpress/undo.', 'tetherpress' ),
				'input'       => Support::schema(
					array(
						'separator' => array(
							'type'        => 'string',
							'description' => 'Separator id from tetherpress/yoast-get-site-settings, like sc-dash or sc-pipe.',
						),
						'dry_run'   => Support::dry_run_property(),
					),
					array( 'separator' )
				),
				'execute'     => array( $this, 'update_site' ),
				'permission'  => static fn(): bool => current_user_can( 'manage_options' ),
				'annotations' => array( 'idempotent' => true ),
			),
		);
	}

	/**
	 * Field specs: input name => meta keys and conversions.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	public static function specs(): array {
		$p        = self::PREFIX;
		$noindex  = $p . 'meta-robots-noindex';
		$nofollow = $p . 'meta-robots-nofollow';

		$canonical             = MetaFields::url( $p . 'canonical', 'canonical' );
		$canonical['advanced'] = true;

		return array(
			'title'               => MetaFields::text( $p . 'title' ),
			'description'         => MetaFields::text( $p . 'metadesc' ),
			'focus_keyphrase'     => MetaFields::text( $p . 'focuskw' ),
			'canonical'           => $canonical,
			// Yoast: '1' = noindex, '2' = index, '0' or nothing = the content type's default.
			'noindex'             => array(
				'keys'     => array( $noindex ),
				'advanced' => true,
				'read'     => static function ( array $s ) use ( $noindex ): ?bool {
					$v = is_scalar( $s[ $noindex ] ?? null ) ? (string) $s[ $noindex ] : '';
					return '1' === $v ? true : ( '2' === $v ? false : null );
				},
				'write'    => static fn( $value ): array => array( $noindex => null === $value ? null : ( $value ? '1' : '2' ) ),
			),
			'nofollow'            => array(
				'keys'     => array( $nofollow ),
				'advanced' => true,
				'read'     => static fn( array $s ): bool => '1' === ( is_scalar( $s[ $nofollow ] ?? null ) ? (string) $s[ $nofollow ] : '' ),
				'write'    => static fn( $value ): array => array( $nofollow => $value ? '1' : null ),
			),
			'og_title'            => MetaFields::text( $p . 'opengraph-title' ),
			'og_description'      => MetaFields::text( $p . 'opengraph-description' ),
			'og_image_id'         => MetaFields::image( $p . 'opengraph-image-id', $p . 'opengraph-image', 'og_image_id' ),
			'twitter_title'       => MetaFields::text( $p . 'twitter-title' ),
			'twitter_description' => MetaFields::text( $p . 'twitter-description' ),
			'twitter_image_id'    => MetaFields::image( $p . 'twitter-image-id', $p . 'twitter-image', 'twitter_image_id' ),
			'primary_category'    => MetaFields::primary_category( $p . 'primary_category' ),
		);
	}

	/**
	 * Yoast keeps robots and canonical ("advanced" fields) for editors and administrators unless the site allows everyone.
	 */
	public static function can_edit_advanced(): bool {
		if ( current_user_can( 'manage_options' ) || current_user_can( 'wpseo_manage_options' ) || current_user_can( 'wpseo_edit_advanced_metadata' ) ) {
			return true;
		}
		// @phpstan-ignore function.alreadyNarrowedType (Guard against Yoast versions without this API.)
		if ( class_exists( '\WPSEO_Options' ) && method_exists( '\WPSEO_Options', 'get' ) ) {
			return ! \WPSEO_Options::get( 'disableadvanced_meta', true );
		}
		return false;
	}

	/**
	 * Yoast's score as a word: Yoast rates 71+ good, 41–70 ok, 1–40 needs work, 0 not analysed yet.
	 *
	 * @return array{score: int, rating: string}
	 */
	private static function score( int $post_id, string $key ): array {
		$score = (int) get_post_meta( $post_id, self::PREFIX . $key, true );
		if ( $score <= 0 ) {
			$rating = 'not analysed';
		} elseif ( $score <= 40 ) {
			$rating = 'needs improvement';
		} elseif ( $score <= 70 ) {
			$rating = 'ok';
		} else {
			$rating = 'good';
		}
		return array(
			'score'  => $score,
			'rating' => $rating,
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
			'id'          => $post->ID,
			'title'       => $post->post_title,
			'seo'         => MetaFields::read( $post->ID, self::specs() ),
			'seo_score'   => self::score( $post->ID, 'linkdex' ),
			'readability' => self::score( $post->ID, 'content_score' ),
			'note'        => 'Scores are saved when someone edits the post in the WordPress editor with Yoast loaded; they do not update when fields change here.',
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
		return MetaFields::update( $this->name( 'update-seo' ), $post->ID, self::specs(), $input, array( self::class, 'can_edit_advanced' ) );
	}

	/**
	 * Separator ids Yoast accepts, with the character each one shows.
	 *
	 * @return array<string, string>|null Null when Yoast's options API is missing.
	 */
	private static function separators(): ?array {
		// @phpstan-ignore function.alreadyNarrowedType (Guard against Yoast versions without this API.)
		if ( ! class_exists( '\WPSEO_Option_Titles' ) || ! method_exists( '\WPSEO_Option_Titles', 'get_instance' ) ) {
			return null;
		}
		$instance = \WPSEO_Option_Titles::get_instance();
		if ( ! is_object( $instance ) || ! method_exists( $instance, 'get_separator_options' ) ) {
			return null;
		}
		$list = $instance->get_separator_options();
		return is_array( $list ) ? array_map( static fn( $v ): string => html_entity_decode( (string) $v, ENT_QUOTES, 'UTF-8' ), $list ) : null;
	}

	private static function current_separator(): string {
		return class_exists( '\WPSEO_Options' ) ? (string) \WPSEO_Options::get( 'separator', 'sc-dash' ) : '';
	}

	/** @return array<string, mixed>|WP_Error */
	public function get_site() {
		$choices = self::separators();
		if ( null === $choices || ! class_exists( '\WPSEO_Options' ) ) {
			return Support::unavailable( $this->label() );
		}
		$current = self::current_separator();
		return array(
			'separator'           => $current,
			'separator_character' => $choices[ $current ] ?? '',
			'choices'             => $choices,
		);
	}

	/**
	 * @param array<string, mixed> $input Input.
	 * @return array<string, mixed>|WP_Error
	 */
	public function update_site( array $input ) {
		$choices = self::separators();
		// @phpstan-ignore function.alreadyNarrowedType (Guard against Yoast versions without this API.)
		if ( null === $choices || ! class_exists( '\WPSEO_Options' ) || ! method_exists( '\WPSEO_Options', 'set' ) ) {
			return Support::unavailable( $this->label() );
		}
		$new = (string) $input['separator'];
		if ( ! isset( $choices[ $new ] ) ) {
			/* translators: %s: list of separator ids. */
			return Support::error( 'tetherpress_bad_value', sprintf( __( 'Unknown separator. Choose one of: %s.', 'tetherpress' ), implode( ', ', array_keys( $choices ) ) ) );
		}
		$old  = self::current_separator();
		$diff = array(
			'separator' => array(
				'before' => $old,
				'after'  => $new,
			),
		);
		if ( $old === $new ) {
			return array(
				'dry_run' => ! empty( $input['dry_run'] ),
				'changed' => array(),
				'message' => 'Nothing to change: that separator is already set.',
			);
		}
		if ( ! empty( $input['dry_run'] ) ) {
			return array(
				'dry_run' => true,
				'changed' => $diff,
			);
		}
		return Journal::write(
			$this->name( 'update-site-settings' ),
			static function ( ChangeSet $cs ) use ( $new, $diff ) {
				$cs->option_before( 'wpseo_titles' );
				\WPSEO_Options::set( 'separator', $new );
				$saved = self::current_separator();
				if ( $saved !== $new ) {
					return Support::error( 'tetherpress_write_failed', __( 'Yoast did not save the separator.', 'tetherpress' ), 500 );
				}
				return array(
					'dry_run'   => false,
					'changed'   => $diff,
					'separator' => $saved,
				);
			}
		);
	}
}
