<?php
/**
 * Uninstall cleanup: removes the plugin's options (including the connection
 * key) and scheduled events. Nothing is sent anywhere; to also delete the key
 * on the service side, click "Disconnect" before deleting the plugin.
 *
 * @package DokimiAI_SNS
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

foreach ( array( 'dokimiai_sns_connection', 'dokimiai_sns_connect_state', 'dokimiai_sns_status', 'dokimiai_sns_pending', 'dokimiai_sns_retry_queue' ) as $dokimiai_sns_option ) {
	delete_option( $dokimiai_sns_option );
}

foreach ( array( 'dokimiai_sns_send_delta', 'dokimiai_sns_send_snapshot', 'dokimiai_sns_daily_snapshot', 'dokimiai_sns_retry_delivery' ) as $dokimiai_sns_hook ) {
	wp_unschedule_hook( $dokimiai_sns_hook );
}
