<?php
/**
 * Runs when the plugin is deleted in WordPress (Plugins → Delete): removes its settings, the shoppers' app
 * sign-in tokens and the "notification sent" marks on posts. Orders keep their notes and "placed in the app" marks.
 *
 * @package AppTivra_Mobile_App
 */

if (!defined('WP_UNINSTALL_PLUGIN')) {
	exit;
}

delete_option('apptivra_mobile_app');
wp_clear_scheduled_hook('apptivra_refresh');
delete_transient('apptivra_info_checked');
delete_transient('apptivra_open_setup'); // 0.13.0
delete_option('apptivra_open_setup');
delete_option('apptivra_setup_seen');
delete_metadata('user', 0, '_apptivra_app_tokens', '', true);
delete_post_meta_by_key('_apptivra_pushed');
