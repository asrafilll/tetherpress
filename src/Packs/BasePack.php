<?php
/**
 * Base class for the built-in packs: abilities are declared once in definitions().
 *
 * @package TetherPress
 */

declare(strict_types=1);

namespace TetherPress\Packs;

/**
 * Declares abilities as data so abilities() and register() never drift apart.
 */
abstract class BasePack implements Pack {

	/**
	 * Ability definitions, keyed by "<verb>-<noun>". The full name becomes
	 * tetherpress/<pack id>-<verb>-<noun>. Building the list must not call the plugin.
	 *
	 * @return array<string, array{label: string, description: string, input: array<string, mixed>, execute: callable, permission: callable, annotations?: array<string, bool>}>
	 */
	abstract protected function definitions(): array;

	/** Full ability name for a "<verb>-<noun>" suffix. */
	public function name( string $suffix ): string {
		return 'tetherpress/' . $this->id() . '-' . $suffix;
	}

	/** @return string[] */
	public function abilities(): array {
		return array_map( array( $this, 'name' ), array_keys( $this->definitions() ) );
	}

	public function register(): void {
		foreach ( $this->definitions() as $suffix => $def ) {
			Packs::ability(
				$this,
				$this->name( $suffix ),
				array(
					'label'               => $def['label'],
					'description'         => $def['description'],
					'input_schema'        => $def['input'],
					'execute_callback'    => $def['execute'],
					'permission_callback' => $def['permission'],
					'annotations'         => $def['annotations'] ?? array(),
				)
			);
		}
	}
}
