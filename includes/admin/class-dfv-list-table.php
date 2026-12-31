<?php
/**
 * The submissions WP_List_Table.
 *
 * Pure presentation + bulk handling (read / unread / spam / genuine / delete);
 * every read goes through DFV_Store with
 * the shared filter set from DFV_Admin_List::current_filters().
 *
 * @package FormVault
 */

defined( 'ABSPATH' ) || exit;

if ( ! class_exists( 'WP_List_Table' ) ) {
	require_once ABSPATH . 'wp-admin/includes/class-wp-list-table.php';
}

/**
 * Class DFV_List_Table
 */
class DFV_List_Table extends WP_List_Table {

	/**
	 * Names of the forms, from DFV_Store::form_names().
	 *
	 * @var array
	 */
	protected $form_names = array();

	/**
	 * Constructor.
	 */
	public function __construct() {
		parent::__construct(
			array(
				'singular' => 'submission',
				'plural'   => 'submissions',
				'ajax'     => false,
			)
		);
	}

	/**
	 * Columns.
	 *
	 * @return array
	 */
	public function get_columns() {
		return array(
			'cb'        => '<input type="checkbox" />',
			'submitted' => __( 'Submitted', 'form-vault' ),
			'lead'      => __( 'Lead', 'form-vault' ),
			'form'      => __( 'Form', 'form-vault' ),
			'page'      => __( 'Page', 'form-vault' ),
			'campaign'  => __( 'Source / campaign', 'form-vault' ),
			'device'    => __( 'Device', 'form-vault' ),
			'state'     => __( 'Status', 'form-vault' ),
		);
	}

	/**
	 * Sortable columns.
	 *
	 * @return array
	 */
	protected function get_sortable_columns() {
		return array(
			'submitted' => array( 'submitted_at', true ),
		);
	}

	/**
	 * Bulk actions.
	 *
	 * @return array
	 */
	protected function get_bulk_actions() {
		return array(
			'read'    => __( 'Mark as read', 'form-vault' ),
			'unread'  => __( 'Mark as unread', 'form-vault' ),
			'spam'    => __( 'Mark spam', 'form-vault' ),
			'genuine' => __( 'Mark genuine', 'form-vault' ),
			'delete'  => __( 'Delete permanently', 'form-vault' ),
		);
	}

	/**
	 * Run the selected bulk action. Called before prepare_items().
	 */
	public function process_bulk_action() {
		$action = $this->current_action();
		if ( ! $action ) {
			return;
		}
		check_admin_referer( 'bulk-' . $this->_args['plural'] );
		if ( ! current_user_can( DFV_Admin_List::CAP ) ) {
			return;
		}

		$ids = isset( $_REQUEST['submission'] ) ? array_map( 'absint', (array) $_REQUEST['submission'] ) : array();
		foreach ( $ids as $id ) {
			if ( ! $id ) {
				continue;
			}
			if ( 'read' === $action ) {
				DFV_Store::update_fields( $id, array( 'status' => 'read' ) );
			} elseif ( 'unread' === $action ) {
				DFV_Store::update_fields( $id, array( 'status' => 'new' ) );
			} elseif ( 'spam' === $action ) {
				DFV_Store::update_fields( $id, array( 'is_spam' => 1 ) );
			} elseif ( 'genuine' === $action ) {
				DFV_Store::update_fields( $id, array( 'is_spam' => 0 ) );
			} elseif ( 'delete' === $action ) {
				DFV_Store::delete( $id );
			}
		}
	}

