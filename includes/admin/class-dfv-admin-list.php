<?php
/**
 * The screens with the enquiries: the list, one enquiry, and everything a person can do there.
 *
 * At the top is the one number that counts: enquiries whose email did not go out, so nobody may know about these people.
 * A person can mark them as done. Nothing on these screens is deleted without a question before it.
 *
 * Each enquiry is shown once. A second copy of the old plugin is never in a list, see DFV_Marks.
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
	const PER_PAGE  = 50;

	/** What can be in the address of the list, and goes with a person from page to page. */
	const FILTERS = array( 'form', 'src', 'spam', 'mail', 'pg', 'when', 'from', 'to', 's' );

	/**
	 * Hook registration.
	 */
	public static function init() {
		add_action( 'admin_post_dfv_export_csv', array( __CLASS__, 'handle_export' ) );
		add_action( 'admin_post_dfv_row_action', array( __CLASS__, 'handle_row_action' ) );
		add_action( 'admin_post_dfv_file', array( __CLASS__, 'handle_file' ) );
	}

	// =====================================================================
	// The filter
	// =====================================================================

	/**
	 * The filter in the address of the page.
	 *
	 * @param array|null $from Other values than the address, without slashes.
	 * @return array Name => text, only what is set.
	 */
	public static function chosen( $from = null ) {
		$from = null === $from ? wp_unslash( $_GET ) : $from; // phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- read-only list filtering, sanitized below.
		$out  = array();
		foreach ( self::FILTERS as $name ) {
			$value = isset( $from[ $name ] ) && is_scalar( $from[ $name ] ) ? sanitize_text_field( (string) $from[ $name ] ) : '';
			if ( '' !== $value ) {
				$out[ $name ] = $value;
			}
		}
		return $out;
	}

	/**
	 * The same as arguments for DFV_Store::query(). Without a filter these are all submissions, spam and tests too.
	 *
	 * @param array|null $chosen From chosen(), null = the address of the page.
	 * @return array
	 */
	public static function current_filters( $chosen = null ) {
		$chosen = null === $chosen ? self::chosen() : $chosen;
		$args   = array();
		foreach ( array( 'form' => 'form', 'src' => 'utm_source', 's' => 'search' ) as $name => $arg ) {
			if ( isset( $chosen[ $name ] ) ) {
				$args[ $arg ] = $chosen[ $name ];
			}
		}
		if ( isset( $chosen['pg'] ) ) {
			$args['page_id'] = absint( $chosen['pg'] ); // From "Numbers".
		}
		if ( isset( $chosen['spam'] ) ) {
			$args['is_spam'] = absint( $chosen['spam'] );
		}
		if ( isset( $chosen['mail'] ) && in_array( $chosen['mail'], array( 'unsent', 'ask' ), true ) ) {
			$args['mail']    = 'ask' === $chosen['mail'] ? 'ask' : 'open';
			$args['is_spam'] = DFV_Store::LEAD;
		}
		$when = isset( $chosen['when'] ) ? $chosen['when'] : 'dates';
		$now  = new DateTimeImmutable( 'now', wp_timezone() );
		if ( '30' === $when ) {
			$args['date_from'] = $now->modify( '-29 days' )->format( 'Y-m-d' );
		} elseif ( 'year' === $when ) {
			$args['date_from'] = $now->format( 'Y' ) . '-01-01';
		} else {
			foreach ( array( 'from', 'to' ) as $edge ) {
				if ( isset( $chosen[ $edge ] ) ) {
					$args[ 'date_' . $edge ] = $chosen[ $edge ];
				}
			}
		}
		return $args;
	}

	/**
	 * Address of the list.
	 *
	 * @param array $chosen Filter.
	 * @param array $more   More values, for example view.
	 * @return string
	 */
	protected static function url( array $chosen = array(), array $more = array() ) {
		return add_query_arg( array_map( 'rawurlencode', array_map( 'strval', $chosen + $more ) ), admin_url( 'admin.php?page=' . self::MENU_SLUG ) );
	}

	/**
	 * Route: one enquiry or the list.
	 */
	public static function render() {
		if ( ! current_user_can( self::CAP ) ) {
			wp_die( esc_html__( 'You do not have permission to view enquiries.', 'form-vault' ) );
		}
		$view_id = isset( $_GET['view'] ) ? absint( $_GET['view'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only routing.
		if ( $view_id ) {
			self::render_detail( $view_id );
			return;
		}
		self::render_list();
	}

	// =====================================================================
	// The list
	// =====================================================================

	/**
	 * The list screen.
	 */
	protected static function render_list() {
		$chosen = self::chosen() + array( 'spam' => '0' ); // Spam and tests have their own button.
		$args   = self::current_filters( $chosen );
		$lead   = array( 'is_spam' => DFV_Store::LEAD );
		$open   = DFV_Store::count( $lead + array( 'mail' => 'open' ) );
		$ask    = DFV_Store::count( $lead + array( 'mail' => 'ask' ) );
		$all    = DFV_Store::count( $lead );
		$total  = DFV_Store::count( $args );
		$pages  = max( 1, (int) ceil( $total / self::PER_PAGE ) );
		$paged  = isset( $_GET['paged'] ) ? min( $pages, max( 1, absint( $_GET['paged'] ) ) ) : 1; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only.
		$pick   = ! empty( $_GET['pick'] ) && $total; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only.
		$unsent = isset( $args['mail'] ) && 'open' === $args['mail'];
		$seen   = $unsent ? DFV_Store::stamp( $args ) : ''; // Before the list is read: one that comes in between is not seen yet.
		$rows   = DFV_Store::query( $args + array( 'number' => self::PER_PAGE, 'offset' => ( $paged - 1 ) * self::PER_PAGE ) );

		DFV_UI::open( __( 'Form Vault', 'form-vault' ), __( 'Every enquiry of this website is saved here', 'form-vault' ) );
		self::top_card( $open, $ask, $all, $unsent );

		echo '<div class="fv-tools">';
		self::pills( $chosen, array( $all, $open, $ask ) );
		self::search_form( $chosen );
		echo '</div>';

		echo '<div class="fv-tools">';
		/* translators: %s: number of enquiries. */
		echo '<div class="fv-bar"><b>' . esc_html( sprintf( _n( '%s enquiry', '%s enquiries', $total, 'form-vault' ), number_format_i18n( $total ) ) ) . '</b>';
		if ( $total ) {
			echo '<div class="fv-btns">';
			if ( $unsent ) {
				/* translators: %s: number of enquiries. */
				echo '<button type="button" class="fv-btn" data-ask="fv-done">' . esc_html( sprintf( _n( 'Mark this %s as done', 'Mark these %s as done', $total, 'form-vault' ), number_format_i18n( $total ) ) ) . '</button>';
			}
			echo '<a class="fv-btn" href="' . esc_url( wp_nonce_url( add_query_arg( array_map( 'rawurlencode', $chosen ), admin_url( 'admin-post.php?action=dfv_export_csv' ) ), self::NONCE_ACT ) ) . '">' . esc_html__( 'Download this list for Excel', 'form-vault' ) . '</a>';
			echo '<a class="fv-btn fv-plain" href="' . esc_url( self::url( $chosen, ( $pick ? array() : array( 'pick' => 1 ) ) + ( $paged > 1 ? array( 'paged' => $paged ) : array() ) ) ) . '">' . ( $pick ? esc_html__( 'Stop choosing', 'form-vault' ) : esc_html__( 'Choose several', 'form-vault' ) ) . '</a>';
			echo '</div>';
		}
		echo '</div>';

		if ( $unsent && $total ) {
			DFV_UI::form( 'done', array( 'back' => http_build_query( $chosen ), 'seen' => $seen ) );
			self::question(
				'fv-done',
				/* translators: %s: number of people. */
				sprintf( _n( 'Does somebody take care of this person?', 'Does somebody take care of all %s people?', $total, 'form-vault' ), number_format_i18n( $total ) ),
				__( 'They leave "Needs you now". Nothing is deleted.', 'form-vault' ),
				'<button class="fv-btn fv-main">' . esc_html__( 'Yes, mark as done', 'form-vault' ) . '</button>'
			);
			echo '</form>';
		}

		if ( $pick ) {
			DFV_UI::form( '', array( 'back' => http_build_query( $chosen ) ), 'fv-several' );
			echo '<button name="do" value="" hidden></button>'; // The Enter key in a tick box presses the first button of the form. This one does nothing.
			self::several();
		}
		echo '<div class="fv-card fv-list">';
		foreach ( $rows as $row ) {
			self::line( $row, self::url( $chosen, array( 'view' => (int) $row['id'] ) ), $pick );
		}
		if ( ! $rows ) {
			self::nothing( $all, $unsent );
		}
		echo '</div>';
		if ( $pick ) {
			echo '</form>';
		}
		self::paging( $chosen, $paged, $pages, $pick );
		echo '</div>';
		DFV_UI::close();
	}

	/**
	 * The card at the top: does somebody have to do something?
	 *
	 * @param int  $open Not sent by email, and nobody takes care of them.
	 * @param int  $ask  Not checked yet.
	 * @param int  $all  All enquiries.
	 * @param bool $here Does the list show them already?
	 */
	protected static function top_card( $open, $ask, $all, $here ) {
		echo '<div class="fv-card fv-top"><div class="fv-ring">' . ( $open ? esc_html( number_format_i18n( $open ) ) : DFV_UI::sign( 'sent', 52 ) ) . '</div><div class="fv-top-text">'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- own SVG.
		if ( $open ) {
			$maybe = DFV_Store::count( array( 'is_spam' => DFV_Store::LEAD, 'mail' => 'maybe' ) );
			echo '<span class="fv-now">' . DFV_UI::sign( 'no' ) . ' ' . esc_html__( 'Needs you now', 'form-vault' ) . '</span>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- own SVG.
			/* translators: %s: number of enquiries. */
			echo '<h2>' . esc_html( sprintf( _n( '%s enquiry was not sent by email', '%s enquiries were not sent by email', $open, 'form-vault' ), number_format_i18n( $open ) ) ) . '</h2>';
			echo '<p>' . esc_html( _n( 'This person may still wait for an answer.', 'These people may still wait for an answer.', $open, 'form-vault' ) );
			if ( $maybe ) {
				/* translators: %s: number of enquiries. */
				echo ' ' . esc_html( sprintf( __( 'For %s of them it is not certain.', 'form-vault' ), number_format_i18n( $maybe ) ) );
			}
			echo '</p>';
			if ( ! $here ) {
				echo '<div class="fv-btns"><a class="fv-btn fv-main" href="' . esc_url( self::url( array( 'mail' => 'unsent' ) ) ) . '">' . esc_html( _n( 'Show it', 'Show them', $open, 'form-vault' ) ) . '</a></div>';
			}
		} elseif ( ! $all ) {
			echo '<h2>' . esc_html__( 'No enquiry yet', 'form-vault' ) . '</h2><p>' . esc_html__( 'Every form of Divi or Contact Form 7 that a visitor sends is saved here by itself.', 'form-vault' ) . '</p>';
		} elseif ( $ask ) {
			echo '<h2>' . esc_html__( 'Nothing to do now', 'form-vault' ) . '</h2><p>' . esc_html__( 'As far as Form Vault knows, no enquiry is waiting for you.', 'form-vault' ) . '</p>';
		} else {
			$lead = array( 'is_spam' => DFV_Store::LEAD );
			$text = __( 'No failed emails found.', 'form-vault' );
			if ( DFV_Store::count( $lead + array( 'done' => true ) ) ) {
				$text = __( 'No enquiry is waiting for you.', 'form-vault' );
			} elseif ( DFV_Store::count( $lead + array( 'mail' => 'sent' ) ) === $all ) {
				$text = __( 'Every enquiry was sent by email.', 'form-vault' );
			}
			echo '<h2>' . esc_html__( 'All fine', 'form-vault' ) . '</h2><p>' . esc_html( $text ) . '</p>';
		}
		if ( $ask ) {
			/* translators: %s: number of enquiries. */
			echo '<p class="fv-note">' . esc_html( sprintf( _n( '%s enquiry is not checked yet.', '%s enquiries are not checked yet.', $ask, 'form-vault' ), number_format_i18n( $ask ) ) ) . '</p>';
		}
		echo '</div></div>';
	}

	/**
	 * The buttons for the kinds of enquiries. Each one with its number, without the search.
	 *
	 * @param array $chosen  Filter.
	 * @param int[] $numbers All, not sent, not checked.
	 */
	protected static function pills( array $chosen, array $numbers ) {
		$mail = isset( $chosen['mail'] ) ? $chosen['mail'] : '';
		$now  = in_array( $mail, array( 'unsent', 'ask' ), true ) ? $mail : ( in_array( $chosen['spam'], array( '1', '2' ), true ) ? $chosen['spam'] : '0' );
		$rest = array_diff_key( $chosen, array( 'mail' => 1, 'spam' => 1 ) );
		$list = array(
			'0'      => array( __( 'All', 'form-vault' ), $numbers[0], array() ),
			'unsent' => array( __( 'Not sent by email', 'form-vault' ), $numbers[1], array( 'mail' => 'unsent' ) ),
			'ask'    => array( __( 'Not checked yet', 'form-vault' ), $numbers[2], array( 'mail' => 'ask' ) ),
			'1'      => array( __( 'Spam', 'form-vault' ), DFV_Store::count( array( 'is_spam' => DFV_Store::SPAM ) ), array( 'spam' => '1' ) ),
			'2'      => array( __( 'Tests', 'form-vault' ), DFV_Store::count( array( 'is_spam' => DFV_Store::TEST ) ), array( 'spam' => '2' ) ),
		);
		if ( ! $numbers[2] && 'ask' !== $now ) {
			unset( $list['ask'] );
		}
		echo '<nav class="fv-pills" aria-label="' . esc_attr__( 'Kinds of enquiries', 'form-vault' ) . '">';
		foreach ( $list as $key => $one ) {
			echo '<a class="fv-pill" href="' . esc_url( self::url( $one[2] + $rest ) ) . '"' . ( (string) $key === $now ? ' aria-current="page"' : '' ) . '>' . esc_html( $one[0] . ' ' . number_format_i18n( $one[1] ) ) . '</a>';
		}
		echo '</nav>';
	}

	/**
	 * Search, form and time.
	 *
	 * @param array $chosen Filter.
	 */
	protected static function search_form( array $chosen ) {
		$is = static function ( $name ) use ( $chosen ) {
			return isset( $chosen[ $name ] ) ? $chosen[ $name ] : '';
		};
		$when  = '' === $is( 'when' ) && '' !== $is( 'from' ) . $is( 'to' ) ? 'dates' : $is( 'when' );
		$names = DFV_Store::form_names();

		echo '<form class="fv-find" method="get" action="' . esc_url( admin_url( 'admin.php' ) ) . '"><input type="hidden" name="page" value="' . esc_attr( self::MENU_SLUG ) . '">';
		foreach ( array_intersect_key( $chosen, array_flip( array( 'mail', 'spam', 'src', 'pg' ) ) ) as $name => $value ) {
			echo '<input type="hidden" name="' . esc_attr( $name ) . '" value="' . esc_attr( $value ) . '">';
		}
		echo '<input type="search" name="s" value="' . esc_attr( $is( 's' ) ) . '" placeholder="' . esc_attr__( 'Name, email or word', 'form-vault' ) . '" aria-label="' . esc_attr__( 'Search', 'form-vault' ) . '">';

		echo '<select name="form" aria-label="' . esc_attr__( 'Form', 'form-vault' ) . '" data-send><option value="">' . esc_html__( 'All forms', 'form-vault' ) . '</option>';
		foreach ( $names as $form => $name ) {
			echo '<option value="' . esc_attr( $form ) . '"' . selected( $is( 'form' ), (string) $form, false ) . '>' . esc_html( $name['label'] ) . '</option>';
		}
		echo '</select>';

		echo '<select name="when" aria-label="' . esc_attr__( 'Time', 'form-vault' ) . '" data-send data-dates="dates">';
		foreach ( array(
			''      => __( 'Any time', 'form-vault' ),
			'30'    => __( 'Last 30 days', 'form-vault' ),
			'year'  => __( 'This year', 'form-vault' ),
			'dates' => __( 'Choose dates', 'form-vault' ),
		) as $value => $label ) {
			echo '<option value="' . esc_attr( $value ) . '"' . selected( $when, (string) $value, false ) . '>' . esc_html( $label ) . '</option>';
		}
		echo '</select>';
		echo '<span class="fv-dates"' . ( 'dates' === $when ? '' : ' hidden' ) . '>';
		foreach ( array( 'from' => __( 'From', 'form-vault' ), 'to' => __( 'To', 'form-vault' ) ) as $name => $label ) {
			echo '<label>' . esc_html( $label ) . ' <input type="date" name="' . esc_attr( $name ) . '" value="' . esc_attr( 'dates' === $when ? $is( $name ) : '' ) . '"' . ( 'dates' === $when ? '' : ' disabled' ) . '></label>';
		}
		echo '</span><button class="fv-btn">' . esc_html__( 'Search', 'form-vault' ) . '</button></form>';

		// From a link in "Numbers". There is no field for these.
		$chips = array();
		if ( '' !== $is( 'src' ) ) {
			/* translators: %s: where visitors came from, for example google. */
			$chips['src'] = sprintf( __( 'Came from: %s', 'form-vault' ), $is( 'src' ) );
		}
		if ( absint( $is( 'pg' ) ) ) {
			$title = DFV_Store::name_from_page( get_the_title( absint( $is( 'pg' ) ) ) );
			/* translators: %s: title of a page. */
			$chips['pg'] = sprintf( __( 'Page: %s', 'form-vault' ), '' !== $title ? $title : absint( $is( 'pg' ) ) );
		}
		if ( $chips ) {
			echo '<div class="fv-chips">';
			foreach ( $chips as $name => $text ) {
				echo '<a class="fv-chip" href="' . esc_url( self::url( array_diff_key( $chosen, array( $name => 1 ) ) ) ) . '">' . esc_html( $text ) . ' <span aria-hidden="true">&#215;</span><span class="screen-reader-text">' . esc_html__( 'Take this filter away', 'form-vault' ) . '</span></a>';
			}
			echo '</div>';
		}
	}

	/**
	 * One enquiry in the list.
	 *
	 * @param array  $row  Submission.
	 * @param string $url  Its page.
	 * @param bool   $pick With a box to tick?
	 */
	public static function line( array $row, $url, $pick = false ) {
		$read  = DFV_Fields::read( $row['fields'] );
		$who   = DFV_Fields::who( $read );
		$lead  = DFV_Store::LEAD === (int) $row['is_spam'];
		$state = $lead ? DFV_Marks::state( $row ) : 'sent';
		$word  = $lead ? DFV_UI::word( $state ) : ( DFV_Store::TEST === (int) $row['is_spam'] ? __( 'Test', 'form-vault' ) : __( 'Spam', 'form-vault' ) );
		$tag   = $pick ? 'label' : 'a';
		echo '<' . $tag . ' class="fv-row"' . ( $pick ? '' : ' href="' . esc_url( $url ) . '"' ) . '>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- one of two words.
		if ( $pick ) {
			echo '<input type="checkbox" name="ids[]" value="' . (int) $row['id'] . '">';
		}
		echo $lead ? DFV_UI::sign( $state ) : '<span class="fv-nosign"></span>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- own SVG.
		echo '<span class="fv-who"><b>' . esc_html( $who );
		if ( $lead && 'new' === $row['status'] ) {
			echo ' <i class="fv-new">' . esc_html__( 'New', 'form-vault' ) . '</i>';
		}
		echo '</b><span>' . esc_html( DFV_Fields::about( $read ) ) . '</span></span>';
		echo '<span class="fv-state"><span>' . esc_html( DFV_Store::local_time( $row['submitted_at'], 'j M Y' ) ) . '</span><strong' . ( in_array( $state, array( 'no', 'maybe' ), true ) ? ' class="fv-bad"' : '' ) . '>' . esc_html( $word ) . '</strong></span>';
		echo '</' . $tag . '>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- one of two words.
	}

	/**
	 * What can be done with the ticked ones.
	 */
	protected static function several() {
		echo '<div class="fv-bar fv-several"><label class="fv-all"><input type="checkbox" data-all> ' . esc_html__( 'All on this page', 'form-vault' ) . '</label><div class="fv-btns">';
		foreach ( array(
			'spam'    => __( 'This is spam', 'form-vault' ),
			'genuine' => __( 'This is not spam', 'form-vault' ),
			'read'    => __( 'Mark as opened', 'form-vault' ),
			'unread'  => __( 'Mark as new', 'form-vault' ),
		) as $do => $label ) {
			echo '<button class="fv-btn" name="do" value="' . esc_attr( $do ) . '">' . esc_html( $label ) . '</button>';
		}
		echo '<button type="button" class="fv-btn fv-plain" data-ask="fv-delete">' . esc_html__( 'Delete', 'form-vault' ) . '</button></div></div>';
		self::question( 'fv-delete', __( 'Delete the ticked enquiries for good?', 'form-vault' ), DFV_Files::any() ? __( 'Nobody can bring them back. The files that visitors sent are deleted with them.', 'form-vault' ) : __( 'Nobody can bring them back.', 'form-vault' ), '<button class="fv-btn fv-danger" name="do" value="delete">' . esc_html__( 'Yes, delete', 'form-vault' ) . '</button>' );
	}

	/**
	 * A question before something big. It opens with a button that has data-ask.
	 *
	 * @param string $id     ID.
	 * @param string $title  Question.
	 * @param string $text   What happens.
	 * @param string $button The button that does it, as HTML.
	 */
	protected static function question( $id, $title, $text, $button ) {
		echo '<div class="fv-card fv-box fv-ask" id="' . esc_attr( $id ) . '" role="group" aria-labelledby="' . esc_attr( $id ) . '-t" hidden><h2 id="' . esc_attr( $id ) . '-t" tabindex="-1">' . esc_html( $title ) . '</h2><p>' . esc_html( $text ) . '</p><div class="fv-btns">' . $button . '<button type="button" class="fv-btn" data-no>' . esc_html__( 'No, go back', 'form-vault' ) . '</button></div></div>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- the button is escaped where it is made.
	}

	/**
	 * Text of an empty list.
	 *
	 * @param int  $all    All enquiries.
	 * @param bool $unsent Only those that were not sent?
	 */
	protected static function nothing( $all, $unsent ) {
		echo '<div class="fv-empty"><b>' . ( $unsent ? esc_html__( 'Nothing here. No enquiry is waiting.', 'form-vault' ) : ( $all ? esc_html__( 'Nothing found.', 'form-vault' ) : esc_html__( 'No enquiry yet.', 'form-vault' ) ) ) . '</b>';
		if ( $all ) {
			echo '<a class="fv-btn" href="' . esc_url( self::url() ) . '">' . esc_html__( 'Show all enquiries', 'form-vault' ) . '</a>';
		}
		echo '</div>';
	}

	/**
	 * Links to the other pages of the list.
	 *
	 * @param array $chosen Filter.
	 * @param int   $paged  This page.
	 * @param int   $pages  Number of pages.
	 * @param bool  $pick   With boxes to tick?
	 */
	protected static function paging( array $chosen, $paged, $pages, $pick ) {
		if ( $pages < 2 ) {
			return;
		}
		$more = $pick ? array( 'pick' => 1 ) : array();
		echo '<nav class="fv-bar fv-paging" aria-label="' . esc_attr__( 'Pages', 'form-vault' ) . '">';
		echo $paged > 1 ? '<a class="fv-btn" href="' . esc_url( self::url( $chosen, array( 'paged' => $paged - 1 ) + $more ) ) . '">' . esc_html__( 'Newer', 'form-vault' ) . '</a>' : '<span></span>';
		/* translators: 1: number of this page, 2: number of pages. */
		echo '<span class="fv-note">' . esc_html( sprintf( __( 'Page %1$s of %2$s', 'form-vault' ), number_format_i18n( $paged ), number_format_i18n( $pages ) ) ) . '</span>';
		echo $paged < $pages ? '<a class="fv-btn" href="' . esc_url( self::url( $chosen, array( 'paged' => $paged + 1 ) + $more ) ) . '">' . esc_html__( 'Older', 'form-vault' ) . '</a>' : '<span></span>';
		echo '</nav>';
	}

	// =====================================================================
	// One enquiry
	// =====================================================================

	/**
	 * The page of one enquiry. Looking at a new one marks it as opened.
	 *
	 * @param int $id Row id.
	 */
	protected static function render_detail( $id ) {
		$chosen = self::chosen();
		$row    = DFV_Store::get( $id );
		if ( $row && isset( $row['fields']['_double'] ) ) {
			$row = DFV_Store::get( $row['fields']['_double'] ); // An old link to the second copy.
		}
		if ( ! $row ) {
			DFV_UI::open( __( 'This enquiry is not here any more', 'form-vault' ), '', self::url( $chosen ), __( 'All enquiries', 'form-vault' ) );
			DFV_UI::close();
			return;
		}
		$id = (int) $row['id'];
		if ( 'new' === $row['status'] ) {
			DFV_Store::update_fields( $id, array( 'status' => 'read' ) );
		}
		$read = DFV_Fields::read( $row['fields'] );
		$date = DFV_Store::local_time( $row['submitted_at'], 'j M Y, H:i' );
		$form = DFV_Store::form_label( $row, DFV_Store::form_names() );
		$back = array(
			'id'   => $id,
			'back' => http_build_query( $chosen ),
		);

		DFV_UI::open( DFV_Fields::who( $read ), $date, self::url( $chosen ), __( 'All enquiries', 'form-vault' ) );
		self::state_card( $row, $back );

		echo '<div class="fv-card fv-box"><h2>' . esc_html__( 'The enquiry', 'form-vault' ) . '</h2><dl>';
		$copy  = array( $date );
		$files = DFV_Files::of( $row );
		$place = 0;
		foreach ( (array) $row['fields'] as $key => $value ) {
			if ( '_' === substr( (string) $key, 0, 1 ) ) {
				continue;
			}
			$file = isset( $files[ $place ] ) ? $files[ $place ] : '';
			$text = '' !== $file ? DFV_Files::shown( $file, $value ) : trim( DFV_Fields::text( $value ) );
			if ( '' !== $text ) {
				$copy[] = DFV_Fields::label( $key ) . ': ' . $text;
				self::fact( DFV_Fields::label( $key ), '' !== $file ? self::file_link( $id, $place, $file, $text ) : nl2br( esc_html( $text ) ) );
			}
			++$place;
		}
		$page = '' !== (string) $row['page_title'] ? DFV_Store::name_from_page( $row['page_title'] ) : (string) $row['page_url'];
		if ( '' !== $page ) {
			$link = '' !== (string) $row['page_url'] ? '<a href="' . esc_url( $row['page_url'] ) . '" target="_blank" rel="noopener">' . esc_html( $page ) . '</a>' : esc_html( $page );
			/* translators: 1: name of a form, 2: title of a page. */
			$text   = __( '%1$s, on the page "%2$s"', 'form-vault' );
			$copy[] = __( 'Form', 'form-vault' ) . ': ' . sprintf( $text, $form, $page );
			$form   = sprintf( esc_html( $text ), esc_html( $form ), $link );
		} else {
			$form = esc_html( $form );
		}
		self::fact( __( 'Form', 'form-vault' ), $form );
		echo '</dl>';

		$copies = DFV_Store::copies( $id );
		if ( $copies ) {
			/* translators: %s: number of the other copy. */
			echo '<p class="fv-note">' . esc_html( sprintf( __( 'The old plugin saved this enquiry twice. You see it once. The second copy is kept, number %s.', 'form-vault' ), implode( ', ', $copies ) ) ) . '</p>';
		}

		echo '<details><summary>' . esc_html__( 'Details', 'form-vault' ) . '</summary><dl>';
		foreach ( array(
			__( 'Number', 'form-vault' )              => $id,
			__( 'Came from', 'form-vault' )           => trim( $row['utm_source'] . ' / ' . $row['utm_medium'], ' /' ),
			__( 'Campaign', 'form-vault' )            => $row['utm_campaign'],
			__( 'Search word / advert', 'form-vault' ) => trim( $row['utm_term'] . ' / ' . $row['utm_content'], ' /' ),
			__( 'First page', 'form-vault' )          => $row['landing_page'],
			__( 'Website before', 'form-vault' )      => $row['referrer'],
			__( 'Address of the page', 'form-vault' ) => $row['page_url'],
			__( 'Device', 'form-vault' )              => $row['device'],
			__( 'IP address', 'form-vault' )          => $row['ip'],
			__( 'Browser', 'form-vault' )             => $row['user_agent'],
			__( 'Saved by', 'form-vault' )            => $row['source'],
			__( 'ID of the form', 'form-vault' )      => $row['form_id'],
		) as $label => $value ) {
			if ( '' !== (string) $value ) {
				self::fact( $label, esc_html( (string) $value ) );
			}
		}
		foreach ( $read['notes'] as $key => $value ) {
			self::fact( DFV_Fields::label( $key ), '<code>' . esc_html( $value ) . '</code>' );
		}
		echo '</dl></details>';

		echo '<div class="fv-btns">';
		DFV_UI::form( (int) $row['is_spam'] ? 'genuine' : 'spam', $back );
		echo '<button class="fv-btn">' . esc_html( self::spam_button( $row['is_spam'] ) ) . '</button></form>';
		echo '<button type="button" class="fv-btn fv-plain" data-ask="fv-delete">' . esc_html__( 'Delete', 'form-vault' ) . '</button></div>';
		echo '</div>';

		$text  = $copies ? __( 'Nobody can bring it back. The second copy goes with it.', 'form-vault' ) : __( 'Nobody can bring it back.', 'form-vault' );
		$there = count( array_filter( array_map( array( 'DFV_Files', 'path' ), $files ) ) );
		if ( $there ) {
			$text .= ' ' . _n( 'Its file is deleted too.', 'Its files are deleted too.', $there, 'form-vault' );
		}
		DFV_UI::form( 'delete', $back );
		self::question( 'fv-delete', __( 'Delete this enquiry for good?', 'form-vault' ), $text, '<button class="fv-btn fv-danger">' . esc_html__( 'Yes, delete', 'form-vault' ) . '</button>' );
		echo '</form>';
		echo '<textarea id="fv-copy" readonly hidden aria-label="' . esc_attr__( 'The enquiry as text', 'form-vault' ) . '">' . esc_textarea( implode( "\n", $copy ) ) . '</textarea>';
		DFV_UI::close();
	}

	/**
	 * A file of the visitor, see DFV_Files.
	 *
	 * @param int    $id    Number of the enquiry.
	 * @param int    $place Place of the field, see DFV_Files::of().
	 * @param string $file  Name of the file.
	 * @param string $name  Name for a person, see DFV_Files::shown().
	 * @return string HTML.
	 */
	protected static function file_link( $id, $place, $file, $name ) {
		$path = DFV_Files::path( $file );
		if ( '' === $path ) {
			return esc_html( $name ) . '<br><span class="fv-note">' . esc_html__( 'This file is not on the website any more.', 'form-vault' ) . '</span>';
		}
		$url = admin_url( 'admin-post.php?action=dfv_file&id=' . $id . '&field=' . $place . '&_wpnonce=' . wp_create_nonce( self::file_nonce( $id, $place ) ) );
		return '<a href="' . esc_url( $url ) . '">' . esc_html( $name ) . '</a> <span class="fv-note">' . esc_html( (string) size_format( filesize( $path ) ) ) . '</span>';
	}

	/**
	 * A link is good for one file only.
	 *
	 * @param int $id    Number of the enquiry.
	 * @param int $place Place of the field.
	 * @return string
	 */
	protected static function file_nonce( $id, $place ) {
		return 'dfv_file_' . (int) $id . '_' . (int) $place;
	}

	/**
	 * One line of facts.
	 *
	 * @param string $label Name.
	 * @param string $html  Value, escaped.
	 */
	protected static function fact( $label, $html ) {
		echo '<div><dt>' . esc_html( $label ) . '</dt><dd>' . $html . '</dd></div>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped by the caller.
	}

	/**
	 * Text of the button that makes it spam, or takes that back.
	 *
	 * @param mixed $kind Column is_spam.
	 * @return string
	 */
	protected static function spam_button( $kind ) {
		if ( DFV_Store::TEST === (int) $kind ) {
			return __( 'This is a real enquiry', 'form-vault' );
		}
		return (int) $kind ? __( 'This is not spam', 'form-vault' ) : __( 'This is spam', 'form-vault' );
	}

	/**
	 * What is known about the email, and what to do.
	 *
	 * @param array $row  Submission.
	 * @param array $back Values for the forms.
	 */
	protected static function state_card( array $row, array $back ) {
		$kind  = (int) $row['is_spam'];
		$state = DFV_Marks::state( $row );
		$bad   = DFV_Store::LEAD === $kind && in_array( $state, array( 'no', 'maybe' ), true );
		$word  = DFV_UI::word( $state );
		if ( DFV_Store::TEST === $kind ) {
			$word = __( 'Test', 'form-vault' );
		} elseif ( $kind ) {
			$word = __( 'Spam', 'form-vault' );
		} elseif ( in_array( $state, array( 'no', 'maybe', 'sent' ), true ) ) {
			/* translators: %s: Not sent, Maybe not sent, or Sent. */
			$word = sprintf( __( '%s by email', 'form-vault' ), $word );
		}
		echo '<div class="fv-card fv-box fv-panel"><div class="' . ( $bad ? 'fv-now' : 'fv-is' ) . '">' . ( $kind ? '' : DFV_UI::sign( $state ) ) . ' <b>' . esc_html( $word ) . '</b></div>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- own SVG.
		echo '<p>' . esc_html( DFV_Store::TEST === $kind ? DFV_Formtest::explain( $row ) : ( $kind ? __( 'It looks like spam, so it is not counted. Nothing was blocked.', 'form-vault' ) : self::explain( $row, $state ) ) ) . '</p>';
		if ( $bad ) {
			echo '<ol><li><span class="fv-n">1</span><div><span>' . esc_html__( 'Somebody must answer this person. Copy the enquiry and send it to the one who answers for this website.', 'form-vault' ) . '</span><button type="button" class="fv-btn fv-main" data-copy="' . esc_attr__( 'Copied', 'form-vault' ) . '" data-hand="' . esc_attr__( 'Please copy this text by hand.', 'form-vault' ) . '">' . esc_html__( 'Copy the enquiry', 'form-vault' ) . '</button></div></li>';
			echo '<li><span class="fv-n">2</span><div><span>' . esc_html__( 'Is it sent? Then this one is finished.', 'form-vault' ) . '</span>';
			DFV_UI::form( 'done', $back );
			echo '<button class="fv-btn">' . esc_html__( 'Done', 'form-vault' ) . '</button></form></div></li></ol>';
		} elseif ( ! $kind && 'done' === $state ) {
			DFV_UI::form( 'open', $back );
			echo '<button class="fv-btn">' . esc_html__( 'Not done, open it again', 'form-vault' ) . '</button></form>';
		}
		echo '</div>';
	}

	/**
	 * A state in one or two sentences.
	 *
	 * @param array  $row   Submission.
	 * @param string $state From DFV_Marks::state().
	 * @return string
	 */
	protected static function explain( array $row, $state ) {
		if ( 'no' === $state && 'stopped' === $row['fields']['_mail'] ) {
			return __( 'Another plugin of this website stopped the email, so nobody got a message about this enquiry. The visitor saw that it did not work.', 'form-vault' );
		}
		$texts = array(
			'no'    => __( 'The website could not send the email, so nobody got a message about this enquiry.', 'form-vault' ),
			'maybe' => __( 'The server stopped while it was sending. Maybe the email went out, maybe not.', 'form-vault' ),
			'sent'  => __( 'The mail server took the email. We cannot see if somebody read it.', 'form-vault' ),
			'none'  => __( 'GuardNgin looked in the records of the website and found no failed email for this enquiry.', 'form-vault' ),
			'ask'   => defined( 'GUARDNGIN_VERSION' ) ? __( 'We do not know yet if the email went out. GuardNgin compares it with the records of the website.', 'form-vault' ) : __( 'We do not know if the email went out. The plugin GuardNgin can find it out.', 'form-vault' ),
			'done'  => __( 'The email was not sent. Somebody took care of this person.', 'form-vault' ),
		);
		return $texts[ $state ];
	}

	// =====================================================================
	// What the buttons do
	// =====================================================================

	/**
	 * Everything that changes enquiries: spam, genuine, read, unread, done, open, undo, delete.
	 */
	public static function handle_row_action() {
		if ( ! current_user_can( self::CAP ) ) {
			wp_die( esc_html__( 'You do not have permission to do this.', 'form-vault' ) );
		}
		check_admin_referer( self::NONCE_ACT );

		$sent = wp_unslash( $_POST ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- each value below.
		$do   = isset( $sent['do'] ) ? sanitize_key( $sent['do'] ) : '';
		$id   = isset( $sent['id'] ) ? absint( $sent['id'] ) : 0;
		$ids  = $id ? array( $id ) : array_filter( array_map( 'absint', isset( $sent['ids'] ) ? (array) $sent['ids'] : array() ) );
		$back = array();
		if ( isset( $sent['back'] ) && is_string( $sent['back'] ) ) {
			parse_str( $sent['back'], $back );
		}
		$back = self::chosen( $back );
		$set  = array(
			'spam'    => array( 'is_spam' => DFV_Store::SPAM ),
			'genuine' => array( 'is_spam' => DFV_Store::LEAD ),
			'read'    => array( 'status' => 'read' ),
			'unread'  => array( 'status' => 'new' ),
		);
		$url  = self::url( $back );

		if ( isset( $set[ $do ] ) ) {
			foreach ( $ids as $one ) {
				DFV_Marks::update( $one, $set[ $do ] );
			}
			/* translators: %s: number of enquiries. */
			$many = sprintf( _n( 'Changed: %s enquiry', 'Changed: %s enquiries', count( $ids ), 'form-vault' ), number_format_i18n( count( $ids ) ) );
			$text = array(
				'spam'    => __( 'This is spam now', 'form-vault' ),
				'genuine' => __( 'This is a real enquiry now', 'form-vault' ),
			);
			DFV_UI::say( $ids ? ( $id && isset( $text[ $do ] ) ? $text[ $do ] : $many ) : __( 'Nothing was ticked', 'form-vault' ) );
			$url = $id ? self::url( $back, array( 'view' => $id ) ) : $url;
		} elseif ( 'delete' === $do ) {
			$gone = DFV_Store::delete( $ids ) ? count( $ids ) : 0;
			/* translators: %s: number of enquiries. */
			$many  = sprintf( _n( '%s enquiry deleted', '%s enquiries deleted', $gone, 'form-vault' ), number_format_i18n( $gone ) );
			$stuck = DFV_Files::warning();
			DFV_UI::say( $ids ? $many . ( '' !== $stuck ? '. ' . $stuck : '' ) : __( 'Nothing was ticked', 'form-vault' ) );
		} elseif ( 'done' === $do ) {
			$url = self::mark_done( $id, $back, isset( $sent['seen'] ) && is_string( $sent['seen'] ) ? $sent['seen'] : '' );
		} elseif ( 'open' === $do && $id ) {
			DFV_Marks::undo( array( 'id' => $id ) );
			$url = self::url( $back, array( 'view' => $id ) );
		} elseif ( 'undo' === $do && ! empty( $sent['time'] ) ) {
			DFV_Marks::undo( array( 'done' => absint( $sent['time'] ) ) );
			DFV_UI::say( __( 'Taken back', 'form-vault' ) );
			$url = self::url( array( 'mail' => 'unsent' ) );
		}

		wp_safe_redirect( $url );
		exit;
	}

	/**
	 * Mark one enquiry, or all of a list, as done.
	 *
	 * @param int    $id   Number, 0 = the list.
	 * @param array  $back Filter of the list.
	 * @param string $seen Stamp of the list that the person saw. When there are others now, nothing is marked: nobody saw these.
	 * @return string Where to go.
	 */
	protected static function mark_done( $id, array $back, $seen ) {
		$args = $id ? array( 'id' => $id ) : self::current_filters( array( 'mail' => 'unsent' ) + $back );
		if ( ! $id && DFV_Store::stamp( $args ) !== $seen ) {
			DFV_UI::say( __( 'The list changed in the meantime. Please look at it again.', 'form-vault' ) );
			return self::url( array( 'mail' => 'unsent' ) + $back );
		}
		list( $done, $time ) = DFV_Marks::done( $args );
		/* translators: %s: number of enquiries. */
		DFV_UI::say( $id ? __( 'Done', 'form-vault' ) : sprintf( _n( '%s enquiry done', '%s enquiries done', $done, 'form-vault' ), number_format_i18n( $done ) ), $done ? $time : 0 );
		return self::url( DFV_Store::count( array( 'is_spam' => DFV_Store::LEAD, 'mail' => 'open' ) ) ? array( 'mail' => 'unsent' ) : array() );
	}

	/**
	 * Download a file that a visitor sent. The address has only two numbers, never a name: what they
	 * mean is looked up in the enquiry, so nobody can ask for another file.
	 */
	public static function handle_file() {
		if ( ! current_user_can( self::CAP ) ) {
			wp_die( esc_html__( 'You do not have permission to do this.', 'form-vault' ), '', array( 'response' => 403 ) );
		}
		$id    = isset( $_GET['id'] ) ? absint( $_GET['id'] ) : 0;
		$place = isset( $_GET['field'] ) ? absint( $_GET['field'] ) : 0;
		check_admin_referer( self::file_nonce( $id, $place ) );

		$row   = DFV_Store::get( $id );
		$files = $row ? DFV_Files::of( $row ) : array();
		$path  = isset( $files[ $place ] ) ? DFV_Files::path( $files[ $place ] ) : '';
		if ( '' === $path ) {
			wp_die( esc_html__( 'This file is not on the website any more.', 'form-vault' ), '', array( 'response' => 404, 'back_link' => true ) );
		}
		$values = array();
		foreach ( $row['fields'] as $key => $value ) {
			if ( '_' !== substr( (string) $key, 0, 1 ) ) {
				$values[] = $value;
			}
		}
		DFV_Files::send( $path, DFV_Files::shown( $files[ $place ], $values[ $place ] ) );
		exit;
	}

	/**
	 * The file for Excel, with exactly what the list shows. Without a filter: everything.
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
		DFV_CSV::write( $out, $rows );
		fclose( $out ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- streaming CSV.
		exit;
	}
}
