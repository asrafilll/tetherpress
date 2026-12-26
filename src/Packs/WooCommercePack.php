<?php
/**
 * WooCommerce pack: products and orders through WooCommerce's CRUD classes.
 *
 * Orders never include payment data. Customer email and phone are masked unless
 * the user can manage WooCommerce. Undo covers product field edits, created
 * products, order status changes and order notes added here.
 *
 * @package CordWP
 */

declare(strict_types=1);

namespace CordWP\Packs;

use CordWP\Abilities\Visibility;
use CordWP\ChangeSet;
use CordWP\Journal;
use WP_Error;

/**
 * WooCommerce.
 */
final class WooCommercePack extends BasePack {

	public const TYPE_PRODUCT      = 'cordwp-wc-product';
	public const TYPE_ORDER_STATUS = 'cordwp-wc-order-status';
	public const TYPE_ORDER_NOTE   = 'cordwp-wc-order-note';

	private const PRODUCT_STATUSES = array( 'draft', 'pending', 'private', 'publish' );
	private const STOCK_STATUSES   = array( 'instock', 'outofstock', 'onbackorder' );

	/** Product fields that only apply to simple products (variable products keep them on variations). */
	private const SIMPLE_ONLY = array( 'regular_price', 'sale_price', 'manage_stock', 'stock_quantity', 'stock_status' );

	public function id(): string {
		return 'woocommerce';
	}

	public function label(): string {
		return 'WooCommerce';
	}

	public function description(): string {
		return __( 'List, create and edit simple products, read orders, change order status and add order notes.', 'cordwp' );
	}

	public function detect(): bool {
		return self::available();
	}

	/** Whether the WooCommerce CRUD API is loaded. */
	public static function available(): bool {
		return function_exists( 'wc_get_product' ) && function_exists( 'wc_get_products' ) && function_exists( 'wc_get_order' )
			&& function_exists( 'wc_get_orders' ) && class_exists( '\WC_Product_Simple' );
	}

