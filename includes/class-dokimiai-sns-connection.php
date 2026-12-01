<?php
/**
 * Connection to the DokimiAI SNS service: the connect flow, the stored
 * connection, and disconnecting.
 *
 * Nothing in this class contacts the service until the store administrator
 * clicks "Connect" (see DokimiAI_SNS_Admin::handle_connect()).
 *
 * @package DokimiAI_SNS
 */

defined( 'ABSPATH' ) || exit;

/**
 * Stores and manages the connection.
 */
class DokimiAI_SNS_Connection {

	/** Option holding the connection (feed key included). Not autoloaded. */
	const OPTION = 'dokimiai_sns_connection';

	/** Option holding the pending connect state (10 minutes). Not autoloaded. */
	const STATE_OPTION = 'dokimiai_sns_connect_state';

	/** How long a connect state is valid, in seconds. */
	const STATE_TTL = 600;

	/** Admin page slug; the service returns the browser here. */
	const PAGE_SLUG = 'dokimiai-sns-for-woocommerce';

	/**
	 * Base URL of the service, without a trailing slash.
	 *
	 * @return string
	 */
	public static function service_url() {
		return DOKIMIAI_SNS_SERVICE_URL;
	}

	/**
	 * Host name of the service.
	 *
	 * @return string
	 */
	public static function service_host() {
		return (string) wp_parse_url( self::service_url(), PHP_URL_HOST );
	}

	/**
	 * Public URL of the store, as sent to the service on connect.
	 *
	 * @return string
	 */
	public static function site_url() {
		return home_url( '/' );
	}

	/**
	 * URL of the plugin's admin page, where the service sends the browser back.
	 *
	 * @return string
	 */
	public static function return_url() {
		return admin_url( 'admin.php?page=' . self::PAGE_SLUG );
	}

	/**
	 * Terms of service URL.
	 *
	 * @return string
	 */
	public static function terms_url() {
		return self::service_url() . '/en/terms';
	}

	/**
	 * Privacy policy URL.
	 *
	 * @return string
	 */
	public static function privacy_url() {
		return self::service_url() . '/en/privacy';
	}

	/**
	 * Console (sign-in) URL.
	 *
	 * @return string
	 */
	public static function console_url() {
		return self::service_url() . '/signup';
	}

	/**
	 * The stored connection, or null when not connected.
	 *
	 * @return array|null
	 */
	public static function get() {
		$conn = get_option( self::OPTION );
		if ( ! is_array( $conn ) || empty( $conn['feed_key'] ) || empty( $conn['tenant_id'] ) ) {
			return null;
		}
		return $conn;
	}

	/**
	 * Whether the store is connected. Every outgoing request is gated on this.
	 *
	 * @return bool
	 */
	public static function is_connected() {
		return null !== self::get();
	}

	/**
	 * Create a new connect state and return the service URL to open.
	 *
	 * @return string
	 */
	public static function begin() {
		$state = bin2hex( random_bytes( 24 ) );
		update_option(
			self::STATE_OPTION,
			array(
				'state'   => $state,
				'expires' => time() + self::STATE_TTL,
			),
			false
		);
		return add_query_arg(
			array(
				'site'   => rawurlencode( self::site_url() ),
				'return' => rawurlencode( self::return_url() ),
				'state'  => $state,
			),
			self::service_url() . '/connect/woo'
		);
	}

	/**
	 * Check a returned state against the stored one. The stored state is
	 * consumed whether or not it matches, so it can be used only once.
	 *
	 * @param string $state State returned by the service.
	 * @return bool
	 */
	public static function consume_state( $state ) {
		$stored = get_option( self::STATE_OPTION );
		delete_option( self::STATE_OPTION );
		if ( ! is_array( $stored ) || empty( $stored['state'] ) || empty( $stored['expires'] ) ) {
			return false;
		}
		if ( time() > (int) $stored['expires'] ) {
			return false;
		}
		return is_string( $state ) && '' !== $state && hash_equals( (string) $stored['state'], $state );
	}

