<?php
/**
 * Sends product changes (delta) and the full catalog (snapshot) to the
 * service. Every entry point returns early unless the store is connected, so
 * nothing is sent before the administrator clicks "Connect".
 *
 * @package DokimiAI_SNS
 */

defined( 'ABSPATH' ) || exit;

/**
 * Product hooks and scheduled sending.
 */
class DokimiAI_SNS_Sync {

	/** Option holding the last results for the admin page. Not autoloaded. */
	const STATUS_OPTION = 'dokimiai_sns_status';

	/** Option holding product changes waiting to be sent. Not autoloaded. */
	const PENDING_OPTION = 'dokimiai_sns_pending';

	/** Cron hook: send pending changes. */
	const DELTA_HOOK = 'dokimiai_sns_send_delta';

	/** Cron hook: send the full catalog. */
	const SNAPSHOT_HOOK = 'dokimiai_sns_send_snapshot';

	/** Cron hook: the daily snapshot. */
	const DAILY_HOOK = 'dokimiai_sns_daily_snapshot';

	/** Changes are gathered for this many seconds before sending. */
	const DELTA_DELAY = 5;

	/** Products per snapshot page (the service's maximum). */
	const PAGE_SIZE = 500;

	/**
	 * Product IDs changed during this request.
	 *
	 * @var int[]
	 */
	private static $changed = array();

	/**
	 * SKUs removed during this request.
	 *
	 * @var string[]
	 */
	private static $deleted = array();

	/**
	 * Register hooks.
	 */
	public static function init() {
		add_action( self::DELTA_HOOK, array( __CLASS__, 'send_delta' ) );
		add_action( self::SNAPSHOT_HOOK, array( __CLASS__, 'send_snapshot' ) );
		add_action( self::DAILY_HOOK, array( __CLASS__, 'send_snapshot' ) );
		add_action( DokimiAI_SNS_Feed_Client::RETRY_HOOK, array( 'DokimiAI_SNS_Feed_Client', 'retry' ) );

		if ( ! DokimiAI_SNS_Connection::is_connected() ) {
			return;
		}

		add_action( 'woocommerce_new_product', array( __CLASS__, 'on_change' ) );
		add_action( 'woocommerce_update_product', array( __CLASS__, 'on_change' ) );
		add_action( 'woocommerce_product_set_stock_status', array( __CLASS__, 'on_change' ) );
		add_action( 'woocommerce_variation_set_stock_status', array( __CLASS__, 'on_variation_change' ) );
		add_action( 'woocommerce_update_product_variation', array( __CLASS__, 'on_variation_change' ) );
		add_action( 'wp_trash_post', array( __CLASS__, 'on_remove' ) );
		add_action( 'before_delete_post', array( __CLASS__, 'on_remove' ) );
		add_action( 'shutdown', array( __CLASS__, 'flush_request' ) );

		if ( ! wp_next_scheduled( self::DAILY_HOOK ) ) {
			wp_schedule_event( time() + DAY_IN_SECONDS, 'daily', self::DAILY_HOOK );
		}
	}

	/**
	 * A product was created, saved, or its stock status changed.
	 *
	 * @param int $product_id Product ID.
	 */
	public static function on_change( $product_id ) {
		$product_id = absint( $product_id );
		if ( $product_id && 'product' === get_post_type( $product_id ) ) {
			self::$changed[ $product_id ] = $product_id;
		}
	}

	/**
	 * A variation was saved or its stock status changed: resend its parent.
	 *
	 * @param int $variation_id Variation ID.
	 */
	public static function on_variation_change( $variation_id ) {
		$parent_id = wp_get_post_parent_id( absint( $variation_id ) );
		if ( $parent_id ) {
			self::on_change( $parent_id );
		}
	}

