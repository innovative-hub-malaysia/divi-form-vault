<?php
/**
 * The generic capture core.
 *
 * Source-agnostic: adapters hand it a normalised submission; it enriches the
 * record (attribution, device, IP, user), runs spam checks, writes through the
 * store, and announces the capture. Everything builder-specific lives in the
 * adapters; everything lead-specific lives here.
 *
 * Extension points (used internally by our own modules too, so a future
 * adapter or site-specific tweak composes the same way):
 *
 *   - filter `dfv_capture_submission` : mutate the normalised submission early.
 *   - filter `dfv_capture_attribution`: the campaign, from DFV_Attribution.
 *   - filter `dfv_capture_is_spam`    : true = spam, from DFV_Spam.
 *   - action `dfv_submission_captured`: fires with ($id, $row) after insert (GA4 rides this).
 *   - action `dfv_test_captured`      : the same for a form test. A test is not a lead, so nobody is told about one.
 *
 * @package FormVault
 */

defined( 'ABSPATH' ) || exit;

/**
 * Class DFV_Capture
 */
class DFV_Capture {

	/**
	 * Capture one normalised submission.
	 *
	 * Resilience rule: this runs independently of the builder's own email
	 * notification. Whatever the mailer does, if this method is reached the
	 * record is written.
	 *
	 * @param array $submission Generic submission shape (see the interface doc).
	 * @return int|false Inserted row id, or false when nothing was stored.
	 */
	public static function capture( array $submission ) {
		$submission = apply_filters( 'dfv_capture_submission', $submission );
		if ( empty( $submission ) || ! is_array( $submission ) || empty( $submission['source'] ) ) {
			return false;
		}

		$row = array(
			'source'     => sanitize_key( $submission['source'] ),
			'form_id'    => isset( $submission['form_id'] ) ? sanitize_text_field( (string) $submission['form_id'] ) : '',
			'form_name'  => isset( $submission['form_name'] ) ? sanitize_text_field( (string) $submission['form_name'] ) : '',
			'page_id'    => isset( $submission['page_id'] ) ? absint( $submission['page_id'] ) : 0,
			'page_url'   => isset( $submission['page_url'] ) ? esc_url_raw( (string) $submission['page_url'] ) : '',
			'page_title' => isset( $submission['page_title'] ) ? sanitize_text_field( (string) $submission['page_title'] ) : '',
			'fields'     => self::sanitize_fields( isset( $submission['fields'] ) ? $submission['fields'] : array() ),
			'user_id'    => get_current_user_id(),
		);

		// Looked up now, while the row has only what the visitor filled in.
		$is_test = DFV_Formtest::is_test( $row['fields'] );

		$attribution = apply_filters( 'dfv_capture_attribution', array(), $submission );
		foreach ( array( 'utm_source', 'utm_medium', 'utm_campaign', 'utm_term', 'utm_content' ) as $utm ) {
			if ( ! empty( $attribution[ $utm ] ) ) {
				$row[ $utm ] = sanitize_text_field( (string) $attribution[ $utm ] );
			}
		}
		if ( ! empty( $attribution['landing_page'] ) ) {
			$row['landing_page'] = esc_url_raw( (string) $attribution['landing_page'] );
		}
		if ( ! empty( $attribution['referrer'] ) ) {
			$row['referrer'] = esc_url_raw( (string) $attribution['referrer'] );
		}
		// An attribution supplier may hand back extra field entries to persist
		// inside the fields JSON (e.g. the secondary touch under model 'both').
		if ( ! empty( $attribution['_extra_fields'] ) && is_array( $attribution['_extra_fields'] ) ) {
			$row['fields'] = array_merge( $row['fields'], self::sanitize_fields( $attribution['_extra_fields'], true ) );
		}

		// The files that came with it, see DFV_Files. The field of a file has its name. A visitor can send names of fields that
		// push one another away, or a filter can take a field out. The file is saved all the same, in a field of its own.
		foreach ( isset( $submission['files'] ) && is_array( $submission['files'] ) ? $submission['files'] : array() as $file => $name ) {
			$note = isset( $row['fields'][ DFV_Files::NOTE ] ) ? $row['fields'][ DFV_Files::NOTE ] : array();
			$key  = array_search( $name, array_diff_key( $row['fields'], $note ), true );
			if ( false === $key || '_' === substr( (string) $key, 0, 1 ) ) {
				$key                   = self::field_key( 'file', $row['fields'] );
				$row['fields'][ $key ] = $name;
			}
			$row['fields'][ DFV_Files::NOTE ] = $note + array( $key => $file );
		}

		// What happened to the email of the form, when the source knows it.
		if ( ! empty( $submission['mail'] ) ) {
			$row['fields']['_mail'] = sanitize_key( $submission['mail'] );
		}

		$ua            = isset( $_SERVER['HTTP_USER_AGENT'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_USER_AGENT'] ) ) : '';
		$row['device'] = self::device_from_ua( $ua );
		if ( DFV_Settings::get( 'store_user_agent' ) ) {
			$row['user_agent'] = $ua;
		}
		if ( DFV_Settings::get( 'store_ip' ) ) {
			$ip = self::client_ip();
			if ( '' !== $ip ) {
				$row['ip'] = $ip; // Packed to binary by the store.
			}
		}

		$row['is_spam'] = apply_filters( 'dfv_capture_is_spam', false, $row, $submission ) ? DFV_Store::SPAM : DFV_Store::LEAD;
		if ( $is_test ) {
			$row['is_spam'] = DFV_Store::TEST;
		}

		$id = DFV_Store::insert( $row );
		if ( false === $id ) {
			return false;
		}

		if ( $is_test ) {
			do_action( 'dfv_test_captured', $id, $row );
			return $id;
		}

		/**
		 * A submission was captured and stored.
		 *
		 * @param int   $id  The new row id.
		 * @param array $row The stored row (pre-decode shape).
		 */
		do_action( 'dfv_submission_captured', $id, $row );

		return $id;
	}

	/**
	 * Sanitise the arbitrary form-field map: flat key => scalar/array-of-scalar,
	 * keys slugged, values as text. A field is never dropped because of its name.
	 *
	 * Size caps (DoS guard - a bot can POST megabytes into a public form):
	 * at most 100 fields, each value truncated to 10000 chars. Both bounds sit
	 * far above any real contact form and are filterable for an edge case.
	 *
	 * The answers of one field are saved without names of their own. Divi takes them from the browser, so a visitor could
	 * write "_double" there, and the list would take it for a note of this plugin.
	 *
	 * @param mixed $fields Raw fields from the adapter.
	 * @param bool  $own    Are they from this plugin, not from a visitor? See field_key().
	 * @return array
	 */
	protected static function sanitize_fields( $fields, $own = false ) {
		if ( ! is_array( $fields ) ) {
			return array();
		}

		$max_fields = (int) apply_filters( 'dfv_max_fields', 100 );
		$max_length = (int) apply_filters( 'dfv_max_field_length', 10000 );

		$clean = array();
		foreach ( $fields as $key => $value ) {
			if ( count( $clean ) >= $max_fields ) {
				break;
			}
			$key = self::field_key( $key, $clean, $own );
			if ( is_array( $value ) ) {
				$clean[ $key ] = array_map(
					static function ( $v ) use ( $max_length ) {
						return is_scalar( $v ) ? mb_substr( sanitize_textarea_field( (string) $v ), 0, $max_length, 'UTF-8' ) : '';
					},
					array_values( array_slice( $value, 0, 100 ) )
				);
			} else {
				$clean[ $key ] = mb_substr( sanitize_textarea_field( (string) $value ), 0, $max_length, 'UTF-8' );
			}
		}
		return $clean;
	}

	/**
	 * Name of a field in the saved lead. For a name in plain English letters the same as sanitize_key(). Letters of
	 * other languages stay, and two names that become the same get a number.
	 *
	 * A name with "_" at the start is only for the notes of this plugin, see DFV_Marks. Divi takes the names of its fields
	 * from the browser, so a visitor could write such a note, for example one that hides an enquiry. The text of the field
	 * stays, only its name changes.
	 *
	 * @param mixed $name  Name in the form.
	 * @param array $taken Fields so far.
	 * @param bool  $own   Is it a note of this plugin?
	 * @return string
	 */
	public static function field_key( $name, array $taken, $own = false ) {
		$key = strtr( (string) $name, 'ABCDEFGHIJKLMNOPQRSTUVWXYZ', 'abcdefghijklmnopqrstuvwxyz' );
		$key = (string) preg_replace( '/[^\p{L}\p{M}\p{N}_\-]/u', '', $key );
		$key = $own ? $key : ltrim( $key, '_' );
		$key = '' === $key ? 'field' : mb_substr( $key, 0, 200, 'UTF-8' );
		$out = $key;
		for ( $n = 2; isset( $taken[ $out ] ); $n++ ) {
			$out = $key . '_' . $n;
		}
		return $out;
	}

	/**
	 * Name of a field from its label. The same as sanitize_title(), except when that turns letters into codes: then the
	 * letters stay ("姓名", not "%e5%a7%93").
	 *
	 * @param string $label Label.
	 * @return string
	 */
	public static function label_key( $label ) {
		$key = sanitize_title( $label );
		if ( false === strpos( $key, '%' ) ) {
			return $key;
		}
		$key = preg_replace( '/[^\p{L}\p{M}\p{N}_\s-]+/u', '', str_replace( '.', '-', $label ) );
		return trim( (string) preg_replace( '/[\s-]+/u', '-', (string) $key ), '-' );
	}

	/**
	 * The fields as Divi gives them: field_id => label and value, or only a value. The label becomes the name of the field,
	 * because a person can read it. A second one with the same label gets its field_id behind it.
	 *
	 * @param mixed    $list Fields. Everything else gives an empty list.
	 * @param callable $name Makes the name from a label.
	 * @return array Name => value as it came. What has no value is left out.
	 */
	public static function labelled( $list, $name ) {
		$out = array();
		foreach ( is_array( $list ) ? $list : array() as $id => $one ) {
			$value = is_array( $one ) ? ( isset( $one['value'] ) ? $one['value'] : null ) : ( is_scalar( $one ) ? $one : null );
			if ( null === $value ) {
				continue;
			}
			$label       = is_array( $one ) && ! empty( $one['label'] ) && is_scalar( $one['label'] ) ? call_user_func( $name, (string) $one['label'] ) : '';
			$id          = is_string( $id ) || '' !== $label ? (string) $id : 'field_' . $id;
			$key         = '' === $label ? $id : ( isset( $out[ $label ] ) ? $label . '_' . $id : $label );
			$out[ $key ] = $value;
		}
		return $out;
	}

	/**
	 * Coarse device class from the user agent: desktop / mobile / tablet.
	 * Deliberately simple - it feeds an analytics breakdown, not billing.
	 *
	 * @param string $ua User agent.
	 * @return string
	 */
	public static function device_from_ua( $ua ) {
		if ( '' === $ua ) {
			return '';
		}
		$ua_l = strtolower( $ua );
		if ( false !== strpos( $ua_l, 'ipad' ) || ( false !== strpos( $ua_l, 'tablet' ) ) || ( false !== strpos( $ua_l, 'android' ) && false === strpos( $ua_l, 'mobile' ) ) ) {
			return 'tablet';
		}
		if ( false !== strpos( $ua_l, 'mobi' ) || false !== strpos( $ua_l, 'iphone' ) || false !== strpos( $ua_l, 'android' ) ) {
			return 'mobile';
		}
		return 'desktop';
	}

	/**
	 * Best-effort client IP. REMOTE_ADDR by default; a proxy/CDN site can
	 * correct it via the `dfv_client_ip` filter (we do not trust
	 * X-Forwarded-For blindly - it is client-controlled).
	 *
	 * @return string
	 */
	public static function client_ip() {
		$ip = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '';
		$ip = (string) apply_filters( 'dfv_client_ip', $ip );
		return filter_var( $ip, FILTER_VALIDATE_IP ) ? $ip : '';
	}
}
