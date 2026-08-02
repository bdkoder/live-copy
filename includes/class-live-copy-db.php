<?php
/**
 * Database handler — custom history table.
 *
 * @package ElementorLiveCopy
 */

namespace ElementorLiveCopy;

class Live_Copy_DB {

	const TABLE_VERSION     = '1.0';
	const TABLE_VERSION_OPT = 'live_copy_table_version';
	const RETENTION_DAYS    = 180;
	const CRON_HOOK         = 'live_copy_prune_history';

	/** Follow-up hook: prune reschedules itself here while a large backlog drains. */
	const CRON_CONTINUE_HOOK = 'live_copy_prune_history_continue';

	/** Max rows deleted per prune pass, so one cron run never locks the table. */
	const PRUNE_BATCH = 5000;

	/** Max rows accepted in a single /import request. The client chunks larger files. */
	const IMPORT_MAX_ROWS = 2000;

	/** Rows per multi-value INSERT statement while importing. */
	const IMPORT_INSERT_CHUNK = 250;

	public static function get_table_name() {
		global $wpdb;
		return $wpdb->prefix . 'live_copy_history';
	}

	public static function create_table() {
		global $wpdb;
		$table   = self::get_table_name();
		$charset = $wpdb->get_charset_collate();

		$sql = "CREATE TABLE {$table} (
			id bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT,
			page_id bigint(20) UNSIGNED NOT NULL DEFAULT 0,
			page_slug varchar(200) NOT NULL DEFAULT '',
			section_id varchar(100) NOT NULL DEFAULT '',
			action_type varchar(20) NOT NULL DEFAULT 'copy',
			user_id bigint(20) UNSIGNED DEFAULT NULL,
			ip_address varchar(45) DEFAULT NULL,
			created_at datetime NOT NULL,
			PRIMARY KEY  (id),
			KEY idx_page_id (page_id),
			KEY idx_action_type (action_type),
			KEY idx_created_at (created_at)
		) {$charset};";

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		dbDelta( $sql );

