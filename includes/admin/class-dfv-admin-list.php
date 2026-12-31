<?php
/**
 * Backend submissions view - where the leads are read.
 *
 * Owns the top-level "Form Vault" menu. The list screen is a WP_List_Table
 * with filters (form / source / spam / date range) + search, bulk actions
 * (mark spam / genuine, delete), a per-row detail view (all fields + full
 * attribution), and a CSV export that respects the active filter.
 *
 * @package FormVault
 */

defined( 'ABSPATH' ) || exit;

/**
 * Class DFV_Admin_List
 */
class DFV_Admin_List {

	const CAP       = 'manage_options';
	const MENU_SLUG = 'dfv-submissions';
	const NONCE_ACT = 'dfv_list_action';

	/**
	 * Hook registration.
	 */
	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'add_menu' ) );
		add_action( 'admin_post_dfv_export_csv', array( __CLASS__, 'handle_export' ) );
		add_action( 'admin_post_dfv_row_action', array( __CLASS__, 'handle_row_action' ) );
	}

	/**
	 * Top-level menu: Form Vault -> Submissions (default screen).
	 */
	public static function add_menu() {
		$new   = DFV_Store::count( array( 'status' => 'new', 'is_spam' => 0 ) );
		$badge = $new > 0 ? ' <span class="awaiting-mod count-' . (int) $new . '"><span class="pending-count">' . (int) $new . '</span></span>' : '';

		add_menu_page(
			__( 'Form Vault', 'form-vault' ),
			__( 'Form Vault', 'form-vault' ) . $badge,
			self::CAP,
			self::MENU_SLUG,
			array( __CLASS__, 'render' ),
			'dashicons-archive',
			58
		);

		add_submenu_page(
			self::MENU_SLUG,
			__( 'Submissions', 'form-vault' ),
			__( 'Submissions', 'form-vault' ),
			self::CAP,
			self::MENU_SLUG,
			array( __CLASS__, 'render' )
		);
	}

	/**
	 * Shared: read the current filter set off the query string.
	 *
	 * @return array Store-query args (no paging).
	 */
	public static function current_filters() {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- read-only list filtering.
		$args = array();
		if ( ! empty( $_GET['form'] ) ) {
			$args['form'] = sanitize_text_field( wp_unslash( $_GET['form'] ) );
		}
		if ( ! empty( $_GET['src'] ) ) {
			$args['utm_source'] = sanitize_text_field( wp_unslash( $_GET['src'] ) );
		}
		if ( isset( $_GET['spam'] ) && '' !== $_GET['spam'] ) {
			$args['is_spam'] = absint( $_GET['spam'] );
		}
		if ( ! empty( $_GET['pg'] ) ) {
			// Page filter - no dropdown; reached via Analytics "top pages" links.
			$args['page_id'] = absint( $_GET['pg'] );
		}
		if ( ! empty( $_GET['from'] ) ) {
			$args['date_from'] = sanitize_text_field( wp_unslash( $_GET['from'] ) );
		}
		if ( ! empty( $_GET['to'] ) ) {
			$args['date_to'] = sanitize_text_field( wp_unslash( $_GET['to'] ) );
		}
		if ( ! empty( $_GET['s'] ) ) {
			$args['search'] = sanitize_text_field( wp_unslash( $_GET['s'] ) );
		}
		// phpcs:enable
		return $args;
	}

	/**
	 * Route: detail view or the list table.
	 */
	public static function render() {
		if ( ! current_user_can( self::CAP ) ) {
			wp_die( esc_html__( 'You do not have permission to view submissions.', 'form-vault' ) );
		}

		$view_id = isset( $_GET['view'] ) ? absint( $_GET['view'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only routing.
		if ( $view_id ) {
			self::render_detail( $view_id );
			return;
		}
		self::render_list();
	}

	/**
	 * The list screen.
	 */
	protected static function render_list() {
		require_once DFV_PLUGIN_DIR . 'includes/admin/class-dfv-list-table.php';

		$table = new DFV_List_Table();
		$table->process_bulk_action();
		$table->prepare_items();

		$export_url = wp_nonce_url(
			add_query_arg( self::export_args(), admin_url( 'admin-post.php?action=dfv_export_csv' ) ),
			self::NONCE_ACT
		);

		echo '<div class="wrap">';
		echo '<h1 class="wp-heading-inline">' . esc_html__( 'Submissions', 'form-vault' ) . '</h1> ';
		echo '<a href="' . esc_url( $export_url ) . '" class="page-title-action">' . esc_html__( 'Export CSV', 'form-vault' ) . '</a>';
		echo '<hr class="wp-header-end">';

		echo '<style>.dfv-who{display:none}@media (max-width:782px){.dfv-who{display:block;color:#1d2327;overflow-wrap:anywhere}}</style>'; // A phone shows only the first column.
		echo '<form method="get">';
		echo '<input type="hidden" name="page" value="' . esc_attr( self::MENU_SLUG ) . '">';
		$table->search_box( __( 'Search submissions', 'form-vault' ), 'dfv' );
		$table->display();
		echo '</form>';
		echo '</div>';
	}

	/**
	 * Current filters as export-url args.
	 *
	 * @return array
	 */
	protected static function export_args() {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended
		$keep = array( 'form', 'src', 'spam', 'from', 'to', 's', 'pg' );
		$args = array();
		foreach ( $keep as $key ) {
			if ( isset( $_GET[ $key ] ) && '' !== $_GET[ $key ] ) {
				$args[ $key ] = sanitize_text_field( wp_unslash( $_GET[ $key ] ) );
			}
		}
		// phpcs:enable
		return $args;
	}

	/**
	 * The single-submission detail screen. Viewing marks a new row as read.
	 *
	 * @param int $id Row id.
	 */
	protected static function render_detail( $id ) {
		$row = DFV_Store::get( $id );

		echo '<div class="wrap">';
		echo '<h1 class="wp-heading-inline">' . esc_html__( 'Submission', 'form-vault' ) . ' #' . (int) $id . '</h1> ';
		echo '<a href="' . esc_url( admin_url( 'admin.php?page=' . self::MENU_SLUG ) ) . '" class="page-title-action">' . esc_html__( 'Back to list', 'form-vault' ) . '</a>';
		echo '<hr class="wp-header-end">';

		if ( ! $row ) {
			echo '<p>' . esc_html__( 'This submission no longer exists.', 'form-vault' ) . '</p></div>';
			return;
		}

		if ( 'new' === $row['status'] ) {
			DFV_Store::update_fields( $id, array( 'status' => 'read' ) );
			$row['status'] = 'read';
		}

		$is_test = DFV_Store::TEST === (int) $row['is_spam'];
		if ( $is_test ) {
			echo '<div class="notice notice-info inline"><p>' . esc_html( DFV_Formtest::explain( $row ) ) . '</p></div>';
		}

		$toggle_url = wp_nonce_url(
			admin_url( 'admin-post.php?action=dfv_row_action&do=' . ( $row['is_spam'] ? 'genuine' : 'spam' ) . '&id=' . (int) $id ),
			self::NONCE_ACT
		);
		$delete_url = wp_nonce_url(
			admin_url( 'admin-post.php?action=dfv_row_action&do=delete&id=' . (int) $id ),
			self::NONCE_ACT
		);

		echo '<p>';
		echo '<a href="' . esc_url( $toggle_url ) . '" class="button">' . ( $row['is_spam'] ? esc_html__( 'Mark genuine', 'form-vault' ) : esc_html__( 'Mark spam', 'form-vault' ) ) . '</a> ';
		echo '<a href="' . esc_url( $delete_url ) . '" class="button button-link-delete" onclick="return confirm(' . esc_js( wp_json_encode( __( 'Delete this submission permanently?', 'form-vault' ) ) ) . ');">' . esc_html__( 'Delete', 'form-vault' ) . '</a>';
		echo '</p>';

		echo '<style>.widefat.dfv-lead td{overflow-wrap:anywhere}@media (max-width:600px){.widefat.dfv-lead th{width:30%!important}}</style>'; // A long address must not make the page wider than a phone.

		// --- The form fields. ----------------------------------------------.
		echo '<h2>' . esc_html__( 'Form fields', 'form-vault' ) . '</h2>';
		echo '<table class="widefat striped dfv-lead" style="max-width:760px"><tbody>';
		$internal = array();
		$mail     = isset( $row['fields']['_mail'] ) ? self::mail_label( $row['fields']['_mail'] ) : '';
		unset( $row['fields']['_mail'] );
		foreach ( (array) $row['fields'] as $key => $value ) {
			if ( '_' === substr( (string) $key, 0, 1 ) ) {
				$internal[ $key ] = $value;
				continue;
			}
			$text  = is_array( $value ) ? implode( ', ', array_map( 'strval', $value ) ) : (string) $value;
			$label = ucwords( str_replace( array( '-', '_' ), ' ', (string) $key ) ); // Display-only: 'email-address' -> 'Email Address'.
			echo '<tr><th style="width:200px">' . esc_html( $label ) . '</th><td>' . nl2br( esc_html( $text ) ) . '</td></tr>';
		}
		echo '</tbody></table>';

		// --- Context + attribution. ----------------------------------------.
		echo '<h2>' . esc_html__( 'Lead context', 'form-vault' ) . '</h2>';
		echo '<table class="widefat striped dfv-lead" style="max-width:760px"><tbody>';
		$meta = array(
			__( 'Submitted', 'form-vault' )       => DFV_Store::local_time( $row['submitted_at'], 'Y-m-d H:i:s' ) . ' (' . $row['submitted_at'] . ' GMT)',
			__( 'Status', 'form-vault' )          => $row['status'] . ' / ' . self::kind_label( $row['is_spam'] ),
			__( 'Email of the form', 'form-vault' ) => $mail,
			__( 'Source', 'form-vault' )          => $row['source'],
			__( 'Form', 'form-vault' )            => trim( DFV_Store::form_label( $row, DFV_Store::form_names() ) . ' ' . $row['form_id'] ),
			__( 'Page', 'form-vault' )            => trim( $row['page_title'] . ' ' . $row['page_url'] ),
			__( 'UTM source / medium', 'form-vault' )   => trim( $row['utm_source'] . ' / ' . $row['utm_medium'], ' /' ),
			__( 'UTM campaign', 'form-vault' )    => $row['utm_campaign'],
			__( 'UTM term / content', 'form-vault' )    => trim( $row['utm_term'] . ' / ' . $row['utm_content'], ' /' ),
			__( 'Landing page', 'form-vault' )    => $row['landing_page'],
			__( 'Referrer', 'form-vault' )        => $row['referrer'],
			__( 'Device', 'form-vault' )          => $row['device'],
			__( 'IP', 'form-vault' )              => $row['ip'],
			__( 'User agent', 'form-vault' )      => $row['user_agent'],
		);
		foreach ( $meta as $label => $value ) {
			if ( '' === (string) $value ) {
				continue;
			}
			echo '<tr><th style="width:200px">' . esc_html( $label ) . '</th><td>' . esc_html( (string) $value ) . '</td></tr>';
		}
		// The secondary touch (model 'both') stored inside the fields JSON.
		foreach ( $internal as $key => $value ) {
			echo '<tr><th style="width:200px">' . esc_html( ltrim( (string) $key, '_' ) ) . '</th><td><code>' . esc_html( is_scalar( $value ) ? (string) $value : wp_json_encode( $value ) ) . '</code></td></tr>';
		}
		echo '</tbody></table>';
		echo '</div>';
	}

	/**
	 * Lead, spam or test, in one word.
	 *
	 * @param mixed $kind Column is_spam.
	 * @return string
	 */
	protected static function kind_label( $kind ) {
		$labels = array(
			DFV_Store::LEAD => __( 'genuine', 'form-vault' ),
			DFV_Store::SPAM => __( 'spam', 'form-vault' ),
			DFV_Store::TEST => __( 'test', 'form-vault' ),
		);
		return isset( $labels[ (int) $kind ] ) ? $labels[ (int) $kind ] : '';
	}

	/**
	 * What happened to the email of the form.
	 *
	 * @param mixed $mail Saved mark.
	 * @return string
	 */
	public static function mail_label( $mail ) {
		$labels = array(
			'sent'    => __( 'The form says it was sent', 'form-vault' ),
			'failed'  => __( 'NOT sent - your server could not send it. This lead is the only copy.', 'form-vault' ),
			'unknown' => __( 'Not certain - the server stopped while it was sending. Please contact this person.', 'form-vault' ),
			'stopped' => __( 'NOT sent - another plugin stopped it. The visitor saw a message that it did not work.', 'form-vault' ),
		);
		return is_string( $mail ) && isset( $labels[ $mail ] ) ? $labels[ $mail ] : '';
	}

	/**
	 * Single-row actions from the detail screen (spam / genuine / delete).
	 */
	public static function handle_row_action() {
		if ( ! current_user_can( self::CAP ) ) {
			wp_die( esc_html__( 'You do not have permission to do this.', 'form-vault' ) );
		}
		check_admin_referer( self::NONCE_ACT );

		$id = isset( $_GET['id'] ) ? absint( $_GET['id'] ) : 0;
		$do = isset( $_GET['do'] ) ? sanitize_key( wp_unslash( $_GET['do'] ) ) : '';

		$back = admin_url( 'admin.php?page=' . self::MENU_SLUG );

		if ( $id && 'spam' === $do ) {
			DFV_Store::update_fields( $id, array( 'is_spam' => 1 ) );
			$back = admin_url( 'admin.php?page=' . self::MENU_SLUG . '&view=' . $id );
		} elseif ( $id && 'genuine' === $do ) {
			DFV_Store::update_fields( $id, array( 'is_spam' => 0 ) );
			$back = admin_url( 'admin.php?page=' . self::MENU_SLUG . '&view=' . $id );
		} elseif ( $id && 'delete' === $do ) {
			DFV_Store::delete( $id );
		}

		wp_safe_redirect( $back );
		exit;
	}

	/**
	 * Stream the CSV export (respects the active filters).
	 */
	public static function handle_export() {
		if ( ! current_user_can( self::CAP ) ) {
			wp_die( esc_html__( 'You do not have permission to export.', 'form-vault' ) );
		}
		check_admin_referer( self::NONCE_ACT );

		$rows = DFV_Store::query( self::current_filters() );

		nocache_headers();
		header( 'Content-Type: text/csv; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename=form-vault-' . wp_date( 'Ymd-His' ) . '.csv' );

		$out = fopen( 'php://output', 'w' );
		self::write_csv( $out, $rows );
		fclose( $out ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- streaming CSV.
		exit;
	}

	/**
	 * The whole CSV. It starts with the mark for UTF-8, without it Excel shows Chinese names as nonsense.
	 *
	 * @param resource $out  Output.
	 * @param array[]  $rows Submissions.
	 */
	public static function write_csv( $out, array $rows ) {
		fwrite( $out, "\xEF\xBB\xBF" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- streaming CSV.
		self::csv_line(
			$out,
			array( 'id', 'submitted_at_gmt', 'status', 'is_spam', 'source', 'form_id', 'form_name', 'page_id', 'page_title', 'page_url', 'utm_source', 'utm_medium', 'utm_campaign', 'utm_term', 'utm_content', 'landing_page', 'referrer', 'device', 'ip', 'fields_json', 'submitted_at_local' ) // Appended last so 1.1.0 column positions hold.
		);
		$names = DFV_Store::form_names();
		foreach ( $rows as $row ) {
			self::csv_line(
				$out,
				array_map(
					array( __CLASS__, 'csv_safe' ),
					array(
						$row['id'],
						$row['submitted_at'],
						$row['status'],
						$row['is_spam'],
						$row['source'],
						$row['form_id'],
						DFV_Store::form_label( $row, $names ),
						$row['page_id'],
						$row['page_title'],
						$row['page_url'],
						$row['utm_source'],
						$row['utm_medium'],
						$row['utm_campaign'],
						$row['utm_term'],
						$row['utm_content'],
						$row['landing_page'],
						$row['referrer'],
						$row['device'],
						$row['ip'],
						wp_json_encode( $row['fields'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ),
						DFV_Store::local_time( $row['submitted_at'], 'Y-m-d H:i:s' ), // Site timezone.
					)
				)
			);
		}
	}

	/**
	 * One line of the CSV.
	 *
	 * Without an escape character: with the usual one (a backslash) PHP leaves a quote after a backslash as it is, and
	 * the JSON of the fields is full of these. A visitor could end the cell with it and start a new one with a formula.
	 *
	 * @param resource $out  Output.
	 * @param array    $line Cells.
	 */
	public static function csv_line( $out, array $line ) {
		fputcsv( $out, $line, ',', '"', '' );
	}

	/**
	 * Neutralise CSV formula injection: submission values are visitor-supplied,
	 * and a leading = + - @ (or tab/CR) makes Excel/Sheets execute the cell as
	 * a formula. Prefix a single quote so the cell stays literal text.
	 *
	 * @param mixed $value Cell value.
	 * @return mixed
	 */
	public static function csv_safe( $value ) {
		if ( ! is_string( $value ) || '' === $value ) {
			return $value;
		}
		if ( in_array( $value[0], array( '=', '+', '-', '@', "\t", "\r", "\n" ), true ) ) {
			return "'" . $value;
		}
		return $value;
	}
}