	/**
	 * Filter controls above the table.
	 *
	 * @param string $which top | bottom.
	 */
	protected function extra_tablenav( $which ) {
		if ( 'top' !== $which ) {
			return;
		}

		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- read-only filter state.
		$cur_form = isset( $_GET['form'] ) ? sanitize_text_field( wp_unslash( $_GET['form'] ) ) : '';
		$cur_src  = isset( $_GET['src'] ) ? sanitize_text_field( wp_unslash( $_GET['src'] ) ) : '';
		$cur_spam = isset( $_GET['spam'] ) ? sanitize_text_field( wp_unslash( $_GET['spam'] ) ) : '';
		$cur_from = isset( $_GET['from'] ) ? sanitize_text_field( wp_unslash( $_GET['from'] ) ) : '';
		$cur_to   = isset( $_GET['to'] ) ? sanitize_text_field( wp_unslash( $_GET['to'] ) ) : '';
		// phpcs:enable

		echo '<div class="alignleft actions">';

		echo '<select name="form"><option value="">' . esc_html__( 'All forms', 'form-vault' ) . '</option>';
		foreach ( $this->form_names as $form => $name ) {
			printf( '<option value="%s"%s>%s</option>', esc_attr( $form ), selected( $cur_form, (string) $form, false ), esc_html( $name['label'] ) );
		}
		echo '</select>';

		echo '<select name="src"><option value="">' . esc_html__( 'All sources', 'form-vault' ) . '</option>';
		foreach ( DFV_Store::distinct( 'utm_source' ) as $src ) {
			printf( '<option value="%s"%s>%s</option>', esc_attr( $src ), selected( $cur_src, $src, false ), esc_html( $src ) );
		}
		echo '</select>';

		echo '<select name="spam">';
		echo '<option value="">' . esc_html__( 'Genuine, spam and tests', 'form-vault' ) . '</option>';
		echo '<option value="0"' . selected( $cur_spam, '0', false ) . '>' . esc_html__( 'Genuine only', 'form-vault' ) . '</option>';
		echo '<option value="1"' . selected( $cur_spam, '1', false ) . '>' . esc_html__( 'Spam only', 'form-vault' ) . '</option>';
		echo '<option value="2"' . selected( $cur_spam, '2', false ) . '>' . esc_html__( 'Tests only', 'form-vault' ) . '</option>';
		echo '</select>';

		echo '<input type="date" name="from" value="' . esc_attr( $cur_from ) . '" aria-label="' . esc_attr__( 'From date', 'form-vault' ) . '">';
		echo '<input type="date" name="to" value="' . esc_attr( $cur_to ) . '" aria-label="' . esc_attr__( 'To date', 'form-vault' ) . '">';

		submit_button( __( 'Filter', 'form-vault' ), '', 'filter_action', false );
		echo '</div>';
	}

	/**
	 * Load the page of rows.
	 */
	public function prepare_items() {
		$per_page = 25;
		$paged    = max( 1, $this->get_pagenum() );

		$args = DFV_Admin_List::current_filters();

		// phpcs:disable WordPress.Security.NonceVerification.Recommended
		$orderby = isset( $_GET['orderby'] ) ? sanitize_key( wp_unslash( $_GET['orderby'] ) ) : 'submitted_at';
		$order   = isset( $_GET['order'] ) ? sanitize_key( wp_unslash( $_GET['order'] ) ) : 'desc';
		// phpcs:enable

		$total = DFV_Store::count( $args );

		$args['orderby'] = $orderby;
		$args['order']   = $order;
		$args['number']  = $per_page;
		$args['offset']  = ( $paged - 1 ) * $per_page;

		$this->items      = DFV_Store::query( $args );
		$this->form_names = DFV_Store::form_names();

		$this->set_pagination_args(
			array(
				'total_items' => $total,
				'per_page'    => $per_page,
				'total_pages' => (int) ceil( $total / $per_page ),
			)
		);

		$this->_column_headers = array( $this->get_columns(), array(), $this->get_sortable_columns() );
	}

	/**
	 * Checkbox column.
	 *
	 * @param array $item Row.
	 * @return string
	 */
	public function column_cb( $item ) {
		return '<input type="checkbox" name="submission[]" value="' . (int) $item['id'] . '">';
	}

