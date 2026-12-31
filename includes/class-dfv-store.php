<?php
/**
 * Submissions store - the ONLY layer that touches the table.
 *
 * Every insert, query, update, and delete against `dfv_submissions` goes
 * through here. Nothing else in the plugin builds SQL. This keeps sanitisation,
 * the JSON encode/decode of the `fields` column, and the binary encode/decode
 * of the `ip` column in one place, and lets the storage backend change later
 * without touching callers.
 *
 * @package FormVault
 */

defined( 'ABSPATH' ) || exit;

/**
 * Class DFV_Store
 */
class DFV_Store {

	/**
	 * Values of the column `is_spam`. A form test is neither a lead nor spam, and every figure asks for 0 or 1.
	 */
	const LEAD = 0;
	const SPAM = 1;
	const TEST = 2;

	/** How the JSON of a second copy begins, see DFV_Marks::make_copy(). In front of all texts, so no text can look like it. */
	const DOUBLE = '{"_double":';

	/**
	 * A lead with an earlier date has a broken date, for example 1970 from an import. It is never deleted because of its age.
	 */
	const FIRST_DATE = '2000-01-01 00:00:00';

	/**
	 * Writable columns mapped to their $wpdb format specifier. `id` is omitted
	 * (auto-increment). Anything not in this map is rejected on write.
	 *
	 * @return array column => format
	 */
	protected static function columns() {
		return array(
			'source'       => '%s',
			'form_id'      => '%s',
			'form_name'    => '%s',
			'page_id'      => '%d',
			'page_url'     => '%s',
			'page_title'   => '%s',
			'fields'       => '%s', // JSON-encoded here.
			'utm_source'   => '%s',
			'utm_medium'   => '%s',
			'utm_campaign' => '%s',
			'utm_term'     => '%s',
			'utm_content'  => '%s',
			'landing_page' => '%s',
			'referrer'     => '%s',
			'device'       => '%s',
			'user_agent'   => '%s',
			'ip'           => '%s', // Binary; packed here via inet_pton.
			'user_id'      => '%d',
			'is_spam'      => '%d',
			'status'       => '%s',
			'submitted_at' => '%s',
		);
	}

