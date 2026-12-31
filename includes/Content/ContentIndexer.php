<?php
declare(strict_types=1);

namespace WSAISA\Content;

defined( 'ABSPATH' ) || exit;

use WSAISA\Logging\Logger;
use WSAISA\Providers\ProviderException;
use WSAISA\Providers\ProviderManager;
use WSAISA\Usage\UsageTracker;

/**
 * Batch content indexer. Reads WordPress posts, pages and any custom post
 * types chosen in settings in small batches,
 * summarises each via AI, and stores the result in the Knowledge Base table.
 *
 * Designed for AJAX-driven progress: the admin UI calls /kb/index/batch
 * repeatedly, each time processing BATCH_SIZE posts, until all are done.
 */
final class ContentIndexer {

	/** Posts processed per AJAX batch (keeps each request < 30 s). */
	public const BATCH_SIZE = 3;

	/** Post types eligible for indexing. */
	private const INDEXABLE_TYPES = array( 'post', 'page' );

	private KnowledgeBase $kb;
	private Logger $logger;

	public function __construct( ?KnowledgeBase $kb = null, ?Logger $logger = null ) {
		$this->kb     = $kb ?? new KnowledgeBase();
		$this->logger = $logger ?? new Logger();
	}

	/**
	 * Get the total number of indexable posts, optionally narrowed by filters.
	 *
	 * @param array{post_types?:array<int,string>, categories?:array<int,int>} $filters
	 */
	public function get_total_posts( array $filters = array() ): int {
		return $this->count_posts( $filters );
	}

	/**
	 * How many of them were skipped because visitors cannot read them. They need no entry.
	 *
	 * @param array{post_types?:array<int,string>, categories?:array<int,int>} $filters
	 */
	public function get_hidden_posts( array $filters = array() ): int {
		// phpcs:disable WordPress.DB.SlowDBQuery -- the key is indexed and few posts have it.
		return $this->count_posts(
			$filters,
			array(
				'meta_key'     => PageProbe::HIDDEN_META,
				'meta_value'   => PageProbe::IN_PART,
				'meta_compare' => '!=',
			)
		);
		// phpcs:enable WordPress.DB.SlowDBQuery
	}

	/**
	 * A few of them, others every time. They may be readable by now: nothing reports that a site was opened.
	 *
	 * @return int[]
	 */
	public function some_hidden_posts( int $limit ): array {
		$opens = PageProbe::opens_pages(); // Otherwise only the posts that need no opened page can be checked.

		// phpcs:disable WordPress.DB.SlowDBQuery -- as above.
		return array_map(
			'intval',
			get_posts(
				array(
					'post_type'      => $this->get_indexable_types(),
					'post_status'    => 'publish',
					'has_password'   => false,
					'fields'         => 'ids',
					'posts_per_page' => $limit,
					'orderby'        => 'rand',
					'meta_key'       => PageProbe::HIDDEN_META,
					'meta_value'     => $opens ? PageProbe::IN_PART : PageProbe::NOT_PUBLIC,
					'meta_compare'   => $opens ? '!=' : '=',
				)
			)
		);
		// phpcs:enable WordPress.DB.SlowDBQuery
	}

	/**
	 * @param array{post_types?:array<int,string>, categories?:array<int,int>} $filters
	 * @param array<string, string>                                            $more Further query arguments.
	 */
	private function count_posts( array $filters, array $more = array() ): int {
		$types = $this->resolve_types( $filters );
		$cats  = $this->resolve_categories( $filters );

		// A real query, so password-protected posts are left out of the count.
		$query = new \WP_Query(
			array(
				'post_type'      => $types,
				'post_status'    => 'publish',
				'has_password'   => false,
				'category__in'   => $cats,
				'fields'         => 'ids',
				'posts_per_page' => 1,
				'no_found_rows'  => false,
			) + $more
		);

		return (int) $query->found_posts;
	}

