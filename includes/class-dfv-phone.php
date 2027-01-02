<?php
/**
 * A phone number with a country code in a Divi contact form.
 *
 * Divi 4 has no such field. So a normal field of the type "Input Field" whose Field ID is fv-phone, or begins with fv-phone-,
 * gets a button with a flag and a country code in front. A field of Divi has no CSS class of its own.
 *
 *   1. field() adds the button, out of sight. The script shows it and writes the chosen country into a hidden field.
 *      Without the script it is the field of Divi, and the number is sent as the visitor wrote it.
 *   2. The form comes with the number and the country. read() makes one text of both, for example
 *      "+60 12 345 6789 (Malaysia)", before Divi looks at the field. So its email and the enquiry have it.
 *
 * An enquiry is worth more than a perfect number: nothing is refused here, and what is not sure stays as the visitor wrote it.
 *
 * @package FormVault
 */

defined( 'ABSPATH' ) || exit;

/**
 * Class DFV_Phone
 */
class DFV_Phone {

	/** When the website does not say its country. */
	const COUNTRY = 'MY';

	/** Wide signs from a Chinese or Japanese keyboard. A server can be without mbstring, which has a function for it. */
	const WIDE = array( '０' => '0', '１' => '1', '２' => '2', '３' => '3', '４' => '4', '５' => '5', '６' => '6', '７' => '7', '８' => '8', '９' => '9', '＋' => '+', '－' => '-', '（' => '(', '）' => ')', '．' => '.', '／' => '/', '　' => ' ' );

	/** Fields of this request that are done: the page can draw the same form twice. @var bool[] */
	protected static $done = array();

	/**
	 * Hook registration. Only with Divi.
	 */
	public static function init() {
		add_filter( 'et_pb_contact_field_shortcode_output', array( __CLASS__, 'field' ) );
		add_filter( 'rocket_rucss_safelist', array( __CLASS__, 'keep_styles' ) );
	}

	/**
	 * WP Rocket, "Remove Unused CSS": it drops what is not on the page when it loads, such as the list of countries or the name
	 * of a chosen file. So the styles of the fields fv-phone and fv-file stay. Its list knows addresses of files and selectors.
	 *
	 * @param mixed $list What stays.
	 * @return array
	 */
	public static function keep_styles( $list ) {
		return array_merge( (array) $list, array( wp_make_link_relative( DFV_PLUGIN_URL ) . 'assets/css/(.*).css', '(.*).fv-(.*)' ) );
	}

	/**
	 * Add the button, and read what came with the form. Divi makes the fields before it looks at the form itself.
	 *
	 * The field of Divi stays as it is and where it is: its script takes only input[type=text], and the title from the label beside it.
	 *
	 * @param mixed $html The field of Divi. Not a text in the Divi Builder.
	 * @return mixed
	 */
	public static function field( $html ) {
		if ( ! is_string( $html ) || ! preg_match( '~<input type="text"[^>]* name="(et_pb_contact_fv-phone((?:-[a-z0-9_-]+)?)_\d+)"[^>]*>~', $html, $m ) ) {
			return $html;
		}
		$country = self::read( $m[1] );
		// No limit for the signs and the length: a visitor can write +, and a wrong number is better than no enquiry.
		$input = preg_replace( '~ (pattern|title|minlength|maxlength)="[^"]*"~', '', $m[0] );
		$input = str_replace( '<input ', '<input inputmode="tel" autocomplete="tel" ', $input );
		$box   = '<button type="button" class="input fv-phone-code" hidden aria-haspopup="dialog" aria-expanded="false" data-fv="' . esc_attr( wp_json_encode( self::config( $m[2] ) ) ) . '">'
			. '<span class="fv-flag"></span><span class="fv-phone-dial"></span></button>'
			. '<input type="hidden" class="fv-phone-country" name="dfv_phone[' . esc_attr( $m[1] ) . ']" value="' . esc_attr( $country ) . '">';
		wp_enqueue_style( 'dfv-phone', DFV_PLUGIN_URL . 'assets/css/dfv-phone.css', array(), DFV_VERSION );
		wp_enqueue_script( 'dfv-phone', DFV_PLUGIN_URL . 'assets/js/dfv-phone.js', array(), DFV_VERSION, true );
		return preg_replace( '~<p class="~', '$0fv-phone ', str_replace( $m[0], $box . $input, $html ), 1 );
	}

