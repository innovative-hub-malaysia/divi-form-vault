<?php
/**
 * Form tests: saved and visible, but not counted as a lead.
 *
 * A test is a submission that GuardNgin sends itself, or one with a field that is IHTEST or starts with that word. It
 * is saved with `is_spam` = 2 (DFV_Store::TEST). All figures ask for 0 (lead) or 1 (spam), so a test is in none of
 * them. There is no GA4 event for it, and it is deleted after 30 days.
 *
 * A visitor can type that word too. Then only his own submission is not counted. It stays in the list for the 30 days,
 * with the reason, and "Mark genuine" makes it a lead that stays.
 *
 * @package FormVault
 */

defined( 'ABSPATH' ) || exit;

/**
 * Class DFV_Formtest
 */
class DFV_Formtest {

	const WORD = 'IHTEST';

	/** Days that a test stays in the list. */
	const DAYS = 30;

	/**
	 * Is this submission a test?
	 *
	 * GuardNgin knows its own tests by a secret, and it knows the word in forms of Contact Form 7. The word is also
	 * looked for here, for websites without GuardNgin and for Divi.
	 *
	 * @param array $fields Fields of the submission.
	 * @return bool
	 */
	public static function is_test( array $fields ) {
		if ( class_exists( 'GuardNgin_Formtest', false ) && is_callable( array( 'GuardNgin_Formtest', 'is_test' ) ) ) {
			try {
				if ( GuardNgin_Formtest::is_test() ) {
					return true;
				}
			} catch ( Throwable $e ) {
				unset( $e ); // Another version of GuardNgin. The word below still counts.
			}
		}
		foreach ( $fields as $value ) {
			foreach ( (array) $value as $one ) {
				if ( is_string( $one ) && 1 === preg_match( '~^\s*' . self::WORD . '\b~i', $one ) ) {
					return true;
				}
			}
		}
		return false;
	}

	/**
	 * Why a test is not counted, and until when it is there.
	 *
	 * @param array $row Submission.
	 * @return string
	 */
	public static function explain( array $row ) {
		$until = strtotime( $row['submitted_at'] . ' UTC' ) + self::DAYS * DAY_IN_SECONDS;
		return sprintf(
			/* translators: 1: the word IHTEST, 2: date. */
			__( 'Form test: sent by GuardNgin, or a field starts with the word %1$s. It is not counted and will be deleted after %2$s. Is it a real enquiry? Choose "This is a real enquiry", then it stays.', 'form-vault' ),
			self::WORD,
			DFV_Store::local_time( gmdate( 'Y-m-d H:i:s', $until ), 'Y-m-d' )
		);
	}
}
