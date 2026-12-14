<?php
/**
 * ACF pack: field groups, field values and validated updates through ACF's functions.
 *
 * Values are read with get_field( $key, $post_id, false ) (the stored value, not
 * formatted) and written with update_field( $key, $value, $post_id ). Undo records
 * the field's meta row and its `_name` reference row.
 *
 * @package TetherPress
 */

declare(strict_types=1);

namespace TetherPress\Packs;

use TetherPress\ChangeSet;
use TetherPress\Journal;
use WP_Error;

/**
 * Advanced Custom Fields.
 */
final class Acf extends BasePack {

	/** Field types that can be written, with how they are checked. */
	public const WRITABLE = array( 'text', 'textarea', 'wysiwyg', 'number', 'range', 'email', 'url', 'select', 'radio', 'button_group', 'checkbox', 'true_false', 'image', 'date_picker' );

	/** Field types whose value is read with sub fields mapped to names. */
	private const NESTED = array( 'group', 'repeater', 'flexible_content' );

	private const API = array( 'acf_get_field_groups', 'acf_get_fields', 'acf_get_field', 'get_field', 'update_field' );

	public function id(): string {
		return 'acf';
	}

	public function label(): string {
		return 'Advanced Custom Fields';
	}

	public function description(): string {
		return __( 'See which custom fields a post has, read their values and change them with type checks.', 'tetherpress' );
	}

	public function detect(): bool {
		return self::available();
	}

	public static function available(): bool {
		foreach ( self::API as $function ) {
			if ( ! function_exists( $function ) ) {
				return false;
			}
		}
		return true;
	}

	protected function definitions(): array {
		$id = Support::id_property();
		return array(
			'list-fields'   => array(
				'label'       => __( 'List custom fields', 'tetherpress' ),
				'description' => __( 'ACF field groups and fields (key, name, label, type, choices) for a post, or for a content type.', 'tetherpress' ),
				'input'       => Support::schema(
					array(
						'id'        => $id,
						'post_type' => array(
							'type'        => 'string',
							'description' => 'Content type, when there is no post yet.',
						),
					)
				),
				'execute'     => array( $this, 'list_fields' ),
				'permission'  => static function ( $input = array() ): bool {
					$post_id = is_array( $input ) ? (int) ( $input['id'] ?? 0 ) : 0;
					return $post_id ? current_user_can( 'edit_post', $post_id ) : current_user_can( 'edit_posts' );
				},
				'annotations' => array(
					'readonly'   => true,
					'idempotent' => true,
				),
			),
			'get-fields'    => array(
				'label'       => __( 'Get custom field values', 'tetherpress' ),
				'description' => __( 'Stored ACF values of a post (images as ids, dates as Ymd). Repeater, group and flexible content come back with sub field names.', 'tetherpress' ),
				'input'       => Support::schema(
					array(
						'id'     => $id,
						'fields' => array(
							'type'        => 'array',
							'items'       => array( 'type' => 'string' ),
							'description' => 'Field names or keys. Default: all fields of the post.',
						),
					),
					array( 'id' )
				),
				'execute'     => array( $this, 'get_fields' ),
				'permission'  => array( Support::class, 'can_edit_post' ),
				'annotations' => array(
					'readonly'   => true,
					'idempotent' => true,
				),
			),
			'update-fields' => array(
				'label'       => __( 'Update custom field values', 'tetherpress' ),
				'description' => __( 'Change ACF values of a post: {"values": {"field_name": value}}. Checks types (text, number, select, true/false, image id, url, email, date YYYY-MM-DD and more). Returns a diff and a change_id for tetherpress/undo.', 'tetherpress' ),
				'input'       => Support::schema(
					array(
						'id'      => $id,
						'values'  => array(
							'type'        => 'object',
							'description' => 'Field name or key => new value.',
						),
						'dry_run' => Support::dry_run_property(),
					),
					array( 'id', 'values' )
				),
				'execute'     => array( $this, 'update_fields' ),
				'permission'  => array( Support::class, 'can_edit_post' ),
				'annotations' => array( 'idempotent' => true ),
			),
		);
	}

	/* ------------------------------------------------------------ reading */

