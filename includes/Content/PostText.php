<?php
declare(strict_types=1);

namespace WSAISA\Content;

defined( 'ABSPATH' ) || exit;

/**
 * The text of a post as a visitor reads it, without running its shortcodes or
 * dynamic blocks: those may query, send or count something.
 */
final class PostText {

	/** Tags that start a new line on the page, so the words on both sides of them do not belong together. */
	private const BLOCK_TAGS = 'address|article|aside|blockquote|br|button|caption|dd|details|div|dl|dt|figcaption|figure|footer|form|h[1-6]|header|hr|li|main|nav|ol|option|p|pre|section|summary|table|td|th|tr|ul';

	/**
	 * Shortcodes that only arrange or format what they enclose: the elements of WPBakery, Divi,
	 * Avada and Enfold, the text elements of Shortcodes Ultimate, the column shortcodes of many
	 * themes and WordPress's captions. Every other shortcode may show its content to some visitors
	 * only, and nothing in its name or registration says so. Elements of those sets that hold code
	 * or encoded text, or that could restrict access, do not count.
	 */
	private const LAYOUT_SHORTCODES = '/^(?!.*(?:_raw_|_code|highlighter|(?<!team_)member|restrict|protect|private|login|logged|password|locker))'
		. '(?:(?:vc|et_pb|fusion|av)_.+'
		. '|su_(?:row|column|tabs?|accordion|spoiler|box|note|heading|list|quote|pullquote|highlight|label|dropcap|button|service|frame|animate|expand|table)'
		. '|(?:one|two|three|four|five)_(?:half|third|fourth|fifth|sixth)(?:_first|_last)?'
		. '|(?:wp_)?caption)$/';

	/** Attributes with which an element of those sets, or an extension of it, is switched off or shown to some visitors only. */
	private const RESTRICTING_ATTRIBUTES = '/^(?:display_conditions|render_logics|disable_element|disabled|disabled_on|status)$|member|restrict|protect|logged|role|permission|capabilit|password|visibility_check|condition(?!al_logic)/';

	/** Blocks that show their content to some visitors only. */
	private const RESTRICTED_BLOCKS = '~^(?!pms/content-restriction-).*restrict|^(?:groups|passster|content-protector|learndash|woocommerce-memberships|memberpress)/'
		. '|^pmpro/membership$|/(?:.*-)?(?:members?-only|(?:non-)?member-content|premium-content|protected-content|conditional-content|paywall)$|^premium-content/~';

	/** Attributes with which a plugin does the same for any block. */
	private const RESTRICTING_BLOCK_ATTRIBUTES = '/restrict|permission|membership|condition|logged_?(?:in|out)|^contentControls$|^blockLogic$|^advgbBlockControls$|^blockVisibility$|^visibilityBlock|^llms_visibility$/i';

	public static function extract( \WP_Post $post ): string {
		return implode( ' ', self::lines( $post ) );
	}

	/** @return string[] The same text; what stands apart on the page is a line of its own. */
	public static function lines( \WP_Post $post ): array {
		$content = self::with_patterns( $post->post_content, array( (int) $post->ID ) );
		$content = has_blocks( $content ) ? self::visible_blocks( parse_blocks( $content ) ) : $content;
		$content = self::without_shortcodes( $content );

		// Remove block comments.
		$content = (string) preg_replace( '/<!--\s*\/?wp:[^>]*-->/s', '', $content );

		return self::to_lines( (string) preg_replace( PublicPosts::LANGUAGE_MARKS, "\n", $content ) );
	}

	/** @return string[] The text in some HTML, without empty lines. */
	public static function to_lines( string $html ): array {
		$html  = (string) preg_replace( '#</?(?:' . self::BLOCK_TAGS . ')\b[^>]*>#i', "\n\$0\n", $html );
		$lines = explode( "\n", str_replace( "\r", "\n", wp_strip_all_tags( $html ) ) );
		$lines = array_map( static fn( string $line ): string => trim( (string) preg_replace( '/\s+/', ' ', $line ) ), $lines );

		return array_values( array_filter( $lines, static fn( string $line ): bool => '' !== $line ) );
	}

	/** Whether the text of this post also depends on a synced pattern stored in another post. */
	public static function uses_patterns( \WP_Post $post ): bool {
		return 1 === preg_match( '/<!--\s+wp:block\s/', $post->post_content );
	}

