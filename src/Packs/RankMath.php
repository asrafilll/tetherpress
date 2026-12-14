<?php
/**
 * Rank Math pack: per-post SEO fields and the SEO score.
 *
 * Uses Rank Math's documented post meta keys (prefix `rank_math_`).
 *
 * @package TetherPress
 */

declare(strict_types=1);

namespace TetherPress\Packs;

use WP_Error;

/**
 * Rank Math SEO.
 */
final class RankMath extends BasePack {

	/** Robots directives Rank Math stores per post. */
	public const ROBOTS = array( 'index', 'noindex', 'nofollow', 'noarchive', 'noimageindex', 'nosnippet' );

	public function id(): string {
		return 'rankmath';
	}

	public function label(): string {
		return 'Rank Math SEO';
	}

	public function description(): string {
		return __( 'Read and change Rank Math titles, descriptions, focus keywords, robots settings and social previews.', 'tetherpress' );
	}

	public function detect(): bool {
		return defined( 'RANK_MATH_VERSION' ) || class_exists( '\RankMath' );
	}

	protected function definitions(): array {
		$fields = array(
			'id'                  => Support::id_property(),
			'title'               => array(
				'type'        => 'string',
				'description' => 'SEO title. Rank Math variables like %title% %sep% %sitename% work. Empty clears it.',
			),
			'description'         => array( 'type' => 'string' ),
			'focus_keyword'       => array(
				'type'        => 'string',
				'description' => 'Focus keyword. Several keywords: separate with commas; the first is the main one.',
			),
			'robots'              => array(
				'type'        => 'array',
				'items'       => array(
					'type' => 'string',
					'enum' => self::ROBOTS,
				),
				'description' => 'Robots directives, like ["noindex","nofollow"]. An empty list uses the site default.',
			),
			'canonical'           => array(
				'type'        => 'string',
				'description' => 'Canonical URL, empty for the default.',
			),
			'og_title'            => array( 'type' => 'string' ),
			'og_description'      => array( 'type' => 'string' ),
			'og_image_id'         => array(
				'type'        => 'integer',
				'minimum'     => 0,
				'description' => 'Media library image id for Facebook and other social previews. 0 clears it.',
			),
			'twitter_title'       => array(
				'type'        => 'string',
				'description' => 'Setting a Twitter/X field stops Rank Math copying the Facebook fields for Twitter/X.',
			),
			'twitter_description' => array( 'type' => 'string' ),
			'primary_category'    => array(
				'type'        => 'integer',
				'minimum'     => 0,
				'description' => 'Category id. Must be one of the post\'s categories. 0 clears it.',
			),
			'dry_run'             => Support::dry_run_property(),
		);

		return array(
			'get-seo'    => array(
				'label'       => __( 'Get Rank Math SEO fields', 'tetherpress' ),
				'description' => __( 'Rank Math fields of one post (title, description, focus keyword, robots, canonical, social, primary category) with its SEO score.', 'tetherpress' ),
				'input'       => Support::schema( array( 'id' => Support::id_property() ), array( 'id' ) ),
				'execute'     => array( $this, 'get' ),
				'permission'  => array( Support::class, 'can_edit_post' ),
				'annotations' => array(
					'readonly'   => true,
					'idempotent' => true,
				),
			),
			'update-seo' => array(
				'label'       => __( 'Update Rank Math SEO fields', 'tetherpress' ),
				'description' => __( 'Change Rank Math fields of one post. Only fields you pass change. Returns a diff and a change_id for tetherpress/undo.', 'tetherpress' ),
				'input'       => Support::schema( $fields, array( 'id' ) ),
				'execute'     => array( $this, 'update' ),
				'permission'  => array( Support::class, 'can_edit_post' ),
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
		$twitter = static function ( string $key ): array {
			$spec          = MetaFields::text( $key );
			$spec['keys']  = array( $key, 'rank_math_twitter_use_facebook' );
			$inner         = $spec['write'];
			$spec['write'] = static function ( $value, array $pending, int $post_id ) use ( $inner ): array {
				$out = $inner( $value, $pending, $post_id );
				if ( '' !== Support::text( $value ) ) {
					$out['rank_math_twitter_use_facebook'] = 'off';
				}
				return $out;
			};
			return $spec;
		};

		return array(
			'title'               => MetaFields::text( 'rank_math_title' ),
			'description'         => MetaFields::text( 'rank_math_description' ),
			'focus_keyword'       => array(
				'keys'  => array( 'rank_math_focus_keyword' ),
				'read'  => static fn( array $s ): string => is_scalar( $s['rank_math_focus_keyword'] ?? null ) ? (string) $s['rank_math_focus_keyword'] : '',
				'write' => static function ( $value ): array {
					$parts = array_filter( array_map( 'trim', explode( ',', Support::text( $value ) ) ), static fn( string $k ): bool => '' !== $k );
					return array( 'rank_math_focus_keyword' => $parts ? implode( ',', $parts ) : null );
				},
			),
			'robots'              => array(
				'keys'  => array( 'rank_math_robots' ),
				'read'  => static fn( array $s ): array => is_array( $s['rank_math_robots'] ?? null ) ? array_values( array_map( 'strval', $s['rank_math_robots'] ) ) : array(),
				'write' => static function ( $value ) {
					$list = array_values( array_unique( array_map( 'strval', (array) $value ) ) );
					$bad  = array_diff( $list, self::ROBOTS );
					if ( $bad ) {
						/* translators: %s: list of directives. */
						return Support::error( 'tetherpress_bad_value', sprintf( __( 'Unknown robots directives: %s.', 'tetherpress' ), implode( ', ', $bad ) ) );
					}
					if ( in_array( 'index', $list, true ) && in_array( 'noindex', $list, true ) ) {
						return Support::error( 'tetherpress_bad_value', __( 'Pass index or noindex, not both.', 'tetherpress' ) );
					}
					return array( 'rank_math_robots' => $list ? $list : null );
				},
			),
			'canonical'           => MetaFields::url( 'rank_math_canonical_url', 'canonical' ),
			'og_title'            => MetaFields::text( 'rank_math_facebook_title' ),
			'og_description'      => MetaFields::text( 'rank_math_facebook_description' ),
			'og_image_id'         => MetaFields::image( 'rank_math_facebook_image_id', 'rank_math_facebook_image', 'og_image_id' ),
			'twitter_title'       => $twitter( 'rank_math_twitter_title' ),
			'twitter_description' => $twitter( 'rank_math_twitter_description' ),
			'primary_category'    => MetaFields::primary_category( 'rank_math_primary_category' ),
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
		$score = (int) get_post_meta( $post->ID, 'rank_math_seo_score', true );
		return array(
			'id'        => $post->ID,
			'title'     => $post->post_title,
			'seo'       => MetaFields::read( $post->ID, self::specs() ),
			'seo_score' => array(
				'score'  => $score,
				// Rank Math colours: 80+ green, 50–79 orange, below 50 red; 0 = not analysed yet.
				'rating' => $score <= 0 ? 'not analysed' : ( $score >= 80 ? 'good' : ( $score >= 50 ? 'ok' : 'needs improvement' ) ),
			),
			'note'      => 'The score is saved when someone edits the post in the WordPress editor with Rank Math loaded; it does not update when fields change here.',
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
