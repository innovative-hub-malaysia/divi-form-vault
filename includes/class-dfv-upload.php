<?php
/**
 * A visitor sends a file with a Divi contact form.
 *
 * Divi 4 has no field for a file, and it sends its form without files. So a normal field of the type "Input Field" whose
 * Field ID is fv-file, or begins with fv-file- (for a second one), becomes one. A field of Divi has no CSS class of its own.
 *
 *   1. field() draws the button. Divi's own text field stays, out of sight, with the name of the file in it. So the check
 *      of Divi for required fields, its check of the form and its email work as always.
 *   2. The browser sends the file at once, and receive() keeps it in the folder "new" under a name that comes from a
 *      secret. Only this browser gets the secret.
 *   3. The form comes with the secret. claim() gives the file its last name when Divi accepts the form, just before the
 *      email. The secret is worth nothing after that.
 *   4. The enquiry gets the note DFV_Files::NOTE. From then on the file belongs to it, see DFV_Files. A file without a note
 *      goes back to the folder "new" at the end of the request, see settle().
 *
 * Anybody can send a file here, so: only from a page with such a field, only pictures and PDF, never the name or the
 * ending of the visitor, in a closed folder, and a file without an enquiry goes after a day.
 *
 * An enquiry is worth more than its file. When the website cannot take a file, the visitor can send the form without it,
 * and the field says so.
 *
 * @package FormVault
 */

defined( 'ABSPATH' ) || exit;

/**
 * Class DFV_Upload
 */
class DFV_Upload {

	/** Folder for files without an enquiry, in the folder DFV_Files::OWN. */
	const WAITING = 'new';

	/** What may come: real kind of the file => ending. */
	const KINDS = array(
		'image/jpeg'      => 'jpg',
		'image/png'       => 'png',
		'application/pdf' => 'pdf',
	);

	const MAX_BYTES  = 10485760;
	const MAIL_BYTES = 5242880; // All files of one email together.

	/** All files that came in the last 24 hours, with and without an enquiry. So a robot cannot fill the disk in one night. */
	const MAX_PER_DAY       = 1000;
	const MAX_BYTES_PER_DAY = 1073741824;

	/** Files from one IP address, in an hour and in a day. */
	const PER_IP = array(
		'YmdH' => 20,
		'Ymd'  => 50,
	);

	/** What the browser sends when the upload did not work and the visitor sends the form without the file. */
	const FAILED = 'failed';

	/**
	 * The files of this request: name of the field in the form => name, kind (ending), token, path, final (last name on the
	 * server, empty before Divi accepts the form), saved (the enquiry has it).
	 *
	 * @var array[]
	 */
	protected static $files = array();

	/** Number of the form whose email comes next, null = none. @var string|null */
	protected static $mail = null;

	/**
	 * Hook registration. Only with Divi.
	 */
	public static function init() {
		add_filter( 'et_pb_contact_field_shortcode_output', array( __CLASS__, 'field' ) );
		add_filter( 'et_contact_page_headers', array( __CLASS__, 'before_mail' ) );
		add_filter( 'wp_mail', array( __CLASS__, 'attach' ) );
		add_action( 'wp_ajax_dfv_upload', array( __CLASS__, 'receive' ) );
		add_action( 'wp_ajax_nopriv_dfv_upload', array( __CLASS__, 'receive' ) );
	}

	/* ---------------------------------------------------------------- *
	 * The field
	 * ---------------------------------------------------------------- */

