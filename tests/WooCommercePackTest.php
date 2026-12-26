<?php
/**
 * WooCommerce pack.
 *
 * @package CordWP
 */

namespace CordWP\Tests;

use CordWP\Packs\WooCommercePack;

/**
 * @group packs
 * @covers \CordWP\Packs\WooCommercePack
 */
final class WooCommercePackTest extends PackTestCase {

	protected function pack_id(): string {
		return 'woocommerce';
	}

	private function product( array $props = array() ): int {
		$product = new \WC_Product_Simple();
		$product->set_props(
			$props + array(
				'name'          => 'Mug',
				'regular_price' => '10',
				'status'        => 'publish',
			)
		);
		return (int) $product->save();
	}

	private function order(): \WC_Order {
		$order = wc_create_order();
		$order->set_billing_first_name( 'Ada' );
		$order->set_billing_last_name( 'Lovelace' );
		$order->set_billing_email( 'ada@example.com' );
		$order->set_billing_phone( '+62 812 3456 7890' );
		$order->set_payment_method( 'bacs' );
		$order->set_transaction_id( 'TX-SECRET' );
		$order->add_product( wc_get_product( $this->product() ), 2 );
		$order->calculate_totals();
		$order->set_status( 'processing' );
		$order->save();
		return $order;
	}

	public function test_create_and_update_product_with_undo(): void {
		$this->need_plugin();
		$this->login( 'shop_manager' );
		$cat = self::factory()->term->create( array( 'taxonomy' => 'product_cat' ) );
		$img = $this->image();

		$preview = $this->run_ability(
			'cordwp/woocommerce-create-product',
			array(
				'name'    => 'Teapot',
				'dry_run' => true,
			)
		);
		$this->assertTrue( $preview['dry_run'] );

		$created = $this->run_ability(
			'cordwp/woocommerce-create-product',
			array(
				'name'           => 'Teapot',
				'regular_price'  => '25.50',
				'sale_price'     => 20,
				'sku'            => 'TEA-1',
				'stock_quantity' => 7,
				'category_ids'   => array( $cat ),
				'image_id'       => $img,
				'description'    => 'Long text',
			)
		);
		$this->assertIsArray( $created, is_wp_error( $created ) ? $created->get_error_message() : '' );
		$id      = $created['id'];
		$product = wc_get_product( $id );
		$this->assertSame( 'draft', $product->get_status() );
		$this->assertSame( '20', $product->get_sale_price() );
		$this->assertSame( 7, $product->get_stock_quantity() );
		$this->assertTrue( $product->get_manage_stock() );
		$this->assertSame( array( $cat ), $product->get_category_ids() );

		$this->assertErrorCode(
			'cordwp_sku_taken',
			$this->run_ability(
				'cordwp/woocommerce-create-product',
				array(
					'name' => 'Other',
					'sku'  => 'TEA-1',
				)
			)
		);
		$this->assertErrorCode(
			'cordwp_bad_price',
			$this->run_ability(
				'cordwp/woocommerce-update-product',
				array(
					'id'         => $id,
					'sale_price' => '30',
				)
			)
		);

		$updated = $this->run_ability(
			'cordwp/woocommerce-update-product',
			array(
				'id'             => $id,
				'name'           => 'Big teapot',
				'regular_price'  => '30',
				'sale_price'     => '',
				'stock_quantity' => 3,
				'status'         => 'publish',
			)
		);
		$this->assertIsArray( $updated, is_wp_error( $updated ) ? $updated->get_error_message() : '' );
		$this->assertSame( 'Teapot', $updated['changed']['name']['before'] );
		$this->assertSame( '30', wc_get_product( $id )->get_regular_price() );

		$undo = $this->undo( $updated['change_id'] );
		$this->assertIsArray( $undo, is_wp_error( $undo ) ? $undo->get_error_message() : '' );
		$product = wc_get_product( $id );
		$this->assertSame( 'Teapot', $product->get_name() );
		$this->assertSame( '25.50', $product->get_regular_price() );
		$this->assertSame( '20', $product->get_sale_price() );
		$this->assertSame( 7, $product->get_stock_quantity() );
		$this->assertSame( 'draft', $product->get_status() );

		$undo_create = $this->undo( $created['change_id'] );
		$this->assertIsArray( $undo_create, is_wp_error( $undo_create ) ? $undo_create->get_error_message() : '' );
		$this->assertSame( 'trash', get_post_status( $id ) );
	}