		update_option( self::TABLE_VERSION_OPT, self::TABLE_VERSION );
	}

	public static function maybe_upgrade() {
		if ( get_option( self::TABLE_VERSION_OPT ) !== self::TABLE_VERSION ) {
			self::create_table();
		}

		// Ensure the pruning cron exists on every site (covers multisite subsites,
		// where the activation hook only scheduled the activating site).
		if ( ! wp_next_scheduled( self::CRON_HOOK ) ) {
			wp_schedule_event( time(), 'daily', self::CRON_HOOK );
		}
	}

	/**
	 * Log a copy or download action.
	 *
	 * @param int    $page_id     WP post ID.
	 * @param string $page_slug   Post slug.
	 * @param string $section_id  Elementor element ID.
	 * @param string $action_type 'copy' or 'download'.
	 */
	public static function log( $page_id, $page_slug, $section_id, $action_type ) {
		global $wpdb;

		$wpdb->insert(
			self::get_table_name(),
			[
				'page_id'     => absint( $page_id ),
				'page_slug'   => sanitize_text_field( $page_slug ),
				'section_id'  => sanitize_text_field( $section_id ),
				'action_type' => in_array( $action_type, [ 'copy', 'download' ], true ) ? $action_type : 'copy',
				'user_id'     => get_current_user_id() ?: null,
				'ip_address'  => self::get_ip(),
				'created_at'  => current_time( 'mysql', true ),
			],
			[ '%d', '%s', '%s', '%s', '%d', '%s', '%s' ]
		);
	}

	private static function get_ip() {
		$mode = Live_Copy_Settings::get_all()['ip_logging'];

		if ( 'none' === $mode ) {
			return '';
		}

		// REMOTE_ADDR is the only trustworthy source without a reverse-proxy allowlist.
		$ip = isset( $_SERVER['REMOTE_ADDR'] )
			? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) )
			: '';

		// GDPR-friendly default: mask the host portion (last IPv4 octet / IPv6 tail).
		if ( 'anonymized' === $mode && $ip && function_exists( 'wp_privacy_anonymize_ip' ) ) {
			$ip = wp_privacy_anonymize_ip( $ip );
		}

		return $ip;
	}

	/**
	 * Aggregate stats for the reporting dashboard.
	 *
	 * @param int $days Look-back window in days. 0 = all time.
	 * @return array
	 */
	public static function get_stats( $days = 30 ) {
		global $wpdb;
		$table = self::get_table_name();
		// 0 (or negative) = all time → epoch start captures every row.
		$since = $days > 0
			? gmdate( 'Y-m-d H:i:s', strtotime( "-{$days} days" ) )
			: '1970-01-01 00:00:00';

		$totals = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT action_type, COUNT(*) as total FROM `{$table}` WHERE created_at >= %s GROUP BY action_type",
				$since
			),
			ARRAY_A
		);

		$top_pages = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT page_id, page_slug, COUNT(*) as total
				 FROM `{$table}`
				 WHERE created_at >= %s
				 GROUP BY page_id, page_slug
				 ORDER BY total DESC
				 LIMIT 10",
				$since
			),
			ARRAY_A
		);

		$top_sections = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT section_id, page_id, page_slug, COUNT(*) as total
				 FROM `{$table}`
				 WHERE created_at >= %s
				 GROUP BY section_id, page_id, page_slug
				 ORDER BY total DESC
				 LIMIT 10",
				$since
			),
			ARRAY_A
		);

		// Daily activity is ALWAYS the last 30 days (independent of $days) and
		// zero-filled, so the chart has a fixed, gap-free x-axis and never scrolls.
		//
		// Days are bucketed in SITE time, not UTC. created_at is stored UTC, so
		// grouping on it raw put everything before the UTC/local offset onto the
		// previous day's bar (6 hours' worth on a UTC+6 site). The offset is added
		// in SQL rather than via CONVERT_TZ, which needs MySQL timezone tables that
		// most shared hosts never load. A DST change inside the window can shift one
		// boundary by an hour — acceptable for a 30-day overview.
		$site_tz     = wp_timezone();
		$offset      = $site_tz->getOffset( new \DateTimeImmutable( 'now', new \DateTimeZone( 'UTC' ) ) );
		$local_today = ( new \DateTimeImmutable( 'now', $site_tz ) )->setTime( 0, 0 );
		$daily_since = $local_today->modify( '-29 days' )
			->setTimezone( new \DateTimeZone( 'UTC' ) )
			->format( 'Y-m-d H:i:s' );

		$daily_raw = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT DATE(created_at + INTERVAL %d SECOND) as date, action_type, COUNT(*) as total
				 FROM `{$table}`
				 WHERE created_at >= %s
				 GROUP BY DATE(created_at + INTERVAL %d SECOND), action_type",
				$offset,
				$daily_since,
				$offset
			),
			ARRAY_A
		);

		$daily_map = [];
		foreach ( $daily_raw as $r ) {
			$daily_map[ $r['date'] ][ $r['action_type'] ] = (int) $r['total'];
		}

		$daily = [];
		for ( $i = 29; $i >= 0; $i-- ) {
			// Same site-time calendar the SQL bucketed on, so labels line up.
			$d       = $local_today->modify( "-{$i} days" )->format( 'Y-m-d' );
			$daily[] = [
				'date'     => $d,
				'copy'     => isset( $daily_map[ $d ]['copy'] ) ? $daily_map[ $d ]['copy'] : 0,
				'download' => isset( $daily_map[ $d ]['download'] ) ? $daily_map[ $d ]['download'] : 0,
			];
		}

		// Unique page / section counts
		$unique_pages = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(DISTINCT page_id) FROM `{$table}` WHERE created_at >= %s",
				$since
			)
		);

		$unique_sections = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(DISTINCT section_id) FROM `{$table}` WHERE created_at >= %s",
				$since
			)
		);

		// Enrich page rows with live permalink + title (derived, never stored stale).
		$top_pages    = array_map( [ __CLASS__, 'add_page_links' ], $top_pages );
		$top_sections = array_map( [ __CLASS__, 'add_page_links' ], $top_sections );

		return compact( 'totals', 'top_pages', 'top_sections', 'daily', 'unique_pages', 'unique_sections' );
	}

	/**
	 * Attach current page_url + page_title to a stats row using its page_id.
	 * URLs are derived at read time so slug/permalink edits stay accurate;
	 * deleted pages resolve to an empty url (rendered non-clickable).
	 *
	 * @param array $row Stats row containing page_id.
	 * @return array
	 */
	private static function add_page_links( $row ) {
		$page_id           = isset( $row['page_id'] ) ? absint( $row['page_id'] ) : 0;
		$permalink         = $page_id ? get_permalink( $page_id ) : false;
		$row['page_url']   = $permalink ? $permalink : '';
		$row['page_title'] = $page_id ? get_the_title( $page_id ) : '';
		return $row;
	}

	/**
	 * Delete history rows older than the retention window. Wired to a daily cron.
	 *
	 * Deletes in batches: an unbounded DELETE on a site with a large backlog (first
	 * run after an upgrade, or a busy site) can lock the table for a long time. When
	 * a batch comes back full there is more to remove, so a one-off follow-up event
	 * is scheduled to continue shortly instead.
	 *
	 * @param int $days Retention window in days.
	 * @return int Rows deleted in this pass.
	 */
	public static function prune( $days = self::RETENTION_DAYS ) {
		global $wpdb;
		$table  = self::get_table_name();
		$cutoff = gmdate( 'Y-m-d H:i:s', strtotime( '-' . absint( $days ) . ' days' ) );

		/**
		 * Rows removed per prune pass.
		 *
		 * @param int $batch Default 5000.
		 */
		$batch = max( 1, (int) apply_filters( 'live_copy_prune_batch', self::PRUNE_BATCH ) );

		$deleted = (int) $wpdb->query(
			$wpdb->prepare( "DELETE FROM `{$table}` WHERE created_at < %s LIMIT %d", $cutoff, $batch )
		);

		// A full batch means rows are probably still left — come back for them.
		// A dedicated hook is used so this never collides with the daily event.
		if ( $deleted >= $batch && ! wp_next_scheduled( self::CRON_CONTINUE_HOOK ) ) {
			wp_schedule_single_event( time() + MINUTE_IN_SECONDS, self::CRON_CONTINUE_HOOK );
		}

		return $deleted;
	}

	/** Delete all history rows (Reports → Clear data). Returns rows removed. */
	public static function clear_all() {
		global $wpdb;
		$table = self::get_table_name();
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery
		return (int) $wpdb->query( "DELETE FROM `{$table}`" );
	}

	/**
	 * Rows for CSV export, newest first, capped.
	 *
	 * @param int $limit Max rows (1–50000).
	 * @return array
	 */
	public static function get_all_rows( $limit = 5000 ) {
		global $wpdb;
		$table = self::get_table_name();
		$limit = max( 1, min( (int) $limit, 50000 ) );

		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery
		return $wpdb->get_results(
			$wpdb->prepare(
				"SELECT id, page_id, page_slug, section_id, action_type, user_id, ip_address, created_at
				 FROM `{$table}` ORDER BY id DESC LIMIT %d",
				$limit
			),
			ARRAY_A
		);
	}

	/** Total rows currently stored. Lets the UI warn when an export is truncated. */
	public static function count_rows() {
		global $wpdb;
		$table = self::get_table_name();
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery
		return (int) $wpdb->get_var( "SELECT COUNT(*) FROM `{$table}`" );
	}

	/**
	 * Merge exported history rows back into the table.
	 *
	 * Built for the local↔live workflow: a full DB push overwrites the live history,
	 * so the live rows are exported first and re-imported afterwards. The import is
	 * additive and idempotent — running the same file twice inserts nothing the
	 * second time. The CSV `id` column is ignored; AUTO_INCREMENT assigns fresh ids
	 * so imported rows can never collide with rows already in the table.
	 *
	 * @param array $rows Raw associative rows (typically parsed from the export CSV).
	 * @return array {inserted, duplicate, expired, invalid}
	 */
	public static function import_rows( array $rows ) {
		global $wpdb;
		$table  = self::get_table_name();
		$report = [
			'inserted'  => 0,
			'duplicate' => 0,
			'expired'   => 0,
			'invalid'   => 0,
		];

		// Anything past the retention window would be deleted by the next prune run,
		// so reject it up front rather than importing rows with a few hours to live.
		$cutoff = gmdate( 'Y-m-d H:i:s', strtotime( '-' . self::RETENTION_DAYS . ' days' ) );

		$clean = [];
		foreach ( $rows as $row ) {
			if ( ! is_array( $row ) ) {
				++$report['invalid'];
				continue;
			}

			$parsed = self::sanitize_import_row( $row );

			if ( null === $parsed ) {
				++$report['invalid'];
				continue;
			}

			// String compare is safe: both sides are fixed-width 'Y-m-d H:i:s' UTC.
			if ( $parsed['created_at'] < $cutoff ) {
				++$report['expired'];
				continue;
			}

			$clean[] = $parsed;
		}

		if ( ! $clean ) {
			return $report;
		}

		// Rows carry no natural unique key, so dedupe on the full value signature.
		// Only the date range being imported is loaded, keeping this bounded even
		// when the table already holds months of history.
		$stamps = wp_list_pluck( $clean, 'created_at' );
		$seen   = [];

		$existing = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT page_id, section_id, action_type, user_id, ip_address, created_at
				 FROM `{$table}` WHERE created_at BETWEEN %s AND %s",
				min( $stamps ),
				max( $stamps )
			),
			ARRAY_A
		);

		foreach ( $existing as $row ) {
			$seen[ self::row_signature( $row ) ] = true;
		}

		$to_insert = [];
		foreach ( $clean as $row ) {
			$sig = self::row_signature( $row );

			// Also catches duplicate lines inside the file itself.
			if ( isset( $seen[ $sig ] ) ) {
				++$report['duplicate'];
				continue;
			}

			$seen[ $sig ] = true;
			$to_insert[]  = $row;
		}

		foreach ( array_chunk( $to_insert, self::IMPORT_INSERT_CHUNK ) as $chunk ) {
			$placeholders = [];
			$values       = [];

			foreach ( $chunk as $row ) {
				// NULL is a literal, not user input — %d would coerce it to 0 and
				// break parity with log(), which stores NULL for logged-out visitors.
				$user = null === $row['user_id'] ? 'NULL' : '%d';

				$placeholders[] = "(%d, %s, %s, %s, {$user}, %s, %s)";

				$values[] = $row['page_id'];
				$values[] = $row['page_slug'];
				$values[] = $row['section_id'];
				$values[] = $row['action_type'];

				if ( null !== $row['user_id'] ) {
					$values[] = $row['user_id'];
				}

				$values[] = $row['ip_address'];
				$values[] = $row['created_at'];
			}

			$sql = "INSERT INTO `{$table}`
				(page_id, page_slug, section_id, action_type, user_id, ip_address, created_at)
				VALUES " . implode( ', ', $placeholders );

			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery
			$done = $wpdb->query( $wpdb->prepare( $sql, $values ) );

			if ( false !== $done ) {
				$report['inserted'] += (int) $done;
			}
		}

		return $report;
	}

	/**
	 * Validate + normalise one incoming import row.
	 *
	 * @param array $row Raw row.
	 * @return array|null Normalised row, or null when unusable.
	 */
	private static function sanitize_import_row( array $row ) {
		$created = isset( $row['created_at'] ) ? trim( (string) $row['created_at'] ) : '';

		// Accept 'Y-m-d H:i:s' and the ISO 'T' variant; reject anything else rather
		// than letting strtotime() guess (and silently shift the timezone).
		if ( ! preg_match( '/^(\d{4})-(\d{2})-(\d{2})[ T](\d{2}):(\d{2}):(\d{2})/', $created, $m ) ) {
			return null;
		}

		if ( ! checkdate( (int) $m[2], (int) $m[3], (int) $m[1] ) ) {
			return null;
		}

		if ( (int) $m[4] > 23 || (int) $m[5] > 59 || (int) $m[6] > 59 ) {
			return null;
		}

		$action = isset( $row['action_type'] ) ? strtolower( trim( (string) $row['action_type'] ) ) : '';

		if ( ! in_array( $action, [ 'copy', 'download' ], true ) ) {
			return null;
		}

		$user_id = isset( $row['user_id'] ) ? trim( (string) $row['user_id'] ) : '';

		return [
			'page_id'     => isset( $row['page_id'] ) ? absint( $row['page_id'] ) : 0,
			'page_slug'   => substr( sanitize_text_field( (string) ( $row['page_slug'] ?? '' ) ), 0, 200 ),
			'section_id'  => substr( sanitize_text_field( (string) ( $row['section_id'] ?? '' ) ), 0, 100 ),
			'action_type' => $action,
			'user_id'     => ( '' === $user_id || '0' === $user_id ) ? null : absint( $user_id ),
			'ip_address'  => substr( sanitize_text_field( (string) ( $row['ip_address'] ?? '' ) ), 0, 45 ),
			'created_at'  => sprintf( '%s-%s-%s %s:%s:%s', $m[1], $m[2], $m[3], $m[4], $m[5], $m[6] ),
		];
	}

	/**
	 * Value fingerprint used to detect an already-imported row.
	 * NULL and 0 user ids collapse to the same key, as do NULL and '' IPs.
	 *
	 * @param array $row Row from the DB or from sanitize_import_row().
	 * @return string
	 */
	private static function row_signature( array $row ) {
		return implode(
			'|',
			[
				(int) ( $row['page_id'] ?? 0 ),
				(string) ( $row['section_id'] ?? '' ),
				(string) ( $row['action_type'] ?? '' ),
				(int) ( $row['user_id'] ?? 0 ),
				(string) ( $row['ip_address'] ?? '' ),
				substr( (string) ( $row['created_at'] ?? '' ), 0, 19 ),
			]
		);
	}

	public static function drop_table() {
		global $wpdb;
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		$wpdb->query( 'DROP TABLE IF EXISTS ' . self::get_table_name() );
		delete_option( self::TABLE_VERSION_OPT );
	}
}
