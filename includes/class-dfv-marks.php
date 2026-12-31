<?php
/**
 * What Form Vault knows about an enquiry besides its text: did the email go out, did somebody take care of it, and is it
 * the second copy of another one.
 *
 * The marks are in the JSON of the fields. Their names start with "_", and no field of a visitor can have such a name,
 * see DFV_Capture::field_key():
 *
 *   _mail    sent, failed, stopped (another plugin stopped the email) or unknown (the server stopped while it was
 *            sending). Contact Form 7 tells this itself, and nothing changes its word. For a Divi form, and for the
 *            enquiries of the old plugin, another plugin finds it out from the records of the mail plugins: see
 *            form_vault_mark_unsent(), form_vault_mark_sent() and form_vault_mark_checked().
 *   _done    Unix time when a person said that somebody takes care of an enquiry that was not sent.
 *   _double  Number of the first copy. "Divi Contact Form DB" saved many enquiries twice. The second copy is kept, but
 *            it is shown, counted and exported nowhere, and it has no other mark. It goes when the first one is deleted.
 *
 * @package FormVault
 */

defined( 'ABSPATH' ) || exit;

/**
 * Class DFV_Marks
 */
class DFV_Marks {

	/** All marks. */
	const NAMES = array( '_mail', '_done', '_double' );

	/** Values of _mail for an email that nobody may have got. */
	const NOT_SENT = array( 'failed', 'stopped', 'unknown' );

	/** Option: times in which every email that failed is known, as pairs of Unix times. */
	const PERIODS_OPTION = 'dfv_checked';

	/** Option: how far the search for second copies is. "done", or GMT date and row id of the last one. */
	const FOLD_OPTION = 'dfv_folded';

	/**
	 * Two copies of the old plugin are at most this many seconds apart. Measured on one website with 318 pairs: 312 in the
	 * same second, 6 one second apart, and no other pair within a day.
	 */
	const SECONDS = 2;

	/** Enquiries that are read at once. */
	const PIECE = 500;

	/**
	 * Find the second copies in the enquiries of the old plugin and give them their mark. Nothing is deleted. When there
	 * is nothing new it only reads one option.
	 */
	public static function fold() {
		$from = get_option( self::FOLD_OPTION );
		if ( 'done' === $from || ! DFV_Install::table_exists() ) {
			return;
		}
		require_once DFV_PLUGIN_DIR . 'includes/class-dfv-import.php'; // Only loaded in wp-admin.
		$begin = is_array( $from ) && isset( $from[0], $from[1] ) ? array( (string) $from[0], (int) $from[1] ) : array( '1000-01-01 00:00:00', 0 );
		$last  = $begin;
		$until = microtime( true ) + 10;
		$near  = array(); // First copies of the last seconds.
		do {
			$rows = DFV_Store::legacy_after( $last[0], $last[1], self::PIECE );
			if ( null === $rows ) {
				return; // The database did not answer. The next call begins at the same place.
			}
			foreach ( $rows as $row ) {
				$last = array( $row['submitted_at'], (int) $row['id'] );
				if ( isset( $row['fields']['_double'] ) || DFV_Import::NO_DATE === $row['submitted_at'] ) {
					continue; // Nobody knows if two without a date came in the same second.
				}
				$row['time'] = (int) strtotime( $row['submitted_at'] . ' UTC' );
				$first       = null;
				foreach ( $near as $i => $one ) {
					if ( $row['time'] - $one['time'] > self::SECONDS ) {
						unset( $near[ $i ] );
					} elseif ( ! $first && $one['is_spam'] === $row['is_spam'] && DFV_Import::same_texts( $one['fields'], $row['fields'] ) ) {
						$first = $one;
					}
				}
				if ( $first ) {
					self::make_copy( (int) $first['id'], $row );
				} else {
					$near[] = $row;
					$near   = array_slice( $near, -50 ); // Many with the same broken date must not take for ever.
				}
			}
			$more = count( $rows ) === self::PIECE;
		} while ( $more && microtime( true ) < $until );

		if ( $more ) {
			$back = gmdate( 'Y-m-d H:i:s', (int) strtotime( $last[0] . ' UTC' ) - self::SECONDS - 1 );
			$last = $back > $begin[0] ? array( $back, 0 ) : $last;
		}
		update_option( self::FOLD_OPTION, $more ? $last : 'done' );
	}