	/**
	 * Draw the button, and read what came with the form. Divi makes the fields before it looks at the form itself.
	 *
	 * @param mixed $html The field of Divi. Not a text in the Divi Builder.
	 * @return mixed
	 */
	public static function field( $html ) {
		if ( ! is_string( $html ) || ! preg_match( '~<input type="text"[^>]* name="(et_pb_contact_fv-file(?:-[a-z0-9_-]+)?_\d+)"[^>]*>~', $html, $m ) ) {
			return $html;
		}
		$input = $m[0];
		$name  = $m[1];
		$file  = self::read( $name, false !== strpos( $input, ' data-required_mark="required"' ) );
		$title = preg_match( '~ placeholder="([^"]*)"~', $input, $p ) ? html_entity_decode( $p[1], ENT_QUOTES, 'UTF-8' ) : '';
		/* translators: %s: size, for example 10 MB. */
		$hint = sprintf( __( 'Choose a file: JPG, PNG or PDF, up to %s', 'form-vault' ), size_format( self::limit() ) );
		$pick = 'fv-' . $name;

		// No limit for the text that a visitor does not write himself.
		$text = preg_replace( '~ (value|pattern|title|minlength|maxlength)="[^"]*"~', '', $input );
		$text = str_replace( array( 'class="input"', '<input ' ), array( 'class="input fv-file-text"', '<input tabindex="-1" aria-hidden="true" autocomplete="off" value="' . esc_attr( $file ? $file['name'] : '' ) . '" ' ), $text );
		$box  = $text
			. '<input type="file" class="fv-file-pick" id="' . esc_attr( $pick ) . '" data-fv="' . esc_attr( wp_json_encode( self::config() ) ) . '" accept="' . esc_attr( implode( ',', array_keys( self::KINDS ) ) ) . '">'
			. '<input type="hidden" class="fv-file-token" name="dfv_file[' . esc_attr( $name ) . ']" value="' . esc_attr( $file ? $file['token'] : '' ) . '">'
			. '<label class="input fv-file-box" for="' . esc_attr( $pick ) . '"><span class="fv-file-title">' . esc_html( $title ) . '</span>'
			. '<span class="fv-file-say" role="status" data-hint="' . esc_attr( $hint ) . '">' . esc_html( $file ? $file['name'] : $hint ) . '</span></label>'
			. '<button type="button" class="fv-file-x" aria-label="' . esc_attr__( 'Remove the file', 'form-vault' ) . '"' . ( $file ? '' : ' hidden' ) . '>&times;</button>';
		self::script();
		return preg_replace( '~<p class="~', '$0fv-file ', str_replace( $input, $box, $html ), 1 );
	}

	/**
	 * The script and the styles, only on a page with such a field.
	 */
	protected static function script() {
		self::folder(); // Here and not only with the first file: some servers refuse a .htaccess in a folder that was made a moment before.
		wp_enqueue_style( 'dfv-upload', DFV_PLUGIN_URL . 'assets/css/dfv-upload.css', array(), DFV_VERSION );
		wp_enqueue_script( 'dfv-upload', DFV_PLUGIN_URL . 'assets/js/dfv-upload.js', array(), DFV_VERSION, true );
	}

	/**
	 * What the script has to know. It stands in the field itself: a cache plugin can change the order of scripts.
	 *
	 * @return array
	 */
	protected static function config() {
		return array(
			'url'    => add_query_arg(
				array(
					'action' => 'dfv_upload',
					'proof'  => self::proof(),
				),
				admin_url( 'admin-ajax.php' )
			),
			'max'    => self::limit(),
			'kinds'  => array_keys( self::KINDS ),
			'failed' => self::FAILED,
			'busy'   => __( 'Uploading', 'form-vault' ),
			'wait'   => __( 'Your file is still uploading. Please wait a moment, then send the form.', 'form-vault' ),
			'kind'   => self::words( 'kind' ),
			'size'   => self::words( 'size' ),
			'lost'   => self::words( 'lost' ),
		);
	}

	/**
	 * What a visitor reads.
	 *
	 * @param string $what kind, size, lost.
	 * @return string
	 */
	protected static function words( $what ) {
		if ( 'kind' === $what ) {
			return __( 'This file cannot be used. Please choose a JPG, PNG or PDF file.', 'form-vault' );
		}
		if ( 'size' === $what ) {
			/* translators: %s: size, for example 10 MB. */
			return sprintf( __( 'This file is too big. The limit is %s.', 'form-vault' ), size_format( self::limit() ) );
		}
		return __( 'The file could not be uploaded. Try again, or send the form without it.', 'form-vault' );
	}

