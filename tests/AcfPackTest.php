<?php
/**
 * ACF pack.
 *
 * @package TetherPress
 */

namespace TetherPress\Tests;

use TetherPress\Packs\Acf;

/**
 * @group packs
 * @covers \TetherPress\Packs\Acf
 */
final class AcfPackTest extends PackTestCase {

	protected function pack_id(): string {
		return 'acf';
	}

	public function set_up(): void {
		parent::set_up();
		if ( ! TETHERPRESS_TESTS_PACK_PLUGINS || ! function_exists( 'acf_add_local_field_group' ) ) {
			return;
		}
		acf_add_local_field_group(
			array(
				'key'      => 'group_tp_test',
				'title'    => 'Test fields',
				'fields'   => array(
					array(
						'key'       => 'field_tp_subtitle',
						'name'      => 'subtitle',
						'label'     => 'Subtitle',
						'type'      => 'text',
						'maxlength' => 20,
					),
					array(
						'key'   => 'field_tp_rating',
						'name'  => 'rating',
						'label' => 'Rating',
						'type'  => 'number',
						'min'   => 0,
						'max'   => 10,
					),
					array(
						'key'     => 'field_tp_color',
						'name'    => 'color',
						'label'   => 'Color',
						'type'    => 'select',
						'choices' => array(
							'red'  => 'Red',
							'blue' => 'Blue',
						),
					),
					array(
						'key'   => 'field_tp_featured',
						'name'  => 'featured',
						'label' => 'Featured',
						'type'  => 'true_false',
					),
					array(
						'key'   => 'field_tp_photo',
						'name'  => 'photo',
						'label' => 'Photo',
						'type'  => 'image',
					),
					array(
						'key'   => 'field_tp_site',
						'name'  => 'site',
						'label' => 'Site',
						'type'  => 'url',
					),
					array(
						'key'   => 'field_tp_contact',
						'name'  => 'contact',
						'label' => 'Contact',
						'type'  => 'email',
					),
					array(
						'key'   => 'field_tp_day',
						'name'  => 'day',
						'label' => 'Day',
						'type'  => 'date_picker',
					),
					array(
						'key'        => 'field_tp_box',
						'name'       => 'box',
						'label'      => 'Box',
						'type'       => 'group',
						'sub_fields' => array(
							array(
								'key'   => 'field_tp_box_note',
								'name'  => 'note',
								'label' => 'Note',
								'type'  => 'text',
							),
						),
					),
				),
				'location' => array(
					array(
						array(
							'param'    => 'post_type',
							'operator' => '==',
							'value'    => 'post',
						),
					),
				),
			)
		);
	}

