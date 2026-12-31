<?php
/**
 * One-click importer from the plugins that kept the enquiries before: "Divi Contact Form DB" and "Advanced CF7 DB".
 * A website can have both. Then one click copies one after the other.
 *
 * ========================= KNOWN SOURCES =================================
 * First deployment site (confirmed 2026-07-28): the premium "Divi Contact Form DB"
 * (divicontactformdb.com) storing a CPT `divi_cf_db` - handled by the
 * adaptive generic CPT mapper (read_cpt_rows).
 *
 * Also verified from source - wp.org "Contact Form DB Divi" v1.4.1 (slug
 * contact-form-db-divi, backend menu "Divi Form DB") stores:
 *
 *   - CPT `lwp_form_submission` (post_status publish, post_date = submitted)
 *   - meta `processed_fields_values`  : field_id => [ 'label', 'value' ]
 *   - meta `additional_details`      : page_id / page_name / page_url /
 *                                      date_submitted (site-local) /
 *                                      read_status / contact_form_id
 *   - meta `lwp_cfdb_contact_form_unique_id`, `lwp_cfdb_page_id`
 *
 * read_lwp_rows() maps that shape exactly. The generic table/CPT heuristics
 * below remain as fallbacks for other "form DB" variants; a different
 * variant can still be pinned via the `dfv_legacy_source` filter.
 *
 * "Advanced CF7 DB" (wp.org, folder advanced-cf7-db, new name "Vsourz Form
 * Entries for Contact Form 7") has two tables, see read_cf7db_rows(). The code
 * of its versions 1.3.0 to 2.1.8 was read on 2026-12-31.
 * =========================================================================
 *
 * Non-negotiables (SPEC 5.1b):
 *   - Idempotent: every imported row carries a `_legacy_ref`; re-running
 *     skips refs that already exist. Never double-imports, and never brings
 *     back what was deleted here (COPIED_OPTION).
 *   - Read-only on the old data: never deletes or mutates it (reversible).
 *   - Old rows get NO attribution (the old plugin never captured it).
 *
 * @package FormVault
 */

defined( 'ABSPATH' ) || exit;

/**
 * Class DFV_Import
 */
class DFV_Import {

	/**
	 * Value stored in the `source` column for imported rows.
	 */
	const SOURCE_KEY = 'legacy';

	/**
	 * Option holding the import state (done flag + last-run counts).
	 */
	const STATE_OPTION = 'dfv_import_state';

	/**
	 * Option: the numbers of the entries that were copied, or that Form Vault had saved itself. Only numbers. One that was
	 * deleted in Form Vault after that never comes back, for example because a person asked to be erased.
	 */
	const COPIED_OPTION = 'dfv_import_copied';

	/** Type and name of the source "Advanced CF7 DB". The name has no prefix of the tables: that can change when a website moves. */
	const CF7DB = array( 'cf7db', 'advanced-cf7-db' );

	/** Its tables, without the prefix. */
	const CF7DB_TABLES = array( 'cf7_vdata', 'cf7_vdata_entry' );

	/** Date of an entry when nobody knows its date. It must not look like a new one, and the clean-up leaves it alone. */
	const NO_DATE = '1970-01-01 00:00:00';

	/** Entries per page load. */
	const PIECE = 200;

	/** After so many entries COPIED_OPTION is saved. The server can stop PHP in the middle of a piece. */
	const SAVE = 25;

	/** Seconds between two copies of the same enquiry, at most. Sending the email can take a while. */
	const SAME_TIME = 300;

	/**
	 * CPT slugs known/plausible for the old plugin family.
	 *   - `divi_cf_db`          : the premium "Divi Contact Form DB"
	 *                             (divicontactformdb.com) - CONFIRMED on the first
	 *                             deployment site. Mapped by
	 *                             the adaptive generic mapper below.
	 *   - `lwp_form_submission` : wp.org "Contact Form DB Divi" - schema
	 *                             verified from source, exact mapper.
	 * The rest are fallbacks for other variants of the same family.
	 *
	 * @var array
	 */
	protected static $cpt_candidates = array( 'divi_cf_db', 'lwp_form_submission', 'divi_cfdb', 'divi_contact_form', 'divi_contact_message', 'et_contact_message', 'dcf_submission' );

	/**
	 * Table name LIKE patterns (without the WP prefix) - fallbacks for a
	 * variant that used a custom table (neither known plugin does).
	 *
	 * @var array
	 */
	protected static $table_candidates = array( 'divi_contact%', 'dcfdb%', 'divi_cfdb%', 'cfdb%' );

	/**
	 * Could sources() not read something? Then "nothing found" means nothing.
	 *
	 * @var bool
	 */
	protected static $unread = false;

	/**
	 * Current import state.
	 *
	 * @return array See blank().
	 */
	public static function state() {
		$state = get_option( self::STATE_OPTION, array() );
		return wp_parse_args( is_array( $state ) ? $state : array(), self::blank() );
	}

	/**
	 * State before the first piece.
	 *
	 * @return array
	 */
	protected static function blank() {
		return array(
			'done'       => false, // Did an import reach the end, at any time?
			'running'    => false, // Are there pieces left?
			'name'       => '', // The source that is copied now, or the last one.
			'last'       => 0, // Where the next piece starts.
			'ends'       => array(), // The sources that are done: name => where it ended.
			'total'      => 0, // Entries that were looked at.
			'source'     => 0, // Entries in the old plugins, counted at the end.
			'imported'   => 0,
			'dup'        => 0, // In Form Vault before.
			'gone'       => 0, // Copied before and deleted in Form Vault.
			'unmappable' => 0, // No text in it.
			'failed'     => 0, // The database refused it.
			'last_run'   => '',
			'diag'       => array(),
			'unsure'     => false, // Can one that was deleted under version 1 come back? See version_1().
		);
	}

	/**
	 * The old plugins that have entries on this website, also when they are switched off or deleted.
	 *
	 * @return array[] Descriptors: { type: 'cpt'|'table'|'cf7db', name: string, count: int }
	 */
	public static function sources() {
		/**
		 * Pin the legacy source once the real site has been inspected, e.g.:
		 *   add_filter( 'dfv_legacy_source', fn() => array( 'type' => 'table', 'name' => 'wp_divi_cfdb', 'count' => 0 ) );
		 * A pinned descriptor with count 0 is re-counted below.
		 */
		$pinned = apply_filters( 'dfv_legacy_source', null );
		if ( is_array( $pinned ) && ! empty( $pinned['type'] ) && ! empty( $pinned['name'] ) ) {
			$pinned['count'] = ! empty( $pinned['count'] ) ? (int) $pinned['count'] : (int) self::count_source( $pinned );
			return array( $pinned );
		}

		self::$unread = false;
		$cf7db        = array(
			'type'  => self::CF7DB[0],
			'name'  => self::CF7DB[1],
			'count' => self::has_cf7db() ? self::count_source( array( 'type' => self::CF7DB[0] ) ) : 0,
		);
		self::$unread = self::$unread || null === $cf7db['count'];
		return array_values( array_filter( array( self::divi_source(), $cf7db['count'] ? $cf7db : null ) ) );
	}

