<?php
/**
 * Reads the enquiries of "Advanced CF7 DB" (wp.org, folder advanced-cf7-db, new name "Vsourz Form Entries for Contact Form
 * 7"). The code of its versions 1.3.0 to 2.1.8 was read on 2026-12-31.
 *
 * @package FormVault
 */

defined( 'ABSPATH' ) || exit;

/**
 * Class DFV_Import_CF7DB
 */
class DFV_Import_CF7DB {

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
	 * @throws RuntimeException See DFV_Import::check_read().
	 */
	public static function rows( $after ) {
		global $wpdb;
		$ids = $wpdb->get_col( $wpdb->prepare( "SELECT DISTINCT data_id FROM {$wpdb->prefix}cf7_vdata_entry WHERE data_id > %d ORDER BY data_id ASC LIMIT %d", $after, DFV_Import::PIECE ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		DFV_Import::check_read();
		if ( ! $ids ) {
			return array();
		}
		$in    = implode( ',', array_map( 'intval', $ids ) );
		$lines = $wpdb->get_results( "SELECT cf7_id, data_id, name, value FROM {$wpdb->prefix}cf7_vdata_entry WHERE data_id IN ( {$in} ) ORDER BY id ASC", ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery -- integers only.
		DFV_Import::check_read();
		$dates = array_column( (array) $wpdb->get_results( "SELECT id, created FROM {$wpdb->prefix}cf7_vdata WHERE id IN ( {$in} )", ARRAY_A ), 'created', 'id' ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery -- integers only.
		DFV_Import::check_read();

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
				'form_name'    => self::form_name( $one['form'] ),
				'ip'           => $ips && DFV_Settings::get( 'store_ip' ) ? reset( $ips ) : '',
				'submitted_at' => self::time( $one['own']['submit_time'], isset( $dates[ $id ] ) ? (string) $dates[ $id ] : '' ),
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
	protected static function form_name( $id ) {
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
	protected static function time( $shown, $created ) {
		$unix = static function ( $text ) {
			return preg_match( '/^[12]\d{3}-\d\d-\d\d \d\d:\d\d:\d\d$/', $text ) ? (int) strtotime( $text . ' UTC' ) : 0;
		};
		$a = $unix( $shown );
		$b = $unix( $created );
		if ( $b > 0 && abs( $a - $b ) <= 2 * MINUTE_IN_SECONDS ) {
			return $created;
		}
		return $a > 0 ? get_gmt_from_date( $shown ) : ( $b > 0 ? $created : DFV_Import::NO_DATE );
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
	public static function twin( array $legacy, array $row ) {
		if ( 'cf7' !== $row['source'] || (string) $row['form_id'] !== $legacy['form_id'] ) {
			return array();
		}
		$fields = $legacy['fields'];
		foreach ( $fields as $key => $value ) {
			if ( ! isset( $row['fields'][ $key ] ) ) {
				if ( preg_match( '/captcha|quiz/', $key ) ) {
					unset( $fields[ $key ] );
				}
			} elseif ( false !== strpos( $value, '/' . DFV_Files::FOLDER . '/' ) && DFV_Import::same_file( $value, $row['fields'][ $key ] ) ) {
				unset( $fields[ $key ] );
			}
		}
		return $fields;
	}
}
