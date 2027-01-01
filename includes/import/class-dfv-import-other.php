<?php
/**
 * Reads the enquiries of a plugin that nobody knows yet: what looks like a form, a page or a date goes into its column, and
 * everything else stays visible as a field, so nothing is lost.
 *
 * @package FormVault
 */

defined( 'ABSPATH' ) || exit;

/**
 * Class DFV_Import_Other
 */
class DFV_Import_Other {

	/**
	 * Read legacy CPT rows into the neutral legacy shape - the ADAPTIVE
	 * generic mapper (unknown variants).
	 *
	 * Strategy: harvest everything without knowing the exact schema.
	 *   - fields: decoded post_content blob (if any) + every meaningful
	 *     post-meta entry; serialised/JSON meta arrays are expanded, and
	 *     field_id => { label, value } wrappers (the shape Divi's own hook
	 *     produces, which DB plugins commonly store verbatim) are unwrapped
	 *     by decode_blob with label-aware keys.
	 *   - form / page / date: sniffed from meta-name patterns, with post
	 *     fields as fallbacks. Unmatched meta is never dropped - it simply
	 *     stays visible as a field, so no lead data is lost.
	 *
	 * @param string $cpt   Post type.
	 * @param int    $after Last post ID that was looked at.
	 * @return array[]
	 */
	public static function posts( $cpt, $after ) {
		$posts = DFV_Import::posts( $cpt, $after );

		$rows = array();
		foreach ( $posts as $post ) {
			$fields   = self::decode_blob( $post->post_content );
			$form_id  = '';
			$page_id  = 0;
			$page_url = '';
			$date     = '';

			$meta = get_post_meta( $post->ID );
			foreach ( (array) $meta as $key => $values ) {
				$raw = (string) reset( $values );
				if ( '' === $raw ) {
					continue;
				}
				$name = strtolower( ltrim( (string) $key, '_' ) );

				// Structural sniffing: form / page / date land in their own
				// columns instead of the fields map.
				if ( '' === $form_id && false !== strpos( $name, 'form' ) && ( false !== strpos( $name, 'id' ) || false !== strpos( $name, 'unique' ) ) ) {
					$form_id = $raw;
					continue;
				}
				if ( ! $page_id && ( false !== strpos( $name, 'page_id' ) || false !== strpos( $name, 'post_id' ) ) && is_numeric( $raw ) ) {
					$page_id = absint( $raw );
					continue;
				}
				if ( '' === $page_url && false !== strpos( $name, 'url' ) && 0 === strpos( $raw, 'http' ) ) {
					$page_url = $raw;
					continue;
				}
				if ( '' === $date && ( false !== strpos( $name, 'date' ) || false !== strpos( $name, 'submitted' ) ) && preg_match( '/^\d{4}-\d{2}-\d{2}/', $raw ) ) {
					$date = get_gmt_from_date( $raw ); // Plugin dates are site-local.
					continue;
				}

				// WP-internal noise that carries no lead value.
				if ( in_array( $name, array( 'edit_lock', 'edit_last', 'wp_old_slug', 'wp_old_date' ), true ) ) {
					continue;
				}

				// A serialised / JSON array meta = likely the fields payload.
				$decoded = self::decode_blob( $raw );
				if ( ! empty( $decoded ) ) {
					$fields = array_merge( $fields, $decoded );
					continue;
				}

				// Plain scalar meta becomes a field, keyed by the meta name.
				$fields[ sanitize_key( $name ) ] = $raw;
			}

			// Lossless fallback: some plugins store the submission as rendered
			// HTML/text in post_content (or excerpt) with no structured meta.
			// Never lose that - keep it whole as one readable field.
			if ( empty( $fields ) ) {
				$text = trim( wp_strip_all_tags( (string) $post->post_content ) );
				if ( '' === $text ) {
					$text = trim( wp_strip_all_tags( (string) $post->post_excerpt ) );
				}
				if ( '' !== $text ) {
					$fields['submission'] = $text;
				}
			}

			if ( '' === $date ) {
				$date = DFV_Import::post_time( $post );
			}
			if ( ! $page_id && $post->post_parent ) {
				$page_id = (int) $post->post_parent;
			}
			if ( '' === $page_url && $page_id ) {
				$page_url = (string) get_permalink( $page_id );
			}

			$rows[] = array(
				'id'           => $post->ID,
				'fields'       => $fields,
				'form_id'      => $form_id,
				'form_name'    => $post->post_title ? (string) $post->post_title : '',
				'page_id'      => $page_id,
				'page_url'     => $page_url,
				'submitted_at' => $date,
			);
		}
		return $rows;
	}

