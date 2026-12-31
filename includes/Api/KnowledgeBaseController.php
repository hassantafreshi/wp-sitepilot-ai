<?php
declare(strict_types=1);

namespace WSAISA\Api;

defined( 'ABSPATH' ) || exit;

use WSAISA\Admin\ContentStudioNavigation;
use WSAISA\Content\ContentIndexer;
use WSAISA\Content\KnowledgeBase;
use WSAISA\Content\KbGaps;
use WSAISA\Content\SavedAnswers;
use WSAISA\Providers\ProviderException;
use WSAISA\Providers\ProviderManager;
use WSAISA\Usage\UsageTracker;

/**
 * REST controller for Knowledge Base and Usage endpoints.
 */
final class KnowledgeBaseController {

	/**
	 * POST /kb/index/batch — Process one batch of content indexing.
	 */
	public function index_batch( \WP_REST_Request $request ): \WP_REST_Response {
		$offset  = absint( $request->get_param( 'offset' ) );
		$indexer = new ContentIndexer();

		$post_types = $request->get_param( 'post_types' );
		$categories = $request->get_param( 'categories' );
		$filters    = array(
			'post_types' => is_array( $post_types ) ? array_map( 'sanitize_key', $post_types ) : array(),
			'categories' => is_array( $categories ) ? array_map( 'absint', $categories ) : array(),
		);

		$result = $indexer->process_batch( $offset, $filters );

		if ( 'usage_cap_reached' === (string) ( $result['code'] ?? '' ) ) {
			return $this->respond( $result, false, 429, 'usage_cap_reached' );
		}

		if ( isset( $result['error'] ) ) {
			return $this->respond( array( 'message' => $result['error'] ), false, 400, (string) ( $result['code'] ?? 'not_configured' ) );
		}

		return $this->respond( $result, true );
	}

	/**
	 * POST /kb/truncate — Clear all KB entries (before full re-index).
	 */
	public function truncate( \WP_REST_Request $request ): \WP_REST_Response {
		if ( ( new UsageTracker() )->is_exhausted() ) {
			return $this->respond(
				array(
					'message' => __( 'Your monthly token budget (set in Usage & Cost) is used up. Raise or reset it before starting a full re-index so existing knowledge is not cleared without a replacement pass.', 'whitestudio-ai-site-assistant' ),
				),
				false,
				429,
				'usage_cap_reached'
			);
		}

		// The next step builds the index again through the AI provider, so the existing one is kept unless that works.
		$provider_manager = new ProviderManager();
		if ( ! $provider_manager->is_configured() ) {
			return $this->respond( array( 'message' => __( 'AI provider is not configured. Please add your API key in Settings.', 'whitestudio-ai-site-assistant' ) ), false, 400, 'not_configured' );
		}
		try {
			$health = $provider_manager->make()->health_check();
		} catch ( \Throwable $e ) {
			$health = array( 'ok' => false );
		}
		if ( empty( $health['ok'] ) ) {
			return $this->respond(
				array(
					'message' => trim( __( 'The AI provider did not pass its connection check, so the existing index was kept.', 'whitestudio-ai-site-assistant' ) . ' ' . (string) ( $health['message'] ?? '' ) ),
				),
				false,
				502,
				sanitize_key( (string) ( $health['code'] ?? 'ai_error' ) )
			);
		}

		$kb = new KnowledgeBase();
		$kb->truncate();

		return $this->respond( array( 'message' => __( 'Knowledge base cleared.', 'whitestudio-ai-site-assistant' ) ), true );
	}

