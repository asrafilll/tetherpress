<?php
/**
 * Who may see and do what in the admin screens.
 *
 * @package TetherPress
 */

declare(strict_types=1);

namespace TetherPress\Admin;

use TetherPress\Settings;

/**
 * Capability checks for the admin screens.
 */
final class Access {

	/** Administrators manage everything. */
	public static function is_admin(): bool {
		return current_user_can( 'manage_options' );
	}

	/** Home and Activity: anyone who writes posts, limited to their own changes. */
	public static function can_view_activity(): bool {
		return current_user_can( 'edit_posts' );
	}

	/** Capability needed to connect an AI app, from the "Who can connect AI apps" setting. */
	public static function connect_capability(): string {
		return 'administrator' === Settings::connect_role() ? 'manage_options' : 'edit_others_posts';
	}

	public static function can_connect(): bool {
		return current_user_can( self::connect_capability() );
	}

	/** User id to limit Activity to, or 0 for everyone. */
	public static function activity_scope(): int {
		return self::is_admin() ? 0 : get_current_user_id();
	}
}
