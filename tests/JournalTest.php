<?php
/**
 * Journal round trips, conflicts, partial undo, redo, claims and fault injection.
 *
 * @package TetherPress
 */

namespace TetherPress\Tests;

use TetherPress\ChangeSet;
use TetherPress\Install;
use TetherPress\Journal;

/**
 * @covers \TetherPress\Journal
 * @covers \TetherPress\JournalTypes
 * @covers \TetherPress\ChangeSet
 */
final class JournalTest extends TestCase {

	private const ITERATIONS = 20;

	public function set_up(): void {
		parent::set_up();
		$this->login( 'administrator' );
	}

	/** Post fields go back byte for byte, and redo puts the new values back. */
	public function test_post_round_trip_with_nasty_values(): void {
		mt_srand( 20261214 );
		for ( $i = 0; $i < self::ITERATIONS; $i++ ) {
			$id = self::factory()->post->create(
				array(
					'post_title'   => wp_slash( 'T ' . self::pick() ),
					'post_content' => wp_slash( self::pick() ),
					'post_excerpt' => wp_slash( self::pick() ),
					'post_status'  => mt_rand( 0, 1 ) ? 'publish' : 'draft',
				)
			);
			$this->assertIsInt( $id, is_wp_error( $id ) ? $id->get_error_message() : '' );
			$before = $this->raw_post( $id );

			$new    = array(
				'post_title'   => self::pick() . ' new',
				'post_content' => self::pick() . ' new',
				'post_excerpt' => self::pick() . ' new',
			);
			$result = Journal::write(
				'test/update',
				static function ( ChangeSet $cs ) use ( $id, $new ) {
					$cs->post_before( $id );
					wp_update_post( wp_slash( $new + array( 'ID' => $id ) ) );
					return array( 'id' => $id );
				}
			);
			$this->assertIsArray( $result, "iteration {$i}" );
			$after = $this->raw_post( $id );
			$this->assertSame( $new['post_content'], $after['post_content'], "write saved content, iteration {$i}" );

			$undo = Journal::undo( $result['change_id'] );
			$this->assertIsArray( $undo, "undo iteration {$i}: " . ( is_wp_error( $undo ) ? $undo->get_error_message() : '' ) );
			$now = $this->raw_post( $id );
			foreach ( array( 'post_title', 'post_content', 'post_excerpt', 'post_status', 'post_name', 'post_date', 'post_date_gmt' ) as $field ) {
				$this->assertSame( $before[ $field ], $now[ $field ], "{$field} restored, iteration {$i}" );
			}

			$redo = Journal::undo( $undo['redo_id'] );
			$this->assertIsArray( $redo, "redo iteration {$i}: " . ( is_wp_error( $redo ) ? $redo->get_error_message() : '' ) );
			$this->assertSame( $after['post_content'], $this->raw_post( $id )['post_content'], "redo content, iteration {$i}" );
			$this->assertSame( $after['post_title'], $this->raw_post( $id )['post_title'], "redo title, iteration {$i}" );
		}
	}

	/** Meta: single, multiple, serialized and missing values come back exactly. */
	public function test_meta_round_trip_with_nasty_values(): void {
		mt_srand( 42 );
		for ( $i = 0; $i < self::ITERATIONS; $i++ ) {
			$id  = self::factory()->post->create();
			$key = 'tp_meta_' . $i;

			$shape = $i % 4;
			if ( 1 === $shape ) {
				add_post_meta( $id, $key, wp_slash( self::pick() ) );
				add_post_meta( $id, $key, wp_slash( self::pick() ) );
			} elseif ( 2 === $shape ) {
				add_post_meta(
					$id,
					$key,
					wp_slash(
						array(
							'a' => self::pick(),
							'b' => array( self::pick(), 7, true, null, 1.5 ),
						)
					)
				);
			} elseif ( 3 === $shape ) {
				add_post_meta( $id, $key, wp_slash( self::pick() ) );
			}
			// Shape 0: key missing before the write.
			$before = $this->raw_meta( $id, $key );

			$result = Journal::write(
				'test/meta',
				static function ( ChangeSet $cs ) use ( $id, $key ) {
					$cs->meta_before( 'post', $id, $key );
					update_post_meta( $id, $key, wp_slash( array( 'new' => self::pick() ) ) );
					return array();
				}
			);
			$this->assertIsArray( $result );
			$this->assertNotSame( $before, $this->raw_meta( $id, $key ) );

			$undo = Journal::undo( $result['change_id'] );
			$this->assertIsArray( $undo, is_wp_error( $undo ) ? $undo->get_error_message() : '' );
			wp_cache_flush();
			$this->assertSame( $before, $this->raw_meta( $id, $key ), "meta restored, shape {$shape}, iteration {$i}" );
		}
	}