	protected function definitions(): array {
		$product_fields = array(
			'name'              => array( 'type' => 'string' ),
			'regular_price'     => array(
				'type'        => array( 'string', 'number' ),
				'description' => 'Price in the shop currency, like "19.90". Empty clears it.',
			),
			'sale_price'        => array(
				'type'        => array( 'string', 'number' ),
				'description' => 'Lower price while on sale. Empty ends the sale.',
			),
			'sku'               => array( 'type' => 'string' ),
			'manage_stock'      => array( 'type' => 'boolean' ),
			'stock_quantity'    => array(
				'type'        => 'integer',
				'description' => 'Units in stock. Turns on stock management.',
			),
			'stock_status'      => array(
				'type' => 'string',
				'enum' => self::STOCK_STATUSES,
			),
			'status'            => array(
				'type' => 'string',
				'enum' => self::PRODUCT_STATUSES,
			),
			'description'       => array(
				'type'        => 'string',
				'description' => 'Long description (HTML or block markup).',
			),
			'short_description' => array( 'type' => 'string' ),
			'category_ids'      => array(
				'type'        => 'array',
				'items'       => array(
					'type'    => 'integer',
					'minimum' => 1,
				),
				'description' => 'Product category ids. Replaces the current categories.',
			),
			'image_id'          => array(
				'type'        => 'integer',
				'minimum'     => 0,
				'description' => 'Main image: media library image id, 0 removes it.',
			),
			'gallery_image_ids' => array(
				'type'  => 'array',
				'items' => array(
					'type'    => 'integer',
					'minimum' => 1,
				),
			),
			'dry_run'           => Support::dry_run_property(),
		);

		$create                      = $product_fields;
		$create['status']['default'] = 'draft';

		$read = array(
			'readonly'   => true,
			'idempotent' => true,
		);

		return array(
			'list-products'       => array(
				'label'       => __( 'List products', 'cordwp' ),
				'description' => __( 'WooCommerce products, newest first, with price and stock. Returns ids for cordwp/woocommerce-get-product.', 'cordwp' ),
				'input'       => Support::schema(
					array(
						'search'      => array( 'type' => 'string' ),
						'status'      => array(
							'type'    => 'string',
							'enum'    => array_merge( self::PRODUCT_STATUSES, array( 'any' ) ),
							'default' => 'any',
						),
						'category_id' => array(
							'type'    => 'integer',
							'minimum' => 1,
						),
						'per_page'    => array(
							'type'    => 'integer',
							'minimum' => 1,
							'maximum' => 50,
							'default' => 20,
						),
						'page'        => array(
							'type'    => 'integer',
							'minimum' => 1,
							'default' => 1,
						),
					)
				),
				'execute'     => array( $this, 'list_products' ),
				'permission'  => static fn(): bool => current_user_can( 'edit_products' ),
				'annotations' => $read,
			),
			'get-product'         => array(
				'label'       => __( 'Get product', 'cordwp' ),
				'description' => __( 'One WooCommerce product with prices, stock, descriptions, categories and images.', 'cordwp' ),
				'input'       => Support::schema( array( 'id' => Support::id_property( 'Product id.' ) ), array( 'id' ) ),
				'execute'     => array( $this, 'get_product' ),
				'permission'  => array( Support::class, 'can_edit_post' ),
				'annotations' => $read,
			),
			'create-product'      => array(
				'label'       => __( 'Create product', 'cordwp' ),
				'description' => __( 'Create a simple WooCommerce product. Saved as a draft unless status says otherwise. Returns the new id and a change_id for cordwp/undo.', 'cordwp' ),
				'input'       => Support::schema( $create, array( 'name' ) ),
				'execute'     => array( $this, 'create_product' ),
				'permission'  => static fn(): bool => current_user_can( 'edit_products' ),
				'annotations' => array(),
			),
			'update-product'      => array(
				'label'       => __( 'Update product', 'cordwp' ),
				'description' => __( 'Change fields of a WooCommerce product. Only fields you pass change; prices and stock only on simple products. Returns a diff and a change_id for cordwp/undo.', 'cordwp' ),
				'input'       => Support::schema( array( 'id' => Support::id_property( 'Product id.' ) ) + $product_fields, array( 'id' ) ),
				'execute'     => array( $this, 'update_product' ),
				'permission'  => array( Support::class, 'can_edit_post' ),
				'annotations' => array( 'idempotent' => true ),
			),
			'list-orders'         => array(
				'label'       => __( 'List orders', 'cordwp' ),
				'description' => __( 'WooCommerce orders, newest first: number, status, total, customer name. No payment data.', 'cordwp' ),
				'input'       => Support::schema(
					array(
						'status'   => array(
							'type'        => 'string',
							'description' => 'Order status like processing or completed. Default: all.',
						),
						'per_page' => array(
							'type'    => 'integer',
							'minimum' => 1,
							'maximum' => 50,
							'default' => 20,
						),
						'page'     => array(
							'type'    => 'integer',
							'minimum' => 1,
							'default' => 1,
						),
					)
				),
				'execute'     => array( $this, 'list_orders' ),
				'permission'  => static fn(): bool => current_user_can( 'edit_shop_orders' ),
				'annotations' => $read,
			),
			'get-order'           => array(
				'label'       => __( 'Get order', 'cordwp' ),
				'description' => __( 'One WooCommerce order: items, totals, addresses and notes. No payment data; email and phone are masked unless you can manage WooCommerce.', 'cordwp' ),
				'input'       => Support::schema( array( 'id' => Support::id_property( 'Order id.' ) ), array( 'id' ) ),
				'execute'     => array( $this, 'get_order' ),
				'permission'  => static fn(): bool => current_user_can( 'edit_shop_orders' ),
				'annotations' => $read,
			),
			'update-order-status' => array(
				'label'       => __( 'Update order status', 'cordwp' ),
				'description' => __( 'Change an order\'s status, with an optional note. WooCommerce may email the customer about the new status; undo cannot take an email back. Returns a change_id for cordwp/undo.', 'cordwp' ),
				'input'       => Support::schema(
					array(
						'id'      => Support::id_property( 'Order id.' ),
						'status'  => array(
							'type'        => 'string',
							'description' => 'New status, like processing, completed, on-hold or cancelled.',
						),
						'note'    => array(
							'type'        => 'string',
							'description' => 'Private note added with the status change.',
						),
						'dry_run' => Support::dry_run_property(),
					),
					array( 'id', 'status' )
				),
				'execute'     => array( $this, 'update_order_status' ),
				'permission'  => static fn(): bool => current_user_can( 'edit_shop_orders' ),
				'annotations' => array( 'idempotent' => true ),
			),
			'add-order-note'      => array(
				'label'       => __( 'Add order note', 'cordwp' ),
				'description' => __( 'Add a note to an order. Private by default; customer_note=true also emails it to the customer, which undo cannot take back. Returns a change_id for cordwp/undo.', 'cordwp' ),
				'input'       => Support::schema(
					array(
						'id'            => Support::id_property( 'Order id.' ),
						'note'          => array( 'type' => 'string' ),
						'customer_note' => array(
							'type'    => 'boolean',
							'default' => false,
						),
						'dry_run'       => Support::dry_run_property(),
					),
					array( 'id', 'note' )
				),
				'execute'     => array( $this, 'add_order_note' ),
				'permission'  => static fn(): bool => current_user_can( 'edit_shop_orders' ),
				'annotations' => array(),
			),
		);
	}

	/* ----------------------------------------------------------- products */

	/**
	 * The fields this pack edits, read through the product object ('edit' context, no filters).
	 *
	 * @return array<string, mixed>|null
	 */
	public static function product_state( int $id ): ?array {
		$product = wc_get_product( $id );
		if ( ! $product instanceof \WC_Product ) {
			return null;
		}
		$categories = array_map( 'intval', (array) $product->get_category_ids( 'edit' ) );
		sort( $categories );
		$stock = $product->get_stock_quantity( 'edit' );
		return array(
			'name'              => (string) $product->get_name( 'edit' ),
			'status'            => (string) $product->get_status( 'edit' ),
			'slug'              => (string) $product->get_slug( 'edit' ),
			'sku'               => (string) $product->get_sku( 'edit' ),
			'regular_price'     => (string) $product->get_regular_price( 'edit' ),
			'sale_price'        => (string) $product->get_sale_price( 'edit' ),
			'manage_stock'      => (bool) $product->get_manage_stock( 'edit' ),
			'stock_quantity'    => null === $stock ? null : (int) $stock,
			'stock_status'      => (string) $product->get_stock_status( 'edit' ),
			'description'       => (string) $product->get_description( 'edit' ),
			'short_description' => (string) $product->get_short_description( 'edit' ),
			'category_ids'      => $categories,
			'image_id'          => (int) $product->get_image_id( 'edit' ),
			'gallery_image_ids' => array_map( 'intval', (array) $product->get_gallery_image_ids( 'edit' ) ),
		);
	}

