<?php
/**
 * Endpoints AJAX del panel.
 *
 * Reglas de seguridad aplicadas sin excepción en todos los endpoints:
 *  - comprobación de capacidad (manage_woocommerce), no solo de login
 *  - nonce verificado
 *  - solo admin-ajax autenticado, nunca el endpoint nopriv
 *
 * @package Pregunntame
 */

declare( strict_types = 1 );

namespace Pregunntame\Admin;

use Pregunntame\Audit\AuditRunner;
use Pregunntame\Audit\GapStore;

defined( 'ABSPATH' ) || exit;

final class Ajax {

	public const NONCE_ACTION = 'pgn_admin';
	public const CAPABILITY   = 'manage_woocommerce';

	private AuditRunner $runner;

	public function __construct( ?AuditRunner $runner = null ) {
		$this->runner = $runner ?? new AuditRunner();
	}

	public function register(): void {
		$actions = [
			'pgn_audit_start'  => 'audit_start',
			'pgn_audit_batch'  => 'audit_batch',
			'pgn_audit_status' => 'audit_status',
			'pgn_gap_products' => 'gap_products',
			'pgn_gap_dismiss'  => 'gap_dismiss',
		];

		foreach ( $actions as $action => $method ) {
			add_action( 'wp_ajax_' . $action, [ $this, $method ] );
			// Deliberadamente NO se registra wp_ajax_nopriv_*: ninguno de
			// estos endpoints debe ser accesible sin sesión.
		}
	}

	public function audit_start(): void {
		$this->guard();

		$full = isset( $_POST['full'] ) && '1' === sanitize_text_field( wp_unslash( (string) $_POST['full'] ) );

		wp_send_json_success( $this->runner->start( $full ) );
	}

	public function audit_batch(): void {
		$this->guard();

		$job_id = isset( $_POST['job_id'] ) ? absint( wp_unslash( $_POST['job_id'] ) ) : 0;
		if ( $job_id <= 0 ) {
			wp_send_json_error( [ 'message' => __( 'Falta el identificador del escaneo.', 'pregunntame' ) ], 400 );
		}

		$status = $this->runner->run_batch( $job_id );

		if ( ! empty( $status['done'] ) ) {
			$status['summary'] = $this->runner->summary();
		}

		wp_send_json_success( $status );
	}

	public function audit_status(): void {
		$this->guard();

		$job_id = isset( $_POST['job_id'] ) ? absint( wp_unslash( $_POST['job_id'] ) ) : 0;
		if ( $job_id <= 0 ) {
			$job    = $this->runner->jobs()->latest( AuditRunner::JOB_TYPE );
			$job_id = null !== $job ? (int) $job['id'] : 0;
		}

		if ( $job_id <= 0 ) {
			wp_send_json_success( [ 'status' => 'none' ] );
		}

		wp_send_json_success( $this->runner->status( $job_id ) );
	}

	public function gap_products(): void {
		$this->guard();

		$gap_key = isset( $_POST['gap_key'] ) ? sanitize_key( wp_unslash( (string) $_POST['gap_key'] ) ) : '';
		if ( '' === $gap_key ) {
			wp_send_json_error( [ 'message' => __( 'Falta la carencia solicitada.', 'pregunntame' ) ], 400 );
		}

		$store = new GapStore();
		$items = [];

		foreach ( $store->products_with_gap( $gap_key, 50 ) as $product_id ) {
			$items[] = [
				'id'   => $product_id,
				'name' => get_the_title( $product_id ),
				'edit' => get_edit_post_link( $product_id, 'raw' ),
				'view' => get_permalink( $product_id ),
			];
		}

		wp_send_json_success( [ 'products' => $items ] );
	}

	public function gap_dismiss(): void {
		$this->guard();

		$gap_key    = isset( $_POST['gap_key'] ) ? sanitize_key( wp_unslash( (string) $_POST['gap_key'] ) ) : '';
		$product_id = isset( $_POST['product_id'] ) ? absint( wp_unslash( $_POST['product_id'] ) ) : 0;

		if ( '' === $gap_key || $product_id <= 0 ) {
			wp_send_json_error( [ 'message' => __( 'Parámetros incompletos.', 'pregunntame' ) ], 400 );
		}

		( new GapStore() )->dismiss( $product_id, $gap_key );

		wp_send_json_success( [ 'dismissed' => true ] );
	}

	/** Capacidad + nonce. Termina la petición si algo falla. */
	private function guard(): void {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			wp_send_json_error( [ 'message' => __( 'No tienes permisos para hacer esto.', 'pregunntame' ) ], 403 );
		}

		check_ajax_referer( self::NONCE_ACTION, 'nonce' );
	}
}