	/** Raw meta that does not survive unserialize/serialize still comes back exactly. */
	public function test_meta_raw_bytes_that_do_not_round_trip_through_php(): void {
		global $wpdb;
		$id  = self::factory()->post->create();
		$raw = 's:3:"foo";'; // A serialized string stored as-is: maybe_unserialize() + maybe_serialize() changes it.
		$wpdb->insert(
			$wpdb->postmeta,
			array(
				'post_id'    => $id,
				'meta_key'   => 'tp_raw',
				'meta_value' => $raw,
			)
		);
		wp_cache_delete( $id, 'post_meta' );

		$result = Journal::write(
			'test/meta',
			static function ( ChangeSet $cs ) use ( $id ) {
				$cs->meta_before( 'post', $id, 'tp_raw' );
				update_post_meta( $id, 'tp_raw', 'changed' );
				return array();
			}
		);
		$this->assertIsArray( Journal::undo( $result['change_id'] ) );
		$this->assertSame( array( $raw ), $this->raw_meta( $id, 'tp_raw' ) );
	}

	/** Options: value and autoload come back; an added option is removed on undo. */
	public function test_option_round_trip_with_nasty_values(): void {
		global $wpdb;
		mt_srand( 7 );
		for ( $i = 0; $i < self::ITERATIONS; $i++ ) {
			$name    = 'tp_opt_' . $i;
			$existed = 0 !== $i % 3;
			if ( $existed ) {
				add_option( $name, 0 === $i % 2 ? self::pick() : array( self::pick(), array( 'k' => self::pick() ) ), '', 0 === $i % 4 );
			}
			$before = $wpdb->get_row( $wpdb->prepare( "SELECT option_value, autoload FROM {$wpdb->options} WHERE option_name = %s", $name ), ARRAY_A );

			$result = Journal::write(
				'test/option',
				static function ( ChangeSet $cs ) use ( $name ) {
					$cs->option_before( $name );
					update_option( $name, self::pick() . ' changed', true );
					return array();
				}
			);
			$this->assertIsArray( $result );

			$undo = Journal::undo( $result['change_id'] );
			$this->assertIsArray( $undo, is_wp_error( $undo ) ? $undo->get_error_message() : '' );
			$now = $wpdb->get_row( $wpdb->prepare( "SELECT option_value, autoload FROM {$wpdb->options} WHERE option_name = %s", $name ), ARRAY_A );
			$this->assertSame( $before, $now, "option restored, iteration {$i}" );
			if ( ! $existed ) {
				$this->assertFalse( get_option( $name ), 'added option removed' );
			}
		}
	}

	/** Terms: name, slug and description come back; a created term is deleted on undo. */
	public function test_term_round_trip(): void {
		mt_srand( 99 );
		for ( $i = 0; $i < 10; $i++ ) {
			$term = wp_insert_term( 'Term ' . $i . ' ' . mb_substr( self::pick(), 0, 40 ), 'category', array( 'description' => wp_slash( self::pick() ) ) );
			$this->assertIsArray( $term );
			$id     = (int) $term['term_id'];
			$before = get_term( $id, 'category', ARRAY_A );

			$result = Journal::write(
				'test/term',
				static function ( ChangeSet $cs ) use ( $id, $i ) {
					$cs->term_before( $id );
					wp_update_term(
						$id,
						'category',
						wp_slash(
							array(
								'name'        => 'Renamed ' . $i,
								'description' => self::pick(),
							)
						)
					);
					return array();
				}
			);
			$this->assertIsArray( $result );
			$this->assertIsArray( Journal::undo( $result['change_id'] ) );
			clean_term_cache( $id, 'category' );
			$now = get_term( $id, 'category', ARRAY_A );
			$this->assertSame( $before['name'], $now['name'] );
			$this->assertSame( $before['slug'], $now['slug'] );
			$this->assertSame( $before['description'], $now['description'] );
		}

		$created = Journal::write(
			'test/term',
			static function ( ChangeSet $cs ) {
				$term = wp_insert_term( 'Brand new', 'post_tag' );
				$cs->term_created( (int) $term['term_id'], 'post_tag' );
				return array( 'id' => (int) $term['term_id'] );
			}
		);
		$this->assertIsArray( $created );
		$undo = Journal::undo( $created['change_id'] );
		$this->assertIsArray( $undo );
		$this->assertNull( term_exists( (int) $created['id'], 'post_tag' ) );

		// Redo re-creates the term with the same id.
		$this->assertIsArray( Journal::undo( $undo['redo_id'] ) );
		clean_term_cache( (int) $created['id'], 'post_tag' );
		$this->assertSame( 'Brand new', get_term( (int) $created['id'], 'post_tag' )->name );
	}

