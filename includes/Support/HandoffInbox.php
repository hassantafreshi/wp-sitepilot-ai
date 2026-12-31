<?php
declare(strict_types=1);

namespace WSAISA\Support;

defined( 'ABSPATH' ) || exit;

use WSAISA\Core\Schema;

/**
 * Private, administrator-only inbox for visitor-initiated human handoffs.
 * We do not retain ordinary widget chats: clicking the handoff button is the
 * visitor's explicit request to pass the supplied messages to a human.
 *
 * Archiving is separate from the status: an archived thread keeps its status,
 * leaves the inbox list and no longer counts as waiting, and can be moved back.
 */
final class HandoffInbox {

	public const TABLE           = 'wsaisa_handoffs';
	public const STATUSES        = array( 'new', 'in_progress', 'resolved', 'failed' );
	private const SCHEMA_OPTION  = 'wsaisa_handoff_inbox_schema';
	private const SCHEMA_VERSION = '3';
	private const COLUMNS        = 'id, status, visitor_name, visitor_email, visitor_phone, visitor_website, messages, created_at, updated_at, archived_at';
	private \wpdb $db;

	public function __construct( ?\wpdb $db = null ) {
		$this->db = $db ?? $GLOBALS['wpdb'];
	}

	public function table(): string {
		return $this->db->prefix . self::TABLE;
	}

	public static function ensure_schema( bool $force = false ): bool {
		return Schema::ensure( self::SCHEMA_OPTION, self::SCHEMA_VERSION, array( new self(), 'create_table' ), $force );
	}

	/** Whether the table exists at the current schema version, so reads never query a missing column. */
	public function is_ready(): bool {
		return Schema::is_current( self::SCHEMA_OPTION, self::SCHEMA_VERSION );
	}

