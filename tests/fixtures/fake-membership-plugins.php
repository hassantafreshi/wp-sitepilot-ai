<?php
/**
 * The functions with which membership plugins say whether the current visitor may
 * read a post. Only the plugin named in $active restricts anything.
 */

namespace {
	final class WSAISA_Fake_Membership { // phpcs:ignore
		public const PLUGINS = array( 'content-control', 'wp-members', 'user-registration', 's2member', 'lifterlms', 'simple-membership', 'profilepress', 'jetpack', 'advanced-access-manager', 'advanced-access-manager redirect', 'user-access-manager', 'wp-private-content-plus', 'wp-private-content-plus all', 'broken' );

		public static string $active = '';
		public static int $post      = 0;

		public static function restricts( string $plugin, $post ): bool {
			return $plugin === self::$active && ( is_object( $post ) ? $post->ID : (int) $post ) === self::$post;
		}

		/** @return array<int,object> */
		public function getUserGroupsForObject( string $type, $id ): array { // phpcs:ignore
			$group = static fn( string $access ) => new class( $access ) {
				public function __construct( private string $access ) {}
				public function getId(): int { // phpcs:ignore
					return 1;
				}
				public function getReadAccess(): string { // phpcs:ignore
					return $this->access;
				}
			};
			return 'page' === $type ? array( $group( self::restricts( 'user-access-manager', $id ) ? 'group' : 'all' ) ) : array();
		}
		public function getUserGroupHandler(): self { // phpcs:ignore
			return $this;
		}
		public function protection_status( $id ) {
			return self::restricts( 'wp-private-content-plus', $id ) ? false : 'none';
		}
		public function global_protection_status( $id ): bool {
			return ! self::restricts( 'wp-private-content-plus all', $id );
		}
	}

	function wpmem_is_blocked( $id ) { // phpcs:ignore
		return WSAISA_Fake_Membership::restricts( 'wp-members', $id ) && get_the_ID() === $id; // It also looks at the post on display.
	}
	function urcr_is_content_access_granted( $id ) { // phpcs:ignore
		if ( WSAISA_Fake_Membership::restricts( 'broken', $id ) ) {
			throw new Error( 'broken' );
		}
		return ! WSAISA_Fake_Membership::restricts( 'user-registration', $id );
	}
	function is_permitted_by_s2member( $id ) { // phpcs:ignore
		return ! WSAISA_Fake_Membership::restricts( 's2member', $id );
	}
	function llms_is_post_restricted_by_membership( $id ) { // phpcs:ignore
		return WSAISA_Fake_Membership::restricts( 'lifterlms', $id ) ? 7 : false;
	}
	final class SwpmProtection { // phpcs:ignore
		public static function get_instance(): self {
			return new self();
		}
		public function is_protected( $id ): bool {
			return WSAISA_Fake_Membership::restricts( 'simple-membership', $id );
		}
	}
	final class Jetpack_Memberships { // phpcs:ignore
		public static function user_can_view_post( $id ): bool {
			return ! WSAISA_Fake_Membership::restricts( 'jetpack', $id );
		}
	}
	final class AAM { // phpcs:ignore
		public static function api(): self {
			return new self();
		}
		public function posts( $who ): self {
			unset( $who );
			return $this;
		}
		public function is_restricted( $id ): bool {
			return WSAISA_Fake_Membership::restricts( 'advanced-access-manager', $id );
		}
		public function is_redirected( $id ): bool {
			return WSAISA_Fake_Membership::restricts( 'advanced-access-manager redirect', $id );
		}
		public function is_teaser_message_set( $id ): bool { // phpcs:ignore
			return false;
		}
		public function is_password_protected( $id ): bool { // phpcs:ignore
			return false;
		}
	}
	$GLOBALS['userAccessManager'] = new WSAISA_Fake_Membership();
	$GLOBALS['wppcp']             = (object) array( 'private_posts_pages' => $GLOBALS['userAccessManager'] );
	add_filter( 'pre_option_wppcp_options', static fn(): array => array( 'general' => array( 'private_content_module_status' => '1' ) ) );
}

namespace ContentControl {
	/** In a REST request only this one of its two functions looks at the post. */
	function post_record_is_restricted( $id ) { // phpcs:ignore
		return \WSAISA_Fake_Membership::restricts( 'content-control', $id );
	}
	function content_is_restricted( $id ) { // phpcs:ignore
		unset( $id );
		return false;
	}
}

namespace ProfilePress\Core\ContentProtection\Frontend {
	final class PostContent { // phpcs:ignore
		public static function get_instance(): self {
			return new self();
		}
		public function is_post_id_restricted( $id ) { // phpcs:ignore
			return \WSAISA_Fake_Membership::restricts( 'profilepress', $id ) ? array( 'who_can_access' => 'login' ) : false;
		}
	}
}