	/**
	 * Applies state fields to a product object (no save).
	 *
	 * @param \WC_Product          $product Product.
	 * @param array<string, mixed> $fields  Fields from product_state().
	 */
	private static function apply( \WC_Product $product, array $fields ): void {
		$setters = array(
			'name'              => 'set_name',
			'status'            => 'set_status',
			'slug'              => 'set_slug',
			'sku'               => 'set_sku',
			'regular_price'     => 'set_regular_price',
			'sale_price'        => 'set_sale_price',
			'manage_stock'      => 'set_manage_stock',
			'stock_quantity'    => 'set_stock_quantity',
			'stock_status'      => 'set_stock_status',
			'description'       => 'set_description',
			'short_description' => 'set_short_description',
			'category_ids'      => 'set_category_ids',
			'image_id'          => 'set_image_id',
			'gallery_image_ids' => 'set_gallery_image_ids',
		);
		foreach ( $setters as $field => $setter ) {
			if ( array_key_exists( $field, $fields ) && method_exists( $product, $setter ) ) {
				$product->{$setter}( $fields[ $field ] );
			}
		}
	}

	/**
	 * Product summary for lists.
	 *
	 * @return array<string, mixed>
	 */
	private static function summary( \WC_Product $product ): array {
		$stock = $product->get_stock_quantity();
		return array(
			'id'             => $product->get_id(),
			'name'           => $product->get_name(),
			'type'           => $product->get_type(),
			'status'         => $product->get_status(),
			'sku'            => $product->get_sku(),
			'price'          => (string) $product->get_price(),
			'regular_price'  => (string) $product->get_regular_price(),
			'sale_price'     => (string) $product->get_sale_price(),
			'on_sale'        => $product->is_on_sale(),
			'stock_status'   => $product->get_stock_status(),
			'stock_quantity' => null === $stock ? null : (int) $stock,
			'link'           => get_permalink( $product->get_id() ),
		);
	}

	/**
	 * @param array<string, mixed> $input Input.
	 * @return array<string, mixed>|WP_Error
	 */
	public function list_products( array $input = array() ) {
		if ( ! self::available() ) {
			return Support::unavailable( $this->label() );
		}
		$status = (string) ( $input['status'] ?? 'any' );
		$args   = array(
			'limit'    => (int) ( $input['per_page'] ?? 20 ),
			'page'     => (int) ( $input['page'] ?? 1 ),
			'paginate' => true,
			'status'   => 'any' === $status ? self::PRODUCT_STATUSES : $status,
			'orderby'  => 'date',
			'order'    => 'DESC',
		);
		if ( ! empty( $input['search'] ) ) {
			$args['s'] = (string) $input['search'];
		}
		if ( ! empty( $input['category_id'] ) ) {
			$term = get_term( (int) $input['category_id'], 'product_cat' );
			if ( ! $term instanceof \WP_Term ) {
				return Support::error( 'cordwp_bad_term', __( 'Unknown product category.', 'cordwp' ) );
			}
			$args['category'] = array( $term->slug );
		}
		// Drafts, pending and private products of other people only for roles that may edit or read them.
		$type   = get_post_type_object( 'product' );
		$result = $type ? Visibility::scoped( $type, static fn() => wc_get_products( $args ) ) : wc_get_products( $args );
		$items  = array();
		$list   = is_object( $result ) && isset( $result->products ) ? (array) $result->products : (array) $result;
		foreach ( $list as $product ) {
			if ( $product instanceof \WC_Product && Visibility::can_read( $product->get_id() ) ) {
				$items[] = self::summary( $product );
			}
		}
		return array(
			'total' => is_object( $result ) && isset( $result->total ) ? (int) $result->total : count( $items ),
			'pages' => is_object( $result ) && isset( $result->max_num_pages ) ? (int) $result->max_num_pages : 1,
			'items' => $items,
		);
	}

	/**
	 * @param array<string, mixed> $input Input.
	 * @return array<string, mixed>|WP_Error
	 */
	public function get_product( array $input ) {
		if ( ! self::available() ) {
			return Support::unavailable( $this->label() );
		}
		$product = wc_get_product( (int) $input['id'] );
		if ( ! $product instanceof \WC_Product ) {
			return Support::error( 'cordwp_not_found', __( 'Product not found.', 'cordwp' ), 404 );
		}
		$state      = (array) self::product_state( $product->get_id() );
		$categories = array();
		foreach ( $state['category_ids'] as $term_id ) {
			$term         = get_term( (int) $term_id, 'product_cat' );
			$categories[] = array(
				'id'   => (int) $term_id,
				'name' => $term instanceof \WP_Term ? $term->name : '',
			);
		}
		return self::summary( $product ) + array(
			'manage_stock'      => $state['manage_stock'],
			'description'       => $state['description'],
			'short_description' => $state['short_description'],
			'categories'        => $categories,
			'image_id'          => $state['image_id'],
			'gallery_image_ids' => $state['gallery_image_ids'],
			'edit_url'          => get_edit_post_link( $product->get_id(), 'raw' ),
		);
	}

