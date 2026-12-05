<?php
/**
 * Credit types (e.g. "Group class", "Private lesson").
 *
 * @package Tikreda
 */

defined( 'ABSPATH' ) || exit;

/**
 * Stores credit types in an option. A credit type can be spent on any number of products,
 * which is what lets one class pack cover every class on the timetable.
 */
class FLXC_Credit_Types {

	const OPTION = 'flxc_credit_types';

	/**
	 * All credit types.
	 *
	 * @return array<int,array{slug:string,label:string}>
	 */
	public static function all() {
		$types = get_option( self::OPTION, array() );
		return is_array( $types ) ? array_values( $types ) : array();
	}

	/**
	 * Whether a slug exists.
	 *
	 * @param string $slug Slug.
	 * @return bool
	 */
	public static function exists( $slug ) {
		return null !== self::get( $slug );
	}

	/**
	 * One credit type by slug.
	 *
	 * @param string $slug Slug.
	 * @return array|null
	 */
	public static function get( $slug ) {
		foreach ( self::all() as $type ) {
			if ( $type['slug'] === $slug ) {
				return $type;
			}
		}
		return null;
	}

	/**
	 * Display label, falls back to the slug for deleted types so history stays readable.
	 *
	 * @param string $slug Slug.
	 * @return string
	 */
	public static function label( $slug ) {
		$type = self::get( $slug );
		return $type ? $type['label'] : $slug;
	}

	/**
	 * Saves the full list of types after sanitising it.
	 *
	 * @param array $types Raw list of {slug,label}.
	 * @return array|WP_Error Saved list.
	 */
	public static function save( array $types ) {
		$clean = array();
		$seen  = array();
		foreach ( $types as $type ) {
			$label = isset( $type['label'] ) ? sanitize_text_field( $type['label'] ) : '';
			$slug  = isset( $type['slug'] ) && '' !== $type['slug'] ? sanitize_key( $type['slug'] ) : sanitize_key( sanitize_title( $label ) );
			if ( '' === $label || '' === $slug ) {
				continue;
			}
			if ( isset( $seen[ $slug ] ) ) {
				return new WP_Error( 'flxc_duplicate_type', __( 'Two credit types cannot share the same key.', 'tikreda' ) );
			}
			$seen[ $slug ] = true;
			$clean[]       = array(
				'slug'  => substr( $slug, 0, 64 ),
				'label' => $label,
			);
		}
		if ( empty( $clean ) ) {
			return new WP_Error( 'flxc_no_types', __( 'Keep at least one credit type.', 'tikreda' ) );
		}
		update_option( self::OPTION, $clean );
		return $clean;
	}

	/**
	 * Creates the default type on first install.
	 */
	public static function ensure_default() {
		if ( empty( self::all() ) ) {
			update_option(
				self::OPTION,
				array(
					array(
						'slug'  => 'credits',
						'label' => __( 'Credits', 'tikreda' ),
					),
				)
			);
		}
	}

	/**
	 * Options array for select fields.
	 *
	 * @param bool $with_empty Include a "none" option.
	 * @return array<string,string>
	 */
	public static function options( $with_empty = true ) {
		$options = $with_empty ? array( '' => __( '— None —', 'tikreda' ) ) : array();
		foreach ( self::all() as $type ) {
			$options[ $type['slug'] ] = $type['label'];
		}
		return $options;
	}
}
