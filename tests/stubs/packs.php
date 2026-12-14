<?php
/**
 * Declarations of the third-party functions and classes the packs call, for PHPStan only.
 *
 * Each pack checks that these exist before calling them (function_exists / class_exists),
 * so a missing or changed plugin never fatals. WooCommerce comes from php-stubs/woocommerce-stubs.
 *
 * @package TetherPress
 */

// phpcs:ignoreFile -- Signatures copied from the plugins' public API docs; not loaded at runtime.

/* Yoast SEO */
class WPSEO_Options {
	/** @return mixed */
	public static function get( string $key, $default_value = null, array $option_groups = array() ) {}
	/** @param mixed $value */
	public static function set( string $key, $value, string $option_group = '' ): bool {}
}
class WPSEO_Option_Titles {
	/** @return static */
	public static function get_instance() {}
	/** @return string[] */
	public function get_separator_options() {}
}

/* Polylang (src/api.php) */
/** @return string[] */
function pll_languages_list( array $args = array() ) {}
/** @return string|false */
function pll_default_language( string $field = 'slug' ) {}
/** @return string|false */
function pll_get_post_language( int $post_id, string $field = 'slug' ) {}
function pll_set_post_language( int $id, string $lang ): bool {}
/** @return array<string, int> */
function pll_get_post_translations( int $post_id ): array {}
/** @param array<string, int> $arr @return array<string, int> */
function pll_save_post_translations( array $arr ): array {}
function pll_is_translated_post_type( string $post_type ): bool {}
function pll_is_translated_taxonomy( string $tax ): bool {}
/** @return int|false|null */
function pll_get_post( int $post_id, string $lang = '' ) {}
/** @return int|false|null */
function pll_get_term( int $term_id, string $lang = '' ) {}
/** @param array<string, mixed> $postarr @return int|\WP_Error */
function pll_insert_post( array $postarr, string $language ) {}

/* Advanced Custom Fields */
/** @return array<int, array<string, mixed>> */
function acf_get_field_groups( array $filter = array() ): array {}
/** @param array<string, mixed>|string|int $parent @return array<int, array<string, mixed>> */
function acf_get_fields( $parent ): array {}
/** @return array<string, mixed>|false */
function acf_get_field( string $selector, $post_id = false ) {}
/** @return mixed */
function get_field( string $selector, $post_id = false, bool $format_value = true, bool $escape_html = false ) {}
/** @param mixed $value */
function update_field( string $selector, $value, $post_id = false ): bool {}
function acf_flush_value_cache( $post_id = 0, string $field_name = '' ): void {}
