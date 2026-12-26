<?php
/**
 * Site settings: allowlist, denylist after the filter, validation, undo.
 *
 * @package CordWP
 */

namespace CordWP\Tests;

use CordWP\Abilities\Options;

/**
 * @covers \CordWP\Abilities\Options
 */
final class OptionsTest extends TestCase {

	public function set_up(): void {
		parent::set_up();
		$this->login( 'administrator' );
	}

	public function tear_down(): void {
		remove_all_filters( 'cordwp_allowed_options' );
		parent::tear_down();
	}

	public function test_get_lists_allowed_settings_only(): void {
		$result = $this->run_ability( 'cordwp/get-options' );
		$this->assertIsArray( $result, is_wp_error( $result ) ? $result->get_error_message() : '' );
		$names = array_column( $result['options'], 'name' );
		$this->assertContains( 'blogname', $names );
		$this->assertContains( 'permalink_structure', $names );
		foreach ( array( 'siteurl', 'home', 'admin_email', 'users_can_register', 'default_role', 'blog_public', 'active_plugins', 'template', 'cron' ) as $denied ) {
			$this->assertNotContains( $denied, $names );
		}

		$refused = $this->run_ability( 'cordwp/get-options', array( 'names' => array( 'siteurl' ) ) );
		$this->assertWPError( $refused );
		$this->assertSame( 403, $refused->get_error_data()['status'] );

		$unknown = $this->run_ability( 'cordwp/get-options', array( 'names' => array( 'some_plugin_setting' ) ) );
		$this->assertWPError( $unknown );
		$this->assertSame( 400, $unknown->get_error_data()['status'] );
	}

	public function test_denylist_wins_over_the_filter(): void {
		add_filter(
			'cordwp_allowed_options',
			static function ( array $options ): array {
				$options['siteurl']            = array( 'type' => 'string' );
				$options['my_plugin_api_key']  = array( 'type' => 'string' );
				$options['shop_secret']        = array( 'type' => 'string' );
				$options['auth_salt']          = array( 'type' => 'string' );
				$options['cordwp_enabled']     = array( 'type' => 'string' );
				$options['blog_public']        = array( 'type' => 'bool' );
				$options['default_role']       = array( 'type' => 'string' );
				$options['shop_support_email'] = array( 'type' => 'string' );
				$options['shop_logo_url']      = array( 'type' => 'string' );
				$options[]                     = 'shop_greeting';
				return $options;
			}
		);
		$allowed = array_keys( Options::allowed() );
		$this->assertContains( 'shop_greeting', $allowed );
		foreach ( array( 'siteurl', 'my_plugin_api_key', 'shop_secret', 'auth_salt', 'cordwp_enabled', 'blog_public', 'default_role', 'shop_support_email', 'shop_logo_url' ) as $denied ) {
			$this->assertNotContains( $denied, $allowed, $denied );
		}

		$write = $this->run_ability( 'cordwp/update-options', array( 'options' => array( 'siteurl' => 'https://evil.test' ) ) );
		$this->assertWPError( $write );
		$this->assertNotSame( 'https://evil.test', get_option( 'siteurl' ) );

		$custom = $this->run_ability( 'cordwp/update-options', array( 'options' => array( 'shop_greeting' => 'Hello' ) ) );
		$this->assertIsArray( $custom, is_wp_error( $custom ) ? $custom->get_error_message() : '' );
		$this->assertSame( 'Hello', get_option( 'shop_greeting' ) );
	}