	/**
	 * GET /kb/list — List KB entries with pagination and search.
	 */
	public function list_entries( \WP_REST_Request $request ): \WP_REST_Response {
		$kb           = new KnowledgeBase();
		$page         = max( 1, absint( $request->get_param( 'page' ) ) );
		$per_page     = 20;
		$search       = sanitize_text_field( (string) $request->get_param( 'search' ) );
		$post_type    = sanitize_text_field( (string) $request->get_param( 'post_type' ) );
		$content_type = sanitize_text_field( (string) $request->get_param( 'content_type' ) );

		$result = $kb->get_all( $page, $per_page, $search, $post_type, $content_type );
		$pages  = max( 1, (int) ceil( $result['total'] / $per_page ) );
		if ( $page > $pages ) {
			// The last row of the last page was removed: show the page that is the last one now.
			$page   = $pages;
			$result = $kb->get_all( $page, $per_page, $search, $post_type, $content_type );
		}
		$outdated = $kb->outdated_post_ids( array_map( 'intval', array_column( $result['items'], 'post_id' ) ) );
		foreach ( $result['items'] as &$item ) {
			if ( in_array( (int) $item['post_id'], $outdated, true ) ) {
				$item['status'] = 'pending';
			}
			$item['indexed_label'] = KnowledgeBase::time_label( (string) ( $item['indexed_at'] ?? '' ) );
		}
		unset( $item );

		return $this->respond(
			array(
				'items' => $result['items'],
				'total' => $result['total'],
				'page'  => $page,
				'pages' => $pages,
			),
			true
		);
	}

	/**
	 * GET /kb/stats — Get KB statistics.
	 */
	public function stats( \WP_REST_Request $request ): \WP_REST_Response {
		$kb    = new KnowledgeBase();
		$stats = $kb->get_stats();

		return $this->respond( array( 'stats' => $stats ), true );
	}

	/**
	 * POST /kb/delete — Remove a single KB entry.
	 */
	public function delete_entry( \WP_REST_Request $request ): \WP_REST_Response {
		$post_id = absint( $request->get_param( 'post_id' ) );
		if ( $post_id <= 0 ) {
			return $this->respond( array( 'message' => __( 'Invalid post ID.', 'whitestudio-ai-site-assistant' ) ), false, 400, 'invalid_id' );
		}

		$kb     = new KnowledgeBase();
		$result = $kb->delete_by_post_id( $post_id );

		return $this->respond(
			array( 'message' => $result ? __( 'Entry removed.', 'whitestudio-ai-site-assistant' ) : __( 'Entry not found.', 'whitestudio-ai-site-assistant' ) ),
			$result
		);
	}

	/**
	 * POST /kb/chat — Ask a question against the knowledge base (RAG).
	 */
	public function chat( \WP_REST_Request $request ): \WP_REST_Response {
		$question = sanitize_text_field( (string) $request->get_param( 'question' ) );
		if ( '' === trim( $question ) ) {
			return $this->respond( array( 'message' => __( 'Please enter a question.', 'whitestudio-ai-site-assistant' ) ), false, 400, 'empty_question' );
		}

		$provider_manager = new ProviderManager();
		if ( ! $provider_manager->is_configured() ) {
			return $this->respond( array( 'message' => __( 'AI provider is not configured.', 'whitestudio-ai-site-assistant' ) ), false, 400, 'not_configured' );
		}

		$kb      = new KnowledgeBase();
		$context = $kb->get_context_for_ai( 50, 12000, $question );

		if ( '' === $context ) {
			return $this->respond(
				array(
					'message' => __( 'The knowledge base is empty. Please index your content first.', 'whitestudio-ai-site-assistant' ),
				),
				false,
				400,
				'empty_kb'
			);
		}

		$system_prompt = "You are WhiteStudio AI Site Assistant, a helpful assistant for a WordPress website.\n"
			. "Answer the user's question based ONLY on the website content provided below.\n"
			. "If the answer is not in the content, say so honestly.\n"
			. "Respond in the same language as the user's question.\n"
			. "Be concise, helpful, and accurate.\n\n"
			. "Website content:\n" . $context;

		try {
			$provider = $provider_manager->make();
			$result   = $provider->generate_text( $system_prompt, $question );

			return $this->respond(
				array(
					'answer' => $result['content'],
					'usage'  => $result['usage'],
				),
				true
			);

		} catch ( ProviderException $e ) {
			return $this->respond( array( 'message' => $e->user_message() ), false, $e->status_code(), $e->error_code() );
		} catch ( \Throwable $e ) {
			return $this->respond( array( 'message' => __( 'The AI provider could not answer this question. Please try again.', 'whitestudio-ai-site-assistant' ) ), false, 502, 'ai_error' );
		}
	}

