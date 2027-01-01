<?php
/**
 * Reads the enquiries of the two plugins for Divi forms whose way of saving is known: the paid "Divi Contact Form DB"
 * (divicontactformdb.com) and "Contact Form DB Divi" from wp.org.
 *
 * @package FormVault
 */

defined( 'ABSPATH' ) || exit;

/**
 * Class DFV_Import_Divi
 */
class DFV_Import_Divi {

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
	public static function sb( $after ) {
		$posts = DFV_Import::posts( 'divi_cf_db', $after );

		$rows = array();
		foreach ( $posts as $post ) {
			// Unwrap the outer record (array | serialised | JSON | slashed).
			$wrap = DFV_Import::to_array( get_post_meta( $post->ID, 'sb_divi_cfd', true ) );

			// The fields live in wrap.data - itself a nested JSON string.
			$fields = array();
			foreach ( isset( $wrap['data'] ) ? DFV_Import::to_array( $wrap['data'] ) : array() as $key => $field ) {
				$has             = is_array( $field ) && array_key_exists( 'value', $field );
				$label           = $has ? ( isset( $field['label'] ) && is_scalar( $field['label'] ) ? (string) $field['label'] : '' ) : (string) $key;
				$value           = $has ? $field['value'] : $field;
				$name            = DFV_Capture::field_key( DFV_Capture::label_key( $label ), $fields );
				$fields[ $name ] = is_array( $value ) ? wp_json_encode( $value ) : (string) $value;
			}
			if ( empty( $fields ) && isset( $wrap['post'] ) ) {
				foreach ( DFV_Import::to_array( $wrap['post'] ) as $key => $value ) {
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
			$extra   = isset( $wrap['extra'] ) ? DFV_Import::to_array( $wrap['extra'] ) : array();
			$page_id = ! empty( $extra['submitted_on_id'] ) ? absint( $extra['submitted_on_id'] ) : 0;

			$rows[] = array(
				'id'           => $post->ID,
				'fields'       => $fields,
				'page_id'      => $page_id,
				'page_title'   => ! empty( $extra['submitted_on'] ) && is_scalar( $extra['submitted_on'] ) ? (string) $extra['submitted_on'] : '',
				'page_url'     => $page_id ? (string) get_permalink( $page_id ) : '',
				'user_id'      => ! empty( $extra['submitted_by_id'] ) ? absint( $extra['submitted_by_id'] ) : 0,
				'submitted_at' => DFV_Import::post_time( $post ),
			);
		}
		return $rows;
	}

	/**
	 * "Contact Form DB Divi" from wp.org (folder contact-form-db-divi, menu "Divi Form DB"), its version 1.4.1 was read:
	 *
	 *   - post type `lwp_form_submission`, post_date = when it was sent
	 *   - meta `processed_fields_values`: field_id => label, value
	 *   - meta `additional_details`: page_id, page_name, page_url, date_submitted (time of the website), read_status,
	 *     contact_form_id
	 *   - meta `lwp_cfdb_contact_form_unique_id`, `lwp_cfdb_page_id`
	 *
	 * @param int $after Last post ID that was looked at.
	 * @return array[]
	 */
	public static function lwp( $after ) {
		$posts = DFV_Import::posts( 'lwp_form_submission', $after );

		$rows = array();
		foreach ( $posts as $post ) {
			$processed = get_post_meta( $post->ID, 'processed_fields_values', true );
			$details   = get_post_meta( $post->ID, 'additional_details', true );
			$details   = is_array( $details ) ? $details : array();

			$fields = array();
			foreach ( DFV_Capture::labelled( $processed, 'sanitize_title' ) as $key => $value ) {
				$fields[ $key ] = is_array( $value ) ? wp_json_encode( $value ) : (string) $value;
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
				$submitted = DFV_Import::post_time( $post );
			}

			$rows[] = array(
				'id'           => $post->ID,
				'fields'       => $fields,
				'form_id'      => $form_id,
				'page_id'      => $page_id,
				'page_url'     => ! empty( $details['page_url'] ) ? (string) $details['page_url'] : ( $page_id ? (string) get_permalink( $page_id ) : '' ),
				'submitted_at' => $submitted,
			);
		}
		return $rows;
	}
}
