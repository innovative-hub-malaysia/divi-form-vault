<?php
/**
 * The file for Excel: one line for each enquiry, one column for each field of the forms.
 *
 * @package FormVault
 */

defined( 'ABSPATH' ) || exit;

/**
 * Class DFV_CSV
 */
class DFV_CSV {

	/**
	 * Columns for the other fields of the forms at most. A bot can invent the names of fields. What has no column is in
	 * the last one.
	 */
	const MAX_FIELDS = 60;

	/**
	 * The whole file. It starts with the mark for UTF-8, without it Excel shows Chinese names as nonsense.
	 *
	 * @param resource $out  Output.
	 * @param array[]  $rows Submissions.
	 */
	public static function write( $out, array $rows ) {
		$more = array();
		foreach ( $rows as $row ) {
			foreach ( DFV_Fields::read( $row['fields'] )['rest'] as $key => $text ) {
				$label = DFV_Fields::label( $key );
				if ( count( $more ) < self::MAX_FIELDS ) {
					$more[ $label ] = true;
				}
			}
		}
		$more = array_map( 'strval', array_keys( $more ) );

		fwrite( $out, "\xEF\xBB\xBF" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- streaming CSV.
		self::line(
			$out,
			array_merge(
				array( __( 'Date', 'form-vault' ), __( 'Email sent?', 'form-vault' ), __( 'Name', 'form-vault' ), __( 'Email', 'form-vault' ), __( 'Phone', 'form-vault' ), __( 'Message', 'form-vault' ) ),
				$more,
				array( __( 'Form', 'form-vault' ), __( 'Page', 'form-vault' ), __( 'Number', 'form-vault' ), __( 'Spam or test?', 'form-vault' ), __( 'Opened?', 'form-vault' ) ),
				array( __( 'Address of the page', 'form-vault' ), __( 'Came from', 'form-vault' ), __( 'Kind of link', 'form-vault' ), __( 'Campaign', 'form-vault' ), __( 'Search word', 'form-vault' ), __( 'Advert', 'form-vault' ) ),
				array( __( 'First page', 'form-vault' ), __( 'Website before', 'form-vault' ), __( 'Device', 'form-vault' ), __( 'IP address', 'form-vault' ), __( 'Saved by', 'form-vault' ), __( 'ID of the form', 'form-vault' ), __( 'ID of the page', 'form-vault' ), __( 'Other data', 'form-vault' ) )
			)
		);

		$names = DFV_Store::form_names();
		$kinds = array(
			DFV_Store::LEAD => '',
			DFV_Store::SPAM => __( 'Spam', 'form-vault' ),
			DFV_Store::TEST => __( 'Test', 'form-vault' ),
		);
		foreach ( $rows as $row ) {
			$read  = DFV_Fields::read( $row['fields'] );
			$cells = array_fill_keys( $more, '' );
			$other = $read['notes'];
			foreach ( $read['rest'] as $key => $text ) {
				$label = DFV_Fields::label( $key );
				if ( isset( $cells[ $label ] ) && '' === $cells[ $label ] ) {
					$cells[ $label ] = $text;
				} else {
					$other[ $key ] = $text; // No column, or two fields with the same label.
				}
			}
			self::line(
				$out,
				array_merge(
					array( DFV_Store::local_time( $row['submitted_at'], 'Y-m-d H:i:s' ), (int) $row['is_spam'] ? '' : DFV_UI::word( DFV_Marks::state( $row ) ), $read['name'], $read['email'], $read['phone'], $read['message'] ),
					array_values( $cells ),
					array( DFV_Store::form_label( $row, $names ), $row['page_title'], $row['id'], isset( $kinds[ (int) $row['is_spam'] ] ) ? $kinds[ (int) $row['is_spam'] ] : '', 'new' === $row['status'] ? __( 'No', 'form-vault' ) : __( 'Yes', 'form-vault' ) ),
					array( $row['page_url'], $row['utm_source'], $row['utm_medium'], $row['utm_campaign'], $row['utm_term'], $row['utm_content'] ),
					array( $row['landing_page'], $row['referrer'], $row['device'], $row['ip'], $row['source'], $row['form_id'], $row['page_id'], $other ? (string) wp_json_encode( $other, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ) : '' )
				)
			);
		}
	}

	/**
	 * One line. Without an escape character: with the usual one (a backslash) PHP leaves a quote after a backslash as it
	 * is. A visitor could end the cell with it and start a new one with a formula.
	 *
	 * @param resource $out  Output.
	 * @param array    $line Cells.
	 */
	public static function line( $out, array $line ) {
		fputcsv( $out, array_map( array( __CLASS__, 'safe' ), $line ), ',', '"', '' );
	}

	/**
	 * No formula: a text of a visitor that starts with = + - @ (or tab, or a new line) would run in Excel and Google
	 * Sheets. With a single quote before it, it stays a text.
	 *
	 * @param mixed $value Cell value.
	 * @return mixed
	 */
	public static function safe( $value ) {
		return is_string( $value ) && '' !== $value && in_array( $value[0], array( '=', '+', '-', '@', "\t", "\r", "\n" ), true ) ? "'" . $value : $value;
	}
}
