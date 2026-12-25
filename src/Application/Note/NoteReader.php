<?php
/**
 * Permission-filtered note reads.
 *
 * @package Pandatask
 */

namespace Pandatask\Application\Note;

use Pandatask\Application\Security\BoardAccessPolicy;
use Pandatask\Application\Security\NoteAccessPolicy;
use Pandatask\Domain\Note\NoteDisplayTitle;
use Pandatask\Domain\Note\NoteInput;
use Pandatask\Domain\Note\NoteSourceGroup;
use Pandatask\Infrastructure\Persistence\NoteRepository;
use Pandatask\Infrastructure\Persistence\NoteListRepository;
use Pandatask\Infrastructure\Persistence\NoteAssetRepository;
use Pandatask\Infrastructure\Notifications\TaskBoardUrlResolver;
use WP_Error;

/** Projects current notes and history without exposing hidden edges. */
final class NoteReader {
	/**
	 * Construct.
	 *
	 * @param ?NoteRepository      $repository Repository.
	 * @param ?NoteAccessPolicy    $policy Policy.
	 * @param ?BoardAccessPolicy   $boards Boards.
	 * @param ?NoteAssetRepository $assets Assets.
	 */
	public function __construct( private ?NoteRepository $repository = null, private ?NoteAccessPolicy $policy = null, private ?BoardAccessPolicy $boards = null, private ?NoteAssetRepository $assets = null ) {
		$this->repository = $repository ?? new NoteRepository();
		$this->policy     = $policy ?? new NoteAccessPolicy( $this->repository );
		$this->boards     = $boards ?? new BoardAccessPolicy();
		$this->assets     = $assets ?? new NoteAssetRepository();
	}

	/**
	 * Get note.
	 *
	 * @param int $id Id.
	 * @param int $actor Actor.
	 * @return array|WP_Error Result.
	 */
	public function get_note( int $id, int $actor ): array|WP_Error {
		if ( $actor <= 0 ) {
			return NoteAccessPolicy::auth_error( $actor );
		}
		$note = $this->repository->find_note( $id );
		if ( NoteRepository::query_failed() ) {
			return NoteRepository::storage_error();
		}
		if ( null === $note || ! $this->policy->can_read_note( $note, $actor ) ) {
			return NoteAccessPolicy::not_found();
		}
		$sources = $this->repository->sources( $id );
		if ( NoteRepository::query_failed() ) {
			return NoteRepository::storage_error();
		}
		$references = $this->repository->references( $id );
		if ( NoteRepository::query_failed() ) {
			return NoteRepository::storage_error();
		}
		$assets = $this->assets->list_for_note( $id );
		if ( NoteRepository::query_failed() ) {
			return NoteRepository::storage_error();
		}
		return array( 'note' => $this->project_note( $note, $sources, $references, $actor, $assets ) );
	}

	/**
	 * List notes.
	 *
	 * @param array $filters Filters.
	 * @param int   $actor Actor.
	 * @return array|WP_Error Result.
	 */
	public function list_notes( array $filters, int $actor ): array|WP_Error {
		$result = $this->list_page( $filters, $actor, false );
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		$result['notes'] = array_map( fn( array $note ): array => $this->summary( $note ), $result['notes'] );
		return $result;
	}

	/**
	 * List notes grouped by the text they come from, each group with its latest note.
	 *
	 * @param array $filters Filters, as for the plain list.
	 * @param int   $actor Actor.
	 * @return array|WP_Error Result.
	 */
	public function list_groups( array $filters, int $actor ): array|WP_Error {
		$result = $this->list_page( $filters, $actor, true );
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		$result['groups'] = array_map(
			fn( array $group ): array => array(
				'source'     => NoteSourceGroup::project( $group['latest'] ),
				'count'      => (int) $group['notes'],
				'updated_at' => $group['changed_at'],
				'latest'     => $this->summary( $group['latest'] ),
			),
			$result['groups']
		);
		return $result;
	}