	/**
	 * Submitted column: date + view link + row actions.
	 *
	 * @param array $item Row.
	 * @return string
	 */
	public function column_submitted( $item ) {
		$view = admin_url( 'admin.php?page=' . DFV_Admin_List::MENU_SLUG . '&view=' . (int) $item['id'] );
		$when = DFV_Store::local_time( $item['submitted_at'], 'Y-m-d H:i' ); // Site timezone, not the stored GMT.

		$title = '<a href="' . esc_url( $view ) . '"><strong>' . esc_html( $when ) . '</strong></a>';
		if ( 'new' === $item['status'] && ! (int) $item['is_spam'] ) {
			$title .= ' <span class="dashicons dashicons-marker" style="color:#d63638;font-size:12px;vertical-align:middle" title="' . esc_attr__( 'New', 'form-vault' ) . '"></span>';
		}

		$delete = wp_nonce_url(
			admin_url( 'admin-post.php?action=dfv_row_action&do=delete&id=' . (int) $item['id'] ),
			DFV_Admin_List::NONCE_ACT
		);

		$actions = array(
			'view'   => '<a href="' . esc_url( $view ) . '">' . esc_html__( 'View', 'form-vault' ) . '</a>',
			'delete' => '<a href="' . esc_url( $delete ) . '" onclick="return confirm(' . esc_attr( wp_json_encode( __( 'Delete this submission permanently?', 'form-vault' ) ) ) . ');" style="color:#b32d2e">' . esc_html__( 'Delete', 'form-vault' ) . '</a>',
		);
		return $title . '<span class="dfv-who">' . esc_html( self::who( $item['fields'] ) ) . '</span>' . $this->row_actions( $actions );
	}

	/**
	 * Who sent it, for a phone: the name, or the first field with a text.
	 *
	 * @param mixed $fields Fields.
	 * @return string
	 */
	protected static function who( $fields ) {
		$name  = array();
		$first = '';
		foreach ( (array) $fields as $key => $value ) {
			$text = is_scalar( $value ) && '_' !== substr( (string) $key, 0, 1 ) ? trim( (string) $value ) : '';
			if ( '' === $text ) {
				continue;
			}
			$first = '' === $first ? $text : $first;
			if ( preg_match( '/^(your|full|first|last|contact)?[-_ ]?(name|nama)$|姓名|名字/', (string) $key ) ) {
				$name[] = $text;
			}
		}
		$who = $name ? implode( ' ', array_slice( $name, 0, 2 ) ) : $first;
		return mb_strlen( $who, 'UTF-8' ) > 60 ? mb_substr( $who, 0, 57, 'UTF-8' ) . '...' : $who;
	}

	/**
	 * Lead column: the human snippet (name / email / first field).
	 *
	 * @param array $item Row.
	 * @return string
	 */
	public function column_lead( $item ) {
		$fields = (array) $item['fields'];
		$parts  = array();
		foreach ( $fields as $key => $value ) {
			if ( '_' === substr( (string) $key, 0, 1 ) || ! is_scalar( $value ) ) {
				continue;
			}
			$text = trim( (string) $value );
			if ( '' === $text ) {
				continue;
			}
			$parts[] = $text;
			if ( count( $parts ) >= 2 ) {
				break;
			}
		}
		$snippet = implode( ' - ', $parts );
		if ( mb_strlen( $snippet, 'UTF-8' ) > 90 ) {
			$snippet = mb_substr( $snippet, 0, 87, 'UTF-8' ) . '...';
		}
		return esc_html( $snippet );
	}

	/**
	 * Form column.
	 *
	 * @param array $item Row.
	 * @return string
	 */
	public function column_form( $item ) {
		return esc_html( DFV_Store::form_label( $item, $this->form_names ) );
	}

