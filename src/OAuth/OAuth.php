<?php
/**
 * OAuth 2.1 sign-in for MCP clients: wires discovery, registration, consent,
 * tokens and Bearer authentication into WordPress.
 *
 * Spec basis: MCP authorization (2025-06-18), RFC 9728, 8414, 7591, 7636 (S256
 * only), 8707, 7009, and Client ID Metadata Documents.
 *
 * @package TetherPress
 */

declare(strict_types=1);

namespace TetherPress\OAuth;

final class OAuth {

	public const CRON = 'tetherpress_oauth_cleanup';

	public static function register(): void {
		Schema::maybe_upgrade();
		Auth::register();

		add_action( 'init', array( Discovery::class, 'intercept_well_known' ), 1 );
		add_action( 'rest_api_init', array( Endpoints::class, 'routes' ) );
		add_filter( 'rest_pre_serve_request', array( Endpoints::class, 'pre_serve' ), 11, 3 );

		add_action( self::CRON, array( self::class, 'cleanup' ) );
		add_action( 'init', array( self::class, 'schedule' ) );
	}

	public static function schedule(): void {
		if ( ! wp_next_scheduled( self::CRON ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', self::CRON );
		}
	}

	public static function cleanup(): void {
		Clients::cleanup();
		Tokens::cleanup();
	}

	/** Plugin deactivation: stop the cleanup job and remove the .htaccess fix. */
	public static function deactivate(): void {
		wp_clear_scheduled_hook( self::CRON );
		\TetherPress\Health\Checks::unfix( 'authorization_header' );
	}
}
