<?php
/**
 * A third-party pack used by PacksTest.
 *
 * @package TetherPress
 */

namespace TetherPress\Tests;

use TetherPress\Packs\BasePack;
use TetherPress\Packs\Support;

/**
 * A minimal third-party pack, as documented in docs/architecture.md.
 */
final class Fake_Pack extends BasePack {

	public bool $present = true;

	public function id(): string {
		return 'fake';
	}

	public function label(): string {
		return 'Fake Plugin';
	}

	public function description(): string {
		return 'Test pack.';
	}

	public function detect(): bool {
		return $this->present;
	}

	protected function definitions(): array {
		return array(
			'get-thing' => array(
				'label'       => 'Get thing',
				'description' => 'Returns a thing.',
				'input'       => Support::schema( array() ),
				'execute'     => static fn() => array( 'thing' => 42 ),
				'permission'  => static fn(): bool => current_user_can( 'edit_posts' ),
				'annotations' => array( 'readonly' => true ),
			),
		);
	}
}