	/**
	 * Insert a submission.
	 *
	 * @param array $data Raw submission data keyed by column. `fields` may be
	 *                    passed as an array (encoded here) or a JSON string;
	 *                    `ip` may be passed as a human IP string (packed here).
	 * @return int|false Inserted row id, or false on failure.
	 */
	public static function insert( array $data ) {
		global $wpdb;

		$columns = self::columns();
		$row     = array();
		$formats = array();

		// Normalise the two special columns before whitelisting.
		if ( isset( $data['fields'] ) && is_array( $data['fields'] ) ) {
			$data['fields'] = self::encode( $data['fields'] );
		}
		if ( isset( $data['ip'] ) && '' !== $data['ip'] && is_string( $data['ip'] ) ) {
			$packed      = @inet_pton( $data['ip'] ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- invalid IP returns false, handled next line.
			$data['ip']  = ( false !== $packed ) ? $packed : null;
		}

		if ( empty( $data['submitted_at'] ) ) {
			$data['submitted_at'] = current_time( 'mysql', true );
		}
		if ( empty( $data['status'] ) ) {
			$data['status'] = 'new';
		}

		foreach ( $columns as $col => $format ) {
			if ( ! array_key_exists( $col, $data ) ) {
				continue;
			}
			$row[ $col ] = self::fit( $col, $data[ $col ] );
			$formats[]   = $format;
		}

		if ( empty( $row ) ) {
			return false;
		}

		// With WP_DEBUG WordPress prints a database error. That would break the answer of the form plugin to the browser.
		$shown = $wpdb->suppress_errors( true );
		$ok    = $wpdb->insert( DFV_Install::table_name(), $row, $formats ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		if ( false === $ok ) {
			// WordPress refuses the whole row when one text has a character that the table cannot hold, for example an
			// emoji in the title of the page. The lead is worth more than that character. The fields are safe: JSON
			// has only plain characters here.
			foreach ( $row as $col => $value ) {
				if ( 'ip' !== $col && is_string( $value ) ) {
					$row[ $col ] = preg_replace( '/[^\x20-\x7E]/', '', $value );
				}
			}
			$ok = $wpdb->insert( DFV_Install::table_name(), $row, $formats ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		}
		$wpdb->suppress_errors( $shown );
		if ( false === $ok ) {
			error_log( 'Form Vault could not save an enquiry: ' . $wpdb->last_error ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- a lost lead must leave a trace.
		}

		return ( false === $ok ) ? false : (int) $wpdb->insert_id;
	}

	/**
	 * The fields as JSON. A broken character is replaced, it never costs the lead.
	 *
	 * @param array $fields Fields.
	 * @return string
	 */
	protected static function encode( array $fields ) {
		$json = wp_json_encode( $fields );
		return false !== $json ? $json : (string) wp_json_encode( $fields, JSON_INVALID_UTF8_SUBSTITUTE | JSON_PARTIAL_OUTPUT_ON_ERROR );
	}

	/**
	 * Cut a text to the size of its column. WordPress and MySQL refuse the whole row for one text that is too long.
	 *
	 * @param string $col   Column.
	 * @param mixed  $value Value.
	 * @return mixed
	 */
	protected static function fit( $col, $value ) {
		if ( ! is_string( $value ) || in_array( $col, array( 'fields', 'ip', 'submitted_at' ), true ) ) {
			return $value;
		}
		$short = array(
			'source' => 32,
			'device' => 32,
			'status' => 20,
		);
		$long  = array( 'page_url', 'page_title', 'landing_page', 'referrer', 'user_agent' );
		$max   = isset( $short[ $col ] ) ? $short[ $col ] : ( in_array( $col, $long, true ) ? 10000 : 191 );
		return mb_substr( $value, 0, $max, 'UTF-8' );
	}

	/**
	 * Get a single submission by id (decoded).
	 *
	 * @param int $id Row id.
	 * @return array|null
	 */
	public static function get( $id ) {
		global $wpdb;
		$table = DFV_Install::table_name();
		$row   = $wpdb->get_row(
			$wpdb->prepare( "SELECT * FROM {$table} WHERE id = %d", (int) $id ), // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
			ARRAY_A
		);
		return $row ? self::decode_row( $row ) : null;
	}

	/**
	 * Query submissions.
	 *
	 * @param array $args {
	 *     Optional filters and paging.
	 *     @type string $source       Adapter key.
	 *     @type string $form_id      Form id.
	 *     @type string $form         Form as in forms(): its id, or "page:" and the page of imported leads.
	 *     @type int    $id           Row id.
	 *     @type int    $page_id      Page id.
	 *     @type int    $is_spam      0 lead, 1 spam, 2 form test.
	 *     @type string $status       new|read|archived.
	 *     @type string $utm_source   UTM source.
	 *     @type string $utm_campaign UTM campaign.
	 *     @type string $date_from    Y-m-d (inclusive, SITE-LOCAL calendar day; build_where converts to GMT).
	 *     @type string $date_to      Y-m-d (inclusive, SITE-LOCAL calendar day; build_where converts to GMT).
	 *     @type string $search       LIKE match against fields / page_url / page_title.
	 *     @type string $mail         open = the email did not go out, or maybe not, and nobody took care of it; maybe = only
	 *                                those that are not certain; sent; ask = not checked yet.
	 *     @type mixed  $done         true = not sent, and somebody takes care of it; a number = marked so at this Unix time.
	 *     @type int[]  $seconds      Only those that were saved in one of these seconds (Unix times).
	 *     @type bool   $copies       Also the second copies of the old plugin, see DFV_Marks. Without it each enquiry comes once.
	 *     @type string $orderby      Column to order by (whitelisted).
	 *     @type string $order        ASC|DESC.
	 *     @type int    $number       Rows per page (0 = no limit).
	 *     @type int    $offset       Offset.
	 * }
	 * @return array List of decoded rows.
	 */
	public static function query( array $args = array() ) {
		global $wpdb;
		$table = DFV_Install::table_name();

		list( $where_sql, $where_args ) = self::build_where( $args );

		$orderby = self::sanitize_orderby( isset( $args['orderby'] ) ? $args['orderby'] : 'submitted_at' );
		$order   = ( isset( $args['order'] ) && 'ASC' === strtoupper( $args['order'] ) ) ? 'ASC' : 'DESC';

		$limit_sql = '';
		$number    = isset( $args['number'] ) ? (int) $args['number'] : 0;
		if ( $number > 0 ) {
			$offset    = isset( $args['offset'] ) ? max( 0, (int) $args['offset'] ) : 0;
			$limit_sql = $wpdb->prepare( ' LIMIT %d OFFSET %d', $number, $offset );
		}

		$sql = "SELECT * FROM {$table} {$where_sql} ORDER BY {$orderby} {$order}{$limit_sql}";

		if ( ! empty( $where_args ) ) {
			$sql = $wpdb->prepare( $sql, $where_args ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		}

		$rows = $wpdb->get_results( $sql, ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery
		if ( ! $rows ) {
			return array();
		}
		return array_map( array( __CLASS__, 'decode_row' ), $rows );
	}

	/**
	 * Count submissions matching the same filters as query().
	 *
	 * @param array $args Filters (see query()).
	 * @return int
	 */
	public static function count( array $args = array() ) {
		global $wpdb;
		$table = DFV_Install::table_name();

		list( $where_sql, $where_args ) = self::build_where( $args );

		$sql = "SELECT COUNT(*) FROM {$table} {$where_sql}";
		if ( ! empty( $where_args ) ) {
			$sql = $wpdb->prepare( $sql, $where_args ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		}
		return (int) $wpdb->get_var( $sql ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery
	}

	/**
	 * Update whitelisted columns on a row.
	 *
	 * @param int   $id     Row id.
	 * @param array $fields column => value (only known columns are applied).
	 * @return bool
	 */
	public static function update_fields( $id, array $fields ) {
		global $wpdb;

		$columns = self::columns();
		$set     = array();
		$formats = array();

		if ( isset( $fields['fields'] ) && is_array( $fields['fields'] ) ) {
			$fields['fields'] = self::encode( $fields['fields'] );
		}
		if ( isset( $fields['ip'] ) && '' !== $fields['ip'] && is_string( $fields['ip'] ) ) {
			$packed        = @inet_pton( $fields['ip'] ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			$fields['ip']  = ( false !== $packed ) ? $packed : null;
		}

		foreach ( $columns as $col => $format ) {
			if ( ! array_key_exists( $col, $fields ) ) {
				continue;
			}
			$set[ $col ] = self::fit( $col, $fields[ $col ] );
			$formats[]   = $format;
		}

		if ( empty( $set ) ) {
			return false;
		}

		$ok = $wpdb->update( DFV_Install::table_name(), $set, array( 'id' => (int) $id ), $formats, array( '%d' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		return ( false !== $ok );
	}

	/**
	 * Delete submissions by id, with their second copies: the list shows them as one. (PDPA delete tools build on this.)
	 *
	 * @param int|int[] $ids Row id, or several. Several at once: the whole table is read only once to see who needs a file.
	 * @return bool Are they gone? All or none.
	 */
	public static function delete( $ids ) {
		$all = array_map( 'intval', (array) $ids );
		foreach ( $all as $id ) {
			$all = array_merge( $all, self::copies( $id ) );
		}
		$all = implode( ',', array_unique( $all ) );
		return '' !== $all && false !== self::remove( "id IN ({$all})" );
	}

	/**
	 * The second copies of one enquiry, see DFV_Marks::fold(). They are seconds apart, so only the hour around it is read:
	 * without that, every click reads the whole table.
	 *
	 * @param int $id Row id.
	 * @return int[]
	 */
	public static function copies( $id ) {
		global $wpdb;
		$table = DFV_Install::table_name();
		$time  = $wpdb->get_var( $wpdb->prepare( "SELECT submitted_at FROM {$table} WHERE id = %d", $id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
		if ( ! $time ) {
			return array();
		}
		$unix  = (int) strtotime( $time . ' UTC' );
		$mark  = $wpdb->esc_like( self::DOUBLE . (int) $id );
		$where = $wpdb->prepare( "source = 'legacy' AND ( fields LIKE %s OR fields LIKE %s )", $mark . ',%', $mark . '}%' );
		if ( gmdate( 'Y-m-d H:i:s', $unix ) === $time ) { // Not a broken date like 0000-00-00.
			$where .= $wpdb->prepare( ' AND submitted_at >= %s AND submitted_at <= %s', gmdate( 'Y-m-d H:i:s', $unix - HOUR_IN_SECONDS ), gmdate( 'Y-m-d H:i:s', $unix + HOUR_IN_SECONDS ) );
		}
		return array_map( 'intval', (array) $wpdb->get_col( "SELECT id FROM {$table} WHERE {$where} ORDER BY id ASC" ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery
	}

	/**
	 * Delete second copies whose first one is gone. Nobody would ever see them again, so nobody could delete them.
	 */
	protected static function delete_orphans() {
		global $wpdb;
		$table = DFV_Install::table_name();
		$of    = array();
		$last  = 0;
		do {
			$rows = (array) $wpdb->get_results( $wpdb->prepare( "SELECT id, fields FROM {$table} WHERE source = 'legacy' AND id > %d AND fields LIKE %s ORDER BY id ASC LIMIT 1000", $last, $wpdb->esc_like( self::DOUBLE ) . '%' ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
			foreach ( $rows as $row ) {
				$last = (int) $row['id'];
				if ( preg_match( '/^' . preg_quote( self::DOUBLE, '/' ) . '(\d+)[,}]/', $row['fields'], $m ) ) {
					$of[ $last ] = (int) $m[1];
				}
			}
		} while ( count( $rows ) === 1000 );
		foreach ( array_chunk( $of, 500, true ) as $some ) {
			$first = implode( ',', array_unique( $some ) );
			$there = $wpdb->get_col( "SELECT id FROM {$table} WHERE id IN ({$first})" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery -- integers only.
			if ( $wpdb->last_error ) {
				return; // Not known is not gone.
			}
			$ids = implode( ',', array_keys( array_diff( $some, array_map( 'intval', (array) $there ) ) ) );
			if ( '' !== $ids ) {
				self::remove( "id IN ({$ids})" );
			}
		}
	}

	/**
	 * A pattern for LIKE that finds a mark in the JSON of the fields. A quote that a visitor writes has a backslash there,
	 * so a mark is never the text of a visitor. esc_like(), because "_" stands for any character: "_mail" would find "email".
	 *
	 * @param string $mark Mark.
	 * @return string
	 */
	protected static function like( $mark ) {
		global $wpdb;
		return '%' . $wpdb->esc_like( $mark ) . '%';
	}

	/**
	 * SQL: each enquiry once, without the second copies of the old plugin.
	 *
	 * @return string
	 */
	protected static function once() {
		global $wpdb;
		return $wpdb->prepare( '( fields IS NULL OR fields NOT LIKE %s )', $wpdb->esc_like( self::DOUBLE ) . '%' );
	}

	/**
	 * The enquiries that came from the old plugin, by time.
	 *
	 * @param string $time  Only behind this GMT date ...
	 * @param int    $id    ... and this row id.
	 * @param int    $limit Rows at most.
	 * @return array[]|null Null when the database did not answer.
	 */
	public static function legacy_after( $time, $id, $limit ) {
		global $wpdb;
		$table = DFV_Install::table_name();
		$rows  = $wpdb->get_results( $wpdb->prepare( "SELECT id, source, is_spam, submitted_at, fields FROM {$table} WHERE source = 'legacy' AND ( submitted_at > %s OR ( submitted_at = %s AND id > %d ) ) ORDER BY submitted_at ASC, id ASC LIMIT %d", $time, $time, $id, $limit ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
		return $wpdb->last_error ? null : array_map( array( __CLASS__, 'decode_row' ), (array) $rows );
	}

	/**
	 * A short text that is another one as soon as one enquiry leaves the list or comes to it, also when both happen.
	 *
	 * @param array $args Filters (see query()).
	 * @return string
	 */
	public static function stamp( array $args ) {
		global $wpdb;
		$table = DFV_Install::table_name();
		list( $where_sql, $where_args ) = self::build_where( $args );
		$sql = "SELECT COUNT(*) AS c, SUM(id) AS a, MAX(id) AS z FROM {$table} {$where_sql}";
		return implode( '-', array_map( 'intval', (array) $wpdb->get_row( $where_args ? $wpdb->prepare( $sql, $where_args ) : $sql, ARRAY_A ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery
	}

	/**
	 * How many match, and the time of the first and the last one, for form_vault_status().
	 *
	 * @param array $args Filters (see query()).
	 * @return int[] open = how many, first, last. Unix times, 0 = none.
	 */
	public static function span( array $args ) {
		global $wpdb;
		$table = DFV_Install::table_name();
		list( $where_sql, $where_args ) = self::build_where( $args );
		$sql = "SELECT COUNT(*) AS c, MIN(submitted_at) AS a, MAX(submitted_at) AS z FROM {$table} {$where_sql}";
		$row = $wpdb->get_row( $where_args ? $wpdb->prepare( $sql, $where_args ) : $sql, ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery
		return array(
			'open'  => isset( $row['c'] ) ? (int) $row['c'] : 0,
			'first' => self::unix( isset( $row['a'] ) ? $row['a'] : '' ),
			'last'  => self::unix( isset( $row['z'] ) ? $row['z'] : '' ),
		);
	}

	/**
	 * Delete the oldest submissions from before a moment. For the daily clean-up only.
	 *
	 * SAFETY: refuses a moment that is not a real date or is in the last 29 days, and every row without a real date.
	 *
	 * @param string $before     GMT 'Y-m-d H:i:s'.
	 * @param int    $limit      Number of rows at most.
	 * @param bool   $only_tests Only form tests.
	 * @return int How many were deleted, each enquiry once: the number that the settings page said before.
	 */
	public static function delete_older( $before, $limit, $only_tests = false ) {
		global $wpdb;
		if ( ! is_string( $before ) || ! self::is_day( substr( $before, 0, 10 ) ) || self::unix( $before ) > time() - 29 * DAY_IN_SECONDS || (int) $limit < 1 ) {
			return 0;
		}
		$table = DFV_Install::table_name();
		$tests = $only_tests ? $wpdb->prepare( 'AND is_spam = %d', self::TEST ) : '';
		$ids   = $wpdb->get_col( $wpdb->prepare( "SELECT id FROM {$table} WHERE submitted_at < %s AND submitted_at >= %s {$tests} ORDER BY submitted_at ASC, id ASC LIMIT %d", $before, self::FIRST_DATE, (int) $limit ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
		$ids   = implode( ',', array_filter( array_map( 'intval', (array) $ids ) ) );
		if ( '' === $ids ) {
			return 0;
		}
		$once = self::once();
		$gone = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$table} WHERE id IN ({$ids}) AND {$once}" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery -- integers, and once() is prepared.
		if ( ! self::remove( "id IN ({$ids})" ) ) {
			return 0;
		}
		self::delete_orphans();
		return $gone;
	}

	/**
	 * How many submissions are from before a moment, tests not counted.
	 *
	 * @param string $before GMT 'Y-m-d H:i:s'.
	 * @return int
	 */
	public static function count_older( $before ) {
		global $wpdb;
		$table = DFV_Install::table_name();
		$once  = self::once();
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$table} WHERE is_spam <> %d AND submitted_at < %s AND submitted_at >= %s", self::TEST, $before, self::FIRST_DATE ) . " AND {$once}" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
	}

	/**
	 * How many submissions there are, tests not counted, and when the oldest one came.
	 *
	 * @return array count (int), oldest (GMT date, empty when there is none).
	 */
	public static function age() {
		global $wpdb;
		$table = DFV_Install::table_name();
		$once  = self::once();
		$row   = $wpdb->get_row( $wpdb->prepare( "SELECT COUNT(*) AS c, MIN(submitted_at) AS o FROM {$table} WHERE is_spam <> %d", self::TEST ) . " AND {$once}", ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
		return array(
			'count'  => isset( $row['c'] ) ? (int) $row['c'] : 0,
			'oldest' => isset( $row['o'] ) ? (string) $row['o'] : '',
		);
	}

	/**
	 * Figures for form_vault_status(). Only leads, only numbers.
	 *
	 * @return array|null leads_30_days, last_lead, oldest_lead. Null when the table cannot be read.
	 */
	public static function numbers() {
		global $wpdb;
		$table = DFV_Install::table_name();
		$sql   = $wpdb->prepare( "SELECT MIN(submitted_at) AS oldest, MAX(submitted_at) AS last, SUM(CASE WHEN submitted_at >= %s THEN 1 ELSE 0 END) AS month FROM {$table} WHERE is_spam = %d", gmdate( 'Y-m-d H:i:s', time() - 30 * DAY_IN_SECONDS ), self::LEAD ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$row   = $wpdb->get_row( $sql . ' AND ' . self::once(), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery
		if ( ! is_array( $row ) ) {
			return null;
		}
		return array(
			'leads_30_days' => (int) $row['month'],
			'last_lead'     => self::unix( $row['last'] ),
			'oldest_lead'   => self::unix( $row['oldest'] ),
		);
	}

	/**
	 * Is there a test of this form since a moment?
	 *
	 * @param string $form_id Form id.
	 * @param int    $since   Unix time.
	 * @return bool
	 */
	public static function has_test( $form_id, $since ) {
		global $wpdb;
		$table = DFV_Install::table_name();
		$sql   = $wpdb->prepare( "SELECT COUNT(*) FROM {$table} WHERE is_spam = %d AND form_id = %s AND submitted_at >= %s", self::TEST, $form_id, gmdate( 'Y-m-d H:i:s', $since ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return (int) $wpdb->get_var( $sql ) > 0; // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery
	}

	/**
	 * When the first submission was saved that came in live, not through the import.
	 *
	 * @return int Unix time, 0 = none.
	 */
	public static function first_live() {
		global $wpdb;
		$table = DFV_Install::table_name();
		return self::unix( $wpdb->get_var( "SELECT MIN(submitted_at) FROM {$table} WHERE source <> 'legacy'" ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
	}

	/**
	 * The marks of the entries that the import copied.
	 *
	 * @param string $and Only of some submissions: SQL that starts with AND, with its values in it.
	 * @return array Mark => true.
	 */
	public static function legacy_refs( $and = '' ) {
		global $wpdb;
		$table = DFV_Install::table_name();
		$out   = array();
		$last  = 0;
		do {
			$rows = (array) $wpdb->get_results( "SELECT id, fields FROM {$table} WHERE source = 'legacy' AND id > {$last} {$and} ORDER BY id ASC LIMIT 1000", ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
			foreach ( $rows as $row ) {
				$last   = (int) $row['id'];
				$fields = json_decode( (string) $row['fields'], true );
				if ( ! empty( $fields['_legacy_ref'] ) ) {
					$out[ (string) $fields['_legacy_ref'] ] = true;
				}
			}
		} while ( count( $rows ) === 1000 );
		return $out;
	}

	/**
	 * The files that the old plugin "Advanced CF7 DB" kept for its enquiries, see DFV_Files.
	 *
	 * @param string $and Only of some submissions: SQL that starts with AND, with its values in it. Empty = of all, and then
	 *                    also what may be a file of an enquiry that cannot be read.
	 * @return int[]|null Name of the file => number of the enquiry. Null when the database did not answer.
	 */
	public static function files( $and = '' ) {
		global $wpdb;
		$table = DFV_Install::table_name();
		$old   = self::like( DFV_Files::FOLDER );
		$note  = self::like( '"_files":' );
		$out   = array();
		$last  = 0;
		do {
			$sql  = $wpdb->prepare( "SELECT id, source, fields FROM {$table} WHERE id > %d AND ( ( source = 'legacy' AND fields LIKE %s ) OR fields LIKE %s )", $last, $old, $note ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$rows = (array) $wpdb->get_results( "{$sql} {$and} ORDER BY id ASC LIMIT 1000", ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery
			if ( $wpdb->last_error ) {
				return null;
			}
			foreach ( $rows as $row ) {
				$last = (int) $row['id'];
				$read = self::decode_row( $row );
				$more = empty( $read['broken'] ) ? DFV_Files::of( $read ) : ( '' === $and ? DFV_Files::maybe( $row['fields'] ) : array() );
				$out += array_fill_keys( $more, $last );
			}
		} while ( count( $rows ) === 1000 );
		return $out;
	}

	/**
	 * Delete rows. Every way to delete an enquiry ends here.
	 *
	 * First the import remembers which old entries they were, so that they never come back. The files of the enquiries go
	 * after them, never before: when the database fails, nothing is lost.
	 *
	 * @param string $which SQL behind WHERE, with its values in it.
	 * @return int|false Number of rows, false when the database failed.
	 */
	protected static function remove( $which ) {
		global $wpdb;
		$table = DFV_Install::table_name();
		require_once DFV_PLUGIN_DIR . 'includes/class-dfv-import.php'; // Not loaded when WordPress cleans up by itself.
		DFV_Import::remember( "AND ( {$which} )" );
		DFV_Files::remember( "AND ( {$which} )" );
		$gone = $wpdb->query( "DELETE FROM {$table} WHERE {$which}" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery -- the values are in it already.
		DFV_Files::clean();
		return $gone;
	}

	/**
	 * Submissions that came in live between two moments, spam and tests too.
	 *
	 * @param string $from  GMT 'Y-m-d H:i:s'.
	 * @param string $to    GMT 'Y-m-d H:i:s'.
	 * @param int    $extra Seconds to add on both sides.
	 * @return array[] submitted_at, fields.
	 */
	public static function live_between( $from, $to, $extra ) {
		global $wpdb;
		$table = DFV_Install::table_name();
		$rows  = $wpdb->get_results( $wpdb->prepare( "SELECT id, submitted_at, source, form_id, fields FROM {$table} WHERE source <> 'legacy' AND submitted_at >= %s AND submitted_at <= %s", gmdate( 'Y-m-d H:i:s', self::unix( $from ) - $extra ), gmdate( 'Y-m-d H:i:s', self::unix( $to ) + $extra ) ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
		return array_map( array( __CLASS__, 'decode_row' ), (array) $rows );
	}

	/**
	 * A stored date as Unix time.
	 *
	 * @param mixed $gmt GMT date.
	 * @return int 0 when there is none.
	 */
	protected static function unix( $gmt ) {
		$time = is_string( $gmt ) && '' !== $gmt ? strtotime( $gmt . ' UTC' ) : false;
		return $time && $time > 0 ? $time : 0;
	}

	/**
	 * All submissions of one person, tests and spam too.
	 *
	 * @param string $email Email address.
	 * @return array own  = one field is exactly this address.
	 *               user = sent by the user with this address while logged in, without this address in a field. Somebody
	 *                      in an office may type in the enquiries of clients, so these may be of other people.
	 */
	public static function of_person( $email ) {
		global $wpdb;
		$out   = array(
			'own'  => array(),
			'user' => array(),
		);
		$email = strtolower( trim( (string) $email ) );
		if ( ! is_email( $email ) ) {
			return $out;
		}
		$user  = get_user_by( 'email', $email );
		$user  = $user ? (int) $user->ID : 0;
		$table = DFV_Install::table_name();
		// The database only makes a first choice, because "ann@example.com" is also a part of "joann@example.com".
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$table} WHERE ( user_id > 0 AND user_id = %d ) OR fields LIKE %s ORDER BY id ASC", $user, '%' . $wpdb->esc_like( self::in_json( $email ) ) . '%' ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
		foreach ( (array) $rows as $row ) {
			$row = self::decode_row( $row );
			$own = false;
			foreach ( $row['fields'] as $value ) {
				foreach ( (array) $value as $one ) {
					$own = $own || ( is_scalar( $one ) && strtolower( trim( (string) $one ) ) === $email );
				}
			}
			if ( $own ) {
				$out['own'][] = $row;
			} elseif ( $user && $user === (int) $row['user_id'] ) {
				$out['user'][] = $row;
			}
		}
		return $out;
	}

	/**
	 * A text as it looks inside the JSON of the fields, where every letter outside of English is written as a code.
	 *
	 * @param string $text Text.
	 * @return string
	 */
	protected static function in_json( $text ) {
		return trim( (string) wp_json_encode( (string) $text ), '"' );
	}

	/**
	 * Name of each form, for the filter above the list.
	 *
	 * @return array Form (see form_key()) => name, or the id when nothing better is known.
	 */
	public static function forms() {
		return array_column( self::form_names(), 'label', 'key' );
	}

	/**
	 * What tells one form from another: its id. An imported lead has none, only its page.
	 *
	 * @param array $row Submission.
	 * @return string Empty when both are missing.
	 */
	protected static function form_key( array $row ) {
		return '' !== (string) $row['form_id'] ? (string) $row['form_id'] : ( (int) $row['page_id'] ? 'page:' . (int) $row['page_id'] : '' );
	}

	/**
	 * Name of a Divi form, which has no name of its own: the title of its page.
	 *
	 * @param string $title  Title as WordPress gives it, with HTML codes.
	 * @param int    $number Which form on the page, 1 = the first one.
	 * @return string
	 */
	public static function name_from_page( $title, $number = 1 ) {
		$title = trim( html_entity_decode( (string) $title, ENT_QUOTES, 'UTF-8' ) );
		return '' !== $title && $number > 1 ? $title . ' ' . $number : $title;
	}

	/**
	 * Name of each form. One without a saved name gets the title of its page, only here: the saved leads stay as they are.
	 *
	 * @return array Form => key, label, and `row`: true when the name is made from the page of each lead, because the
	 *               same form is on many pages, for example in the footer.
	 */
	public static function form_names() {
		global $wpdb;
		$table = DFV_Install::table_name();
		$forms = array();
		foreach ( (array) $wpdb->get_results( "SELECT source, form_id, form_name, page_id, page_title, MIN(id) AS first, MAX(id) AS last, COUNT(*) AS c FROM {$table} GROUP BY source, form_id, form_name, page_id, page_title ORDER BY last ASC", ARRAY_A ) as $row ) { // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
			$key = self::form_key( $row );
			if ( '' === $key ) {
				continue;
			}
			$forms += array(
				$key => array(
					'first' => (int) $row['first'],
					'name'  => '',
					'saved' => false,
					'old'   => false,
					'pages' => array(),
				),
			);
			$form          = &$forms[ $key ];
			$form['first'] = min( $form['first'], (int) $row['first'] );
			$title         = self::name_from_page( $row['page_title'] );
			$page          = (int) $row['page_id'];
			if ( self::has_own_name( $row ) ) {
				$form['name'] = $row['form_name'];
			}
			$form['saved']           = $form['saved'] || '' !== $row['form_name'];
			$form['old']             = 'legacy' === $row['source'] && '' === $row['form_id'];
			$form['pages'][ $page ]  = array(
				'title' => '' !== $row['form_name'] ? $row['form_name'] : $title, // The newest one wins.
				'count' => (int) $row['c'] + ( isset( $form['pages'][ $page ] ) ? $form['pages'][ $page ]['count'] : 0 ),
			);
			unset( $form );
		}
		// The ones with a saved name keep it, the others get the numbers that are free.
		uasort(
			$forms,
			static function ( $a, $b ) {
				return $a['saved'] === $b['saved'] ? $a['first'] - $b['first'] : ( $a['saved'] ? -1 : 1 );
			}
		);
		$out   = array();
		$taken = array();
		foreach ( $forms as $key => $form ) {
			$label = $form['name'];
			$many  = count( $form['pages'] ) - 1;
			if ( '' === $label ) {
				$most  = max( array_column( $form['pages'], 'count' ) );
				$title = '';
				foreach ( $form['pages'] as $page ) {
					$title = '' === $title && $page['count'] === $most ? $page['title'] : $title;
				}
				if ( '' === $title ) {
					$label = (string) $key;
				} elseif ( $many ) {
					/* translators: 1: title of a page, 2: number of other pages. */
					$title = sprintf( _n( '%1$s and %2$d more page', '%1$s and %2$d more pages', $many, 'form-vault' ), $title, $many );
				} elseif ( $form['old'] ) {
					/* translators: %s: title of a page. */
					$title = sprintf( __( '%s (imported)', 'form-vault' ), $title );
				}
				for ( $n = 1; '' === $label || ( '' !== $title && isset( $taken[ $label ] ) ); $n++ ) {
					$label = self::name_from_page( $title, $n );
				}
			}
			$taken[ $label ] = true;
			$out[ $key ]     = array(
				'key'   => $key,
				'label' => $label,
				'row'   => '' === $form['name'] && $many > 0,
			);
		}
		return $out;
	}

	/**
	 * Has this lead a saved name that is not just the title of its page?
	 *
	 * @param array $row Submission.
	 * @return bool
	 */
	protected static function has_own_name( array $row ) {
		$title = self::name_from_page( $row['page_title'] );
		return '' !== (string) $row['form_name'] && ( '' === $title || ! preg_match( '/^' . preg_quote( $title, '/' ) . '( \d+)?$/', $row['form_name'] ) );
	}

	/**
	 * Name of the form of one lead, to show it.
	 *
	 * @param array $row   Submission.
	 * @param array $names From form_names().
	 * @return string
	 */
	public static function form_label( array $row, array $names ) {
		if ( self::has_own_name( $row ) ) {
			return $row['form_name'];
		}
		$key  = self::form_key( $row );
		$name = '' !== (string) $row['form_name'] ? $row['form_name'] : self::name_from_page( $row['page_title'] );
		if ( isset( $names[ $key ] ) && ( ! $names[ $key ]['row'] || '' === $name ) ) {
			return $names[ $key ]['label'];
		}
		return '' !== $name ? $name : (string) $row['form_id'];
	}

	/**
	 * How many submissions each form has, the most used first.
	 *
	 * @param array $args  Filters (see query()).
	 * @param int   $limit Forms at most.
	 * @return array Form (see form_key()) => count.
	 */
	public static function form_counts( array $args, $limit ) {
		global $wpdb;
		$table = DFV_Install::table_name();
		list( $where_sql, $where_args ) = self::build_where( $args );
		$sql = "SELECT form_id, CASE WHEN form_id = '' THEN page_id ELSE 0 END AS page_id, COUNT(*) AS c FROM {$table} {$where_sql} GROUP BY 1, 2 ORDER BY c DESC";
		if ( $where_args ) {
			$sql = $wpdb->prepare( $sql, $where_args ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		}
		$out = array();
		foreach ( (array) $wpdb->get_results( $sql, ARRAY_A ) as $row ) { // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery
			$out[ self::form_key( $row ) ] = (int) $row['c'];
		}
		unset( $out[''] );
		return array_slice( $out, 0, $limit, true );
	}

	/**
	 * Distinct non-empty values of a whitelisted column (filter dropdowns).
	 *
	 * @param string $column Column name.
	 * @return array
	 */
	public static function distinct( $column ) {
		global $wpdb;
		$allowed = array( 'source', 'form_id', 'form_name', 'utm_source', 'utm_campaign', 'device', 'status' );
		if ( ! in_array( $column, $allowed, true ) ) {
			return array();
		}
		$table = DFV_Install::table_name();
		return (array) $wpdb->get_col( "SELECT DISTINCT {$column} FROM {$table} WHERE {$column} <> '' ORDER BY {$column} ASC" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery -- column whitelisted above.
	}

	/**
	 * Delete every row matching the filter set (the PDPA delete tools).
	 *
	 * SAFETY: refuses an empty filter set - deleting everything must be the
	 * explicit `all => true` call, never an accident of empty inputs.
	 *
	 * @param array $args Filters (see query()), or array( 'all' => true ).
	 * @return int Number of rows deleted.
	 */
	public static function delete_by( array $args ) {
		global $wpdb;
		$table = DFV_Install::table_name();

		if ( ! empty( $args['all'] ) ) {
			$count = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$table}" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
			self::remove( '1 = 1' );
			return $count;
		}

		// A day that does not exist makes MySQL compare with 0000-00-00 or with nothing, depending on its version. Then
		// "from" would let everything through.
		foreach ( array( 'date_from', 'date_to' ) as $edge ) {
			if ( isset( $args[ $edge ] ) && ! self::is_day( $args[ $edge ] ) ) {
				return 0;
			}
		}

		list( $where_sql, $where_args ) = self::build_where( array( 'copies' => true ) + $args );
		if ( '' === $where_sql ) {
			return 0; // No filters => refuse.
		}
		$count = self::count( $args ); // What the person sees: each enquiry once.

		if ( ! empty( $where_args ) ) {
			$where_sql = $wpdb->prepare( $where_sql, $where_args ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		}
		if ( false === self::remove( substr( $where_sql, strlen( 'WHERE ' ) ) ) ) {
			return 0;
		}
		self::delete_orphans();
		return $count;
	}

	/**
	 * Grouped counts for the analytics dashboard: value => count, biggest
	 * first, over the shared filter set.
	 *
	 * @param string $column Whitelisted group column.
	 * @param array  $args   Filters (see query()).
	 * @param int    $limit  Max groups (0 = all).
	 * @return array value => count
	 */
	public static function group_count( $column, array $args = array(), $limit = 10 ) {
		global $wpdb;
		$allowed = array( 'source', 'form_id', 'form_name', 'page_title', 'page_id', 'utm_source', 'utm_medium', 'utm_campaign', 'device', 'status', 'is_spam' );
		if ( ! in_array( $column, $allowed, true ) ) {
			return array();
		}
		$table = DFV_Install::table_name();

		list( $where_sql, $where_args ) = self::build_where( $args );

		$sql = "SELECT {$column} AS v, COUNT(*) AS c FROM {$table} {$where_sql} GROUP BY {$column} ORDER BY c DESC";
		if ( $limit > 0 ) {
			$sql .= $wpdb->prepare( ' LIMIT %d', $limit );
		}
		if ( ! empty( $where_args ) ) {
			$sql = $wpdb->prepare( $sql, $where_args ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		}

		$rows = $wpdb->get_results( $sql, ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery
		$out  = array();
		foreach ( (array) $rows as $row ) {
			$out[ (string) $row['v'] ] = (int) $row['c'];
		}
		return $out;
	}

	/**
	 * Per-day counts over the shared filter set - the trend chart.
	 *
	 * Days are SITE-LOCAL (the WordPress timezone setting), not GMT: a lead at
	 * 01:00 Kuala Lumpur belongs to that day, not to the GMT day before. The
	 * column stores GMT, so each row's timestamp is converted with
	 * get_date_from_gmt() and bucketed in PHP. That is exact on either side of
	 * a daylight-saving switch (a fixed SQL offset is not), and cheap because
	 * every caller bounds the range with date_from/date_to - the query returns
	 * one indexed DATETIME per row inside the window, nothing more.
	 *
	 * @param array $args Filters (date_from/date_to bound the range, site-local).
	 * @return array 'Y-m-d' => count, ascending by day.
	 */
	public static function daily_counts( array $args = array() ) {
		global $wpdb;
		$table = DFV_Install::table_name();

		// Enforce the bound the docblock relies on: an unbounded call would read
		// the whole column into PHP. Nothing renders an all-time trend, so an
		// unbounded caller is a bug, and it gets an empty chart, not a slow one.
		if ( empty( $args['date_from'] ) && empty( $args['date_to'] ) ) {
			return array();
		}

		list( $where_sql, $where_args ) = self::build_where( $args );

		$sql = "SELECT submitted_at FROM {$table} {$where_sql}";
		if ( ! empty( $where_args ) ) {
			$sql = $wpdb->prepare( $sql, $where_args ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		}

		$rows = $wpdb->get_col( $sql ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery
		$out  = array();
		foreach ( (array) $rows as $gmt ) {
			$day = self::local_time( $gmt, 'Y-m-d' );
			$out[ $day ] = isset( $out[ $day ] ) ? $out[ $day ] + 1 : 1;
		}
		ksort( $out );
		return $out;
	}

	/**
	 * Build a WHERE clause + prepare args from the shared filter set.
	 *
	 * @param array $args Filters.
	 * @return array [ string $where_sql, array $where_args ]
	 */
	protected static function build_where( array $args ) {
		global $wpdb;
		$clauses = array();
		$values  = array();

		$eq = array(
			'source'       => '%s',
			'form_id'      => '%s',
			'id'           => '%d',
			'page_id'      => '%d',
			'is_spam'      => '%d',
			'status'       => '%s',
			'utm_source'   => '%s',
			'utm_campaign' => '%s',
		);
		foreach ( $eq as $key => $fmt ) {
			if ( isset( $args[ $key ] ) && '' !== $args[ $key ] ) {
				$clauses[] = "{$key} = {$fmt}";
				$values[]  = ( '%d' === $fmt ) ? (int) $args[ $key ] : (string) $args[ $key ];
			}
		}

		if ( isset( $args['form'] ) && '' !== $args['form'] ) {
			$page      = preg_match( '/^page:(\d+)$/', $args['form'], $m );
			$clauses[] = $page ? "form_id = '' AND page_id = %d" : 'form_id = %s';
			$values[]  = $page ? (int) $m[1] : (string) $args['form'];
		}

		// date_from / date_to are SITE-LOCAL calendar days (what the admin typed
		// into a <input type="date">); the column is GMT. Convert the two edges
		// of the local day to GMT before comparing, or a range ending "today"
		// misses everything submitted after 08:00 in Kuala Lumpur.
		if ( ! empty( $args['date_from'] ) ) {
			$clauses[] = 'submitted_at >= %s';
			$values[]  = self::local_day_edge_to_gmt( $args['date_from'], '00:00:00' );
		}
		if ( ! empty( $args['date_to'] ) ) {
			$clauses[] = 'submitted_at <= %s';
			$values[]  = self::local_day_edge_to_gmt( $args['date_to'], '23:59:59' );
		}

		if ( ! empty( $args['seconds'] ) ) {
			$clauses[] = 'submitted_at IN ( ' . implode( ', ', array_fill( 0, count( $args['seconds'] ), '%s' ) ) . ' )';
			foreach ( $args['seconds'] as $second ) {
				$values[] = gmdate( 'Y-m-d H:i:s', $second );
			}
		}

		if ( isset( $args['mail'] ) && in_array( $args['mail'], array( 'open', 'maybe' ), true ) ) {
			$likes = array();
			foreach ( 'open' === $args['mail'] ? DFV_Marks::NOT_SENT : array( 'unknown' ) as $state ) {
				$likes[]  = 'fields LIKE %s';
				$values[] = self::like( '"_mail":"' . $state . '"' );
			}
			$clauses[] = '( ' . implode( ' OR ', $likes ) . ' ) AND fields NOT LIKE %s';
			$values[]  = self::like( '"_done":' );
		} elseif ( isset( $args['mail'] ) && 'sent' === $args['mail'] ) {
			$clauses[] = 'fields LIKE %s';
			$values[]  = self::like( '"_mail":"sent"' );
		} elseif ( isset( $args['mail'] ) && 'ask' === $args['mail'] ) {
			$clauses[] = '( fields IS NULL OR fields NOT LIKE %s )';
			$values[]  = self::like( '"_mail":' );
			foreach ( DFV_Marks::periods() as $period ) {
				$clauses[] = '( submitted_at < %s OR submitted_at > %s )';
				$values[]  = gmdate( 'Y-m-d H:i:s', $period[0] );
				$values[]  = gmdate( 'Y-m-d H:i:s', $period[1] );
			}
		}

		if ( ! empty( $args['done'] ) ) {
			// A number is the time of one click, all of it: 179 is not 1798700000.
			$clauses[] = '( fields LIKE %s OR fields LIKE %s )';
			$values[]  = self::like( '"_done":' . ( is_int( $args['done'] ) ? $args['done'] . ',' : '' ) );
			$values[]  = self::like( '"_done":' . ( is_int( $args['done'] ) ? $args['done'] . '}' : '' ) );
		}

		if ( empty( $args['copies'] ) ) {
			$clauses[] = '( fields IS NULL OR fields NOT LIKE %s )'; // The same as once().
			$values[]  = $wpdb->esc_like( self::DOUBLE ) . '%';
		}

		if ( ! empty( $args['search'] ) ) {
			$like      = '%' . $wpdb->esc_like( (string) $args['search'] ) . '%';
			$clauses[] = '(fields LIKE %s OR fields LIKE %s OR page_url LIKE %s OR page_title LIKE %s)';
			$values[]  = $like;
			$values[]  = '%' . $wpdb->esc_like( self::in_json( $args['search'] ) ) . '%'; // A name in Chinese is saved as codes.
			$values[]  = $like;
			$values[]  = $like;
		}

		$where_sql = $clauses ? ( 'WHERE ' . implode( ' AND ', $clauses ) ) : '';
		return array( $where_sql, $values );
	}

	/**
	 * Is this a real calendar day?
	 *
	 * @param mixed $day 'Y-m-d'.
	 * @return bool
	 */
	public static function is_day( $day ) {
		return is_scalar( $day ) && preg_match( '/^(\d{4})-(\d{2})-(\d{2})$/', trim( (string) $day ), $m ) && checkdate( (int) $m[2], (int) $m[3], (int) $m[1] );
	}

	/**
	 * A site-local 'Y-m-d' plus a time of day, as the GMT 'Y-m-d H:i:s' the
	 * submitted_at column stores.
	 *
	 * The day is validated as a REAL calendar date before conversion, not just
	 * shape-checked: WordPress's get_gmt_from_date() never fails - it returns
	 * the Unix epoch for an unparseable string and rolls '2026-02-30' over to
	 * March - and on the privacy-delete path an epoch lower bound would widen a
	 * DELETE to the whole table. An invalid day is returned as the raw string
	 * with the time appended, which MySQL compares as text and which matches
	 * nothing sensible - the pre-1.1.1 behaviour, and never a wider range.
	 *
	 * @param string $day  Site-local 'Y-m-d'.
	 * @param string $time 'H:i:s' edge of that day.
	 * @return string GMT 'Y-m-d H:i:s'.
	 */
	public static function local_day_edge_to_gmt( $day, $time ) {
		$day   = trim( (string) $day );
		$local = $day . ' ' . $time;
		if ( ! self::is_day( $day ) ) {
			return $local;
		}
		return get_gmt_from_date( $local, 'Y-m-d H:i:s' );
	}

	/**
	 * A stored GMT submitted_at rendered in the site's timezone.
	 *
	 * Parsed strictly first: get_date_from_gmt() renders garbage as the epoch
	 * and '' as "now", so an unparseable value is handed back verbatim rather
	 * than dressed up as a real time.
	 *
	 * @param string $gmt    'Y-m-d H:i:s' as stored.
	 * @param string $format PHP date format.
	 * @return string Site-local; the raw value if it cannot be parsed.
	 */
	public static function local_time( $gmt, $format = 'Y-m-d H:i' ) {
		$gmt = (string) $gmt;
		$dt  = DateTimeImmutable::createFromFormat( '!Y-m-d H:i:s', $gmt, new DateTimeZone( 'UTC' ) );
		if ( ! $dt || $dt->format( 'Y-m-d H:i:s' ) !== $gmt ) {
			return $gmt;
		}
		return get_date_from_gmt( $gmt, $format );
	}

	/**
	 * Whitelist the orderby column (never interpolate raw user input into SQL).
	 *
	 * @param string $orderby Requested column.
	 * @return string
	 */
	protected static function sanitize_orderby( $orderby ) {
		$allowed = array( 'id', 'submitted_at', 'form_id', 'page_id', 'is_spam', 'status', 'utm_source', 'utm_campaign' );
		return in_array( $orderby, $allowed, true ) ? $orderby : 'submitted_at';
	}

	/**
	 * Decode a raw DB row for callers: JSON `fields` -> array, binary `ip` ->
	 * human string.
	 *
	 * @param array $row Raw row (ARRAY_A).
	 * @return array
	 */
	protected static function decode_row( array $row ) {
		if ( isset( $row['fields'] ) && is_string( $row['fields'] ) && '' !== $row['fields'] ) {
			$decoded       = json_decode( $row['fields'], true );
			$row['fields'] = is_array( $decoded ) ? $decoded : array();
			if ( ! is_array( $decoded ) ) {
				$row['broken'] = true; // Cut off by a bad backup, for example. DFV_Marks must not write over what is left.
			}
		} else {
			$row['fields'] = array();
		}

		if ( ! empty( $row['ip'] ) ) {
			$human       = @inet_ntop( $row['ip'] ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			$row['ip']   = ( false !== $human ) ? $human : '';
		} else {
			$row['ip'] = '';
		}

		return $row;
	}
}
