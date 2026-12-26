<?php
/**
 * Runs when the plugin is deleted.
 *
 * @package VV_Leads
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

require_once __DIR__ . '/includes/class-api.php';
require_once __DIR__ . '/includes/class-field-mapper.php';
require_once __DIR__ . '/includes/class-queue.php';
require_once __DIR__ . '/includes/class-connect.php';
require_once __DIR__ . '/includes/class-settings.php';

if ( ! defined( 'VV_LEADS_VERSION' ) ) {
	define( 'VV_LEADS_VERSION', '1.1.0' );
}

/**
 * Clean one site. The key and waiting answers are always removed; the rest only if the administrator chose so.
 */
function vv_leads_uninstall_site() {
	global $wpdb;
	VV_Leads_Connect::disconnect();
	VV_Leads_Queue::unschedule();
	$table = VV_Leads_Queue::table();
	$all   = VV_Leads_Settings::get()['delete_on_uninstall'];
	// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.DirectDatabaseQuery.SchemaChange -- Removing the plugin's own table.
	if ( $all ) {
		$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $table ) );
		delete_option( VV_Leads_Settings::OPTION );
		delete_option( 'vv_leads_db_version' );
	} elseif ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) ) ) {
		$wpdb->query( $wpdb->prepare( "UPDATE %i SET status = 'failed', reason = 'disconnected', payload = NULL WHERE status = 'waiting'", $table ) );
	}
	// phpcs:enable
	delete_option( VV_Leads_Queue::PAUSE );
	delete_option( VV_Leads_Settings::FORMS_API );
	delete_option( VV_Leads_Settings::LAST_SYNC );
	delete_option( VV_Leads_Queue::LOCK );
	$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s", '_transient_vv_leads_connect_%', '_transient_timeout_vv_leads_connect_%' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
}

if ( is_multisite() ) {
	foreach ( get_sites( array( 'fields' => 'ids', 'number' => 0 ) ) as $vv_leads_site ) {
		switch_to_blog( $vv_leads_site );
		vv_leads_uninstall_site();
		restore_current_blog();
	}
} else {
	vv_leads_uninstall_site();
}
