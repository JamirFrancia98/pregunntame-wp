<?php
/**
 * Instalación, tablas y migraciones.
 *
 * @package Pregunntame
 */

declare( strict_types = 1 );

namespace Pregunntame;

defined( 'ABSPATH' ) || exit;

final class Install {

	public const OPT_DB_VERSION = 'pgn_db_version';
	public const OPT_SETTINGS   = 'pgn_settings';
	public const OPT_STATE      = 'pgn_state';

	public static function activate(): void {
		// La comprobación de requisitos vuelve a hacerse aquí porque la
		// activación ocurre antes del arranque normal del plugin.
		$requirements = new Requirements();
		if ( ! $requirements->met() ) {
			deactivate_plugins( plugin_basename( PLUGIN_FILE ) );
			wp_die(
				'<h1>' . esc_html__( 'No se puede activar PREGUNNTAME', 'pregunntame' ) . '</h1><p>'
					. esc_html( implode( ' ', $requirements->errors() ) ) . '</p>',
				esc_html__( 'Requisitos no cumplidos', 'pregunntame' ),
				[ 'back_link' => true ]
			);
		}

		self::migrate();

		add_option(
			self::OPT_STATE,
			[
				'installed_at'   => time(),
				'audit_ran_at'   => 0,
				'onboarding_step' => 'welcome',
			]
		);
	}

	public static function deactivate(): void {
		// Nada destructivo. Los datos sobreviven a una desactivación: solo se
		// borran en uninstall.php y únicamente si el comerciante lo pide.
		wp_clear_scheduled_hook( 'pgn_reconcile_catalog' );
	}

	/**
	 * Crea o actualiza el esquema. Idempotente: se puede llamar en cada carga.
	 */
	public static function migrate(): void {
		$installed = (int) get_option( self::OPT_DB_VERSION, 0 );
		if ( $installed === DB_VERSION ) {
			return;
		}

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		global $wpdb;
		$charset = $wpdb->get_charset_collate();
		$p       = $wpdb->prefix . 'pgn_';

		/*
		 * pgn_products — documento canónico por producto.
		 *
		 * `doc` guarda el JSON completo (facts, chunks, ejes de variación...).
		 * `content_hash` es la clave de invalidación: cualquier cambio en el
		 * producto produce un hash nuevo y deja huérfana cualquier respuesta
		 * cacheada de ese producto, tanto aquí como en el SaaS.
		 *
		 * `synced_at` = cuándo se envió al SaaS. NULL = pendiente de envío.
		 */
		$sql_products = "CREATE TABLE {$p}products (
			product_id bigint(20) unsigned NOT NULL,
			lang varchar(12) NOT NULL DEFAULT '',
			translation_group bigint(20) unsigned NOT NULL DEFAULT 0,
			content_hash char(40) NOT NULL DEFAULT '',
			doc longtext NOT NULL,
			fact_count smallint(5) unsigned NOT NULL DEFAULT 0,
			gap_count smallint(5) unsigned NOT NULL DEFAULT 0,
			audit_score tinyint(3) unsigned NOT NULL DEFAULT 0,
			updated_at datetime NOT NULL DEFAULT '0000-00-00 00:00:00',
			synced_at datetime DEFAULT NULL,
			PRIMARY KEY  (product_id),
			KEY content_hash (content_hash),
			KEY synced_at (synced_at),
			KEY audit_score (audit_score),
			KEY translation_group (translation_group)
		) {$charset};";

		/*
		 * pgn_gaps — carencias de información detectadas.
		 *
		 * En esta fase solo las detecta la auditoría heurística (source='audit').
		 * Cuando llegue el motor conversacional, las preguntas reales añadirán
		 * filas con source='question' y las dos fuentes se fusionarán por
		 * (product_id, gap_key).
		 */
		$sql_gaps = "CREATE TABLE {$p}gaps (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			product_id bigint(20) unsigned NOT NULL,
			gap_key varchar(64) NOT NULL,
			rule_pack varchar(64) NOT NULL DEFAULT '',
			source varchar(16) NOT NULL DEFAULT 'audit',
			severity tinyint(3) unsigned NOT NULL DEFAULT 0,
			score decimal(6,3) NOT NULL DEFAULT 0,
			status varchar(16) NOT NULL DEFAULT 'open',
			evidence text NOT NULL,
			detected_at datetime NOT NULL DEFAULT '0000-00-00 00:00:00',
			resolved_at datetime DEFAULT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY product_gap (product_id,gap_key,source),
			KEY status_score (status,score),
			KEY gap_key (gap_key)
		) {$charset};";

		/*
		 * pgn_jobs — estado de trabajos por lotes.
		 *
		 * Imprescindible porque WP-Cron depende de las visitas al sitio y en
		 * tiendas de poco tráfico no se ejecuta con fiabilidad. El escaneo se
		 * dispara desde el navegador por AJAX y este registro permite
		 * reanudarlo si el comerciante cierra la pestaña o el hosting corta
		 * el proceso.
		 */
		$sql_jobs = "CREATE TABLE {$p}jobs (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			type varchar(32) NOT NULL,
			status varchar(16) NOT NULL DEFAULT 'pending',
			cursor_pos bigint(20) unsigned NOT NULL DEFAULT 0,
			total int(10) unsigned NOT NULL DEFAULT 0,
			processed int(10) unsigned NOT NULL DEFAULT 0,
			failed int(10) unsigned NOT NULL DEFAULT 0,
			payload longtext NOT NULL,
			last_error text NOT NULL,
			created_at datetime NOT NULL DEFAULT '0000-00-00 00:00:00',
			updated_at datetime NOT NULL DEFAULT '0000-00-00 00:00:00',
			PRIMARY KEY  (id),
			KEY type_status (type,status)
		) {$charset};";

		dbDelta( $sql_products );
		dbDelta( $sql_gaps );
		dbDelta( $sql_jobs );

		update_option( self::OPT_DB_VERSION, DB_VERSION, false );
	}

	public static function table( string $name ): string {
		global $wpdb;
		return $wpdb->prefix . 'pgn_' . $name;
	}
}