	/** @return bool Whether the table now exists with every column. */
	public function create_table(): bool {
		$table = $this->table();
		$sql   = "CREATE TABLE {$table} (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			status VARCHAR(20) NOT NULL DEFAULT 'new',
			visitor_name VARCHAR(120) NOT NULL DEFAULT '',
			visitor_email VARCHAR(190) NOT NULL DEFAULT '',
			visitor_phone VARCHAR(40) NOT NULL DEFAULT '',
			visitor_website VARCHAR(255) NOT NULL DEFAULT '',
			messages LONGTEXT NOT NULL,
			created_at DATETIME NOT NULL,
			updated_at DATETIME NOT NULL,
			archived_at DATETIME NULL DEFAULT NULL,
			PRIMARY KEY  (id),
			KEY status (status),
			KEY updated_at (updated_at),
			KEY archived_at (archived_at)
		) {$this->db->get_charset_collate()};";
		return Schema::create_table( $this->db, $table, $sql, explode( ', ', self::COLUMNS ) );
	}

	/**
	 * Stores a request. The same request sent again after no channel accepted it updates its thread instead of adding a second one.
	 *
	 * @param array<int,array{role:string,content:string}> $messages
	 * @param string                                        $phone   Already validated by the caller.
	 * @param string                                        $website Already validated by the caller (http or https).
	 * @return int The thread's ID, or 0 when it could not be stored.
	 */
	public function record( array $messages, string $name, string $email, string $status, string $phone = '', string $website = '' ): int {
		if ( ! $this->is_ready() ) {
			return 0;
		}
		$now     = current_time( 'mysql', true );
		$request = array(
			'visitor_name'    => mb_substr( sanitize_text_field( $name ), 0, 120 ),
			'visitor_email'   => sanitize_email( $email ),
			'visitor_phone'   => mb_substr( sanitize_text_field( $phone ), 0, 40 ),
			'visitor_website' => mb_substr( esc_url_raw( $website, array( 'http', 'https' ) ), 0, 255 ),
			'messages'        => (string) wp_json_encode( $messages, JSON_UNESCAPED_UNICODE ),
		);
		$failed  = $this->find_undelivered( $request );
		if ( $failed > 0 ) {
			$this->set_status( $failed, $status );
			return $failed;
		}
		$this->db->insert(
			$this->table(),
			$request + array(
				'status'     => $this->valid_status( $status ),
				'created_at' => $now,
				'updated_at' => $now,
			),
			array( '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s' )
		);
		return (int) $this->db->insert_id;
	}

	/**
	 * A thread of the last day that no channel accepted and that holds exactly this request, or 0.
	 *
	 * @param array<string,string> $request Stored values by column.
	 */
	private function find_undelivered( array $request ): int {
		$rows = $this->db->get_results(
			$this->db->prepare(
				'SELECT id, ' . implode( ', ', array_keys( $request ) ) . " FROM {$this->table()} WHERE status = 'failed' AND archived_at IS NULL AND created_at >= %s ORDER BY id DESC LIMIT 20", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQL.NotPrepared -- fixed internal table and column names.
				gmdate( 'Y-m-d H:i:s', time() - DAY_IN_SECONDS )
			),
			ARRAY_A
		);
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$id = (int) $row['id'];
			unset( $row['id'] );
			if ( $row === $request ) {
				return $id;
			}
		}
		return 0;
	}

	/**
	 * Threads in the inbox (not archived), or only archived threads, most recent activity first.
	 *
	 * @return array<int,array<string,mixed>>
	 */
	public function list( int $limit = 50, int $offset = 0, bool $archived = false ): array {
		if ( ! $this->is_ready() ) {
			return array();
		}
		$limit  = max( 1, min( 100, $limit ) );
		$offset = max( 0, $offset );
		$where  = $archived ? 'archived_at IS NOT NULL' : 'archived_at IS NULL';
		$rows   = $this->db->get_results(
			$this->db->prepare( 'SELECT ' . self::COLUMNS . " FROM {$this->table()} WHERE {$where} ORDER BY updated_at DESC LIMIT %d OFFSET %d", $limit, $offset ), // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- fixed internal table, column list and archive condition.
			ARRAY_A
		);
		return is_array( $rows ) ? array_map( array( $this, 'normalize' ), $rows ) : array();
	}

	/**
	 * Threads a person has not picked up yet (status "new"), not counting archived ones.
	 */
	public function count_new(): int {
		return $this->count_status( 'new' );
	}

	/**
	 * Threads no channel accepted (status "failed"), so nobody on the team was notified. Archived ones are not counted.
	 */
	public function count_failed(): int {
		return $this->count_status( 'failed' );
	}

	/**
	 * Returns 0 until the inbox table has been created, so a fresh install never queries a missing table.
	 */
	private function count_status( string $status ): int {
		if ( ! $this->is_ready() ) {
			return 0;
		}
		return (int) $this->db->get_var(
			$this->db->prepare( "SELECT COUNT(*) FROM {$this->table()} WHERE status = %s AND archived_at IS NULL", $this->valid_status( $status ) ) // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name is a fixed internal identifier.
		);
	}

	/**
	 * Threads in the inbox (not archived), or only archived threads, for the inbox pagination.
	 */
	public function count_threads( bool $archived = false ): int {
		if ( ! $this->is_ready() ) {
			return 0;
		}
		$where = $archived ? 'archived_at IS NOT NULL' : 'archived_at IS NULL';
		return (int) $this->db->get_var( "SELECT COUNT(*) FROM {$this->table()} WHERE {$where}" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- fixed internal table and archive condition.
	}

	/** @return array<string,mixed>|null */
	public function get( int $id ): ?array {
		if ( ! $this->is_ready() ) {
			return null;
		}
		$row = $this->db->get_row(
			$this->db->prepare( 'SELECT ' . self::COLUMNS . " FROM {$this->table()} WHERE id = %d", $id ), // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- fixed internal table and column list.
			ARRAY_A
		);
		return is_array( $row ) ? $this->normalize( $row ) : null;
	}

	public function set_status( int $id, string $status ): bool {
		return false !== $this->db->update(
			$this->table(),
			array(
				'status'     => $this->valid_status( $status ),
				'updated_at' => current_time( 'mysql', true ),
			),
			array( 'id' => $id ),
			array( '%s', '%s' ),
			array( '%d' )
		);
	}

	/**
	 * Archives a thread or moves it back to the inbox. The status and the activity date are kept,
	 * so a thread returns to the same place in the list.
	 */
	public function set_archived( int $id, bool $archived ): bool {
		return false !== $this->db->update(
			$this->table(),
			array( 'archived_at' => $archived ? current_time( 'mysql', true ) : null ),
			array( 'id' => $id ),
			array( '%s' ),
			array( '%d' )
		);
	}

	/**
	 * Archives every resolved thread still in the inbox.
	 *
	 * @return array{count:int,archived_at:string} How many threads moved, and the archive time written to them.
	 */
	public function archive_resolved(): array {
		$now = current_time( 'mysql', true );
		if ( ! $this->is_ready() ) {
			return array(
				'count'       => 0,
				'archived_at' => $now,
			);
		}
		$count = $this->db->query(
			$this->db->prepare( "UPDATE {$this->table()} SET archived_at = %s WHERE status = %s AND archived_at IS NULL", $now, 'resolved' ) // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name is a fixed internal identifier.
		);
		return array(
			'count'       => is_int( $count ) ? $count : 0,
			'archived_at' => $now,
		);
	}

	/** @param array<string,mixed> $row @return array<string,mixed> */
	private function normalize( array $row ): array {
		$messages           = json_decode( (string) ( $row['messages'] ?? '' ), true );
		$row['id']          = (int) ( $row['id'] ?? 0 );
		$row['messages']    = is_array( $messages ) ? $messages : array();
		$row['archived_at'] = isset( $row['archived_at'] ) && '' !== (string) $row['archived_at'] ? (string) $row['archived_at'] : null;
		return $row;
	}

	private function valid_status( string $status ): string {
		return in_array( $status, self::STATUSES, true ) ? $status : 'new';
	}
}
