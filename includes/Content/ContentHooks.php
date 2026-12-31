<?php
declare(strict_types=1);

namespace WSAISA\Content;

defined( 'ABSPATH' ) || exit;

use WSAISA\Core\Settings;
use WSAISA\Logging\Logger;

/**
 * WordPress hooks that keep the Knowledge Base in sync with site content.
 *
 * Fires on:
 * - transition_post_status  (publish / unpublish)
 * - save_post               (edit to an already-published post)
 * - wp_trash_post           (move to trash)
 * - deleted_post            (permanent delete)
 *
 * All handlers are lightweight: they schedule a single-post re-index via
 * wp_schedule_single_event() so the save request is never blocked by an
 * AI API call.
 */
final class ContentHooks {

	public const CRON_ACTION = 'wsaisa_index_post';

	/** Index jobs that waited when the plugin was deactivated. */
	private const QUEUE_OPTION = 'wsaisa_index_queue';

	/** Seconds to wait before each new attempt after a failure. */
	private const RETRY_DELAYS = array( 5 * MINUTE_IN_SECONDS, 30 * MINUTE_IN_SECONDS, 2 * HOUR_IN_SECONDS, 12 * HOUR_IN_SECONDS );

	/** Seconds between two looks at a site that shows one page to everybody, such as "Coming soon". */
	private const COVERED_DELAY = 2 * HOUR_IN_SECONDS;

	/** How many posts that visitors could not read are checked again when another one turns out to be readable. */
	private const LOOK_AGAIN = 5;

	/** Seconds after a pass found such a post readable; the pass itself may reach the others until then. */
	private const LOOK_AGAIN_DELAY = 10 * MINUTE_IN_SECONDS;

	private Logger $logger;

	public function __construct( ?Logger $logger = null ) {
		$this->logger = $logger ?? new Logger();
	}

	/**
	 * Register all WordPress hooks.
	 */
	public function register(): void {
		// Auto-index when a post is published or updated.
		add_action( 'transition_post_status', array( $this, 'on_status_change' ), 20, 3 );

		// Remove from KB when trashed or deleted.
		add_action( 'wp_trash_post', array( $this, 'on_trash' ), 10, 1 );
		add_action( 'deleted_post', array( $this, 'on_delete' ), 10, 1 );

		// Cron handler for deferred single-post indexing.
		add_action( self::CRON_ACTION, array( $this, 'run_deferred_index' ), 10, 2 );
	}

	/**
	 * Handle post status transitions.
	 *
	 * @param string   $new_status New post status.
	 * @param string   $old_status Old post status.
	 * @param \WP_Post $post       Post object.
	 */
	public function on_status_change( string $new_status, string $old_status, \WP_Post $post ): void {
		// Only react to publish transitions.
		if ( 'publish' !== $new_status ) {
			// If unpublished, remove from KB.
			if ( 'publish' === $old_status ) {
				$this->remove_from_kb( (int) $post->ID );
			}
			return;
		}

		// A password added to a published post removes it from the knowledge
		// base at once, without waiting for the deferred index job.
		if ( '' !== (string) $post->post_password ) {
			$this->remove_from_kb( (int) $post->ID );
			return;
		}

		// Skip autosaves and revisions.
		if ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) {
			return;
		}
		if ( wp_is_post_revision( $post->ID ) ) {
			return;
		}
		if ( ! Settings::get( 'kb_auto_index', true ) ) {
			return;
		}
		if ( ! in_array( $post->post_type, ( new ContentIndexer() )->get_indexable_types(), true ) ) {
			return;
		}