	/**
	 * Page column.
	 *
	 * @param array $item Row.
	 * @return string
	 */
	public function column_page( $item ) {
		$label = '' !== $item['page_title'] ? $item['page_title'] : $item['page_url'];
		if ( '' === $label ) {
			return '';
		}
		if ( '' !== $item['page_url'] ) {
			return '<a href="' . esc_url( $item['page_url'] ) . '" target="_blank" rel="noopener">' . esc_html( $label ) . '</a>';
		}
		return esc_html( $label );
	}

	/**
	 * Source / campaign column.
	 *
	 * @param array $item Row.
	 * @return string
	 */
	public function column_campaign( $item ) {
		$bits = array_filter( array( $item['utm_source'], $item['utm_campaign'] ) );
		return esc_html( implode( ' / ', $bits ) );
	}

	/**
	 * Device column.
	 *
	 * @param array $item Row.
	 * @return string
	 */
	public function column_device( $item ) {
		return esc_html( $item['device'] );
	}

	/**
	 * Status column: test and spam chips beat the status chip. An email that did not go out is always named.
	 *
	 * @param array $item Row.
	 * @return string
	 */
	public function column_state( $item ) {
		$mail = isset( $item['fields']['_mail'] ) ? $item['fields']['_mail'] : '';
		$note = in_array( $mail, array( 'failed', 'unknown', 'stopped' ), true ) ? '<br><span style="color:#b23b2e" title="' . esc_attr( DFV_Admin_List::mail_label( $mail ) ) . '">' . ( 'unknown' === $mail ? esc_html__( 'Email not certain', 'form-vault' ) : esc_html__( 'Email not sent', 'form-vault' ) ) . '</span>' : '';
		return $this->chip( $item ) . $note;
	}

	/**
	 * The chip itself.
	 *
	 * @param array $item Row.
	 * @return string
	 */
	protected function chip( $item ) {
		if ( DFV_Store::TEST === (int) $item['is_spam'] ) {
			return '<span style="color:#6b645c;font-weight:600" title="' . esc_attr( DFV_Formtest::explain( $item ) ) . '">' . esc_html__( 'Test', 'form-vault' ) . '</span><br><small>' . esc_html__( 'not counted, deleted after 30 days', 'form-vault' ) . '</small>';
		}
		if ( (int) $item['is_spam'] ) {
			return '<span style="color:#b23b2e;font-weight:600">' . esc_html__( 'Spam', 'form-vault' ) . '</span>';
		}
		$labels = array(
			'new'      => __( 'New', 'form-vault' ),
			'read'     => __( 'Read', 'form-vault' ),
			'archived' => __( 'Archived', 'form-vault' ),
		);
		$status = isset( $labels[ $item['status'] ] ) ? $labels[ $item['status'] ] : $item['status'];
		$color  = 'new' === $item['status'] ? '#2271b1' : '#6b645c';
		return '<span style="color:' . esc_attr( $color ) . '">' . esc_html( $status ) . '</span>';
	}

	/**
	 * Fallback column renderer.
	 *
	 * @param array  $item        Row.
	 * @param string $column_name Column.
	 * @return string
	 */
	public function column_default( $item, $column_name ) {
		return isset( $item[ $column_name ] ) && is_scalar( $item[ $column_name ] ) ? esc_html( (string) $item[ $column_name ] ) : '';
	}

	/**
	 * Text of an empty list: a search or filter found nothing, or there is really no submission.
	 */
	public function no_items() {
		if ( DFV_Store::count() ) {
			echo esc_html__( 'Nothing found.', 'form-vault' ) . ' <a href="' . esc_url( admin_url( 'admin.php?page=' . DFV_Admin_List::MENU_SLUG ) ) . '">' . esc_html__( 'Clear the filter and show all', 'form-vault' ) . '</a>';
			return;
		}
		esc_html_e( 'No submissions yet. Every form of Divi or Contact Form 7 that a visitor sends lands here by itself.', 'form-vault' );
	}
}
