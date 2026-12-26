<?php
/**
 * Fixtures for bin/packs-smoke.mjs, run with `wp eval-file` in the wp-env dev site.
 * Prints JSON. Each part runs only when its plugin is active.
 *
 * @package CordWP
 */

$cordwp_out = array();

// Polylang: two languages.
if ( function_exists( 'PLL' ) && isset( PLL()->model->languages ) ) {
	foreach ( array( 'en_US', 'fr_FR' ) as $cordwp_locale ) {
		if ( ! PLL()->model->languages->get( substr( $cordwp_locale, 0, 2 ) ) ) {
			PLL()->model->languages->add(
				array(
					'locale'         => $cordwp_locale,
					'no_default_cat' => true,
				)
			);
		}
	}
	PLL()->model->clean_languages_cache();
	$cordwp_out['languages'] = pll_languages_list();
}

// ACF: a field group for posts, stored in the database.
if ( function_exists( 'acf_import_field_group' ) && function_exists( 'acf_get_field_group' ) && ! acf_get_field_group( 'group_tp_smoke' ) ) {
	acf_import_field_group(
		array(
			'key'      => 'group_tp_smoke',
			'title'    => 'CordWP smoke',
			'fields'   => array(
				array(
					'key'   => 'field_tp_smoke_subtitle',
					'name'  => 'cordwp_subtitle',
					'label' => 'Subtitle',
					'type'  => 'text',
				),
				array(
					'key'   => 'field_tp_smoke_rating',
					'name'  => 'cordwp_rating',
					'label' => 'Rating',
					'type'  => 'number',
					'min'   => 0,
					'max'   => 10,
				),
			),
			'location' => array(
				array(
					array(
						'param'    => 'post_type',
						'operator' => '==',
						'value'    => 'post',
					),
				),
			),
		)
	);
}

// WooCommerce: one processing order with contact and payment data.
if ( function_exists( 'wc_create_order' ) ) {
	$cordwp_product = new WC_Product_Simple();
	$cordwp_product->set_props(
		array(
			'name'          => 'Smoke mug',
			'regular_price' => '9',
			'status'        => 'publish',
		)
	);
	$cordwp_product->save();
	$cordwp_order = wc_create_order();
	$cordwp_order->set_billing_first_name( 'Smoke' );
	$cordwp_order->set_billing_email( 'smoke@example.com' );
	$cordwp_order->set_billing_phone( '+1 555 0100' );
	$cordwp_order->set_payment_method( 'bacs' );
	$cordwp_order->set_transaction_id( 'TX-SMOKE-SECRET' );
	$cordwp_order->add_product( $cordwp_product, 1 );
	$cordwp_order->calculate_totals();
	$cordwp_order->set_status( 'processing' );
	$cordwp_order->save();
	$cordwp_out['order_id'] = $cordwp_order->get_id();
}

echo wp_json_encode( $cordwp_out );