	/**
	 * A product is being trashed or deleted. Its SKUs are taken now, while
	 * the product still exists.
	 *
	 * @param int $post_id Post ID.
	 */
	public static function on_remove( $post_id ) {
		if ( 'product' !== get_post_type( $post_id ) ) {
			return;
		}
		$product = wc_get_product( $post_id );
		if ( ! $product ) {
			return;
		}
		foreach ( DokimiAI_SNS_Product_Mapper::all_skus( $product ) as $sku ) {
			self::$deleted[ $sku ] = $sku;
		}
		unset( self::$changed[ (int) $post_id ] );
	}

	/**
	 * End of request: add this request's changes to the pending list and
	 * schedule sending in a few seconds, so bursts become one delivery.
	 */
	public static function flush_request() {
		if ( ! self::$changed && ! self::$deleted ) {
			return;
		}
		$pending = self::get_pending();
		foreach ( self::$changed as $id ) {
			$pending['changed'][ $id ] = $id;
		}
		foreach ( self::$deleted as $sku ) {
			$pending['deleted'][ $sku ] = $sku;
		}
		update_option( self::PENDING_OPTION, $pending, false );
		self::$changed = array();
		self::$deleted = array();

		if ( ! wp_next_scheduled( self::DELTA_HOOK ) ) {
			wp_schedule_single_event( time() + self::DELTA_DELAY, self::DELTA_HOOK );
		}
	}

	/**
	 * Cron: send pending changes as delta bodies.
	 */
	public static function send_delta() {
		if ( ! DokimiAI_SNS_Connection::is_connected() ) {
			delete_option( self::PENDING_OPTION );
			return;
		}
		$pending = self::get_pending();
		delete_option( self::PENDING_OPTION );

		$products = array();
		$deleted  = array_values( $pending['deleted'] );
		foreach ( $pending['changed'] as $id ) {
			$product = wc_get_product( $id );
			if ( ! $product ) {
				continue;
			}
			$item = DokimiAI_SNS_Product_Mapper::map( $product );
			if ( $item ) {
				$products[] = $item;
			} else {
				// No longer published or visible: mark it out of stock on the service.
				$deleted = array_merge( $deleted, DokimiAI_SNS_Product_Mapper::all_skus( $product ) );
			}
		}
		$products = self::unique_skus( $products );
		$sent     = wp_list_pluck( $products, 'sku' );
		$deleted  = array_values( array_diff( array_unique( $deleted ), $sent ) );

		foreach ( array_chunk( $products, self::PAGE_SIZE ) as $i => $chunk ) {
			DokimiAI_SNS_Feed_Client::send_feed( self::body( 'delta', $chunk, 0 === $i ? $deleted : array() ) );
			$deleted = array();
		}
		if ( $deleted ) {
			DokimiAI_SNS_Feed_Client::send_feed( self::body( 'delta', array(), $deleted ) );
		}
	}

	/**
	 * Cron: send the whole catalog as one snapshot (pages of 500).
	 */
	public static function send_snapshot() {
		if ( ! DokimiAI_SNS_Connection::is_connected() ) {
			return;
		}
		$ids      = wc_get_products(
			array(
				'status'  => 'publish',
				'type'    => array( 'simple', 'variable', 'grouped', 'external' ),
				'limit'   => -1,
				'return'  => 'ids',
				'orderby' => 'ID',
				'order'   => 'ASC',
			)
		);
		$products = array();
		foreach ( $ids as $id ) {
			$product = wc_get_product( $id );
			$item    = $product ? DokimiAI_SNS_Product_Mapper::map( $product ) : null;
			if ( $item ) {
				$products[] = $item;
			}
		}
		$products = self::unique_skus( $products );

		$pages       = max( 1, (int) ceil( count( $products ) / self::PAGE_SIZE ) );
		$snapshot_id = wp_generate_uuid4();
		$chunks      = $products ? array_chunk( $products, self::PAGE_SIZE ) : array( array() );
		foreach ( $chunks as $i => $chunk ) {
			$body                = self::body( 'snapshot', $chunk, array() );
			$body['snapshot_id'] = $snapshot_id;
			$body['page']        = $i + 1;
			$body['pages']       = $pages;
			$result              = DokimiAI_SNS_Feed_Client::send_feed( $body );
			if ( 200 !== $result['status'] && ! $result['retryable'] ) {
				return; // Rejected (for example too_many_products); the error is shown on the admin page.
			}
		}
		$status                        = self::get_status();
		$status['last_snapshot_count'] = count( $products );
		update_option( self::STATUS_OPTION, $status, false );
	}