	/** Generic types registered by other code use the same machinery. */
	public function test_registered_type_round_trip(): void {
		$store = array( 'a' => 'one' );
		Journal::register_type(
			'test_store',
			array(
				'current' => static function ( string $key ) use ( &$store ) {
					return $store[ $key ] ?? null;
				},
				'restore' => static function ( string $key, $before ) use ( &$store ) {
					$store[ $key ] = $before;
					return true;
				},
				'remove'  => static function ( string $key ) use ( &$store ) {
					unset( $store[ $key ] );
					return true;
				},
				'label'   => static fn( string $key ): string => 'Store ' . $key,
				'can'     => static fn() => true,
			)
		);

		$result = Journal::write(
			'test/store',
			static function ( ChangeSet $cs ) use ( &$store ) {
				$cs->object_before( 'test_store', 'a', $store['a'] );
				$store['a'] = 'two';
				$store['b'] = 'new';
				$cs->object_created( 'test_store', 'b' );
				return array();
			}
		);
		$this->assertIsArray( $result );
		$detail = Journal::get( $result['change_id'] );
		$this->assertCount( 2, $detail['rows'] );
		$this->assertSame( 'one', $detail['rows'][0]['before'] );
		$this->assertSame( 'two', $detail['rows'][0]['after'] );

		$this->assertIsArray( Journal::undo( $result['change_id'] ) );
		$this->assertSame( array( 'a' => 'one' ), $store );
	}

	/** Post snapshot has dates; get() returns per-field before/after. */
	public function test_get_returns_rows_and_field_diff(): void {
		$id     = self::factory()->post->create( array( 'post_title' => 'Old' ) );
		$result = Journal::write(
			'test/update',
			static function ( ChangeSet $cs ) use ( $id ) {
				$cs->post_before( $id );
				wp_update_post(
					array(
						'ID'         => $id,
						'post_title' => 'New',
					)
				);
				return array();
			}
		);
		$set    = Journal::get( $result['change_id'] );
		$this->assertSame( 'test/update', $set['ability'] );
		$this->assertSame( 'active', $set['status'] );
		$this->assertSame( 'post:' . $id, $set['rows'][0]['row'] );
		$this->assertArrayHasKey( 'post_date_gmt', $set['rows'][0]['before'] );
		$this->assertArrayHasKey( 'post_modified', $set['rows'][0]['before'] );
		$this->assertSame(
			array(
				'before' => 'Old',
				'after'  => 'New',
			),
			$set['rows'][0]['fields']['post_title']
		);
		$this->assertNull( Journal::get( wp_generate_uuid4() ) );
	}