	/**
	 * Validates product input against the current state. Dry run and write share it.
	 *
	 * @param array<string, mixed>      $input   Input.
	 * @param array<string, mixed>|null $current Current state, null when creating.
	 * @param int                       $id      Product id (0 when creating).
	 * @param string                    $type    Product type.
	 * @return array<string, mixed>|WP_Error Fields to set.
	 */
	private static function prepare_product( array $input, ?array $current, int $id, string $type ) {
		$set = array();

		foreach ( array( 'name', 'description', 'short_description' ) as $field ) {
			if ( array_key_exists( $field, $input ) ) {
				$set[ $field ] = (string) $input[ $field ];
			}
		}
		if ( array_key_exists( 'name', $set ) && '' === trim( $set['name'] ) ) {
			return Support::error( 'cordwp_empty', __( 'A product needs a name.', 'cordwp' ) );
		}

		if ( array_key_exists( 'status', $input ) ) {
			$set['status'] = (string) $input['status'];
		}
		if ( in_array( $set['status'] ?? '', array( 'publish', 'private' ), true ) && ! current_user_can( 'publish_products' ) ) {
			return Support::forbidden( __( 'You cannot publish products. Save it as a draft or pending instead.', 'cordwp' ) );
		}

		if ( 'simple' !== $type ) {
			$blocked = array_intersect( self::SIMPLE_ONLY, array_keys( $input ) );
			if ( $blocked ) {
				/* translators: 1: product type. 2: field names. */
				return Support::error( 'cordwp_not_supported', sprintf( __( 'This is a %1$s product; change %2$s on its variations in wp-admin. Only simple products are supported here.', 'cordwp' ), $type, implode( ', ', $blocked ) ), 501 );
			}
		}

		foreach ( array( 'regular_price', 'sale_price' ) as $field ) {
			if ( ! array_key_exists( $field, $input ) ) {
				continue;
			}
			$raw = trim( (string) $input[ $field ] );
			if ( '' !== $raw && ( ! is_numeric( $raw ) || (float) $raw < 0 ) ) {
				/* translators: %s: field name. */
				return Support::error( 'cordwp_bad_price', sprintf( __( '%s must be a number like 19.90, or empty.', 'cordwp' ), $field ) );
			}
			$set[ $field ] = '' === $raw ? '' : (string) wc_format_decimal( $raw );
		}
		$regular = $set['regular_price'] ?? ( $current['regular_price'] ?? '' );
		$sale    = $set['sale_price'] ?? ( $current['sale_price'] ?? '' );
		if ( '' !== $sale && ( '' === $regular || (float) $sale >= (float) $regular ) ) {
			return Support::error( 'cordwp_bad_price', __( 'The sale price must be lower than the regular price.', 'cordwp' ) );
		}

		if ( array_key_exists( 'sku', $input ) ) {
			$sku = trim( (string) $input['sku'] );
			if ( '' !== $sku && function_exists( 'wc_product_has_unique_sku' ) && ! wc_product_has_unique_sku( $id, $sku ) ) {
				return Support::error( 'cordwp_sku_taken', __( 'Another product already uses that SKU.', 'cordwp' ), 409 );
			}
			$set['sku'] = $sku;
		}

		if ( array_key_exists( 'manage_stock', $input ) ) {
			$set['manage_stock'] = (bool) $input['manage_stock'];
		}
		if ( array_key_exists( 'stock_quantity', $input ) ) {
			if ( array_key_exists( 'manage_stock', $set ) && ! $set['manage_stock'] ) {
				return Support::error( 'cordwp_bad_value', __( 'stock_quantity needs manage_stock on.', 'cordwp' ) );
			}
			$set['manage_stock']   = true;
			$set['stock_quantity'] = (int) $input['stock_quantity'];
		}
		if ( array_key_exists( 'stock_status', $input ) ) {
			$set['stock_status'] = (string) $input['stock_status'];
		}

		if ( array_key_exists( 'category_ids', $input ) ) {
			$ids = array_values( array_unique( array_map( 'intval', (array) $input['category_ids'] ) ) );
			foreach ( $ids as $term_id ) {
				if ( ! get_term( $term_id, 'product_cat' ) instanceof \WP_Term ) {
					/* translators: %d: term id. */
					return Support::error( 'cordwp_bad_term', sprintf( __( 'Product category %d does not exist.', 'cordwp' ), $term_id ) );
				}
			}
			sort( $ids );
			$set['category_ids'] = $ids;
		}
		if ( array_key_exists( 'image_id', $input ) ) {
			$image = Support::image_id( $input['image_id'], 'image_id' );
			if ( is_wp_error( $image ) ) {
				return $image;
			}
			$set['image_id'] = $image;
		}
		if ( array_key_exists( 'gallery_image_ids', $input ) ) {
			$gallery = array();
			foreach ( (array) $input['gallery_image_ids'] as $image_id ) {
				$image = Support::image_id( $image_id, 'gallery_image_ids' );
				if ( is_wp_error( $image ) ) {
					return $image;
				}
				$gallery[] = $image;
			}
			$set['gallery_image_ids'] = array_values( array_unique( $gallery ) );
		}

		return $set;
	}

