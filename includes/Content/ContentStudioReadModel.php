<?php
declare(strict_types=1);

namespace WSAISA\Content;

defined( 'ABSPATH' ) || exit;

/**
 * Read-only list of post/page drafts that Content Studio actually created.
 *
 * The marker is shared with the existing safe executor. Restricting the query
 * to posts and pages prevents other AI Site Assistant products, such as WooCommerce,
 * from appearing as content drafts.
 */
final class ContentStudioReadModel {

	private const GENERATED_META_KEY = '_wsaisa_generated';

	/**
	 * @return array<int,array{id:int,title:string,kind:string,when:string,state:string,tone:string,post_status:string,modified_at:int,edit_url:string}>
	 */
	public function recent_drafts( int $limit = 5 ): array {
		$limit = min( 20, max( 1, $limit ) );
		$query = new \WP_Query(
			array(
				'post_type'              => array( 'post', 'page' ),
				'post_status'            => array( 'draft', 'pending', 'future', 'private', 'publish' ),
				'posts_per_page'         => $limit,
				'orderby'                => 'modified',
				'order'                  => 'DESC',
				'ignore_sticky_posts'    => true,
				'no_found_rows'          => true,
				'update_post_meta_cache' => false,
				'update_post_term_cache' => false,
				'meta_query'             => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- bounded list over the plugin-owned generated marker.
					array(
						'key'   => self::GENERATED_META_KEY,
						'value' => '1',
					),
				),
			)
		);

		$rows = array();
		foreach ( $query->posts as $post ) {
			if ( ! $post instanceof \WP_Post ) {
				continue;
			}

			$stamp  = $this->stamp( $post, 'modified' );
			$state  = $this->state( (string) $post->post_status );
			$title  = $this->title( $post );
			$rows[] = array(
				'id'          => (int) $post->ID,
				'title'       => '' !== $title ? $title : __( 'Untitled draft', 'whitestudio-ai-site-assistant' ),
				'kind'        => $this->kind( (string) $post->post_type ),
				'when'        => $this->when( $stamp ),
				'state'       => $state['label'],
				'tone'        => $state['tone'],
				'post_status' => (string) $post->post_status,
				'modified_at' => $stamp,
				'edit_url'    => (string) get_edit_post_link( $post->ID, 'raw' ),
			);
		}