	/** Changes made after a change set block undo, unless forced or excluded with only. */
	public function test_conflict_detection(): void {
		$id     = self::factory()->post->create(
			array(
				'post_title'   => 'A',
				'post_content' => 'Body A',
			)
		);
		$result = $this->update_post_journaled( $id, 'B', 'Body B' );

		// Someone edits the title afterwards, outside TetherPress.
		$editor = self::factory()->user->create( array( 'role' => 'editor' ) );
		wp_set_current_user( $editor );
		wp_update_post(
			array(
				'ID'         => $id,
				'post_title' => 'Edited by a person',
			)
		);
		wp_set_current_user( 1 );

		$conflicts = Journal::conflicts( $result['change_id'] );
		$this->assertCount( 1, $conflicts );
		$this->assertArrayHasKey( 'post_title', $conflicts[0]['fields'] );
		$this->assertArrayNotHasKey( 'post_content', $conflicts[0]['fields'] );
		$this->assertNotNull( $conflicts[0]['changed_at'] );

		$refused = Journal::undo( $result['change_id'] );
		$this->assertWPError( $refused );
		$this->assertSame( 'tetherpress_conflict', $refused->get_error_code() );
		$this->assertNotEmpty( $refused->get_error_data()['conflicts'] );
		$this->assertSame( 'Edited by a person', get_post( $id )->post_title, 'refused undo changed nothing' );

		// Undo only the field nobody touched.
		$partial = Journal::undo( $result['change_id'], array( 'only' => array( 'content' ) ) );
		$this->assertIsArray( $partial, is_wp_error( $partial ) ? $partial->get_error_message() : '' );
		$this->assertTrue( $partial['partial'] );
		clean_post_cache( $id );
		$this->assertSame( 'Body A', get_post( $id )->post_content );
		$this->assertSame( 'Edited by a person', get_post( $id )->post_title );
	}

	/** force overrides a conflict and reports it. */
	public function test_force_undo_overrides_conflict(): void {
		$id     = self::factory()->post->create( array( 'post_title' => 'A' ) );
		$result = $this->update_post_journaled( $id, 'B', 'x' );
		wp_update_post(
			array(
				'ID'         => $id,
				'post_title' => 'C',
			)
		);

		$dry = Journal::undo(
			$result['change_id'],
			array(
				'force'   => true,
				'dry_run' => true,
			)
		);
		$this->assertTrue( $dry['dry_run'] );
		$this->assertNotEmpty( $dry['conflicts'] );

		$forced = Journal::undo( $result['change_id'], array( 'force' => true ) );
		$this->assertIsArray( $forced );
		$this->assertTrue( $forced['forced'] );
		clean_post_cache( $id );
		$this->assertSame( 'A', get_post( $id )->post_title );
	}

	/** only=[title] restores the title and leaves the content as the agent wrote it. */
	public function test_only_fields_undo(): void {
		$id     = self::factory()->post->create(
			array(
				'post_title'   => 'Title A',
				'post_content' => 'Content A',
			)
		);
		$result = $this->update_post_journaled( $id, 'Title B', 'Content B' );

		$undo = Journal::undo( $result['change_id'], array( 'only' => array( 'post_title' ) ) );
		$this->assertIsArray( $undo );
		clean_post_cache( $id );
		$this->assertSame( 'Title A', get_post( $id )->post_title );
		$this->assertSame( 'Content B', get_post( $id )->post_content );

		$bad = Journal::undo( $result['change_id'], array( 'only' => array( 'nope:1' ) ) );
		$this->assertWPError( $bad );
	}

	/** Undoing the redo set redoes; the original can then be undone again. */
	public function test_redo_and_undo_again(): void {
		$id     = self::factory()->post->create( array( 'post_title' => 'One' ) );
		$result = $this->update_post_journaled( $id, 'Two', 'c' );

		$undo = Journal::undo( $result['change_id'] );
		$this->assertSame( 'One', get_post( $id )->post_title );
		$this->assertSame( 'undone', Journal::get( $result['change_id'] )['status'] );
		$this->assertSame( $undo['redo_id'], Journal::get( $result['change_id'] )['redo_id'] );
		$this->assertSame( $result['change_id'], Journal::get( $undo['redo_id'] )['undo_of'] );

		$redo = Journal::undo( $undo['redo_id'] );
		$this->assertIsArray( $redo );
		$this->assertSame( $result['change_id'], $redo['redone'] );
		clean_post_cache( $id );
		$this->assertSame( 'Two', get_post( $id )->post_title );
		$this->assertSame( 'active', Journal::get( $result['change_id'] )['status'] );

		$again = Journal::undo( $result['change_id'] );
		$this->assertIsArray( $again, is_wp_error( $again ) ? $again->get_error_message() : '' );
		clean_post_cache( $id );
		$this->assertSame( 'One', get_post( $id )->post_title );
	}

