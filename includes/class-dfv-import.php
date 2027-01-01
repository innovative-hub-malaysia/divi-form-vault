<?php
/**
 * One-click importer from the plugins that kept the enquiries before: "Divi Contact Form DB" and "Advanced CF7 DB".
 * A website can have both. Then one click copies one after the other.
 *
 * How each of them saves an enquiry is in the folder `import`, one file for each kind. Here is what is the same for all:
 * which ones are there, copying in pieces, and never anything twice. An unknown variant can be pinned with the filter
 * `dfv_legacy_source`.
 *
 * What must always be true:
 *   - Idempotent: every imported row carries a `_legacy_ref`; re-running
 *     skips refs that already exist. Never double-imports, and never brings
 *     back what was deleted here (COPIED_OPTION).
 *   - Read-only on the old data: never deletes or mutates it (reversible).
 *   - Old rows get NO attribution (the old plugin never captured it).
 *
 * @package FormVault
 */

defined( 'ABSPATH' ) || exit;

require_once __DIR__ . '/import/class-dfv-import-divi.php';
require_once __DIR__ . '/import/class-dfv-import-cf7db.php';
require_once __DIR__ . '/import/class-dfv-import-other.php';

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
	 * Post types of the old plugins. The first two are known, see DFV_Import_Divi. The others are guesses for plugins of the
	 * same kind, see DFV_Import_Other.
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
			$src          = array(
				'type' => 'cpt',
				'name' => $cpt,
			);
			$count        = self::count_source( $src );
			self::$unread = self::$unread || null === $count;
			if ( $count > ( $best ? $best['count'] : 0 ) ) {
				$best = $src + array( 'count' => $count );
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
	public static function check_read( $failed = false ) {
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
					$state['diag'][] = array( 'reason' => 'no readable fields' ) + DFV_Import_Other::describe( (int) $legacy['id'] );
				}
				continue;
			}

			$id = self::copy_one( $legacy, $ref );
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
	 * Save one entry of the old plugin in Form Vault. Without campaign and device: the old plugins never had them.
	 *
	 * @param array  $legacy Entry, see read().
	 * @param string $ref    Its mark.
	 * @return int|false Number of the enquiry, false when the database refused it.
	 */
	protected static function copy_one( array $legacy, $ref ) {
		$fields = array();
		foreach ( $legacy['fields'] as $key => $value ) {
			$fields[ '_' === substr( (string) $key, 0, 1 ) ? DFV_Capture::field_key( $key, $fields + $legacy['fields'] ) : $key ] = $value; // Never one of our own notes, see there.
		}
		$fields['_legacy_ref'] = $ref;
		if ( empty( $legacy['ip'] ) ) {
			unset( $legacy['ip'] );
		}
		if ( empty( $legacy['page_title'] ) ) {
			$legacy['page_title'] = $legacy['page_id'] ? get_the_title( $legacy['page_id'] ) : '';
		}
		return DFV_Store::insert(
			array(
				'source' => self::SOURCE_KEY,
				'fields' => $fields,
				'status' => 'read', // Not a new lead.
			) + $legacy
		);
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
	 * commas do not count here. And two things it keeps in another way, see DFV_Import_CF7DB::twin().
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
			$texts = $plain( self::CF7DB[0] === $type ? DFV_Import_CF7DB::twin( $legacy, $row ) : $legacy['fields'] );
			if ( $texts && ! array_diff( $texts, $plain( $row['fields'] ) ) ) {
				return (int) $row['id'];
			}
		}
		return 0;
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
	public static function posts( $cpt, $after ) {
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
	public static function post_time( $post ) {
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
	 * Normalise a maybe-anything stored value into an array.
	 * Accepts: array (returned as-is), serialised PHP, JSON, slashed JSON.
	 *
	 * @param mixed $value Stored value.
	 * @return array
	 */
	public static function to_array( $value ) {
		if ( is_string( $value ) && '' !== trim( $value ) ) {
			$text  = trim( $value );
			$value = is_serialized( $text ) ? self::unpack( $text ) : json_decode( $text, true );
			if ( null === $value ) {
				$value = json_decode( stripslashes( $text ), true ); // Many plugins save it with backslashes.
			}
		}
		return is_array( $value ) ? $value : array();
	}

	/**
	 * The next entries of a source.
	 *
	 * @param array $src   Descriptor.
	 * @param int   $after Where the last piece ended.
	 * @return array[] id, fields, form_id, form_name, page_id, page_url, submitted_at (GMT), and sometimes page_title, ip,
	 *                 user_id.
	 * @throws RuntimeException See check_read().
	 */
	protected static function read( array $src, $after ) {
		if ( self::CF7DB[0] === $src['type'] ) {
			$rows = DFV_Import_CF7DB::rows( $after );
		} elseif ( 'cpt' !== $src['type'] ) {
			$rows = DFV_Import_Other::table( $src['name'], $after );
		} elseif ( 'divi_cf_db' === $src['name'] ) {
			$rows = DFV_Import_Divi::sb( $after );
		} elseif ( 'lwp_form_submission' === $src['name'] ) {
			$rows = DFV_Import_Divi::lwp( $after );
		} else {
			$rows = DFV_Import_Other::posts( $src['name'], $after );
		}
		$blank = array(
			'form_id'   => '',
			'form_name' => '',
			'page_id'   => 0,
			'page_url'  => '',
		);
		return array_map(
			static function ( $row ) use ( $blank ) {
				return $row + $blank;
			},
			$rows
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