	/**
	 * Process one batch of posts.
	 *
	 * @param int                                                              $offset Starting offset in the post list.
	 * @param array{post_types?:array<int,string>, categories?:array<int,int>} $filters
	 * @return array{
	 *   done: bool,
	 *   processed: int,
	 *   total: int,
	 *   offset: int,
	 *   items: array<int, array{post_id:int, title:string, status:string, message:string}>,
	 *   percent: int,
	 *   paused?: bool,
	 *   code?: string,
	 *   message?: string,
	 *   error?: string
	 * }
	 */
	public function process_batch( int $offset = 0, array $filters = array() ): array {
		$total     = $this->get_total_posts( $filters );
		$types     = $this->resolve_types( $filters );
		$cats      = $this->resolve_categories( $filters );
		$items     = array();
		$processed = 0;

		// Without its table a summary cannot be stored, so none is requested from the provider.
		if ( ! $this->kb->is_ready() ) {
			return array(
				'done'      => true,
				'processed' => 0,
				'total'     => $total,
				'offset'    => $offset,
				'items'     => array(),
				'percent'   => 0,
				'code'      => 'storage_unavailable',
				'error'     => $this->storage_message(),
			);
		}

		// Build a unified query across the selected types (and categories, if any).
		$query_args = array(
			'post_type'      => $types,
			'post_status'    => 'publish',
			'has_password'   => false,
			'posts_per_page' => self::BATCH_SIZE,
			'offset'         => $offset,
			'orderby'        => 'ID',
			'order'          => 'ASC',
			'no_found_rows'  => true,
		);
		if ( ! empty( $cats ) ) {
			$query_args['category__in'] = $cats;
		}

		$posts = get_posts( $query_args );

		if ( empty( $posts ) ) {
			$this->remove_orphans();
			return array(
				'done'      => true,
				'processed' => 0,
				'total'     => $total,
				'offset'    => $offset,
				'items'     => array(),
				'percent'   => 100,
			);
		}

		$provider_manager = new ProviderManager();
		if ( ! $provider_manager->is_configured() ) {
			return array(
				'done'      => true,
				'processed' => 0,
				'total'     => $total,
				'offset'    => $offset,
				'items'     => array(),
				'percent'   => 0,
				'code'      => 'not_configured',
				'error'     => $provider_manager->missing_message(),
			);
		}
		if ( ( new UsageTracker() )->is_exhausted() ) {
			return $this->paused_result( $offset, $processed, $total, $items );
		}

		$provider      = $provider_manager->make();
		$summarizer    = new ContentSummarizer( $provider );
		$embeddings_on = $provider_manager->embeddings_enabled();
		$embed_model   = $provider_manager->embedding_model();

		$public = PublicPosts::filter( array_column( $posts, 'ID' ) );

		foreach ( $posts as $post ) {
			$post_id = (int) $post->ID;
			$title   = html_entity_decode( get_the_title( $post ), ENT_QUOTES, 'UTF-8' );

			$reason = '';
			$hidden = PageProbe::is_hidden( $post_id );
			$text   = in_array( $post_id, $public, true ) ? PageProbe::visible_text( $post, $reason ) : false;
			if ( false === $text ) {
				$this->hide_post( $post_id );
				$items[] = array(
					'post_id' => $post_id,
					'title'   => $title,
					'status'  => 'skipped',
					'message' => $this->not_public_message( $reason ),
				);
				++$processed;
				continue;
			}
			if ( null === $text ) {
				$items[] = array(
					'post_id' => $post_id,
					'title'   => $title,
					'status'  => 'error',
					'message' => $this->not_opened_message( $reason ),
				);
				++$processed;
				continue;
			}
			PageProbe::forget_hidden( $post_id );
			if ( $hidden ) {
				ContentHooks::look_again_later( $post_id ); // This pass may be limited to some posts, or be stopped.
			}

			try {
				// Check if content changed since last index.
				$content_hash = $this->compute_hash( $post, $text );
				$existing     = $this->kb->get_by_post_id( $post_id );

				if ( $existing && $existing['content_hash'] === $content_hash ) {
					// Content is unchanged — but backfill a missing/stale embedding
					// so enabling semantic search doesn't require a full re-index.
					$needs_embed = $embeddings_on
						&& ( empty( $existing['embedding'] ) || ( $existing['embedding_model'] ?? '' ) !== $embed_model );

					if ( $needs_embed && $this->embed_entry( $provider, $embed_model, $post_id, (string) $existing['title'], (string) $existing['summary'], (string) $existing['keywords'] ) ) {
						$items[] = array(
							'post_id' => $post_id,
							'title'   => $title,
							'status'  => 'indexed',
							'message' => __( 'Added semantic embedding.', 'whitestudio-ai-site-assistant' ),
						);
					} else {
						$items[] = array(
							'post_id' => $post_id,
							'title'   => $title,
							'status'  => 'skipped',
							'message' => __( 'Unchanged — skipped.', 'whitestudio-ai-site-assistant' ),
						);
					}
					++$processed;
					continue;
				}

				// Summarise via AI.
				$summary = $summarizer->summarize( $post, $text );

				// Store in KB.
				$this->store( $post, $summary, $content_hash );

				// Generate the semantic embedding (best-effort; never blocks indexing).
				if ( $embeddings_on ) {
					$this->embed_entry( $provider, $embed_model, $post_id, $summary['title'], $summary['summary'], $summary['keywords'] );
				}

				$items[] = array(
					'post_id' => $post_id,
					'title'   => $title,
					'status'  => 'indexed',
					'message' => sprintf(
						/* translators: %s: post title. */
						__( 'Indexed "%s" successfully.', 'whitestudio-ai-site-assistant' ),
						$title
					),
				);

				$this->logger->info( 'kb_index', sprintf( 'Indexed post %d: %s', $post_id, $title ) );

			} catch ( ProviderException $e ) {
				if ( 'usage_cap_reached' === $e->error_code() ) {
					// Keep the cursor on this post. A later resume must not silently
					// skip a document that could not be sent to the provider.
					return $this->paused_result( $offset, $processed, $total, $items );
				}

				$items[] = array(
					'post_id' => $post_id,
					'title'   => $title,
					'status'  => 'error',
					'message' => sprintf(
						/* translators: 1: post title, 2: error message. */
						__( 'Failed to index "%1$s": %2$s', 'whitestudio-ai-site-assistant' ),
						$title,
						$e->getMessage()
					),
				);

				$this->logger->error( 'kb_index', sprintf( 'Failed post %d: %s', $post_id, $e->getMessage() ) );

			} catch ( \Throwable $e ) {
				$items[] = array(
					'post_id' => $post_id,
					'title'   => $title,
					'status'  => 'error',
					'message' => __( 'Unexpected error during indexing.', 'whitestudio-ai-site-assistant' ),
				);

				$this->logger->error( 'kb_index', sprintf( 'Unexpected error post %d: %s', $post_id, $e->getMessage() ) );
			}

			++$processed;
		}

		$done = count( $posts ) < self::BATCH_SIZE; // Not by the total: a plugin that hides posts from the current user makes it too small.
		if ( $done ) {
			$this->remove_orphans();
		}
		$new_offset = $offset + $processed;
		$total      = max( $total, $new_offset );
		$percent    = $total > 0 ? min( 100, (int) round( ( $new_offset / $total ) * 100 ) ) : 100;

		return array(
			'done'      => $done,
			'processed' => $processed,
			'total'     => $total,
			'offset'    => $new_offset,
			'items'     => $items,
			'percent'   => $percent,
		);
	}

