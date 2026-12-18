<?php
/**
 * Uninstall cleanup. Runs only on delete (not deactivate).
 * Drops the rollback table and removes our options/meta.
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

global $wpdb;

// Rollback snapshots table. The variable is prefixed because uninstall.php runs
// in the global scope, where a bare $table could collide with another plugin's.
$wpz_pis_table = $wpdb->prefix . 'wpz_pis_rollback';
// A table name cannot be a prepared placeholder, and this one is not user input:
// it is $wpdb->prefix plus a literal. There is no core API for dropping a custom
// table, so the direct query and the schema change are both unavoidable here.
// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, PluginCheck.Security.DirectDB.UnescapedDBParameter
$wpdb->query( "DROP TABLE IF EXISTS `{$wpz_pis_table}`" );

// Plugin options.
delete_option( 'wpz_pis_db_version' );
delete_option( 'wpz_pis_secret' );
delete_option( 'wpz_pis_site_id' );
delete_option( 'wpz_pis_settings' );
delete_option( 'wpz_pis_plan_cache' );
delete_option( 'wpz_pis_auto_enabled' );
delete_option( 'wpz_pis_auto_last' );
delete_option( 'wpz_pis_history_days' );

// One progress record per apply run. Before 0.11.0 nothing removed them.
// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- no core API deletes options by prefix; the value is prepared.
$wpdb->query(
	$wpdb->prepare(
		"DELETE FROM {$wpdb->options} WHERE option_name LIKE %s",
		$wpdb->esc_like( 'wpz_pis_run_' ) . '%'
	)
);

// SFTP source. The secret holds a supplier's password or private key, so this
// one is not merely tidiness: deleting the plugin has to take the credential
// with it.
delete_option( 'wpz_pis_sftp_config' );
delete_option( 'wpz_pis_sftp_secret' );
delete_option( 'wpz_pis_sftp_state' );

if ( function_exists( 'as_unschedule_all_actions' ) ) {
	as_unschedule_all_actions( 'wpz_pis_auto_sweep', array(), 'wpz-pis' );
	as_unschedule_all_actions( 'wpz_pis_sftp_sync', array(), 'wpz-pis' );
	as_unschedule_all_actions( 'wpz_pis_prune_runs', array(), 'wpz-pis' );
	as_unschedule_all_actions( 'wpz_pis_purge_progress', array(), 'wpz-pis' );
}

// Our post meta (import bookkeeping + optimizer backups).
// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- fixed literal meta keys, no user input; delete_post_meta_by_key() would need five calls and a full meta scan each.
$wpdb->query(
	"DELETE FROM {$wpdb->postmeta} WHERE meta_key IN (
		'_wpz_pis_source_filename', '_wpz_pis_source_url',
		'_wpz_pis_orig_backup', '_wpz_pis_orig_file', '_wpz_pis_orig_mime'
	)"
);
