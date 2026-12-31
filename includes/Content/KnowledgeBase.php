<?php
declare(strict_types=1);

namespace WSAISA\Content;

defined( 'ABSPATH' ) || exit;

use WSAISA\Core\Schema;
use WSAISA\Support\Text;

/**
 * Knowledge Base storage layer.
 *
 * Manages the custom DB table that holds AI-summarised site content.
 * All queries use $wpdb->prepare() — no raw interpolation.
 */
final class KnowledgeBase {

	public const TABLE_SUFFIX    = 'wsaisa_kb';
	private const SCHEMA_OPTION  = 'wsaisa_kb_schema';
	private const SCHEMA_VERSION = '1';
	private const COLUMNS        = array( 'id', 'post_id', 'post_type', 'title', 'summary', 'keywords', 'category', 'content_type', 'embedding', 'embedding_model', 'content_hash', 'status', 'token_count', 'indexed_at', 'updated_at' );

	private \wpdb $db;

	public function __construct( ?\wpdb $db = null ) {
		$this->db = $db ?? $GLOBALS['wpdb'];
	}

	public function table(): string {
		return $this->db->prefix . self::TABLE_SUFFIX;
	}

	/**
	 * Create the KB table. Idempotent — uses dbDelta.
	 *
	 * @return bool Whether the table now exists with every column.
	 */
	public function create_table(): bool {
		$table   = $this->table();
		$charset = $this->db->get_charset_collate();

		$sql = "CREATE TABLE {$table} (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			post_id BIGINT UNSIGNED NOT NULL,
			post_type VARCHAR(50) NOT NULL DEFAULT 'post',
			title VARCHAR(500) NOT NULL DEFAULT '',
			summary TEXT NOT NULL,
			keywords VARCHAR(1000) NOT NULL DEFAULT '',
			category VARCHAR(200) NOT NULL DEFAULT '',
			content_type VARCHAR(50) NOT NULL DEFAULT '',
			embedding LONGTEXT NULL,
			embedding_model VARCHAR(100) NOT NULL DEFAULT '',
			content_hash VARCHAR(64) NOT NULL DEFAULT '',
			status VARCHAR(20) NOT NULL DEFAULT 'indexed',
			token_count INT UNSIGNED NOT NULL DEFAULT 0,
			indexed_at DATETIME NOT NULL DEFAULT '1970-01-01 00:00:00',
			updated_at DATETIME NOT NULL DEFAULT '1970-01-01 00:00:00',
			PRIMARY KEY  (id),
			UNIQUE KEY post_id (post_id),
			KEY post_type (post_type),
			KEY content_type (content_type),
			KEY status (status),
			KEY content_hash (content_hash)
		) {$charset};";

