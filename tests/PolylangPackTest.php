<?php
/**
 * Polylang pack.
 *
 * @package CordWP
 */

namespace CordWP\Tests;

use CordWP\Packs\PolylangPack;

/**
 * @group packs
 * @covers \CordWP\Packs\PolylangPack
 */
final class PolylangPackTest extends PackTestCase {

	protected function pack_id(): string {
		return 'polylang';
	}

	public function set_up(): void {
		parent::set_up();
		if ( ! CORDWP_TESTS_PACK_PLUGINS ) {
			return;
		}
		// Test setup only: Polylang's model creates the languages, as its settings screen does.
		$model = PLL()->model;
		foreach ( array( 'en_US', 'fr_FR', 'de_DE' ) as $locale ) {
			if ( ! $model->languages->get( substr( $locale, 0, 2 ) ) ) {
				$model->languages->add(
					array(
						'locale'         => $locale,
						'no_default_cat' => true,
					)
				);
			}
		}
		$model->clean_languages_cache();
	}

	public function tear_down(): void {
		parent::tear_down();
		if ( CORDWP_TESTS_PACK_PLUGINS ) {
			PLL()->model->clean_languages_cache();
		}
	}

	private function post_in( string $lang, array $args = array() ): int {
		$id = self::factory()->post->create( $args );
		pll_set_post_language( $id, $lang );
		return $id;
	}

	public function test_list_languages(): void {
		$this->need_plugin();
		$this->login( 'editor' );
		$result = $this->run_ability( 'cordwp/polylang-list-languages' );
		$this->assertEqualsCanonicalizing( array( 'en', 'fr', 'de' ), array_column( $result['languages'], 'slug' ) );
		$this->assertContains( 'post', $result['translated_post_types'] );
	}

	public function test_set_language_with_undo(): void {
		$this->need_plugin();
		$this->login( 'editor' );
		$post = self::factory()->post->create();
		wp_delete_object_term_relationships( $post, 'language' );

		$preview = $this->run_ability(
			'cordwp/polylang-set-language',
			array(
				'id'       => $post,
				'language' => 'fr',
				'dry_run'  => true,
			)
		);
		$this->assertSame( 'fr', $preview['changed']['language']['after'] );
		$this->assertSame( '', PolylangPack::post_language( $post ) );

		$result = $this->run_ability(
			'cordwp/polylang-set-language',
			array(
				'id'       => $post,
				'language' => 'fr',
			)
		);
		$this->assertIsArray( $result, is_wp_error( $result ) ? $result->get_error_message() : '' );
		$this->assertSame( 'fr', PolylangPack::post_language( $post ) );

		$this->assertErrorCode(
			'cordwp_bad_language',
			$this->run_ability(
				'cordwp/polylang-set-language',
				array(
					'id'       => $post,
					'language' => 'xx',
				)
			)
		);

		$undo = $this->undo( $result['change_id'] );
		$this->assertIsArray( $undo, is_wp_error( $undo ) ? $undo->get_error_message() : '' );
		$this->assertSame( '', PolylangPack::post_language( $post ) );
	}

	public function test_translations_of_other_people_show_only_their_id(): void {
		$this->need_plugin();
		$me = $this->login( 'author' );
		$en = $this->post_in(
			'en',
			array(
				'post_author' => $me,
				'post_status' => 'publish',
				'post_title'  => 'My English post',
			)
		);
		$de = $this->post_in(
			'de',
			array(
				'post_author' => self::factory()->user->create( array( 'role' => 'editor' ) ),
				'post_status' => 'draft',
				'post_title'  => 'Secret German draft',
			)
		);
		pll_save_post_translations(
			array(
				'en' => $en,
				'de' => $de,
			)
		);
		$result = $this->run_ability( 'cordwp/polylang-get-translations', array( 'id' => $en ) );
		$this->assertIsArray( $result, is_wp_error( $result ) ? $result->get_error_message() : '' );
		$translations = (array) $result['translations'];
		$this->assertSame( 'My English post', $translations['en']['title'] );
		$this->assertSame( $de, $translations['de']['id'] );
		$this->assertSame( '', $translations['de']['title'] );
		$this->assertFalse( $translations['de']['readable'] );
		$this->assertStringNotContainsString( 'Secret', (string) wp_json_encode( $result ) );
	}