	/**
	 * Read one permission-filtered page.
	 *
	 * @param array $filters Filters.
	 * @param int   $actor Actor.
	 * @param bool  $grouped Whether to group by source.
	 * @return array|WP_Error Rows with their page.
	 */
	private function list_page( array $filters, int $actor, bool $grouped ): array|WP_Error {
		if ( $actor <= 0 ) {
			return NoteAccessPolicy::auth_error( $actor );
		}
		$parsed = $this->parse_filters( $filters );
		if ( is_wp_error( $parsed ) ) {
			return $parsed;
		}
		$lists     = new NoteListRepository();
		$inventory = $lists->board_names();
		if ( is_wp_error( $inventory ) ) {
			return $inventory;
		}
		$boards = array();
		foreach ( $inventory as $board ) {
			if ( true === $this->boards->canReadBoard( $board, $actor ) ) {
				$boards[] = $board;
			}
		}
		$result = $grouped ? $lists->list_groups( $actor, $boards, $parsed ) : $lists->list_notes( $actor, $boards, $parsed );
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		return $result + array(
			'page'        => $parsed['page'],
			'per_page'    => $parsed['per_page'],
			'total_pages' => (int) ceil( $result['total'] / $parsed['per_page'] ),
		);
	}

	/**
	 * List revisions.
	 *
	 * @param int   $id Id.
	 * @param array $filters Filters.
	 * @param int   $actor Actor.
	 * @return array|WP_Error Result.
	 */
	public function list_revisions( int $id, array $filters, int $actor ): array|WP_Error {
		$access = $this->get_note( $id, $actor );
		if ( is_wp_error( $access ) ) {
			return $access;
		}
		$page     = $filters['page'] ?? 1;
		$per_page = $filters['per_page'] ?? 30;
		if ( ! NoteInput::positive_id( $page ) || ! NoteInput::positive_id( $per_page ) || (int) $per_page > 100 ) {
			return NoteInput::invalid( 'page' );
		}
		$page     = (int) $page;
		$per_page = (int) $per_page;
		$total    = $this->repository->revision_count( $id );
		if ( NoteRepository::query_failed() ) {
			return NoteRepository::storage_error();
		}
		$revisions = $this->repository->revision_page( $id, $per_page, ( $page - 1 ) * $per_page );
		if ( NoteRepository::query_failed() ) {
			return NoteRepository::storage_error();
		}
		return array(
			'revisions'   => $revisions,
			'total'       => $total,
			'page'        => $page,
			'per_page'    => $per_page,
			'total_pages' => (int) ceil( $total / $per_page ),
		);
	}

	/**
	 * Get revision.
	 *
	 * @param int $id Id.
	 * @param int $version Version.
	 * @param int $actor Actor.
	 * @return array|WP_Error Result.
	 */
	public function get_revision( int $id, int $version, int $actor ): array|WP_Error {
		$access = $this->get_note( $id, $actor );
		if ( is_wp_error( $access ) ) {
			return $access;
		}
		$revision = $this->repository->revision( $id, $version );
		if ( NoteRepository::query_failed() ) {
			return NoteRepository::storage_error();
		}
		if ( null === $revision ) {
			return NoteAccessPolicy::revision_not_found();
		}
		$snapshot = json_decode( $revision['snapshot_json'], true );
		if ( ! is_array( $snapshot ) || ! isset( $snapshot['note'], $snapshot['sources'], $snapshot['references'] ) ) {
			return NoteAccessPolicy::revision_not_found();
		}
		unset( $revision['snapshot_json'] );
		$revision['note'] = $this->project_note( $snapshot['note'], $snapshot['sources'], $snapshot['references'], $actor, $snapshot['assets'] ?? array() );
		return array( 'revision' => $revision );
	}

