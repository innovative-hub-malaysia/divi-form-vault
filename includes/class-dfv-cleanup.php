<?php
/**
 * Daily clean-up: form tests after 30 days, and leads after the time that is set under Data & Privacy (5 years, unless
 * a person chose something else).
 *
 * No lead goes out of the blue. A notice says how many will go, and when, and then 30 days go by. This wait starts:
 *
 *   - on the first page load with this version, on every website,
 *   - when a person chooses a shorter time, or a number of years instead of "keep",
 *   - when old leads appear that were not there the day before (an import, a table from a backup),
 *   - when the clean-up did not run for more than 30 days (an old backup of the whole database, the plugin was switched
 *     off). But never twice without a deletion in between, because the old leads of a website with few visitors must go
 *     too.
 *
 * After the wait a lead goes on the day it gets too old. The notice says that too.
 *
 * Form Vault stores no uploaded files. A lead has only the name of a file. One exception: a lead from the old plugin
 * "Advanced CF7 DB" has a file in the folder of that plugin, and that file goes with it, see DFV_Files. Other files of a
 * form plugin or of the media library are never touched.
 *
 * @package FormVault
 */

defined( 'ABSPATH' ) || exit;

/**
 * Class DFV_Cleanup
 */
class DFV_Cleanup {

	const HOOK = 'dfv_cleanup';

	/**
	 * Option: what was announced, and what the last clean-up saw. Without it no lead is deleted.
	 *   years  the time that leads are kept, 0 = until a person deletes them
	 *   start  Unix time of the first deletion
	 *   limit  leads from before this moment were too old at the last clean-up (GMT), empty when years is 0
	 *   rest   how many of them were still there after it
	 *   ran    Unix time of the last clean-up
	 *   gap    1 = a wait started because the clean-up did not run for a long time, and no deletion came after it
	 */
	const PLAN_OPTION = 'dfv_delete_plan';

	/** Option: what was deleted, one line per day. Only dates and numbers. */
	const LOG_OPTION = 'dfv_cleanup_log';

	/** Days between the notice and the first deletion. */
	const WAIT_DAYS = 30;

	/** More days than this without a clean-up start a new wait. */
	const GAP_DAYS = 30;

	/** Rows per day, leads and form tests together. Many old leads go in pieces, so that no website gets slow. */
	const PIECE = 500;

	/** Lines in the log. */
	const LOG_LINES = 60;

