<?php
/**
 * Content repository.
 *
 * @package Citeoryx\Domain\Content
 */

namespace Citeoryx\Domain\Content;

use Citeoryx\Infrastructure\Cache\RestResponseCache;

/**
 * Repository for content items.
 */
class ContentRepository {

	/**
	 * 按不可变 ID 游标读取固定时间窗口内修改的文章。
	 *
	 * @param array<string> $post_types 内容类型。
	 * @param string        $since 窗口起点（站点时间，包含）。
	 * @param string        $until 窗口终点（站点时间，包含）。
	 * @param int           $after_id 已处理的文章 ID。
	 * @return array<int>
	 */
	public function modified_post_ids( array $post_types, string $since, string $until, int $after_id = 0 ): array {
		global $wpdb;
		if ( empty( $post_types ) ) {
			return array();
		}

		$placeholders = implode( ', ', array_fill( 0, count( $post_types ), '%s' ) );
		// 占位符数量来自内容类型列表，值全部通过 prepare 绑定。
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
		$ids = $wpdb->get_col( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare(
				"SELECT ID FROM %i WHERE ID > %d AND post_modified >= %s AND post_modified <= %s
				AND post_status IN ('publish', 'future', 'draft', 'private')
				AND post_type IN ({$placeholders}) ORDER BY ID ASC LIMIT 100",
				...array_merge( array( $wpdb->posts, max( 0, $after_id ), $since, $until ), $post_types )
			)
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber

		return array_map( 'intval', $ids ?: array() );
	}

	/**
	 * Fetch scannable post IDs after an immutable ID cursor.
	 *
	 * @param array<string> $post_types     Post types.
	 * @param int           $after_id       Exclusive post ID cursor.
	 * @param int           $limit          Maximum batch size.
	 * @param string|null   $modified_after Optional inclusive modified timestamp.
	 * @return array<int>
	 */
	public function scan_post_ids_after( array $post_types, int $after_id = 0, int $limit = 50, ?string $modified_after = null ): array {
		global $wpdb;

		if ( empty( $post_types ) ) {
			return array();
		}

		$limit        = max( 1, min( 100, $limit ) );
		$placeholders = implode( ', ', array_fill( 0, count( $post_types ), '%s' ) );
		$args         = array( $wpdb->posts, max( 0, $after_id ) );
		$where_extra  = '';

		if ( null !== $modified_after && '' !== $modified_after ) {
			$where_extra = ' AND post_modified >= %s';
			$args[]      = $modified_after;
		}

		$args = array_merge( $args, array_values( $post_types ), array( $limit ) );

		// Placeholder count matches the validated post-type list; all values are bound via prepare.
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
		$ids = $wpdb->get_col( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare(
				"SELECT ID FROM %i WHERE ID > %d{$where_extra}
				AND post_status IN ('publish', 'future', 'draft', 'private')
				AND post_type IN ({$placeholders}) ORDER BY ID ASC LIMIT %d",
				...$args
			)
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber

		return array_map( 'intval', $ids ?: array() );
	}

	/**
	 * Get table name.
	 *
	 * @return string
	 */
	private function table(): string {
		global $wpdb;
		return $wpdb->prefix . CITEORYX_TABLE_CONTENT_ITEMS;
	}

	/**
	 * Find by ID.
	 *
	 * @param int $id Content item ID.
	 * @return ContentItem|null
	 */
	public function find( int $id ): ?ContentItem {
		global $wpdb;

		$row = $wpdb->get_row( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare(
				'SELECT * FROM %i WHERE id = %d',
				$this->table(),
				$id
			)
		);

		if ( ! $row ) {
			return null;
		}

		return ContentItem::from_row( $row );
	}

	/**
	 * Find by object type and ID.
	 *
	 * @param string $object_type Object type.
	 * @param int    $object_id Object ID.
	 * @return ContentItem|null
	 */
	public function find_by_object( string $object_type, int $object_id ): ?ContentItem {
		global $wpdb;

		$row = $wpdb->get_row( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare(
				'SELECT * FROM %i WHERE object_type = %s AND object_id = %d',
				$this->table(),
				$object_type,
				$object_id
			)
		);

		if ( ! $row ) {
			return null;
		}

		return ContentItem::from_row( $row );
	}

	/**
	 * Find by URL hash.
	 *
	 * @param string $url_hash URL hash.
	 * @return ContentItem|null
	 */
	public function find_by_url_hash( string $url_hash ): ?ContentItem {
		global $wpdb;

		$row = $wpdb->get_row( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare(
				'SELECT * FROM %i WHERE url_hash = %s',
				$this->table(),
				$url_hash
			)
		);

		if ( ! $row ) {
			return null;
		}

		return ContentItem::from_row( $row );
	}

	/**
	 * Save content item.
	 *
	 * @param ContentItem $item Content item.
	 * @return int Insert or updated ID.
	 */
	public function save( ContentItem $item ): int {
		global $wpdb;

		$now = current_time( 'mysql' );

		$data = array(
			'object_id'          => $item->object_id,
			'object_type'        => $item->object_type,
			'post_type'          => $item->post_type,
			'canonical_url'      => $item->canonical_url,
			'url_hash'           => $item->url_hash,
			'language_code'      => $item->language_code,
			'status'             => $item->status,
			'health_score'       => $item->health_score,
			'health_confidence'  => $item->health_confidence,
			'ai_readiness_score' => $item->ai_readiness_score,
			'content_hash'       => $item->content_hash,
			'published_at'       => $item->published_at,
			'modified_at'        => $item->modified_at,
			'last_scanned_at'    => $item->last_scanned_at,
			'last_reviewed_at'   => $item->last_reviewed_at,
			'assigned_user_id'   => $item->assigned_user_id,
			'metadata_json'      => $item->metadata ? wp_json_encode( $item->metadata ) : null,
			'updated_at'         => $now,
		);

		if ( $item->id ) {
			$wpdb->update( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				$this->table(),
				$data,
				array( 'id' => $item->id ),
				array( '%d', '%s', '%s', '%s', '%s', '%s', '%s', '%f', '%s', '%f', '%s', '%s', '%s', '%s', '%s', '%d', '%s', '%s' ),
				array( '%d' )
			);
			RestResponseCache::invalidate();
			return $item->id;
		}

		$data['created_at'] = $now;
		$inserted           = $wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$this->table(),
			$data,
			array( '%d', '%s', '%s', '%s', '%s', '%s', '%s', '%f', '%s', '%f', '%s', '%s', '%s', '%s', '%s', '%d', '%s', '%s', '%s' )
		);
		RestResponseCache::invalidate();

		$insert_id = (int) $wpdb->insert_id;
		if ( false !== $inserted && $insert_id > 0 ) {
			return $insert_id;
		}

		// Handle concurrent unique-key race on url_hash by returning the persisted record ID.
		if ( '' !== $item->url_hash ) {
			$existing = $this->find_by_url_hash( $item->url_hash );
			if ( $existing && $existing->id ) {
				return (int) $existing->id;
			}
		}

		return 0;
	}

	/**
	 * Delete a content item by ID.
	 *
	 * @param int $id Content item ID.
	 * @return bool
	 */
	public function delete( int $id ): bool {
		global $wpdb;

		$deleted = $wpdb->delete( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$this->table(),
			array( 'id' => $id ),
			array( '%d' )
		);

		if ( false !== $deleted && $deleted > 0 ) {
			RestResponseCache::invalidate();
			return true;
		}

		return false;
	}

	/**
	 * List content items with pagination.
	 *
	 * @param array<string, mixed> $filters Filters.
	 * @param int                  $page Page number.
	 * @param int                  $per_page Items per page.
	 * @return array{items: array<ContentItem>, total: int}
	 */
	public function list( array $filters = array(), int $page = 1, int $per_page = 20 ): array {
		global $wpdb;

		$page     = max( 1, $page );
		$per_page = max( 1, min( 100, $per_page ) );
		$from     = $this->table() . ' AS content';
		$where    = array( '1=1' );
		$args     = array();

		if ( array_key_exists( 'author_id', $filters ) ) {
			$from   .= " INNER JOIN {$wpdb->posts} AS posts ON posts.ID = content.object_id AND content.object_type = 'post'";
			$where[] = 'posts.post_author = %d';
			$args[]  = max( 0, (int) $filters['author_id'] );
		}

		if ( ! empty( $filters['status'] ) ) {
			$where[] = 'content.status = %s';
			$args[]  = $filters['status'];
		}
		if ( ! empty( $filters['post_type'] ) ) {
			$where[] = 'content.post_type = %s';
			$args[]  = $filters['post_type'];
		}
		if ( isset( $filters['object_type'] ) ) {
			$where[] = 'content.object_type = %s';
			$args[]  = $filters['object_type'];
		}
		if ( ! empty( $filters['search'] ) ) {
			$where[] = 'content.canonical_url LIKE %s';
			$args[]  = '%' . $wpdb->esc_like( $filters['search'] ) . '%';
		}

		$where_sql = implode( ' AND ', $where );
		$offset    = ( $page - 1 ) * $per_page;

		// Query fragments contain only internal table names and fixed filter clauses.
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
		$count_sql = "SELECT COUNT(*) FROM {$from} WHERE {$where_sql}";
		if ( ! empty( $args ) ) {
			$count_sql = $wpdb->prepare( $count_sql, ...$args );
		}
		$total = (int) $wpdb->get_var( $count_sql ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery

		$rows = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare(
				"SELECT content.* FROM {$from} WHERE {$where_sql} ORDER BY content.updated_at DESC LIMIT %d OFFSET %d",
				...array_merge( $args, array( $per_page, $offset ) )
			)
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber

		$items = array();
		foreach ( $rows as $row ) {
			$items[] = ContentItem::from_row( $row );
		}

		return array(
			'items' => $items,
			'total' => $total,
		);
	}

	/**
	 * List content in stable ID order for background processing.
	 *
	 * @param int $after_id Exclusive cursor.
	 * @param int $limit Batch size.
	 * @return array<ContentItem>
	 */
	public function list_after_id( int $after_id = 0, int $limit = 100 ): array {
		global $wpdb;

		$rows = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare(
				'SELECT * FROM %i WHERE id > %d ORDER BY id ASC LIMIT %d',
				$this->table(),
				max( 0, $after_id ),
				max( 1, min( 100, $limit ) )
			)
		);

		return array_map( static fn ( $row ) => ContentItem::from_row( $row ), $rows ?: array() );
	}

	/**
	 * List recently indexed public posts that may receive an internal link.
	 *
	 * @param int $exclude_id Content item ID to exclude.
	 * @param int $limit      Maximum candidate count.
	 * @return array<ContentItem>
	 */
	public function list_public_link_candidates( int $exclude_id, int $limit = 200 ): array {
		global $wpdb;

		$rows = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare(
				"SELECT content.* FROM %i content
				INNER JOIN %i posts ON posts.ID = content.object_id AND content.object_type = 'post'
				WHERE content.id != %d AND posts.post_status = 'publish' AND posts.post_password = ''
				ORDER BY content.updated_at DESC LIMIT %d",
				$this->table(),
				$wpdb->posts,
				max( 0, $exclude_id ),
				max( 1, min( 200, $limit ) )
			)
		);

		return array_map( static fn ( $row ) => ContentItem::from_row( $row ), $rows ?: array() );
	}

