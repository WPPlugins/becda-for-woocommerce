<?php
/**
 * Builds what is sent to Becda from a product, and maps categories to Becda codes.
 *
 * Only product catalog data is read here. Orders, customers and users are never touched.
 *
 * @package BecdaForWooCommerce
 */

defined( 'ABSPATH' ) || exit;

/**
 * Product to Becda record.
 */
class Becda_WC_Fields {

	/**
	 * Normalize one value so the same thing always looks the same to Becda.
	 *
	 * @param mixed $v Value.
	 * @return string
	 */
	private static function norm( $v ) {
		if ( is_array( $v ) ) {
			$v = implode( ',', array_map( array( __CLASS__, 'norm' ), $v ) );
		}
		$v = wp_strip_all_tags( (string) $v );
		$v = preg_replace( '/\s+/u', ' ', trim( $v ) );
		$v = function_exists( 'mb_strtolower' ) ? mb_strtolower( $v, 'UTF-8' ) : strtolower( $v );
		return function_exists( 'mb_substr' ) ? mb_substr( $v, 0, 200, 'UTF-8' ) : substr( $v, 0, 200 );
	}

	/**
	 * Term names of a taxonomy for a product, sorted, comma joined.
	 *
	 * @param int    $id  Product ID.
	 * @param string $tax Taxonomy.
	 * @return string
	 */
	private static function term_names( $id, $tax ) {
		if ( ! taxonomy_exists( $tax ) ) {
			return '';
		}
		$names = wp_get_post_terms( $id, $tax, array( 'fields' => 'names' ) );
		if ( is_wp_error( $names ) || ! $names ) {
			return '';
		}
		$names = array_map( array( __CLASS__, 'norm' ), $names );
		sort( $names );
		return implode( ',', $names );
	}

	/**
	 * The record sent to /predict and /learn for this product.
	 *
	 * @param WC_Product  $product        Product (not a variation).
	 * @param array       $s              Settings.
	 * @param string|null $name_override  Unsaved title from the edit screen.
	 * @return array{fields: array<string,string>, text?: string, item_id: string}
	 */
	public static function payload( $product, $s, $name_override = null ) {
		$id     = $product->get_id();
		$wanted = (array) $s['product_fields'];
		$f      = array();

		if ( in_array( 'sku', $wanted, true ) && $product->get_sku() ) {
			$f['sku'] = self::norm( $product->get_sku() );
		}
		if ( in_array( 'brand', $wanted, true ) ) {
			$f['brand'] = self::term_names( $id, 'product_brand' );
		}
		if ( in_array( 'tags', $wanted, true ) ) {
			$f['tags'] = self::term_names( $id, 'product_tag' );
		}
		if ( in_array( 'shipping_class', $wanted, true ) && $product->get_shipping_class() ) {
			$f['shipping_class'] = self::norm( $product->get_shipping_class() );
		}
		if ( in_array( 'type', $wanted, true ) ) {
			$f['type'] = self::norm( $product->get_type() );
		}

		$global = (array) $s['attributes'];
		$local  = array_map( 'sanitize_title', (array) $s['custom_attributes'] );
		foreach ( $product->get_attributes() as $attr ) {
			if ( ! $attr instanceof WC_Product_Attribute ) {
				continue;
			}
			if ( $attr->is_taxonomy() ) {
				if ( ! in_array( $attr->get_name(), $global, true ) ) {
					continue;
				}
				$key    = 'attr_' . preg_replace( '/^pa_/', '', $attr->get_name() );
				$values = array();
				foreach ( $attr->get_terms() ? $attr->get_terms() : array() as $term ) {
					$values[] = self::norm( $term->name );
				}
			} else {
				$slug = sanitize_title( $attr->get_name() );
				if ( ! in_array( $slug, $local, true ) ) {
					continue;
				}
				$key    = 'attr_' . $slug;
				$values = array_map( array( __CLASS__, 'norm' ), $attr->get_options() );
			}
			sort( $values );
			$f[ $key ] = implode( ',', $values );
		}

		foreach ( (array) $s['meta_keys'] as $mk ) {
			$v = $product->get_meta( $mk, true );
			if ( is_scalar( $v ) && '' !== (string) $v ) {
				$f[ 'meta_' . sanitize_key( $mk ) ] = self::norm( $v );
			}
		}

		// Keep field names stable but drop empty values (Becda treats a missing field as unknown).
		$f = array_filter(
			$f,
			static function ( $v ) {
				return '' !== $v;
			}
		);
		ksort( $f );

		$out = array(
			'fields'  => $f,
			'item_id' => 'wc-product-' . $id,
		);
		if ( in_array( 'name', $wanted, true ) ) {
			$name = null !== $name_override ? $name_override : $product->get_name();
			$name = self::norm( $name );
			if ( '' !== $name ) {
				$out['text'] = $name;
			}
		}
		return $out;
	}

	/**
	 * Whether a payload has anything to learn from.
	 *
	 * @param array $p Payload.
	 * @return bool
	 */
	public static function has_signal( $p ) {
		return ! empty( $p['fields'] ) || ! empty( $p['text'] );
	}

	/**
	 * The product's category that Becda learns: the deepest chosen category (ties: lowest ID).
	 * The default "Uncategorized" category does not count.
	 *
	 * @param int $id Product ID.
	 * @return WP_Term|null
	 */
	public static function primary_category( $id ) {
		$terms = wp_get_post_terms( $id, 'product_cat' );
		if ( is_wp_error( $terms ) || ! $terms ) {
			return null;
		}
		$default = (int) get_option( 'default_product_cat', 0 );
		$best    = null;
		$depth   = -1;
		foreach ( $terms as $t ) {
			if ( (int) $t->term_id === $default ) {
				continue;
			}
			$d = count( get_ancestors( $t->term_id, 'product_cat', 'taxonomy' ) );
			if ( $d > $depth || ( $d === $depth && $t->term_id < $best->term_id ) ) {
				$best  = $t;
				$depth = $d;
			}
		}
		return $best;
	}

	/**
	 * Becda code of a category: its slug (readable in the Becda portal).
	 *
	 * @param WP_Term $term Term.
	 * @return string
	 */
	public static function code( $term ) {
		return $term->slug;
	}

	/**
	 * Category for a Becda code, or null when the code is not a category of this store.
	 *
	 * @param string|null $code Code.
	 * @return WP_Term|null
	 */
	public static function term_for_code( $code ) {
		if ( ! is_string( $code ) || '' === $code ) {
			return null;
		}
		$t = get_term_by( 'slug', $code, 'product_cat' );
		return $t instanceof WP_Term ? $t : null;
	}

	/**
	 * Full category path for display, e.g. "Brakes > Brake pads".
	 *
	 * @param WP_Term $term Term.
	 * @return string
	 */
	public static function label( $term ) {
		$parts = array();
		foreach ( array_reverse( get_ancestors( $term->term_id, 'product_cat', 'taxonomy' ) ) as $aid ) {
			$a = get_term( $aid, 'product_cat' );
			if ( $a instanceof WP_Term ) {
				$parts[] = $a->name;
			}
		}
		$parts[] = $term->name;
		return implode( ' › ', $parts );
	}
}
