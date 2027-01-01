<?php
/**
 * WordPress' own tools for personal data: Tools > Export Personal Data and Tools > Erase Personal Data.
 *
 * Both look for submissions in which one field is exactly the email address. An address in the middle of a message does
 * not count: that message is of another person.
 *
 * Submissions that the user with this address sent while logged in, without that address in a field, may be of other
 * people. They are never erased here, the message lists them. They are exported when no email address is in them.
 *
 * @package FormVault
 */

defined( 'ABSPATH' ) || exit;

/**
 * Class DFV_Privacy
 */
class DFV_Privacy {

	/**
	 * Hooks.
	 */
	public static function init() {
		add_filter( 'wp_privacy_personal_data_exporters', array( __CLASS__, 'add_exporter' ) );
		add_filter( 'wp_privacy_personal_data_erasers', array( __CLASS__, 'add_eraser' ) );
	}

	/**
	 * Register the export.
	 *
	 * @param array $list Exporters.
	 * @return array
	 */
	public static function add_exporter( $list ) {
		$list['form-vault'] = array(
			'exporter_friendly_name' => __( 'Form Vault', 'form-vault' ),
			'callback'               => array( __CLASS__, 'export' ),
		);
		return $list;
	}

	/**
	 * Register the erasure.
	 *
	 * @param array $list Erasers.
	 * @return array
	 */
	public static function add_eraser( $list ) {
		$list['form-vault'] = array(
			'eraser_friendly_name' => __( 'Form Vault', 'form-vault' ),
			'callback'             => array( __CLASS__, 'erase' ),
		);
		return $list;
	}

	/**
	 * Everything that is saved about a person. One person has few submissions, so all of them come at once.
	 *
	 * @param string $email Email address.
	 * @return array
	 */
	public static function export( $email ) {
		$items = array();
		$found = DFV_Store::of_person( $email );
		foreach ( $found['user'] as $row ) {
			if ( ! preg_match( '/[^\s@]@[^\s@]/', (string) wp_json_encode( $row['fields'], JSON_UNESCAPED_UNICODE ) ) ) {
				$found['own'][] = $row;
			}
		}
		foreach ( $found['own'] as $row ) {
			$data = array();
			foreach ( $row['fields'] as $name => $value ) {
				if ( DFV_Files::NOTE !== $name && ! in_array( $name, DFV_Marks::NAMES, true ) ) {
					$data[] = array(
						'name'  => ltrim( (string) $name, '_' ),
						'value' => is_array( $value ) ? implode( ', ', array_map( 'strval', $value ) ) : (string) $value,
					);
				}
			}
			foreach ( array(
				'submitted_at' => __( 'Submitted (GMT)', 'form-vault' ),
				'page_url'     => __( 'Page', 'form-vault' ),
				'landing_page' => __( 'Landing page', 'form-vault' ),
				'referrer'     => __( 'Referrer', 'form-vault' ),
				'utm_source'   => __( 'Campaign source', 'form-vault' ),
				'utm_medium'   => __( 'Campaign medium', 'form-vault' ),
				'utm_campaign' => __( 'Campaign', 'form-vault' ),
				'utm_term'     => __( 'Campaign term', 'form-vault' ),
				'utm_content'  => __( 'Campaign content', 'form-vault' ),
				'device'       => __( 'Device', 'form-vault' ),
				'user_agent'   => __( 'Browser', 'form-vault' ),
				'ip'           => __( 'IP address', 'form-vault' ),
			) as $column => $label ) {
				if ( ! empty( $row[ $column ] ) ) {
					$data[] = array(
						'name'  => $label,
						'value' => (string) $row[ $column ],
					);
				}
			}
			$items[] = array(
				'group_id'    => 'form-vault',
				'group_label' => __( 'Enquiries sent through a form', 'form-vault' ),
				'item_id'     => 'form-vault-' . (int) $row['id'],
				'data'        => $data,
			);
		}
		return array(
			'data' => $items,
			'done' => true,
		);
	}

	/**
	 * Delete the submissions with this address in a field, and the files of those from the old plugin, see DFV_Files.
	 *
	 * @param string $email Email address.
	 * @return array
	 */
	public static function erase( $email ) {
		$gone  = 0;
		$left  = 0;
		$text  = array();
		$found = DFV_Store::of_person( $email );
		$files = array();
		foreach ( $found['own'] as $row ) {
			$files = array_merge( $files, DFV_Files::of( $row ) );
			if ( DFV_Store::delete( $row['id'] ) ) {
				++$gone;
			} else {
				++$left;
			}
		}
		if ( $left ) {
			$text[] = __( 'Form Vault could not delete some enquiries. Please delete them by hand in the list of enquiries.', 'form-vault' );
		}
		$stuck = DFV_Files::warning( $files );
		if ( '' !== $stuck ) {
			$text[] = $stuck;
		}
		if ( $found['user'] ) {
			$list = array();
			foreach ( $found['user'] as $row ) {
				$list[] = '#' . (int) $row['id'] . ' (' . DFV_Store::local_time( $row['submitted_at'], 'Y-m-d' ) . ')';
			}
			$text[] = sprintf(
				/* translators: %s: list of submissions with number and date. */
				__( 'Form Vault did not delete these enquiries: %s. This user sent them while logged in, but the email address is in none of their fields, so they may be of other people. Please look at them in the list of enquiries and delete them by hand if they are of this person.', 'form-vault' ),
				implode( ', ', $list )
			);
		}
		return array(
			'items_removed'  => $gone > 0,
			'items_retained' => (bool) $text,
			'messages'       => $text,
			'done'           => true,
		);
	}
}