	/**
	 * @param array<string, mixed> $input Input.
	 * @return array<string, mixed>|WP_Error
	 */
	public function create_product( array $input ) {
		if ( ! self::available() ) {
			return Support::unavailable( $this->label() );
		}
		$input += array( 'status' => 'draft' );
		$set    = self::prepare_product( $input, null, 0, 'simple' );
		if ( is_wp_error( $set ) ) {
			return $set;
		}
		if ( ! empty( $input['dry_run'] ) ) {
			return array(
				'dry_run'     => true,
				'will_create' => array_map( array( Support::class, 'clip' ), $set ),
			);
		}
		return Journal::write(
			$this->name( 'create-product' ),
			static function ( ChangeSet $cs ) use ( $set ) {
				$product = new \WC_Product_Simple();
				self::apply( $product, $set );
				$id = (int) $product->save();
				if ( ! $id ) {
					return Support::error( 'cordwp_write_failed', __( 'WooCommerce did not create the product.', 'cordwp' ), 500 );
				}
				$cs->post_created( $id );
				return array( 'dry_run' => false ) + self::saved( $id, $set );
			}
		);
	}

	/**
	 * @param array<string, mixed> $input Input.
	 * @return array<string, mixed>|WP_Error
	 */
	public function update_product( array $input ) {
		if ( ! self::available() ) {
			return Support::unavailable( $this->label() );
		}
		$id      = (int) $input['id'];
		$product = wc_get_product( $id );
		if ( ! $product instanceof \WC_Product ) {
			return Support::error( 'cordwp_not_found', __( 'Product not found.', 'cordwp' ), 404 );
		}
		$current = (array) self::product_state( $id );
		$set     = self::prepare_product( $input, $current, $id, $product->get_type() );
		if ( is_wp_error( $set ) ) {
			return $set;
		}
		$diff = array();
		foreach ( $set as $field => $value ) {
			if ( $current[ $field ] !== $value ) {
				$diff[ $field ] = array(
					'before' => Support::clip( $current[ $field ] ),
					'after'  => Support::clip( $value ),
				);
			} else {
				unset( $set[ $field ] );
			}
		}
		if ( ! $diff ) {
			return array(
				'dry_run' => ! empty( $input['dry_run'] ),
				'id'      => $id,
				'changed' => array(),
				'message' => 'Nothing to change: the values you passed match what is saved.',
			);
		}
		if ( ! empty( $input['dry_run'] ) ) {
			return array(
				'dry_run' => true,
				'id'      => $id,
				'changed' => $diff,
			);
		}
		return Journal::write(
			$this->name( 'update-product' ),
			static function ( ChangeSet $cs ) use ( $id, $set, $diff ) {
				$cs->capture( self::TYPE_PRODUCT, (string) $id );
				$product = wc_get_product( $id );
				if ( ! $product instanceof \WC_Product ) {
					return Support::error( 'cordwp_not_found', __( 'Product not found.', 'cordwp' ), 404 );
				}
				self::apply( $product, $set );
				$product->save();
				return array(
					'dry_run' => false,
					'changed' => $diff,
				) + self::saved( $id, $set );
			}
		);
	}

	/**
	 * Saved values read back, plus what WooCommerce changed.
	 *
	 * @param int                  $id  Product id.
	 * @param array<string, mixed> $set Values asked for.
	 * @return array<string, mixed>
	 */
	private static function saved( int $id, array $set ): array {
		clean_post_cache( $id );
		$state    = (array) self::product_state( $id );
		$adjusted = array();
		foreach ( $set as $field => $value ) {
			if ( ( $state[ $field ] ?? null ) !== $value ) {
				$adjusted[] = array(
					'field' => $field,
					'asked' => Support::clip( $value ),
					'saved' => Support::clip( $state[ $field ] ?? null ),
					'why'   => 'WooCommerce changed the value when saving (for example, stock status follows the stock quantity).',
				);
			}
		}
		$out = array(
			'id'       => $id,
			'saved'    => array_map( array( Support::class, 'clip' ), $state ),
			'link'     => get_permalink( $id ),
			'edit_url' => get_edit_post_link( $id, 'raw' ),
		);
		if ( $adjusted ) {
			$out['adjusted'] = $adjusted;
		}
		return $out;
	}

	/* ------------------------------------------------------------- orders */

	/** j***@e***.com */
	public static function mask_email( string $email ): string {
		if ( '' === $email || ! str_contains( $email, '@' ) ) {
			return '' === $email ? '' : '***';
		}
		list( $user, $domain ) = explode( '@', $email, 2 );
		$dot                   = strrpos( $domain, '.' );
		$host                  = false === $dot ? $domain : substr( $domain, 0, $dot );
		$tld                   = false === $dot ? '' : substr( $domain, $dot );
		return mb_substr( $user, 0, 1 ) . '***@' . mb_substr( $host, 0, 1 ) . '***' . $tld;
	}

	/** ***1234 */
	public static function mask_phone( string $phone ): string {
		$digits = preg_replace( '/\D+/', '', $phone );
		return '' === (string) $digits ? '' : '***' . substr( (string) $digits, -4 );
	}

	/** Whether the user sees customer email and phone in full. */
	private static function show_contact(): bool {
		return current_user_can( 'manage_woocommerce' );
	}

	/**
	 * Address without payment data; email and phone masked unless allowed.
	 *
	 * @param \WC_Order $order Order.
	 * @param string    $kind  billing or shipping.
	 * @return array<string, string>
	 */
	private static function address( \WC_Order $order, string $kind ): array {
		$fields = array( 'first_name', 'last_name', 'company', 'address_1', 'address_2', 'city', 'state', 'postcode', 'country' );
		if ( 'billing' === $kind ) {
			$fields[] = 'email';
			$fields[] = 'phone';
		} else {
			$fields[] = 'phone';
		}
		$out  = array();
		$show = self::show_contact();
		foreach ( $fields as $field ) {
			$getter = 'get_' . $kind . '_' . $field;
			$value  = method_exists( $order, $getter ) ? (string) $order->{$getter}( 'edit' ) : '';
			if ( ! $show && 'email' === $field ) {
				$value = self::mask_email( $value );
			} elseif ( ! $show && 'phone' === $field ) {
				$value = self::mask_phone( $value );
			}
			$out[ $field ] = $value;
		}
		return $out;
	}

