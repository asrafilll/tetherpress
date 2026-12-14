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
			static fn( $input ) => \TetherPress\Journal::write(
				'wordpress/update-tagline',
				static function ( \TetherPress\ChangeSet $cs ) use ( $input ) {
					$cs->option_before( 'blogdescription' );
					update_option( 'blogdescription', (string) ( $input['tagline'] ?? 'Kopi sangrai segar dari Bandung' ) );
					return array( 'ok' => true );
				}
			)
		);
	}
);

// Screenshots without installing every plugin: show some real packs as found. Their
// abilities are not registered (register() does nothing), only the Settings tab changes.
add_filter(
	'tetherpress_packs',
	static function ( $packs ) {
		if ( ! interface_exists( '\TetherPress\Packs\Pack' ) ) {
			return $packs;
		}
		foreach ( array( 'kadence', 'yoast', 'polylang', 'woocommerce', 'acf' ) as $id ) {
			if ( ! isset( $packs[ $id ] ) || $packs[ $id ]->detect() ) {
				continue;
			}
			$packs[ $id ] = new class( $packs[ $id ] ) implements \TetherPress\Packs\Pack {
				public function __construct( private \TetherPress\Packs\Pack $real ) {}
				public function id(): string { return $this->real->id(); }
				public function label(): string { return $this->real->label(); }
				public function description(): string { return $this->real->description(); }
				public function detect(): bool { return true; }
				public function register(): void {}
				public function abilities(): array { return $this->real->abilities(); }
			};
		}
		return $packs;
	}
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

// wp-env: the site's public port is not reachable from inside its container, so the
// health check's calls to itself would fail. Send them to the container's own port.
add_filter(
	'pre_http_request',
	static function ( $pre, $args, $url ) {
		$public = home_url();
		if ( false !== $pre || ! str_starts_with( $url, $public ) || ! preg_match( '#^http://localhost:\d+#', $public ) ) {
			return $pre;
		}
		return wp_remote_request( 'http://localhost' . substr( $url, strlen( $public ) ), $args );
	},
	10,
	3
);