	/** @param string $reason From PageProbe. */
	private function not_public_message( string $reason = '' ): string {
		if ( PageProbe::OTHER_SITE === $reason ) {
			return __( 'Skipped: this page only links to another site, so visitors cannot read its text here.', 'whitestudio-ai-site-assistant' );
		}

		return __( 'Skipped: visitors who are not signed in cannot read this content.', 'whitestudio-ai-site-assistant' );
	}

	/** @param string $reason From PageProbe. */
	private function not_opened_message( string $reason ): string {
		if ( PageProbe::NO_WORDS === $reason ) {
			return __( 'Your site sent this page without any text, so nothing was sent to the AI and an existing entry was kept. Open the page in a private browser window to see what is wrong.', 'whitestudio-ai-site-assistant' );
		}
		if ( PageProbe::SITE_COVERED === $reason ) {
			return __( 'Visitors get the same page everywhere on your site, such as a “Coming soon” page, so nothing was sent to the AI and an existing entry was kept. Index again when your site is open.', 'whitestudio-ai-site-assistant' );
		}

		return __( 'Your site could not open this page the way a visitor does, so its text was not sent to the AI. Please try again later.', 'whitestudio-ai-site-assistant' );
	}

	private function storage_message(): string {
		return __( 'The Knowledge Base table is missing from the database, so nothing can be indexed. The Plugins screen explains how to fix it.', 'whitestudio-ai-site-assistant' );
	}