	/**
	 * Put the content of synced patterns in the place of their references.
	 *
	 * @param int[] $parents Posts being resolved now; a pattern may contain itself.
	 */
	private static function with_patterns( string $content, array $parents ): string {
		return (string) preg_replace_callback(
			'/<!--\s+wp:block\s+(\{.*?\})\s+\/-->/s',
			static function ( array $found ) use ( $parents ): string {
				$attributes = json_decode( $found[1], true );
				$id         = is_array( $attributes ) ? absint( $attributes['ref'] ?? 0 ) : 0;
				$pattern    = $id > 0 && ! in_array( $id, $parents, true ) ? get_post( $id ) : null;
				$block      = array(
					'blockName' => 'core/block',
					'attrs'     => $attributes,
				);
				if ( ! $pattern || self::is_restricted_block( $block ) || 'wp_block' !== $pattern->post_type || 'publish' !== $pattern->post_status || '' !== (string) $pattern->post_password ) {
					return '';
				}
				$text = self::with_patterns( $pattern->post_content, array_merge( $parents, array( $id ) ) );

				// This page's own texts for the editable parts of the pattern.
				foreach ( is_array( $attributes['content'] ?? null ) ? $attributes['content'] : array() as $override ) {
					if ( is_array( $override ) && is_string( $override['content'] ?? null ) ) {
						$text .= '<p>' . $override['content'] . '</p>';
					}
				}

				return $text;
			},
			$content
		);
	}

	/**
	 * The HTML of the blocks every visitor sees.
	 *
	 * @param array<int, array<string, mixed>> $blocks  Parsed blocks.
	 * @param bool                             $paywall Whether a paywall was found.
	 */
	private static function visible_blocks( array $blocks, bool &$paywall = false ): string {
		$html = '';
		foreach ( $blocks as $block ) {
			if ( 'jetpack/paywall' === $block['blockName'] ) {
				$paywall = true;
			}
			if ( $paywall ) {
				break; // Everything below that block is for subscribers, also outside the block it is in.
			}
			if ( self::is_restricted_block( $block ) ) {
				$html .= ' ';
				continue;
			}
			$inner = $block['innerBlocks'];
			foreach ( $block['innerContent'] as $chunk ) {
				$html .= is_string( $chunk ) ? $chunk : self::visible_blocks( array( array_shift( $inner ) ), $paywall );
			}
		}

		return $html;
	}

	/** @param array<string, mixed> $block A parsed block. */
	private static function is_restricted_block( array $block ): bool {
		$name       = (string) $block['blockName'];
		$attributes = is_array( $block['attrs'] ) ? $block['attrs'] : array();
		// WordPress 6.9 hides a block with this value.
		$restricted = false === ( $attributes['metadata']['blockVisibility'] ?? null ) || 1 === preg_match( self::RESTRICTED_BLOCKS, $name );
		if ( 'pms/content-restriction-start' === $name ) {
			$attributes = array(); // Holds only the opening tag of a shortcode; without it, the text up to the closing one would stay.
		}
		$restricted = $restricted || self::has_restricting_attribute( $attributes );

		/**
		 * Whether a block shows its content to some visitors only, so the AI must not read it.
		 *
		 * @param bool                 $restricted
		 * @param array<string, mixed> $block The parsed block: blockName, attrs, innerBlocks and so on.
		 */
		return (bool) apply_filters( 'wsaisa_is_restricted_block', $restricted, $block );
	}

	/** @param array<mixed> $attributes Attributes of a block, or a group of settings inside them. */
	private static function has_restricting_attribute( array $attributes ): bool {
		// EditorsKit writes all its settings into every block: these three hide it from visitors, or may do so.
		$kit = is_array( $attributes['editorskit'] ?? null ) ? $attributes['editorskit'] : array();
		$old = is_array( $attributes['blockOpts'] ?? null ) ? $attributes['blockOpts'] : array();
		if ( false === ( $kit['loggedout'] ?? true ) || 'in' === ( $old['state'] ?? '' ) || self::is_set( $kit['acf_field'] ?? $old['acf_field'] ?? '' ) ) {
			return true;
		}
		// Content Visibility, and Widget Options with its two names, do not say so in the name either.
		if ( ! empty( $attributes['contentVisibilityRules']['contentVisibilityRulesEnabled'] ) ) {
			return true;
		}
		foreach ( array( 'extended_widget_opts', 'extended_widget_opts_block' ) as $name ) {
			$options = $attributes[ $name ] ?? null;
			if ( self::is_set( array( $options['roles']['state'] ?? '', $options['class']['logic'] ?? '', $options['class']['logic_snippet_id'] ?? '' ) ) ) {
				return true;
			}
		}
		unset( $attributes['editorskit'], $attributes['blockOpts'], $attributes['metadata'], $attributes['contentVisibilityRules'], $attributes['extended_widget_opts'], $attributes['extended_widget_opts_block'] );

		foreach ( $attributes as $name => $value ) {
			if ( 1 === preg_match( self::RESTRICTING_BLOCK_ATTRIBUTES, (string) $name ) ) {
				if ( self::is_set( $value ) ) {
					return true;
				}
			} elseif ( is_array( $value ) && self::has_restricting_attribute( $value ) ) {
				return true;
			}
		}

		return false;
	}

	/** Whether an attribute holds a rule, not just the default of a plugin that adds it to every block. */
	private static function is_set( mixed $value ): bool {
		if ( ! is_array( $value ) ) {
			return ! in_array( $value, array( null, false, 0, '', '0', 'none', 'all' ), true );
		}

		return ! ( isset( $value['enabled'] ) && ! $value['enabled'] ) && array() !== array_filter( $value, array( self::class, 'is_set' ) );
	}