	/**
	 * Project note.
	 *
	 * @param array $note Note.
	 * @param array $sources Sources.
	 * @param array $references References.
	 * @param int   $actor Actor.
	 * @param array $assets Current or historic authorized image metadata.
	 * @return array Result.
	 */
	public function project_note( array $note, array $sources, array $references, int $actor, array $assets = array() ): array {
		$note['display_title'] = NoteDisplayTitle::for_note( $note, $sources, $assets );
		$note['can_edit']      = $this->policy->can_write_note( $note, $actor );
		$note['can_purge']     = ( new NoteLifecyclePolicy( $this->policy, $this->boards ) )->can_purge( $note, $actor );
		$frontend_url          = TaskBoardUrlResolver::resolve_note( $note['board_name'], (int) $note['id'] );
		$note['frontend_url']  = $frontend_url ? $frontend_url : null;
		$note['source_group']  = NoteSourceGroup::project( $note );
		unset( $note['capture_hash'], $note['content_text'], $note['source_key'], $note['source_title'], $note['source_url'], $note['source_moved'] );
		foreach ( array( 'id', 'created_by', 'updated_by', 'format_version', 'version' ) as $field ) {
			$note[ $field ] = (int) $note[ $field ];
		}
		$note['owner_user_id'] = null === $note['owner_user_id'] ? null : (int) $note['owner_user_id'];
		$note['category_id']   = null === $note['category_id'] ? null : (int) $note['category_id'];
		$note['sources']       = array_map(
			static function ( array $source ): array {
				$locator_json = $source['locator_json'];
				unset( $source['note_id'], $source['locator_json'], $source['position'] );
				$source['id']          = (int) $source['id'];
				$source['locator']     = json_decode( $locator_json ) ?? new \stdClass();
				$source['captured_at'] = str_replace( ' ', 'T', $source['captured_at'] ) . 'Z';
				return $source;
			},
			$sources
		);
		$note['references']    = $this->visible_references( $references, $actor );
		$note['assets']        = NoteAssetProjection::project( $assets, (int) $note['id'] );
		return $note;
	}

	/**
	 * Visible references.
	 *
	 * @param array $references References.
	 * @param int   $actor Actor.
	 * @return array Result.
	 */
	public function visible_references( array $references, int $actor ): array {
		$visible = array();
		foreach ( $references as $reference ) {
			$target = $this->policy->target_summary( (string) $reference['target_type'], (int) $reference['target_id'], $actor );
			if ( null !== $target ) {
				$visible[] = $target + array( 'relation_type' => $reference['relation_type'] );
			}
		}
		return $visible;
	}

	/**
	 * Summary.
	 *
	 * @param array $note Note.
	 * @return array Result.
	 */
	private function summary( array $note ): array {
		$excerpt  = (string) $note['excerpt'];
		$image_id = (int) ( $note['image_id'] ?? 0 );
		return array(
			'id'            => (int) $note['id'],
			'scope'         => $note['scope'],
			'board_name'    => $note['board_name'],
			'owner_user_id' => null === $note['owner_user_id'] ? null : (int) $note['owner_user_id'],
			'title'         => $note['title'],
			'display_title' => NoteDisplayTitle::from_candidates(
				(string) $note['title'],
				(string) ( $note['display_text'] ?? '' ),
				(string) ( $note['display_source_title'] ?? '' ),
				(string) ( $note['display_asset_kind'] ?? '' ),
				(string) $note['created_at']
			),
			'excerpt'       => $excerpt,
			'quote'         => self::quote( (string) ( $note['quote'] ?? '' ), (string) ( $note['own_text'] ?? '' ) ),
			'source'        => NoteSourceGroup::project( $note ),
			'category_id'   => null === $note['category_id'] ? null : (int) $note['category_id'],
			'version'       => (int) $note['version'],
			'created_at'    => $note['created_at'],
			'updated_at'    => $note['updated_at'],
			'trashed_at'    => $note['trashed_at'],
			'image'         => $image_id > 0 ? array(
				'id'           => $image_id,
				'kind'         => $note['image_kind'],
				'alt'          => (string) $note['image_alt'],
				'bytes'        => (int) $note['image_bytes'],
				'download_url' => NoteAssetProjection::download_url( (int) $note['id'], $image_id ),
			) : null,
			'image_count'   => (int) ( $note['image_count'] ?? 0 ),
		);
	}