	/**
	 * Return an actionable, resumable cap stop without advancing the cursor for
	 * the post that could not run. Earlier items in this batch remain reflected
	 * in the offset, so the browser can preserve real progress before pausing.
	 *
	 * @param array<int, array{post_id:int, title:string, status:string, message:string}> $items
	 * @return array{done:false, processed:int, total:int, offset:int, items:array<int, array{post_id:int, title:string, status:string, message:string}>, percent:int, paused:true, code:string, message:string}
	 */
	private function paused_result( int $offset, int $processed, int $total, array $items ): array {
		$new_offset = $offset + $processed;
		$percent    = $total > 0 ? min( 100, (int) round( ( $new_offset / $total ) * 100 ) ) : 0;

		return array(
			'done'      => false,
			'processed' => $processed,
			'total'     => $total,
			'offset'    => $new_offset,
			'items'     => $items,
			'percent'   => $percent,
			'paused'    => true,
			'code'      => 'usage_cap_reached',
			'message'   => __( 'Your monthly token budget (set in Usage & Cost) is used up. Raise or reset it there, then resume this indexing pass.', 'whitestudio-ai-site-assistant' ),
		);
	}

	/**
	 * Index a single post (used by auto-refresh hooks).
	 *
	 * @return array{status:string, message:string, code?:string}
	 */
	public function index_single( int $post_id ): array {
		$post = get_post( $post_id );
		if ( ! $post || 'publish' !== $post->post_status ) {
			$this->remove_post( $post_id );
			return array(
				'status'  => 'skipped',
				'message' => __( 'Post not found or not published.', 'whitestudio-ai-site-assistant' ),
			);
		}

		// Password-protected content is private to readers who know the
		// password, so it never enters the knowledge base the public chat reads.
		if ( '' !== (string) $post->post_password ) {
			$this->remove_post( $post_id );
			return array(
				'status'  => 'skipped',
				'message' => __( 'Password-protected posts are not indexed.', 'whitestudio-ai-site-assistant' ),
			);
		}

		if ( ! in_array( $post->post_type, $this->get_indexable_types(), true ) ) {
			return array(
				'status'  => 'skipped',
				'message' => __( 'Post type is not indexable.', 'whitestudio-ai-site-assistant' ),
			);
		}

		if ( ! PublicPosts::is_public( $post ) ) {
			$this->hide_post( $post_id );
			return array(
				'status'  => 'skipped',
				'message' => $this->not_public_message(),
			);
		}

		if ( ! $this->kb->is_ready() ) {
			return array(
				'status'  => 'error',
				'code'    => 'storage_unavailable',
				'message' => $this->storage_message(),
			);
		}

		$provider_manager = new ProviderManager();
		if ( ! $provider_manager->is_configured() ) {
			return array(
				'status'  => 'error',
				'code'    => 'not_configured',
				'message' => $provider_manager->missing_message(),
			);
		}
		if ( ( new UsageTracker() )->is_exhausted() ) {
			return array(
				'status'  => 'paused',
				'code'    => 'usage_cap_reached',
				'message' => __( 'Your monthly token budget (set in Usage & Cost) is used up. Raise or reset it before indexing this content.', 'whitestudio-ai-site-assistant' ),
			);
		}

		$reason = '';
		$text   = PageProbe::visible_text( $post, $reason );
		if ( false === $text ) {
			$this->hide_post( $post_id );
			return array(
				'status'  => 'skipped',
				'message' => $this->not_public_message( $reason ),
			);
		}
		if ( null === $text ) {
			return array(
				'status'  => 'error',
				'code'    => $reason,
				'message' => $this->not_opened_message( $reason ),
			);
		}
		PageProbe::forget_hidden( $post_id );

		try {
			$content_hash = $this->compute_hash( $post, $text );
			$existing     = $this->kb->get_by_post_id( $post_id );

			if ( $existing && $existing['content_hash'] === $content_hash ) {
				return array(
					'status'  => 'skipped',
					'code'    => 'unchanged',
					'message' => __( 'Content unchanged.', 'whitestudio-ai-site-assistant' ),
				);
			}

			$provider   = $provider_manager->make();
			$summarizer = new ContentSummarizer( $provider );
			$summary    = $summarizer->summarize( $post, $text );

			$this->store( $post, $summary, $content_hash );

			// Refresh the semantic embedding too (best-effort).
			if ( $provider_manager->embeddings_enabled() ) {
				$this->embed_entry( $provider, $provider_manager->embedding_model(), $post_id, $summary['title'], $summary['summary'], $summary['keywords'] );
			}

			$this->logger->info( 'kb_auto_refresh', sprintf( 'Auto-indexed post %d', $post_id ) );

			return array(
				'status'  => 'indexed',
				'message' => __( 'Content indexed successfully.', 'whitestudio-ai-site-assistant' ),
			);

		} catch ( ProviderException $e ) {
			if ( 'usage_cap_reached' === $e->error_code() ) {
				return array(
					'status'  => 'paused',
					'code'    => 'usage_cap_reached',
					'message' => $e->user_message(),
				);
			}

			$this->logger->error( 'kb_auto_refresh', sprintf( 'Auto-index failed post %d: %s', $post_id, $e->getMessage() ) );

			return array(
				'status'  => 'error',
				'message' => $e->getMessage(),
			);
		} catch ( \Throwable $e ) {
			$this->logger->error( 'kb_auto_refresh', sprintf( 'Auto-index failed post %d: %s', $post_id, $e->getMessage() ) );

			return array(
				'status'  => 'error',
				'message' => $e->getMessage(),
			);
		}
	}

