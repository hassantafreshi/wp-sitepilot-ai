<?php
declare(strict_types=1);

namespace WSAISA\Skills;

defined( 'ABSPATH' ) || exit;

use WSAISA\Support\Text;

/** Validates untrusted model output before a WordPress draft can be proposed. */
final class ContentPlanValidator {

	/** The longest body, in characters, that is accepted. */
	private const MAX_BODY = 30000;

	public function validate( array $raw ): ValidationResult {
		$content = isset( $raw['content'] ) && is_array( $raw['content'] ) ? $raw['content'] : $raw;
		$type    = sanitize_key( AiValue::text( $content['post_type'] ?? 'post' ) );
		$title   = $this->text( $content['title'] ?? '', 180 );
		$body    = Text::post_html( trim( AiValue::text( $content['body'] ?? '' ) ) );
		$errors  = array();

		if ( ! in_array( $type, ContentPlanSchema::POST_TYPES, true ) ) {
			$errors[] = __( 'Content type must be a post or page.', 'whitestudio-ai-site-assistant' );
		}
		if ( '' === $title ) {
			$errors[] = __( 'The draft needs a title.', 'whitestudio-ai-site-assistant' );
		}
		if ( '' === trim( wp_strip_all_tags( $body ) ) ) {
			$errors[] = __( 'The draft needs body content.', 'whitestudio-ai-site-assistant' );
		}
		// A cut could end inside a tag and drop the end of the text without a word, so a longer body is refused.
		if ( mb_strlen( $body ) > self::MAX_BODY ) {
			$errors[] = sprintf(
				/* translators: %s: formatted number of characters, e.g. 30,000. */
				__( 'The text is longer than %s characters. Ask for a shorter text, or split it into two drafts.', 'whitestudio-ai-site-assistant' ),
				number_format_i18n( self::MAX_BODY )
			);
		}
		if ( array() !== $errors ) {
			return ValidationResult::failure( $errors );
		}

		$risk = sanitize_key( AiValue::text( $raw['risk_level'] ?? 'medium' ) );
		if ( ! in_array( $risk, ContentPlanSchema::RISK_LEVELS, true ) ) {
			$risk = 'medium';
		}

		// sanitize_title() cuts at a lone "<" too, so it gets a space instead.
		$slug = Text::without_tags( AiValue::text( $content['slug'] ?? '' ) );

		return ValidationResult::success(
			array(
				'intent'            => 'content_draft',
				'post_type'         => $type,
				'title'             => $title,
				'excerpt'           => $this->text( $content['excerpt'] ?? '', 500 ),
				'body'              => $body,
				'meta_description'  => $this->text( $content['meta_description'] ?? '', 320 ),
				'slug'              => sanitize_title( str_replace( '<', ' ', '' !== trim( $slug ) ? $slug : $title ) ),
				'risk_level'        => $risk,
				'notes'             => $this->text( Text::from_ai( $raw['notes'] ?? '', ' ' ), 500 ),
				'requires_approval' => true,
				'publish_permitted' => false,
			)
		);
	}

	/** @param mixed $value */
	private function text( $value, int $limit ): string {
		$value = trim( preg_replace( '/\s+/', ' ', Text::without_tags( AiValue::text( $value ) ) ) ?? '' );
		return function_exists( 'mb_substr' ) ? mb_substr( $value, 0, $limit ) : substr( $value, 0, $limit );
	}
}