	/**
	 * Passage a note was made from, unless the note's own text already shows it.
	 *
	 * @param string $quote Beginning of the passage.
	 * @param string $text Beginning of the note's text.
	 * @return string Passage, or an empty string.
	 */
	private static function quote( string $quote, string $text ): string {
		$quote = trim( (string) preg_replace( '/\s+/u', ' ', $quote ) );
		$text  = trim( (string) preg_replace( '/\s+/u', ' ', $text ) );
		return '' === $text || '' === $quote || str_contains( $text, $quote ) ? '' : $quote;
	}

	/**
	 * Parse filters.
	 *
	 * @param array $filters Filters.
	 * @return array|WP_Error Result.
	 */
	private function parse_filters( array $filters ): array|WP_Error {
		$scope    = $filters['scope'] ?? 'visible';
		$state    = $filters['state'] ?? 'active';
		$page     = $filters['page'] ?? 1;
		$per_page = $filters['per_page'] ?? 30;
		$search   = $filters['search'] ?? '';
		$sort     = $filters['sort'] ?? 'updated';
		if ( ! in_array( $sort, array( 'updated', 'newest', 'oldest', 'reading' ), true ) ) {
			return NoteInput::invalid( 'sort' );
		}
		if ( ! in_array( $scope, array( 'visible', 'private', 'board' ), true ) || ! in_array( $state, array( 'active', 'trash', 'all' ), true ) || ! NoteInput::positive_id( $page ) || ! NoteInput::positive_id( $per_page ) || (int) $per_page > 100 || ! is_string( $search ) || 1 !== preg_match( '//u', $search ) || ( function_exists( 'mb_strlen' ) ? mb_strlen( $search, 'UTF-8' ) : strlen( $search ) ) > 200 ) {
			return NoteInput::invalid( 'filters' );
		}
		$parsed = array(
			'scope'    => $scope,
			'state'    => $state,
			'page'     => (int) $page,
			'per_page' => (int) $per_page,
			'search'   => $search,
			'sort'     => $sort,
			'unfiled'  => $filters['unfiled'] ?? false,
		);
		if ( ! is_bool( $parsed['unfiled'] ) ) {
			return NoteInput::invalid( 'unfiled' );
		}
		if ( isset( $filters['board_name'] ) ) {
			if ( ! is_string( $filters['board_name'] ) || ! preg_match( '/^[a-z0-9][a-z0-9_-]{0,190}$/D', $filters['board_name'] ) ) {
				return NoteInput::invalid( 'board_name' );
			}
			$parsed['board_name'] = $filters['board_name'];
		}
		if ( isset( $filters['source_key'] ) ) {
			if ( ! is_string( $filters['source_key'] ) || 1 !== preg_match( '/' . NoteSourceGroup::KEY_PATTERN . '/D', $filters['source_key'] ) ) {
				return NoteInput::invalid( 'source_key' );
			}
			$parsed['source_key'] = $filters['source_key'];
		}
		if ( isset( $filters['category_id'] ) ) {
			if ( ! NoteInput::positive_id( $filters['category_id'] ) ) {
				return NoteInput::invalid( 'category_id' );
			}
			$parsed['category_id'] = (int) $filters['category_id'];
		}
		if ( array_key_exists( 'target_type', $filters ) || array_key_exists( 'target_id', $filters ) ) {
			if ( ! in_array( $filters['target_type'] ?? null, array( 'project', 'task', 'note' ), true ) || ! NoteInput::positive_id( $filters['target_id'] ?? null ) ) {
				return NoteInput::invalid( 'target' );
			}
			$parsed['target_type'] = $filters['target_type'];
			$parsed['target_id']   = (int) $filters['target_id'];
		}
		return $parsed;
	}
}