	/**
	 * What the script has to know. It stands in the field itself: a cache plugin can change the order of scripts.
	 *
	 * @param string $id What the Field ID has after fv-phone.
	 * @return array
	 */
	protected static function config( $id ) {
		$list = array();
		foreach ( self::countries() as $code => $c ) {
			$list[] = $code . '|' . $c['name'] . '|' . $c['dial'] . '|' . $c['more'];
		}
		return array(
			'list'   => implode( ';', $list ),
			'first'  => self::first( $id ),
			'code'   => __( 'Country code', 'form-vault' ),
			'search' => __( 'Search for a country', 'form-vault' ),
			'none'   => __( 'No country found', 'form-vault' ),
		);
	}

	/**
	 * All countries.
	 *
	 * @return array[] Code => name, dial, zero (see the list), min, max, more.
	 */
	protected static function countries() {
		static $all = null;
		if ( null === $all ) {
			$all = array();
			foreach ( require __DIR__ . '/phone-countries.php' as $code => $line ) {
				$all[ $code ] = array_combine( array( 'name', 'dial', 'zero', 'min', 'max', 'more' ), array_pad( explode( '|', $line ), 6, '' ) );
			}
		}
		return $all;
	}

	/**
	 * The countries at the top of the list. The first one is chosen when the page opens.
	 *
	 * The Field ID can name them: fv-phone-sg, or more than one, fv-phone-my-sg-id. Otherwise it is the country of the website:
	 * from its time zone, then from its language. English of the USA says nothing, every new WordPress has it.
	 *
	 * @param string $id What the Field ID has after fv-phone.
	 * @return string[] Codes.
	 */
	protected static function first( $id ) {
		$all = self::countries();
		$out = array();
		foreach ( array_slice( explode( '-', strtoupper( $id ) ), 1 ) as $code ) {
			if ( ! isset( $all[ $code ] ) ) {
				break; // The rest is a name, such as fv-phone-sg-office.
			}
			$out[] = $code;
		}
		if ( $out ) {
			return array_values( array_unique( $out ) );
		}
		$place  = wp_timezone()->getLocation(); // False for a time zone such as +08:00.
		$locale = get_locale();
		foreach ( array( $place ? $place['country_code'] : '', 'en_US' === $locale ? '' : substr( $locale, 3, 2 ) ) as $code ) {
			if ( isset( $all[ $code ] ) ) {
				return array( $code );
			}
		}
		return array( self::COUNTRY );
	}

	/**
	 * Read the field of the form that was sent, and give Divi the whole number.
	 *
	 * @param string $name Name of the field in the form.
	 * @return string Code of the chosen country, empty without one.
	 */
	protected static function read( $name ) {
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- Divi checks its own nonce before it uses the field.
		$country = isset( $_POST['dfv_phone'] ) && is_array( $_POST['dfv_phone'] ) && isset( $_POST['dfv_phone'][ $name ] ) && is_string( $_POST['dfv_phone'][ $name ] ) ? sanitize_text_field( wp_unslash( $_POST['dfv_phone'][ $name ] ) ) : '';
		if ( ! isset( self::countries()[ $country ] ) ) {
			return '';
		}
		if ( ! isset( self::$done[ $name ] ) && isset( $_POST[ $name ] ) && is_string( $_POST[ $name ] ) ) {
			self::$done[ $name ] = true;
			$_POST[ $name ]      = wp_slash( self::whole( sanitize_text_field( wp_unslash( $_POST[ $name ] ) ), $country ) );
		}
		// phpcs:enable
		return $country;
	}