	public function test_list_and_get_fields(): void {
		$this->need_plugin();
		$this->login( 'editor' );
		$post = self::factory()->post->create();
		update_field( 'field_tp_box', array( 'field_tp_box_note' => 'inside' ), $post );

		$list   = $this->run_ability( 'tetherpress/acf-list-fields', array( 'post_type' => 'post' ) );
		$fields = array_column( $list['groups'][0]['fields'], null, 'name' );
		$this->assertSame( 'number', $fields['rating']['type'] );
		$this->assertSame( array( 'red' => 'Red', 'blue' => 'Blue' ), $fields['color']['choices'] ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound
		$this->assertFalse( $fields['box']['writable'] );

		$get = $this->run_ability(
			'tetherpress/acf-get-fields',
			array(
				'id'     => $post,
				'fields' => array( 'box' ),
			)
		);
		$this->assertSame( array( 'note' => 'inside' ), $get['values']->box['value'] );
		$this->assertErrorCode(
			'tetherpress_unknown_field',
			$this->run_ability(
				'tetherpress/acf-get-fields',
				array(
					'id'     => $post,
					'fields' => array( 'nope' ),
				)
			)
		);
	}

	public function test_update_with_validation_and_undo(): void {
		$this->need_plugin();
		$this->login( 'editor' );
		$post = self::factory()->post->create();
		$img  = $this->image();
		update_field( 'field_tp_subtitle', 'Original', $post );
		$raw_before = $this->raw_meta( $post, 'subtitle' );

		$values = array(
			'subtitle'       => 'New subtitle',
			'rating'         => 7,
			'color'          => 'Blue',
			'featured'       => true,
			'field_tp_photo' => $img,
			'site'           => 'https://example.com',
			'contact'        => 'me@example.com',
			'day'            => '2026-12-31',
		);
		$result = $this->run_ability(
			'tetherpress/acf-update-fields',
			array(
				'id'     => $post,
				'values' => $values,
			)
		);
		$this->assertIsArray( $result, is_wp_error( $result ) ? $result->get_error_message() : '' );
		$this->assertSame( 'New subtitle', get_field( 'subtitle', $post, false ) );
		$this->assertSame( 'blue', $result['saved']['color'] );
		$this->assertSame( '1', $result['saved']['featured'] );
		$this->assertSame( '20261231', $result['saved']['day'] );
		$this->assertSame( array( 'field_tp_rating' ), $this->raw_meta( $post, '_rating' ) );
		$this->assertArrayNotHasKey( 'adjusted', $result );

		$undo = $this->undo( $result['change_id'] );
		$this->assertIsArray( $undo, is_wp_error( $undo ) ? $undo->get_error_message() : '' );
		$this->assertSame( $raw_before, $this->raw_meta( $post, 'subtitle' ) );
		$this->assertSame( array(), $this->raw_meta( $post, 'rating' ) );
		$this->assertSame( array(), $this->raw_meta( $post, '_rating' ) );
	}

	/**
	 * @dataProvider bad_values
	 */
	public function test_type_checks( string $field, $value, string $code ): void {
		$this->need_plugin();
		$this->login( 'editor' );
		$post = self::factory()->post->create();
		$this->assertErrorCode(
			$code,
			$this->run_ability(
				'tetherpress/acf-update-fields',
				array(
					'id'     => $post,
					'values' => array( $field => $value ),
				)
			)
		);
	}

	/** @return array<string, array{0: string, 1: mixed, 2: string}> */
	public function bad_values(): array {
		return array(
			'text too long'     => array( 'subtitle', str_repeat( 'x', 21 ), 'tetherpress_bad_value' ),
			'not a number'      => array( 'rating', 'ten', 'tetherpress_bad_value' ),
			'above max'         => array( 'rating', 11, 'tetherpress_bad_value' ),
			'unknown choice'    => array( 'color', 'green', 'tetherpress_bad_value' ),
			'not a boolean'     => array( 'featured', 'yes', 'tetherpress_bad_value' ),
			'not an image'      => array( 'photo', 999999, 'tetherpress_bad_image' ),
			'bad url'           => array( 'site', 'nope', 'tetherpress_bad_url' ),
			'bad email'         => array( 'contact', 'nope', 'tetherpress_bad_value' ),
			'bad date'          => array( 'day', '2026-02-30', 'tetherpress_bad_value' ),
			'group not written' => array( 'box', array( 'note' => 'x' ), 'tetherpress_not_supported' ),
			'unknown field'     => array( 'nope', 'x', 'tetherpress_unknown_field' ),
		);
	}

	public function test_permission_denied(): void {
		// Refused calls carry their reason as a WP_Error, which WP_Ability::execute() reports as incorrect usage.
		$this->setExpectedIncorrectUsage( 'WP_Ability::execute' );
		$this->need_plugin();
		$post = self::factory()->post->create();
		$this->login( 'author' );
		$this->assertWPError(
			$this->run_ability(
				'tetherpress/acf-update-fields',
				array(
					'id'     => $post,
					'values' => array( 'subtitle' => 'x' ),
				)
			)
		);
	}

	public function test_validate_is_pure(): void {
		$field = array(
			'name'    => 'n',
			'type'    => 'checkbox',
			'choices' => array( 'a' => 'A', 'b' => 'B' ), // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound
		);
		$this->assertSame( array( 'a', 'b' ), Acf::validate( $field, array( 'A', 'b' ) ) );
	}
}