		// Schedule deferred indexing (non-blocking).
		$this->schedule_index( (int) $post->ID );
	}

	/**
	 * Handle post trashing.
	 *
	 * @param int $post_id
	 */
	public function on_trash( int $post_id ): void {
		$this->remove_from_kb( $post_id );
	}

	/**
	 * Handle permanent post deletion.
	 *
	 * @param int $post_id
	 */
	public function on_delete( int $post_id ): void {
		$this->remove_from_kb( $post_id );
	}

	/**
	 * Cron callback: index a single post, and try again later when that failed.
	 *
	 * @param int $post_id
	 * @param int $attempt How often this version of the post failed before.
	 */
	public function run_deferred_index( int $post_id, int $attempt = 0 ): void {
		$indexer    = new ContentIndexer();
		$was_hidden = PageProbe::is_hidden( $post_id );
		$result     = $indexer->index_single( $post_id );

		$covered = PageProbe::SITE_COVERED === ( $result['code'] ?? '' );
		if ( 'paused' === $result['status'] || $covered ) {
			// Nothing was sent, so this is no failed attempt. The budget starts again next month or when it is raised, and the site opens some day.
			wp_schedule_single_event( time() + ( $covered ? self::COVERED_DELAY : DAY_IN_SECONDS ), self::CRON_ACTION, $attempt > 0 ? array( $post_id, $attempt ) : array( $post_id ) );
		} elseif ( 'error' === $result['status'] && isset( self::RETRY_DELAYS[ $attempt ] )
			&& ! in_array( $result['code'] ?? '', array( 'not_configured', 'storage_unavailable' ), true ) ) {
			wp_schedule_single_event( time() + self::RETRY_DELAYS[ $attempt ], self::CRON_ACTION, array( $post_id, $attempt + 1 ) );
		}
		if ( 'indexed' === $result['status'] || 'unchanged' === ( $result['code'] ?? '' ) ) {
			$this->look_again( $indexer, $was_hidden );
		}
		if ( 'skipped' === $result['status'] || $covered ) { // The latter every two hours, for weeks: that would push everything else out of the log.
			return;
		}

		$this->logger->info(
			'kb_cron',
			sprintf( 'Deferred index post %d: %s — %s', $post_id, $result['status'], $result['message'] )
		);
	}

	/**
	 * Visitors can read a post, so the site may have been opened since others were found hidden: check a few of those.
	 * Each one that was hidden and is readable now leads to more, so an opened site is done soon and one for members costs little.
	 *
	 * @param bool $was_hidden Whether the post is such a one. For all others, the last job of many is enough.
	 */
	private function look_again( ContentIndexer $indexer, bool $was_hidden ): void {
		if ( ! Settings::get( 'kb_auto_index', true ) || ( ! $was_hidden && ( self::next_job() ?? PHP_INT_MAX ) <= time() ) ) {
			return;
		}
		foreach ( $indexer->some_hidden_posts( self::LOOK_AGAIN ) as $post_id ) {
			$this->schedule_index( $post_id );
		}
	}

	/** The same for a pass that found this post readable. */
	public static function look_again_later( int $post_id ): void {
		$at = time() + self::LOOK_AGAIN_DELAY;
		if ( Settings::get( 'kb_auto_index', true ) && ( self::next_job() ?? PHP_INT_MAX ) > $at ) {
			wp_schedule_single_event( $at, self::CRON_ACTION, array( $post_id ) );
		}
	}

	/** When the first waiting index job is due. wp_next_scheduled() needs the post ID each job was queued with. */
	public static function next_job(): ?int {
		foreach ( (array) _get_cron_array() as $time => $hooks ) {
			if ( isset( $hooks[ self::CRON_ACTION ] ) ) {
				return (int) $time;
			}
		}

		return null;
	}

	/**
	 * On deactivation: take the waiting jobs out of WP-Cron, which would drop them
	 * one by one while nothing handles them, and keep them for the next activation.
	 */
	public static function put_queue_away(): void {
		$queue = array();
		foreach ( (array) _get_cron_array() as $time => $hooks ) {
			foreach ( $hooks[ self::CRON_ACTION ] ?? array() as $event ) {
				$queue[] = array( (int) $time, (array) $event['args'] );
			}
		}
		if ( array() !== $queue ) {
			update_option( self::QUEUE_OPTION, $queue, false );
		}
		wp_unschedule_hook( self::CRON_ACTION );
	}

	/** On activation: bring those jobs back and add the indexed posts that were changed in the meantime. */
	public static function restore_queue(): void {
		$queue = get_option( self::QUEUE_OPTION, array() );
		delete_option( self::QUEUE_OPTION );
		$waiting = array();
		foreach ( is_array( $queue ) ? $queue : array() as $job ) {
			$waiting[] = (int) $job[1][0];
			wp_schedule_single_event( max( (int) $job[0], time() + 5 ), self::CRON_ACTION, $job[1] );
		}
		if ( ! Settings::get( 'kb_auto_index', true ) ) {
			return;
		}
		foreach ( array_diff( ( new KnowledgeBase() )->outdated_post_ids(), $waiting ) as $post_id ) {
			wp_schedule_single_event( time() + 5, self::CRON_ACTION, array( $post_id ) );
		}
	}

	/**
	 * Schedule a single-post index via WP-Cron (fires in ~5 seconds).
	 */
	private function schedule_index( int $post_id ): void {
		// Avoid duplicate schedules, but do not let new content wait for a job that was put off.
		$next = wp_next_scheduled( self::CRON_ACTION, array( $post_id ) );
		if ( false !== $next && $next <= time() + 5 ) {
			return;
		}
		wp_clear_scheduled_hook( self::CRON_ACTION, array( $post_id ) );

		wp_schedule_single_event( time() + 5, self::CRON_ACTION, array( $post_id ) );
	}

	/**
	 * Remove a post from the Knowledge Base.
	 */
	private function remove_from_kb( int $post_id ): void {
		$indexer = new ContentIndexer();
		$indexer->remove_post( $post_id );
	}
}