		return Schema::create_table( $this->db, $table, $sql, self::COLUMNS );
	}

	/** Creates the table, or adds columns that a table from an older version lacks. */
	public static function ensure_schema( bool $force = false ): bool {
		return Schema::ensure( self::SCHEMA_OPTION, self::SCHEMA_VERSION, array( new self(), 'create_table' ), $force );
	}

	/** Whether the table exists at the current schema version, so nothing queries a missing table or column. */
	public function is_ready(): bool {
		return Schema::is_current( self::SCHEMA_OPTION, self::SCHEMA_VERSION );
	}

	/**
	 * Insert or update a KB entry (upsert by post_id).
	 *
	 * @param array{post_id:int, post_type:string, title:string, summary:string, keywords:string, category:string, content_type?:string, content_hash:string, token_count:int} $data
	 */
	public function upsert( array $data ): bool {
		if ( ! $this->is_ready() ) {
			return false;
		}
		$table = $this->table();
		$now   = current_time( 'mysql', true );

		$existing = $this->get_by_post_id( (int) $data['post_id'] );

		if ( $existing ) {
			$result = $this->db->update(
				$table,
				array(
					'post_type'    => sanitize_text_field( $data['post_type'] ),
					'title'        => sanitize_text_field( $data['title'] ),
					'summary'      => wp_kses_post( $data['summary'] ),
					'keywords'     => sanitize_text_field( $data['keywords'] ),
					'category'     => sanitize_text_field( $data['category'] ),
					'content_type' => sanitize_text_field( $data['content_type'] ?? '' ),
					'content_hash' => sanitize_text_field( $data['content_hash'] ),
					'token_count'  => absint( $data['token_count'] ),
					'status'       => 'indexed',
					'indexed_at'   => $now,
					'updated_at'   => $now,
				),
				array( 'post_id' => (int) $data['post_id'] ),
				array( '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%d', '%s', '%s', '%s' ),
				array( '%d' )
			);
		} else {
			$result = $this->db->insert(
				$table,
				array(
					'post_id'      => (int) $data['post_id'],
					'post_type'    => sanitize_text_field( $data['post_type'] ),
					'title'        => sanitize_text_field( $data['title'] ),
					'summary'      => wp_kses_post( $data['summary'] ),
					'keywords'     => sanitize_text_field( $data['keywords'] ),
					'category'     => sanitize_text_field( $data['category'] ),
					'content_type' => sanitize_text_field( $data['content_type'] ?? '' ),
					'content_hash' => sanitize_text_field( $data['content_hash'] ),
					'token_count'  => absint( $data['token_count'] ),
					'status'       => 'indexed',
					'indexed_at'   => $now,
					'updated_at'   => $now,
				),
				array( '%d', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%d', '%s', '%s', '%s' )
			);
		}

		if ( false !== $result ) {
			// New/updated content invalidates cached chat answers.
			\WSAISA\Content\KbCache::bump_version();
		}

		return false !== $result;
	}

	/**
	 * @return array<string, mixed>|null
	 */
	public function get_by_post_id( int $post_id ): ?array {
		if ( ! $this->is_ready() ) {
			return null;
		}
		$table = $this->table();
		$row   = $this->db->get_row(
			$this->db->prepare( "SELECT * FROM {$table} WHERE post_id = %d", $post_id ), // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			ARRAY_A
		);

		return is_array( $row ) ? $row : null;
	}

	/**
	 * Delete a KB entry by post_id.
	 *
	 * @return bool Whether an entry was deleted.
	 */
	public function delete_by_post_id( int $post_id ): bool {
		if ( ! $this->is_ready() ) {
			return false;
		}
		$table  = $this->table();
		$result = $this->db->delete( $table, array( 'post_id' => $post_id ), array( '%d' ) );

		if ( (int) $result > 0 ) {
			\WSAISA\Content\KbCache::bump_version();
		}

		return (int) $result > 0;
	}

	/** A stored UTC time in the site's time zone, language and date format; empty when never set. */
	public static function time_label( string $utc ): string {
		$time = str_starts_with( $utc, '1970' ) ? false : strtotime( $utc . ' UTC' );

		return false === $time ? '' : (string) wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $time );
	}

	/**
	 * Which entries describe an older version of their post: it was changed
	 * after its last indexing, which failed, was paused or is switched off.
	 *
	 * @param int[]|null $post_ids Only look at these posts; null for all.
	 * @return int[] Post IDs.
	 */
	public function outdated_post_ids( ?array $post_ids = null ): array {
		if ( ! $this->is_ready() || array() === $post_ids ) {
			return array();
		}
		$table = $this->table();
		$only  = null === $post_ids ? '' : ' AND k.post_id IN (' . implode( ',', array_map( 'absint', $post_ids ) ) . ')';

		return array_map( 'intval', $this->db->get_col( "SELECT k.post_id FROM {$table} k INNER JOIN {$this->db->posts} p ON p.ID = k.post_id WHERE p.post_status = 'publish' AND p.post_modified_gmt > k.indexed_at{$only}" ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- integers only.
	}

	/** Delete the entries of posts that no longer exist, are not published or have a password; returns how many. */
	public function delete_orphans(): int {
		if ( ! $this->is_ready() ) {
			return 0;
		}
		$deleted = (int) $this->db->query( "DELETE FROM {$this->table()} WHERE post_id NOT IN (SELECT ID FROM {$this->db->posts} WHERE post_status = 'publish' AND post_password = '')" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table names only.
		if ( $deleted > 0 ) {
			\WSAISA\Content\KbCache::bump_version();
		}

		return $deleted;
	}

	/**
	 * Get all KB entries with pagination.
	 *
	 * @return array{items: array<int, array<string, mixed>>, total: int}
	 */
	public function get_all( int $page = 1, int $per_page = 20, string $search = '', string $post_type = '', string $content_type = '' ): array {
		if ( ! $this->is_ready() ) {
			return array(
				'items' => array(),
				'total' => 0,
			);
		}
		$table  = $this->table();
		$offset = max( 0, ( $page - 1 ) * $per_page );

		$where  = '1=1';
		$params = array();

		if ( '' !== $search ) {
			// WordPress stores typed quotes, dashes and "..." in their typographic form, and an AI title may use
			// either: "What's" has to find "What’s", so any one character may stand where one of them was typed. A few
			// typed together ("--", "...", "''") became one, and so did the x of "10x20".
			$like     = '%' . preg_replace( array( '/[\'"`‘’‚“”„′″–—-]{2,}|\.{3}|…/u', '/[\'"`‘’‚“”„′″–—-]|(?<=\d)[x×](?=\d)/u' ), array( '%', '_' ), $this->db->esc_like( $search ) ) . '%';
			$where   .= ' AND (title LIKE %s OR summary LIKE %s OR keywords LIKE %s)';
			$params[] = $like;
			$params[] = $like;
			$params[] = $like;
		}

		if ( '' !== $post_type ) {
			$where   .= ' AND post_type = %s';
			$params[] = $post_type;
		}

		if ( '' !== $content_type ) {
			$where   .= ' AND content_type = %s';
			$params[] = $content_type;
		}

		// Count total.
		$count_sql = "SELECT COUNT(*) FROM {$table} WHERE {$where}"; // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		if ( ! empty( $params ) ) {
			$count_sql = $this->db->prepare( $count_sql, ...$params ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		}
		$total = (int) $this->db->get_var( $count_sql ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared

		// Fetch page.
		$query_sql = "SELECT * FROM {$table} WHERE {$where} ORDER BY updated_at DESC LIMIT %d OFFSET %d"; // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$params[]  = $per_page;
		$params[]  = $offset;
		$items     = $this->db->get_results(
			$this->db->prepare( $query_sql, ...$params ), // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
			ARRAY_A
		);

		return array(
			'items' => is_array( $items ) ? $items : array(),
			'total' => $total,
		);
	}

	/**
	 * Get KB statistics.
	 *
	 * @return array{total:int, indexed:int, pending:int, post_types:array<string,int>, content_types:array<string,int>, last_indexed:string|null}
	 */
	public function get_stats(): array {
		if ( ! $this->is_ready() ) {
			return array(
				'total'         => 0,
				'indexed'       => 0,
				'pending'       => 0,
				'post_types'    => array(),
				'content_types' => array(),
				'last_indexed'  => null,
			);
		}
		$table = $this->table();

		$total   = (int) $this->db->get_var( "SELECT COUNT(*) FROM {$table}" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$indexed = (int) $this->db->get_var( $this->db->prepare( "SELECT COUNT(*) FROM {$table} WHERE status = %s", 'indexed' ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$pending = count( $this->outdated_post_ids() );
		$last    = $this->db->get_var( "SELECT MAX(updated_at) FROM {$table}" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		$type_rows  = $this->db->get_results(
			"SELECT post_type, COUNT(*) as cnt FROM {$table} GROUP BY post_type ORDER BY cnt DESC", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			ARRAY_A
		);
		$post_types = array();
		if ( is_array( $type_rows ) ) {
			foreach ( $type_rows as $row ) {
				$post_types[ $row['post_type'] ] = (int) $row['cnt'];
			}
		}

		$ct_rows       = $this->db->get_results(
			"SELECT content_type, COUNT(*) as cnt FROM {$table} WHERE content_type <> '' GROUP BY content_type ORDER BY cnt DESC", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			ARRAY_A
		);
		$content_types = array();
		if ( is_array( $ct_rows ) ) {
			foreach ( $ct_rows as $row ) {
				$content_types[ $row['content_type'] ] = (int) $row['cnt'];
			}
		}

		return array(
			'total'         => $total,
			'indexed'       => $indexed,
			'pending'       => $pending,
			'post_types'    => $post_types,
			'content_types' => $content_types,
			'last_indexed'  => is_string( $last ) ? $last : null,
		);
	}

	/**
	 * Drop entries of posts that a membership plugin hides from visitors. SQL
	 * cannot tell, and such a restriction may be newer than the entry.
	 *
	 * @param array<int, array<string, mixed>> $entries
	 * @return array<int, array<string, mixed>>
	 */
	private function readable( array $entries ): array {
		$public = PublicPosts::filter( array_column( $entries, 'post_id' ) );

		return array_values( array_filter( $entries, static fn( array $entry ): bool => in_array( (int) $entry['post_id'], $public, true ) ) );
	}

	/**
	 * SQL fragment that keeps only entries whose post is still public: published
	 * and not password-protected. Applied on every read that can reach a visitor,
	 * so an entry indexed before a password was added never leaks its summary.
	 * Built only from the trusted $wpdb->posts table name and literals.
	 */
	private function public_posts_clause(): string {
		return "AND post_id IN (SELECT ID FROM {$this->db->posts} WHERE post_status = 'publish' AND post_password = '')";
	}

	/**
	 * Search the KB for content relevant to a query.
	 * Returns the top N most relevant entries.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public function search( string $query, int $limit = 5 ): array {
		if ( ! $this->is_ready() ) {
			return array();
		}
		$table = $this->table();
		$like  = '%' . $this->db->esc_like( $query ) . '%';

		$results = $this->db->get_results(
			$this->db->prepare(
				"SELECT *, 
					(CASE WHEN title LIKE %s THEN 3 ELSE 0 END) +
					(CASE WHEN keywords LIKE %s THEN 2 ELSE 0 END) +
					(CASE WHEN summary LIKE %s THEN 1 ELSE 0 END) AS relevance
				FROM {$table}
				WHERE (title LIKE %s OR keywords LIKE %s OR summary LIKE %s) AND status = 'indexed' {$this->public_posts_clause()}
				ORDER BY relevance DESC, updated_at DESC
				LIMIT %d",
				$like,
				$like,
				$like,
				$like,
				$like,
				$like,
				$limit
			),
			ARRAY_A
		);

		return $this->readable( is_array( $results ) ? $results : array() );
	}

	/**
	 * Build a numbered context block plus a reference map for source citation.
	 *
	 * Each entry is prefixed with a [n] reference the AI can cite; the map lets
	 * the engine turn those numbers back into real post links — regardless of
	 * the language the visitor asked in.
	 *
	 * @param string $question Entries that match its words come first; empty for the most recent entries only.
	 * @return array{context:string, map:array<int, array{post_id:int, title:string}>}
	 */
	public function get_context_with_refs( int $max_entries = 40, int $max_chars = 12000, string $question = '' ): array {
		return $this->build_context_refs( $this->relevant_entries( $question, $max_entries ), $max_chars );
	}

	/**
	 * Public entries for a question, best first: $first, then entries matching the
	 * words of the question, then the most recent ones until $limit is reached.
	 *
	 * @param array<int, array<string, mixed>> $first Entries already found another way (semantic search).
	 * @return array<int, array<string, mixed>>
	 */
	public function relevant_entries( string $question, int $limit, array $first = array() ): array {
		if ( ! $this->is_ready() ) {
			return array();
		}
		$entries = array();
		foreach ( array_merge( $first, $this->readable( $this->match_words( $question, $limit ) ) ) as $entry ) {
			$entries[ (int) $entry['post_id'] ] ??= $entry;
		}
		if ( count( $entries ) < $limit ) {
			$table  = $this->table();
			$recent = $this->db->get_results(
				$this->db->prepare(
					"SELECT post_id, title, post_type, summary, keywords, category, content_type FROM {$table} WHERE status = 'indexed' {$this->public_posts_clause()} ORDER BY updated_at DESC LIMIT %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
					$limit
				),
				ARRAY_A
			);
			foreach ( $this->readable( is_array( $recent ) ? $recent : array() ) as $entry ) {
				$entries[ (int) $entry['post_id'] ] ??= $entry;
			}
		}

		return array_slice( array_values( $entries ), 0, $limit );
	}

	/**
	 * Public entries that contain words of the question, best match first.
	 *
	 * A word found in few entries says more than one found in most of them, so
	 * each word is weighted by its rarity on this site. That ranks out words such
	 * as "how" or "the" in every language without a stop-word list.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	private function match_words( string $question, int $limit ): array {
		$words = self::words( $question );
		if ( array() === $words ) {
			return array();
		}
		$table = $this->table();
		$where = "status = 'indexed' {$this->public_posts_clause()}";
		$likes = array_map( fn( string $word ): string => '%' . $this->db->esc_like( $word ) . '%', $words );

		// How many entries contain each word.
		$counts = implode( ', ', array_fill( 0, count( $likes ), "SUM(CASE WHEN CONCAT(title, ' ', keywords, ' ', summary) LIKE %s THEN 1 ELSE 0 END)" ) );
		$found  = $this->db->get_row( $this->db->prepare( "SELECT COUNT(*), {$counts} FROM {$table} WHERE {$where}", ...$likes ), ARRAY_N ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders -- one placeholder per word.
		if ( ! is_array( $found ) ) {
			return array();
		}

		$score = array();
		$any   = array();
		$args  = array();
		foreach ( $likes as $i => $like ) {
			$in = (int) ( $found[ $i + 1 ] ?? 0 );
			if ( 0 === $in ) {
				continue;
			}
			$weight  = log( 1 + (int) $found[0] / $in );
			$score[] = '(CASE WHEN title LIKE %s THEN 3 ELSE 0 END + CASE WHEN keywords LIKE %s THEN 2 ELSE 0 END + CASE WHEN summary LIKE %s THEN 1 ELSE 0 END) * %f';
			$any[]   = 'title LIKE %s OR keywords LIKE %s OR summary LIKE %s';
			array_push( $args, $like, $like, $like, $weight );
		}
		if ( array() === $score ) {
			return array();
		}
		foreach ( $likes as $i => $like ) {
			if ( (int) ( $found[ $i + 1 ] ?? 0 ) > 0 ) {
				array_push( $args, $like, $like, $like );
			}
		}
		$args[] = $limit;
		$score  = implode( ' + ', $score );
		$any    = implode( ' OR ', $any );
		$rows   = $this->db->get_results(
			$this->db->prepare( "SELECT post_id, title, post_type, summary, keywords, category, content_type, {$score} AS relevance FROM {$table} WHERE ({$any}) AND {$where} ORDER BY relevance DESC, updated_at DESC LIMIT %d", ...$args ), // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders -- one group of placeholders per word.
			ARRAY_A
		);

		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * The words of a question worth searching for, at most 16, longest first.
	 *
	 * Scripts written without spaces are cut into pairs of characters. A plural
	 * "s" is dropped, because the search also finds a word inside a longer one.
	 *
	 * @return string[]
	 */
	public static function words( string $question ): array {
		$words = array();
		preg_match_all( '/[\p{Han}\p{Hiragana}\p{Katakana}\p{Thai}\p{Lao}\p{Khmer}\p{Myanmar}]+|[\p{L}\p{N}\p{M}]+/u', Text::lower( $question ), $found );
		foreach ( $found[0] as $word ) {
			$length = mb_strlen( $word );
			if ( preg_match( '/^[\p{Han}\p{Hiragana}\p{Katakana}\p{Thai}\p{Lao}\p{Khmer}\p{Myanmar}]/u', $word ) ) {
				for ( $i = 0; $i < max( 1, $length - 1 ); $i++ ) {
					$words[] = mb_substr( $word, $i, 2 );
				}
			} elseif ( $length > 2 || preg_match( '/^\p{N}+$/u', $word ) ) {
				$words[] = $length > 4 && str_ends_with( $word, 's' ) ? substr( $word, 0, -1 ) : $word;
			}
		}
		$words = array_values( array_unique( $words ) );
		usort( $words, static fn( string $a, string $b ): int => mb_strlen( $b ) <=> mb_strlen( $a ) );

		return array_slice( $words, 0, 16 );
	}

	/**
	 * Format a given set of KB entries into a numbered context block + ref map.
	 * Shared by recency and semantic (vector) retrieval so citations stay uniform.
	 *
	 * @param array<int, array<string, mixed>> $entries
	 * @return array{context:string, map:array<int, array{post_id:int, title:string}>}
	 */
	public function build_context_refs( array $entries, int $max_chars = 12000 ): array {
		if ( empty( $entries ) ) {
			return array(
				'context' => '',
				'map'     => array(),
			);
		}

		$context = '';
		$length  = 0;
		$map     = array();
		$n       = 0;

		foreach ( $entries as $entry ) {
			++$n;
			$kind = ( $entry['content_type'] ?? '' ) ?: ( $entry['post_type'] ?? '' );
			$line = sprintf(
				"[%d] (%s) %s: %s (keywords: %s)\n",
				$n,
				$kind,
				$entry['title'] ?? '',
				$entry['summary'] ?? '',
				$entry['keywords'] ?? ''
			);

			if ( $length + mb_strlen( $line ) > $max_chars ) {
				--$n;
				break;
			}
			$length += mb_strlen( $line );

			$context  .= $line;
			$map[ $n ] = array(
				'post_id' => (int) ( $entry['post_id'] ?? 0 ),
				'title'   => html_entity_decode( (string) ( $entry['title'] ?? '' ), ENT_QUOTES, 'UTF-8' ),
			);
		}

		return array(
			'context' => trim( $context ),
			'map'     => $map,
		);
	}

	/**
	 * Store an embedding vector for a post.
	 *
	 * @param array<int, float> $vector
	 */
	public function update_embedding( int $post_id, array $vector, string $model ): bool {
		if ( ! $this->is_ready() ) {
			return false;
		}
		$result = $this->db->update(
			$this->table(),
			array(
				'embedding'       => wp_json_encode( $vector ),
				'embedding_model' => sanitize_text_field( $model ),
			),
			array( 'post_id' => $post_id ),
			array( '%s', '%s' ),
			array( '%d' )
		);

		return false !== $result;
	}

	/**
	 * How many indexed entries already carry an embedding for the given model.
	 */
	public function count_with_embeddings( string $model = '' ): int {
		if ( ! $this->is_ready() ) {
			return 0;
		}
		$table = $this->table();

		if ( '' !== $model ) {
			return (int) $this->db->get_var(
				$this->db->prepare(
					"SELECT COUNT(*) FROM {$table} WHERE embedding IS NOT NULL AND embedding <> '' AND embedding_model = %s", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
					$model
				)
			);
		}

		return (int) $this->db->get_var(
			"SELECT COUNT(*) FROM {$table} WHERE embedding IS NOT NULL AND embedding <> ''" // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		);
	}

	/** How many indexed entries semantic search cannot find: without an embedding for this model. */
	public function count_without_embeddings( string $model ): int {
		if ( ! $this->is_ready() ) {
			return 0;
		}
		$table = $this->table();

		return (int) $this->db->get_var(
			$this->db->prepare(
				"SELECT COUNT(*) FROM {$table} WHERE status = 'indexed' AND (embedding IS NULL OR embedding = '' OR embedding_model <> %s)", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$model
			)
		);
	}

	/**
	 * One batch of stored embeddings, in table order.
	 *
	 * A vector takes tens of kilobytes, so a whole site's vectors do not fit into
	 * the memory of one request: callers walk through them in batches and ask
	 * get_by_post_ids() for the texts of the few entries they keep.
	 *
	 * @param int $after_id Row id of the last row of the previous batch.
	 * @return array<int, array{id:string, post_id:string, embedding:string}> Rows with the embedding as JSON.
	 */
	public function get_vectors( string $model, int $after_id = 0, int $limit = 100 ): array {
		if ( ! $this->is_ready() ) {
			return array();
		}
		$table = $this->table();

		$rows = $this->db->get_results(
			$this->db->prepare(
				"SELECT id, post_id, embedding FROM {$table} WHERE id > %d AND status = 'indexed' AND embedding <> '' AND embedding_model = %s {$this->public_posts_clause()} ORDER BY id ASC LIMIT %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$after_id,
				$model,
				$limit
			),
			ARRAY_A
		);
		// wpdb would otherwise hold a second copy of the batch until the next query.
		$this->db->flush();

		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * Public entries without their embeddings, in the order of the given post IDs.
	 *
	 * @param int[] $post_ids
	 * @return array<int, array<string, mixed>>
	 */
	public function get_by_post_ids( array $post_ids ): array {
		if ( ! $this->is_ready() || array() === $post_ids ) {
			return array();
		}
		$table = $this->table();
		$list  = implode( ',', array_map( 'absint', $post_ids ) );
		$rows  = $this->db->get_results( "SELECT post_id, title, post_type, summary, keywords, category, content_type FROM {$table} WHERE post_id IN ({$list})", ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- integers only.
		$rows  = is_array( $rows ) ? array_column( $rows, null, 'post_id' ) : array();

		return $this->readable( array_values( array_filter( array_map( static fn( int $id ) => $rows[ $id ] ?? null, $post_ids ) ) ) );
	}

	/**
	 * Get indexed summaries as a compact context string for AI prompts.
	 *
	 * @param string $question Entries that match its words come first; empty for the most recent entries only.
	 */
	public function get_context_for_ai( int $max_entries = 50, int $max_chars = 12000, string $question = '' ): string {
		$context = '';
		$length  = 0;
		foreach ( $this->relevant_entries( $question, $max_entries ) as $entry ) {
			$line    = sprintf(
				'[%s] %s: %s (keywords: %s)',
				$entry['post_type'],
				$entry['title'],
				$entry['summary'],
				$entry['keywords']
			);
			$length += mb_strlen( $line ) + 1;
			if ( $length > $max_chars ) {
				break;
			}
			$context .= $line . "\n";
		}

		return trim( $context );
	}

	/**
	 * Truncate all KB entries (full re-index).
	 */
	public function truncate(): void {
		if ( ! $this->is_ready() ) {
			return;
		}
		$table = $this->table();
		$this->db->query( "TRUNCATE TABLE {$table}" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		\WSAISA\Content\KbCache::bump_version();
	}

	/**
	 * Check if the KB table exists.
	 */
	public function table_exists(): bool {
		$table  = $this->table();
		$exists = $this->db->get_var(
			$this->db->prepare( 'SHOW TABLES LIKE %s', $table )
		);

		return $exists === $table;
	}
}
