<?php
/**
 * Site settings. Stored as plain options so WP-CLI can manage them until the admin screen exists.
 *
 * @package TetherPress
 */

declare(strict_types=1);

namespace TetherPress;

final class Settings {

	public const TIERS = array( 'read', 'write', 'manage' );

	public static function register(): void {
		add_action( 'admin_notices', array( self::class, 'notice_site_moved' ) );
	}

	/**
	 * Enabled only on the host it was enabled on, so a cloned or migrated copy of the
	 * site does not silently accept agent calls with the old credentials.
	 */
	public static function is_enabled(): bool {
		if ( '1' !== (string) get_option( 'tetherpress_enabled', '0' ) ) {
			return false;
		}
		return self::current_host() === (string) get_option( 'tetherpress_site_host', '' );
	}

	public static function lock_to_current_site(): void {
		update_option( 'tetherpress_enabled', '1', false );
		update_option( 'tetherpress_site_host', self::current_host(), false );
	}

	public static function current_host(): string {
		return strtolower( (string) wp_parse_url( home_url(), PHP_URL_HOST ) );
	}

	/**
	 * Which risk tiers agents may use. Destructive abilities ("manage") are off until an admin allows them.
	 *
	 * @return string[]
	 */
	public static function allowed_tiers(): array {
		$tiers = get_option( 'tetherpress_allowed_tiers', array( 'read', 'write' ) );
		$tiers = is_array( $tiers ) ? array_values( array_intersect( self::TIERS, $tiers ) ) : array( 'read', 'write' );
		return (array) apply_filters( 'tetherpress_allowed_tiers', $tiers );
	}

	/** @return string[] Ability names an admin switched off. */
	public static function disabled_abilities(): array {
		$list = get_option( 'tetherpress_disabled_abilities', array() );
		return is_array( $list ) ? array_map( 'strval', $list ) : array();
	}

	public static function rate_limit_per_minute(): int {
		return max( 1, (int) apply_filters( 'tetherpress_rate_limit_per_minute', (int) get_option( 'tetherpress_rate_limit', 120 ) ) );
	}

	public static function notice_site_moved(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		if ( '1' !== (string) get_option( 'tetherpress_enabled', '0' ) || self::is_enabled() ) {
			return;
		}
		echo '<div class="notice notice-warning"><p>' . esc_html(
			sprintf(
				/* translators: %s: host name the plugin was enabled on. */
				__( 'TetherPress was enabled on %s, so agent access is paused on this copy of the site. Deactivate and activate the plugin to enable it here.', 'tetherpress' ),
				(string) get_option( 'tetherpress_site_host', '' )
			)
		) . '</p></div>';
	}
}