	/** A second undo of the same set is refused. */
	public function test_double_undo_refused(): void {
		$id     = self::factory()->post->create();
		$result = $this->update_post_journaled( $id, 'x', 'y' );
		$this->assertIsArray( Journal::undo( $result['change_id'] ) );
		$again = Journal::undo( $result['change_id'] );
		$this->assertWPError( $again );
		$this->assertSame( 'tetherpress_already_undone', $again->get_error_code() );
		$this->assertWPError( Journal::undo( wp_generate_uuid4() ) );
	}

	/** Two undo calls race: the one that loses the claim is refused and changes nothing. */
	public function test_claim_race(): void {
		$id     = self::factory()->post->create( array( 'post_title' => 'Start' ) );
		$result = $this->update_post_journaled( $id, 'Agent', 'z' );

		$inner = null;
		$race  = static function ( string $change_id ) use ( &$inner ): void {
			static $ran = false;
			if ( $ran ) {
				return;
			}
			$ran   = true;
			$inner = Journal::undo( $change_id ); // The "other request" wins the claim.
		};
		add_action( 'tetherpress_before_undo_claim', $race );
		$outer = Journal::undo( $result['change_id'] );
		remove_action( 'tetherpress_before_undo_claim', $race );

		$this->assertIsArray( $inner );
		$this->assertWPError( $outer );
		$this->assertSame( 'tetherpress_already_undone', $outer->get_error_code() );
		$this->assertSame( 'Start', get_post( $id )->post_title );

		global $wpdb;
		$table = Install::table( 'changes' );
		$undos = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(DISTINCT change_set) FROM {$table} WHERE undo_of = %s", $result['change_id'] ) );
		$this->assertSame( 1, $undos, 'only one undo set was written' );
	}

	/** A failed journal insert rolls the write back and returns no change_id. */
	public function test_journal_insert_failure_rolls_back(): void {
		$id    = self::factory()->post->create( array( 'post_title' => 'Safe' ) );
		$table = Install::table( 'changes' );
		$break = static function ( string $query ) use ( $table ): string {
			return str_starts_with( $query, "INSERT INTO `{$table}`" ) ? 'INSERT INTO `tetherpress_no_such_table` (x) VALUES (1)' : $query;
		};

		global $wpdb;
		$wpdb->suppress_errors( true );
		add_filter( 'query', $break );
		$result = $this->update_post_journaled( $id, 'Should not stay', 'nope' );
		remove_filter( 'query', $break );
		$wpdb->suppress_errors( false );

		$this->assertWPError( $result );
		$this->assertSame( 'tetherpress_journal_failed', $result->get_error_code() );
		clean_post_cache( $id );
		$this->assertSame( 'Safe', get_post( $id )->post_title, 'post write rolled back' );
		$recent = Journal::recent( array( 'ability' => 'test/update' ) );
		$this->assertSame( 0, $recent['total'] );
	}

	/** A WP_Error or an exception from the callback rolls everything back. */
	public function test_callback_error_and_exception_roll_back(): void {
		$id = self::factory()->post->create( array( 'post_title' => 'Keep' ) );

		$error = Journal::write(
			'test/fail',
			static function ( ChangeSet $cs ) use ( $id ) {
				$cs->post_before( $id );
				wp_update_post(
					array(
						'ID'         => $id,
						'post_title' => 'Half',
					)
				);
				return new \WP_Error( 'nope', 'Nope' );
			}
		);
		$this->assertWPError( $error );
		clean_post_cache( $id );
		$this->assertSame( 'Keep', get_post( $id )->post_title );

		$thrown = Journal::write(
			'test/fail',
			static function ( ChangeSet $cs ) use ( $id ) {
				$cs->post_before( $id );
				wp_update_post(
					array(
						'ID'         => $id,
						'post_title' => 'Half',
					)
				);
				throw new \RuntimeException( 'Crash' );
			}
		);
		$this->assertWPError( $thrown );
		clean_post_cache( $id );
		$this->assertSame( 'Keep', get_post( $id )->post_title );

		$unjournaled = Journal::write( 'test/fail', static fn() => array( 'ok' => true ) );
		$this->assertWPError( $unjournaled );
		$this->assertSame( 'tetherpress_not_journaled', $unjournaled->get_error_code() );

		$unknown = Journal::write(
			'test/fail',
			static function ( ChangeSet $cs ) {
				$cs->object_created( 'no_such_type', '1' );
				return array();
			}
		);
		$this->assertWPError( $unknown );
	}

