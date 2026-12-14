<?php
/**
 * Health check: finds host settings that stop AI apps from connecting, and fixes
 * the common one (a host that strips the Authorization header) with one click.
 *
 * Results are cached for 10 minutes. The checks also appear in Tools › Site Health.
 *
 * @package TetherPress
 */

declare(strict_types=1);

namespace TetherPress\Health;

use TetherPress\Connect\Links;
use TetherPress\OAuth\Auth;
use TetherPress\OAuth\Discovery;
use TetherPress\OAuth\Schema;
use WP_Error;
use WP_REST_Server;

final class Checks {

	private const CACHE     = 'tetherpress_health';
	private const CACHE_TTL = 10 * MINUTE_IN_SECONDS;
	private const PROBE     = 'Bearer tp-health-check';
	private const MARKER    = 'TetherPress';
	private const MIN_PHP   = '8.1';
	private const MIN_WP    = '6.9';

	public static function register(): void {
		add_action( 'rest_api_init', array( self::class, 'routes' ) );
		add_filter( 'site_status_tests', array( self::class, 'site_health_tests' ) );
	}

	/** A tiny route that says whether the Authorization header reached PHP. It never echoes the value. */
	public static function routes(): void {
		register_rest_route(
			Discovery::NS,
			'/health/auth-echo',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => static fn() => new \WP_REST_Response( array( 'seen' => self::PROBE === Auth::authorization_header() ), 200, array( 'Cache-Control' => 'no-store' ) ),
				'permission_callback' => '__return_true',
			)
		);
	}

	/**
	 * @return array<int, array{id:string, status:string, title:string, detail:string, fix:?string}>
	 */
	public static function run( bool $fresh = false ): array {
		if ( ! $fresh ) {
			$cached = get_transient( self::CACHE );
			if ( is_array( $cached ) ) {
				return $cached;
			}
		}

		$results = array(
			self::check_rest(),
			self::check_authorization_header(),
			self::check_application_passwords(),
			self::check_oauth_rest(),
			self::check_oauth_well_known(),
			self::check_public(),
			self::check_permalinks(),
			self::check_versions(),
			self::check_tables(),
		);

		set_transient( self::CACHE, $results, self::CACHE_TTL );
		return $results;
	}

	/**
	 * Runs a fix by id. Implemented: 'authorization_header', 'tables'.
	 *
	 * @return true|WP_Error
	 */
	public static function fix( string $id ) {
		if ( ! self::may_fix() ) {
			return new WP_Error( 'tetherpress_forbidden', __( 'Only administrators can run fixes.', 'tetherpress' ), array( 'status' => 403 ) );
		}
		switch ( $id ) {
			case 'authorization_header':
				$result = self::write_htaccess_block();
				break;
			case 'tables':
				Schema::create();
				delete_option( 'tetherpress_db_version' );
				\TetherPress\Install::maybe_upgrade();
				$result = true;
				break;
			default:
				$result = new WP_Error( 'tetherpress_unknown_fix', __( 'There is no automatic fix for this.', 'tetherpress' ), array( 'status' => 400 ) );
		}
		delete_transient( self::CACHE );
		return $result;
	}

	/**
	 * Undoes a fix. Only 'authorization_header' changes a file, so only it has an undo.
	 *
	 * @return true|WP_Error
	 */
	public static function unfix( string $id ) {
		if ( 'authorization_header' !== $id ) {
			return new WP_Error( 'tetherpress_unknown_fix', __( 'There is nothing to undo for this.', 'tetherpress' ), array( 'status' => 400 ) );
		}
		$file = self::htaccess_path();
		delete_transient( self::CACHE );
		if ( ! is_file( $file ) ) {
			return true;
		}
		$contents = (string) file_get_contents( $file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		if ( ! str_contains( $contents, '# BEGIN ' . self::MARKER ) ) {
			return true;
		}
		if ( ! wp_is_writable( $file ) ) {
			return new WP_Error( 'tetherpress_htaccess_not_writable', __( 'WordPress can’t edit .htaccess. Remove the TetherPress lines from it by hand.', 'tetherpress' ) );
		}
		$cleaned = (string) preg_replace( '/# BEGIN ' . self::MARKER . '\R.*?# END ' . self::MARKER . '\R*/s', '', $contents );
		file_put_contents( $file, $cleaned, LOCK_EX ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		return true;
	}

	/** True when the .htaccess fix is in place. */
	public static function is_fixed( string $id ): bool {
		if ( 'authorization_header' !== $id ) {
			return false;
		}
		$file = self::htaccess_path();
		return is_file( $file ) && str_contains( (string) file_get_contents( $file ), '# BEGIN ' . self::MARKER ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
	}

	/* ---------------------------------------------------------------- checks */

	/** @return array{id:string, status:string, title:string, detail:string, fix:?string} */
	private static function result( string $id, string $status, string $title, string $detail, ?string $fix = null ): array {
		return array(
			'id'     => $id,
			'status' => $status,
			'title'  => $title,
			'detail' => $detail,
			'fix'    => $fix,
		);
	}

	/** @return array{id:string, status:string, title:string, detail:string, fix:?string} */
	private static function not_checked( string $id, string $title ): array {
		return self::result( $id, 'warn', $title, __( 'Your site could not call itself, so this was not tested. Some hosts block this; it does not always mean apps can’t connect.', 'tetherpress' ) );
	}

	/**
	 * @param string                $url
	 * @param array<string, string> $headers
	 * @return array{code:int, json:mixed, error:string}
	 */
	private static function loopback( string $url, array $headers = array() ): array {
		$response = wp_remote_get(
			$url,
			array(
				'timeout'     => 10,
				'redirection' => 0,
				'headers'     => $headers,
				/** This filter is documented in wp-includes/class-wp-http-streams.php */
				'sslverify'   => apply_filters( 'https_local_ssl_verify', false ), // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
			)
		);
		if ( is_wp_error( $response ) ) {
			return array(
				'code'  => 0,
				'json'  => null,
				'error' => $response->get_error_message(),
			);
		}
		return array(
			'code'  => (int) wp_remote_retrieve_response_code( $response ),
			'json'  => json_decode( (string) wp_remote_retrieve_body( $response ), true ),
			'error' => '',
		);
	}

	/** @return array{id:string, status:string, title:string, detail:string, fix:?string} */
	private static function check_rest(): array {
		$r = self::loopback( rest_url() );
		if ( 200 === $r['code'] && is_array( $r['json'] ) ) {
			return self::result( 'rest_api', 'ok', __( 'AI apps can reach your site', 'tetherpress' ), __( 'The WordPress REST API answers.', 'tetherpress' ) );
		}
		if ( 0 === $r['code'] ) {
			// The site could not call itself (common in containers and behind some firewalls). That says nothing about outside apps.
			return self::not_checked( 'rest_api', __( 'Couldn’t check whether AI apps can reach your site', 'tetherpress' ) );
		}
		/* translators: %d: HTTP status code. */
		$why = sprintf( __( 'Your site’s address for apps (/wp-json/) answered with error %d. A security plugin or your host may be blocking it. Allow /wp-json/ in that plugin, or ask your host.', 'tetherpress' ), $r['code'] );
		return self::result( 'rest_api', 'fail', __( 'AI apps can’t reach your site', 'tetherpress' ), $why );
	}

	/** @return array{id:string, status:string, title:string, detail:string, fix:?string} */
	private static function check_authorization_header(): array {
		$r = self::loopback( rest_url( Discovery::NS . '/health/auth-echo' ), array( 'Authorization' => self::PROBE ) );
		if ( ! is_array( $r['json'] ) || ! array_key_exists( 'seen', $r['json'] ) ) {
			return self::not_checked( 'authorization_header', __( 'Couldn’t check the sign-in header', 'tetherpress' ) );
		}
		if ( true === $r['json']['seen'] ) {
			return self::result( 'authorization_header', 'ok', __( 'Sign-in links work', 'tetherpress' ), __( 'The sign-in header reaches WordPress.', 'tetherpress' ) );
		}
		if ( self::is_fixed( 'authorization_header' ) ) {
			return self::result( 'authorization_header', 'fail', __( 'Your host removes the sign-in header', 'tetherpress' ), __( 'The .htaccess fix is in place but did not help. Ask your host to pass the Authorization header to PHP.', 'tetherpress' ) );
		}
		$can_fix = self::can_write_htaccess();
		return self::result(
			'authorization_header',
			'fail',
			__( 'Your host removes the sign-in header', 'tetherpress' ),
			$can_fix
				? __( 'Common on cheaper hosting. We can add one line to .htaccess to fix it, and remove it again if you want.', 'tetherpress' )
				: __( 'Common on cheaper hosting. Ask your host to pass the Authorization header to PHP.', 'tetherpress' ),
			$can_fix ? 'authorization_header' : null
		);
	}

	/** @return array{id:string, status:string, title:string, detail:string, fix:?string} */
	private static function check_application_passwords(): array {
		if ( wp_is_application_passwords_available() ) {
			return self::result( 'application_passwords', 'ok', __( 'App keys are available', 'tetherpress' ), __( 'Apps that can’t use a sign-in link can use an app key.', 'tetherpress' ) );
		}
		if ( ! wp_is_application_passwords_supported() ) {
			return self::result( 'application_passwords', 'warn', __( 'App keys need HTTPS', 'tetherpress' ), __( 'WordPress only allows app keys on sites that use HTTPS. Sign-in links still work.', 'tetherpress' ) );
		}
		$plugin = self::plugin_disabling_app_passwords();
		if ( '' !== $plugin ) {
			return self::result(
				'application_passwords',
				'warn',
				/* translators: %s: plugin name. */
				sprintf( __( '%s turns off app keys', 'tetherpress' ), $plugin ),
				/* translators: %s: plugin name. */
				sprintf( __( 'Allow application passwords in %s, or connect with a sign-in link instead.', 'tetherpress' ), $plugin )
			);
		}
		return self::result( 'application_passwords', 'warn', __( 'App keys are turned off', 'tetherpress' ), __( 'Something on this site turns off application passwords. Sign-in links still work.', 'tetherpress' ) );
	}

	/** @return array{id:string, status:string, title:string, detail:string, fix:?string} */
	private static function check_oauth_rest(): array {
		$r = self::loopback( Discovery::resource_metadata_url() );
		if ( 200 === $r['code'] && is_array( $r['json'] ) && ! empty( $r['json']['authorization_servers'] ) ) {
			return self::result( 'oauth_rest', 'ok', __( 'Sign-in details are published', 'tetherpress' ), __( 'Apps can find how to sign in.', 'tetherpress' ) );
		}
		if ( 0 === $r['code'] ) {
			return self::not_checked( 'oauth_rest', __( 'Couldn’t check the sign-in details', 'tetherpress' ) );
		}
		return self::result( 'oauth_rest', 'fail', __( 'Apps can’t find how to sign in', 'tetherpress' ), __( 'The sign-in details did not load from the REST API.', 'tetherpress' ) );
	}

	/** @return array{id:string, status:string, title:string, detail:string, fix:?string} */
	private static function check_oauth_well_known(): array {
		$r = self::loopback( home_url( '/.well-known/oauth-protected-resource' ) );
		if ( 200 === $r['code'] && is_array( $r['json'] ) && ! empty( $r['json']['resource'] ) ) {
			return self::result( 'oauth_well_known', 'ok', __( 'Standard sign-in address works', 'tetherpress' ), __( 'The /.well-known/ address answers.', 'tetherpress' ) );
		}
		if ( 0 === $r['code'] ) {
			return self::not_checked( 'oauth_well_known', __( 'Couldn’t check the standard sign-in address', 'tetherpress' ) );
		}
		$path = (string) wp_parse_url( home_url(), PHP_URL_PATH );
		$why  = '' !== trim( $path, '/' )
			? __( 'WordPress is in a subfolder, so the /.well-known/ address at the domain root is not ours. Most apps still find the sign-in through the REST address.', 'tetherpress' )
			: __( 'Your host answers /.well-known/ itself. Most apps still find the sign-in through the REST address.', 'tetherpress' );
		return self::result( 'oauth_well_known', 'warn', __( 'Standard sign-in address is blocked', 'tetherpress' ), $why );
	}

	/** @return array{id:string, status:string, title:string, detail:string, fix:?string} */
	private static function check_public(): array {
		if ( Links::is_local_url( home_url() ) ) {
			return self::result( 'public_site', 'warn', __( 'Your site is only on this computer', 'tetherpress' ), __( 'Claude and ChatGPT on the web can’t reach a local address. Apps on this computer (Cursor, VS Code, Claude Code) can.', 'tetherpress' ) );
		}
		return self::result( 'public_site', 'ok', __( 'Your site is on the internet', 'tetherpress' ), __( 'Web apps like Claude and ChatGPT can reach it.', 'tetherpress' ) );
	}

	/** @return array{id:string, status:string, title:string, detail:string, fix:?string} */
	private static function check_permalinks(): array {
		if ( Discovery::pretty_permalinks() ) {
			return self::result( 'permalinks', 'ok', __( 'Permalinks are set', 'tetherpress' ), __( 'Clean addresses are on.', 'tetherpress' ) );
		}
		return self::result( 'permalinks', 'warn', __( 'Plain permalinks are on', 'tetherpress' ), __( 'Some apps expect clean addresses. Pick any option except Plain in Settings › Permalinks.', 'tetherpress' ) );
	}

	/** @return array{id:string, status:string, title:string, detail:string, fix:?string} */
	private static function check_versions(): array {
		global $wp_version;
		$wp  = (string) $wp_version;
		$php = PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION;
		/* translators: 1: PHP version, 2: WordPress version. */
		$title = sprintf( __( 'PHP %1$s and WordPress %2$s', 'tetherpress' ), $php, $wp );
		if ( version_compare( PHP_VERSION, self::MIN_PHP, '>=' ) && version_compare( $wp, self::MIN_WP, '>=' ) ) {
			return self::result( 'versions', 'ok', $title, __( 'Both are new enough.', 'tetherpress' ) );
		}
		/* translators: 1: minimum PHP version, 2: minimum WordPress version. */
		return self::result( 'versions', 'fail', $title, sprintf( __( 'TetherPress needs PHP %1$s and WordPress %2$s or newer.', 'tetherpress' ), self::MIN_PHP, self::MIN_WP ) );
	}

	/** @return array{id:string, status:string, title:string, detail:string, fix:?string} */
	private static function check_tables(): array {
		global $wpdb;
		$ok = Schema::exists();
		foreach ( array( 'changes', 'audit' ) as $name ) {
			$table = \TetherPress\Install::table( $name );
			if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) ) !== $table ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				$ok = false;
			}
		}
		if ( $ok ) {
			return self::result( 'tables', 'ok', __( 'History is being saved', 'tetherpress' ), __( 'TetherPress database tables are in place.', 'tetherpress' ) );
		}
		return self::result( 'tables', 'fail', __( 'History can’t be saved', 'tetherpress' ), __( 'Some TetherPress database tables are missing.', 'tetherpress' ), 'tables' );
	}

	// ------------------------------------------------------------- .htaccess

	/** Path to the site's .htaccess file. */
	private static function htaccess_path(): string {
		if ( ! function_exists( 'get_home_path' ) ) {
			require_once ABSPATH . 'wp-admin/includes/file.php';
		}
		return get_home_path() . '.htaccess';
	}

	private static function is_apache(): bool {
		global $is_apache;
		return (bool) $is_apache;
	}

	private static function can_write_htaccess(): bool {
		if ( ! self::is_apache() ) {
			return false;
		}
		$file = self::htaccess_path();
		return is_file( $file ) ? wp_is_writable( $file ) : wp_is_writable( dirname( $file ) );
	}

	/**
	 * Adds the SetEnvIf block at the top of .htaccess, before WordPress's own rules,
	 * so the header is restored before anything else runs. Never writes CGIPassAuth.
	 *
	 * @return true|WP_Error
	 */
	private static function write_htaccess_block() {
		if ( ! self::is_apache() ) {
			return new WP_Error( 'tetherpress_not_apache', __( 'Your server doesn’t use .htaccess. Ask your host to pass the Authorization header to PHP.', 'tetherpress' ) );
		}
		if ( ! self::can_write_htaccess() ) {
			return new WP_Error( 'tetherpress_htaccess_not_writable', __( 'WordPress can’t edit .htaccess on this server. Ask your host to pass the Authorization header to PHP.', 'tetherpress' ) );
		}
		require_once ABSPATH . 'wp-admin/includes/misc.php';
		$file     = self::htaccess_path();
		$contents = is_file( $file ) ? (string) file_get_contents( $file ) : ''; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		if ( ! str_contains( $contents, '# BEGIN ' . self::MARKER ) ) {
			// insert_with_markers() appends new blocks at the end; seed empty markers at the top so the block lands first.
			file_put_contents( $file, '# BEGIN ' . self::MARKER . "\n# END " . self::MARKER . "\n\n" . $contents, LOCK_EX ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		}
		$ok = insert_with_markers(
			$file,
			self::MARKER,
			array(
				'<IfModule mod_setenvif.c>',
				'SetEnvIf Authorization "(.*)" HTTP_AUTHORIZATION=$1',
				'</IfModule>',
			)
		);
		return $ok ? true : new WP_Error( 'tetherpress_htaccess_failed', __( 'Could not write .htaccess.', 'tetherpress' ) );
	}

	private static function may_fix(): bool {
		return ( defined( 'WP_CLI' ) && WP_CLI ) || current_user_can( 'manage_options' ) || doing_action( 'deactivate_' . plugin_basename( TETHERPRESS_FILE ) );
	}

	/** Finds the plugin that hooks wp_is_application_passwords_available(_for_user) to turn app keys off. */
	private static function plugin_disabling_app_passwords(): string {
		global $wp_filter;
		foreach ( array( 'wp_is_application_passwords_available', 'wp_is_application_passwords_available_for_user' ) as $hook ) {
			if ( empty( $wp_filter[ $hook ] ) ) {
				continue;
			}
			foreach ( $wp_filter[ $hook ]->callbacks as $callbacks ) {
				foreach ( $callbacks as $cb ) {
					$name = self::plugin_name_for_callback( $cb['function'] );
					if ( '' !== $name ) {
						return $name;
					}
				}
			}
		}
		return '';
	}

	/** @param mixed $callback */
	private static function plugin_name_for_callback( $callback ): string {
		try {
			if ( is_array( $callback ) ) {
				$ref = new \ReflectionMethod( $callback[0], (string) $callback[1] );
			} elseif ( is_string( $callback ) && str_contains( $callback, '::' ) ) {
				$ref = new \ReflectionMethod( $callback );
			} elseif ( is_string( $callback ) || $callback instanceof \Closure ) {
				if ( '__return_false' === $callback ) {
					return '';
				}
				$ref = new \ReflectionFunction( $callback );
			} else {
				return '';
			}
		} catch ( \ReflectionException $e ) {
			return '';
		}
		$file = wp_normalize_path( (string) $ref->getFileName() );
		$dir  = wp_normalize_path( WP_PLUGIN_DIR ) . '/';
		if ( '' === $file || ! str_starts_with( $file, $dir ) ) {
			return '';
		}
		$slug = strtok( substr( $file, strlen( $dir ) ), '/' );
		if ( ! function_exists( 'get_plugins' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
		foreach ( get_plugins() as $plugin_file => $data ) {
			if ( str_starts_with( $plugin_file, $slug . '/' ) || $plugin_file === $slug ) {
				return (string) $data['Name'];
			}
		}
		return (string) $slug;
	}

	/* ----------------------------------------------------------- Site Health */

	/**
	 * @param array<string, mixed> $tests
	 * @return array<string, mixed>
	 */
	public static function site_health_tests( $tests ) {
		$ids = array( 'rest_api', 'authorization_header', 'application_passwords', 'oauth_rest', 'oauth_well_known', 'public_site', 'permalinks', 'tables' );
		foreach ( $ids as $id ) {
			$tests['direct'][ 'tetherpress_' . $id ] = array(
				'label' => 'TetherPress: ' . str_replace( '_', ' ', $id ),
				'test'  => static fn() => self::site_health_result( $id ),
			);
		}
		return $tests;
	}

	/** @return array<string, mixed> */
	public static function site_health_result( string $id ): array {
		$found = null;
		foreach ( self::run() as $check ) {
			if ( $check['id'] === $id ) {
				$found = $check;
				break;
			}
		}
		$found  = $found ?? self::result( $id, 'warn', __( 'Not checked', 'tetherpress' ), '' );
		$status = array(
			'ok'   => 'good',
			'warn' => 'recommended',
			'fail' => 'critical',
		)[ $found['status'] ] ?? 'recommended';

		return array(
			'label'       => $found['title'],
			'status'      => $status,
			'badge'       => array(
				'label' => __( 'TetherPress', 'tetherpress' ),
				'color' => 'blue',
			),
			'description' => '<p>' . esc_html( $found['detail'] ) . '</p>',
			'actions'     => $found['fix'] ? '<p><a href="' . esc_url( admin_url( 'admin.php?page=tetherpress' ) ) . '">' . esc_html__( 'Fix it in TetherPress', 'tetherpress' ) . '</a></p>' : '',
			'test'        => 'tetherpress_' . $id,
		);
	}
}