	/**
	 * Field groups (with their fields) for a post or a content type.
	 *
	 * @param array<string, mixed> $filter post_id or post_type.
	 * @return array<int, array<string, mixed>>
	 */
	private static function groups( array $filter ): array {
		$out = array();
		foreach ( (array) acf_get_field_groups( $filter ) as $group ) {
			if ( ! is_array( $group ) ) {
				continue;
			}
			$group['fields'] = (array) acf_get_fields( $group );
			$out[]           = $group;
		}
		return $out;
	}

	/**
	 * Top-level fields of a post, by name.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	private static function post_fields( int $post_id ): array {
		$out = array();
		foreach ( self::groups( array( 'post_id' => $post_id ) ) as $group ) {
			foreach ( $group['fields'] as $field ) {
				if ( is_array( $field ) && ! empty( $field['name'] ) ) {
					$out[ (string) $field['name'] ] = $field;
				}
			}
		}
		return $out;
	}

	/**
	 * A field of the post by name or key.
	 *
	 * @param array<string, array<string, mixed>> $fields Post fields by name.
	 * @return array<string, mixed>|null
	 */
	private static function find( array $fields, string $name_or_key ): ?array {
		if ( isset( $fields[ $name_or_key ] ) ) {
			return $fields[ $name_or_key ];
		}
		foreach ( $fields as $field ) {
			if ( ( $field['key'] ?? '' ) === $name_or_key ) {
				return $field;
			}
		}
		return null;
	}

	/**
	 * Field description for agents.
	 *
	 * @param array<string, mixed> $field ACF field.
	 * @return array<string, mixed>
	 */
	private static function describe( array $field ): array {
		$out = array(
			'key'      => (string) ( $field['key'] ?? '' ),
			'name'     => (string) ( $field['name'] ?? '' ),
			'label'    => (string) ( $field['label'] ?? '' ),
			'type'     => (string) ( $field['type'] ?? '' ),
			'required' => ! empty( $field['required'] ),
			'writable' => in_array( $field['type'] ?? '', self::WRITABLE, true ),
		);
		if ( ! empty( $field['instructions'] ) ) {
			$out['instructions'] = (string) $field['instructions'];
		}
		if ( ! empty( $field['choices'] ) && is_array( $field['choices'] ) ) {
			$out['choices']  = $field['choices'];
			$out['multiple'] = 'checkbox' === $field['type'] || ! empty( $field['multiple'] );
		}
		foreach ( array( 'min', 'max', 'maxlength' ) as $limit ) {
			if ( isset( $field[ $limit ] ) && '' !== $field[ $limit ] ) {
				$out[ $limit ] = $field[ $limit ];
			}
		}
		if ( ! empty( $field['sub_fields'] ) && is_array( $field['sub_fields'] ) ) {
			$out['sub_fields'] = array_map( array( self::class, 'describe' ), array_values( array_filter( $field['sub_fields'], 'is_array' ) ) );
		}
		if ( ! empty( $field['layouts'] ) && is_array( $field['layouts'] ) ) {
			$out['layouts'] = array();
			foreach ( $field['layouts'] as $layout ) {
				if ( is_array( $layout ) ) {
					$out['layouts'][] = array(
						'name'       => (string) ( $layout['name'] ?? '' ),
						'label'      => (string) ( $layout['label'] ?? '' ),
						'sub_fields' => array_map( array( self::class, 'describe' ), array_values( array_filter( (array) ( $layout['sub_fields'] ?? array() ), 'is_array' ) ) ),
					);
				}
			}
		}
		return $out;
	}

