<?php
/**
 * Plugin Name: TetherPress demo data (local only)
 * Description: Sample abilities from other "plugins" and sample packs, so the admin
 * screens can be checked with realistic data. Load it as an mu-plugin in wp-env only.
 *
 * @package TetherPress
 */

defined( 'ABSPATH' ) || exit;

add_action(
	'wp_abilities_api_categories_init',
	static function () {
		wp_register_ability_category( 'woocommerce', array( 'label' => 'WooCommerce', 'description' => 'Products, orders and coupons' ) );
		wp_register_ability_category( 'yoast-seo', array( 'label' => 'Yoast SEO Premium — Search Appearance, Schema & Social Previews', 'description' => 'SEO titles, descriptions and redirects' ) );
		wp_register_ability_category( 'wp-rocket', array( 'label' => 'WP Rocket', 'description' => 'Cache and page speed' ) );
		wp_register_ability_category( 'wordpress', array( 'label' => 'WordPress', 'description' => 'Built into WordPress' ) );
	}
);

add_action(
	'wp_abilities_api_init',
	static function () {
		$add = static function ( string $name, string $label, string $cat, array $ann, ?callable $run = null ) {
			wp_register_ability(
				$name,
				array(
					'label'               => $label,
					'description'         => $label . '.',
					'category'            => $cat,
					'input_schema'        => array( 'type' => 'object', 'default' => array(), 'additionalProperties' => true ),
					'execute_callback'    => $run ? $run : static fn() => array( 'ok' => true ),
					'permission_callback' => static fn() => current_user_can( 'edit_posts' ),
					'meta'                => array(
						'annotations'  => $ann + array( 'readonly' => false, 'destructive' => false, 'idempotent' => false ),
						'show_in_rest' => true,
						'mcp'          => array( 'public' => true, 'type' => 'tool' ),
					),
				)
			);
		};
		$r = array( 'readonly' => true );
		$w = array();
		$d = array( 'destructive' => true );

		$add( 'woocommerce/list-products', 'Read products and stock', 'woocommerce', $r );
		$add( 'woocommerce/list-orders', 'Read orders', 'woocommerce', $r );
		$add( 'woocommerce/list-coupons', 'Read coupons', 'woocommerce', $r );
		$add( 'woocommerce/update-product', 'Edit products and prices', 'woocommerce', $w, static fn() => new WP_Error( 'woocommerce_rest_invalid_price', 'WooCommerce needs the price as a number' ) );
		$add( 'woocommerce/create-product', 'Create products', 'woocommerce', $w );
		$add( 'woocommerce/update-stock', 'Change stock levels', 'woocommerce', $w );
		$add( 'woocommerce/create-coupon', 'Create coupons', 'woocommerce', $w );
		$add( 'woocommerce/update-order', 'Update order status', 'woocommerce', $w );
		$add( 'woocommerce/add-order-note', 'Add notes to orders', 'woocommerce', $w );
		$add( 'woocommerce/update-shipping', 'Change shipping zones and rates', 'woocommerce', $w );
		$add( 'woocommerce/refund-order', 'Refund an order', 'woocommerce', $d );
		$add( 'woocommerce/delete-product', 'Delete products', 'woocommerce', $d );

		$add( 'yoast/get-seo', 'Read SEO titles and descriptions', 'yoast-seo', $r );
		$add( 'yoast/update-seo', 'Edit SEO titles and descriptions', 'yoast-seo', $w );
		$add( 'yoast/create-redirect', 'Create redirects', 'yoast-seo', $w );
		$add( 'yoast/update-schema', 'Change schema and social previews for every post type on the site, including products and landing pages', 'yoast-seo', $w );
		$add( 'yoast/delete-redirect', 'Delete redirects', 'yoast-seo', $d );

		$add( 'wp-rocket/clear-cache', 'Clear cache', 'wp-rocket', $w );
		$add( 'wp-rocket/preload', 'Preload pages', 'wp-rocket', $w );

		$add( 'wordpress/get-settings', 'Read site info and settings', 'wordpress', $r );
		$add(
			'wordpress/update-tagline',
			'Change site settings',
			'wordpress',
			$w,
			static function ( $input ) {
				$set = \TetherPress\Journal::start();
				\TetherPress\Journal::record_option( $set, 'wordpress/update-tagline', 'blogdescription' );
				update_option( 'blogdescription', (string) ( $input['tagline'] ?? 'Kopi sangrai segar dari Bandung' ) );
				return array( 'change_id' => $set );
			}
		);
	}
);

