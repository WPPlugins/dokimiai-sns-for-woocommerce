<?php
/**
 * Signed requests to the DokimiAI SNS product feed, with retries.
 *
 * @package DokimiAI_SNS
 */

defined( 'ABSPATH' ) || exit;

/**
 * Sends signed requests and retries failed deliveries.
 */
class DokimiAI_SNS_Feed_Client {

	/** Option holding deliveries waiting for a retry. Not autoloaded. */
	const RETRY_OPTION = 'dokimiai_sns_retry_queue';

	/** Cron hook that resends one delivery. */
	const RETRY_HOOK = 'dokimiai_sns_retry_delivery';

	/** Delay before each retry, in seconds (1 min, 5 min, 30 min, 2 h). */
	const RETRY_DELAYS = array( 60, 300, 1800, 7200 );

	/** A snapshot page is useless after the service's 30-minute window. */
	const SNAPSHOT_WINDOW = 1800;

	/**
	 * Send one signed request. Does nothing when not connected.
	 *
	 * @param string $url      Service URL.
	 * @param string $body     Raw JSON body (signed exactly as sent).
	 * @param string $delivery Delivery UUID (kept the same on retries).
	 * @return array { status: int, data: array|null, retryable: bool }
	 */
	public static function request( $url, $body, $delivery ) {
		$conn = DokimiAI_SNS_Connection::get();
		if ( ! $conn ) {
			return array(
				'status'    => 0,
				'data'      => null,
				'retryable' => false,
			);
		}
		$timestamp = (string) time();
		$response  = wp_remote_post(
			$url,
			DokimiAI_SNS_Connection::http_args(
				array(
					'headers' => array(
						'Content-Type'     => 'application/json',
						'X-SNS2-Tenant'    => (string) $conn['tenant_id'],
						'X-SNS2-Timestamp' => $timestamp,
						'X-SNS2-Delivery'  => $delivery,
						'X-SNS2-Signature' => 'v1=' . self::sign( $conn['feed_key'], $timestamp, $delivery, $body ),
					),
					'body'    => $body,
				)
			)
		);
		if ( is_wp_error( $response ) ) {
			return array(
				'status'    => 0,
				'data'      => array( 'code' => 'connection_failed' ),
				'retryable' => true,
			);
		}
		$status = (int) wp_remote_retrieve_response_code( $response );
		$data   = json_decode( (string) wp_remote_retrieve_body( $response ), true );
		return array(
			'status'    => $status,
			'data'      => is_array( $data ) ? $data : null,
			'retryable' => 429 === $status || $status >= 500,
		);
	}

	/**
	 * HMAC-SHA256 signature: hex of HMAC(key, "<timestamp>.<delivery>.<body>").
	 *
	 * @param string $key       Feed key.
	 * @param string $timestamp UNIX seconds.
	 * @param string $delivery  Delivery UUID.
	 * @param string $body      Raw body.
	 * @return string
	 */
	public static function sign( $key, $timestamp, $delivery, $body ) {
		return hash_hmac( 'sha256', $timestamp . '.' . $delivery . '.' . $body, $key );
	}

	/**
	 * Send a feed body; on a retryable failure, queue it for a retry.
	 *
	 * @param array $payload Feed body (version 1).
	 * @return array Result of request().
	 */
	public static function send_feed( array $payload ) {
		$conn = DokimiAI_SNS_Connection::get();
		if ( ! $conn ) {
			return array(
				'status'    => 0,
				'data'      => null,
				'retryable' => false,
			);
		}
		$body     = wp_json_encode( $payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
		$delivery = wp_generate_uuid4();
		$result   = self::request( $conn['feed_url'], $body, $delivery );
		self::record( $payload['kind'], $result );
		if ( $result['retryable'] ) {
			self::queue_retry( $delivery, $body, $payload['kind'], 0, time() );
		}
		return $result;
	}

	/**
	 * Cron callback: resend a queued delivery with the same delivery id.
	 *
	 * @param string $delivery Delivery UUID.
	 */
	public static function retry( $delivery ) {
		$queue = get_option( self::RETRY_OPTION, array() );
		if ( ! is_array( $queue ) || ! isset( $queue[ $delivery ] ) ) {
			return;
		}
		$item = $queue[ $delivery ];
		unset( $queue[ $delivery ] );
		update_option( self::RETRY_OPTION, $queue, false );

		$conn = DokimiAI_SNS_Connection::get();
		if ( ! $conn ) {
			return;
		}
		$result = self::request( $conn['feed_url'], $item['body'], $delivery );
		self::record( $item['kind'], $result );
		if ( $result['retryable'] ) {
			self::queue_retry( $delivery, $item['body'], $item['kind'], (int) $item['attempt'] + 1, (int) $item['first'] );
		}
	}

	/**
	 * Queue a retry if attempts remain.
	 *
	 * @param string $delivery Delivery UUID.
	 * @param string $body     Raw body.
	 * @param string $kind     snapshot or delta.
	 * @param int    $attempt  Number of retries already made.
	 * @param int    $first    Time of the first attempt.
	 */
	private static function queue_retry( $delivery, $body, $kind, $attempt, $first ) {
		if ( ! isset( self::RETRY_DELAYS[ $attempt ] ) ) {
			return;
		}
		$at = time() + self::RETRY_DELAYS[ $attempt ];
		if ( 'snapshot' === $kind && $at - $first > self::SNAPSHOT_WINDOW ) {
			// The service drops incomplete snapshots; the next daily snapshot covers it.
			return;
		}
		$queue = get_option( self::RETRY_OPTION, array() );
		if ( ! is_array( $queue ) ) {
			$queue = array();
		}
		$queue[ $delivery ] = array(
			'body'    => $body,
			'kind'    => $kind,
			'attempt' => $attempt,
			'first'   => $first,
		);
		update_option( self::RETRY_OPTION, $queue, false );
		wp_schedule_single_event( $at, self::RETRY_HOOK, array( $delivery ) );
	}

	/**
	 * Remember the last result for the admin page.
	 *
	 * @param string $kind   snapshot or delta.
	 * @param array  $result Result of request().
	 */
	private static function record( $kind, array $result ) {
		$status = DokimiAI_SNS_Sync::get_status();
		if ( 200 === $result['status'] ) {
			if ( 'snapshot' === $kind && ! empty( $result['data']['snapshot']['applied'] ) ) {
				$status['last_snapshot_at'] = time();
			} elseif ( 'delta' === $kind ) {
				$status['last_delta_at'] = time();
			}
			$status['last_error'] = null;
		} else {
			$code                 = isset( $result['data']['code'] ) ? sanitize_key( $result['data']['code'] ) : '';
			$status['last_error'] = array(
				'time'   => time(),
				'kind'   => $kind,
				'status' => (int) $result['status'],
				'code'   => $code,
			);
		}
		update_option( DokimiAI_SNS_Sync::STATUS_OPTION, $status, false );
	}
}
