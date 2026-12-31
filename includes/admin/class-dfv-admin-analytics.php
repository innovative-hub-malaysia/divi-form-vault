<?php
/**
 * "Numbers": how many enquiries come in, when, and from where. Three questions, in this order:
 *
 *   1. Do we get enquiries, and more than before?   -> the tiles and the last 30 days
 *   2. Is there one that nobody has opened?         -> "Not opened for 3 days"
 *   3. Which pages, campaigns and forms bring them? -> the bars
 *
 * A number leads to the list that shows the same enquiries. All of them come from DFV_Store, each enquiry once, so they
 * always fit the list. No chart library.
 *
 * @package FormVault
 */

defined( 'ABSPATH' ) || exit;

/**
 * Class DFV_Admin_Analytics
 */
class DFV_Admin_Analytics {

	const CAP       = 'manage_options';
	const MENU_SLUG = 'dfv-analytics';

	/**
	 * Hook registration.
	 */
	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'add_menu' ), 15 );
	}

	/**
	 * Menu Form Vault -> Numbers.
	 */
	public static function add_menu() {
		add_submenu_page(
			DFV_Admin_List::MENU_SLUG,
			__( 'Numbers', 'form-vault' ),
			__( 'Numbers', 'form-vault' ),
			self::CAP,
			self::MENU_SLUG,
			array( __CLASS__, 'render' )
		);
	}

	/**
	 * The screen.
	 */
	public static function render() {
		if ( ! current_user_can( self::CAP ) ) {
			wp_die( esc_html__( 'You do not have permission to view the numbers.', 'form-vault' ) );
		}

		$list = admin_url( 'admin.php?page=' . DFV_Admin_List::MENU_SLUG );
		$lead = array( 'is_spam' => DFV_Store::LEAD );
		$all  = DFV_Store::count( $lead );
		$spam = DFV_Store::count( array( 'is_spam' => DFV_Store::SPAM ) );

		DFV_UI::open( __( 'Numbers', 'form-vault' ), __( 'Without spam and tests', 'form-vault' ) );
		if ( ! $all && ! $spam ) {
			echo '<div class="fv-card fv-empty"><b>' . esc_html__( 'No enquiry yet.', 'form-vault' ) . '</b><span>' . esc_html__( 'When a visitor sends a form of Divi or Contact Form 7, the numbers appear here by themselves.', 'form-vault' ) . '</span></div>';
			DFV_UI::close();
			return;
		}

		// Every day here is a day of the website (its time zone in WordPress). The store counts the same way.
		$month  = array(
			'date_from' => self::local_day( 29 ),
			'date_to'   => self::local_day( 0 ),
		);
		$now    = DFV_Store::count( $lead + $month );
		$before = DFV_Store::count( $lead + array( 'date_from' => self::local_day( 59 ), 'date_to' => self::local_day( 30 ) ) );
		$daily  = DFV_Store::daily_counts( $lead + $month );
		$week   = array( 0, 0 );
		for ( $i = 0; $i < 14; $i++ ) {
			$day                      = self::local_day( $i );
			$week[ $i < 7 ? 0 : 1 ] += isset( $daily[ $day ] ) ? $daily[ $day ] : 0;
		}
		$spam30 = DFV_Store::count( array( 'is_spam' => DFV_Store::SPAM ) + $month );

		echo '<div class="fv-tiles">';
		/* translators: %s: number. */
		self::tile( $now, __( 'Last 30 days', 'form-vault' ), sprintf( __( '%s in the 30 days before', 'form-vault' ), number_format_i18n( $before ) ), $list . '&when=30' );
		/* translators: %s: number. */
		self::tile( $week[0], __( 'Last 7 days', 'form-vault' ), sprintf( __( '%s in the 7 days before', 'form-vault' ), number_format_i18n( $week[1] ) ) );
		self::tile( DFV_Store::count( $lead + array( 'status' => 'new' ) ), __( 'New', 'form-vault' ), __( 'Nobody opened them yet', 'form-vault' ), $list );
		self::tile( $spam30, __( 'Spam', 'form-vault' ), __( 'In the last 30 days', 'form-vault' ), $list . '&spam=1&when=30' );
		self::tile( $all, __( 'All', 'form-vault' ), __( 'Since the first one', 'form-vault' ), $list );
		echo '</div>';

		self::not_opened( $list );
		self::flow( $now, $daily );

		$pages = array();
		foreach ( DFV_Store::group_count( 'page_id', $lead, 8 ) as $id => $count ) {
			$title   = $id ? DFV_Store::name_from_page( get_the_title( $id ) ) : __( 'Not known', 'form-vault' );
			$pages[] = array(
				'label' => '' !== $title ? $title : '#' . $id,
				'count' => $count,
				'link'  => $id ? $list . '&pg=' . (int) $id : '',
			);
		}
		$forms = self::rows_from( DFV_Store::form_counts( $lead, 8 ), $list, 'form' );
		$names = DFV_Store::forms();
		foreach ( $forms as $i => $row ) {
			$forms[ $i ]['label'] = isset( $names[ $row['label'] ] ) ? (string) $names[ $row['label'] ] : $row['label'];
		}
		$none = __( 'None yet. A link in an advert or email needs utm_source for this.', 'form-vault' );
		echo '<div class="fv-two">';
		self::bars( __( 'By page', 'form-vault' ), $pages, $all );
		self::bars( __( 'By form', 'form-vault' ), $forms, $all );
		self::bars( __( 'Came from', 'form-vault' ), self::rows_from( DFV_Store::group_count( 'utm_source', $lead, 8 ), $list, 'src' ), $all, $none );
		self::bars( __( 'By campaign', 'form-vault' ), self::rows_from( DFV_Store::group_count( 'utm_campaign', $lead, 8 ) ), $all, $none );
		self::bars( __( 'By device', 'form-vault' ), self::rows_from( DFV_Store::group_count( 'device', $lead, 4 ) ), $all );
		echo '</div>';
		echo '<p class="fv-note">' . esc_html__( 'Click a number to see its enquiries. The bars count all enquiries since the first one.', 'form-vault' ) . '</p>';
		DFV_UI::close();
	}

	/**
	 * Enquiries that nobody opened for more than 3 days.
	 *
	 * @param string $list Address of the list.
	 */
	protected static function not_opened( $list ) {
		$args  = array(
			'status'  => 'new',
			'is_spam' => DFV_Store::LEAD,
			'date_to' => self::local_day( 3 ),
		);
		$count = DFV_Store::count( $args );
		if ( ! $count ) {
			return;
		}
		echo '<div class="fv-tools"><div class="fv-bar"><b>';
		/* translators: %s: number of enquiries. */
		echo esc_html( sprintf( _n( '%s enquiry not opened for 3 days', '%s enquiries not opened for 3 days', $count, 'form-vault' ), number_format_i18n( $count ) ) );
		echo '</b>' . ( $count > 5 ? '<span class="fv-note">' . esc_html__( 'The oldest 5 are here', 'form-vault' ) . '</span>' : '' ) . '</div><div class="fv-card fv-list">';
		foreach ( DFV_Store::query( $args + array( 'order' => 'ASC', 'number' => 5 ) ) as $row ) {
			DFV_Admin_List::line( $row, $list . '&view=' . (int) $row['id'] );
		}
		echo '</div></div>';
	}

	/**
	 * The last 30 days, one bar for each day.
	 *
	 * @param int   $total Enquiries in this time.
	 * @param array $daily Day => number.
	 */
	protected static function flow( $total, array $daily ) {
		echo '<div class="fv-card fv-box fv-flow"><h2>' . esc_html__( 'Day by day', 'form-vault' ) . '</h2>';
		if ( ! $total ) {
			echo '<p class="fv-note">' . esc_html__( 'No enquiry in the last 30 days.', 'form-vault' ) . '</p></div>';
			return;
		}
		$max = max( 1, $daily ? max( $daily ) : 1 );
		echo '<div class="fv-trend">';
		for ( $i = 29; $i >= 0; $i-- ) {
			$day   = self::local_day( $i );
			$count = isset( $daily[ $day ] ) ? $daily[ $day ] : 0;
			/* translators: 1: date, 2: number of enquiries. */
			$tip = sprintf( _n( '%1$s: %2$d enquiry', '%1$s: %2$d enquiries', $count, 'form-vault' ), self::local_day( $i, 'j M' ), $count );
			echo '<span style="height:' . max( 3, (int) round( $count / $max * 95 ) ) . 'px"' . ( $count ? ' tabindex="0"' : ' class="fv-zero"' ) . ' role="img" aria-label="' . esc_attr( $tip ) . '" data-tip="' . esc_attr( $tip ) . '"><i></i></span>';
		}
		echo '</div><div class="fv-axis"><span>' . esc_html( self::local_day( 29, 'j M' ) ) . '</span><span>' . esc_html__( 'Today', 'form-vault' ) . '</span></div></div>';
	}

	/**
	 * A day some days ago in the time zone of the website.
	 *
	 * @param int    $days_ago 0 = today.
	 * @param string $format   PHP date format.
	 * @return string
	 */
	protected static function local_day( $days_ago, $format = 'Y-m-d' ) {
		$now = new DateTimeImmutable( 'now', wp_timezone() );
		return $now->modify( '-' . (int) $days_ago . ' days' )->format( $format );
	}

	/**
	 * One tile.
	 *
	 * @param int    $number Number.
	 * @param string $label  What it is.
	 * @param string $note   Small text.
	 * @param string $link   Address of the list with these enquiries, empty = none.
	 */
	protected static function tile( $number, $label, $note, $link = '' ) {
		echo '' !== $link ? '<a class="fv-card fv-tile" href="' . esc_url( $link ) . '">' : '<div class="fv-card fv-tile">';
		echo '<span class="n">' . esc_html( number_format_i18n( $number ) ) . '</span><span class="l">' . esc_html( $label ) . '</span><span class="fv-note">' . esc_html( $note ) . '</span>';
		echo '' !== $link ? '</a>' : '</div>';
	}

	/**
	 * Rows for bars(), from a result of the store.
	 *
	 * @param array  $data  Value => number.
	 * @param string $list  Address of the list, empty = no link.
	 * @param string $param Filter of the list for the value.
	 * @return array[]
	 */
	protected static function rows_from( array $data, $list = '', $param = '' ) {
		unset( $data[''] ); // "Not known" is no source.
		$rows = array();
		foreach ( $data as $label => $count ) {
			$rows[] = array(
				'label' => (string) $label,
				'count' => (int) $count,
				'link'  => '' !== $list ? $list . '&' . $param . '=' . rawurlencode( (string) $label ) : '',
			);
		}
		return $rows;
	}

	/**
	 * A card with bars, the biggest first.
	 *
	 * @param string $title Title.
	 * @param array  $rows  label, count, link.
	 * @param int    $total All enquiries: a full bar.
	 * @param string $empty Text when there is nothing.
	 */
	protected static function bars( $title, array $rows, $total, $empty = '' ) {
		echo '<div class="fv-card fv-box"><h2>' . esc_html( $title ) . '</h2>';
		if ( ! $rows ) {
			echo '<p class="fv-note">' . esc_html( '' !== $empty ? $empty : __( 'None yet.', 'form-vault' ) ) . '</p>';
		}
		echo '<div>';
		foreach ( $rows as $row ) {
			$share = $total > 0 ? min( 100, (int) round( $row['count'] / $total * 100 ) ) : 0;
			echo '<div class="fv-num">';
			echo '' !== $row['link'] ? '<a class="t" href="' . esc_url( $row['link'] ) . '">' . esc_html( $row['label'] ) . '</a>' : '<span class="t">' . esc_html( $row['label'] ) . '</span>';
			echo '<span class="c">' . esc_html( number_format_i18n( $row['count'] ) ) . '</span><span class="b"><i style="width:' . (int) max( 1, $share ) . '%"></i></span></div>';
		}
		echo '</div></div>';
	}
}