	/**
	 * Order summary for lists.
	 *
	 * @return array<string, mixed>
	 */
	private static function order_summary( \WC_Order $order ): array {
		$created = $order->get_date_created();
		$email   = (string) $order->get_billing_email( 'edit' );
		return array(
			'id'       => $order->get_id(),
			'number'   => (string) $order->get_order_number(),
			'status'   => $order->get_status(),
			'created'  => $created ? $created->format( DATE_ATOM ) : null,
			'total'    => (string) $order->get_total( 'edit' ),
			'currency' => $order->get_currency( 'edit' ),
			'customer' => trim( $order->get_billing_first_name( 'edit' ) . ' ' . $order->get_billing_last_name( 'edit' ) ),
			'email'    => self::show_contact() ? $email : self::mask_email( $email ),
			'items'    => $order->get_item_count(),
		);
	}

	/**
	 * Order statuses without the wc- prefix: status => label.
	 *
	 * @return array<string, string>
	 */
	private static function order_statuses(): array {
		$out = array();
		foreach ( (array) wc_get_order_statuses() as $key => $label ) {
			$out[ (string) preg_replace( '/^wc-/', '', (string) $key ) ] = (string) $label;
		}
		return $out;
	}

	/** @return \WC_Order|WP_Error */
	private static function order( int $id ) {
		$order = wc_get_order( $id );
		if ( ! $order instanceof \WC_Order ) {
			return Support::error( 'cordwp_not_found', __( 'Order not found.', 'cordwp' ), 404 );
		}
		return $order;
	}

	/**
	 * @param array<string, mixed> $input Input.
	 * @return array<string, mixed>|WP_Error
	 */
	public function list_orders( array $input = array() ) {
		if ( ! self::available() ) {
			return Support::unavailable( $this->label() );
		}
		$args = array(
			'limit'    => (int) ( $input['per_page'] ?? 20 ),
			'page'     => (int) ( $input['page'] ?? 1 ),
			'paginate' => true,
			'type'     => 'shop_order',
			'orderby'  => 'date',
			'order'    => 'DESC',
		);
		if ( ! empty( $input['status'] ) ) {
			$status = preg_replace( '/^wc-/', '', (string) $input['status'] );
			if ( ! isset( self::order_statuses()[ $status ] ) ) {
				/* translators: %s: list of statuses. */
				return Support::error( 'cordwp_bad_status', sprintf( __( 'Unknown order status. Use one of: %s.', 'cordwp' ), implode( ', ', array_keys( self::order_statuses() ) ) ) );
			}
			$args['status'] = array( $status );
		}
		$result = wc_get_orders( $args );
		$list   = is_object( $result ) && isset( $result->orders ) ? (array) $result->orders : (array) $result;
		$items  = array();
		foreach ( $list as $order ) {
			if ( $order instanceof \WC_Order ) {
				$items[] = self::order_summary( $order );
			}
		}
		return array(
			'total'    => is_object( $result ) && isset( $result->total ) ? (int) $result->total : count( $items ),
			'pages'    => is_object( $result ) && isset( $result->max_num_pages ) ? (int) $result->max_num_pages : 1,
			'items'    => $items,
			'statuses' => self::order_statuses(),
		);
	}

	/**
	 * @param array<string, mixed> $input Input.
	 * @return array<string, mixed>|WP_Error
	 */
	public function get_order( array $input ) {
		if ( ! self::available() ) {
			return Support::unavailable( $this->label() );
		}
		$order = self::order( (int) $input['id'] );
		if ( is_wp_error( $order ) ) {
			return $order;
		}
		$items = array();
		foreach ( $order->get_items() as $item ) {
			if ( ! $item instanceof \WC_Order_Item_Product ) {
				continue;
			}
			$product = $item->get_product();
			$items[] = array(
				'name'         => $item->get_name(),
				'product_id'   => $item->get_product_id(),
				'variation_id' => $item->get_variation_id(),
				'sku'          => $product instanceof \WC_Product ? $product->get_sku() : '',
				'quantity'     => $item->get_quantity(),
				'subtotal'     => (string) $item->get_subtotal(),
				'total'        => (string) $item->get_total(),
			);
		}
		$notes = array();
		if ( function_exists( 'wc_get_order_notes' ) ) {
			foreach ( (array) wc_get_order_notes(
				array(
					'order_id' => $order->get_id(),
					'limit'    => 20,
				)
			) as $note ) {
				$notes[] = array(
					'id'            => (int) $note->id,
					'content'       => (string) $note->content,
					'customer_note' => (bool) $note->customer_note,
					'added_by'      => (string) $note->added_by,
					'date'          => $note->date_created instanceof \DateTimeInterface ? $note->date_created->format( DATE_ATOM ) : null,
				);
			}
		}
		return self::order_summary( $order ) + array(
			'totals'        => array(
				'subtotal' => (string) $order->get_subtotal(),
				'discount' => (string) $order->get_discount_total( 'edit' ),
				'shipping' => (string) $order->get_shipping_total( 'edit' ),
				'tax'      => (string) $order->get_total_tax( 'edit' ),
				'total'    => (string) $order->get_total( 'edit' ),
			),
			'line_items'    => $items,
			'billing'       => self::address( $order, 'billing' ),
			'shipping'      => self::address( $order, 'shipping' ),
			'customer_id'   => $order->get_customer_id(),
			'customer_note' => $order->get_customer_note( 'edit' ),
			'notes'         => $notes,
			'statuses'      => self::order_statuses(),
			'contact'       => self::show_contact() ? 'full' : 'masked',
		);
	}

