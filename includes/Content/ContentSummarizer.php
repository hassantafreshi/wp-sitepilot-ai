<?php
declare(strict_types=1);

namespace WSAISA\Content;

defined( 'ABSPATH' ) || exit;

use WSAISA\Providers\ProviderInterface;
use WSAISA\Providers\ProviderException;
use WSAISA\Support\Text;

/**
 * Sends raw post content to the AI provider and receives a structured
 * JSON summary: title, summary, keywords, category.
 */
final class ContentSummarizer {

	private ProviderInterface $provider;

	/** Max characters of raw content sent to the AI (keeps token cost bounded). */
	private const MAX_CONTENT_CHARS = 8000;

	public function __construct( ProviderInterface $provider ) {
		$this->provider = $provider;
	}

	/**
	 * Summarise a single post into a structured KB entry.
	 *
	 * Controlled vocabulary for automatic content classification.
	 * Stored as the canonical slug; the UI maps these to friendly labels.
	 */
	public const CONTENT_TYPES = array( 'tutorial', 'product', 'service', 'article', 'page', 'faq', 'news', 'other' );

	/**
	 * @param \WP_Post $post
	 * @param string   $raw_content The text of the post that visitors can read.
	 * @return array{title:string, summary:string, keywords:string, category:string, content_type:string, token_count:int}
	 * @throws ProviderException
	 */
	public function summarize( \WP_Post $post, string $raw_content ): array {
		$title      = html_entity_decode( get_the_title( $post ), ENT_QUOTES, 'UTF-8' );
		$post_type  = get_post_type_object( $post->post_type );
		$type_label = $post_type ? $post_type->labels->singular_name : $post->post_type;

		// Truncate very long content to keep token cost predictable.
		if ( mb_strlen( $raw_content ) > self::MAX_CONTENT_CHARS ) {
			$raw_content = mb_substr( $raw_content, 0, self::MAX_CONTENT_CHARS ) . "\xE2\x80\xA6";
		}

		$system_prompt = $this->build_system_prompt();
		$user_prompt   = $this->build_user_prompt( $title, $type_label, $raw_content, $post );

		$result = $this->provider->generate_structured_output( $system_prompt, $user_prompt );

		$summary = sanitize_textarea_field( Text::from_ai( $result['summary'] ?? '' ) );
		if ( '' === $summary ) {
			throw new ProviderException( 'invalid_ai_output', __( 'The AI did not return a valid structured result. Please simplify your request and try again.', 'whitestudio-ai-site-assistant' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- never echoed; reaches only the logger and JSON responses.
		}
		$ai_title = Text::from_ai( $result['title'] ?? '', ' ' );

		$content_type = strtolower( Text::from_ai( $result['content_type'] ?? '', ' ' ) );
		if ( ! in_array( $content_type, self::CONTENT_TYPES, true ) ) {
			$content_type = 'other';
		}

		return array(
			// Cut to the column widths: the database refuses the whole row for one value that is too long.
			'title'        => mb_substr( sanitize_text_field( '' !== $ai_title ? $ai_title : $title ), 0, 500 ),
			'summary'      => $summary,
			'keywords'     => mb_substr( sanitize_text_field( Text::from_ai( $result['keywords'] ?? '', ', ' ) ), 0, 1000 ),
			'category'     => mb_substr( sanitize_text_field( Text::from_ai( $result['category'] ?? '', ', ' ) ), 0, 200 ),
			'content_type' => $content_type,
			'token_count'  => absint( is_scalar( $result['token_count'] ?? 0 ) ? $result['token_count'] ?? 0 : 0 ),
		);
	}

	private function build_system_prompt(): string {
		return "You are a content analysis assistant for a WordPress website knowledge base.\n"
			. "Given a post's title, type, and content, produce a JSON object with exactly these keys:\n"
			. '- "title": A clean, concise title (string, max 200 chars)' . "\n"
			. '- "summary": A 2-4 sentence summary capturing the main points (string, max 500 chars)' . "\n"
			. '- "keywords": Comma-separated key terms, 3-8 keywords (string, max 300 chars)' . "\n"
			. '- "category": A single best-fit category label (string, max 50 chars)' . "\n"
			. '- "content_type": Classify the content into EXACTLY ONE of these slugs:' . "\n"
			. '    "tutorial"  = how-to guide, walkthrough, documentation, setup/instruction' . "\n"
			. '    "product"   = a product or item for sale / product description' . "\n"
			. '    "service"   = a service offering or what the business provides' . "\n"
			. '    "article"   = blog post, opinion, general informational article' . "\n"
			. '    "page"      = static/landing/about/contact/informational page' . "\n"
			. '    "faq"       = questions & answers, help, troubleshooting' . "\n"
			. '    "news"      = announcement, release note, time-bound news' . "\n"
			. '    "other"     = none of the above' . "\n"
			. '- "token_count": Estimated token count of the original content (integer)' . "\n\n"
			. "Rules:\n"
			. "- Respond ONLY with valid JSON. No markdown, no explanation.\n"
			. "- Write the summary in the SAME LANGUAGE as the original content.\n"
			. "- \"content_type\" MUST be one of the exact slugs listed above, lowercase.\n"
			. "- Be factual and concise. Do not add information not present in the content.\n"
			. '- If the content is empty or too short, set summary to "No content available."';
	}

	private function build_user_prompt( string $title, string $type_label, string $content, \WP_Post $post ): string {
		$categories = wp_get_post_terms( $post->ID, 'category', array( 'fields' => 'names' ) );
		$cat_str    = is_array( $categories ) && ! empty( $categories ) ? implode( ', ', $categories ) : 'Uncategorized';

		return sprintf(
			"Post type: %s\nTitle: %s\nCategories: %s\nDate: %s\n\nContent:\n%s",
			$type_label,
			$title,
			$cat_str,
			get_the_date( 'Y-m-d', $post ),
			$content
		);
	}
}