	/**
	 * Remove a post from the KB (used when post is deleted/trashed).
	 */
	public function remove_post( int $post_id ): void {
		// WordPress reports every deleted revision, draft and menu item here. The
		// activity log keeps a limited number of rows, so only a real removal is logged.
		if ( $this->kb->delete_by_post_id( $post_id ) ) {
			$this->logger->info( 'kb_remove', sprintf( 'Removed post %d from KB', $post_id ) );
		}
	}

	/** Remove a post that visitors cannot read from the KB, and do not wait for its entry any more. */
	private function hide_post( int $post_id ): void {
		PageProbe::remember_hidden( $post_id );
		$this->remove_post( $post_id );
	}

	/** At the end of a pass: remove the entries of posts that were deleted, unpublished or locked while the plugin was off. */
	private function remove_orphans(): void {
		$removed = $this->kb->delete_orphans();
		if ( $removed > 0 ) {
			$this->logger->info( 'kb_remove', sprintf( 'Removed %d entries without a public post from KB', $removed ) );
		}
	}

	/**
	 * Store a summary, or fail: a pass must not report content as indexed when
	 * the database refused it.
	 *
	 * @param array{title:string, summary:string, keywords:string, category:string, content_type:string, token_count:int} $summary
	 * @throws \RuntimeException When the row could not be written.
	 */
	private function store( \WP_Post $post, array $summary, string $content_hash ): void {
		$stored = $this->kb->upsert(
			array(
				'post_id'      => (int) $post->ID,
				'post_type'    => $post->post_type,
				'title'        => $summary['title'],
				'summary'      => $summary['summary'],
				'keywords'     => $summary['keywords'],
				'category'     => $summary['category'],
				'content_type' => $summary['content_type'],
				'content_hash' => $content_hash,
				'token_count'  => $summary['token_count'],
			)
		);
		if ( ! $stored ) {
			throw new \RuntimeException( 'The database did not store the summary.' );
		}
	}

