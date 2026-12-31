<?php
declare(strict_types=1);

namespace WSAISA\Content;

defined( 'ABSPATH' ) || exit;

/**
 * Which posts a visitor who is not signed in can read. Everything in the
 * knowledge base reaches the AI provider and the public chat, so only these may
 * enter it or be used from it.
 */
final class PublicPosts {

	/**
	 * Membership plugins that hide a post only while the page is displayed, but can
	 * be asked about the current user: function => its answer for a hidden post.
	 */
	private const PLUGIN_CHECKS = array(
		'pmpro_has_membership_access'           => false,
		'ContentControl\\content_is_restricted' => true,
		'pms_is_post_restricted'                => true,
	);

	/**
	 * Keep only the posts that are public right now.
	 *
	 * @param array<int|string> $post_ids
	 * @return int[] In the given order.
	 */
	public static function filter( array $post_ids ): array {
		$posts = array();
		foreach ( array_unique( array_map( 'absint', $post_ids ) ) as $id ) {
			$post = $id > 0 ? get_post( $id ) : null;
			if ( $post instanceof \WP_Post && 'publish' === $post->post_status && '' === (string) $post->post_password ) {
				$posts[ $id ] = $post;
			}
		}
		if ( array() === $posts ) {
			return array();
		}

		$previous = get_current_user_id();
		try {
			// The visitor comes first: a membership plugin may remember the first answer about a post for the whole request.
			wp_set_current_user( 0 );
			$shown  = self::query( $posts );
			$hidden = array();
			foreach ( $posts as $id => $post ) {
				if ( ( $shown[ $id ] ?? null ) !== $post->post_content ) {
					$hidden[ $id ] = $post;
				}
			}
			if ( array() !== $hidden ) {
				$hidden = self::hidden_from_visitors_only( $hidden, $shown );
			}

			wp_set_current_user( 0 );
			$public = array();
			foreach ( $posts as $id => $post ) {
				$can = ! isset( $hidden[ $id ] ) && ! self::is_restricted( $post );
				/**
				 * Whether a post may be read by the AI and used in answers. Runs as a visitor who is not signed in.
				 *
				 * @param bool     $can  False when the post is hidden from visitors.
				 * @param \WP_Post $post The published post.
				 */
				if ( apply_filters( 'wsaisa_can_index_post', $can, $post ) ) {
					$public[] = $id;
				}
			}

			return $public;
		} finally {
			wp_set_current_user( $previous );
		}
	}

	public static function is_public( \WP_Post $post ): bool {
		return array() !== self::filter( array( $post->ID ) );
	}

	/**
	 * Of the posts a visitor does not get, those an administrator does get.
	 *
	 * Membership plugins filter queries by user. Language plugins filter them too,
	 * but for everybody: a post both users miss is only in another language.
	 *
	 * @param array<int, \WP_Post> $hidden
	 * @param array<int, string>   $shown What the visitor gets.
	 * @return array<int, mixed>
	 */
	private static function hidden_from_visitors_only( array $hidden, array $shown ): array {
		$admins = get_users(
			array(
				'role'   => 'administrator',
				'number' => 1,
				'fields' => 'ID',
			)
		);
		if ( array() === $admins ) {
			return $hidden; // Nothing to compare with, so nothing is assumed to be public.
		}
		wp_set_current_user( (int) $admins[0] );

		return array_filter(
			self::query( $hidden ),
			static fn( string $content, int $id ): bool => ( $shown[ $id ] ?? null ) !== $content,
			ARRAY_FILTER_USE_BOTH
		);
	}

	/**
	 * The content of these posts as a query gives it to the current user.
	 *
	 * @param array<int, \WP_Post> $posts
	 * @return array<int, string> Without the posts the query leaves out.
	 */
	private static function query( array $posts ): array {
		$query = new \WP_Query(
			array(
				'post__in'            => array_keys( $posts ),
				'post_type'           => array_values( array_unique( array_column( $posts, 'post_type' ) ) ),
				'post_status'         => 'publish',
				'posts_per_page'      => count( $posts ),
				'orderby'             => 'post__in',
				'ignore_sticky_posts' => true,
				'no_found_rows'       => true,
				'lang'                => '', // Polylang: every language.
			)
		);
		$found = array();
		foreach ( $query->posts as $post ) {
			if ( $post instanceof \WP_Post ) {
				$found[ (int) $post->ID ] = $post->post_content;
			}
		}

		return $found;
	}

	/** Whether the post is locked for the current user although queries return it. */
	private static function is_restricted( \WP_Post $post ): bool {
		// WordPress's own check, which plugins such as Members extend.
		if ( post_password_required( $post ) ) {
			return true;
		}
		foreach ( self::PLUGIN_CHECKS as $check => $answer ) {
			if ( function_exists( $check ) && (bool) $check( $post->ID ) === $answer ) {
				return true;
			}
		}
		if ( function_exists( 'rcp_user_can_access' ) && ! rcp_user_can_access( 0, $post->ID ) ) { // Restrict Content.
			return true;
		}
		if ( function_exists( 'UM' ) && is_callable( array( UM()->access(), 'is_restricted' ) ) && UM()->access()->is_restricted( $post->ID, false, true ) ) { // Ultimate Member.
			return true;
		}

		// Passster has no such function.
		return defined( 'PASSSTER_VERSION' ) && ( get_post_meta( $post->ID, 'passster_activate_protection', true )
			|| ( $post->post_parent > 0 && get_post_meta( $post->post_parent, 'passster_activate_protection', true ) && get_post_meta( $post->post_parent, 'passster_protect_child_pages', true ) ) );
	}
}
