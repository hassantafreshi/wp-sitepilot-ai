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
		'pmpro_has_membership_access'                => false,
		'ContentControl\\content_is_restricted'      => true,
		'ContentControl\\post_record_is_restricted'  => true, // In a REST request the one above does not look at the post.
		'pms_is_post_restricted'                     => true,
		'wpmem_is_blocked'                           => true, // WP-Members.
		'urcr_is_content_access_granted'             => false, // User Registration & Membership.
		'is_permitted_by_s2member'                   => false,
		'llms_is_post_restricted_by_sitewide_membership' => true, // LifterLMS.
		'llms_is_post_restricted_by_membership'      => true,
	);

	/** What qTranslate and WP Multilang put between the languages of one text. */
	public const LANGUAGE_MARKS = '/\[:[a-z_-]*\]|<!--:[a-z_-]*-->|\{:[a-z_-]*\}/i';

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
			$shown   = self::query( $posts );
			$hidden  = array();
			$missing = array();
			foreach ( $posts as $id => $post ) {
				if ( ! isset( $shown[ $id ] ) ) {
					$missing[ $id ] = $post;
				} elseif ( $shown[ $id ] !== $post->post_content && ! self::is_one_language( $shown[ $id ], $post->post_content ) ) {
					$hidden[ $id ] = $post; // Another text in its place, such as "Please sign in".
				}
			}
			if ( array() !== $missing ) {
				$hidden += self::hidden_from_visitors_only( $missing );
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
	 * @param array<int, \WP_Post> $missing
	 * @return array<int, mixed>
	 */
	private static function hidden_from_visitors_only( array $missing ): array {
		$admins = get_users(
			array(
				'role'   => 'administrator',
				'number' => 1,
				'fields' => 'ID',
			)
		);
		if ( array() === $admins ) {
			return $missing; // Nothing to compare with, so nothing is assumed to be public.
		}
		wp_set_current_user( (int) $admins[0] );

		return self::query( $missing );
	}

	/** Whether a language plugin keeps several languages in this text. */
	private static function has_languages( string $content ): bool {
		return 1 === preg_match( self::LANGUAGE_MARKS, $content );
	}

	/** Whether a text is one of the languages that a language plugin stores together in $content. */
	private static function is_one_language( string $shown, string $content ): bool {
		return self::has_languages( $content ) && '' !== trim( $shown )
			&& in_array( trim( $shown ), array_map( 'trim', (array) preg_split( self::LANGUAGE_MARKS, $content ) ), true );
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
		$previous = $GLOBALS['post'] ?? null;
		try {
			// Some of these plugins also look at the post on display.
			$GLOBALS['post'] = $post; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Restored below.

			return self::is_restricted_by_plugin( $post );
		} catch ( \Throwable $e ) {
			return true; // A plugin that cannot answer does not make a post public.
		} finally {
			$GLOBALS['post'] = $previous; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		}
	}

	private static function is_restricted_by_plugin( \WP_Post $post ): bool {
		$id = $post->ID;
		foreach ( self::PLUGIN_CHECKS as $check => $answer ) {
			if ( function_exists( $check ) && (bool) $check( $id ) === $answer ) {
				return true;
			}
		}
		if ( function_exists( 'rcp_user_can_access' ) && ! rcp_user_can_access( 0, $id ) ) { // Restrict Content.
			return true;
		}
		if ( function_exists( 'UM' ) && is_callable( array( UM()->access(), 'is_restricted' ) ) && UM()->access()->is_restricted( $id, false, true ) ) { // Ultimate Member.
			return true;
		}
		if ( is_callable( array( 'SwpmProtection', 'get_instance' ) ) && call_user_func( array( 'SwpmProtection', 'get_instance' ) )->is_protected( $id ) ) { // Simple Membership.
			return true;
		}
		// ProfilePress. Older versions cannot be asked about a post.
		$rules = is_callable( array( 'ProfilePress\\Core\\ContentProtection\\Frontend\\PostContent', 'get_instance' ) ) ? call_user_func( array( 'ProfilePress\\Core\\ContentProtection\\Frontend\\PostContent', 'get_instance' ) ) : null;
		if ( is_callable( array( $rules, 'is_post_id_restricted' ) ) && false !== $rules->is_post_id_restricted( $id ) ) {
			return true;
		}
		// Jetpack Newsletter. With its paywall block the text above that block stays public, see PostText.
		if ( is_callable( array( 'Jetpack_Memberships', 'user_can_view_post' ) ) && ! has_block( 'jetpack/paywall', $post ) && ! call_user_func( array( 'Jetpack_Memberships', 'user_can_view_post' ), $id ) ) {
			return true;
		}
		$manager = is_callable( array( 'AAM', 'api' ) ) ? call_user_func( array( 'AAM', 'api' ) ) : null; // Advanced Access Manager.
		if ( is_callable( array( $manager, 'posts' ) ) ) {
			$access = $manager->posts( 'visitor' );
			if ( $access->is_restricted( $id ) || $access->is_redirected( $id ) || $access->is_teaser_message_set( $id ) || $access->is_password_protected( $id ) ) {
				return true;
			}
		}

		// LifterLMS shows lessons and quizzes to students only, and the excerpt of a course in its place to visitors.
		if ( ( 'lesson' === $post->post_type && class_exists( 'LLMS_Lesson' ) && ! ( new \LLMS_Lesson( $id ) )->is_free() ) || 'llms_quiz' === $post->post_type
			|| ( in_array( $post->post_type, array( 'course', 'llms_membership' ), true ) && '' !== $post->post_excerpt && in_array( get_post_meta( $id, '_llms_sales_page_content_type', true ), array( '', 'content' ), true ) && class_exists( 'LifterLMS' ) ) ) {
			return true;
		}

		// User Access Manager remembers its answer for the first user it is asked about, so its groups are read instead.
		$manager = $GLOBALS['userAccessManager'] ?? null;
		$groups  = is_callable( array( $manager, 'getUserGroupHandler' ) ) ? $manager->getUserGroupHandler()->getUserGroupsForObject( $post->post_type, $id ) : array();
		if ( array() !== $groups && array() === array_filter( $groups, static fn( object $group ): bool => 'user|0' === $group->getId() || 'all' === $group->getReadAccess() ) ) { // User|0 is the visitor.
			return true;
		}

		// WP Private Content Plus: 'none' means that the rule for all posts of the type decides.
		$pages   = $GLOBALS['wppcp']->private_posts_pages ?? null;
		$options = get_option( 'wppcp_options' );
		$site    = is_array( $options['password_global'] ?? null ) ? $options['password_global'] : array(); // One password for all pages but the listed ones.
		$listed  = array_map( static fn( string $url ): string => rtrim( $url, "/\r" ), explode( "\n", (string) ( $site['allowed_urls'] ?? '' ) ) );
		if ( is_object( $pages ) && isset( $options['general']['private_content_module_status'] ) && 'disabled' !== ( $site['global_password_protect'] ?? 'disabled' )
			&& '' !== (string) ( $site['global_protect_password'] ?? '' ) && ! in_array( rtrim( (string) get_permalink( $post ), '/' ), $listed, true ) ) {
			return true;
		}
		if ( is_object( $pages ) && method_exists( $pages, 'protection_status' ) && method_exists( $pages, 'global_protection_status' ) && isset( $options['general']['private_content_module_status'] ) ) {
			$allowed = $pages->protection_status( $id );
			if ( ! ( 'none' === $allowed ? $pages->global_protection_status( $id ) : $allowed ) ) {
				return true;
			}
		}

		// Passster has no such function.
		return defined( 'PASSSTER_VERSION' ) && ( get_post_meta( $id, 'passster_activate_protection', true )
			|| ( $post->post_parent > 0 && get_post_meta( $post->post_parent, 'passster_activate_protection', true ) && get_post_meta( $post->post_parent, 'passster_protect_child_pages', true ) ) );
	}
}