add_filter(
	'tetherpress_packs',
	static fn( $packs ) => array_merge(
		(array) $packs,
		array(
			array( 'id' => 'kadence', 'name' => 'Kadence Blocks', 'plugin_active' => true, 'description' => 'Builds pages with Kadence blocks that open without errors in the editor' ),
			array( 'id' => 'yoast', 'name' => 'Yoast SEO', 'plugin_active' => true, 'description' => 'Reads and writes SEO titles, descriptions and social previews' ),
			array( 'id' => 'polylang', 'name' => 'Polylang', 'plugin_active' => true, 'description' => 'Creates and links translations, keeps each language in sync' ),
			array( 'id' => 'woocommerce', 'name' => 'WooCommerce', 'plugin_active' => true, 'description' => 'Products, stock, orders and coupons' ),
			array( 'id' => 'acf', 'name' => 'Advanced Custom Fields', 'plugin_active' => true, 'description' => 'Reads and writes custom fields on posts' ),
			array( 'id' => 'rankmath', 'name' => 'Rank Math', 'plugin_active' => false, 'description' => 'SEO titles and focus keywords' ),
		)
	)
);

/*
 * Stand-ins for the OAuth branch's Connect\Links and Health\Checks, so the one-click
 * and "Fix it for me" screens can be checked before that branch lands. Only used when
 * the option tetherpress_demo_contracts is 1 and the real classes do not exist.
 */
final class TetherPress_Demo_Links {
	public static function all( string $mcp_url, string $site_name ): array {
		$out = array();
		foreach ( array( 'claude' => 'Claude', 'chatgpt' => 'ChatGPT' ) as $key => $name ) {
			$out[ $key ] = array(
				'name'      => $name,
				'url'       => 'claude' === $key ? 'https://claude.ai/settings/connectors?add=' . rawurlencode( $mcp_url ) : '',
				'steps'     => array(),
				'reachable' => true,
			);
		}
		return $out;
	}
}

final class TetherPress_Demo_Checks {
	public static function run( bool $fresh = false ): array {
		$fixed = (bool) get_option( 'tetherpress_demo_header_fixed', false );
		return array(
			array( 'id' => 'reach', 'status' => 'ok', 'title' => 'AI apps can reach your site', 'detail' => '', 'fix' => null ),
			array( 'id' => 'oauth', 'status' => 'ok', 'title' => 'Sign-in links work', 'detail' => '', 'fix' => null ),
			array( 'id' => 'auth_header', 'status' => $fixed ? 'ok' : 'warn', 'title' => $fixed ? 'Keys can sign in' : 'Your host removes the sign-in header', 'detail' => 'Common on cheaper hosting. We can add one line to .htaccess to fix it, and remove it again if you want.', 'fix' => $fixed ? null : 'htaccess' ),
			array( 'id' => 'wordfence', 'status' => 'warn', 'title' => 'Wordfence turns off app keys', 'detail' => 'Allow application passwords in Wordfence › Login Security, or connect with a sign-in link instead.', 'fix' => null, 'help' => 'https://www.wordfence.com/help/login-security/' ),
			array( 'id' => 'history', 'status' => 'ok', 'title' => 'History is being saved · 1,284 changes, 14 MB', 'detail' => '', 'fix' => null ),
			array( 'id' => 'versions', 'status' => 'ok', 'title' => 'PHP 8.2 and WordPress 6.9', 'detail' => '', 'fix' => null ),
		);
	}

	public static function fix( string $id ) {
		if ( 'auth_header' !== $id ) {
			return new WP_Error( 'not_implemented', 'This can’t be fixed automatically yet.' );
		}
		update_option( 'tetherpress_demo_header_fixed', true );
		return true;
	}
}

add_action(
	'plugins_loaded',
	static function () {
		if ( '1' !== (string) get_option( 'tetherpress_demo_contracts', '0' ) ) {
			return;
		}
		if ( ! class_exists( '\TetherPress\Connect\Links' ) ) {
			class_alias( 'TetherPress_Demo_Links', 'TetherPress\Connect\Links' );
		}
		if ( ! class_exists( '\TetherPress\Health\Checks' ) ) {
			class_alias( 'TetherPress_Demo_Checks', 'TetherPress\Health\Checks' );
		}
	},
	0
);

// Keep screenshots comparable with the design: no core update nag on TetherPress screens.
add_action(
	'admin_init',
	static function () {
		if ( isset( $_GET['page'] ) && str_starts_with( sanitize_key( wp_unslash( $_GET['page'] ) ), 'tetherpress' ) ) { // phpcs:ignore WordPress.Security.NonceVerification
			remove_action( 'admin_notices', 'update_nag', 3 );
			remove_action( 'network_admin_notices', 'update_nag', 3 );
		}
	}
);