	/**
	 * Where the old plugin for Divi forms has its entries.
	 *
	 * @return array|null Descriptor.
	 */
	protected static function divi_source() {
		global $wpdb;

		// Pattern 1: a CPT. Pick the candidate with the most rows.
		$best = null;
		foreach ( self::$cpt_candidates as $cpt ) {
			$count = self::count_source(
				array(
					'type' => 'cpt',
					'name' => $cpt,
				)
			);

			self::$unread = self::$unread || null === $count;
			if ( $count > 0 && ( null === $best || $count > $best['count'] ) ) {
				$best = array(
					'type'  => 'cpt',
					'name'  => $cpt,
					'count' => $count,
				);
			}
		}
		if ( $best ) {
			return $best;
		}

		// Pattern 2: a custom table.
		foreach ( self::$table_candidates as $pattern ) {
			foreach ( self::tables( $wpdb->esc_like( $wpdb->prefix ) . $pattern ) as $table ) {
				// Never match our own table.
				if ( $table === DFV_Install::table_name() ) {
					continue;
				}
				$count = (int) $wpdb->get_var( "SELECT COUNT(*) FROM `{$table}`" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery -- table name from SHOW TABLES, backtick-quoted.
				if ( $count > 0 ) {
					return array(
						'type'  => 'table',
						'name'  => $table,
						'count' => $count,
					);
				}
			}
		}

		return null;
	}

	/**
	 * Tables with such a name.
	 *
	 * @param string $like Pattern for LIKE.
	 * @return string[]
	 */
	protected static function tables( $like ) {
		global $wpdb;
		$tables       = $wpdb->get_col( $wpdb->prepare( 'SHOW TABLES LIKE %s', $like ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		self::$unread = self::$unread || $wpdb->last_error;
		return (array) $tables;
	}

	/**
	 * Are the two tables of "Advanced CF7 DB" there?
	 *
	 * @return bool
	 */
	protected static function has_cf7db() {
		global $wpdb;
		foreach ( self::CF7DB_TABLES as $table ) {
			if ( ! self::tables( $wpdb->esc_like( $wpdb->prefix . $table ) ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Name of a source in the state, in COPIED_OPTION and in the marks. Never change how it is made.
	 *
	 * @param array $src Descriptor.
	 * @return string
	 */
	protected static function name( array $src ) {
		return $src['type'] . ':' . $src['name'];
	}

	/**
	 * Did "Advanced CF7 DB" keep files that visitors sent?
	 *
	 * @param array[] $srcs Descriptors.
	 * @return bool
	 */
	public static function has_files( array $srcs ) {
		return in_array( self::CF7DB[0], array_column( $srcs, 'type' ), true ) && DFV_Files::here();
	}

	/**
	 * Names of the old plugins, for a person.
	 *
	 * @param array[] $srcs Descriptors.
	 * @return string[]
	 */
	public static function plugins( array $srcs ) {
		$out = array();
		foreach ( $srcs as $src ) {
			$out[] = self::CF7DB[0] === $src['type'] ? 'Advanced CF7 DB' : 'Divi Contact Form DB';
		}
		return $out;
	}

	/**
	 * Count rows in a descriptor's source.
	 *
	 * @param array $src   Descriptor.
	 * @param int   $after Only those behind this place (see `last` in blank()).
	 * @return int|null Null when the database did not answer.
	 */
	protected static function count_source( array $src, $after = 0 ) {
		global $wpdb;
		if ( 'cpt' === $src['type'] ) {
			$count = $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type = %s AND post_status NOT IN ( 'trash', 'auto-draft' ) AND ID > %d", $src['name'], $after ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			return null === $count ? null : (int) $count;
		}
		if ( self::CF7DB[0] === $src['type'] ) {
			// That plugin itself shows what is in this table, also when the line in the other one is missing.
			$count = $wpdb->get_var( $wpdb->prepare( "SELECT COUNT( DISTINCT data_id ) FROM {$wpdb->prefix}cf7_vdata_entry WHERE data_id > %d", $after ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			return null === $count ? null : (int) $count;
		}
		$table = preg_replace( '/[^A-Za-z0-9_]/', '', (string) $src['name'] );
		$count = $wpdb->get_var( "SELECT COUNT(*) FROM `{$table}`" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
		return null === $count ? null : max( 0, (int) $count - $after );
	}

	/**
	 * Stop here when the last read failed. WordPress gives an empty list then, which looks like "nothing left".
	 *
	 * @param bool $failed Is it known already?
	 * @throws RuntimeException When it failed. run() makes a message of it.
	 */
	protected static function check_read( $failed = false ) {
		global $wpdb;
		if ( $failed || $wpdb->last_error ) {
			throw new RuntimeException( 'The database did not answer.' );
		}
	}

	/**
	 * Copy the next piece. A person starts it, and the page goes on by itself until all pieces are done.
	 *
	 * @return array State (see state()), and `error` when nothing could be done.
	 */
	public static function run() {
		$stopped = array( 'error' => __( 'The import stopped, because the database did not answer. Nothing is lost, and the old plugin was not switched off. Please press the button again under Settings > Data & Privacy.', 'form-vault' ) );
		$srcs    = self::sources();
		if ( self::$unread ) {
			return $stopped + self::state();
		}
		if ( ! $srcs ) {
			delete_option( self::STATE_OPTION );
			return array( 'error' => __( 'No enquiries of the old plugin were found.', 'form-vault' ) ) + self::state();
		}

		require_once ABSPATH . 'wp-admin/includes/class-wp-upgrader.php';
		if ( ! WP_Upgrader::create_lock( 'dfv_import', 5 * MINUTE_IN_SECONDS ) ) {
			return array( 'error' => __( 'The import is already running in another window. Please wait a few minutes.', 'form-vault' ) ) + self::state();
		}
		if ( function_exists( 'set_time_limit' ) ) {
			@set_time_limit( 300 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- best effort on shared hosting.
		}
		try {
			$state = self::piece( $srcs );
		} catch ( RuntimeException $e ) {
			return $stopped + self::state();
		} finally {
			WP_Upgrader::release_lock( 'dfv_import' );
		}
		if ( ! $state['running'] ) {
			DFV_Marks::fold();
			if ( self::complete( $state ) ) {
				/**
				 * Every enquiry of the old plugin is in Form Vault now. Fires each time the import comes to the end, also when
				 * nothing was new. When something was new, no old enquiry is known as checked any more, see
				 * form_vault_mark_checked().
				 */
				do_action( 'form_vault_import_complete' );
			}
		}
		return array( 'error' => '' ) + $state;
	}

	/**
	 * Remember copied entries before somebody deletes one. The first time, all of them: the website may have imported
	 * with version 1, which remembered nothing.
	 *
	 * @param string $and Which submissions, see DFV_Store::legacy_refs(). Empty = only that first time.
	 */
	public static function remember( $and = '' ) {
		global $wpdb;
		$copied = get_option( self::COPIED_OPTION );
		$first  = ! is_array( $copied );
		if ( ( ! $first && '' === $and ) || ! DFV_Install::table_exists() ) {
			return;
		}
		$refs = DFV_Store::legacy_refs( $first ? '' : $and );
		if ( $first && $wpdb->last_error ) {
			return; // Next time.
		}
		$new = $first ? array() : $copied;
		foreach ( array_keys( $refs ) as $ref ) {
			$cut = (int) strrpos( $ref, ':' );
			$new[ substr( $ref, 0, $cut ) ][ substr( $ref, $cut + 1 ) ] = 1;
		}
		if ( $first ) {
			$new = self::version_1( $new );
			if ( null === $new ) {
				return;
			}
		}
		if ( $new !== $copied ) {
			update_option( self::COPIED_OPTION, $new, false );
		}
	}

	/**
	 * Entries that version 1 copied and that were deleted in Form Vault before the update. When its import reached the end
	 * and nothing was left out, it had copied every entry of that day, also those in the trash. When not, nothing is
	 * guessed: the state says so, and the texts warn that one can come back.
	 *
	 * @param array $copied What is known from the submissions, see copied().
	 * @return array|null The same with those entries. Null when the database did not answer.
	 */
	protected static function version_1( array $copied ) {
		global $wpdb;
		$old = get_option( self::STATE_OPTION );
		if ( ! $copied && ! is_array( $old ) ) {
			return $copied; // Never imported.
		}
		$state = self::state();
		$whole = is_array( $old ) && ! isset( $old['name'] ) && $state['done'] && ! $state['failed'] && ! $state['unmappable'] && ( ! isset( $old['skipped'] ) || $old['skipped'] <= $state['dup'] );
		$srcs  = $whole ? self::sources() : array();
		$src   = $srcs ? $srcs[0] : null; // Version 1 knew only the plugins for Divi forms, and they come first.
		$name  = $src ? self::name( $src ) : '';
		$posts = array();
		if ( $src && 'cpt' === $src['type'] && ( ! $copied || isset( $copied[ $name ] ) ) ) {
			$posts = $wpdb->get_results( $wpdb->prepare( "SELECT ID, post_date, post_date_gmt FROM {$wpdb->posts} WHERE post_type = %s ORDER BY ID ASC", $src['name'] ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		}
		if ( $whole && ( self::$unread || $wpdb->last_error ) ) {
			return null;
		}
		if ( ! $posts ) {
			$state['unsure'] = true;
			update_option( self::STATE_OPTION, $state, false );
			return $copied;
		}

		// Up to the highest one that is still here. Behind it, only as many as version 1 counted, and none that is newer
		// than its import: the last ones may be deleted too, but one that was never copied must not get lost.
		$high = isset( $copied[ $name ] ) ? max( array_map( 'intval', array_keys( $copied[ $name ] ) ) ) : 0;
		foreach ( $posts as $i => $post ) {
			if ( (int) $post['ID'] <= $high || ( $i < self::there( $state ) && self::post_time( (object) $post ) <= $state['last_run'] ) ) {
				$copied[ $name ][ $post['ID'] ] = 1;
			}
		}
		return $copied;
	}

	/**
	 * The entries that were copied.
	 *
	 * @return array Name of the source => ( number => 1 ).
	 */
	protected static function copied() {
		$copied = get_option( self::COPIED_OPTION );
		return is_array( $copied ) ? $copied : array();
	}

	/**
	 * One piece. Every entry gets a mark (`_legacy_ref`), and one with a mark that is there already is not copied again.
	 *
	 * @param array[] $srcs Descriptors.
	 * @return array State.
	 * @throws RuntimeException When the database did not answer. The next call goes on from the last piece that was saved.
	 */
	protected static function piece( array $srcs ) {
		global $wpdb;
		$srcs  = array_combine( array_map( array( __CLASS__, 'name' ), $srcs ), $srcs );
		$state = self::state();
		if ( ! $state['running'] || ! isset( $srcs[ $state['name'] ] ) ) {
			$state = array(
				'running' => true,
				'name'    => key( $srcs ),
			) + self::blank();
			update_option( self::STATE_OPTION, $state, false );
		}
		$name = $state['name'];
		$src  = $srcs[ $name ];
		$rows = self::read( $src, (int) $state['last'] );
		$have = array();
		$live = array();
		if ( $rows ) {
			$have = DFV_Store::legacy_refs();
			self::check_read();
			$days = array_diff( array_column( $rows, 'submitted_at' ), array( '', self::NO_DATE ) );
			$live = $days ? DFV_Store::live_between( min( $days ), max( $days ), self::SAME_TIME ) : array();
			self::check_read();
		}

		$copied  = self::copied();
		$copied += array( $name => array() );
		$known   = array(); // In Form Vault already.
		foreach ( $rows as $legacy ) {
			$own = $legacy['fields'] ? self::saved_live( $legacy, $live, $src['type'] ) : 0;
			if ( $own && self::CF7DB[0] === $src['type'] ) {
				DFV_Files::note( $own, $legacy['fields'] );
			}
			if ( $own || isset( $have[ $name . ':' . $legacy['id'] ] ) ) {
				$known[ $legacy['id'] ]           = 1;
				$copied[ $name ][ $legacy['id'] ] = 1;
			}
		}
		update_option( self::COPIED_OPTION, $copied, false );

		$new = 0;
		foreach ( $rows as $legacy ) {
			$ref           = $name . ':' . $legacy['id'];
			$state['last'] = 'table' === $src['type'] ? $state['last'] + 1 : (int) $legacy['id'];
			$state['total']++;
			if ( isset( $known[ $legacy['id'] ] ) ) {
				$state['dup']++;
				continue;
			}
			if ( isset( $copied[ $name ][ $legacy['id'] ] ) ) {
				$state['gone']++;
				continue;
			}
			if ( empty( $legacy['fields'] ) ) {
				// Could not map this row confidently - skip, never guess. But
				// SHOW why: the diagnostic makes the unknown schema visible in
				// the admin so the mapping can be pinned instead of re-guessed.
				$state['unmappable']++;
				if ( count( $state['diag'] ) < 3 && 'cpt' === $src['type'] ) {
					$state['diag'][] = array( 'reason' => 'no readable fields' ) + self::diagnose_post( (int) $legacy['id'] );
				}
				continue;
			}

			$fields = array();
			foreach ( $legacy['fields'] as $key => $value ) {
				$fields[ '_' === substr( (string) $key, 0, 1 ) ? DFV_Capture::field_key( $key, $fields + $legacy['fields'] ) : $key ] = $value; // Never one of our own notes, see there.
			}
			$fields['_legacy_ref'] = $ref;

			$id = DFV_Store::insert(
				array(
					'source'       => self::SOURCE_KEY,
					'form_id'      => $legacy['form_id'],
					'form_name'    => $legacy['form_name'],
					'page_id'      => $legacy['page_id'],
					'page_url'     => $legacy['page_url'],
					'page_title'   => ! empty( $legacy['page_title'] ) ? $legacy['page_title'] : ( $legacy['page_id'] ? get_the_title( $legacy['page_id'] ) : '' ),
					'fields'       => $fields,
					'user_id'      => isset( $legacy['user_id'] ) ? $legacy['user_id'] : 0,
					'status'       => 'read', // Historical rows arrive read, not as new leads.
					'submitted_at' => $legacy['submitted_at'],
					// No attribution and no device: the old plugins never captured them.
				) + ( ! empty( $legacy['ip'] ) ? array( 'ip' => $legacy['ip'] ) : array() )
			);

			if ( false === $id ) {
				$state['failed']++;
				if ( count( $state['diag'] ) < 3 ) {
					$state['diag'][] = array(
						'id'     => (int) $legacy['id'],
						'reason' => 'insert failed: ' . ( $wpdb->last_error ? $wpdb->last_error : '(no DB error reported)' ),
					);
				}
			} else {
				$state['imported']++;
				$copied[ $name ][ $legacy['id'] ] = 1;
				if ( 0 === ++$new % self::SAVE ) {
					update_option( self::COPIED_OPTION, $copied, false );
				}
			}
		}

		ksort( $copied[ $name ] );
		if ( $new ) {
			DFV_Marks::imported( min( array_column( $rows, 'submitted_at' ) ) );
			DFV_Cleanup::wait(); // Some may be older than the time that leads are kept. Show the notice now, not after the next clean-up.
		}
		update_option( self::COPIED_OPTION, $copied, false );
		update_option( self::STATE_OPTION, $state, false );

		if ( count( $rows ) < self::PIECE ) {
			// The end? Only when no old plugin has something behind its last one. A read can also give nothing by mistake.
			$ends = array( $name => $state['last'] ) + $state['ends'];
			$next = '';
			$all  = 0;
			foreach ( $srcs as $one => $src ) {
				$left  = self::count_source( $src, isset( $ends[ $one ] ) ? (int) $ends[ $one ] : 0 );
				$count = self::count_source( $src );
				self::check_read( null === $left || null === $count || ( $left && ! $rows && $one === $name ) );
				$all += $count;
				$next = $left && '' === $next ? $one : $next;
			}
			$state['ends'] = $ends;
			if ( '' !== $next ) {
				$state['name'] = $next;
				$state['last'] = isset( $ends[ $next ] ) ? $ends[ $next ] : 0;
			} else {
				$state['running']  = false;
				$state['done']     = true;
				$state['source']   = $all;
				$state['last_run'] = current_time( 'mysql', true );
			}
			update_option( self::STATE_OPTION, $state, false );
		}
		return $state;
	}

	/**
	 * The import in numbers, for form_vault_import_status(). Nothing about a person. It starts nothing.
	 *
	 * @return array
	 */
	public static function numbers() {
		$srcs  = self::sources();
		$state = self::state();
		$ends  = array( $state['name'] => $state['last'] ) + $state['ends'];
		$known = 0;
		$rest  = 0; // How many it has not looked at yet.
		foreach ( $srcs as $src ) {
			$name   = self::name( $src );
			$left   = self::count_source( $src, isset( $ends[ $name ] ) ? (int) $ends[ $name ] : 0 );
			$rest   = null === $left || null === $rest ? null : $rest + $left;
			$known += isset( $ends[ $name ] ) ? 1 : 0;
		}
		$state = $srcs && ! $known ? self::blank() : $state; // It was another old plugin.
		$whole = $known === count( $srcs ); // Not when an old plugin was found after the import.
		$there = self::there( $state ) + (int) $state['gone'];
		return array(
			'found'    => (int) array_sum( array_column( $srcs, 'count' ) ),
			'plugins'  => self::plugins( $srcs ),
			'readable' => ! self::$unread && null !== $rest,
			'running'  => (bool) $state['running'],
			'done'     => $state['done'] && $whole,
			'complete' => ! self::$unread && 0 === $rest && $whole && self::complete( $state ),
			'moved'    => $there,
			'left'     => $state['done'] ? max( 0, (int) $state['total'] - $there ) : 0,
		);
	}

	/**
	 * How many of the entries that were looked at are in Form Vault.
	 *
	 * @param array $state State.
	 * @return int
	 */
	public static function there( array $state ) {
		return (int) $state['imported'] + (int) $state['dup'];
	}

	/**
	 * How many entries appeared behind the import, for example out of the trash of the old plugin.
	 *
	 * @param array $state State.
	 * @return int
	 */
	public static function late( array $state ) {
		return max( 0, (int) $state['source'] - (int) $state['total'] );
	}

	/**
	 * Is nothing missing? One that was deleted here on purpose is not missing.
	 *
	 * @param array $state State.
	 * @return bool
	 */
	public static function complete( array $state ) {
		return $state['done'] && ! self::late( $state ) && self::there( $state ) + (int) $state['gone'] === (int) $state['total'];
	}

	/**
	 * Did Form Vault save this entry itself? When both plugins are on, both save the same enquiry within seconds.
	 *
	 * "Advanced CF7 DB" puts several answers of one field on lines of their own, Form Vault puts a comma between them. So
	 * commas do not count here. And two things it keeps in another way, see cf7db_twin().
	 *
	 * @param array   $legacy Entry of the old plugin.
	 * @param array[] $live   Submissions that came in live around that time.
	 * @param string  $type   Kind of the old plugin.
	 * @return int Number of the submission, only when every text of the entry is in it, so nothing gets lost. 0 = no.
	 */
	protected static function saved_live( array $legacy, array $live, $type ) {
		$plain = static function ( $fields ) {
			return preg_replace( '/[\s,]+/u', ' ', self::texts( $fields ) );
		};
		foreach ( $live as $row ) {
			if ( abs( strtotime( $row['submitted_at'] . ' UTC' ) - strtotime( $legacy['submitted_at'] . ' UTC' ) ) > self::SAME_TIME ) {
				continue;
			}
			$texts = $plain( self::CF7DB[0] === $type ? self::cf7db_twin( $legacy, $row ) : $legacy['fields'] );
			if ( $texts && ! array_diff( $texts, $plain( $row['fields'] ) ) ) {
				return (int) $row['id'];
			}
		}
		return 0;
	}

	/**
	 * The fields of an entry of "Advanced CF7 DB", without the two things that Form Vault's own copy of the same enquiry has
	 * in another way. Everything else stays, so a text that is only in the old plugin is never passed over.
	 *
	 * - the answer to a captcha or a quiz. Form Vault does not store it, so its copy has no such field at all.
	 * - the address of a file. Form Vault has the name there: "plan.txt" for ".../plan2026123102.txt" or ".../plan-2.txt".
	 *
	 * @param array $legacy Entry of the old plugin.
	 * @param array $row    Submission that came in live.
	 * @return array Empty when it is another form.
	 */
	protected static function cf7db_twin( array $legacy, array $row ) {
		if ( 'cf7' !== $row['source'] || (string) $row['form_id'] !== $legacy['form_id'] ) {
			return array();
		}
		$fields = $legacy['fields'];
		foreach ( $fields as $key => $value ) {
			if ( ! isset( $row['fields'][ $key ] ) ) {
				if ( preg_match( '/captcha|quiz/', $key ) ) {
					unset( $fields[ $key ] );
				}
			} elseif ( false !== strpos( $value, '/' . DFV_Files::FOLDER . '/' ) && self::same_file( $value, $row['fields'][ $key ] ) ) {
				unset( $fields[ $key ] );
			}
		}
		return $fields;
	}

	/**
	 * Is this the address of the copy that the old plugin made of a file? It writes something behind the name.
	 *
	 * @param string $address Address of the copy.
	 * @param mixed  $names   What Form Vault saved in the same field: the name of the file, or several.
	 * @return bool
	 */
	public static function same_file( $address, $names ) {
		$plain = static function ( $name ) {
			return (string) preg_replace( '/[^\p{L}\p{N}]+/u', '', strtolower( rawurldecode( $name ) ) );
		};
		foreach ( (array) $names as $name ) {
			$name = $plain( pathinfo( (string) $name, PATHINFO_FILENAME ) );
			if ( '' !== $name && 0 === strpos( $plain( wp_basename( $address ) ), $name ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Are these two copies of one enquiry? They have the same texts. When in doubt they are two: showing one twice is
	 * better than hiding somebody.
	 *
	 * @param array $a Fields.
	 * @param array $b Fields.
	 * @return bool
	 */
	public static function same_texts( array $a, array $b ) {
		$a = self::texts( $a );
		$b = self::texts( $b );
		return $a && ! array_diff( $a, $b ) && ! array_diff( $b, $a );
	}

	/**
	 * The texts of the fields as Form Vault cleans them, without empty ones. "-" is what the old plugin wrote for a field
	 * that was not sent.
	 *
	 * @param array $fields Fields.
	 * @return string[]
	 */
	protected static function texts( array $fields ) {
		$out = array();
		foreach ( $fields as $key => $value ) {
			$text = trim( (string) preg_replace( '/\s+/u', ' ', sanitize_textarea_field( is_array( $value ) ? implode( ', ', $value ) : (string) $value ) ) );
			if ( '_' !== substr( (string) $key, 0, 1 ) && '' !== $text && '-' !== $text ) {
				$out[] = $text;
			}
		}
		return $out;
	}

	/**
	 * The next entries of the old plugin. Not through WP_Query: the post type is unknown when the old plugin is off. What
	 * a person put in the trash stays there.
	 *
	 * @param string $cpt   Post type.
	 * @param int    $after Last ID that was looked at.
	 * @return object[]
	 * @throws RuntimeException See check_read().
	 */
	protected static function posts( $cpt, $after ) {
		global $wpdb;
		$posts = $wpdb->get_results( $wpdb->prepare( "SELECT ID, post_title, post_content, post_excerpt, post_parent, post_date, post_date_gmt FROM {$wpdb->posts} WHERE post_type = %s AND post_status NOT IN ( 'trash', 'auto-draft' ) AND ID > %d ORDER BY ID ASC LIMIT %d", $cpt, $after, self::PIECE ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		self::check_read();
		$ids = array_column( (array) $posts, 'ID' );
		update_meta_cache( 'post', $ids );
		if ( $wpdb->last_error ) {
			foreach ( $ids as $id ) {
				wp_cache_delete( $id, 'post_meta' ); // WordPress keeps "no fields" for them otherwise, and "Continue" would see that.
			}
			self::check_read( true );
		}
		return array_map(
			static function ( $post ) {
				$post['ID'] = (int) $post['ID'];
				return (object) $post;
			},
			(array) $posts
		);
	}

	/**
	 * When the entry was saved, GMT.
	 *
	 * @param object $post Post.
	 * @return string
	 */
	protected static function post_time( $post ) {
		return $post->post_date_gmt && '0000-00-00 00:00:00' !== $post->post_date_gmt ? $post->post_date_gmt : get_gmt_from_date( $post->post_date );
	}

	/**
	 * How many entries are in the trash of the old plugin for Divi forms. They are not copied. "Advanced CF7 DB" has no trash.
	 *
	 * @param array[] $srcs Descriptors.
	 * @return int
	 */
	public static function in_trash( array $srcs ) {
		global $wpdb;
		$count = 0;
		foreach ( $srcs as $src ) {
			$count += 'cpt' === $src['type'] ? (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type = %s AND post_status = 'trash'", $src['name'] ) ) : 0; // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		}
		return $count;
	}

	/**
	 * The next entries of a source.
	 *
	 * @param array $src   Descriptor.
	 * @param int   $after Where the last piece ended.
	 * @return array[] id, fields, form_id, form_name, page_id, page_url, submitted_at (GMT), and sometimes page_title, ip.
	 * @throws RuntimeException See check_read().
	 */
	protected static function read( array $src, $after ) {
		if ( self::CF7DB[0] === $src['type'] ) {
			return self::read_cf7db_rows( $after );
		}
		return 'cpt' === $src['type'] ? self::read_cpt_rows( $src['name'], $after ) : self::read_table_rows( $src['name'], $after );
	}

	/**
	 * Read "Advanced CF7 DB". Its tables:
	 *
	 *   cf7_vdata        id, created
	 *   cf7_vdata_entry  one line for each field: cf7_id (the form), data_id (= cf7_vdata.id), name, value. Besides the
	 *                    fields of the form: submit_time and submit_ip.
	 *
	 * It knows no page, and nothing about the email. A file is the address of a copy, see DFV_Files.
	 *
	 * @param int $after Last data_id that was looked at.
	 * @return array[]
	 * @throws RuntimeException See check_read().
	 */
	protected static function read_cf7db_rows( $after ) {
		global $wpdb;
		$ids = $wpdb->get_col( $wpdb->prepare( "SELECT DISTINCT data_id FROM {$wpdb->prefix}cf7_vdata_entry WHERE data_id > %d ORDER BY data_id ASC LIMIT %d", $after, self::PIECE ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		self::check_read();
		if ( ! $ids ) {
			return array();
		}
		$in    = implode( ',', array_map( 'intval', $ids ) );
		$lines = $wpdb->get_results( "SELECT cf7_id, data_id, name, value FROM {$wpdb->prefix}cf7_vdata_entry WHERE data_id IN ( {$in} ) ORDER BY id ASC", ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery -- integers only.
		self::check_read();
		$dates = array_column( (array) $wpdb->get_results( "SELECT id, created FROM {$wpdb->prefix}cf7_vdata WHERE id IN ( {$in} )", ARRAY_A ), 'created', 'id' ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery -- integers only.
		self::check_read();

		$own = array_fill_keys( array( 'submit_time', 'submit_ip' ), '' );
		$all = array();
		foreach ( $lines as $line ) {
			$id   = (int) $line['data_id'];
			$all += array(
				$id => array(
					'form'   => (int) $line['cf7_id'],
					'own'    => $own,
					'fields' => array(),
					'empty'  => true,
				),
			);
			$name  = htmlspecialchars_decode( (string) $line['name'], ENT_QUOTES );
			$value = self::undo_codes( (string) $line['value'] );
			if ( isset( $own[ $name ] ) ) {
				$all[ $id ]['own'][ $name ] = $value;
			} elseif ( ! preg_match( '/^(_wpcf7.*|g-recaptcha-response|h-captcha-response|cf-turnstile-response)$/', $name ) ) { // Nothing that a visitor wrote.
				$all[ $id ]['fields'][ DFV_Capture::field_key( $name, $all[ $id ]['fields'] ) ] = $value;
				$all[ $id ]['empty'] = $all[ $id ]['empty'] && '' === trim( $value );
			}
		}

		$rows = array();
		ksort( $all );
		foreach ( $all as $id => $one ) {
			$ips    = array_filter( array_map( 'trim', explode( ',', $one['own']['submit_ip'] ) ), array( __CLASS__, 'is_ip' ) );
			$rows[] = array(
				'id'           => $id,
				'fields'       => $one['empty'] ? array() : $one['fields'],
				'form_id'      => (string) $one['form'], // The same as in a new enquiry of this form, so they stand together.
				'form_name'    => self::cf7_form_name( $one['form'] ),
				'page_id'      => 0,
				'page_url'     => '',
				'ip'           => $ips && DFV_Settings::get( 'store_ip' ) ? reset( $ips ) : '',
				'submitted_at' => self::cf7db_time( $one['own']['submit_time'], isset( $dates[ $id ] ) ? (string) $dates[ $id ] : '' ),
			);
		}
		return $rows;
	}

	/**
	 * Is this an IP address?
	 *
	 * @param string $text Text.
	 * @return bool
	 */
	protected static function is_ip( $text ) {
		return (bool) filter_var( $text, FILTER_VALIDATE_IP );
	}

	/**
	 * Name of a form of Contact Form 7, also when Contact Form 7 is off.
	 *
	 * @param int $id Post ID.
	 * @return string
	 */
	protected static function cf7_form_name( $id ) {
		$post = get_post( $id );
		return $post && 'wpcf7_contact_form' === $post->post_type && '' !== $post->post_title ? $post->post_title : 'Form ' . (int) $id;
	}

	/**
	 * When "Advanced CF7 DB" saved an entry, GMT.
	 *
	 * The field `submit_time` is the local time. But up to version 1.9.2, with Contact Form 7 since 5.1, that plugin wrote GMT
	 * there by mistake. The column `created` is always GMT, so when both are the same, it was such an entry. `created` alone
	 * is not enough: for an entry that came from a file it is the time of that import.
	 *
	 * @param string $shown   Field submit_time.
	 * @param string $created Column created.
	 * @return string
	 */
	protected static function cf7db_time( $shown, $created ) {
		$unix = static function ( $text ) {
			return preg_match( '/^[12]\d{3}-\d\d-\d\d \d\d:\d\d:\d\d$/', $text ) ? (int) strtotime( $text . ' UTC' ) : 0;
		};
		$a = $unix( $shown );
		$b = $unix( $created );
		if ( $b > 0 && abs( $a - $b ) <= 2 * MINUTE_IN_SECONDS ) {
			return $created;
		}
		return $a > 0 ? get_gmt_from_date( $shown ) : ( $b > 0 ? $created : self::NO_DATE );
	}

	/**
	 * Up to version 1.8.7 "Advanced CF7 DB" saved a text with the codes of HTML: "Tan &amp; Sons". Only a text that is
	 * exactly what PHP makes of another one is turned back.
	 *
	 * @param string $text Text.
	 * @return string
	 */
	protected static function undo_codes( $text ) {
		foreach ( array( ENT_COMPAT, ENT_QUOTES ) as $quotes ) { // PHP 8.1 began to turn the single quote too.
			$plain = htmlspecialchars_decode( $text, $quotes );
			if ( $plain !== $text && htmlspecialchars( $plain, $quotes, 'UTF-8' ) === $text ) {
				return $plain;
			}
		}
		return $text;
	}

	/**
	 * Read "Contact Form DB Divi" (`lwp_form_submission`) rows - the VERIFIED
	 * shape, mapped exactly (see the header note).
	 *
	 * @param int $after Last post ID that was looked at.
	 * @return array[]
	 */
	protected static function read_lwp_rows( $after ) {
		$posts = self::posts( 'lwp_form_submission', $after );

		$rows = array();
		foreach ( $posts as $post ) {
			$processed = get_post_meta( $post->ID, 'processed_fields_values', true );
			$details   = get_post_meta( $post->ID, 'additional_details', true );
			$details   = is_array( $details ) ? $details : array();

			// field_id => [label, value] - same shape the live Divi hook hands
			// us, so key by the label slug exactly like the adapter does.
			$fields = array();
			if ( is_array( $processed ) ) {
				foreach ( $processed as $field_id => $payload ) {
					$key   = is_string( $field_id ) ? $field_id : 'field_' . (string) $field_id;
					$value = null;
					if ( is_array( $payload ) && array_key_exists( 'value', $payload ) ) {
						$value = $payload['value'];
						if ( ! empty( $payload['label'] ) && is_scalar( $payload['label'] ) ) {
							$label_key = sanitize_title( (string) $payload['label'] );
							if ( '' !== $label_key ) {
								$key = isset( $fields[ $label_key ] ) ? $label_key . '_' . $field_id : $label_key;
							}
						}
					} elseif ( is_scalar( $payload ) ) {
						$value = $payload;
					}
					if ( null !== $value ) {
						$fields[ $key ] = is_array( $value ) ? wp_json_encode( $value ) : (string) $value;
					}
				}
			}

			$form_id = (string) get_post_meta( $post->ID, 'lwp_cfdb_contact_form_unique_id', true );
			if ( '' === $form_id || '00000000-0000-0000-0000-000000000000' === $form_id ) {
				$form_id = ! empty( $details['contact_form_id'] ) ? (string) $details['contact_form_id'] : '';
			}

			$page_id = absint( get_post_meta( $post->ID, 'lwp_cfdb_page_id', true ) );
			if ( ! $page_id && ! empty( $details['page_id'] ) ) {
				$page_id = absint( $details['page_id'] );
			}

			// date_submitted is site-local time; convert to GMT for our column.
			$submitted = '';
			if ( ! empty( $details['date_submitted'] ) ) {
				$submitted = get_gmt_from_date( (string) $details['date_submitted'] );
			}
			if ( ! $submitted ) {
				$submitted = self::post_time( $post );
			}

			$rows[] = array(
				'id'           => $post->ID,
				'fields'       => $fields,
				'form_id'      => $form_id,
				'form_name'    => '',
				'page_id'      => $page_id,
				'page_url'     => ! empty( $details['page_url'] ) ? (string) $details['page_url'] : ( $page_id ? (string) get_permalink( $page_id ) : '' ),
				'submitted_at' => $submitted,
			);
		}
		return $rows;
	}

	/**
	 * Read the premium "Divi Contact Form DB" (`divi_cf_db`) rows - schema
	 * confirmed on the first deployment site 2026-07-28 (v2, via skip diagnostics):
	 *
	 * ONE wrapper meta `sb_divi_cfd` holds the whole record; inside it:
	 *   - data            : JSON LIST of { label, value } (nested string, may be slashed)
	 *   - extra           : JSON { submitted_on (page title), submitted_on_id (page id), ... }
	 *   - fields_original : field definitions - no lead value, skipped
	 *   - post            : raw POST dump incl. tokens - only read when data is empty
	 * In version 1.9.1 (its code was read on 2026-12-31) the whole record is a
	 * plain array, not JSON, and `data` is empty when a label has a quotation
	 * mark in it. The values are in `post` then.
	 *
	 * Siblings `sb_divi_cfd_read` (flag) / `sb_divi_cfd_email` (email copy,
	 * used as last-resort fallback). Submission time = post_date_gmt.
	 *
	 * @param int $after Last post ID that was looked at.
	 * @return array[]
	 */
	protected static function read_sb_rows( $after ) {
		$posts = self::posts( 'divi_cf_db', $after );

		$rows = array();
		foreach ( $posts as $post ) {
			// Unwrap the outer record (array | serialised | JSON | slashed).
			$wrap = self::to_array( get_post_meta( $post->ID, 'sb_divi_cfd', true ) );

			// The fields live in wrap.data - itself a nested JSON string.
			$fields = array();
			if ( isset( $wrap['data'] ) ) {
				$data = self::to_array( $wrap['data'] );
				foreach ( $data as $key => $field ) {
					$has             = is_array( $field ) && array_key_exists( 'value', $field );
					$label           = $has ? ( isset( $field['label'] ) && is_scalar( $field['label'] ) ? (string) $field['label'] : '' ) : (string) $key;
					$value           = $has ? $field['value'] : $field;
					$name            = DFV_Capture::field_key( DFV_Capture::label_key( $label ), $fields );
					$fields[ $name ] = is_array( $value ) ? wp_json_encode( $value ) : (string) $value;
				}
			}
			if ( empty( $fields ) && isset( $wrap['post'] ) ) {
				foreach ( self::to_array( $wrap['post'] ) as $key => $value ) {
					if ( is_scalar( $value ) && '' !== trim( (string) $value ) && preg_match( '/^et_pb_contact_(?!et_number_|captcha_|email_fields_|email_hidden_fields_)(.+)_\d+$/', $key, $m ) ) {
						$fields[ DFV_Capture::field_key( $m[1], $fields ) ] = (string) $value;
					}
				}
			}

			// Last resort: never lose the lead entirely - the email sibling
			// meta at least identifies the person.
			if ( empty( $fields ) ) {
				$email = (string) get_post_meta( $post->ID, 'sb_divi_cfd_email', true );
				if ( '' !== $email ) {
					$fields['email'] = $email;
				}
			}

			// Page context from wrap.extra (also nested).
			$page_id    = 0;
			$page_title = '';
			$extra      = isset( $wrap['extra'] ) ? self::to_array( $wrap['extra'] ) : array();
			if ( $extra ) {
				$page_id    = ! empty( $extra['submitted_on_id'] ) ? absint( $extra['submitted_on_id'] ) : 0;
				$page_title = ! empty( $extra['submitted_on'] ) && is_scalar( $extra['submitted_on'] ) ? (string) $extra['submitted_on'] : '';
			}

			$rows[] = array(
				'id'           => $post->ID,
				'fields'       => $fields,
				'form_id'      => '',
				'form_name'    => '', // The old plugin stored no form identity; post_title is just a timestamp.
				'page_id'      => $page_id,
				'page_title'   => $page_title,
				'page_url'     => $page_id ? (string) get_permalink( $page_id ) : '',
				'user_id'      => ! empty( $extra['submitted_by_id'] ) ? absint( $extra['submitted_by_id'] ) : 0,
				'submitted_at' => self::post_time( $post ),
			);
		}
		return $rows;
	}

	/**
	 * Normalise a maybe-anything stored value into an array.
	 * Accepts: array (returned as-is), serialised PHP, JSON, slashed JSON.
	 *
	 * @param mixed $value Stored value.
	 * @return array
	 */
	protected static function to_array( $value ) {
		if ( is_array( $value ) ) {
			return $value;
		}
		if ( ! is_string( $value ) ) {
			return array();
		}
		$value = trim( $value );
		if ( '' === $value ) {
			return array();
		}
		if ( is_serialized( $value ) ) {
			$maybe = self::unpack( $value );
			return is_array( $maybe ) ? $maybe : array();
		}
		$decoded = json_decode( $value, true );
		if ( null === $decoded ) {
			$decoded = json_decode( stripslashes( $value ), true );
		}
		return is_array( $decoded ) ? $decoded : array();
	}

	/**
	 * Read legacy CPT rows into the neutral legacy shape - the ADAPTIVE
	 * generic mapper (unknown variants).
	 *
	 * Strategy: harvest everything without knowing the exact schema.
	 *   - fields: decoded post_content blob (if any) + every meaningful
	 *     post-meta entry; serialised/JSON meta arrays are expanded, and
	 *     field_id => { label, value } wrappers (the shape Divi's own hook
	 *     produces, which DB plugins commonly store verbatim) are unwrapped
	 *     by decode_blob with label-aware keys.
	 *   - form / page / date: sniffed from meta-name patterns, with post
	 *     fields as fallbacks. Unmatched meta is never dropped - it simply
	 *     stays visible as a field, so no lead data is lost.
	 *
	 * @param string $cpt   Post type.
	 * @param int    $after Last post ID that was looked at.
	 * @return array[]
	 */
	protected static function read_cpt_rows( $cpt, $after ) {
		if ( 'lwp_form_submission' === $cpt ) {
			return self::read_lwp_rows( $after );
		}
		if ( 'divi_cf_db' === $cpt ) {
			return self::read_sb_rows( $after );
		}
		$posts = self::posts( $cpt, $after );

		$rows = array();
		foreach ( $posts as $post ) {
			$fields   = self::decode_blob( $post->post_content );
			$form_id  = '';
			$page_id  = 0;
			$page_url = '';
			$date     = '';

			$meta = get_post_meta( $post->ID );
			foreach ( (array) $meta as $key => $values ) {
				$raw = (string) reset( $values );
				if ( '' === $raw ) {
					continue;
				}
				$name = strtolower( ltrim( (string) $key, '_' ) );

				// Structural sniffing: form / page / date land in their own
				// columns instead of the fields map.
				if ( '' === $form_id && false !== strpos( $name, 'form' ) && ( false !== strpos( $name, 'id' ) || false !== strpos( $name, 'unique' ) ) ) {
					$form_id = $raw;
					continue;
				}
				if ( ! $page_id && ( false !== strpos( $name, 'page_id' ) || false !== strpos( $name, 'post_id' ) ) && is_numeric( $raw ) ) {
					$page_id = absint( $raw );
					continue;
				}
				if ( '' === $page_url && false !== strpos( $name, 'url' ) && 0 === strpos( $raw, 'http' ) ) {
					$page_url = $raw;
					continue;
				}
				if ( '' === $date && ( false !== strpos( $name, 'date' ) || false !== strpos( $name, 'submitted' ) ) && preg_match( '/^\d{4}-\d{2}-\d{2}/', $raw ) ) {
					$date = get_gmt_from_date( $raw ); // Plugin dates are site-local.
					continue;
				}

				// WP-internal noise that carries no lead value.
				if ( in_array( $name, array( 'edit_lock', 'edit_last', 'wp_old_slug', 'wp_old_date' ), true ) ) {
					continue;
				}

				// A serialised / JSON array meta = likely the fields payload.
				$decoded = self::decode_blob( $raw );
				if ( ! empty( $decoded ) ) {
					$fields = array_merge( $fields, $decoded );
					continue;
				}

				// Plain scalar meta becomes a field, keyed by the meta name.
				$fields[ sanitize_key( $name ) ] = $raw;
			}

			// Lossless fallback: some plugins store the submission as rendered
			// HTML/text in post_content (or excerpt) with no structured meta.
			// Never lose that - keep it whole as one readable field.
			if ( empty( $fields ) ) {
				$text = trim( wp_strip_all_tags( (string) $post->post_content ) );
				if ( '' === $text ) {
					$text = trim( wp_strip_all_tags( (string) $post->post_excerpt ) );
				}
				if ( '' !== $text ) {
					$fields['submission'] = $text;
				}
			}

			if ( '' === $date ) {
				$date = self::post_time( $post );
			}
			if ( ! $page_id && $post->post_parent ) {
				$page_id = (int) $post->post_parent;
			}
			if ( '' === $page_url && $page_id ) {
				$page_url = (string) get_permalink( $page_id );
			}

			$rows[] = array(
				'id'           => $post->ID,
				'fields'       => $fields,
				'form_id'      => $form_id,
				'form_name'    => $post->post_title ? (string) $post->post_title : '',
				'page_id'      => $page_id,
				'page_url'     => $page_url,
				'submitted_at' => $date,
			);
		}
		return $rows;
	}

	/**
	 * Read legacy custom-table rows into the neutral legacy shape.
	 *
	 * Column heuristics (TO-VERIFY): id from the primary/auto column; date from
	 * the first datetime-ish column; fields from a serialised/JSON blob column,
	 * else from all remaining scalar columns; form/page from name-alike columns.
	 *
	 * @param string $table Table name (from SHOW TABLES).
	 * @param int    $after Rows that were looked at.
	 * @return array[]
	 */
	protected static function read_table_rows( $table, $after ) {
		global $wpdb;

		$table   = preg_replace( '/[^A-Za-z0-9_]/', '', (string) $table );
		$columns = $wpdb->get_results( "DESCRIBE `{$table}`", ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
		if ( ! $columns ) {
			return array();
		}

		$id_col   = '';
		$date_col = '';
		$form_col = '';
		$page_col = '';
		foreach ( $columns as $col ) {
			$name = strtolower( $col['Field'] );
			$type = strtolower( (string) $col['Type'] );
			if ( '' === $id_col && ( 'auto_increment' === strtolower( (string) $col['Extra'] ) || 'pri' === strtolower( (string) $col['Key'] ) ) ) {
				$id_col = $col['Field'];
			}
			if ( '' === $date_col && ( false !== strpos( $type, 'datetime' ) || false !== strpos( $type, 'timestamp' ) || in_array( $name, array( 'date', 'created', 'created_at', 'submitted', 'submitted_at', 'date_added', 'time' ), true ) ) ) {
				$date_col = $col['Field'];
			}
			if ( '' === $form_col && in_array( $name, array( 'form_id', 'form', 'form_name', 'form_title' ), true ) ) {
				$form_col = $col['Field'];
			}
			if ( '' === $page_col && in_array( $name, array( 'post_id', 'page_id', 'page', 'post' ), true ) ) {
				$page_col = $col['Field'];
			}
		}

		if ( '' === $id_col ) {
			return array(); // No stable per-row ref => no idempotency => refuse.
		}

		$raw = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM `{$table}` ORDER BY `{$id_col}` ASC LIMIT %d OFFSET %d", self::PIECE, $after ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
		self::check_read();

		$rows = array();
		foreach ( (array) $raw as $r ) {
			$fields = array();

			// Prefer a serialised / JSON blob column.
			foreach ( $r as $col => $value ) {
				if ( ! is_string( $value ) || '' === $value ) {
					continue;
				}
				$decoded = self::decode_blob( $value );
				if ( ! empty( $decoded ) ) {
					$fields = $decoded;
					break;
				}
			}

			// Else: every scalar column that is not structural becomes a field.
			if ( empty( $fields ) ) {
				$structural = array( $id_col, $date_col, $form_col, $page_col );
				foreach ( $r as $col => $value ) {
					if ( in_array( $col, $structural, true ) || ! is_scalar( $value ) || '' === (string) $value ) {
						continue;
					}
					$fields[ sanitize_key( $col ) ] = (string) $value;
				}
			}

			$rows[] = array(
				'id'           => $r[ $id_col ],
				'fields'       => $fields,
				'form_id'      => $form_col && isset( $r[ $form_col ] ) ? (string) $r[ $form_col ] : '',
				'form_name'    => '',
				'page_id'      => $page_col && isset( $r[ $page_col ] ) ? absint( $r[ $page_col ] ) : 0,
				'page_url'     => $page_col && ! empty( $r[ $page_col ] ) ? (string) get_permalink( absint( $r[ $page_col ] ) ) : '',
				'submitted_at' => $date_col && ! empty( $r[ $date_col ] ) ? (string) $r[ $date_col ] : '',
			);
		}
		return $rows;
	}

	/**
	 * What does an unmappable legacy post actually contain? Shown in the
	 * Legacy import section so the schema stops being a black box.
	 *
	 * @param int $post_id Legacy post id.
	 * @return array { id, status, title, meta_keys, content_len, content_head }
	 */
	protected static function diagnose_post( $post_id ) {
		$post = get_post( $post_id );
		$meta = get_post_meta( $post_id );
		$head = $post ? wp_strip_all_tags( (string) $post->post_content ) : '';
		return array(
			'id'           => $post_id,
			'status'       => $post ? (string) $post->post_status : '(gone)',
			'title'        => $post ? (string) $post->post_title : '',
			'meta_keys'    => array_keys( (array) $meta ),
			'content_len'  => $post ? strlen( (string) $post->post_content ) : 0,
			'content_head' => substr( trim( preg_replace( '/\s+/', ' ', $head ) ), 0, 160 ),
		);
	}

	/**
	 * Unserialise a value of the old plugin, without objects. Such a value can be the text of a visitor, and PHP would
	 * run code of a class that he names in it.
	 *
	 * @param string $value Serialised value.
	 * @return mixed
	 */
	protected static function unpack( $value ) {
		return @unserialize( trim( $value ), array( 'allowed_classes' => false ) ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.PHP.DiscouragedPHPFunctions.serialize_unserialize -- broken data gives false.
	}

	/**
	 * Decode a serialised-PHP or JSON blob into a flat fields map, or array().
	 *
	 * @param string $blob Raw column / post_content value.
	 * @return array
	 */
	protected static function decode_blob( $blob ) {
		if ( ! is_string( $blob ) ) {
			return array();
		}
		$blob = trim( $blob );
		if ( '' === $blob ) {
			return array();
		}

		$data = null;
		if ( is_serialized( $blob ) ) {
			$data = self::unpack( $blob );
		} elseif ( '{' === $blob[0] || '[' === $blob[0] ) {
			$data = json_decode( $blob, true );
			if ( null === $data ) {
				// Meta values are often stored SLASHED (the first-deploy lesson: the
				// premium plugin's JSON came back as \"label\" and failed to
				// parse, so the whole blob landed as one raw string field).
				$data = json_decode( stripslashes( $blob ), true );
			}
		}

		if ( ! is_array( $data ) ) {
			return array();
		}

		$fields = array();
		foreach ( $data as $key => $value ) {
			$key = sanitize_key( (string) $key );
			if ( '' === $key ) {
				continue;
			}
			if ( is_array( $value ) ) {
				// One nesting level: the { label, value } wrapper Divi's hook
				// produces. Prefer the human label as the key (same as the
				// live adapter), fall back to the raw field id.
				if ( ! empty( $value['label'] ) && is_scalar( $value['label'] ) ) {
					$label_key = sanitize_title( (string) $value['label'] );
					if ( '' !== $label_key && ! isset( $fields[ $label_key ] ) ) {
						$key = $label_key;
					}
				}
				$value = isset( $value['value'] ) ? $value['value'] : wp_json_encode( $value );
			}
			if ( is_scalar( $value ) ) {
				$fields[ $key ] = (string) $value;
			}
		}
		return $fields;
	}

	/**
	 * The old plugins that are switched on. Only the kinds that are in question: importing from one is no reason to switch
	 * the other one off.
	 *
	 * @param string[] $names Names of sources, or their types.
	 * @return string[] Plugin files.
	 */
	public static function active_plugins( array $names ) {
		$folders = array(); // Parts of the names of their folders.
		foreach ( $names as $name ) {
			// 'contact-form-db-divi' = the verified wp.org plugin; the rest cover name variants of the same family.
			$folders = array_merge( $folders, 0 === strpos( $name, self::CF7DB[0] ) ? array( 'advanced-cf7-db/' ) : array( 'contact-form-db-divi', 'divi-contact-form-db', 'divi-contact-db', 'divi-cfdb' ) );
		}
		$out = array();
		foreach ( (array) get_option( 'active_plugins', array() ) as $file ) {
			$slug = str_replace( '_', '-', strtolower( (string) $file ) ); // One of them has the folder sb_divi_contact_form_db.
			foreach ( $folders as $folder ) {
				if ( false !== strpos( $slug, $folder ) ) {
					$out[ $slug ] = $file;
				}
			}
		}
		return array_values( $out );
	}

	/**
	 * Try to switch the old plugins off that this import copied from. Never deletes them or their data.
	 *
	 * @param array $state State of the import.
	 * @return int How many were switched off. 0 also when one could not be.
	 */
	public static function switch_off( array $state ) {
		$files = self::active_plugins( array_keys( $state['ends'] ) );
		if ( ! $files ) {
			return 0;
		}
		if ( ! function_exists( 'deactivate_plugins' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
		foreach ( $files as $file ) {
			deactivate_plugins( $file );
		}
		return self::active_plugins( array_keys( $state['ends'] ) ) ? 0 : count( $files );
	}
}
