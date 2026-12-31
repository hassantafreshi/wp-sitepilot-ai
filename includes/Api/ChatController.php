<?php
declare(strict_types=1);

namespace WSAISA\Api;

defined( 'ABSPATH' ) || exit;

use WSAISA\Chat\ChatEngine;
use WSAISA\Chat\ConversationManager;
use WSAISA\Security\PlainText;

/**
 * REST controller for chat conversations.
 */
final class ChatController {

	/** Conversations in one answer of /chat/list. */
	private const LIST_SIZE = 50;

	/**
	 * POST /chat/ask — Ask a question (with existing conversation context).
	 */
	public function ask( \WP_REST_Request $request ): \WP_REST_Response {
		$question = PlainText::clean( $request->get_param( 'question' ) );
		if ( '' === $question || mb_strlen( $question ) > 2000 ) {
			return $this->respond( array( 'message' => __( 'Please enter a question of up to 2,000 characters.', 'whitestudio-ai-site-assistant' ) ), false, 400 );
		}

		$conv_id = absint( $request->get_param( 'conversation_id' ) );
		$manager = new ConversationManager();

		if ( $conv_id > 0 && ! $manager->get( $conv_id ) ) {
			return $this->respond( array( 'message' => __( 'Conversation not found.', 'whitestudio-ai-site-assistant' ) ), false, 404 );
		}

		// Get conversation context.
		$context = $conv_id > 0 ? $manager->get_recent_context( $conv_id ) : '';

		// Run RAG engine.
		$engine = new ChatEngine();
		$result = $engine->ask( $question, $context );
		if ( 'usage_cap_reached' === (string) ( $result['status'] ?? '' ) ) {
			$result['conversation_id'] = $conv_id;

			return new \WP_REST_Response(
				array_merge(
					array(
						'ok'      => false,
						'code'    => 'usage_cap_reached',
						'message' => (string) ( $result['answer'] ?? '' ),
					),
					$result
				),
				429
			);
		}

		// A new conversation is created only now, so a refused question leaves no empty one behind.
		if ( $conv_id <= 0 ) {
			$conv_id = $manager->create();
		}

		// Save messages.
		$manager->add_message(
			$conv_id,
			array(
				'role'    => 'user',
				'content' => $question,
			)
		);
		$manager->add_message(
			$conv_id,
			array(
				'role'    => 'assistant',
				'content' => $result['answer'],
				'sources' => $result['sources'],
				'usage'   => $result['usage'],
				// Kept so a reopened conversation can still mark answers the content did not cover.
				'status'  => (string) ( $result['status'] ?? 'answered' ),
			)
		);

		$result['conversation_id'] = $conv_id;

		return $this->respond( $result, true );
	}

	/**
	 * POST /chat/create — Create a new empty conversation.
	 */
	public function create( \WP_REST_Request $request ): \WP_REST_Response {
		$title   = mb_substr( sanitize_text_field( (string) $request->get_param( 'title' ) ), 0, 120 );
		$manager = new ConversationManager();
		$conv_id = $manager->create( $title );

		return $this->respond( array( 'conversation_id' => $conv_id ), true );
	}

	/**
	 * GET /chat/list — List conversations, newest first, after the first `offset` ones.
	 */
	public function list( \WP_REST_Request $request ): \WP_REST_Response {
		$manager = new ConversationManager();
		$convs   = $manager->list( self::LIST_SIZE + 1, absint( $request->get_param( 'offset' ) ) );

		return $this->respond(
			array(
				'conversations' => array_slice( $convs, 0, self::LIST_SIZE ),
				'has_more'      => count( $convs ) > self::LIST_SIZE,
			),
			true
		);
	}

	/**
	 * GET /chat/get — Get a single conversation.
	 */
	public function get( \WP_REST_Request $request ): \WP_REST_Response {
		$conv_id = absint( $request->get_param( 'id' ) );
		$manager = new ConversationManager();
		$conv    = $manager->get( $conv_id );

		if ( ! $conv ) {
			return $this->respond( array( 'message' => __( 'Conversation not found.', 'whitestudio-ai-site-assistant' ) ), false, 404 );
		}

		// Decode messages for the client.
		$conv['messages'] = json_decode( $conv['messages'], true ) ?? array();

		return $this->respond( array( 'conversation' => $conv ), true );
	}

	/**
	 * POST /chat/delete — Delete a conversation.
	 */
	public function delete( \WP_REST_Request $request ): \WP_REST_Response {
		$conv_id = absint( $request->get_param( 'id' ) );
		$manager = new ConversationManager();
		$manager->delete( $conv_id );

		return $this->respond( array( 'message' => __( 'Conversation deleted.', 'whitestudio-ai-site-assistant' ) ), true );
	}

	/**
	 * Uniform response envelope.
	 *
	 * @param array<string,mixed> $data
	 */
	private function respond( array $data, bool $ok, int $status = 200 ): \WP_REST_Response {
		return new \WP_REST_Response( array_merge( array( 'ok' => $ok ), $data ), $status );
	}
}