	/**
	 * Remove shortcodes with what they enclose, but keep what a layout shortcode encloses.
	 *
	 * Whether a shortcode is registered does not matter for its content: the plugin that hides it
	 * may only be switched off for a moment, and what the AI has read stays in the index.
	 */
	private static function without_shortcodes( string $content ): string {
		global $shortcode_tags;
		if ( ! str_contains( $content, '[' ) ) {
			return $content;
		}
		preg_match_all( '/\[(\/?)([^\s\[\]<>&\/=\x00-\x20]+)/', $content, $found, PREG_SET_ORDER );
		$used   = array_values( array_unique( array_column( $found, 2 ) ) );
		$closed = array_unique( array_column( array_filter( $found, static fn( array $tag ): bool => '/' === $tag[1] ), 2 ) );

		/**
		 * Shortcodes whose enclosed text every visitor sees. The AI does not read what other shortcodes enclose.
		 *
		 * @param string[] $layout Names of the known layout shortcodes in this content.
		 */
		$layout = array_values( array_filter( (array) apply_filters( 'wsaisa_layout_shortcodes', array_values( (array) preg_grep( self::LAYOUT_SHORTCODES, $used ) ) ), 'is_string' ) );
		$layout = array_values( array_intersect( $used, $layout ) );
		$other  = array_values( array_diff( $closed, $layout ) );
		if ( array() !== $other ) {
			$content = (string) preg_replace( '/' . get_shortcode_regex( $other ) . '/s', "\n", $content ); // On a regex error nothing is read, rather than hidden text.
		}
		$tags = array_merge( $layout, array_values( array_intersect( $used, array_map( 'strval', array_keys( (array) $shortcode_tags ) ) ) ) );
		if ( array() === $tags ) {
			return $content;
		}

		// A quoted value may contain a closing bracket; the second pattern takes tags with an unpaired quote.
		$pattern = static fn( array $names ): string => implode( '|', array_map( static fn( string $tag ): string => preg_quote( $tag, '/' ), $names ) );
		$tag     = static fn( string $names ): string => '/\[(\/?)(' . $names . ')(?![\w-])((?:[^\]"\']++|"[^"]*+"|\'[^\']*+\')*+)\]/';
		if ( array() !== $layout ) {
			$content = self::without_restricted_layout( $content, $tag( $pattern( $layout ) ) );
		}
		$names   = $pattern( $tags );
		$quoted  = $tag( $names );
		$content = preg_replace( $quoted, "\n", $content ) ?? $content;

		return preg_replace( '/\[\/?(?:' . $names . ')(?![\w-])[^\]]*+\]/', "\n", $content ) ?? $content;
	}

	/** Remove layout shortcodes that are switched off or restricted, with what they enclose. */
	private static function without_restricted_layout( string $content, string $tag_pattern ): string {
		$offset = 0;
		while ( 1 === preg_match( $tag_pattern, $content, $open, PREG_OFFSET_CAPTURE, $offset ) ) {
			$start  = $open[0][1];
			$offset = $start + strlen( $open[0][0] );
			if ( '/' === $open[1][0] || ! self::is_restricted_layout( $open[3][0] ) ) {
				continue;
			}
			// Up to its own closing tag; an element may contain others of the same name.
			$end   = $offset;
			$depth = str_ends_with( rtrim( $open[3][0] ), '/' ) || false === strpos( $content, '[/' . $open[2][0], $offset ) ? 0 : 1; // Without a closing tag it encloses nothing.
			while ( $depth > 0 && 1 === preg_match( $tag_pattern, $content, $next, PREG_OFFSET_CAPTURE, $end ) ) {
				$end = $next[0][1] + strlen( $next[0][0] );
				if ( $next[2][0] === $open[2][0] && ! str_ends_with( rtrim( $next[3][0] ), '/' ) ) {
					$depth += '/' === $next[1][0] ? -1 : 1;
				}
			}
			$end     = $depth > 0 ? strlen( $content ) : $end; // Closed too rarely: how much it hides is unknown.
			$content = substr_replace( $content, "\n", $start, $end - $start );
			$offset  = $start;
		}

		return $content;
	}

	/** @param string $attributes The text between the name and the closing bracket of a shortcode tag. */
	private static function is_restricted_layout( string $attributes ): bool {
		foreach ( (array) shortcode_parse_atts( $attributes ) as $name => $value ) {
			$value = strtolower( trim( (string) $value ) );
			if ( ! is_string( $name ) || 1 !== preg_match( self::RESTRICTING_ATTRIBUTES, $name ) || in_array( $value, array( '', '0', 'no', 'off', 'false', 'none', 'all', 'published', 'w10=' ), true ) ) {
				continue; // W10= is an empty list, encoded.
			}
			// Divi lists phone, tablet and desktop: the element is gone only when it is off on all of them.
			if ( 'disabled_on' !== $name || 'on|on|on' === $value ) {
				return true;
			}
		}

		return false;
	}
}