	/**
	 * Exchange the one-time code for the feed key and store the connection.
	 *
	 * @param string $code  One-time code from the service.
	 * @param string $state The (already verified) state.
	 * @return true|WP_Error
	 */
	public static function exchange_code( $code, $state ) {
		$response = wp_remote_post(
			self::service_url() . '/connect/woo/token',
			self::http_args(
				array(
					'headers' => array( 'Content-Type' => 'application/json' ),
					'body'    => wp_json_encode(
						array(
							'code'  => $code,
							'site'  => self::site_url(),
							'state' => $state,
						)
					),
				)
			)
		);
		if ( is_wp_error( $response ) ) {
			return new WP_Error( 'dokimiai_sns_connection_failed', 'connection_failed' );
		}
		$status = (int) wp_remote_retrieve_response_code( $response );
		$data   = json_decode( (string) wp_remote_retrieve_body( $response ), true );
		if ( 200 !== $status || ! is_array( $data ) ) {
			$code_name = is_array( $data ) && ! empty( $data['code'] ) ? sanitize_key( $data['code'] ) : 'http_' . $status;
			return new WP_Error( 'dokimiai_sns_' . $code_name, $code_name );
		}

		$tenant_id = isset( $data['tenant_id'] ) ? absint( $data['tenant_id'] ) : 0;
		$feed_key  = isset( $data['feed_key'] ) ? (string) $data['feed_key'] : '';
		if ( ! $tenant_id || ! preg_match( '/^sns2fk_[A-Za-z0-9_\-]{16,}$/', $feed_key ) ) {
			return new WP_Error( 'dokimiai_sns_bad_response', 'bad_response' );
		}

		update_option(
			self::OPTION,
			array(
				'tenant_id'    => $tenant_id,
				'feed_key'     => $feed_key,
				'feed_url'     => self::same_host_url( isset( $data['feed_url'] ) ? $data['feed_url'] : '', '/api/v1/products/feed' ),
				'console_url'  => self::same_host_url( isset( $data['console_url'] ) ? $data['console_url'] : '', '/admin/' ),
				'shop_url'     => isset( $data['shop_url'] ) ? esc_url_raw( $data['shop_url'] ) : self::site_url(),
				'connected_at' => time(),
			),
			false
		);
		return true;
	}

	/**
	 * Tell the service to delete the feed key, then forget the connection
	 * locally. The local connection is removed even if the request fails.
	 */
	public static function disconnect() {
		$conn = self::get();
		if ( $conn ) {
			DokimiAI_SNS_Feed_Client::request( self::service_url() . '/connect/woo/disconnect', '{}', wp_generate_uuid4() );
		}
		delete_option( self::OPTION );
		delete_option( self::STATE_OPTION );
		DokimiAI_SNS_Sync::unschedule_all();
		DokimiAI_SNS_Sync::clear_state();
	}

	/**
	 * Common arguments for requests to the service.
	 *
	 * @param array $args Request arguments.
	 * @return array
	 */
	public static function http_args( array $args ) {
		$args = array_merge(
			array(
				'timeout'     => 20,
				'redirection' => 0,
				'user-agent'  => 'DokimiAI-SNS-for-WooCommerce/' . DOKIMIAI_SNS_VERSION,
			),
			$args
		);
		/**
		 * Filters the HTTP arguments for requests to the DokimiAI SNS service.
		 *
		 * @param array $args Arguments passed to wp_remote_post().
		 */
		return apply_filters( 'dokimiai_sns_http_args', $args );
	}

	/**
	 * Use a URL returned by the service only if it is https on the service
	 * host, so the feed key is never sent anywhere else.
	 *
	 * @param mixed  $url      URL from the service.
	 * @param string $fallback Path on the service to use otherwise.
	 * @return string
	 */
	private static function same_host_url( $url, $fallback ) {
		$url = is_string( $url ) ? esc_url_raw( $url, array( 'https' ) ) : '';
		if ( '' !== $url && wp_parse_url( $url, PHP_URL_HOST ) === self::service_host() ) {
			return $url;
		}
		return self::service_url() . $fallback;
	}
}