	public function test_update_round_trip_and_conflict(): void {
		update_option( 'blogname', 'Old name' );
		update_option( 'posts_per_page', 10 );

		$preview = $this->run_ability(
			'cordwp/update-options',
			array(
				'options' => array(
					'blogname'       => 'New name',
					'posts_per_page' => 12,
				),
				'dry_run' => true,
			)
		);
		$this->assertTrue( $preview['dry_run'] );
		$this->assertSame( 'Old name', get_option( 'blogname' ) );

		$result = $this->run_ability(
			'cordwp/update-options',
			array(
				'options' => array(
					'blogname'       => 'New name',
					'posts_per_page' => 12,
				),
			)
		);
		$this->assertIsArray( $result, is_wp_error( $result ) ? $result->get_error_message() : '' );
		$this->assertSame( $preview['changed'], $result['changed'] );
		$this->assertSame( 'New name', get_option( 'blogname' ) );
		$this->assertSame( 12, (int) get_option( 'posts_per_page' ) );

		$undo = $this->run_ability( 'cordwp/undo', array( 'change_id' => $result['change_id'] ) );
		$this->assertIsArray( $undo, is_wp_error( $undo ) ? $undo->get_error_message() : '' );
		$this->assertSame( 'Old name', get_option( 'blogname' ) );
		$this->assertSame( 10, (int) get_option( 'posts_per_page' ) );

		$again = $this->run_ability( 'cordwp/update-options', array( 'options' => array( 'blogdescription' => 'Agent tagline' ) ) );
		update_option( 'blogdescription', 'Human tagline' );
		$conflict = $this->run_ability( 'cordwp/undo', array( 'change_id' => $again['change_id'] ) );
		$this->assertWPError( $conflict );
		$this->assertSame( 'cordwp_conflict', $conflict->get_error_code() );
	}

	public function test_permalink_change_flushes_and_undo_restores(): void {
		update_option( 'permalink_structure', '' );
		$result = $this->run_ability( 'cordwp/update-options', array( 'options' => array( 'permalink_structure' => '/%postname%/' ) ) );
		$this->assertIsArray( $result, is_wp_error( $result ) ? $result->get_error_message() : '' );
		$this->assertSame( '/%postname%/', get_option( 'permalink_structure' ) );
		$this->assertNotEmpty( get_option( 'rewrite_rules' ) );

		$undo = $this->run_ability( 'cordwp/undo', array( 'change_id' => $result['change_id'] ) );
		$this->assertIsArray( $undo, is_wp_error( $undo ) ? $undo->get_error_message() : '' );
		$this->assertSame( '', get_option( 'permalink_structure' ) );
	}

	public function test_validation(): void {
		$cases = array(
			array( 'posts_per_page' => 0 ),
			array( 'start_of_week' => 9 ),
			array( 'show_on_front' => 'nonsense' ),
			array( 'timezone_string' => 'Mars/Base' ),
			array( 'page_on_front' => 999999 ),
			array( 'show_avatars' => 'maybe' ),
			array( 'permalink_structure' => '/no-tags/' ),
		);
		foreach ( $cases as $options ) {
			$result = $this->run_ability( 'cordwp/update-options', array( 'options' => $options ) );
			$this->assertWPError( $result, wp_json_encode( $options ) );
		}

		update_option( 'page_on_front', 0 );
		$no_front = $this->run_ability( 'cordwp/update-options', array( 'options' => array( 'show_on_front' => 'page' ) ) );
		$this->assertWPError( $no_front );

		$page = self::factory()->post->create(
			array(
				'post_type'   => 'page',
				'post_status' => 'publish',
			)
		);
		$both = $this->run_ability(
			'cordwp/update-options',
			array(
				'options' => array(
					'show_on_front' => 'page',
					'page_on_front' => $page,
				),
			)
		);
		$this->assertIsArray( $both, is_wp_error( $both ) ? $both->get_error_message() : '' );

		$schema = $this->run_ability( 'cordwp/update-options', array( 'options' => array() ) );
		$this->assertWPError( $schema, 'at least one setting' );
	}

	public function test_permission_denied_for_editors(): void {
		// Refused calls carry their reason as a WP_Error, which WP_Ability::execute() reports as incorrect usage.
		$this->setExpectedIncorrectUsage( 'WP_Ability::execute' );
		$this->login( 'editor' );
		$this->assertWPError( $this->run_ability( 'cordwp/get-options' ) );
		$this->assertWPError( $this->run_ability( 'cordwp/update-options', array( 'options' => array( 'blogname' => 'x' ) ) ) );
	}
}
