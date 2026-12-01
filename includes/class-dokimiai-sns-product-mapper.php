<?php
/**
 * Turns WooCommerce products into feed items (body version 1).
 *
 * Only these fields leave the store: product name, category name, price,
 * product page URL, image URLs, stock status, SKU (or "woo-<id>"), product ID
 * and modified time. One item is sent per product; for a variable product the
 * lowest variation price is sent with price_is_from = true, the same shape the
 * service builds when it reads the public Store API.
 *
 * @package DokimiAI_SNS
 */

defined( 'ABSPATH' ) || exit;

/**
 * Maps products to feed items.
 */
class DokimiAI_SNS_Product_Mapper {

	/** Allowed SKU characters (the service's rule). */
	const SKU_PATTERN = '/^[A-Za-z0-9._\-]{1,64}$/';

	/** Maximum images per item. */
	const MAX_IMAGES = 20;

	/**
	 * The SKU used for a product: its own SKU if valid, otherwise "woo-<id>".
	 *
	 * @param WC_Product $product Product.
	 * @return string
	 */
	public static function sku( $product ) {
		$sku = (string) $product->get_sku( 'edit' );
		return preg_match( self::SKU_PATTERN, $sku ) ? $sku : 'woo-' . $product->get_id();
	}

	/**
	 * Whether a product should appear on the service: published, visible in
	 * the catalog and not password protected (what the Store API lists).
	 *
	 * @param WC_Product $product Product.
	 * @return bool
	 */
	public static function is_listed( $product ) {
		if ( ! $product || $product->is_type( 'variation' ) ) {
			return false;
		}
		if ( 'publish' !== $product->get_status() || '' !== (string) $product->get_post_password() ) {
			return false;
		}
		return 'hidden' !== $product->get_catalog_visibility();
	}

	/**
	 * Build a feed item, or null if the product cannot be represented.
	 *
	 * @param WC_Product $product Product.
	 * @return array|null
	 */
	public static function map( $product ) {
		if ( ! self::is_listed( $product ) ) {
			return null;
		}

		$price = self::price( $product );
		if ( null === $price ) {
			return null;
		}

		$url = get_permalink( $product->get_id() );
		if ( ! is_string( $url ) || 0 !== strpos( $url, 'https://' ) || strlen( $url ) > 2048 ) {
			return null;
		}

		$title = self::clean_text( $product->get_name(), 300 );
		if ( '' === $title ) {
			return null;
		}

		$modified = $product->get_date_modified();
		if ( ! $modified ) {
			$modified = $product->get_date_created();
		}

		$item = array(
			'sku'           => self::sku( $product ),
			'external_id'   => (string) $product->get_id(),
			'title'         => $title,
			'category'      => self::category( $product ),
			'price'         => $price['price'],
			'price_is_from' => $price['from'],
			'url'           => $url,
			'in_stock'      => (bool) $product->is_in_stock(),
			'tryon_capable' => false,
			'images'        => self::images( $product ),
			'updated_at'    => $modified ? $modified->date( DATE_ATOM ) : gmdate( DATE_ATOM ),
		);
		if ( '' === $item['category'] ) {
			unset( $item['category'] );
		}
		return $item;
	}

	/**
	 * Every SKU a product may have been sent under, for the "deleted" list.
	 *
	 * @param WC_Product $product Product.
	 * @return string[]
	 */
	public static function all_skus( $product ) {
		$skus = array( self::sku( $product ), 'woo-' . $product->get_id() );
		return array_values( array_unique( $skus ) );
	}

	/**
	 * Tax-inclusive price as an integer, and whether it is a "from" price.
	 *
	 * @param WC_Product $product Product.
	 * @return array|null { price: int, from: bool }
	 */
	private static function price( $product ) {
		if ( $product->is_type( 'variable' ) ) {
			$prices = array();
			foreach ( $product->get_visible_children() as $child_id ) {
				$child = wc_get_product( $child_id );
				if ( ! $child || '' === (string) $child->get_price() ) {
					continue;
				}
				$prices[] = (int) round( (float) wc_get_price_including_tax( $child ) );
			}
			if ( ! $prices ) {
				return null;
			}
			return array(
				'price' => max( 0, min( $prices ) ),
				'from'  => count( array_unique( $prices ) ) > 1,
			);
		}
		if ( $product->is_type( 'grouped' ) ) {
			$prices = array();
			foreach ( $product->get_children() as $child_id ) {
				$child = wc_get_product( $child_id );
				if ( ! $child || '' === (string) $child->get_price() ) {
					continue;
				}
				$prices[] = (int) round( (float) wc_get_price_including_tax( $child ) );
			}
			if ( ! $prices ) {
				return null;
			}
			return array(
				'price' => max( 0, min( $prices ) ),
				'from'  => count( array_unique( $prices ) ) > 1,
			);
		}
		if ( '' === (string) $product->get_price() ) {
			return null;
		}
		return array(
			'price' => max( 0, (int) round( (float) wc_get_price_including_tax( $product ) ) ),
			'from'  => false,
		);
	}

	/**
	 * Name of the product's first category.
	 *
	 * @param WC_Product $product Product.
	 * @return string
	 */
	private static function category( $product ) {
		$ids = $product->get_category_ids();
		if ( ! $ids ) {
			return '';
		}
		$term = get_term( (int) reset( $ids ), 'product_cat' );
		if ( ! $term || is_wp_error( $term ) ) {
			return '';
		}
		return self::clean_text( $term->name, 100 );
	}

	/**
	 * Main and gallery image URLs on the store's own host, https only.
	 *
	 * @param WC_Product $product Product.
	 * @return string[]
	 */
	private static function images( $product ) {
		$host = wp_parse_url( home_url(), PHP_URL_HOST );
		$ids  = array_merge( array( (int) $product->get_image_id() ), array_map( 'intval', $product->get_gallery_image_ids() ) );
		$urls = array();
		foreach ( array_unique( array_filter( $ids ) ) as $id ) {
			$url = wp_get_attachment_url( $id );
			if ( is_string( $url ) && 0 === strpos( $url, 'https://' ) && wp_parse_url( $url, PHP_URL_HOST ) === $host && strlen( $url ) <= 2048 ) {
				$urls[] = $url;
			}
			if ( count( $urls ) >= self::MAX_IMAGES ) {
				break;
			}
		}
		return $urls;
	}

	/**
	 * Plain text without tags or control characters, cut to a length.
	 *
	 * @param string $text   Text.
	 * @param int    $length Maximum characters.
	 * @return string
	 */
	private static function clean_text( $text, $length ) {
		$text = wp_strip_all_tags( html_entity_decode( (string) $text, ENT_QUOTES, 'UTF-8' ) );
		$text = trim( (string) preg_replace( '/[\x00-\x1F\x7F]+/u', ' ', $text ) );
		return function_exists( 'mb_substr' ) ? mb_substr( $text, 0, $length, 'UTF-8' ) : substr( $text, 0, $length );
	}
}
