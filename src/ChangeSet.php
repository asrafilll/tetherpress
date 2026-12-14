<?php
/**
 * One ability call's worth of journal rows. Handed to the callback of Journal::write().
 *
 * Call the *_before() method for an object right before changing it, and the
 * *_created() method right after creating one. Recording the same object twice
 * keeps the first (oldest) state.
 *
 * @package TetherPress
 */

declare(strict_types=1);

namespace TetherPress;

/**
 * Collects before-states in memory; Journal::write() stores them on commit.
 */
final class ChangeSet {

	private string $id;

	private string $ability;

	private string $undo_of = '';

	/**
	 * Recorded objects in order, keyed by "type\0key".
	 *
	 * @var array<string, array{type: string, key: string, before: mixed, existed: bool}>
	 */
	private array $rows = array();

	/**
	 * @param string $id      Change id (UUID).
	 * @param string $ability Ability name that is writing.
	 */
	public function __construct( string $id, string $ability ) {
		$this->id      = $id;
		$this->ability = $ability;
	}

	/** The change id that Journal::write() returns on success. */
	public function id(): string {
		return $this->id;
	}

	/** Ability that owns this change set. */
	public function ability(): string {
		return $this->ability;
	}

	/** Records a post's fields before changing it. */
	public function post_before( int $id ): void {
		$this->capture( 'post', (string) $id );
	}

	/** Records a post that was just created. Undo moves it to the trash. */
	public function post_created( int $id ): void {
		$this->record( 'post', (string) $id, null, false );
	}

	/**
	 * Records every stored value of one meta key before changing it.
	 *
	 * @param string $meta_type post, user, term, comment or any registered meta type.
	 * @param int    $object_id Object id.
	 * @param string $key       Meta key.
	 */
	public function meta_before( string $meta_type, int $object_id, string $key ): void {
		$this->capture( 'meta:' . $meta_type, $object_id . ':' . $key );
	}

	/** Records an option (raw value and autoload) before changing or adding it. */
	public function option_before( string $name ): void {
		$this->capture( 'option', $name );
	}

	/** Records a term before changing it. */
	public function term_before( int $term_id ): void {
		$this->capture( 'term', (string) $term_id );
	}

	/**
	 * Records a term that was just created. Undo deletes it.
	 *
	 * @param int    $term_id  Term id.
	 * @param string $taxonomy Taxonomy (kept for the label when the term is gone).
	 */
	public function term_created( int $term_id, string $taxonomy ): void {
		unset( $taxonomy );
		$this->record( 'term', (string) $term_id, null, false );
	}

	/**
	 * Records an object of a type registered with Journal::register_type().
	 *
	 * @param string $type         Registered type.
	 * @param string $key          Object key for the adapter.
	 * @param mixed  $before_value State before the change; null means it did not exist.
	 */
	public function object_before( string $type, string $key, $before_value ): void {
		$this->record( $type, $key, $before_value, null !== $before_value );
	}

	/** Records an object of a registered type that was just created. */
	public function object_created( string $type, string $key ): void {
		$this->record( $type, $key, null, false );
	}

	/**
	 * Records the current state of any registered type, read through its adapter.
	 *
	 * @param string $type Registered type.
	 * @param string $key  Object key.
	 */
	public function capture( string $type, string $key ): void {
		if ( $this->has( $type, $key ) ) {
			return;
		}
		$adapter = Journal::adapter( $type );
		$before  = ( $adapter['current'] )( $key );
		$this->record( $type, $key, $before, null !== $before );
	}

	/** Whether this object is already recorded. */
	public function has( string $type, string $key ): bool {
		return isset( $this->rows[ $type . "\0" . $key ] );
	}

	/**
	 * Recorded rows in order.
	 *
	 * @return array<int, array{type: string, key: string, before: mixed, existed: bool}>
	 */
	public function rows(): array {
		return array_values( $this->rows );
	}

	/**
	 * Marks this set as the undo of another change set.
	 *
	 * @internal Used by Journal::undo().
	 */
	public function set_undo_of( string $change_id ): void {
		$this->undo_of = $change_id;
	}

	/** Change id this set undid, or ''. */
	public function undo_of(): string {
		return $this->undo_of;
	}

	/**
	 * @param string $type    Registered type.
	 * @param string $key     Object key.
	 * @param mixed  $before  Before value.
	 * @param bool   $existed Whether the object existed before.
	 * @throws \InvalidArgumentException When the type is not registered.
	 */
	private function record( string $type, string $key, $before, bool $existed ): void {
		Journal::adapter( $type );
		// Throws for unknown types, which rolls the write back.
		$id = $type . "\0" . $key;
		if ( isset( $this->rows[ $id ] ) ) {
			return;
		}
		$this->rows[ $id ] = array(
			'type'    => $type,
			'key'     => $key,
			'before'  => $before,
			'existed' => $existed,
		);
	}
}