	public function test_list_and_get_products(): void {
		$this->need_plugin();
		$this->login( 'shop_manager' );
		$id   = $this->product( array( 'name' => 'Unique Blue Kettle' ) );
		$list = $this->run_ability( 'cordwp/woocommerce-list-products', array( 'search' => 'Unique Blue' ) );
		$this->assertSame( array( $id ), array_column( $list['items'], 'id' ) );
		$get = $this->run_ability( 'cordwp/woocommerce-get-product', array( 'id' => $id ) );
		$this->assertSame( 'Unique Blue Kettle', $get['name'] );
		$this->assertSame( '10', $get['regular_price'] );
	}

	public function test_list_hides_other_peoples_draft_products_and_undo_does_not_publish(): void {
		$this->need_plugin();
		add_role( 'cordwp_vendor', 'Vendor', array_fill_keys( array( 'read', 'edit_products', 'edit_published_products', 'delete_products', 'delete_published_products' ), true ) );
		$me = $this->login( 'cordwp_vendor' );

		$other_draft = $this->product(
			array(
				'name'   => 'Hidden Vendor Draft',
				'status' => 'draft',
			)
		);
		wp_update_post(
			array(
				'ID'          => $other_draft,
				'post_author' => self::factory()->user->create( array( 'role' => 'shop_manager' ) ),
			)
		);
		$mine = $this->product(
			array(
				'name'   => 'Hidden Vendor Mine',
				'status' => 'publish',
			)
		);
		wp_update_post(
			array(
				'ID'          => $mine,
				'post_author' => $me,
			)
		);

		$list = $this->run_ability( 'cordwp/woocommerce-list-products', array( 'search' => 'Hidden Vendor' ) );
		$this->assertIsArray( $list, is_wp_error( $list ) ? $list->get_error_message() : '' );
		$this->assertSame( array( $mine ), array_column( $list['items'], 'id' ) );

		// The vendor may take its own product offline, but undo must not publish it again.
		$can = \CordWP\Journal::adapter( WooCommercePack::TYPE_PRODUCT )['can'];
		$this->assertTrue( $can( (string) $mine, 'restore', array( 'status' => 'publish' ) ), 'already published: nothing to publish' );
		wp_update_post(
			array(
				'ID'          => $mine,
				'post_status' => 'draft',
			)
		);
		$this->assertWPError( $can( (string) $mine, 'restore', array( 'status' => 'publish' ) ) );
		$this->assertTrue( $can( (string) $mine, 'restore', array( 'status' => 'draft' ) ) );
		remove_role( 'cordwp_vendor' );
	}

	public function test_variable_product_prices_are_refused(): void {
		$this->need_plugin();
		$this->login( 'administrator' );
		$variable = new \WC_Product_Variable();
		$variable->set_name( 'Shirt' );
		$id = (int) $variable->save();
		$this->assertErrorCode(
			'cordwp_not_supported',
			$this->run_ability(
				'cordwp/woocommerce-update-product',
				array(
					'id'            => $id,
					'regular_price' => '5',
				)
			)
		);
	}