	/**
	 * Replaces sub field keys with names in nested values.
	 *
	 * @param array<string, mixed> $field ACF field.
	 * @param mixed                $value Raw value.
	 * @return mixed
	 */
	private static function named( array $field, $value ) {
		if ( ! is_array( $value ) || ! in_array( $field['type'] ?? '', self::NESTED, true ) ) {
			return $value;
		}
		$by_key  = static function ( array $subs ): array {
			$out = array();
			foreach ( $subs as $sub ) {
				if ( is_array( $sub ) && isset( $sub['key'] ) ) {
					$out[ (string) $sub['key'] ] = $sub;
				}
			}
			return $out;
		};
		$map_row = static function ( array $row, array $subs ): array {
			$out = array();
			foreach ( $row as $k => $v ) {
				$sub = $subs[ (string) $k ] ?? null;
				if ( null === $sub ) {
					$out[ (string) $k ] = $v;
					continue;
				}
				$out[ (string) $sub['name'] ] = self::named( $sub, $v );
			}
			return $out;
		};

		if ( 'group' === $field['type'] ) {
			return $map_row( $value, $by_key( (array) ( $field['sub_fields'] ?? array() ) ) );
		}
		$rows = array();
		foreach ( $value as $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}
			if ( 'repeater' === $field['type'] ) {
				$rows[] = $map_row( $row, $by_key( (array) ( $field['sub_fields'] ?? array() ) ) );
				continue;
			}
			$layout = null;
			foreach ( (array) ( $field['layouts'] ?? array() ) as $candidate ) {
				if ( is_array( $candidate ) && ( $candidate['name'] ?? '' ) === ( $row['acf_fc_layout'] ?? '' ) ) {
					$layout = $candidate;
				}
			}
			$rows[] = $map_row( $row, $by_key( (array) ( $layout['sub_fields'] ?? array() ) ) );
		}
		return $rows;
	}

	/**
	 * Stored value of one top-level field, fresh from the database.
	 *
	 * @param int                  $post_id Post id.
	 * @param array<string, mixed> $field   ACF field.
	 * @return mixed
	 */
	private static function value( int $post_id, array $field ) {
		if ( function_exists( 'acf_flush_value_cache' ) ) {
			acf_flush_value_cache( $post_id, (string) $field['name'] );
		}
		wp_cache_delete( $post_id, 'post_meta' );
		return get_field( (string) $field['key'], $post_id, false );
	}

	/**
	 * @param array<string, mixed> $input Input.
	 * @return array<string, mixed>|WP_Error
	 */
	public function list_fields( array $input = array() ) {
		if ( ! self::available() ) {
			return Support::unavailable( $this->label() );
		}
		if ( ! empty( $input['id'] ) ) {
			$post = Support::post( (int) $input['id'] );
			if ( is_wp_error( $post ) ) {
				return $post;
			}
			$filter = array( 'post_id' => $post->ID );
		} elseif ( ! empty( $input['post_type'] ) ) {
			$type = get_post_type_object( (string) $input['post_type'] );
			if ( ! $type || ! current_user_can( $type->cap->edit_posts ) ) {
				return Support::error( 'tetherpress_bad_type', __( 'Unknown content type, or you cannot edit it.', 'tetherpress' ) );
			}
			$filter = array( 'post_type' => $type->name );
		} else {
			return Support::error( 'tetherpress_bad_value', __( 'Pass a post id or a post_type.', 'tetherpress' ) );
		}
		$groups = array();
		foreach ( self::groups( $filter ) as $group ) {
			$groups[] = array(
				'key'    => (string) ( $group['key'] ?? '' ),
				'title'  => (string) ( $group['title'] ?? '' ),
				'fields' => array_map( array( self::class, 'describe' ), array_values( array_filter( $group['fields'], 'is_array' ) ) ),
			);
		}
		return array( 'groups' => $groups );
	}

	/**
	 * @param array<string, mixed> $input Input.
	 * @return array<string, mixed>|WP_Error
	 */
	public function get_fields( array $input ) {
		if ( ! self::available() ) {
			return Support::unavailable( $this->label() );
		}
		$post = Support::post( (int) $input['id'] );
		if ( is_wp_error( $post ) ) {
			return $post;
		}
		$fields = self::post_fields( $post->ID );
		$wanted = array_map( 'strval', (array) ( $input['fields'] ?? array() ) );
		$pick   = array();
		if ( $wanted ) {
			foreach ( $wanted as $name ) {
				$field = self::find( $fields, $name );
				if ( null === $field ) {
					/* translators: %s: field name. */
					return Support::error( 'tetherpress_unknown_field', sprintf( __( 'This post has no custom field "%s". tetherpress/acf-list-fields lists them.', 'tetherpress' ), $name ), 404 );
				}
				$pick[ (string) $field['name'] ] = $field;
			}
		} else {
			$pick = $fields;
		}
		$values = array();
		foreach ( $pick as $name => $field ) {
			$values[ $name ] = array(
				'key'   => (string) $field['key'],
				'type'  => (string) $field['type'],
				'label' => (string) ( $field['label'] ?? '' ),
				'value' => self::named( $field, self::value( $post->ID, $field ) ),
			);
		}
		return array(
			'id'     => $post->ID,
			'values' => (object) $values,
		);
	}

	/* ------------------------------------------------------------ writing */

	/**
	 * Comparable form of a stored value.
	 *
	 * @param mixed $value Value.
	 * @return string|array<int|string, mixed>
	 */
	private static function norm( $value ) {
		if ( is_array( $value ) ) {
			return array_map( array( self::class, 'norm' ), $value );
		}
		if ( is_bool( $value ) ) {
			return $value ? '1' : '0';
		}
		return null === $value ? '' : (string) $value;
	}

	/**
	 * Checks a value for a field and returns what to store.
	 *
	 * @param array<string, mixed> $field ACF field.
	 * @param mixed                $value Input value.
	 * @return mixed|WP_Error
	 */
	public static function validate( array $field, $value ) {
		$type  = (string) ( $field['type'] ?? '' );
		$name  = (string) ( $field['name'] ?? '' );
		$empty = null === $value || '' === $value || array() === $value;
		$bad   = static fn( string $message ): WP_Error => Support::error( 'tetherpress_bad_value', $name . ': ' . $message );

		if ( ! in_array( $type, self::WRITABLE, true ) ) {
			/* translators: 1: field name. 2: field type. */
			return Support::error( 'tetherpress_not_supported', sprintf( __( '%1$s is a %2$s field; writing that type is not supported yet. Edit it in wp-admin.', 'tetherpress' ), $name, $type ), 501 );
		}
		if ( $empty && ! empty( $field['required'] ) && 'true_false' !== $type ) {
			return $bad( __( 'this field is required.', 'tetherpress' ) );
		}

		switch ( $type ) {
			case 'text':
			case 'textarea':
			case 'wysiwyg':
				if ( ! is_scalar( $value ) && null !== $value ) {
					return $bad( __( 'expected text.', 'tetherpress' ) );
				}
				$value = (string) $value;
				if ( ! empty( $field['maxlength'] ) && mb_strlen( $value ) > (int) $field['maxlength'] ) {
					/* translators: %d: number of characters. */
					return $bad( sprintf( __( 'at most %d characters.', 'tetherpress' ), (int) $field['maxlength'] ) );
				}
				return $value;

			case 'number':
			case 'range':
				if ( $empty ) {
					return '';
				}
				if ( ! is_numeric( $value ) ) {
					return $bad( __( 'expected a number.', 'tetherpress' ) );
				}
				if ( isset( $field['min'] ) && '' !== $field['min'] && (float) $value < (float) $field['min'] ) {
					/* translators: %s: minimum. */
					return $bad( sprintf( __( 'must be at least %s.', 'tetherpress' ), (string) $field['min'] ) );
				}
				if ( isset( $field['max'] ) && '' !== $field['max'] && (float) $value > (float) $field['max'] ) {
					/* translators: %s: maximum. */
					return $bad( sprintf( __( 'must be at most %s.', 'tetherpress' ), (string) $field['max'] ) );
				}
				return (string) $value;

			case 'email':
				if ( $empty ) {
					return '';
				}
				$email = sanitize_email( (string) $value );
				return is_email( $email ) ? $email : $bad( __( 'expected an email address.', 'tetherpress' ) );

			case 'url':
				return Support::url( $value, $name );

			case 'true_false':
				if ( ! is_bool( $value ) && ! in_array( $value, array( 0, 1, '0', '1' ), true ) ) {
					return $bad( __( 'expected true or false.', 'tetherpress' ) );
				}
				return $value ? 1 : 0;

			case 'image':
				$image = Support::image_id( $empty ? 0 : $value, $name );
				if ( is_wp_error( $image ) ) {
					return $image;
				}
				return 0 === $image ? '' : $image;

			case 'date_picker':
				if ( $empty ) {
					return '';
				}
				$raw = (string) $value;
				if ( ! preg_match( '/^(\d{4})-?(\d{2})-?(\d{2})$/', $raw, $m ) || ! checkdate( (int) $m[2], (int) $m[3], (int) $m[1] ) ) {
					return $bad( __( 'expected a date like 2026-12-31.', 'tetherpress' ) );
				}
				return $m[1] . $m[2] . $m[3];

			default:
				// select, radio, button_group, checkbox.
				$choices  = is_array( $field['choices'] ?? null ) ? $field['choices'] : array();
				$multiple = 'checkbox' === $type || ( 'select' === $type && ! empty( $field['multiple'] ) );
				if ( $empty ) {
					return $multiple ? array() : '';
				}
				$list = is_array( $value ) ? $value : array( $value );
				if ( ! $multiple && count( $list ) > 1 ) {
					return $bad( __( 'pick one choice.', 'tetherpress' ) );
				}
				$out = array();
				foreach ( $list as $item ) {
					$item = (string) $item;
					if ( array_key_exists( $item, $choices ) ) {
						$out[] = $item;
						continue;
					}
					$by_label = array_search( $item, array_map( 'strval', $choices ), true );
					if ( false === $by_label ) {
						/* translators: %s: list of choices. */
						return $bad( sprintf( __( 'not one of the choices: %s.', 'tetherpress' ), implode( ', ', array_map( 'strval', array_keys( $choices ) ) ) ) );
					}
					$out[] = (string) $by_label;
				}
				return $multiple ? array_values( array_unique( $out ) ) : $out[0];
		}//end switch
	}

	/**
	 * @param array<string, mixed> $input Input.
	 * @return array<string, mixed>|WP_Error
	 */
	public function update_fields( array $input ) {
		if ( ! self::available() ) {
			return Support::unavailable( $this->label() );
		}
		$post = Support::post( (int) $input['id'] );
		if ( is_wp_error( $post ) ) {
			return $post;
		}
		$values = is_array( $input['values'] ?? null ) ? $input['values'] : array();
		if ( ! $values ) {
			return Support::error( 'tetherpress_nothing_to_change', __( 'Pass at least one field in values.', 'tetherpress' ) );
		}
		$fields = self::post_fields( $post->ID );
		$plan   = array();
		$diff   = array();
		foreach ( $values as $name_or_key => $value ) {
			$field = self::find( $fields, (string) $name_or_key );
			if ( null === $field ) {
				/* translators: %s: field name. */
				return Support::error( 'tetherpress_unknown_field', sprintf( __( 'This post has no custom field "%s". tetherpress/acf-list-fields lists them.', 'tetherpress' ), (string) $name_or_key ), 404 );
			}
			$store = self::validate( $field, $value );
			if ( is_wp_error( $store ) ) {
				return $store;
			}
			$name   = (string) $field['name'];
			$before = self::norm( self::value( $post->ID, $field ) );
			if ( self::norm( $store ) === $before ) {
				continue;
			}
			$plan[ $name ] = array(
				'field' => $field,
				'store' => $store,
			);
			$diff[ $name ] = array(
				'before' => Support::clip( $before ),
				'after'  => Support::clip( self::norm( $store ) ),
			);
		}//end foreach
		if ( ! $plan ) {
			return array(
				'dry_run' => ! empty( $input['dry_run'] ),
				'id'      => $post->ID,
				'changed' => array(),
				'message' => 'Nothing to change: the values you passed match what is saved.',
			);
		}
		if ( ! empty( $input['dry_run'] ) ) {
			return array(
				'dry_run' => true,
				'id'      => $post->ID,
				'changed' => $diff,
			);
		}

		$id = $post->ID;
		return Journal::write(
			$this->name( 'update-fields' ),
			static function ( ChangeSet $cs ) use ( $id, $plan, $diff ) {
				foreach ( $plan as $name => $item ) {
					$cs->meta_before( 'post', $id, '_' . $name );
					$cs->meta_before( 'post', $id, $name );
					update_field( (string) $item['field']['key'], $item['store'], $id );
				}
				$saved    = array();
				$adjusted = array();
				foreach ( $plan as $name => $item ) {
					$now            = self::norm( self::value( $id, $item['field'] ) );
					$saved[ $name ] = Support::clip( $now );
					if ( self::norm( $item['store'] ) !== $now ) {
						$adjusted[] = array(
							'field' => $name,
							'asked' => Support::clip( self::norm( $item['store'] ) ),
							'saved' => Support::clip( $now ),
							'why'   => 'ACF or another plugin changed the value when saving.',
						);
					}
				}
				$out = array(
					'dry_run' => false,
					'id'      => $id,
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
}