	/**
	 * Get count by status.
	 *
	 * @return array<string, int>
	 */
	public function count_by_status(): array {
		global $wpdb;

		$results = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare( 'SELECT status, COUNT(*) as count FROM %i GROUP BY status', $this->table() ),
			ARRAY_A
		);

		$counts = array();
		foreach ( $results as $result ) {
			$counts[ $result['status'] ] = (int) $result['count'];
		}

		return $counts;
	}

	/**
	 * Get aggregate content scores for reporting.
	 *
	 * @return array{total:int,average_health_score:float|null,average_ai_readiness_score:float|null,last_scanned_at:string|null}
	 */
	public function report_summary(): array {
		global $wpdb;

		$row = $wpdb->get_row( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare( 'SELECT COUNT(*) AS total, AVG(health_score) AS average_health_score, AVG(ai_readiness_score) AS average_ai_readiness_score, MAX(last_scanned_at) AS last_scanned_at FROM %i', $this->table() ),
			ARRAY_A
		);

		return array(
			'total'                      => (int) ( $row['total'] ?? 0 ),
			'average_health_score'       => isset( $row['average_health_score'] ) && null !== $row['average_health_score'] ? round( (float) $row['average_health_score'], 2 ) : null,
			'average_ai_readiness_score' => isset( $row['average_ai_readiness_score'] ) && null !== $row['average_ai_readiness_score'] ? round( (float) $row['average_ai_readiness_score'], 2 ) : null,
			'last_scanned_at'            => $row['last_scanned_at'] ?? null,
		);
	}
}
