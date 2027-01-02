<?php
/**
 * Reads the fields of an enquiry for a person: which one is the name, the email address, the phone number, the message.
 *
 * Every form has names of its own ("your-name", "nama", "姓名"), so this is a guess. It only decides where a text is
 * shown. A text that fits nowhere is shown with the name of its field, nothing is left out.
 *
 * @package FormVault
 */

defined( 'ABSPATH' ) || exit;

/**
 * Class DFV_Fields
 */
class DFV_Fields {

	/**
	 * Names of fields.
	 */
	const KINDS = array(
		'name'    => '/^(your|full|first|last|contact)?[-_ ]?(name|nama)$|姓名|名字/u',
		'email'   => '/e-?mail|emel|邮箱|电邮|郵箱|電郵/u',
		'phone'   => '/phone|mobile|whatsapp|telefon|^(your[-_ ]?)?(tel|hp)([-_ ]?(no|number))?$|contact[-_ ]?(no|number)|电话|手机|電話|手機/u',
		'message' => '/message|enquiry|inquiry|comment|question|remark|mesej|pertanyaan|留言|讯息|信息|咨询/u',
	);

	/**
	 * Sort the texts of an enquiry.
	 *
	 * @param mixed $fields Fields.
	 * @return array name, email, phone, message: text, empty when there is none. rest: the other fields, name => text.
	 *               notes: what Form Vault wrote itself, without the marks of DFV_Marks and DFV_Files.
	 */
	public static function read( $fields ) {
		$out   = array(
			'name'    => '',
			'email'   => '',
			'phone'   => '',
			'message' => '',
			'rest'    => array(),
			'notes'   => array(),
		);
		$texts = array();
		foreach ( (array) $fields as $key => $value ) {
			$key  = (string) $key;
			$text = trim( self::text( $value ) );
			if ( '_' === substr( $key, 0, 1 ) ) {
				if ( DFV_Files::NOTE !== $key && ! in_array( $key, DFV_Marks::NAMES, true ) ) { // The page shows the files itself, see DFV_Files.
					$out['notes'][ $key ] = $text;
				}
			} elseif ( '' !== $text ) {
				$texts[ $key ] = $text;
			}
		}
		$take = array();
		foreach ( $texts as $key => $text ) {
			$key = (string) $key;
			foreach ( self::KINDS as $kind => $names ) {
				if ( ! preg_match( $names, $key ) || ( 'email' === $kind && false === strpos( $text, '@' ) ) || ( 'phone' === $kind && ! preg_match( '/\d/', $text ) ) ) {
					continue;
				}
				if ( ! isset( $take[ $kind ] ) ) {
					$take[ $kind ] = array( $key );
				} elseif ( 'message' === $kind && mb_strlen( $text, 'UTF-8' ) > mb_strlen( $texts[ $take[ $kind ][0] ], 'UTF-8' ) ) {
					$take[ $kind ] = array( $key ); // "Type of enquiry" is not the message.
				} elseif ( 'name' === $kind && 1 === count( $take[ $kind ] ) && preg_match( '/^last/', $key ) && preg_match( '/^first/', $take[ $kind ][0] ) ) {
					$take[ $kind ][] = $key;
				}
				break;
			}
		}
		foreach ( $take as $kind => $keys ) {
			foreach ( $keys as $key ) {
				$out[ $kind ] = trim( $out[ $kind ] . ' ' . $texts[ $key ] );
				unset( $texts[ $key ] );
			}
		}
		$out['rest'] = $texts;
		return $out;
	}

	/**
	 * A value as one text.
	 *
	 * @param mixed $value Text, or a list of texts.
	 * @return string
	 */
	public static function text( $value ) {
		return is_array( $value ) ? implode( ', ', array_filter( array_map( array( __CLASS__, 'text' ), $value ), 'strlen' ) ) : ( is_scalar( $value ) ? (string) $value : '' );
	}

	/**
	 * Name of a field as a person reads it: "your-name" is "Name", "company_name" is "Company name".
	 *
	 * @param string $key Name of the field.
	 * @return string
	 */
	public static function label( $key ) {
		$notes = array(
			'_first_touch' => __( 'First visit', 'form-vault' ),
			'_last_touch'  => __( 'Last visit', 'form-vault' ),
			'_legacy_ref'  => __( 'Number in the old plugin', 'form-vault' ),
		);
		if ( isset( $notes[ $key ] ) ) {
			return $notes[ $key ];
		}
		$key = (string) preg_replace( '/(?<![a-z])e[-_ ]mail/i', 'email', (string) $key );
		$text = trim( str_replace( array( '-', '_' ), ' ', (string) preg_replace( '/^_*(your[-_ ])?/', '', (string) $key ) ) );
		$text = '' === $text ? (string) $key : $text;
		$first = mb_substr( $text, 0, 1, 'UTF-8' );
		return ( function_exists( 'mb_strtoupper' ) ? mb_strtoupper( $first, 'UTF-8' ) : strtoupper( $first ) ) . mb_substr( $text, 1, null, 'UTF-8' ); // A server can be without mbstring.
	}

	/**
	 * Who sent it: the name, or the first thing that is known.
	 *
	 * @param array $read From read().
	 * @return string
	 */
	public static function who( array $read ) {
		foreach ( array_merge( array( $read['name'], $read['email'], $read['phone'] ), array_values( $read['rest'] ), array( $read['message'] ) ) as $text ) {
			if ( '' !== $text ) {
				return self::cut( $text, 60 );
			}
		}
		return __( 'No name', 'form-vault' );
	}

	/**
	 * What it is about, in one line: the message, or the other fields.
	 *
	 * @param array $read From read().
	 * @return string
	 */
	public static function about( array $read ) {
		$who  = self::who( $read );
		$text = $read['message'];
		foreach ( array_merge( array_values( $read['rest'] ), array( $read['email'], $read['phone'] ) ) as $other ) {
			$text = '' === $text && self::cut( $other, 60 ) !== $who ? $other : $text;
		}
		return self::cut( self::cut( $text, 60 ) === $who ? '' : $text, 160 );
	}

	/**
	 * Cut a long text.
	 *
	 * @param string $text Text.
	 * @param int    $max  Letters.
	 * @return string
	 */
	public static function cut( $text, $max ) {
		$text = trim( (string) preg_replace( '/\s+/u', ' ', $text ) );
		return mb_strlen( $text, 'UTF-8' ) > $max ? mb_substr( $text, 0, $max - 3, 'UTF-8' ) . '...' : $text;
	}
}
