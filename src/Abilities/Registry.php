<?php
/**
 * Registers the TetherPress ability category and core abilities.
 *
 * @package TetherPress
 */

declare(strict_types=1);

namespace TetherPress\Abilities;

final class Registry {

	public const CATEGORY = 'tetherpress';

	/** Our abilities, exposed directly as MCP tools so small models do not need discovery first. */
	public const CORE = array(
		'tetherpress/site-info',
		'tetherpress/list-posts',
		'tetherpress/get-post',
		'tetherpress/create-post',
		'tetherpress/update-post',
		'tetherpress/get-blocks',
		'tetherpress/update-block',
		'tetherpress/upload-media',
		'tetherpress/list-changes',
		'tetherpress/undo',
	);

	public static function register(): void {
		add_action( 'wp_abilities_api_categories_init', array( self::class, 'categories' ) );
		add_action( 'wp_abilities_api_init', array( self::class, 'abilities' ) );
	}

	public static function categories(): void {
		wp_register_ability_category(
			self::CATEGORY,
			array(
				'label'       => __( 'TetherPress', 'tetherpress' ),
				'description' => __( 'Site content and change history, with undo.', 'tetherpress' ),
			)
		);
	}

	public static function abilities(): void {
		Site::register();
		Posts::register();
		Changes::register();
		Media::register();
		Terms::register();
		Menus::register();
		Options::register();
		Comments::register();
		Users::register();
		Blocks::register();
		Plugins::register();
		Themes::register();
	}

	/**
	 * Shared ability args. Every ability is public to MCP and the REST API, and
	 * declares annotations so the gate can put it in the right risk tier.
	 *
	 * @param string               $name         Ability name.
	 * @param string               $label        Label.
	 * @param string               $description  Short description for the model.
	 * @param array<string, mixed> $input_schema JSON schema of the input.
	 * @param callable             $execute      Execute callback.
	 * @param callable             $permission   Permission callback (no side effects).
	 * @param array<string, bool>  $annotations  readonly / destructive / idempotent.
	 * @param array<string, mixed> $output_schema JSON schema of the output (optional; WordPress validates results against it).
	 */
	public static function add(
		string $name,
		string $label,
		string $description,
		array $input_schema,
		callable $execute,
		callable $permission,
		array $annotations,
		array $output_schema = array()
	): void {
		$extra = $output_schema ? array( 'output_schema' => $output_schema ) : array();
		wp_register_ability(
			$name,
			$extra + array(
				'label'               => $label,
				'description'         => $description,
				'category'            => self::CATEGORY,
				'input_schema'        => $input_schema,
				'execute_callback'    => $execute,
				'permission_callback' => $permission,
				'meta'                => array(
					'annotations'  => $annotations + array(
						'readonly'    => false,
						'destructive' => false,
						'idempotent'  => false,
					),
					'show_in_rest' => true,
					'mcp'          => array(
						'public' => true,
						'type'   => 'tool',
					),
				),
			)
		);
	}

	/**
	 * Object schema helper with a default so the ability accepts an empty call.
	 *
	 * @param array<string, mixed> $properties
	 * @param string[]             $required
	 * @return array<string, mixed>
	 */
	public static function schema( array $properties, array $required = array() ): array {
		$schema = array(
			'type'                 => 'object',
			'properties'           => $properties,
			'additionalProperties' => false,
		);
		if ( $required ) {
			$schema['required'] = $required;
		} else {
			$schema['default'] = array();
		}
		return $schema;
	}

	/** @return array<string, mixed> */
	public static function dry_run_property(): array {
		return array(
			'type'        => 'boolean',
			'default'     => false,
			'description' => 'Preview the change without saving it.',
		);
	}
}
