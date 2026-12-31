<?php
declare(strict_types=1);

namespace WSAISA\Chat;

defined( 'ABSPATH' ) || exit;

use WSAISA\Core\Schema;

/**
 * Manages chat conversations in a custom DB table (wp_wsaisa_chats).
 *
 * Each conversation has:
 * - id, title, messages (JSON), created_at, updated_at, user_id
 *
 * Messages are stored as a JSON array of {role, content, sources, usage, timestamp}.
 */
final class ConversationManager {

	private \wpdb $db;

	public const TABLE           = 'wsaisa_chats';
	private const SCHEMA_OPTION  = 'wsaisa_chats_schema';
	private const SCHEMA_VERSION = '1';
	private const COLUMNS        = array( 'id', 'user_id', 'title', 'messages', 'message_count', 'created_at', 'updated_at' );

	public function __construct( ?\wpdb $db = null ) {
		$this->db = $db ?? $GLOBALS['wpdb'];
	}

	public function table(): string {
		return $this->db->prefix . self::TABLE;
	}

	public static function ensure_schema( bool $force = false ): bool {
		return Schema::ensure( self::SCHEMA_OPTION, self::SCHEMA_VERSION, array( new self(), 'create_table' ), $force );
	}

	/** Whether the table exists at the current schema version, so nothing queries a missing table. */
	public function is_ready(): bool {
		return Schema::is_current( self::SCHEMA_OPTION, self::SCHEMA_VERSION );
	}

	/**
	 * Create the conversations table.
	 *
	 * @return bool Whether the table now exists with every column.
	 */
	public function create_table(): bool {
		$table   = $this->table();
		$charset = $this->db->get_charset_collate();

		$sql = "CREATE TABLE {$table} (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			user_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
			title VARCHAR(255) NOT NULL DEFAULT '',
			messages LONGTEXT NOT NULL,
			message_count INT UNSIGNED NOT NULL DEFAULT 0,
			created_at DATETIME NOT NULL,
			updated_at DATETIME NOT NULL,
			PRIMARY KEY  (id),
			KEY user_id (user_id),
			KEY updated_at (updated_at)
		) {$charset};";

		return Schema::create_table( $this->db, $table, $sql, self::COLUMNS );
	}

	/**
	 * Create a new conversation.
	 *
	 * @return int The conversation's ID, or 0 when it could not be stored.
	 */
	public function create( string $title = '' ): int {
		if ( ! $this->is_ready() ) {
			return 0;
		}
		$now = current_time( 'mysql', true );

		$this->db->insert(
			$this->table(),
			array(
				'user_id'       => get_current_user_id(),
				'title'         => $title ?: __( 'New conversation', 'whitestudio-ai-site-assistant' ),
				'messages'      => '[]',
				'message_count' => 0,
				'created_at'    => $now,
				'updated_at'    => $now,
			),
			array( '%d', '%s', '%s', '%d', '%s', '%s' )
		);

		return (int) $this->db->insert_id;
	}

	/**
	 * Add a message to a conversation.
	 *
	 * @param int   $conv_id Conversation ID.
	 * @param array $message {role, content, sources?, usage?, timestamp?}
	 */
	public function add_message( int $conv_id, array $message ): void {
		$row = $this->get( $conv_id );
		if ( ! $row ) {
			return;
		}

		$messages   = json_decode( $row['messages'], true ) ?? array();
		$messages[] = array_merge(
			array(
				'role'      => 'user',
				'content'   => '',
				'sources'   => array(),
				'usage'     => null,
				'timestamp' => gmdate( 'c' ),
			),
			$message
		);

		// Auto-generate title from first user message.
		$title = $row['title'];
		// A conversation created under a translated locale stores the translated placeholder.
		if ( 'user' === $message['role'] && in_array( (string) $title, array( '', 'New conversation', __( 'New conversation', 'whitestudio-ai-site-assistant' ) ), true ) ) {
			$title = mb_substr( (string) $message['content'], 0, 60 ); // Plain text; the console escapes it.
		}

		$now = current_time( 'mysql', true );

		$this->db->update(
			$this->table(),
			array(
				'title'         => $title,
				'messages'      => wp_json_encode( $messages, JSON_UNESCAPED_UNICODE ),
				'message_count' => count( $messages ),
				'updated_at'    => $now,
			),
			array( 'id' => $conv_id ),
			array( '%s', '%s', '%d', '%s' ),
			array( '%d' )
		);
	}

	/**
	 * Get a single conversation.
	 *
	 * @return array<string,mixed>|null
	 */
	public function get( int $conv_id ): ?array {
		if ( ! $this->is_ready() ) {
			return null;
		}
		$table = $this->table();
		$uid   = get_current_user_id();
		$row   = $this->db->get_row(
			$this->db->prepare( "SELECT * FROM {$table} WHERE id = %d AND user_id = %d", $conv_id, $uid ), // phpcs:ignore
			ARRAY_A
		);

		return is_array( $row ) ? $row : null;
	}

	/**
	 * List conversations for the current user.
	 *
	 * @return array<int, array<string,mixed>>
	 */
	public function list( int $limit = 50, int $offset = 0 ): array {
		if ( ! $this->is_ready() ) {
			return array();
		}
		$table = $this->table();
		$uid   = get_current_user_id();

		$rows = $this->db->get_results(
			$this->db->prepare(
				"SELECT id, user_id, title, message_count, created_at, updated_at FROM {$table} WHERE user_id = %d ORDER BY updated_at DESC, id DESC LIMIT %d OFFSET %d", // phpcs:ignore
				$uid,
				$limit,
				$offset
			),
			ARRAY_A
		);

		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * Delete a conversation.
	 */
	public function delete( int $conv_id ): void {
		if ( ! $this->is_ready() ) {
			return;
		}
		$table = $this->table();
		$uid   = get_current_user_id();

		$this->db->query(
			$this->db->prepare( "DELETE FROM {$table} WHERE id = %d AND user_id = %d", $conv_id, $uid ) // phpcs:ignore
		);
	}

	/**
	 * Get the last N messages from a conversation for context.
	 *
	 * @return string Formatted conversation history.
	 */
	public function get_recent_context( int $conv_id, int $n = 6 ): string {
		$row = $this->get( $conv_id );
		if ( ! $row ) {
			return '';
		}

		$messages = json_decode( $row['messages'], true ) ?? array();
		$recent   = array_slice( $messages, -$n );
		$context  = '';

		foreach ( $recent as $msg ) {
			$role_label = 'user' === $msg['role'] ? 'User' : 'Assistant';
			$context   .= "{$role_label}: {$msg['content']}\n\n";
		}

		return trim( $context );
	}
}
