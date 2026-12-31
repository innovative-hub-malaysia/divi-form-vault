<?php
/**
 * The look of the screens in wp-admin, the same as in GuardNgin: signs, words, the frame of a page, the short message
 * after a click.
 *
 * @package FormVault
 */

defined( 'ABSPATH' ) || exit;

/**
 * Class DFV_UI
 */
class DFV_UI {

	/** Start of the name of the transient with the message for one user. */
	const SAID = 'dfv_said_';

	/**
	 * Hooks.
	 */
	public static function init() {
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'assets' ) );
	}

	/**
	 * Style and script, only on the screens of Form Vault.
	 *
	 * @param string $screen Name of the screen.
	 */
	public static function assets( $screen ) {
		if ( preg_match( '/_page_dfv-(submissions|analytics|settings)$/', (string) $screen ) ) {
			wp_enqueue_style( 'dfv-admin', DFV_PLUGIN_URL . 'assets/css/dfv-admin.css', array(), DFV_VERSION );
			wp_enqueue_script( 'dfv-admin', DFV_PLUGIN_URL . 'assets/js/dfv-admin.js', array(), DFV_VERSION, true );
		}
	}

	/**
	 * Start of a page. WordPress and other plugins put their notices behind the line, so they stay above everything.
	 * The message of the last click comes first: with the keyboard, "Undo" is near.
	 *
	 * @param string $title Title.
	 * @param string $note  Small text next to it.
	 * @param string $back  Address of the page before, empty = none.
	 * @param string $label Text of the link to it.
	 */
	public static function open( $title, $note = '', $back = '', $label = '' ) {
		echo '<div class="wrap"><hr class="wp-header-end"><div class="fv">';
		$said = get_transient( self::SAID . get_current_user_id() );
		if ( is_array( $said ) && isset( $said['text'], $said['undo'] ) ) {
			delete_transient( self::SAID . get_current_user_id() );
			echo '<div class="fv-toast" role="status"><span>' . esc_html( $said['text'] ) . '</span>';
			if ( $said['undo'] ) {
				self::form( 'undo', array( 'time' => (int) $said['undo'] ) );
				echo '<button class="fv-undo">' . esc_html__( 'Undo', 'form-vault' ) . '</button></form>';
			}
			echo '</div>';
		}
		if ( '' !== $back ) {
			echo '<a class="fv-back" href="' . esc_url( $back ) . '"><span aria-hidden="true">&#8249;</span> ' . esc_html( $label ) . '</a>';
		}
		echo '<div class="fv-head"><h1>' . esc_html( $title ) . '</h1>' . ( '' !== $note ? '<span class="fv-note">' . esc_html( $note ) . '</span>' : '' ) . '</div>';
	}

	/**
	 * End of a page.
	 */
	public static function close() {
		echo '</div></div>';
	}

	/**
	 * Remember a message for the next page of this user. It is shown once.
	 *
	 * @param string $text Text.
	 * @param int    $undo Time of a click that can be taken back, 0 = none.
	 */
	public static function say( $text, $undo = 0 ) {
		set_transient( self::SAID . get_current_user_id(), compact( 'text', 'undo' ), 5 * MINUTE_IN_SECONDS );
	}

	/**
	 * Start of a form that changes something. The caller writes the button and the end of the form.
	 *
	 * @param string $do     What to do, see DFV_Admin_List::handle_row_action().
	 * @param array  $fields More values.
	 * @param string $id     ID of the form.
	 */
	public static function form( $do, array $fields = array(), $id = '' ) {
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"' . ( '' !== $id ? ' id="' . esc_attr( $id ) . '"' : '' ) . '>';
		// Not wp_nonce_field(): there are several forms on a page, and it gives each field the same ID.
		foreach ( array( '_wpnonce' => wp_create_nonce( DFV_Admin_List::NONCE_ACT ), 'action' => 'dfv_row_action' ) + ( '' !== $do ? array( 'do' => $do ) : array() ) + $fields as $name => $value ) {
			echo '<input type="hidden" name="' . esc_attr( $name ) . '" value="' . esc_attr( (string) $value ) . '">';
		}
	}

	/**
	 * The word for a state of DFV_Marks::state().
	 *
	 * @param string $state State.
	 * @return string
	 */
	public static function word( $state ) {
		$words = array(
			'no'    => __( 'Not sent', 'form-vault' ),
			'maybe' => __( 'Maybe not sent', 'form-vault' ),
			'done'  => __( 'Not sent, done', 'form-vault' ),
			'sent'  => __( 'Sent', 'form-vault' ),
			'none'  => __( 'No failure found', 'form-vault' ),
			'ask'   => __( 'Not checked yet', 'form-vault' ),
		);
		return isset( $words[ $state ] ) ? $words[ $state ] : '';
	}

	/**
	 * The sign for a state. It never stands without its word.
	 *
	 * @param string $state State.
	 * @param int    $size  Pixels.
	 * @return string SVG.
	 */
	public static function sign( $state, $size = 24 ) {
		$signs = array(
			'no'  => '<path fill="var(--gn-urgent)" d="M7.8 1.5h8.4l6.300 6.300v8.400l-6.300 6.300H7.800l-6.300-6.300V7.800z"/><path d="M12 6.500v6.500M12 17.200h.01" stroke="#fff" stroke-width="2.600" stroke-linecap="round"/>',
			'ask' => '<circle cx="12" cy="12" r="5.500" stroke="var(--gn-wait)" stroke-width="2"/>',
			'ok'  => '<path d="M5 12.500l4.500 4.500L19 7.500" stroke="' . ( $size > 24 ? 'var(--gn-accent)' : 'var(--gn-good)' ) . '" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/>',
		);
		$sign  = in_array( $state, array( 'no', 'maybe' ), true ) ? 'no' : ( 'ask' === $state ? 'ask' : 'ok' );
		return '<svg width="' . (int) $size . '" height="' . (int) $size . '" viewBox="0 0 24 24" fill="none" aria-hidden="true">' . $signs[ $sign ] . '</svg>';
	}
}
