<?php
/**
 * Contact Form 7 adapter - the only file that knows Contact Form 7.
 *
 * Read against Contact Form 7 5.4.2 and 6.2.7. What happens to a submission there, in this order:
 *
 *   validation -> acceptance -> spam check -> `wpcf7_before_send_mail` -> the email -> `wpcf7_mail_sent` or
 *   `wpcf7_mail_failed`
 *
 * So everything that reaches `wpcf7_before_send_mail` is a real enquiry, and a lead is saved for each of these ends:
 *
 *   sent     the email went out.
 *   failed   the server could not send the email. The lead in the vault is the only copy.
 *   unknown  PHP stopped while the email was being sent, for example because the mail server did not answer.
 *   stopped  another plugin stopped the email.
 *
 * Nothing is saved for a mistake in a field, for spam, and for a form or visitor that does not allow it (the setting
 * `do_not_store: on` and the option `consent_for:storage` of Contact Form 7).
 *
 * @package FormVault
 */

defined( 'ABSPATH' ) || exit;

/**
 * Class DFV_Source_CF7
 */
class DFV_Source_CF7 implements DFV_Source_Interface {

	/**
	 * Fields that a protection against robots adds to the form. Only for names that are not a field of the form itself.
	 */
	const PROTECTION = '~captcha|turnstile|^cf-|^guardngin_|^dfv_~i';

	/**
	 * Did Contact Form 7 accept the submission of this request?
	 *
	 * @var bool
	 */
	private $accepted = false;

	/**
	 * Is the submission of this request done, saved or not to be saved? Contact Form 7 takes one per request.
	 *
	 * @var bool
	 */
	private $done = false;

	/**
	 * Adapter key stored in the `source` column.
	 *
	 * @return string
	 */
	public function key() {
		return 'cf7';
	}

	/**
	 * Attach the hooks. Early, because the code of a theme often goes to a thank-you page in the same hook and ends the
	 * request there.
	 */
	public function register() {
		add_action( 'wpcf7_before_send_mail', array( $this, 'on_accepted' ), 1, 0 );
		add_action( 'wpcf7_mail_sent', array( $this, 'on_sent' ), 1, 0 );
		add_action( 'wpcf7_mail_failed', array( $this, 'on_failed' ), 1, 0 );
		add_action( 'shutdown', array( $this, 'on_end' ), 1, 0 );
	}

	/**
	 * No mistake in a field, no spam.
	 */
	public function on_accepted() {
		$this->accepted = true;
	}

	/**
	 * The email went out.
	 */
	public function on_sent() {
		$this->save( 'sent' );
	}

	/**
	 * The email could not be sent.
	 */
	public function on_failed() {
		$this->save( 'failed' );
	}

	/**
	 * End of the request, also after a fatal error: an accepted enquiry without a result is saved now.
	 */
	public function on_end() {
		$submission = $this->accepted && ! $this->done ? WPCF7_Submission::get_instance() : null;
		if ( ! $submission ) {
			return;
		}
		$ends = array(
			'init'    => 'unknown',
			'aborted' => 'stopped',
		);
		// Another status is a step in between, like "payment_required". The visitor sends the form again after it.
		if ( isset( $ends[ $submission->get_status() ] ) ) {
			$this->save( $ends[ $submission->get_status() ] );
		}
	}

	/**
	 * Hand the submission to the capture core. Whatever goes wrong here, the visitor gets the normal answer.
	 *
	 * @param string $mail What happened to the email: sent, failed, unknown or stopped.
	 */
	private function save( $mail ) {
		$submission = WPCF7_Submission::get_instance();
		if ( $this->done || ! $submission ) {
			return;
		}
		$this->done = true;
		if ( $submission->get_meta( 'do_not_store' ) ) {
			return;
		}
		try {
			$form   = $submission->get_contact_form();
			$fields = self::fields( $form, (array) $submission->get_posted_data(), (array) $submission->uploaded_files() );
			if ( ! $fields ) {
				return;
			}
			$page = absint( $submission->get_meta( 'container_post_id' ) );
			DFV_Capture::capture(
				array(
					'source'     => $this->key(),
					'form_id'    => (string) $form->id(),
					'form_name'  => (string) $form->title(),
					'page_id'    => $page,
					'page_url'   => self::page_url( (string) $submission->get_meta( 'url' ), $page ),
					// The number of the page comes from the visitor, and the title goes back to the browser for GA4. So no
					// title of a draft or a private page.
					'page_title' => $page && is_post_publicly_viewable( $page ) ? get_the_title( $page ) : '',
					'fields'     => $fields,
					'mail'       => $mail,
				)
			);
		} catch ( Throwable $e ) {
			error_log( 'Form Vault could not save an enquiry of Contact Form 7: ' . $e->getMessage() ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- a lost lead must leave a trace.
		}
	}

	/**
	 * The page with the form. Contact Form 7 reads it from the browser. A browser that does not tell leaves the address
	 * of the REST API, or nothing.
	 *
	 * @param string $url  Address from Contact Form 7.
	 * @param int    $page Page id.
	 * @return string
	 */
	private static function page_url( $url, $page ) {
		if ( '' !== $url && false === strpos( rawurldecode( $url ), 'contact-form-7/v1/' ) ) {
			return $url;
		}
		return $page ? (string) get_permalink( $page ) : '';
	}

	/**
	 * What the visitor filled in: name => text, or a list of texts.
	 *
	 * @param WPCF7_ContactForm $form  Form.
	 * @param array             $data  Data as Contact Form 7 cleaned it.
	 * @param array             $files Uploaded files: name => path or paths.
	 * @return array
	 */
	private static function fields( $form, array $data, array $files ) {
		$types = array();
		foreach ( (array) $form->scan_form_tags() as $tag ) {
			if ( ! empty( $tag->name ) ) {
				$types[ $tag->name ] = $tag->basetype;
			}
		}
		// The answer to a quiz or a picture captcha. Contact Form 7 itself says that these are not to be stored.
		$never = array();
		foreach ( (array) $form->scan_form_tags( array( 'feature' => 'do-not-store' ) ) as $tag ) {
			$never[ $tag->name ] = true;
		}

		$out   = array();
		$empty = true;
		foreach ( $data + array_fill_keys( array_keys( $files ), '' ) as $name => $value ) {
			$name = (string) $name;
			if ( '' === $name || '_' === $name[0] || isset( $never[ $name ] ) || ( ! isset( $types[ $name ] ) && preg_match( self::PROTECTION, $name ) ) ) {
				continue;
			}
			if ( isset( $files[ $name ] ) || ( isset( $types[ $name ] ) && 'file' === $types[ $name ] ) ) {
				// Contact Form 7 puts a fingerprint of the file here. Only the name of the file is of use.
				$value = isset( $files[ $name ] ) ? array_map( 'wp_basename', (array) $files[ $name ] ) : '';
			}
			$list = array();
			foreach ( is_array( $value ) ? new RecursiveIteratorIterator( new RecursiveArrayIterator( $value ) ) : array( $value ) as $one ) {
				if ( is_scalar( $one ) && '' !== (string) $one ) {
					$list[] = (string) $one;
				}
			}
			$out[ $name ] = count( $list ) > 1 ? $list : implode( '', $list );
			$empty        = $empty && ! $list;
		}
		return $empty ? array() : $out;
	}
}