	public function test_link_translations_and_undo_restores_old_groups(): void {
		$this->need_plugin();
		$this->login( 'editor' );
		$en = $this->post_in( 'en' );
		$de = $this->post_in( 'de' );
		$fr = $this->post_in( 'fr' );
		pll_save_post_translations(
			array(
				'en' => $en,
				'de' => $de,
			)
		);

		$this->assertErrorCode(
			'cordwp_language_mismatch',
			$this->run_ability(
				'cordwp/polylang-link-translations',
				array(
					'translations' => array(
						'de' => $en,
						'fr' => $fr,
					),
				)
			)
		);

		$preview = $this->run_ability(
			'cordwp/polylang-link-translations',
			array(
				'translations' => array(
					'en' => $en,
					'fr' => $fr,
				),
				'dry_run'      => true,
			)
		);
		$this->assertSame( array( $de ), $preview['unlinked'] );

		$result = $this->run_ability(
			'cordwp/polylang-link-translations',
			array(
				'translations' => array(
					'en' => $en,
					'fr' => $fr,
				),
			)
		);
		$this->assertIsArray( $result, is_wp_error( $result ) ? $result->get_error_message() : '' );
		$this->assertSame(
			array(
				'en' => $en,
				'fr' => $fr,
			),
			PolylangPack::group( $fr )
		);
		$this->assertSame( array( 'de' => $de ), PolylangPack::group( $de ) );

		$undo = $this->undo( $result['change_id'] );
		$this->assertIsArray( $undo, is_wp_error( $undo ) ? $undo->get_error_message() : '' );
		$this->assertSame(
			array(
				'de' => $de,
				'en' => $en,
			),
			PolylangPack::group( $en )
		);
		$this->assertSame( array( 'fr' => $fr ), PolylangPack::group( $fr ) );
	}

	public function test_create_translation_draft_with_undo(): void {
		$this->need_plugin();
		$this->login( 'editor' );
		$source = $this->post_in(
			'en',
			array(
				'post_title'   => 'Hello',
				'post_content' => '<!-- wp:paragraph --><p>Hi there</p><!-- /wp:paragraph -->',
				'post_status'  => 'publish',
			)
		);

		$result = $this->run_ability(
			'cordwp/polylang-create-translation',
			array(
				'id'       => $source,
				'language' => 'fr',
			)
		);
		$this->assertIsArray( $result, is_wp_error( $result ) ? $result->get_error_message() : '' );
		$copy = get_post( $result['id'] );
		$this->assertSame( 'draft', $copy->post_status );
		$this->assertSame( 'Hello', $copy->post_title );
		$this->assertStringContainsString( 'Hi there', $copy->post_content );
		$this->assertSame( 'fr', PolylangPack::post_language( $copy->ID ) );
		$this->assertSame( $copy->ID, PolylangPack::group( $source )['fr'] );

		$this->assertErrorCode(
			'cordwp_translation_exists',
			$this->run_ability(
				'cordwp/polylang-create-translation',
				array(
					'id'       => $source,
					'language' => 'fr',
				)
			)
		);

		$undo = $this->undo( $result['change_id'] );
		$this->assertIsArray( $undo, is_wp_error( $undo ) ? $undo->get_error_message() : '' );
		$this->assertSame( 'trash', get_post_status( $copy->ID ) );
		$this->assertSame( array( 'en' => $source ), PolylangPack::group( $source ) );
	}

	public function test_permission_denied(): void {
		// Refused calls carry their reason as a WP_Error, which WP_Ability::execute() reports as incorrect usage.
		$this->setExpectedIncorrectUsage( 'WP_Ability::execute' );
		$this->need_plugin();
		$a = $this->post_in( 'en' );
		$b = $this->post_in( 'fr' );
		$this->login( 'author' );
		$this->assertWPError(
			$this->run_ability(
				'cordwp/polylang-link-translations',
				array(
					'translations' => array(
						'en' => $a,
						'fr' => $b,
					),
				)
			)
		);
		$this->login( 'subscriber' );
		$this->assertWPError( $this->run_ability( 'cordwp/polylang-list-languages' ) );
	}

	public function test_undo_refuses_without_polylang(): void {
		if ( CORDWP_TESTS_PACK_PLUGINS ) {
			$this->markTestSkipped( 'Runs only without the pack plugins.' );
		}
		$this->login( 'administrator' );
		$post = self::factory()->post->create();
		$this->assert_type_refuses_without_plugin( PolylangPack::TYPE_GROUP, (string) $post );
		$this->assert_type_refuses_without_plugin( PolylangPack::TYPE_LANGUAGE, (string) $post );
	}
}