		return $rows;
	}

	/**
	 * Durable, content-only history for the Content Studio surface.
	 *
	 * Unlike the recent-drafts list, this is ordered by when WordPress first
	 * created the saved output. A later editorial update must not make a draft
	 * look newly generated.
	 *
	 * @return array<int,array{id:int,title:string,kind:string,when:string,created_at:int,created_at_iso:string,state:string,tone:string,post_status:string,edit_url:string}>
	 */
	public function history( int $limit = 50, int $page = 1 ): array {
		$query = $this->history_query( $limit, $page, false );

		$rows = array();
		foreach ( $query->posts as $post ) {
			if ( ! $post instanceof \WP_Post ) {
				continue;
			}

			$created_at = $this->stamp( $post, 'date' );
			$state      = $this->state( (string) $post->post_status );
			$title      = $this->title( $post );
			$rows[]     = array(
				'id'             => (int) $post->ID,
				'title'          => '' !== $title ? $title : __( 'Untitled draft', 'whitestudio-ai-site-assistant' ),
				'kind'           => $this->kind( (string) $post->post_type ),
				'when'           => $this->history_when( $created_at ),
				'created_at'     => $created_at,
				'created_at_iso' => $created_at > 0 ? gmdate( 'c', $created_at ) : '',
				'state'          => $state['label'],
				'tone'           => $state['tone'],
				'post_status'    => (string) $post->post_status,
				'edit_url'       => (string) get_edit_post_link( $post->ID, 'raw' ),
			);
		}

		return $rows;
	}

	/** Number of pages history() has at this page size. */
	public function history_pages( int $limit = 50 ): int {
		return (int) $this->history_query( $limit, 1, true )->max_num_pages;
	}

	private function history_query( int $limit, int $page, bool $count ): \WP_Query {
		return new \WP_Query(
			array(
				'post_type'              => array( 'post', 'page' ),
				'post_status'            => array( 'draft', 'pending', 'future', 'private', 'publish' ),
				'posts_per_page'         => min( 100, max( 1, $limit ) ),
				'paged'                  => max( 1, $page ),
				// The ID settles ties; without it a draft could be missing from every page of the list.
				'orderby'                => array(
					'date' => 'DESC',
					'ID'   => 'DESC',
				),
				'ignore_sticky_posts'    => true,
				'no_found_rows'          => ! $count,
				'update_post_meta_cache' => false,
				'update_post_term_cache' => false,
				'meta_query'             => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- bounded list over the plugin-owned generated marker.
					array(
						'key'   => self::GENERATED_META_KEY,
						'value' => '1',
					),
				),
			)
		);
	}

	private function kind( string $post_type ): string {
		$type = get_post_type_object( $post_type );
		if ( $type instanceof \WP_Post_Type && isset( $type->labels->singular_name ) ) {
			return (string) $type->labels->singular_name;
		}

		return ucfirst( $post_type );
	}

	/** @return array{label:string,tone:string} */
	private function state( string $post_status ): array {
		switch ( $post_status ) {
			case 'publish':
				return array(
					'label' => __( 'Published by you', 'whitestudio-ai-site-assistant' ),
					'tone'  => 'ok',
				);
			case 'pending':
				return array(
					'label' => __( 'Waiting for you', 'whitestudio-ai-site-assistant' ),
					'tone'  => 'warn',
				);
			case 'future':
				return array(
					'label' => __( 'Scheduled by you', 'whitestudio-ai-site-assistant' ),
					'tone'  => 'info',
				);
			case 'private':
				return array(
					'label' => __( 'Private by you', 'whitestudio-ai-site-assistant' ),
					'tone'  => 'off',
				);
			case 'draft':
			default:
				return array(
					'label' => __( 'Draft saved', 'whitestudio-ai-site-assistant' ),
					'tone'  => 'warn',
				);
		}
	}

	private function when( int $stamp ): string {
		if ( $stamp <= 0 ) {
			return '—';
		}

		return sprintf(
			/* translators: %s: human-readable time difference, e.g. 2 minutes. */
			__( '%s ago', 'whitestudio-ai-site-assistant' ),
			human_time_diff( $stamp, time() )
		);
	}

	private function history_when( int $stamp ): string {
		if ( $stamp <= 0 ) {
			return '—';
		}

		$time_format = (string) get_option( 'time_format' );
		if ( wp_date( 'Y-m-d', $stamp ) === wp_date( 'Y-m-d' ) ) {
			return sprintf(
				/* translators: %s: localized time. */
				__( 'Today %s', 'whitestudio-ai-site-assistant' ),
				wp_date( $time_format, $stamp )
			);
		}

		return wp_date( (string) get_option( 'date_format' ) . ' ' . $time_format, $stamp );
	}

	/**
	 * The title as it was typed. get_the_title() returns HTML with typographic
	 * entities, which the CSV export would show as they are.
	 */
	private function title( \WP_Post $post ): string {
		return html_entity_decode( $post->post_title, ENT_QUOTES, 'UTF-8' );
	}

	/**
	 * WordPress leaves the GMT dates of a fresh draft at zero; the local dates are always set.
	 *
	 * @param string $field 'date' or 'modified'.
	 */
	private function stamp( \WP_Post $post, string $field ): int {
		$time = get_post_datetime( $post, $field, 'gmt' );
		if ( false === $time ) {
			$time = get_post_datetime( $post, $field, 'local' );
		}

		return false === $time ? 0 : $time->getTimestamp();
	}
}