	/** A nested write that committed is removed when the outer write fails. */
	public function test_nested_write_rolls_back_with_outer(): void {
		$a     = self::factory()->post->create( array( 'post_title' => 'Outer' ) );
		$b     = self::factory()->post->create( array( 'post_title' => 'Inner' ) );
		$inner = null;

		$outer = Journal::write(
			'test/outer',
			static function ( ChangeSet $cs ) use ( $a, $b, &$inner ) {
				$cs->post_before( $a );
				wp_update_post(
					array(
						'ID'         => $a,
						'post_title' => 'Outer changed',
					)
				);
				$inner = Journal::write(
					'test/inner',
					static function ( ChangeSet $cs2 ) use ( $b ) {
						$cs2->post_before( $b );
						wp_update_post(
							array(
								'ID'         => $b,
								'post_title' => 'Inner changed',
							)
						);
						return array();
					}
				);
				return new \WP_Error( 'outer_failed', 'Outer failed after the inner write' );
			}
		);

		$this->assertIsArray( $inner );
		$this->assertWPError( $outer );
		$this->assertSame( 0, $this->journal_rows( $inner['change_id'] ) );
		clean_post_cache( $a );
		clean_post_cache( $b );
		$this->assertSame( 'Outer', get_post( $a )->post_title );
		$this->assertSame( 'Inner', get_post( $b )->post_title );
	}

	/** Undoing a created post trashes it (never deletes); retrying counts as done. */
	public function test_created_post_goes_to_trash(): void {
		$result = $this->run_ability(
			'tetherpress/create-post',
			array(
				'title'  => 'Made by AI',
				'status' => 'publish',
			)
		);
		$this->assertIsArray( $result );
		wp_trash_post( $result['id'] ); // Already trashed by someone: undo must still succeed.
		$undo = Journal::undo( $result['change_id'], array( 'force' => true ) );
		$this->assertIsArray( $undo, is_wp_error( $undo ) ? $undo->get_error_message() : '' );
		$this->assertSame( 'trash', get_post_status( $result['id'] ) );
	}

	/** recent() filters and paginates change sets. */
	public function test_recent_filters(): void {
		$a = $this->update_post_journaled( self::factory()->post->create( array( 'post_title' => 'Findable title' ) ), 'Findable new', 'x' );
		$b = $this->update_post_journaled( self::factory()->post->create(), 'Other', 'y' );
		Journal::undo( $b['change_id'] );

		$all = Journal::recent();
		$this->assertGreaterThanOrEqual( 3, $all['total'] );
		$this->assertSame( 'tetherpress/undo', $all['items'][0]['ability'] );

		$search = Journal::recent( array( 'search' => 'Findable' ) );
		$this->assertSame( 1, $search['total'] );
		$this->assertSame( $a['change_id'], $search['items'][0]['change_id'] );

		$undone = Journal::recent( array( 'status' => 'undone' ) );
		$this->assertSame( array( $b['change_id'] ), array_column( $undone['items'], 'change_id' ) );

		$page = Journal::recent(
			array(
				'per_page' => 1,
				'page'     => 2,
			)
		);
		$this->assertCount( 1, $page['items'] );

		$mine = Journal::recent( array( 'user_id' => get_current_user_id() ) );
		$this->assertSame( $all['total'], $mine['total'] );
		$none = Journal::recent( array( 'date_to' => '2001-01-01' ) );
		$this->assertSame( 0, $none['total'] );
	}

	/**
	 * Journaled update of a post's title and content.
	 *
	 * @return array<string, mixed>|\WP_Error
	 */
	private function update_post_journaled( int $id, string $title, string $content ) {
		return Journal::write(
			'test/update',
			static function ( ChangeSet $cs ) use ( $id, $title, $content ) {
				$cs->post_before( $id );
				$r = wp_update_post(
					wp_slash(
						array(
							'ID'           => $id,
							'post_title'   => $title,
							'post_content' => $content,
						)
					),
					true
				);
				return is_wp_error( $r ) ? $r : array( 'id' => $id );
			}
		);
	}
}