	/**
	 * Note ids on an order.
	 *
	 * @return int[]
	 */
	private static function note_ids( int $order_id ): array {
		if ( ! function_exists( 'wc_get_order_notes' ) ) {
			return array();
		}
		$ids = array();
		foreach ( (array) wc_get_order_notes( array( 'order_id' => $order_id ) ) as $note ) {
			$ids[] = (int) $note->id;
		}
		return $ids;
	}

	/**
	 * @param array<string, mixed> $input Input.
	 * @return array<string, mixed>|WP_Error
	 */
	public function update_order_status( array $input ) {
		if ( ! self::available() ) {
			return Support::unavailable( $this->label() );
		}
		$order = self::order( (int) $input['id'] );
		if ( is_wp_error( $order ) ) {
			return $order;
		}
		$status   = (string) preg_replace( '/^wc-/', '', (string) $input['status'] );
		$statuses = self::order_statuses();
		if ( ! isset( $statuses[ $status ] ) ) {
			/* translators: %s: list of statuses. */
			return Support::error( 'cordwp_bad_status', sprintf( __( 'Unknown order status. Use one of: %s.', 'cordwp' ), implode( ', ', array_keys( $statuses ) ) ) );
		}
		$old = $order->get_status();
		if ( $old === $status ) {
			return array(
				'dry_run' => ! empty( $input['dry_run'] ),
				'id'      => $order->get_id(),
				'changed' => array(),
				'message' => 'Nothing to change: the order already has that status.',
			);
		}
		$diff = array(
			'status' => array(
				'before' => $old,
				'after'  => $status,
			),
		);
		if ( ! empty( $input['dry_run'] ) ) {
			return array(
				'dry_run' => true,
				'id'      => $order->get_id(),
				'changed' => $diff,
			);
		}
		$id   = $order->get_id();
		$note = (string) ( $input['note'] ?? '' );
		return Journal::write(
			$this->name( 'update-order-status' ),
			static function ( ChangeSet $cs ) use ( $id, $status, $note, $diff ) {
				$cs->capture( self::TYPE_ORDER_STATUS, (string) $id );
				$before = self::note_ids( $id );
				$order  = wc_get_order( $id );
				if ( ! $order instanceof \WC_Order ) {
					return Support::error( 'cordwp_not_found', __( 'Order not found.', 'cordwp' ), 404 );
				}
				$order->set_status( $status, $note, true );
				$order->save();
				$added = array_values( array_diff( self::note_ids( $id ), $before ) );
				foreach ( $added as $note_id ) {
					$cs->object_created( self::TYPE_ORDER_NOTE, (string) $note_id );
				}
				$saved = wc_get_order( $id );
				$now   = $saved instanceof \WC_Order ? $saved->get_status() : '';
				if ( $now !== $status ) {
					/* translators: %s: status. */
					return Support::error( 'cordwp_write_failed', sprintf( __( 'WooCommerce kept the status "%s".', 'cordwp' ), $now ), 500 );
				}
				return array(
					'dry_run'     => false,
					'id'          => $id,
					'changed'     => $diff,
					'status'      => $now,
					'notes_added' => $added,
				);
			}
		);
	}

	/**
	 * @param array<string, mixed> $input Input.
	 * @return array<string, mixed>|WP_Error
	 */
	public function add_order_note( array $input ) {
		if ( ! self::available() ) {
			return Support::unavailable( $this->label() );
		}
		$order = self::order( (int) $input['id'] );
		if ( is_wp_error( $order ) ) {
			return $order;
		}
		$note = trim( (string) $input['note'] );
		if ( '' === $note ) {
			return Support::error( 'cordwp_empty', __( 'The note is empty.', 'cordwp' ) );
		}
		$customer = ! empty( $input['customer_note'] );
		if ( ! empty( $input['dry_run'] ) ) {
			return array(
				'dry_run'     => true,
				'id'          => $order->get_id(),
				'will_create' => array(
					'note'          => Support::clip( $note ),
					'customer_note' => $customer,
				),
			);
		}
		$id = $order->get_id();
		return Journal::write(
			$this->name( 'add-order-note' ),
			static function ( ChangeSet $cs ) use ( $id, $note, $customer ) {
				$order = wc_get_order( $id );
				if ( ! $order instanceof \WC_Order ) {
					return Support::error( 'cordwp_not_found', __( 'Order not found.', 'cordwp' ), 404 );
				}
				$note_id = (int) $order->add_order_note( $note, $customer ? 1 : 0, true );
				if ( ! $note_id ) {
					return Support::error( 'cordwp_write_failed', __( 'WooCommerce did not add the note.', 'cordwp' ), 500 );
				}
				$cs->object_created( self::TYPE_ORDER_NOTE, (string) $note_id );
				return array(
					'dry_run'       => false,
					'id'            => $id,
					'note_id'       => $note_id,
					'customer_note' => $customer,
				);
			}
		);
	}

	/* ----------------------------------------------------- journal types */