	/**
	 * Hooks. The timer repairs itself: a website that updates by itself never runs the activation.
	 */
	public static function init() {
		self::sync();
		add_action( self::HOOK, array( __CLASS__, 'run' ) );
		add_action( 'admin_notices', array( __CLASS__, 'notice' ) );
		if ( ! wp_next_scheduled( self::HOOK ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', self::HOOK );
		}
	}

	/**
	 * Compare the plan with the setting. A first plan and a shorter time start the wait, a longer time does not.
	 */
	public static function sync() {
		$plan  = self::plan();
		$years = self::years();
		if ( ! $plan || ( $years && ( ! $plan['years'] || $years < $plan['years'] ) ) ) {
			self::wait();
		} elseif ( $years !== $plan['years'] ) {
			$rest = $plan['rest'];
			self::save_plan( $plan['start'], $plan['ran'], $plan['gap'] );
			$plan = self::plan();
			if ( $plan['rest'] > $rest ) {
				self::save_plan( $plan['start'], $plan['ran'], $plan['gap'], $rest ); // These appeared since the last clean-up. It has to see that.
			}
		}
	}

	/**
	 * Announce: no deletion of leads in the next 30 days.
	 *
	 * @param bool $gap Because the clean-up did not run for a long time?
	 */
	public static function wait( $gap = false ) {
		$plan = self::plan();
		self::save_plan( time() + self::WAIT_DAYS * DAY_IN_SECONDS, time(), $gap || ( $plan && $plan['gap'] ) ? 1 : 0 );
	}

	/**
	 * Save the plan for the time that is set now.
	 *
	 * @param int      $start Unix time of the first deletion.
	 * @param int      $ran   Unix time of the last clean-up.
	 * @param int      $gap   See PLAN_OPTION.
	 * @param int|null $rest  Leads that are too old already. Null = count them.
	 */
	protected static function save_plan( $start, $ran, $gap = 0, $rest = null ) {
		$years = self::years();
		$limit = $years ? self::limit( $years, time() ) : '';
		if ( null === $rest ) {
			$rest = $years ? DFV_Store::count_older( $limit ) : 0;
		}
		update_option( self::PLAN_OPTION, compact( 'years', 'start', 'limit', 'rest', 'ran', 'gap' ) );
	}

	/**
	 * The plan, or null when there is none or it is broken.
	 *
	 * @return array|null
	 */
	protected static function plan() {
		$plan = get_option( self::PLAN_OPTION );
		if ( ! is_array( $plan ) ) {
			return null;
		}
		foreach ( array( 'years', 'start', 'rest', 'ran', 'gap' ) as $key ) {
			if ( ! isset( $plan[ $key ] ) || ! is_int( $plan[ $key ] ) ) {
				return null;
			}
		}
		$limit = isset( $plan['limit'] ) ? $plan['limit'] : null;
		return $plan['start'] > 0 && ( $plan['years'] ? is_string( $limit ) && DFV_Store::is_day( substr( $limit, 0, 10 ) ) : '' === $limit ) ? $plan : null;
	}

	/**
	 * When the deletion of leads starts.
	 *
	 * @return int Unix time, 0 = not known, so nothing is deleted.
	 */
	public static function start() {
		$plan = self::plan();
		return $plan ? $plan['start'] : 0;
	}

	/**
	 * The choices for how long leads are kept.
	 *
	 * @return array Years => label. 0 = until a person deletes them.
	 */
	public static function choices() {
		$out = array();
		for ( $years = 1; $years <= 10; $years++ ) {
			/* translators: %d: number of years. */
			$out[ $years ] = sprintf( _n( '%d year', '%d years', $years, 'form-vault' ), $years );
		}
		$out[0] = __( 'Keep until I delete them', 'form-vault' );
		return $out;
	}

	/**
	 * The saved choice, or 0 for everything that is not one of the choices: a broken setting never deletes a lead.
	 *
	 * @param mixed $years Setting.
	 * @return int
	 */
	public static function valid( $years ) {
		return ( is_int( $years ) || is_string( $years ) ) && ctype_digit( (string) $years ) && $years <= 10 ? (int) $years : 0;
	}

	/**
	 * How long this website keeps its leads.
	 *
	 * @return int Years, 0 = until a person deletes them.
	 */
	public static function years() {
		return self::valid( DFV_Settings::get( 'keep_years' ) );
	}

	/**
	 * Leads from before this moment are too old.
	 *
	 * @param int $years Years.
	 * @param int $at    Unix time to count back from.
	 * @return string GMT date and time.
	 */
	public static function limit( $years, $at ) {
		return gmdate( 'Y-m-d H:i:s', strtotime( "-$years years", $at ) );
	}

	/**
	 * Once a day.
	 */
	public static function run() {
		DFV_Marks::fold(); // On a website where nobody opens wp-admin.
		DFV_Files::clean(); // What could not be deleted before.
		self::sync();
		$plan = self::plan();
		$left = self::PIECE - self::deleted_today();
		$gone = DFV_Store::delete_older( gmdate( 'Y-m-d H:i:s', time() - DFV_Formtest::DAYS * DAY_IN_SECONDS ), $left, true );
		self::write_log( 0, $gone );
		if ( ! $plan ) {
			return; // The plan could not be saved.
		}
		if ( ! $plan['years'] ) {
			self::save_plan( $plan['start'], time() );
			return;
		}
		$gap   = ! $plan['gap'] && abs( time() - $plan['ran'] ) > self::GAP_DAYS * DAY_IN_SECONDS;
		$clock = $plan['start'] > time() + self::WAIT_DAYS * DAY_IN_SECONDS; // No wait is that long. The clock of the server was wrong.
		if ( $gap || $clock || DFV_Store::count_older( $plan['limit'] ) > $plan['rest'] ) {
			self::wait( $gap ); // Nobody was told about these.
			return;
		}
		if ( $plan['start'] <= time() ) {
			self::write_log( DFV_Store::delete_older( self::limit( $plan['years'], time() ), $left - $gone ), 0 );
			$plan['gap'] = 0;
		}
		self::save_plan( $plan['start'], time(), $plan['gap'] );
	}

	/**
	 * How many rows were deleted today.
	 *
	 * @return int
	 */
	protected static function deleted_today() {
		$log  = self::log();
		$last = end( $log );
		return $last && self::day( $last['time'] ) === self::day( time() ) ? $last['leads'] + $last['tests'] : 0;
	}

	/**
	 * Add to the line of today.
	 *
	 * @param int $leads Leads.
	 * @param int $tests Form tests.
	 */
	protected static function write_log( $leads, $tests ) {
		if ( ! $leads && ! $tests ) {
			return;
		}
		$log = self::log();
		if ( self::deleted_today() ) {
			$last   = array_pop( $log );
			$leads += $last['leads'];
			$tests += $last['tests'];
		}
		$log[] = array(
			'time'  => time(),
			'leads' => $leads,
			'tests' => $tests,
		);
		update_option( self::LOG_OPTION, array_slice( $log, -self::LOG_LINES ), false );
	}

	/**
	 * The day of a moment, in the time zone of the website.
	 *
	 * @param int $time Unix time.
	 * @return string Y-m-d.
	 */
	public static function day( $time ) {
		return DFV_Store::local_time( gmdate( 'Y-m-d H:i:s', $time ), 'Y-m-d' );
	}

	/**
	 * What was deleted.
	 *
	 * @return array List of time, leads, tests. Oldest first.
	 */
	public static function log() {
		$log = get_option( self::LOG_OPTION, array() );
		return is_array( $log ) ? array_values(
			array_filter(
				$log,
				static function ( $line ) {
					return isset( $line['time'], $line['leads'], $line['tests'] ) && is_int( $line['time'] ) && is_int( $line['leads'] ) && is_int( $line['tests'] );
				}
			)
		) : array();
	}

	/**
	 * During the wait: how many leads will go, when, and what a person can do. On the dashboard, the Plugins
	 * screen and the screens of Form Vault, for those who can change the setting.
	 */
	public static function notice() {
		$start  = self::start();
		$years  = self::years();
		$screen = get_current_screen();
		if ( ! $years || $start <= time() || ! current_user_can( 'manage_options' ) || ! $screen || ! preg_match( '/^(dashboard|plugins)$|dfv-/', $screen->id ) ) {
			return;
		}
		$count = DFV_Store::count_older( self::limit( $years, $start ) );
		if ( ! $count ) {
			return;
		}
		$choices = self::choices();
		echo '<div class="notice notice-warning"><p><strong>Form Vault:</strong> ';
		echo esc_html(
			sprintf(
				/* translators: 1: time, for example 5 years, 2: date, 3: number of enquiries. */
				__( 'enquiries older than %1$s will be deleted, starting on %2$s. Enquiries that will be too old on that day: %3$s. Until then nothing is deleted. After that each one goes when it gets older than %1$s. You can download them, or choose another time.', 'form-vault' ),
				$choices[ $years ],
				self::day( $start ),
				number_format_i18n( $count )
			) . ( DFV_Files::here() ? ' ' . __( 'Files of enquiries from "Advanced CF7 DB" are deleted with them.', 'form-vault' ) : '' )
		);
		echo '</p><p><a class="button" href="' . esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=dfv_export_csv' ), 'dfv_list_action' ) ) . '">' . esc_html__( 'Download everything for Excel', 'form-vault' ) . '</a> ';
		echo '<a class="button" href="' . esc_url( admin_url( 'admin.php?page=dfv-settings&tab=data#dfv_keep_years' ) ) . '">' . esc_html__( 'Choose how long enquiries are kept', 'form-vault' ) . '</a></p></div>';
	}
}