	/**
	 * The whole number with its country. Spaces and signs stay as the visitor wrote them.
	 *
	 * @param string $text    What the visitor wrote.
	 * @param string $country Code of the chosen country.
	 * @return string
	 */
	public static function whole( $text, $country ) {
		$all  = self::countries();
		$c    = $all[ $country ];
		$text = trim( strtr( $text, self::WIDE ) );
		if ( '' === $text ) {
			return ''; // Divi asks for it when it must be there.
		}

		// Sent again, and the country is there already.
		if ( preg_match( '~^(.+?)\s*\(([^()]+?)(, \+\d+)?\)$~', $text, $m ) && in_array( $m[2], array_column( $all, 'name' ), true ) ) {
			if ( isset( $m[3] ) || '+' === $text[0] ) {
				return $text;
			}
			$text = $m[2] === $c['name'] ? $m[1] : $text;
		}

		// With a country code: +65..., 0065..., from the USA and Canada 01165... The chosen country does not count then.
		if ( preg_match( '~^[\s(]*(\+|00' . ( '1' === $c['dial'] ? '|011' : '' ) . ')[\s().-]*([1-9].*)$~', $text, $m ) ) {
			$digits = preg_replace( '/\D/', '', $m[2] );
			if ( '00' === $m[1] && '1' === $digits[0] && ! preg_match( '/^1[2-9]\d{9}$/', $digits ) ) {
				return $text; // 001... and 0011... are also how some countries begin a call to another one.
			}
			for ( $n = min( 3, strlen( $digits ) - 1 ); $n > 0; $n-- ) {
				$same = array_keys( array_column( $all, 'dial' ), substr( $digits, 0, $n ), true );
				$rest = self::without( $m[2], $n );
				if ( $same ) {
					$found = array_values( $all )[ $same[0] ]; // Countries with the same code have the same rule for the 0.
					$is    = $c['dial'] === $found['dial'] ? $c : ( 1 === count( $same ) ? $found : null );
					return '+' . $found['dial'] . ' ' . self::no_zero( $rest, $found ) . ( $is ? ' (' . $is['name'] . ')' : '' );
				}
			}
			return $text;
		}

		$digits   = preg_replace( '/\D/', '', $text );
		$count    = strlen( $digits );
		$not_sure = "$text ({$c['name']}, +{$c['dial']})";
		if ( ! preg_match( '~^[\s(]*\d~', $text ) ) {
			return $not_sure; // Words first.
		}
		// The code without a plus, or a number that begins with the same digits? Its length says it, and sometimes nothing does.
		if ( 0 === strpos( $digits, $c['dial'] ) && $count >= $c['min'] + strlen( $c['dial'] ) ) {
			if ( $count <= $c['max'] || $count > $c['max'] + strlen( $c['dial'] . $c['zero'] ) || preg_match( '~[^\d\s().-]~', $text ) ) {
				return $not_sure;
			}
			$text = self::without( $text, strlen( $c['dial'] ) );
		}
		$text  = self::no_zero( $text, $c );
		$count = strlen( preg_replace( '/\D/', '', $text ) );
		return $count < $c['min'] || $count > $c['max'] ? $not_sure : "+{$c['dial']} $text ({$c['name']})"; // Perhaps the number of another country.
	}

	/**
	 * A number without its first digits.
	 *
	 * @param string $text Number.
	 * @param int    $n    How many digits.
	 * @return string
	 */
	protected static function without( $text, $n ) {
		return preg_replace( '~^(?:\D*\d){' . $n . '}[\s).-]*~', '', $text );
	}

	/**
	 * A number without the 0 that is only for calls inside the country.
	 *
	 * @param string $text Number without the country code.
	 * @param array  $c    Country.
	 * @return string
	 */
	protected static function no_zero( $text, array $c ) {
		if ( '' === $c['zero'] || ( '0' !== $c['zero'] && strlen( preg_replace( '/\D/', '', $text ) ) <= $c['max'] ) ) {
			return $text; // In Russia it is an 8, and a number can also begin with 8.
		}
		$rest = preg_replace( array( "~^\({$c['zero']}\)[\s.-]*~", "~^([\s(]*){$c['zero']}[\s.-]*~" ), array( '', '$1' ), $text, 1 );
		return preg_match( '/\d/', $rest ) ? $rest : $text;
	}
}