	/** Registers the product, order status and order note journal types. Safe without WooCommerce. */
	public static function register_types(): void {
		$need_wc    = static function (): void {
			if ( ! self::available() ) {
				throw new \RuntimeException( 'WooCommerce is not active.' );
			}
		};
		$can_orders = static function () {
			if ( ! self::available() ) {
				return Support::unavailable( 'WooCommerce' );
			}
			return current_user_can( 'edit_shop_orders' ) ? true : Support::forbidden();
		};

		Journal::register_type(
			self::TYPE_PRODUCT,
			array(
				'current' => static function ( string $key ) use ( $need_wc ): ?array {
					$need_wc();
					clean_post_cache( (int) $key );
					return self::product_state( (int) $key );
				},
				'restore' => static function ( string $key, $before ) {
					$product = wc_get_product( (int) $key );
					if ( ! $product instanceof \WC_Product || ! is_array( $before ) ) {
						/* translators: %d: product id. */
						return Support::error( 'cordwp_missing_post', sprintf( __( 'Product %d no longer exists, so this change cannot be undone.', 'cordwp' ), (int) $key ) );
					}
					try {
						self::apply( $product, $before );
						$product->save();
					} catch ( \Exception $e ) {
						return Support::error( 'cordwp_restore_failed', $e->getMessage(), 500 );
					}
					return true;
				},
				'remove'  => static function ( string $key ) {
					return \CordWP\JournalTypes::post_remove( $key );
				},
				'label'   => static function ( string $key ): string {
					$product = function_exists( 'wc_get_product' ) ? wc_get_product( (int) $key ) : null;
					/* translators: %s: product name. */
					return $product instanceof \WC_Product ? sprintf( __( 'Product “%s”', 'cordwp' ), $product->get_name() ) : sprintf( 'Product #%d', (int) $key );
				},
				'can'     => static function ( string $key, string $action = 'restore', $state = null ) {
					if ( ! self::available() ) {
						return Support::unavailable( 'WooCommerce' );
					}
					$id = (int) $key;
					if ( ! current_user_can( 'remove' === $action ? 'delete_post' : 'edit_post', $id ) ) {
						return Support::forbidden();
					}
					// Undo never publishes for someone who cannot publish products.
					$status = is_array( $state ) ? (string) ( $state['status'] ?? '' ) : '';
					if ( 'restore' === $action && in_array( $status, array( 'publish', 'future', 'private' ), true ) && get_post_status( $id ) !== $status && ! current_user_can( 'publish_products' ) ) {
						return Support::forbidden( __( 'Undo would publish this product again, and you cannot publish products. Ask a shop manager to undo it.', 'cordwp' ) );
					}
					return true;
				},
				'flush'   => static function ( string $key ): void {
					clean_post_cache( (int) $key );
					if ( function_exists( 'wc_delete_product_transients' ) ) {
						wc_delete_product_transients( (int) $key );
					}
				},
			)
		);

		Journal::register_type(
			self::TYPE_ORDER_STATUS,
			array(
				'current' => static function ( string $key ) use ( $need_wc ): ?string {
					$need_wc();
					$order = wc_get_order( (int) $key );
					return $order instanceof \WC_Order ? $order->get_status() : null;
				},
				'restore' => static function ( string $key, $before ) {
					$order = wc_get_order( (int) $key );
					if ( ! $order instanceof \WC_Order ) {
						/* translators: %d: order id. */
						return Support::error( 'cordwp_missing_order', sprintf( __( 'Order %d no longer exists, so this change cannot be undone.', 'cordwp' ), (int) $key ) );
					}
					$order->set_status( (string) $before, __( 'Status restored by CordWP undo.', 'cordwp' ), true );
					$order->save();
					return true;
				},
				'remove'  => static fn(): bool => true,
				/* translators: %d: order id. */
				'label'   => static fn( string $key ): string => sprintf( __( 'Status of order #%d', 'cordwp' ), (int) $key ),
				'can'     => $can_orders,
			)
		);

		Journal::register_type(
			self::TYPE_ORDER_NOTE,
			array(
				'current' => static function ( string $key ): ?array {
					$comment = get_comment( (int) $key );
					if ( ! $comment instanceof \WP_Comment ) {
						return null;
					}
					return array(
						'order_id'      => (int) $comment->comment_post_ID,
						'content'       => (string) $comment->comment_content,
						'customer_note' => (bool) get_comment_meta( (int) $key, 'is_customer_note', true ),
					);
				},
				'restore' => static function () {
					return Support::error( 'cordwp_restore_failed', __( 'A deleted order note cannot be brought back.', 'cordwp' ), 501 );
				},
				'remove'  => static function ( string $key ) {
					$id = (int) $key;
					if ( ! get_comment( $id ) ) {
						return true;
					}
					$done = function_exists( 'wc_delete_order_note' ) ? wc_delete_order_note( $id ) : wp_delete_comment( $id, true );
					return $done ? true : Support::error( 'cordwp_restore_failed', __( 'Could not remove the order note.', 'cordwp' ), 500 );
				},
				'removed' => static fn( string $key ): bool => ! get_comment( (int) $key ),
				/* translators: %d: note id. */
				'label'   => static fn( string $key ): string => sprintf( __( 'Order note #%d', 'cordwp' ), (int) $key ),
				'can'     => $can_orders,
				'flush'   => static function ( string $key ): void {
					clean_comment_cache( (int) $key );
				},
			)
		);
	}
}