	/**
	 * Schedule a snapshot right away (after connecting, or on request).
	 */
	public static function schedule_snapshot_now() {
		if ( ! wp_next_scheduled( self::SNAPSHOT_HOOK ) ) {
			wp_schedule_single_event( time(), self::SNAPSHOT_HOOK );
		}
		if ( ! wp_next_scheduled( self::DAILY_HOOK ) ) {
			wp_schedule_event( time() + DAY_IN_SECONDS, 'daily', self::DAILY_HOOK );
		}
	}

	/**
	 * Remove all scheduled events (deactivation, disconnect, uninstall).
	 */
	public static function unschedule_all() {
		wp_clear_scheduled_hook( self::DELTA_HOOK );
		wp_clear_scheduled_hook( self::SNAPSHOT_HOOK );
		wp_clear_scheduled_hook( self::DAILY_HOOK );
		wp_unschedule_hook( DokimiAI_SNS_Feed_Client::RETRY_HOOK );
	}

	/**
	 * Forget queued work and results (disconnect).
	 */
	public static function clear_state() {
		delete_option( self::PENDING_OPTION );
		delete_option( self::STATUS_OPTION );
		delete_option( DokimiAI_SNS_Feed_Client::RETRY_OPTION );
	}

	/**
	 * Last results for the admin page.
	 *
	 * @return array
	 */
	public static function get_status() {
		$status = get_option( self::STATUS_OPTION, array() );
		return is_array( $status ) ? $status : array();
	}

	/**
	 * Pending changes.
	 *
	 * @return array { changed: int[], deleted: string[] }
	 */
	private static function get_pending() {
		$pending = get_option( self::PENDING_OPTION, array() );
		return array(
			'changed' => isset( $pending['changed'] ) && is_array( $pending['changed'] ) ? $pending['changed'] : array(),
			'deleted' => isset( $pending['deleted'] ) && is_array( $pending['deleted'] ) ? $pending['deleted'] : array(),
		);
	}

	/**
	 * A feed body (version 1).
	 *
	 * @param string $kind     snapshot or delta.
	 * @param array  $products Feed items.
	 * @param array  $deleted  Removed SKUs.
	 * @return array
	 */
	private static function body( $kind, array $products, array $deleted ) {
		return array(
			'version'  => 1,
			'source'   => 'sns2_woo',
			'shop'     => DokimiAI_SNS_Connection::site_url(),
			'kind'     => $kind,
			'sent_at'  => gmdate( 'Y-m-d\TH:i:s\Z' ),
			'products' => array_values( $products ),
			'deleted'  => array_values( $deleted ),
		);
	}

	/**
	 * SKUs must not repeat within a body: a repeated SKU falls back to
	 * "woo-<id>", and an item that still collides is left out.
	 *
	 * @param array $products Feed items.
	 * @return array
	 */
	private static function unique_skus( array $products ) {
		$seen = array();
		$out  = array();
		foreach ( $products as $item ) {
			if ( isset( $seen[ $item['sku'] ] ) ) {
				$item['sku'] = 'woo-' . $item['external_id'];
				if ( isset( $seen[ $item['sku'] ] ) ) {
					continue;
				}
			}
			$seen[ $item['sku'] ] = true;
			$out[]                = $item;
		}
		return $out;
	}
}
