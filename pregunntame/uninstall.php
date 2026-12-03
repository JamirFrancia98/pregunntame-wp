<?php
/**
 * Desinstalación.
 *
 * Por defecto NO se borra nada. Desinstalar un plugin para reinstalarlo o
 * para probar otra cosa es habitual, y perder el análisis del catálogo en
 * ese caso es una mala sorpresa. El borrado total es una decisión explícita
 * del comerciante en los ajustes.
 *
 * @package Pregunntame
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

$settings = get_option( 'pgn_settings', [] );

if ( empty( $settings['delete_data_on_uninstall'] ) ) {
	return;
}

global $wpdb;

foreach ( [ 'products', 'gaps', 'jobs' ] as $table ) {
	// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	$wpdb->query( 'DROP TABLE IF EXISTS ' . $wpdb->prefix . 'pgn_' . $table );
}

delete_option( 'pgn_db_version' );
delete_option( 'pgn_settings' );
delete_option( 'pgn_state' );
