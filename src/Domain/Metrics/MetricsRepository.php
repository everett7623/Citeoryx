<?php
/**
 * Metrics repository.
 *
 * @package Citeoryx\Domain\Metrics
 */

namespace Citeoryx\Domain\Metrics;

use Citeoryx\Infrastructure\Cache\RestResponseCache;

/**
 * Repository for daily metrics.
 */
class MetricsRepository {

	/**
	 * Table name.
	 *
	 * @return string
	 */
	private function table(): string {
		global $wpdb;
		return $wpdb->prefix . CITEORYX_TABLE_METRICS_DAILY;
	}

	/**
	 * Query/page dimension table name.
	 *
	 * @return string
	 */
	private function query_table(): string {
		global $wpdb;
		return $wpdb->prefix . CITEORYX_TABLE_QUERY_PAGES;
	}

	/**
	 * Save daily metrics.
	 *
	 * @param int                  $content_id Content ID.
	 * @param string               $date Date.
	 * @param string               $source Source.
	 * @param array<string, mixed> $metrics Metrics.
	 * @return int
	 */
	public function save( int $content_id, string $date, string $source, array $metrics ): int {
		global $wpdb;

		$columns = array(
			'content_id'   => array( '%d', $content_id ),
			'metric_date'  => array( '%s', $date ),
			'source'       => array( '%s', $source ),
			'impressions'  => array( '%f', $metrics['impressions'] ?? null ),
			'clicks'       => array( '%f', $metrics['clicks'] ?? null ),
			'ctr'          => array( '%f', $metrics['ctr'] ?? null ),
			'position_avg' => array( '%f', $metrics['position_avg'] ?? null ),
			'sessions'     => array( '%f', $metrics['sessions'] ?? null ),
			'conversions'  => array( '%f', $metrics['conversions'] ?? null ),
			'revenue'      => array( '%f', $metrics['revenue'] ?? null ),
			'extra_json'   => array( '%s', ! empty( $metrics['extra'] ) ? wp_json_encode( $metrics['extra'] ) : null ),
		);

		$placeholders = array();
		$params       = array( $this->table() );
		foreach ( $columns as $spec ) {
			if ( null === $spec[1] ) {
				$placeholders[] = 'NULL';
			} else {
				$placeholders[] = $spec[0];
				$params[]       = $spec[1];
			}
		}

		$values_sql = implode( ', ', $placeholders );
		$sql        = "INSERT INTO %i (content_id, metric_date, source, impressions, clicks, ctr, position_avg, sessions, conversions, revenue, extra_json)
			VALUES ({$values_sql})
			ON DUPLICATE KEY UPDATE
				impressions = VALUES(impressions),
				clicks = VALUES(clicks),
				ctr = VALUES(ctr),
				position_avg = VALUES(position_avg),
				sessions = VALUES(sessions),
				conversions = VALUES(conversions),
				revenue = VALUES(revenue),
				extra_json = VALUES(extra_json)";

		// Values list uses only fixed tokens (%d/%s/%f/NULL).
		// phpcs:disable WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
		$wpdb->query( $wpdb->prepare( $sql, $params ) );
		// phpcs:enable WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
		RestResponseCache::invalidate();

		$insert_id = (int) $wpdb->insert_id;
		if ( $insert_id > 0 ) {
			return $insert_id;
		}

		return (int) $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare(
				'SELECT id FROM %i WHERE content_id = %d AND metric_date = %s AND source = %s',
				$this->table(),
				$content_id,
				$date,
				$source
			)
		);
	}

	/**
	 * Save daily query, country, and device snapshots for a content item using atomic batch upsert.
	 *
	 * @param int                              $content_id Content ID.
	 * @param string                           $source Provider source.
	 * @param string                           $period_start Start date.
	 * @param string                           $period_end End date.
	 * @param array<int, array<string, mixed>> $rows Provider rows.
	 * @return int Number of rows saved.
	 */
	public function save_query_pages( int $content_id, string $source, string $period_start, string $period_end, array $rows ): int {
		global $wpdb;

		$normalized_source = sanitize_key( $source );
		$prepared_rows     = array();
		foreach ( $rows as $row ) {
			$query = sanitize_text_field( (string) ( $row['query'] ?? '' ) );
			if ( '' === $query ) {
				continue;
			}

			$country      = strtolower( substr( sanitize_text_field( (string) ( $row['country'] ?? '' ) ), 0, 8 ) );
			$device       = strtolower( substr( sanitize_key( (string) ( $row['device'] ?? '' ) ), 0, 20 ) );
			$impressions  = (float) ( $row['impressions'] ?? 0 );
			$clicks       = (float) ( $row['clicks'] ?? 0 );
			$raw_position = $row['position'] ?? $row['position_avg'] ?? null;
			$position     = is_numeric( $raw_position ) && (float) $raw_position > 0 ? (float) $raw_position : null;

			$prepared_rows[] = array(
				'content_id'   => $content_id,
				'source'       => $normalized_source,
				'query_text'   => $this->truncate_text( $query, 500 ),
				'query_hash'   => $this->query_hash( $query ),
				'country_code' => $country,
				'device'       => $device,
				'period_start' => $period_start,
				'period_end'   => $period_end,
				'impressions'  => $impressions,
				'clicks'       => $clicks,
				'ctr'          => $impressions > 0 ? $clicks / $impressions : 0.0,
				'position_avg' => $position,
			);
		}

		if ( empty( $prepared_rows ) ) {
			return 0;
		}

		$saved = 0;
		foreach ( array_chunk( $prepared_rows, 100 ) as $chunk ) {
			$row_sql = array();
			$params  = array( $this->query_table() );
			foreach ( $chunk as $item ) {
				$pos_token = null === $item['position_avg'] ? 'NULL' : '%f';
				$row_sql[] = "(%d, %s, %s, %s, %s, %s, %s, %s, %f, %f, %f, {$pos_token})";
				$params[]  = $item['content_id'];
				$params[]  = $item['source'];
				$params[]  = $item['query_text'];
				$params[]  = $item['query_hash'];
				$params[]  = $item['country_code'];
				$params[]  = $item['device'];
				$params[]  = $item['period_start'];
				$params[]  = $item['period_end'];
				$params[]  = $item['impressions'];
				$params[]  = $item['clicks'];
				$params[]  = $item['ctr'];
				if ( null !== $item['position_avg'] ) {
					$params[] = $item['position_avg'];
				}
			}

			$values_sql = implode( ', ', $row_sql );
			$sql        = "INSERT INTO %i (content_id, source, query_text, query_hash, country_code, device, period_start, period_end, impressions, clicks, ctr, position_avg)
				VALUES {$values_sql}
				ON DUPLICATE KEY UPDATE
					query_text = VALUES(query_text),
					impressions = VALUES(impressions),
					clicks = VALUES(clicks),
					ctr = VALUES(ctr),
					position_avg = VALUES(position_avg)";

			// Chunked upsert uses fixed placeholders (%d/%s/%f/NULL).
			// phpcs:disable WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
			$result = $wpdb->query( $wpdb->prepare( $sql, $params ) );
			// phpcs:enable WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
			if ( false !== $result ) {
				$saved += count( $chunk );
			}
		}

		if ( $saved > 0 ) {
			RestResponseCache::invalidate();
		}

		return $saved;
	}

	/**
	 * Delete daily metrics and query snapshots belonging to a content item.
	 *
	 * @param int $content_id Content ID.
	 * @return void
	 */
	public function delete_by_content( int $content_id ): void {
		global $wpdb;

		$deleted_daily = $wpdb->delete( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$this->table(),
			array( 'content_id' => $content_id ),
			array( '%d' )
		);
		$deleted_query = $wpdb->delete( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$this->query_table(),
			array( 'content_id' => $content_id ),
			array( '%d' )
		);

		if ( ( false !== $deleted_daily && $deleted_daily > 0 ) || ( false !== $deleted_query && $deleted_query > 0 ) ) {
			RestResponseCache::invalidate();
		}
	}

	/**
	 * Get latest metrics for content.
	 *
	 * @param int    $content_id Content ID.
	 * @param string $source Source.
	 * @param int    $days Number of days.
	 * @return array<int, array<string, mixed>>
	 */
	public function get_recent( int $content_id, string $source, int $days = 28 ): array {
		global $wpdb;

		$cutoff = $this->utc_window_start( $days );
		$rows   = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare(
				'SELECT * FROM %i WHERE content_id = %d AND source = %s AND metric_date >= %s ORDER BY metric_date DESC',
				$this->table(),
				$content_id,
				$source,
				$cutoff
			),
			ARRAY_A
		);

		return $rows ?: array();
	}

	/**
	 * Aggregate metrics over period.
	 *
	 * @param int    $content_id Content ID.
	 * @param string $source Source.
	 * @param int    $days Days.
	 * @return array<string, float|null>
	 */
	public function aggregate( int $content_id, string $source, int $days = 28 ): array {
		global $wpdb;

		$cutoff = $this->utc_window_start( $days );
		$row    = $wpdb->get_row( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare(
				'SELECT SUM(impressions) AS impressions, SUM(clicks) AS clicks, SUM(position_avg * impressions) AS position_weight FROM %i WHERE content_id = %d AND source = %s AND metric_date >= %s',
				$this->table(),
				$content_id,
				$source,
				$cutoff
			),
			ARRAY_A
		);

		$aggregate                 = $this->normalize_aggregate( is_array( $row ) ? $row : array() );
		$impressions               = (float) ( $row['impressions'] ?? 0 );
		$aggregate['position_avg'] = $impressions > 0 && isset( $row['position_weight'] )
			? (float) $row['position_weight'] / $impressions
			: null;

		return $aggregate;
	}

	/**
	 * Aggregate recent search performance across all connected sources for scoring.
	 *
	 * @param int $content_id Content ID.
	 * @param int $days       Lookback window in days.
	 * @return array{has_data: bool, impressions: float, clicks: float, days_with_data: int}|null
	 */
	public function aggregate_recent_all_sources( int $content_id, int $days = 28 ): ?array {
		global $wpdb;

		if ( $content_id <= 0 ) {
			return null;
		}

		$cutoff = $this->utc_window_start( $days );
		$row    = $wpdb->get_row( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare(
				'SELECT SUM(impressions) AS impressions, SUM(clicks) AS clicks, COUNT(DISTINCT metric_date) AS days_with_data FROM %i WHERE content_id = %d AND metric_date >= %s',
				$this->table(),
				$content_id,
				$cutoff
			),
			ARRAY_A
		);

		$days_with_data = (int) ( $row['days_with_data'] ?? 0 );
		if ( $days_with_data <= 0 ) {
			return null;
		}

		return array(
			'has_data'       => true,
			'impressions'    => (float) ( $row['impressions'] ?? 0 ),
			'clicks'         => (float) ( $row['clicks'] ?? 0 ),
			'days_with_data' => $days_with_data,
		);
	}

	/**
	 * Aggregate a content item's performance over a fixed date range, separately
	 * for each imported search provider.
	 *
	 * @param int    $content_id Content ID.
	 * @param string $start_date Inclusive ISO date.
	 * @param string $end_date Inclusive ISO date.
	 * @return array<string, array<string, float|int|string|null>>
	 */
	public function aggregate_by_source_between( int $content_id, string $start_date, string $end_date ): array {
		global $wpdb;

		$rows = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare(
				'SELECT source, SUM(impressions) AS impressions, SUM(clicks) AS clicks, SUM(position_avg * impressions) AS position_weight, COUNT(DISTINCT metric_date) AS days_with_data, MIN(metric_date) AS first_metric_date, MAX(metric_date) AS last_metric_date FROM %i WHERE content_id = %d AND metric_date BETWEEN %s AND %s GROUP BY source ORDER BY source ASC',
				$this->table(),
				$content_id,
				$start_date,
				$end_date
			),
			ARRAY_A
		);

		$aggregates = array();
		foreach ( $rows ?: array() as $row ) {
			$aggregate                             = $this->normalize_aggregate( $row );
			$impressions                           = (float) ( $row['impressions'] ?? 0 );
			$aggregate['position_avg']             = $impressions > 0
				? (float) ( $row['position_weight'] ?? 0 ) / $impressions
				: null;
			$aggregate['days_with_data']           = (int) ( $row['days_with_data'] ?? 0 );
			$aggregate['first_metric_date']        = $row['first_metric_date'] ?: null;
			$aggregate['last_metric_date']         = $row['last_metric_date'] ?: null;
			$aggregates[ (string) $row['source'] ] = $aggregate;
		}

		return $aggregates;
	}

	public function aggregate_site( int $days = 28 ): array {
		global $wpdb;

		$cutoff = $this->utc_window_start( $days );
		$row    = $wpdb->get_row( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare(
				'SELECT SUM(impressions) AS impressions, SUM(clicks) AS clicks, SUM(position_avg * impressions) AS position_weight, MAX(metric_date) AS last_imported_date FROM %i WHERE metric_date >= %s',
				$this->table(),
				$cutoff
			),
			ARRAY_A
		);

		$aggregate                       = $this->normalize_aggregate( is_array( $row ) ? $row : array() );
		$aggregate['position_avg']       = (float) ( $row['impressions'] ?? 0 ) > 0
			? (float) $row['position_weight'] / (float) $row['impressions']
			: null;
		$aggregate['last_imported_date'] = $row['last_imported_date'] ?? null;
		$aggregate['history']            = $this->get_site_history( $days );
		$aggregate['dimensions']         = $this->aggregate_query_dimensions( $days );
		return $aggregate;
	}

	/**
	 * Return daily site-level search performance history.
	 *
	 * @param int $days Days.
	 * @return array<int, array<string, mixed>>
	 */
	public function get_site_history( int $days = 28 ): array {
		global $wpdb;

		$cutoff = $this->utc_window_start( $days );
		$rows   = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare(
				'SELECT metric_date, SUM(impressions) AS impressions, SUM(clicks) AS clicks, SUM(position_avg * impressions) AS position_weight FROM %i WHERE metric_date >= %s GROUP BY metric_date ORDER BY metric_date ASC',
				$this->table(),
				$cutoff
			),
			ARRAY_A
		);

		return array_map(
			function ( array $row ): array {
				$normalized                 = $this->normalize_aggregate( $row );
				$normalized['metric_date']  = (string) $row['metric_date'];
				$normalized['position_avg'] = (float) $row['impressions'] > 0
					? (float) $row['position_weight'] / (float) $row['impressions']
					: null;
				return $normalized;
			},
			$rows ?: array()
		);
	}

	/**
	 * Aggregate query, country, and device snapshots over a period using dedicated SQL groupings.
	 *
	 * @param int $days Days.
	 * @return array<string, array<int, array<string, mixed>>>
	 */
	public function aggregate_query_dimensions( int $days = 28 ): array {
		global $wpdb;

		$cutoff = $this->utc_window_start( $days );

		$query_rows = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare(
				'SELECT source, MAX(query_text) AS label, SUM(impressions) AS impressions, SUM(clicks) AS clicks, SUM(CASE WHEN position_avg IS NOT NULL AND position_avg > 0 THEN position_avg * impressions ELSE 0 END) AS position_weight, SUM(CASE WHEN position_avg IS NOT NULL AND position_avg > 0 THEN impressions ELSE 0 END) AS position_impressions FROM %i WHERE period_end >= %s GROUP BY source, query_hash ORDER BY impressions DESC LIMIT 20',
				$this->query_table(),
				$cutoff
			),
			ARRAY_A
		);

		$country_rows = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare(
				"SELECT UPPER(country_code) AS label, SUM(impressions) AS impressions, SUM(clicks) AS clicks, SUM(CASE WHEN position_avg IS NOT NULL AND position_avg > 0 THEN position_avg * impressions ELSE 0 END) AS position_weight, SUM(CASE WHEN position_avg IS NOT NULL AND position_avg > 0 THEN impressions ELSE 0 END) AS position_impressions FROM %i WHERE period_end >= %s AND country_code <> '' GROUP BY country_code ORDER BY impressions DESC LIMIT 20",
				$this->query_table(),
				$cutoff
			),
			ARRAY_A
		);

		$device_rows = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare(
				"SELECT device AS label, SUM(impressions) AS impressions, SUM(clicks) AS clicks, SUM(CASE WHEN position_avg IS NOT NULL AND position_avg > 0 THEN position_avg * impressions ELSE 0 END) AS position_weight, SUM(CASE WHEN position_avg IS NOT NULL AND position_avg > 0 THEN impressions ELSE 0 END) AS position_impressions FROM %i WHERE period_end >= %s AND device <> '' GROUP BY device ORDER BY impressions DESC LIMIT 20",
				$this->query_table(),
				$cutoff
			),
			ARRAY_A
		);

		return array(
			'queries'   => $this->format_dimension_rows( $query_rows ?: array(), true ),
			'countries' => $this->format_dimension_rows( $country_rows ?: array(), false ),
			'devices'   => $this->format_dimension_rows( $device_rows ?: array(), false ),
		);
	}

	/**
	 * Compute the UTC inclusive start date for a lookback window.
	 *
	 * @param int $days Number of days.
	 * @return string
	 */
	private function utc_window_start( int $days ): string {
		$days = max( 1, $days );
		return gmdate( 'Y-m-d', time() - ( DAY_IN_SECONDS * ( $days - 1 ) ) );
	}

	/**
	 * Format SQL-aggregated dimension rows into the API contract.
	 *
	 * @param array<int, array<string, mixed>> $rows           SQL rows.
	 * @param bool                             $include_source Whether to attach provider source.
	 * @return array<int, array<string, mixed>>
	 */
	private function format_dimension_rows( array $rows, bool $include_source ): array {
		return array_map(
			static function ( array $row ) use ( $include_source ): array {
				$impressions          = (float) ( $row['impressions'] ?? 0 );
				$clicks               = (float) ( $row['clicks'] ?? 0 );
				$position_impressions = (float) ( $row['position_impressions'] ?? 0 );
				$item                 = array(
					'label'        => (string) ( $row['label'] ?? '' ),
					'impressions'  => $impressions,
					'clicks'       => $clicks,
					'ctr'          => $impressions > 0 ? $clicks / $impressions : 0.0,
					'position_avg' => $position_impressions > 0
						? (float) ( $row['position_weight'] ?? 0 ) / $position_impressions
						: null,
				);
				if ( $include_source ) {
					$item['source'] = (string) ( $row['source'] ?? '' );
				}
				return $item;
			},
			$rows
		);
	}

	private function normalize_aggregate( array $row ): array {
		$impressions = null !== ( $row['impressions'] ?? null ) ? (float) $row['impressions'] : null;
		$clicks      = null !== ( $row['clicks'] ?? null ) ? (float) $row['clicks'] : null;

		return array(
			'impressions'  => $impressions,
			'clicks'       => $clicks,
			'ctr'          => null !== $impressions && $impressions > 0 && null !== $clicks ? $clicks / $impressions : null,
			'position_avg' => null !== ( $row['position_avg'] ?? null ) ? (float) $row['position_avg'] : null,
		);
	}

	/**
	 * Create a stable query hash while preserving the original display text.
	 *
	 * @param string $query Query text.
	 * @return string
	 */
	private function query_hash( string $query ): string {
		$normalized = function_exists( 'mb_strtolower' ) ? mb_strtolower( $query ) : strtolower( $query );
		return md5( trim( $normalized ) );
	}

	/**
	 * Truncate text without splitting multibyte query characters.
	 *
	 * @param string $value Text value.
	 * @param int    $length Maximum character count.
	 * @return string
	 */
	private function truncate_text( string $value, int $length ): string {
		return function_exists( 'mb_substr' ) ? mb_substr( $value, 0, $length ) : substr( $value, 0, $length );
	}
}