	public function test_orders_hide_payment_data_and_mask_contact(): void {
		// Refused calls carry their reason as a WP_Error, which WP_Ability::execute() reports as incorrect usage.
		$this->setExpectedIncorrectUsage( 'WP_Ability::execute' );
		$this->need_plugin();
		$order = $this->order();

		$this->login( 'shop_manager' );
		$full = $this->run_ability( 'cordwp/woocommerce-get-order', array( 'id' => $order->get_id() ) );
		$this->assertSame( 'ada@example.com', $full['billing']['email'] );
		$this->assertSame( 2, $full['line_items'][0]['quantity'] );
		$json = (string) wp_json_encode( $full );
		$this->assertStringNotContainsString( 'TX-SECRET', $json );
		$this->assertStringNotContainsString( 'bacs', $json );

		// A role that may edit orders but not manage WooCommerce sees masked contact details.
		$this->login( 'editor' );
		wp_get_current_user()->add_cap( 'edit_shop_orders' );
		$masked = $this->run_ability( 'cordwp/woocommerce-get-order', array( 'id' => $order->get_id() ) );
		$this->assertIsArray( $masked, is_wp_error( $masked ) ? $masked->get_error_message() : '' );
		$this->assertSame( 'a***@e***.com', $masked['billing']['email'] );
		$this->assertSame( '***7890', $masked['billing']['phone'] );
		$list = $this->run_ability( 'cordwp/woocommerce-list-orders', array( 'status' => 'processing' ) );
		$this->assertContains( $order->get_id(), array_column( $list['items'], 'id' ) );
		$this->assertSame( 'a***@e***.com', $list['items'][0]['email'] );

		$this->login( 'author' );
		$this->assertWPError( $this->run_ability( 'cordwp/woocommerce-list-orders' ) );
	}

	public function test_order_status_and_note_with_undo(): void {
		$this->need_plugin();
		$order = $this->order();
		$id    = $order->get_id();
		$this->login( 'shop_manager' );
		$before_notes = count( wc_get_order_notes( array( 'order_id' => $id ) ) );

		$this->assertErrorCode(
			'cordwp_bad_status',
			$this->run_ability(
				'cordwp/woocommerce-update-order-status',
				array(
					'id'     => $id,
					'status' => 'shipped-to-mars',
				)
			)
		);
		$result = $this->run_ability(
			'cordwp/woocommerce-update-order-status',
			array(
				'id'     => $id,
				'status' => 'completed',
				'note'   => 'Packed.',
			)
		);
		$this->assertIsArray( $result, is_wp_error( $result ) ? $result->get_error_message() : '' );
		$this->assertSame( 'completed', wc_get_order( $id )->get_status() );
		$this->assertNotEmpty( $result['notes_added'] );

		$undo = $this->undo( $result['change_id'] );
		$this->assertIsArray( $undo, is_wp_error( $undo ) ? $undo->get_error_message() : '' );
		$this->assertSame( 'processing', wc_get_order( $id )->get_status() );
		foreach ( $result['notes_added'] as $note_id ) {
			$this->assertNull( get_comment( $note_id ), 'notes from the status change are removed' );
		}

		$note = $this->run_ability(
			'cordwp/woocommerce-add-order-note',
			array(
				'id'   => $id,
				'note' => 'Call the customer.',
			)
		);
		$this->assertIsArray( $note, is_wp_error( $note ) ? $note->get_error_message() : '' );
		$this->assertNotNull( get_comment( $note['note_id'] ) );
		$this->assertIsArray( $this->undo( $note['change_id'] ) );
		$this->assertNull( get_comment( $note['note_id'] ) );
		$this->assertGreaterThanOrEqual( $before_notes, count( wc_get_order_notes( array( 'order_id' => $id ) ) ) );
	}

	public function test_mask_helpers(): void {
		$this->assertSame( 'j***@e***.uk', WooCommercePack::mask_email( 'john@example.co.uk' ) );
		$this->assertSame( '', WooCommercePack::mask_email( '' ) );
		$this->assertSame( '***4321', WooCommercePack::mask_phone( '(555) 987-4321' ) );
	}

	public function test_undo_refuses_without_woocommerce(): void {
		if ( CORDWP_TESTS_PACK_PLUGINS ) {
			$this->markTestSkipped( 'Runs only without the pack plugins.' );
		}
		$this->login( 'administrator' );
		$this->assert_type_refuses_without_plugin( WooCommercePack::TYPE_PRODUCT, '123' );
		$this->assert_type_refuses_without_plugin( WooCommercePack::TYPE_ORDER_STATUS, '123' );
	}
}