	/**
	 * New enquiries of the old plugin are here: look for second copies again from this time on. And they were never compared
	 * with the records of the emails, so every checked period is forgotten.
	 *
	 * @param string $since GMT date of the first new one.
	 */
	public static function imported( $since ) {
		$from = get_option( self::FOLD_OPTION );
		$time = gmdate( 'Y-m-d H:i:s', (int) strtotime( $since . ' UTC' ) - self::SECONDS - 1 );
		if ( 'done' === $from || ( is_array( $from ) && isset( $from[0] ) && $from[0] > $time ) ) {
			update_option( self::FOLD_OPTION, array( $time, 0 ) );
		}
		delete_option( self::PERIODS_OPTION );
	}

	/**
	 * Make a row the second copy of another one. What was known about its email belongs to the first one from now on, and
	 * so do its own copies: a copy of a copy would stay behind when somebody deletes the enquiry.
	 *
	 * @param int   $first Number of the first copy.
	 * @param array $row   The second copy.
	 */
	protected static function make_copy( $first, array $row ) {
		$copies = array_filter( array_map( array( 'DFV_Store', 'get' ), DFV_Store::copies( $row['id'] ) ) );
		foreach ( array_merge( $copies, array( $row ) ) as $one ) {
			// The mark comes first in the JSON, DFV_Store::DOUBLE looks only there.
			self::save( $one, array( '_double' => $first ) + array_diff_key( $one['fields'], array_flip( self::NAMES ) ) );
		}
		$one = isset( $row['fields']['_mail'] ) ? DFV_Store::get( $first ) : null;
		if ( ! $one ) {
			return;
		}
		if ( isset( $row['fields']['_done'] ) && ! isset( $one['fields']['_mail'] ) ) {
			$one['fields']['_done'] = $row['fields']['_done']; // Somebody takes care of this person already.
		}
		self::set_mail( $one, $row['fields']['_mail'] );
	}

	/**
	 * Save the fields of an enquiry with other marks. Never over a text that could not be read: it would be gone.
	 *
	 * @param array $row    Submission.
	 * @param array $fields All its fields.
	 * @return bool
	 */
	protected static function save( array $row, array $fields ) {
		return empty( $row['broken'] ) && DFV_Store::update_fields( $row['id'], array( 'fields' => $fields ) );
	}

	/**
	 * Say that the email of some leads was sent, or that it failed.
	 *
	 * @param string $mail  sent or failed.
	 * @param int[]  $times Unix times: every lead that was saved in one of these seconds.
	 * @param int    $id    And the lead with this number, 0 = none.
	 * @return int How many of these enquiries have this state now, each one once.
	 */
	public static function mark( $mail, array $times, $id = 0 ) {
		self::fold();
		$seen  = array();
		$count = 0;
		$one   = $id ? DFV_Store::get( $id ) : null;
		$lists = array_chunk( array_unique( array_map( 'intval', $times ) ), 200 );
		array_unshift( $lists, array() );
		foreach ( $lists as $i => $seconds ) {
			$rows = $i ? DFV_Store::query( array( 'seconds' => $seconds, 'copies' => true, 'orderby' => 'id', 'order' => 'ASC' ) ) : array_filter( array( $one ) );
			foreach ( $rows as $row ) {
				$row = isset( $row['fields']['_double'] ) ? DFV_Store::get( $row['fields']['_double'] ) : $row;
				if ( ! $row || isset( $seen[ $row['id'] ] ) || DFV_Store::LEAD !== (int) $row['is_spam'] ) {
					continue;
				}
				$seen[ $row['id'] ] = true;
				$count             += self::set_mail( $row, $mail ) ? 1 : 0;
			}
		}
		return $count;
	}

	/**
	 * Save what happened to the email of one lead. "failed" always wins over "sent", because a mail plugin that keeps a
	 * failure saw it. The word of Contact Form 7 stays.
	 *
	 * @param array  $row  First copy.
	 * @param string $mail sent or failed.
	 * @return bool Is this its state now?
	 */
	protected static function set_mail( array $row, $mail ) {
		$now = isset( $row['fields']['_mail'] ) ? $row['fields']['_mail'] : '';
		if ( $now === $mail ) {
			return true;
		}
		if ( '' !== $now && ( 'cf7' === $row['source'] || 'failed' === $now ) ) {
			return false;
		}
		return self::save( $row, array( '_mail' => $mail ) + $row['fields'] );
	}