	/**
	 * The biggest file that this server takes.
	 *
	 * @return int Bytes.
	 */
	public static function limit() {
		return (int) min( self::MAX_BYTES, wp_max_upload_size() );
	}

	/**
	 * Only a page with such a field has this text, so a website without one takes no files. It never ends, because a cache
	 * can keep a page for weeks. It is not a secret.
	 *
	 * @return string
	 */
	protected static function proof() {
		return wp_hash( 'dfv_upload' );
	}

	/* ---------------------------------------------------------------- *
	 * The browser sends a file
	 * ---------------------------------------------------------------- */

	/**
	 * Keep a file until its form comes.
	 */
	public static function receive() {
		nocache_headers();
		$proof = isset( $_GET['proof'] ) && is_string( $_GET['proof'] ) ? sanitize_text_field( wp_unslash( $_GET['proof'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- see proof().
		if ( ! hash_equals( self::proof(), $proof ) ) {
			self::refuse( 'lost', 403 );
		}
		if ( ! self::may_send() ) {
			self::refuse( 'lost', 429 );
		}
		$file  = isset( $_FILES['file'] ) && is_array( $_FILES['file'] ) ? $_FILES['file'] : array(); // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- only tmp_name and error are used.
		$error = isset( $file['error'] ) && is_int( $file['error'] ) ? $file['error'] : UPLOAD_ERR_FORM_SIZE; // PHP gives nothing at all when it is over post_max_size.
		$path  = isset( $file['tmp_name'] ) && is_string( $file['tmp_name'] ) ? $file['tmp_name'] : '';
		if ( UPLOAD_ERR_INI_SIZE === $error || UPLOAD_ERR_FORM_SIZE === $error ) {
			self::refuse( 'size', 413 );
		}
		if ( UPLOAD_ERR_OK !== $error || '' === $path || ! static::is_upload( $path ) ) {
			self::refuse( 'lost', 500 );
		}
		if ( filesize( $path ) > self::limit() ) {
			self::refuse( 'size', 413 );
		}
		$ending = self::kind( $path );
		if ( '' === $ending ) {
			self::refuse( 'kind', 415 );
		}
		$dir = self::folder();
		self::sweep();
		if ( '' === $dir || ! self::has_room( filesize( $path ) ) ) {
			self::refuse( 'lost', 507 );
		}
		$token = bin2hex( random_bytes( 16 ) );
		$to    = $dir . '/' . self::waiting_name( $token, $ending );
		if ( ! static::move( $path, $to ) ) {
			self::refuse( 'lost', 500 );
		}
		@chmod( $to, 0600 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- only for PHP of this website.
		wp_send_json_success( array( 'token' => $token ) );
	}

	/**
	 * Stop with a text for the visitor.
	 *
	 * @param string $what   See words().
	 * @param int    $status HTTP status.
	 */
	protected static function refuse( $what, $status ) {
		wp_send_json_error(
			array(
				'why'  => $what,
				'text' => self::words( $what ),
			),
			$status
		);
	}

	/**
	 * Did this file really come with the request?
	 *
	 * @param string $path Path.
	 * @return bool
	 */
	protected static function is_upload( $path ) {
		return is_uploaded_file( $path );
	}

	/**
	 * Move it.
	 *
	 * @param string $from Path.
	 * @param string $to   Path.
	 * @return bool
	 */
	protected static function move( $from, $to ) {
		return @move_uploaded_file( $from, $to ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, Generic.PHP.ForbiddenFunctions.Found -- false is handled. wp_handle_upload() would keep the name of the visitor, in an open folder.
	}

	/**
	 * What a file really is. The name and the kind that the browser says do not count.
	 *
	 * @param string $path Path.
	 * @return string Ending, empty when it is something else.
	 */
	public static function kind( $path ) {
		// What stops a program is that the ending is ours, the folder is closed, and nobody knows the name. This is only one
		// more look. Do not look for "<?=" too: two or three signs stand by chance in many real photos, and these would be refused.
		$data = (string) file_get_contents( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- a file on this server, not over the limit.
		if ( false !== stripos( $data, '<?php' ) ) {
			return '';
		}
		if ( 0 === strpos( $data, '%PDF-' ) ) {
			return 'pdf';
		}
		$picture = 0 === strpos( $data, "\xFF\xD8\xFF" ) || 0 === strpos( $data, "\x89PNG\r\n\x1A\n" ) ? @getimagesize( $path ) : false; // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- it reads only the start.
		return $picture && $picture[0] > 0 && $picture[1] > 0 && isset( self::KINDS[ $picture['mime'] ] ) ? self::KINDS[ $picture['mime'] ] : '';
	}

	/**
	 * Not too many from one address. The address itself is not saved.
	 *
	 * @return bool
	 */
	protected static function may_send() {
		foreach ( apply_filters( 'dfv_uploads_per_ip', self::PER_IP ) as $time => $max ) {
			$key  = 'dfv_up_' . substr( wp_hash( 'dfv_upload|' . DFV_Capture::client_ip() . '|' . $time . gmdate( $time ) ), 0, 20 );
			$sent = (int) get_transient( $key );
			if ( $sent >= (int) $max ) {
				return false;
			}
			set_transient( $key, $sent + 1, DAY_IN_SECONDS );
		}
		return true;
	}

	/**
	 * Is there room for one more file today? Enquiries are more important than files, so some of the disk stays free.
	 *
	 * @param int $bytes Its size.
	 * @return bool
	 */
	protected static function has_room( $bytes ) {
		$own   = DFV_Files::dir( DFV_Files::OWN );
		$free  = function_exists( 'disk_free_space' ) ? @disk_free_space( $own ) : false; // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- false is handled.
		$count = 0;
		foreach ( array_merge( self::waiting(), DFV_Files::own_paths() ) as $path ) {
			if ( filemtime( $path ) > time() - DAY_IN_SECONDS ) { // The time of the upload, also after the file has moved.
				++$count;
				$bytes += filesize( $path );
			}
		}
		return $count < self::MAX_PER_DAY && $bytes <= self::MAX_BYTES_PER_DAY && ( false === $free || $free > 200000000 );
	}

	/* ---------------------------------------------------------------- *
	 * The folder "new"
	 * ---------------------------------------------------------------- */

	/**
	 * The folder "new", made when it is not there. Both folders are closed.
	 *
	 * @return string Path, empty when it cannot be made.
	 */
	protected static function folder() {
		$own = DFV_Files::dir( DFV_Files::OWN );
		$new = $own . '/' . self::WAITING;
		if ( ! wp_mkdir_p( $new ) ) {
			return '';
		}
		$close = array(
			$own . '/.htaccess' => "<IfModule mod_authz_core.c>\nRequire all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\nOrder deny,allow\nDeny from all\n</IfModule>\n",
			$own . '/index.php' => "<?php\n// Files of visitors. Closed.\n",
			$new . '/index.php' => "<?php\n// Files of visitors. Closed.\n",
			$own . '/check.pdf' => "No file of a visitor. Form Vault looks if this folder is closed for the public.\n",
		);
		foreach ( $close as $path => $text ) {
			if ( ! is_file( $path ) && false === @file_put_contents( $path, $text ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- false is handled.
				return '';
			}
		}
		return $new;
	}

	/**
	 * Can everybody open our folder? Some servers do not read .htaccess. Asked once a day, when somebody looks at the
	 * settings, with a file that has an ending like the others: some servers refuse only PHP files.
	 *
	 * @return string yes, no, unknown.
	 */
	public static function is_open() {
		$open = get_transient( 'dfv_upload_open' );
		if ( false === $open ) {
			self::folder();
			$code = (int) wp_remote_retrieve_response_code( wp_remote_head( wp_upload_dir( null, false )['baseurl'] . '/' . DFV_Files::OWN . '/check.pdf', array( 'timeout' => 4 ) ) );
			$open = 200 === $code ? 'yes' : ( 403 === $code ? 'no' : 'unknown' ); // 404 can also mean that the address is the one of another server.
			set_transient( 'dfv_upload_open', $open, 'unknown' === $open ? HOUR_IN_SECONDS : DAY_IN_SECONDS );
		}
		return $open;
	}

	/**
	 * Name of a file in this folder. Who reads the folder does not get the secret, and who has the secret does not get the
	 * name: nobody can show his own file to others with an address of this website.
	 *
	 * @param string $token  Secret.
	 * @param string $ending Ending.
	 * @return string
	 */
	protected static function waiting_name( $token, $ending ) {
		return hash_hmac( 'sha256', $token, wp_salt() ) . '.' . $ending;
	}

	/**
	 * The files in this folder. Everything with another name is not ours.
	 *
	 * @return string[] Paths.
	 */
	protected static function waiting() {
		$dir  = DFV_Files::dir( DFV_Files::OWN ) . '/' . self::WAITING;
		$list = is_dir( $dir ) ? (array) @scandir( $dir ) : array(); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- empty is handled.
		$out  = array();
		foreach ( $list as $name ) {
			if ( preg_match( '/^[0-9a-f]{64}\.(jpg|png|pdf)$/D', (string) $name ) && is_file( "$dir/$name" ) && ! is_link( "$dir/$name" ) ) {
				$out[] = "$dir/$name";
			}
		}
		return $out;
	}

	/**
	 * Delete files whose form never came. Once a day, and with every upload.
	 *
	 * @param int $age Seconds.
	 */
	public static function sweep( $age = DAY_IN_SECONDS ) {
		foreach ( self::waiting() as $path ) {
			if ( filemtime( $path ) <= time() - $age ) {
				wp_delete_file( $path );
			}
		}
	}

	/* ---------------------------------------------------------------- *
	 * The form comes
	 * ---------------------------------------------------------------- */

	/**
	 * Read one field of the form that was sent, and give Divi the text for its email.
	 *
	 * @param string $name     Name of the field in the form.
	 * @param bool   $required Must it have something?
	 * @return array|null The file, null without one.
	 */
	protected static function read( $name, $required ) {
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- Divi checks its own nonce before it uses the field.
		if ( isset( self::$files[ $name ] ) ) {
			return self::$files[ $name ]; // The page draws the same form twice.
		}
		if ( ! isset( $_POST[ $name ] ) || ! is_string( $_POST[ $name ] ) ) {
			return null;
		}
		$token = isset( $_POST['dfv_file'] ) && is_array( $_POST['dfv_file'] ) && isset( $_POST['dfv_file'][ $name ] ) && is_string( $_POST['dfv_file'][ $name ] ) ? sanitize_text_field( wp_unslash( $_POST['dfv_file'][ $name ] ) ) : '';
		$text  = self::clean_name( sanitize_text_field( wp_unslash( $_POST[ $name ] ) ) );
		// phpcs:enable
		$path = self::find( $token );
		if ( '' !== $path ) {
			$ending = (string) pathinfo( $path, PATHINFO_EXTENSION );
			$base   = preg_replace( '/\.(jpe?g|png|pdf)$/i', '', $text );

			self::$files[ $name ] = array(
				'name'  => ( '' === $base ? 'file' : $base ) . '.' . $ending,
				'kind'  => $ending,
				'token' => $token,
				'path'  => $path,
				'final' => '',
				'saved' => false,
			);

			$_POST[ $name ] = wp_slash( self::$files[ $name ]['name'] );
			return self::$files[ $name ];
		}
		if ( '' === $text || DFV_Formtest::is_test( array() ) ) {
			return null; // Nothing chosen, or GuardNgin tests the form.
		}
		// A file was chosen and is not here. Tell it, do not lose it in silence: Divi asks again for a required field.
		/* translators: %s: name of a file. */
		$lost           = sprintf( __( '%s (this file did not arrive)', 'form-vault' ), $text );
		$_POST[ $name ] = $required && self::FAILED !== $token ? '' : wp_slash( $lost );
		return null;
	}

	/**
	 * The file to a secret.
	 *
	 * @param string $token Secret.
	 * @return string Path, empty when there is none.
	 */
	protected static function find( $token ) {
		if ( ! preg_match( '/^[0-9a-f]{32}$/D', $token ) ) {
			return '';
		}
		foreach ( self::KINDS as $ending ) {
			$path = DFV_Files::dir( DFV_Files::OWN ) . '/' . self::WAITING . '/' . self::waiting_name( $token, $ending );
			if ( is_file( $path ) && ! is_link( $path ) ) {
				return $path;
			}
		}
		return '';
	}

	/**
	 * The name of a file as a person may read it. It is only a text, never a name on the server.
	 *
	 * @param string $name Name from the browser.
	 * @return string
	 */
	protected static function clean_name( $name ) {
		$name = (string) preg_replace( '~[\x00-\x1f\x7f/\\\\:*?"<>|%\x{200b}-\x{200f}\x{202a}-\x{202e}\x{2066}-\x{2069}]+~u', ' ', $name );
		$name = trim( (string) preg_replace( '/\s+/u', ' ', $name ), ' .' );
		return mb_strlen( $name, 'UTF-8' ) > 100 ? mb_substr( $name, 0, 60, 'UTF-8' ) . '...' . mb_substr( $name, -30, null, 'UTF-8' ) : $name;
	}

	/**
	 * The files of one form. Two forms on a page have two numbers, and their fields can have the same id.
	 *
	 * @param string $form Number of the form.
	 * @return array[]
	 */
	protected static function of_form( $form ) {
		return array_filter(
			self::$files,
			static function ( $name ) use ( $form ) {
				return '_' . $form === strrchr( $name, '_' );
			},
			ARRAY_FILTER_USE_KEY
		);
	}

	/**
	 * Divi has accepted the form: its files get their last names, in the folder of DFV_Files. Two requests with the same
	 * secret: only one gets the file.
	 *
	 * @param string $form Number of the form.
	 */
	protected static function claim( $form ) {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.ValidatedSanitizedInput.MissingUnslash -- only compared. Divi has checked its nonce.
		$list = isset( $_POST[ 'et_pb_contact_email_fields_' . $form ] ) && is_string( $_POST[ 'et_pb_contact_email_fields_' . $form ] ) ? json_decode( str_replace( '\\', '', $_POST[ 'et_pb_contact_email_fields_' . $form ] ), true ) : null;
		foreach ( self::of_form( $form ) as $name => $file ) {
			// A field that the visitor did not see, because of the rules of the form, is not in this list of Divi.
			if ( '' !== $file['final'] || ( is_array( $list ) && ! in_array( $name, array_column( $list, 'field_id' ), true ) ) ) {
				continue;
			}
			$final = 'fv-' . bin2hex( random_bytes( 16 ) ) . '.' . $file['kind'];
			$to    = DFV_Files::dir( DFV_Files::OWN ) . '/' . $final;
			if ( @rename( $file['path'], $to ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.rename_rename -- false is handled.
				self::$files[ $name ]['final'] = $final;
				self::$files[ $name ]['path']  = $to;
				add_action( 'shutdown', array( __CLASS__, 'settle' ) );
			}
		}
	}

	/**
	 * Divi asks this just before its email, and only when it has accepted the form.
	 *
	 * @param mixed $headers Not changed.
	 * @return mixed
	 */
	public static function before_mail( $headers ) {
		if ( self::$files && isset( $GLOBALS['et_pb_contact_form_num'] ) && is_scalar( $GLOBALS['et_pb_contact_form_num'] ) ) {
			self::$mail = (string) $GLOBALS['et_pb_contact_form_num']; // Divi sets it at the start of each form.
			self::claim( self::$mail );
		}
		return $headers;
	}

	/**
	 * Put the files into the email of Divi. What does not fit gets a line in the text.
	 *
	 * @param mixed $mail What WordPress is about to send.
	 * @return mixed
	 */
	public static function attach( $mail ) {
		if ( null === self::$mail || ! is_array( $mail ) ) {
			return $mail;
		}
		$files      = self::of_form( self::$mail );
		self::$mail = null;
		$with       = isset( $mail['attachments'] ) ? $mail['attachments'] : array();
		$with       = is_array( $with ) ? $with : array_filter( explode( "\n", str_replace( "\r\n", "\n", (string) $with ) ) );
		$sum        = 0;
		foreach ( $files as $file ) {
			if ( '' === $file['final'] ) {
				continue;
			}
			$size = (int) filesize( $file['path'] );
			if ( $sum + $size > self::MAIL_BYTES ) {
				$mail['message'] = ( isset( $mail['message'] ) ? $mail['message'] : '' ) . "\r\n\r\n" . sprintf(
					/* translators: 1: name of a file, 2: its size, 3: address of a page. */
					__( 'The file "%1$s" (%2$s) is too big for an email. Download it here: %3$s', 'form-vault' ),
					$file['name'],
					size_format( $size ),
					admin_url( 'admin.php?page=dfv-submissions' )
				);
				continue;
			}
			$sum += $size;
			$name = $file['name'];
			for ( $n = 2; isset( $with[ $name ] ); $n++ ) {
				$name = $n . '-' . $file['name'];
			}
			$with[ $name ] = $file['path'];
		}
		$mail['attachments'] = $with;
		return $mail;
	}

	/**
	 * The files for the enquiry of a form that Divi has accepted.
	 *
	 * @param mixed $form Number of the form. Null when Divi does not say it: then the files that went into an email.
	 * @return string[] Name of the file on the server => name that is in the field.
	 */
	public static function files( $form ) {
		$files = self::$files;
		if ( is_scalar( $form ) ) {
			self::claim( (string) $form ); // Nothing to do, except when another plugin stopped the email.
			$files = self::of_form( (string) $form );
		}
		$out = array();
		foreach ( $files as $file ) {
			if ( '' !== $file['final'] && ! $file['saved'] ) {
				$out[ $file['final'] ] = $file['name'];
			}
		}
		return $out;
	}

	/**
	 * The enquiry is saved. Which files has it really? A website can change an enquiry before it is saved.
	 *
	 * @param int      $id    Its id.
	 * @param string[] $files From files().
	 */
	public static function saved( $id, array $files ) {
		$row = $files ? DFV_Store::get( (int) $id ) : null;
		if ( $row ) { // When the database does not answer now, they belong to it.
			$files = array_intersect_key( $files, array_flip( DFV_Files::of( $row ) ) );
		}
		foreach ( self::$files as $name => $file ) {
			self::$files[ $name ]['saved'] = $file['saved'] || isset( $files[ $file['final'] ] );
		}
	}

	/**
	 * At the end of the request: a file with its last name that no enquiry has would stay for ever. So it goes back to the
	 * folder "new", for a day. That happens when the database does not save the enquiry, or another plugin stops the page.
	 */
	public static function settle() {
		foreach ( self::$files as $name => $file ) {
			if ( '' !== $file['final'] && ! $file['saved'] ) {
				@rename( $file['path'], DFV_Files::dir( DFV_Files::OWN ) . '/' . self::WAITING . '/' . self::waiting_name( bin2hex( random_bytes( 16 ) ), $file['kind'] ) ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.rename_rename -- then it stays, and the settings count it.
				unset( self::$files[ $name ] );
			}
		}
	}
}
