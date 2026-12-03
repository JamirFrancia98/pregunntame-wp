<?php
/**
 * Menú y pantallas del panel.
 *
 * @package Pregunntame
 */

declare( strict_types = 1 );

namespace Pregunntame\Admin;

use Pregunntame\Audit\AuditRunner;
use Pregunntame\Install;

use const Pregunntame\VERSION;

defined( 'ABSPATH' ) || exit;

final class Menu {

	public const SLUG = 'pregunntame';

	private AuditRunner $runner;

	public function __construct( ?AuditRunner $runner = null ) {
		$this->runner = $runner ?? new AuditRunner();
	}

	public function register(): void {
		add_action( 'admin_menu', [ $this, 'add_pages' ] );
		add_action( 'admin_enqueue_scripts', [ $this, 'enqueue' ] );
	}

	public function add_pages(): void {
		add_menu_page(
			__( 'PREGUNNTAME', 'pregunntame' ),
			__( 'PREGUNNTAME', 'pregunntame' ),
			Ajax::CAPABILITY,
			self::SLUG,
			[ $this, 'render_main' ],
			'dashicons-format-chat',
			56
		);

		add_submenu_page(
			self::SLUG,
			__( 'Huecos de contenido', 'pregunntame' ),
			__( 'Huecos de contenido', 'pregunntame' ),
			Ajax::CAPABILITY,
			self::SLUG . '-gaps',
			[ $this, 'render_gaps' ]
		);
	}

	public function enqueue( string $hook ): void {
		if ( ! str_contains( $hook, self::SLUG ) ) {
			return;
		}

		wp_enqueue_style(
			'pgn-admin',
			PREGUNNTAME_URL . 'assets/admin/admin.css',
			[],
			\Pregunntame\VERSION
		);

		wp_enqueue_script(
			'pgn-admin',
			PREGUNNTAME_URL . 'assets/admin/admin.js',
			[],
			\Pregunntame\VERSION,
			true
		);

		wp_localize_script(
			'pgn-admin',
			'PGN',
			[
				'ajaxUrl' => admin_url( 'admin-ajax.php' ),
				'nonce'   => wp_create_nonce( Ajax::NONCE_ACTION ),
				'i18n'    => [
					'scanning'     => __( 'Analizando tu catálogo…', 'pregunntame' ),
					'ofProducts'   => __( '%1$s de %2$s productos', 'pregunntame' ),
					'done'         => __( 'Análisis completado', 'pregunntame' ),
					'error'        => __( 'Algo ha fallado. Puedes reintentarlo sin perder lo ya analizado.', 'pregunntame' ),
					'retry'        => __( 'Reintentar', 'pregunntame' ),
					'loading'      => __( 'Cargando…', 'pregunntame' ),
					'noProducts'   => __( 'No hay productos afectados.', 'pregunntame' ),
				],
			]
		);
	}

	public function render_main(): void {
		if ( ! current_user_can( Ajax::CAPABILITY ) ) {
			wp_die( esc_html__( 'No tienes permisos para ver esta página.', 'pregunntame' ) );
		}

		$state    = (array) get_option( Install::OPT_STATE, [] );
		$has_run  = ! empty( $state['audit_ran_at'] );
		$summary  = $has_run ? $this->runner->summary() : null;
		$last_job = $this->runner->jobs()->latest( AuditRunner::JOB_TYPE );

		require PREGUNNTAME_PATH . 'includes/Admin/views/main.php';
	}

	public function render_gaps(): void {
		if ( ! current_user_can( Ajax::CAPABILITY ) ) {
			wp_die( esc_html__( 'No tienes permisos para ver esta página.', 'pregunntame' ) );
		}

		$summary = $this->runner->summary();

		require PREGUNNTAME_PATH . 'includes/Admin/views/gaps.php';
	}
}