	/**
	 * Every email that failed between two moments is known now. A lead of this time without a mark had no failure.
	 *
	 * @param int $from Unix time.
	 * @param int $to   Unix time. Never later than now.
	 * @return bool Was it saved?
	 */
	public static function checked( $from, $to ) {
		$from = max( 0, (int) $from );
		$to   = min( time(), (int) $to );
		if ( $from > $to ) {
			return false;
		}
		$all   = self::periods();
		$all[] = array( $from, $to );
		sort( $all );
		$out = array();
		foreach ( $all as $one ) {
			$end = count( $out ) - 1;
			if ( $end >= 0 && $one[0] <= $out[ $end ][1] + 1 ) {
				$out[ $end ][1] = max( $out[ $end ][1], $one[1] );
			} else {
				$out[] = $one;
			}
		}
		update_option( self::PERIODS_OPTION, array_slice( $out, -100 ) ); // Each one makes the queries longer. The oldest go back to "not checked".
		return true;
	}

	/**
	 * The checked periods.
	 *
	 * @return array[] Pairs of Unix times, the first one first.
	 */
	public static function periods() {
		$all = get_option( self::PERIODS_OPTION );
		return is_array( $all ) ? array_values(
			array_filter(
				$all,
				static function ( $one ) {
					return is_array( $one ) && isset( $one[0], $one[1] ) && is_int( $one[0] ) && is_int( $one[1] );
				}
			)
		) : array();
	}

	/**
	 * What to say about the email of an enquiry.
	 *
	 * @param array $row Submission.
	 * @return string no = not sent, maybe = not certain, done = not sent, and somebody takes care of it, sent, none = no
	 *                failure was found, ask = not checked yet.
	 */
	public static function state( array $row ) {
		$mail = isset( $row['fields']['_mail'] ) ? $row['fields']['_mail'] : '';
		if ( in_array( $mail, self::NOT_SENT, true ) ) {
			return isset( $row['fields']['_done'] ) ? 'done' : ( 'unknown' === $mail ? 'maybe' : 'no' );
		}
		if ( 'sent' === $mail ) {
			return 'sent';
		}
		$time = (int) strtotime( $row['submitted_at'] . ' UTC' );
		foreach ( self::periods() as $one ) {
			if ( $time >= $one[0] && $time <= $one[1] ) {
				return 'none';
			}
		}
		return 'ask';
	}

	/**
	 * Somebody takes care of these enquiries.
	 *
	 * @param array $args Which ones, see DFV_Store::query(). Only those that were not sent are taken.
	 * @return array 0 = how many, 1 = the time they got, for undo().
	 */
	public static function done( array $args ) {
		$time = time();
		while ( DFV_Store::count( array( 'done' => $time ) ) ) {
			++$time; // Each click has a time of its own, so that "Undo" takes back only this one.
		}
		$count = 0;
		foreach ( DFV_Store::query( array( 'mail' => 'open', 'is_spam' => DFV_Store::LEAD ) + $args ) as $row ) {
			$count += self::save( $row, $row['fields'] + array( '_done' => $time ) ) ? 1 : 0;
		}
		return array( $count, $time );
	}

	/**
	 * Take "done" back.
	 *
	 * @param array $args Which ones, see DFV_Store::query(): done or id.
	 * @return int How many.
	 */
	public static function undo( array $args ) {
		$count = 0;
		foreach ( DFV_Store::query( $args ) as $row ) {
			if ( isset( $row['fields']['_done'] ) ) {
				$count += self::save( $row, array_diff_key( $row['fields'], array( '_done' => 1 ) ) ) ? 1 : 0;
			}
		}
		return $count;
	}

	/**
	 * Change columns of an enquiry and of its second copies. They are one for the person who looks at them.
	 *
	 * @param int   $id  Number of the enquiry.
	 * @param array $set Column => value.
	 */
	public static function update( $id, array $set ) {
		foreach ( array_merge( array( (int) $id ), DFV_Store::copies( $id ) ) as $one ) {
			DFV_Store::update_fields( $one, $set );
		}
	}
}