	/**
	 * GET /kb/gaps — List questions the KB could not answer (content gaps).
	 */
	public function gaps( \WP_REST_Request $request ): \WP_REST_Response {
		$gaps   = new KbGaps();
		$window = in_array( (string) $request->get_param( 'window' ), KbGaps::WINDOWS, true ) ? (string) $request->get_param( 'window' ) : 'all';
		$items  = $gaps->open_list( 50, $window );
		foreach ( $items as &$item ) {
			// "Write it" only opens Content Studio with an editable brief; nothing is generated until the administrator asks.
			$item['write_url'] = ContentStudioNavigation::write_url(
				sprintf(
					/* translators: %s: a question a site visitor asked that the site could not answer. */
					__( 'Write a help article that answers this question from a site visitor: %s', 'whitestudio-ai-site-assistant' ),
					(string) $item['question']
				),
				(string) $item['hash']
			);
		}
		unset( $item );

		return $this->respond(
			array(
				'items'  => $items,
				'total'  => $gaps->open_count( $window ),
				'window' => $window,
			),
			true
		);
	}

	/**
	 * GET /kb/answers — Answers the site owner saved for visitor questions.
	 */
	public function answers(): \WP_REST_Response {
		return $this->respond(
			array(
				'items' => ( new SavedAnswers() )->list(),
				'limit' => SavedAnswers::max_keep(),
			),
			true
		);
	}

	/**
	 * POST /kb/answers — Save an answer. With `gap`, the question comes from that unanswered question, which is
	 * dismissed once the answer is saved; with `id`, an existing answer is edited. A question that already has an
	 * answer is refused with 409 and that answer, until the request says `replace`.
	 */
	public function answers_save( \WP_REST_Request $request ): \WP_REST_Response {
		$gap_hash = sanitize_key( (string) $request->get_param( 'gap' ) );
		$question = (string) $request->get_param( 'question' );
		$gaps     = new KbGaps();
		if ( '' !== $gap_hash ) {
			$gap = $gaps->get( $gap_hash );
			if ( null === $gap ) {
				return $this->respond( array( 'message' => __( 'This question is no longer in the list. Reload the page and try again.', 'whitestudio-ai-site-assistant' ) ), false, 404, 'gap_not_found' );
			}
			$question = $gap['question'];
		}

		$result = ( new SavedAnswers() )->save( $question, (string) $request->get_param( 'answer' ), sanitize_key( (string) $request->get_param( 'id' ) ), rest_sanitize_boolean( $request->get_param( 'replace' ) ) );
		if ( 'answer_exists' === $result['code'] ) {
			return $this->respond(
				array(
					'message' => __( 'This question already has a saved answer.', 'whitestudio-ai-site-assistant' ),
					'item'    => $result['item'],
				),
				false,
				409,
				'answer_exists'
			);
		}
		if ( ! $result['ok'] ) {
			$messages = array(
				'invalid_question'   => __( 'Enter the question visitors ask.', 'whitestudio-ai-site-assistant' ),
				/* translators: %s: maximum number of characters in a saved answer. */
				'invalid_answer'     => sprintf( __( 'Write an answer of up to %s characters.', 'whitestudio-ai-site-assistant' ), number_format_i18n( SavedAnswers::ANSWER_MAX ) ),
				'duplicate_question' => __( 'Another saved answer already covers this question.', 'whitestudio-ai-site-assistant' ),
				/* translators: %s: number of saved answers the site option holds. */
				'saved_answers_full' => sprintf( __( 'Saved answers are stored in one site option, which holds %s answers. Delete one you no longer need before adding another.', 'whitestudio-ai-site-assistant' ), number_format_i18n( SavedAnswers::max_keep() ) ),
			);
			return $this->respond( array( 'message' => $messages[ $result['code'] ] ?? __( 'Could not save the answer.', 'whitestudio-ai-site-assistant' ) ), false, 400, $result['code'] );
		}
		if ( '' !== $gap_hash ) {
			$gaps->dismiss( $gap_hash );
		}

		return $this->respond(
			array(
				'item'          => $result['item'],
				'gap_dismissed' => '' !== $gap_hash,
			),
			true,
			200,
			$result['code']
		);
	}

