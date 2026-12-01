<?php
/**
 * Admin page (WooCommerce > DokimiAI SNS): Connect, status, Open console,
 * Disconnect. There is no posting screen; posting is done in the console.
 *
 * @package DokimiAI_SNS
 */

defined( 'ABSPATH' ) || exit;

/**
 * The plugin's single admin page and its form handlers.
 */
class DokimiAI_SNS_Admin {

	/** Capability required for everything on the page. */
	const CAP = 'manage_woocommerce';

	/**
	 * Register hooks.
	 */
	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ) );
		add_action( 'admin_post_dokimiai_sns_connect', array( __CLASS__, 'handle_connect' ) );
		add_action( 'admin_post_dokimiai_sns_disconnect', array( __CLASS__, 'handle_disconnect' ) );
		add_action( 'admin_post_dokimiai_sns_resync', array( __CLASS__, 'handle_resync' ) );
		add_action( 'admin_init', array( __CLASS__, 'privacy_policy_content' ) );
		add_filter( 'plugin_action_links_' . plugin_basename( DOKIMIAI_SNS_FILE ), array( __CLASS__, 'action_links' ) );
	}

	/**
	 * Add the page under the WooCommerce menu.
	 */
	public static function menu() {
		$hook = add_submenu_page(
			'woocommerce',
			__( 'DokimiAI SNS', 'dokimiai-sns-for-woocommerce' ),
			__( 'DokimiAI SNS', 'dokimiai-sns-for-woocommerce' ),
			self::CAP,
			DokimiAI_SNS_Connection::PAGE_SLUG,
			array( __CLASS__, 'render' )
		);
		if ( $hook ) {
			add_action( 'load-' . $hook, array( __CLASS__, 'handle_return' ) );
			add_action( 'admin_enqueue_scripts', array( __CLASS__, 'enqueue' ) );
		}
	}

	/**
	 * "Settings" link on the Plugins screen.
	 *
	 * @param array $links Links.
	 * @return array
	 */
	public static function action_links( $links ) {
		array_unshift(
			$links,
			sprintf( '<a href="%s">%s</a>', esc_url( DokimiAI_SNS_Connection::return_url() ), esc_html__( 'Settings', 'dokimiai-sns-for-woocommerce' ) )
		);
		return $links;
	}

	/**
	 * Plugins screen, this plugin's row only: WooCommerce is not active.
	 * Shown instead of an error, with the way to fix it.
	 */
	public static function woocommerce_missing_row() {
		if ( ! current_user_can( 'activate_plugins' ) ) {
			return;
		}
		$colspan = function_exists( 'wp_is_auto_update_enabled_for_type' ) && wp_is_auto_update_enabled_for_type( 'plugin' ) ? 4 : 3;
		printf(
			'<tr class="plugin-update-tr active"><td colspan="%1$d" class="plugin-update colspanchange"><div class="notice inline notice-warning notice-alt"><p>%2$s</p></div></td></tr>',
			(int) $colspan,
			esc_html__( 'DokimiAI SNS for WooCommerce needs WooCommerce. Install and activate WooCommerce, then open WooCommerce > DokimiAI SNS to connect.', 'dokimiai-sns-for-woocommerce' )
		);
	}

	/**
	 * Load the bundled CSS and JS on this page only.
	 *
	 * @param string $hook_suffix Current admin page.
	 */
	public static function enqueue( $hook_suffix ) {
		if ( false === strpos( (string) $hook_suffix, DokimiAI_SNS_Connection::PAGE_SLUG ) ) {
			return;
		}
		wp_enqueue_style( 'dokimiai-sns-admin', DOKIMIAI_SNS_URL . 'assets/css/admin.css', array(), DOKIMIAI_SNS_VERSION );
		wp_enqueue_script( 'dokimiai-sns-admin', DOKIMIAI_SNS_URL . 'assets/js/admin.js', array(), DOKIMIAI_SNS_VERSION, true );
	}

	/**
	 * The browser came back from the service with a one-time code: check the
	 * state, exchange the code for the feed key, then show the page cleanly.
	 */
	public static function handle_return() {
		// The connect flow is protected by the random one-time state created in
		// handle_connect() (behind a nonce) and checked with hash_equals() in
		// DokimiAI_SNS_Connection::consume_state(); a WordPress nonce cannot be
		// used here because the service, not WordPress, builds this URL.
		// phpcs:disable WordPress.Security.NonceVerification.Recommended
		if ( ! isset( $_GET['dokimiai_sns_code'] ) ) {
			return;
		}
		if ( ! current_user_can( self::CAP ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to do that.', 'dokimiai-sns-for-woocommerce' ), 403 );
		}
		$code  = sanitize_text_field( wp_unslash( $_GET['dokimiai_sns_code'] ) );
		$state = isset( $_GET['state'] ) ? sanitize_text_field( wp_unslash( $_GET['state'] ) ) : '';
		// phpcs:enable WordPress.Security.NonceVerification.Recommended

		if ( ! DokimiAI_SNS_Connection::consume_state( $state ) ) {
			self::redirect_with_notice( 'error', 'bad_state' );
		}
		$result = DokimiAI_SNS_Connection::exchange_code( $code, $state );
		if ( is_wp_error( $result ) ) {
			self::redirect_with_notice( 'error', $result->get_error_message() );
		}
		DokimiAI_SNS_Sync::schedule_snapshot_now();
		self::redirect_with_notice( 'connected' );
	}

	/**
	 * "Connect" button: needs the nonce, the capability and the consent box.
	 * This is the first moment anything is sent to the service.
	 */
	public static function handle_connect() {
		self::check_capability();
		check_admin_referer( 'dokimiai_sns_connect' );
		if ( empty( $_POST['dokimiai_sns_consent'] ) ) {
			self::redirect_with_notice( 'error', 'consent_required' );
		}
		$url  = DokimiAI_SNS_Connection::begin();
		$host = DokimiAI_SNS_Connection::service_host();
		add_filter(
			'allowed_redirect_hosts',
			static function ( $hosts ) use ( $host ) {
				$hosts[] = $host;
				return $hosts;
			}
		);
		wp_safe_redirect( $url );
		exit;
	}

	/**
	 * "Disconnect" button.
	 */
	public static function handle_disconnect() {
		self::check_capability();
		check_admin_referer( 'dokimiai_sns_disconnect' );
		DokimiAI_SNS_Connection::disconnect();
		self::redirect_with_notice( 'disconnected' );
	}

	/**
	 * "Send all products now" button.
	 */
	public static function handle_resync() {
		self::check_capability();
		check_admin_referer( 'dokimiai_sns_resync' );
		if ( DokimiAI_SNS_Connection::is_connected() ) {
			DokimiAI_SNS_Sync::schedule_snapshot_now();
		}
		self::redirect_with_notice( 'resync' );
	}

	/**
	 * Suggested text for the site's privacy policy.
	 */
	public static function privacy_policy_content() {
		if ( ! function_exists( 'wp_add_privacy_policy_content' ) ) {
			return;
		}
		$text = sprintf(
			/* translators: 1: service URL, 2: privacy policy URL */
			__( 'This store uses DokimiAI SNS (%1$s) to prepare social media posts for its products. While the store is connected, it sends DokimiAI SNS the product names, category names, SKUs, product IDs, prices (in the store currency), image URLs, stock status, product page URLs, last-updated times and the store URL. No personal information about the customers of the store is sent. See the DokimiAI SNS privacy policy: %2$s', 'dokimiai-sns-for-woocommerce' ),
			DokimiAI_SNS_Connection::service_url() . '/',
			DokimiAI_SNS_Connection::privacy_url()
		);
		wp_add_privacy_policy_content( __( 'DokimiAI SNS for WooCommerce', 'dokimiai-sns-for-woocommerce' ), wpautop( esc_html( $text ) ) );
	}

	/**
	 * Render the page.
	 */
	public static function render() {
		if ( ! current_user_can( self::CAP ) ) {
			return;
		}
		$conn = DokimiAI_SNS_Connection::get();
		echo '<div class="wrap dokimiai-sns">';
		echo '<h1>' . esc_html__( 'DokimiAI SNS', 'dokimiai-sns-for-woocommerce' ) . '</h1>';
		self::render_notice();
		echo '<p class="dokimiai-sns-lead">' . esc_html__( 'This plugin is the WooCommerce connector for DokimiAI SNS (https://sns.dokimiai.io/), a service that prepares social media posts for your products. You review each post and schedule it in the DokimiAI SNS console before it is published. Using the service requires a DokimiAI SNS account.', 'dokimiai-sns-for-woocommerce' ) . '</p>';
		if ( $conn ) {
			self::render_connected( $conn );
		} else {
			self::render_disconnected();
		}
		echo '</div>';
	}

	/**
	 * Page body before connecting: what will be sent, consent, Connect.
	 */
	private static function render_disconnected() {
		if ( 0 !== strpos( DokimiAI_SNS_Connection::site_url(), 'https://' ) ) {
			echo '<div class="notice notice-warning inline"><p>' . esc_html__( 'DokimiAI SNS can connect only to stores served over https.', 'dokimiai-sns-for-woocommerce' ) . '</p></div>';
		}
		if ( function_exists( 'get_woocommerce_currency' ) && 'JPY' !== get_woocommerce_currency() ) {
			echo '<div class="notice notice-warning inline"><p>' . esc_html__( 'DokimiAI SNS currently accepts stores whose prices are in Japanese yen (JPY).', 'dokimiai-sns-for-woocommerce' ) . '</p></div>';
		}
		?>
		<div class="dokimiai-sns-card">
			<h2><?php esc_html_e( 'Before you connect', 'dokimiai-sns-for-woocommerce' ); ?></h2>
			<p><?php esc_html_e( 'Nothing is sent until you click "Connect to DokimiAI SNS". After that:', 'dokimiai-sns-for-woocommerce' ); ?></p>
			<ol>
				<li>
					<?php
					printf(
						/* translators: %s: service host name */
						esc_html__( 'A new tab opens %s with your store URL and the address of this page, so the service can register your store and send you back here. You create a DokimiAI SNS account or sign in there.', 'dokimiai-sns-for-woocommerce' ),
						'<code>' . esc_html( DokimiAI_SNS_Connection::service_host() ) . '</code>'
					);
					?>
				</li>
				<li><?php esc_html_e( 'This plugin receives a connection key from the service and keeps it in your WordPress database.', 'dokimiai-sns-for-woocommerce' ); ?></li>
				<li>
					<?php
					printf(
						/* translators: %s: feed URL */
						esc_html__( 'For each published product, the plugin sends the product name, first category name, SKU, product ID, price including tax (in your store currency), image URLs, stock status, product page URL and last-updated time, together with your store URL, to %s: right after connecting, once a day, and whenever a product is saved, deleted or its stock status changes.', 'dokimiai-sns-for-woocommerce' ),
						'<code>' . esc_html( DokimiAI_SNS_Connection::service_url() . '/api/v1/products/feed' ) . '</code>'
					);
					?>
				</li>
			</ol>
			<p><?php esc_html_e( 'No personal information about your customers is sent: no customer, order or payment data.', 'dokimiai-sns-for-woocommerce' ); ?></p>
			<p>
				<a href="<?php echo esc_url( DokimiAI_SNS_Connection::terms_url() ); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Terms of service', 'dokimiai-sns-for-woocommerce' ); ?></a>
				&middot;
				<a href="<?php echo esc_url( DokimiAI_SNS_Connection::privacy_url() ); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Privacy policy', 'dokimiai-sns-for-woocommerce' ); ?></a>
			</p>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" target="_blank" id="dokimiai-sns-connect-form">
				<input type="hidden" name="action" value="dokimiai_sns_connect">
				<?php wp_nonce_field( 'dokimiai_sns_connect' ); ?>
				<p>
					<label>
						<input type="checkbox" name="dokimiai_sns_consent" value="1" id="dokimiai-sns-consent" required>
						<?php esc_html_e( 'I agree to send the data above to DokimiAI SNS.', 'dokimiai-sns-for-woocommerce' ); ?>
					</label>
				</p>
				<p>
					<button type="submit" class="button button-primary" id="dokimiai-sns-connect"><?php esc_html_e( 'Connect to DokimiAI SNS', 'dokimiai-sns-for-woocommerce' ); ?></button>
				</p>
				<p class="dokimiai-sns-pending" id="dokimiai-sns-pending" hidden>
					<?php esc_html_e( 'Finish connecting in the new tab. This page reloads when you come back.', 'dokimiai-sns-for-woocommerce' ); ?>
				</p>
			</form>
			<p class="description"><?php esc_html_e( 'DokimiAI SNS is a paid service with a free period to try it. This plugin itself is free, and every feature in it works without payment.', 'dokimiai-sns-for-woocommerce' ); ?></p>
		</div>
		<?php
	}

	/**
	 * Page body when connected: status, console, resync, disconnect.
	 *
	 * @param array $conn Connection.
	 */
	private static function render_connected( array $conn ) {
		$status = DokimiAI_SNS_Sync::get_status();
		$never  = __( 'Not yet', 'dokimiai-sns-for-woocommerce' );
		?>
		<div class="dokimiai-sns-card">
			<h2><?php esc_html_e( 'Connected', 'dokimiai-sns-for-woocommerce' ); ?></h2>
			<table class="widefat striped dokimiai-sns-status">
				<tbody>
					<tr>
						<th scope="row"><?php esc_html_e( 'Store', 'dokimiai-sns-for-woocommerce' ); ?></th>
						<td><?php echo esc_html( $conn['shop_url'] ); ?></td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Connected since', 'dokimiai-sns-for-woocommerce' ); ?></th>
						<td><?php echo esc_html( self::format_time( isset( $conn['connected_at'] ) ? $conn['connected_at'] : 0, $never ) ); ?></td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Last full product sync', 'dokimiai-sns-for-woocommerce' ); ?></th>
						<td>
							<?php
							echo esc_html( self::format_time( isset( $status['last_snapshot_at'] ) ? $status['last_snapshot_at'] : 0, $never ) );
							if ( ! empty( $status['last_snapshot_at'] ) && isset( $status['last_snapshot_count'] ) ) {
								/* translators: %d: number of products */
								echo ' ' . esc_html( sprintf( _n( '(%d product)', '(%d products)', (int) $status['last_snapshot_count'], 'dokimiai-sns-for-woocommerce' ), (int) $status['last_snapshot_count'] ) );
							}
							?>
						</td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Last product change sent', 'dokimiai-sns-for-woocommerce' ); ?></th>
						<td><?php echo esc_html( self::format_time( isset( $status['last_delta_at'] ) ? $status['last_delta_at'] : 0, $never ) ); ?></td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Last error', 'dokimiai-sns-for-woocommerce' ); ?></th>
						<td>
							<?php
							if ( empty( $status['last_error'] ) ) {
								esc_html_e( 'None', 'dokimiai-sns-for-woocommerce' );
							} else {
								$err = $status['last_error'];
								echo esc_html( self::format_time( $err['time'], '' ) . ' — ' . self::error_message( $err['code'] ? $err['code'] : 'http_' . $err['status'] ) );
							}
							?>
						</td>
					</tr>
				</tbody>
			</table>
			<p class="dokimiai-sns-actions">
				<a class="button button-primary" href="<?php echo esc_url( DokimiAI_SNS_Connection::console_url() ); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Open the DokimiAI SNS console', 'dokimiai-sns-for-woocommerce' ); ?></a>
			</p>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="dokimiai-sns-inline-form">
				<input type="hidden" name="action" value="dokimiai_sns_resync">
				<?php wp_nonce_field( 'dokimiai_sns_resync' ); ?>
				<button type="submit" class="button"><?php esc_html_e( 'Send all products now', 'dokimiai-sns-for-woocommerce' ); ?></button>
			</form>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="dokimiai-sns-inline-form">
				<input type="hidden" name="action" value="dokimiai_sns_disconnect">
				<?php wp_nonce_field( 'dokimiai_sns_disconnect' ); ?>
				<button type="submit" class="button button-link-delete"><?php esc_html_e( 'Disconnect', 'dokimiai-sns-for-woocommerce' ); ?></button>
			</form>
			<p class="description"><?php esc_html_e( 'Disconnecting deletes the connection key here and on the service, and stops sending products. Your DokimiAI SNS account is kept.', 'dokimiai-sns-for-woocommerce' ); ?></p>
		</div>
		<?php
	}

	/**
	 * Show the one-time notice left by the last action, if any.
	 */
	private static function render_notice() {
		$key    = 'dokimiai_sns_notice_' . get_current_user_id();
		$notice = get_transient( $key );
		if ( ! is_array( $notice ) ) {
			return;
		}
		delete_transient( $key );
		$messages = array(
			'connected'    => __( 'Connected. Your products are being sent to DokimiAI SNS.', 'dokimiai-sns-for-woocommerce' ),
			'disconnected' => __( 'Disconnected.', 'dokimiai-sns-for-woocommerce' ),
			'resync'       => __( 'All products will be sent in a moment.', 'dokimiai-sns-for-woocommerce' ),
		);
		if ( 'error' === $notice['type'] ) {
			printf( '<div class="notice notice-error"><p>%s</p></div>', esc_html( self::error_message( $notice['code'] ) ) );
		} elseif ( isset( $messages[ $notice['type'] ] ) ) {
			printf( '<div class="notice notice-success"><p>%s</p></div>', esc_html( $messages[ $notice['type'] ] ) );
		}
	}

	/**
	 * Human-readable message for an error code.
	 *
	 * @param string $code Error code.
	 * @return string
	 */
	private static function error_message( $code ) {
		$messages = array(
			'consent_required'  => __( 'Please tick the box to agree before connecting.', 'dokimiai-sns-for-woocommerce' ),
			'bad_state'         => __( 'The connection request expired or did not start on this site. Please click "Connect" again.', 'dokimiai-sns-for-woocommerce' ),
			'code_expired'      => __( 'The connection code expired. Please click "Connect" again.', 'dokimiai-sns-for-woocommerce' ),
			'site_mismatch'     => __( 'The store URL did not match the one being connected. Please click "Connect" again.', 'dokimiai-sns-for-woocommerce' ),
			'bad_request'       => __( 'The service rejected the request. Please click "Connect" again.', 'dokimiai-sns-for-woocommerce' ),
			'bad_response'      => __( 'The service returned an unexpected response. Please try again later.', 'dokimiai-sns-for-woocommerce' ),
			'connection_failed' => __( 'Could not reach DokimiAI SNS. The plugin will retry.', 'dokimiai-sns-for-woocommerce' ),
			'bad_signature'     => __( 'The connection key was not accepted. Please disconnect and connect again.', 'dokimiai-sns-for-woocommerce' ),
			'stale_timestamp'   => __( 'The server clock appears to be wrong. Please check the time settings of your server.', 'dokimiai-sns-for-woocommerce' ),
			'feed_disabled'     => __( 'Receiving products from this plugin is turned off in the DokimiAI SNS console.', 'dokimiai-sns-for-woocommerce' ),
			'too_many_products' => __( 'DokimiAI SNS did not accept all of your products. See the DokimiAI SNS console for details.', 'dokimiai-sns-for-woocommerce' ),
		);
		if ( isset( $messages[ $code ] ) ) {
			return $messages[ $code ];
		}
		/* translators: %s: error code */
		return sprintf( __( 'Error: %s', 'dokimiai-sns-for-woocommerce' ), $code );
	}

	/**
	 * Format a timestamp in the site's date and time format.
	 *
	 * @param int    $time    UNIX time.
	 * @param string $default Text when empty.
	 * @return string
	 */
	private static function format_time( $time, $default ) {
		$time = (int) $time;
		return $time ? wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $time ) : $default;
	}

	/**
	 * Stop unless the current user may manage WooCommerce.
	 */
	private static function check_capability() {
		if ( ! current_user_can( self::CAP ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to do that.', 'dokimiai-sns-for-woocommerce' ), 403 );
		}
	}

	/**
	 * Leave a one-time notice for the current user and go back to the page.
	 *
	 * @param string $type connected, disconnected, resync or error.
	 * @param string $code Error code.
	 */
	private static function redirect_with_notice( $type, $code = '' ) {
		set_transient(
			'dokimiai_sns_notice_' . get_current_user_id(),
			array(
				'type' => $type,
				'code' => sanitize_key( $code ),
			),
			60
		);
		wp_safe_redirect( DokimiAI_SNS_Connection::return_url() );
		exit;
	}
}