	/**
	 * Generate and store a semantic embedding for one entry.
	 * Best-effort: failures are logged and never abort indexing.
	 */
	private function embed_entry( \WSAISA\Providers\ProviderInterface $provider, string $model, int $post_id, string $title, string $summary, string $keywords ): bool {
		$text = trim( $title . "\n" . $summary . "\n" . $keywords );
		if ( '' === $text ) {
			return false;
		}

		try {
			$result = $provider->generate_embedding( $text );
			return $this->kb->update_embedding( $post_id, $result['embedding'], $model );
		} catch ( ProviderException $e ) {
			if ( 'usage_cap_reached' === $e->error_code() ) {
				throw $e;
			}

			$this->logger->error( 'kb_embed', sprintf( 'Embedding failed for post %d: %s', $post_id, $e->getMessage() ) );
			return false;
		} catch ( \Throwable $e ) {
			$this->logger->error( 'kb_embed', sprintf( 'Embedding failed for post %d: %s', $post_id, $e->getMessage() ) );
			return false;
		}
	}

	/**
	 * Compute a SHA-256 hash of the post content for change detection.
	 *
	 * @param string $text What visitors can read of it.
	 */
	private function compute_hash( \WP_Post $post, string $text ): string {
		$material = $post->post_title . '|' . $post->post_content . '|' . $post->post_modified;
		if ( PostText::uses_patterns( $post ) || PostText::extract( $post ) !== $text ) {
			// Editing a synced pattern, or hiding a part from visitors, changes the page without saving the page.
			$material .= '|' . $text;
		}

		return hash( 'sha256', $material );
	}

	/**
	 * Get indexable post types (public types minus attachments).
	 *
	 * @return array<int, string>
	 */
	public function get_indexable_types(): array {
		$types = self::INDEXABLE_TYPES;

		// Also include any public CPTs the user has enabled in settings.
		$extra = \WSAISA\Core\Settings::get( 'kb_post_types', array() );
		if ( is_array( $extra ) ) {
			$types = array_merge( $types, array_filter( $extra, 'is_string' ) );
		}

		return array_values( array_unique( $types ) );
	}

	/**
	 * Indexable post types with a friendly label and the number of published items an index pass reads,
	 * so without password-protected ones. Used to build the pre-index picker and the Site Knowledge counts.
	 *
	 * @return array<int, array{slug:string, label:string, count:int, hidden:int}> hidden: how many of them visitors cannot read.
	 */
	public function get_indexable_types_with_counts(): array {
		$out = array();
		foreach ( $this->get_indexable_types() as $slug ) {
			$obj   = get_post_type_object( $slug );
			$out[] = array(
				'slug'   => $slug,
				'label'  => $obj && isset( $obj->labels->name ) ? $obj->labels->name : $slug,
				'count'  => $obj ? $this->get_total_posts( array( 'post_types' => array( $slug ) ) ) : 0,
				'hidden' => $obj ? $this->get_hidden_posts( array( 'post_types' => array( $slug ) ) ) : 0,
			);
		}

		return $out;
	}

	/**
	 * Resolve requested post types against what is actually indexable.
	 * Falls back to all indexable types when nothing valid is requested.
	 *
	 * @param array{post_types?:array<int,string>} $filters
	 * @return array<int, string>
	 */
	private function resolve_types( array $filters ): array {
		$indexable = $this->get_indexable_types();
		$requested = $filters['post_types'] ?? array();

		if ( ! is_array( $requested ) || empty( $requested ) ) {
			return $indexable;
		}

		$requested = array_map( 'sanitize_key', $requested );
		$valid     = array_values( array_intersect( $indexable, $requested ) );

		return empty( $valid ) ? $indexable : $valid;
	}

	/**
	 * Resolve requested category IDs (empty array = no category restriction).
	 *
	 * @param array{categories?:array<int,int>} $filters
	 * @return array<int, int>
	 */
	private function resolve_categories( array $filters ): array {
		$cats = $filters['categories'] ?? array();
		if ( ! is_array( $cats ) ) {
			return array();
		}

		$cats = array_values( array_filter( array_map( 'absint', $cats ) ) );

		return $cats;
	}
}