	/**
	 * POST /kb/answers/delete — Delete one saved answer.
	 */
	public function answers_delete( \WP_REST_Request $request ): \WP_REST_Response {
		if ( ! ( new SavedAnswers() )->delete( sanitize_key( (string) $request->get_param( 'id' ) ) ) ) {
			return $this->respond( array( 'message' => __( 'This saved answer no longer exists.', 'whitestudio-ai-site-assistant' ) ), false, 404, 'not_found' );
		}
		return $this->respond( array( 'message' => __( 'Saved answer deleted.', 'whitestudio-ai-site-assistant' ) ), true );
	}

	/**
	 * POST /kb/gaps/dismiss — Dismiss one gap, or clear all when hash is empty.
	 */
	public function gaps_dismiss( \WP_REST_Request $request ): \WP_REST_Response {
		$hash = sanitize_text_field( (string) $request->get_param( 'hash' ) );
		$gaps = new KbGaps();

		if ( '' === $hash ) {
			$gaps->clear();
		} else {
			$gaps->dismiss( $hash );
		}

		return $this->respond( array( 'message' => __( 'Updated.', 'whitestudio-ai-site-assistant' ) ), true );
	}

	/**
	 * GET /usage/report — Get usage statistics and the monthly token budget status.
	 */
	public function usage_report( \WP_REST_Request $request ): \WP_REST_Response {
		$tracker = new UsageTracker();
		$report  = $tracker->get_report();

		return $this->respond( array( 'report' => $report ), true );
	}

	/**
	 * POST /usage/budget — Set the monthly token budget.
	 */
	public function set_budget( \WP_REST_Request $request ): \WP_REST_Response {
		$budget = $this->requested_budget( $request );
		if ( null === $budget ) {
			return $this->respond(
				array( 'message' => __( 'Enter a whole-number monthly token budget between 0 and 1,000,000,000.', 'whitestudio-ai-site-assistant' ) ),
				false,
				400,
				'invalid_budget'
			);
		}

		$tracker = new UsageTracker();
		$tracker->set_budget( $budget );

		return $this->respond(
			array(
				'message' => __( 'Budget updated.', 'whitestudio-ai-site-assistant' ),
				'budget'  => $budget,
			),
			true
		);
	}

	/**
	 * Validate the mutable budget at the API boundary. A negative whole number
	 * preserves the established compatibility behaviour of disabling the cap;
	 * malformed, missing, fractional and compound values must never reset it.
	 */
	private function requested_budget( \WP_REST_Request $request ): ?int {
		if ( ! $request->has_param( 'budget' ) ) {
			return null;
		}

		$value = $request->get_param( 'budget' );
		if ( is_int( $value ) ) {
			$raw = (string) $value;
		} elseif ( is_string( $value ) && 1 === preg_match( '/^-?\d+$/D', $value ) ) {
			$raw = $value;
		} else {
			return null;
		}

		$negative = str_starts_with( $raw, '-' );
		$digits   = ltrim( $negative ? substr( $raw, 1 ) : $raw, '0' );
		$digits   = '' === $digits ? '0' : $digits;
		$maximum  = (string) UsageTracker::MAX_BUDGET;
		if ( strlen( $digits ) > strlen( $maximum ) || ( strlen( $digits ) === strlen( $maximum ) && $digits > $maximum ) ) {
			return null;
		}

		return $negative ? 0 : (int) $digits;
	}

	/**
	 * POST /usage/reset — Reset usage counters.
	 */
	public function reset_usage( \WP_REST_Request $request ): \WP_REST_Response {
		$tracker = new UsageTracker();
		$tracker->reset();

		return $this->respond( array( 'message' => __( 'Usage data reset.', 'whitestudio-ai-site-assistant' ) ), true );
	}

	/**
	 * Uniform response envelope.
	 *
	 * @param array<string, mixed> $data
	 */
	private function respond( array $data, bool $ok, int $status = 200, string $code = 'ok' ): \WP_REST_Response {
		$payload = array_merge(
			array(
				'ok'   => $ok,
				'code' => $code,
			),
			$data
		);

		return new \WP_REST_Response( $payload, $status );
	}
}
