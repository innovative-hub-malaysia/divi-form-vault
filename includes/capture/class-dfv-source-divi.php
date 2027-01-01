<?php
/**
 * Divi Contact Form adapter (v1) - the only file that knows Divi's hooks.
 *
 * What Divi 4 and 5 give:
 *
 *   do_action( 'et_pb_contact_form_submit',
 *       $processed_fields_values, // field_id => array( 'label' => ..., 'value' => ... )
 *       $et_contact_error,        // True when something is missing or the captcha is wrong. The hook fires anyway.
 *       $contact_form_info        // contact_form_id, contact_form_unique_id, ...
 *   );
 *
 * Another shape must give an incomplete enquiry and never an error on the page.
 *
 * Divi sends its form to the same page, so our cookie (campaign) and our hidden field (honeypot) come with it. The email
 * is the work of Divi, and the enquiry is saved with or without it.
 *
 * @package FormVault
 */

defined( 'ABSPATH' ) || exit;

/**
 * Class DFV_Source_Divi
 */
class DFV_Source_Divi implements DFV_Source_Interface {

	/**
	 * Adapter key stored in the `source` column.
	 *
	 * @return string
	 */
	public function key() {
		return 'divi';
	}

	/**
	 * Attach the Divi submit hook. Late priority so Divi has fully processed
	 * the submission (and its own spam checks) before we read it.
	 */
	public function register() {
		add_action( 'et_pb_contact_form_submit', array( $this, 'on_submit' ), 20, 3 );
	}

	/**
	 * Handle a Divi Contact Form submission.
	 *
	 * @param mixed $processed_fields Field values (expected: field_id => [value,label]).
	 * @param mixed $contact_error    Expected bool: true when Divi rejected the submission.
	 * @param mixed $form_info        Expected array with contact_form_id / post_id etc.
	 */
	public function on_submit( $processed_fields = array(), $contact_error = null, $form_info = array() ) {
		// Divi fires this also when something in the form is wrong. Then nobody got an enquiry.
		if ( $contact_error ) {
			return;
		}

		$fields = $this->normalise_fields( $processed_fields );

		// Nothing to read: save nothing, not an empty enquiry.
		if ( empty( $fields ) ) {
			return;
		}

		$info    = is_array( $form_info ) ? $form_info : array();
		$post_id = isset( $info['post_id'] ) ? absint( $info['post_id'] ) : ( get_the_ID() ? (int) get_the_ID() : 0 );

		// Prefer the stable unique id (survives page edits); fall back to the
		// per-page index id.
		$form_id   = self::first( $info, array( 'contact_form_unique_id', 'contact_form_id', 'contact_form_number' ) );
		$form_name = self::first( $info, array( 'title', 'contact_form_title', 'form_title' ) );

		// Divi 4 gives no name. The title of the page says more than an id, with a number for the second form on a page.
		if ( '' === $form_name && $post_id ) {
			$form_name = DFV_Store::name_from_page( get_the_title( $post_id ), isset( $info['contact_form_number'] ) ? absint( $info['contact_form_number'] ) + 1 : 1 );
		}

		// The submit URL: Divi posts back to the page itself, so the current
		// request URL is the page the form lives on.
		$page_url = home_url( isset( $_SERVER['REQUEST_URI'] ) ? wp_unslash( $_SERVER['REQUEST_URI'] ) : '/' ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- esc_url_raw applied in the core.

		$files = DFV_Upload::files( isset( $info['contact_form_number'] ) ? $info['contact_form_number'] : null );
		$saved = DFV_Capture::capture(
			array(
				'source'     => $this->key(),
				'form_id'    => $form_id,
				'form_name'  => $form_name,
				'page_id'    => $post_id,
				'page_url'   => $page_url,
				'page_title' => $post_id ? get_the_title( $post_id ) : '',
				'fields'     => $fields,
				'files'      => $files,
			)
		);
		if ( false !== $saved ) {
			DFV_Upload::saved( $saved, $files );
		}
	}

	/**
	 * The first of these values that is there.
	 *
	 * @param array    $info Values.
	 * @param string[] $keys Their names, the best one first.
	 * @return string
	 */
	protected static function first( array $info, array $keys ) {
		foreach ( $keys as $key ) {
			if ( ! empty( $info[ $key ] ) && is_scalar( $info[ $key ] ) ) {
				return (string) $info[ $key ];
			}
		}
		return '';
	}

	/**
	 * The fields as name => value, see DFV_Capture::labelled().
	 *
	 * @param mixed $processed_fields What the hook gives.
	 * @return array
	 */
	protected function normalise_fields( $processed_fields ) {
		$fields = array_map( 'wp_unslash', DFV_Capture::labelled( $processed_fields, array( 'DFV_Capture', 'label_key' ) ) ); // Divi takes them from $_POST as they are, with the backslashes that WordPress adds.
		foreach ( $fields as $key => $value ) {
			$fields[ $key ] = is_array( $value ) ? $value : (string) $value; // DFV_Capture makes texts of a list.
		}
		return $fields;
	}
}