	/**
	 * Read legacy custom-table rows into the neutral legacy shape.
	 *
	 * Guessed from the columns: id from the primary/auto column; date from
	 * the first datetime-ish column; fields from a serialised/JSON blob column,
	 * else from all remaining scalar columns; form/page from name-alike columns.
	 *
	 * @param string $table Table name (from SHOW TABLES).
	 * @param int    $after Rows that were looked at.
	 * @return array[]
	 */
	public static function table( $table, $after ) {
		global $wpdb;

		$table   = preg_replace( '/[^A-Za-z0-9_]/', '', (string) $table );
		$columns = $wpdb->get_results( "DESCRIBE `{$table}`", ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
		if ( ! $columns ) {
			return array();
		}

		$id_col   = '';
		$date_col = '';
		$form_col = '';
		$page_col = '';
		foreach ( $columns as $col ) {
			$name = strtolower( $col['Field'] );
			$type = strtolower( (string) $col['Type'] );
			if ( '' === $id_col && ( 'auto_increment' === strtolower( (string) $col['Extra'] ) || 'pri' === strtolower( (string) $col['Key'] ) ) ) {
				$id_col = $col['Field'];
			}
			if ( '' === $date_col && ( false !== strpos( $type, 'datetime' ) || false !== strpos( $type, 'timestamp' ) || in_array( $name, array( 'date', 'created', 'created_at', 'submitted', 'submitted_at', 'date_added', 'time' ), true ) ) ) {
				$date_col = $col['Field'];
			}
			if ( '' === $form_col && in_array( $name, array( 'form_id', 'form', 'form_name', 'form_title' ), true ) ) {
				$form_col = $col['Field'];
			}
			if ( '' === $page_col && in_array( $name, array( 'post_id', 'page_id', 'page', 'post' ), true ) ) {
				$page_col = $col['Field'];
			}
		}

		if ( '' === $id_col ) {
			return array(); // No stable per-row ref => no idempotency => refuse.
		}

		$raw = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM `{$table}` ORDER BY `{$id_col}` ASC LIMIT %d OFFSET %d", DFV_Import::PIECE, $after ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
		DFV_Import::check_read();

		$rows = array();
		foreach ( (array) $raw as $r ) {
			$fields = array();

			// Prefer a serialised / JSON blob column.
			foreach ( $r as $col => $value ) {
				if ( ! is_string( $value ) || '' === $value ) {
					continue;
				}
				$decoded = self::decode_blob( $value );
				if ( ! empty( $decoded ) ) {
					$fields = $decoded;
					break;
				}
			}

			// Else: every scalar column that is not structural becomes a field.
			if ( empty( $fields ) ) {
				$structural = array( $id_col, $date_col, $form_col, $page_col );
				foreach ( $r as $col => $value ) {
					if ( in_array( $col, $structural, true ) || ! is_scalar( $value ) || '' === (string) $value ) {
						continue;
					}
					$fields[ sanitize_key( $col ) ] = (string) $value;
				}
			}

			$rows[] = array(
				'id'           => $r[ $id_col ],
				'fields'       => $fields,
				'form_id'      => $form_col && isset( $r[ $form_col ] ) ? (string) $r[ $form_col ] : '',
				'page_id'      => $page_col && isset( $r[ $page_col ] ) ? absint( $r[ $page_col ] ) : 0,
				'page_url'     => $page_col && ! empty( $r[ $page_col ] ) ? (string) get_permalink( absint( $r[ $page_col ] ) ) : '',
				'submitted_at' => $date_col && ! empty( $r[ $date_col ] ) ? (string) $r[ $date_col ] : '',
			);
		}
		return $rows;
	}

	/**
	 * Decode a serialised-PHP or JSON blob into a flat fields map, or array().
	 *
	 * @param string $blob Raw column / post_content value.
	 * @return array
	 */
	protected static function decode_blob( $blob ) {
		$blob = is_string( $blob ) ? trim( $blob ) : '';
		$data = '' !== $blob && ( is_serialized( $blob ) || '{' === $blob[0] || '[' === $blob[0] ) ? DFV_Import::to_array( $blob ) : array();

		$fields = array();
		foreach ( $data as $key => $value ) {
			$key = sanitize_key( (string) $key );
			if ( '' === $key ) {
				continue;
			}
			if ( is_array( $value ) ) {
				// One nesting level: the { label, value } wrapper Divi's hook
				// produces. Prefer the human label as the key (same as the
				// live adapter), fall back to the raw field id.
				if ( ! empty( $value['label'] ) && is_scalar( $value['label'] ) ) {
					$label_key = sanitize_title( (string) $value['label'] );
					if ( '' !== $label_key && ! isset( $fields[ $label_key ] ) ) {
						$key = $label_key;
					}
				}
				$value = isset( $value['value'] ) ? $value['value'] : wp_json_encode( $value );
			}
			if ( is_scalar( $value ) ) {
				$fields[ $key ] = (string) $value;
			}
		}
		return $fields;
	}

	/**
	 * What does an unmappable legacy post actually contain? Shown in the
	 * Legacy import section so the schema stops being a black box.
	 *
	 * @param int $post_id Legacy post id.
	 * @return array { id, status, title, meta_keys, content_len, content_head }
	 */
	public static function describe( $post_id ) {
		$post = get_post( $post_id );
		$meta = get_post_meta( $post_id );
		$head = $post ? wp_strip_all_tags( (string) $post->post_content ) : '';
		return array(
			'id'           => $post_id,
			'status'       => $post ? (string) $post->post_status : '(gone)',
			'title'        => $post ? (string) $post->post_title : '',
			'meta_keys'    => array_keys( (array) $meta ),
			'content_len'  => $post ? strlen( (string) $post->post_content ) : 0,
			'content_head' => substr( trim( preg_replace( '/\s+/', ' ', $head ) ), 0, 160 ),
		);
	}
}
