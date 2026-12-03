<?php
/**
 * Orquestador del escaneo del catálogo.
 *
 * Procesa un lote por llamada y devuelve el estado para que el navegador
 * pida el siguiente. Es reanudable: el cursor vive en base de datos.
 *
 * @package Pregunntame
 */

declare( strict_types = 1 );

namespace Pregunntame\Audit;

use Pregunntame\Catalog\DocStore;
use Pregunntame\Catalog\Normalizer;
use Pregunntame\Catalog\ProductReader;
use Pregunntame\Install;
use Pregunntame\Support\JobStore;
use Pregunntame\Support\Logger;

defined( 'ABSPATH' ) || exit;

final class AuditRunner {

	public const JOB_TYPE = 'catalog_audit';

	private ProductReader $reader;
	private Normalizer $normalizer;
	private RuleEngine $engine;
	private DocStore $docs;
	private GapStore $gaps;
	private JobStore $jobs;

	public function __construct(
		?ProductReader $reader = null,
		?Normalizer $normalizer = null,
		?RuleEngine $engine = null,
		?DocStore $docs = null,
		?GapStore $gaps = null,
		?JobStore $jobs = null
	) {
		$this->reader     = $reader ?? new ProductReader();
		$this->normalizer = $normalizer ?? new Normalizer();
		$this->engine     = $engine ?? new RuleEngine();
		$this->docs       = $docs ?? new DocStore();
		$this->gaps       = $gaps ?? new GapStore();
		$this->jobs       = $jobs ?? new JobStore();
	}

	/**
	 * Inicia un escaneo nuevo.
	 *
	 * @return array<string,mixed>
	 */
	public function start( bool $full_rescan = true ): array {
		$total = $this->reader->total_count();

		if ( $full_rescan ) {
			$this->gaps->truncate();
		}

		$job_id = $this->jobs->create(
			self::JOB_TYPE,
			$total,
			[
				'batch_size'  => $this->reader->suggested_batch_size(),
				'full'        => $full_rescan,
				'started_at'  => time(),
				'suspicious'  => [],
				'verticals'   => [],
				'score_sum'   => 0,
				'score_count' => 0,
			]
		);

		Logger::info( 'Escaneo de catálogo iniciado.', [ 'job' => $job_id, 'total' => $total ] );

		return $this->status( $job_id );
	}

	/**
	 * Procesa un lote. Es la operación que llama el navegador en bucle.
	 *
	 * @return array<string,mixed>
	 */
	public function run_batch( int $job_id ): array {
		$job = $this->jobs->get( $job_id );

		if ( null === $job || JobStore::STATUS_RUNNING !== $job['status'] ) {
			return $this->status( $job_id );
		}

		$started    = microtime( true );
		$payload    = $job['payload'];
		$batch_size = (int) ( $payload['batch_size'] ?? 50 );
		$cursor     = $job['cursor_pos'];
		$processed  = $job['processed'];
		$failed     = $job['failed'];

		$ids = $this->reader->ids_after( $cursor, $batch_size );

		if ( [] === $ids ) {
			$this->finish( $job_id, $payload );
			return $this->status( $job_id );
		}

		foreach ( $ids as $product_id ) {
			$cursor = $product_id;

			try {
				$product = $this->reader->load( $product_id );
				if ( null === $product ) {
					continue;
				}

				$doc    = $this->normalizer->build( $product );
				$result = $this->engine->evaluate( $doc );

				$this->docs->save( $doc, $result['score'], count( $result['gaps'] ) );
				$this->gaps->replace_for_product( $product_id, $result['gaps'] );

				++$processed;

				$payload['score_sum']   = (int) ( $payload['score_sum'] ?? 0 ) + $result['score'];
				$payload['score_count'] = (int) ( $payload['score_count'] ?? 0 ) + 1;

				foreach ( $result['verticals'] as $vertical ) {
					$payload['verticals'][ $vertical ] = (int) ( $payload['verticals'][ $vertical ] ?? 0 ) + 1;
				}

				// Contenido sospechoso de inyección: no entra al índice y el
				// comerciante recibe un aviso. Ver Round 2, sección 16.2 (D3).
				if ( [] !== ( $doc['suspicious_content'] ?? [] ) ) {
					$payload['suspicious'][] = [
						'product_id' => $product_id,
						'name'       => $doc['identity']['name'] ?? '',
						'matches'    => $doc['suspicious_content'],
					];
				}
			} catch ( \Throwable $e ) {
				++$failed;
				Logger::error(
					'Fallo al analizar un producto.',
					[
						'product_id' => $product_id,
						'error'      => $e->getMessage(),
					]
				);
			}

			if ( $this->reader->should_yield( $started ) ) {
				break;
			}
		}

		$this->reader->free_memory();

		$this->jobs->update(
			$job_id,
			[
				'cursor_pos' => $cursor,
				'processed'  => $processed,
				'failed'     => $failed,
				'payload'    => $payload,
			]
		);

		// Si el lote devolvió menos IDs que el tamaño pedido, no queda nada.
		if ( count( $ids ) < $batch_size ) {
			$this->finish( $job_id, $payload );
		}

		return $this->status( $job_id );
	}

	/** @param array<string,mixed> $payload */
	private function finish( int $job_id, array $payload ): void {
		$this->jobs->update(
			$job_id,
			[
				'status'  => JobStore::STATUS_DONE,
				'payload' => $payload,
			]
		);

		$state                 = (array) get_option( Install::OPT_STATE, [] );
		$state['audit_ran_at'] = time();
		update_option( Install::OPT_STATE, $state, false );

		Logger::info( 'Escaneo de catálogo terminado.', [ 'job' => $job_id ] );
	}

	/**
	 * Estado del trabajo, en la forma que consume el frontend del panel.
	 *
	 * @return array<string,mixed>
	 */
	public function status( int $job_id ): array {
		$job = $this->jobs->get( $job_id );

		if ( null === $job ) {
			return [
				'job_id' => 0,
				'status' => 'unknown',
			];
		}

		$payload  = $job['payload'];
		$total    = max( 1, $job['total'] );
		$progress = min( 100, (int) round( 100 * $job['processed'] / $total ) );

		return [
			'job_id'     => $job['id'],
			'status'     => $job['status'],
			'total'      => $job['total'],
			'processed'  => $job['processed'],
			'failed'     => $job['failed'],
			'progress'   => $progress,
			'done'       => JobStore::STATUS_DONE === $job['status'],
			'suspicious' => array_slice( (array) ( $payload['suspicious'] ?? [] ), 0, 20 ),
			'verticals'  => (array) ( $payload['verticals'] ?? [] ),
			'avg_score'  => ( (int) ( $payload['score_count'] ?? 0 ) > 0 )
				? (int) round( (int) $payload['score_sum'] / (int) $payload['score_count'] )
				: 0,
		];
	}

	/**
	 * Reanálisis de un solo producto. Se engancha a los cambios del catálogo
	 * para que la auditoría no se quede obsoleta en cuanto el comerciante
	 * edita algo.
	 */
	public function audit_one( int $product_id ): void {
		$product = $this->reader->load( $product_id );
		if ( null === $product ) {
			$this->docs->delete( $product_id );
			$this->gaps->delete_for_product( $product_id );
			return;
		}

		$doc    = $this->normalizer->build( $product );
		$result = $this->engine->evaluate( $doc );

		$this->docs->save( $doc, $result['score'], count( $result['gaps'] ) );
		$this->gaps->replace_for_product( $product_id, $result['gaps'] );
	}

	/**
	 * Resumen para la pantalla de resultados.
	 *
	 * @return array<string,mixed>
	 */
	public function summary(): array {
		return [
			'analyzed'   => $this->docs->count(),
			'avg_score'  => (int) round( $this->docs->average_score() ),
			'open_gaps'  => $this->gaps->count_open(),
			'ranking'    => $this->gaps->ranking( 12 ),
			'worst'      => $this->decorate_products( $this->docs->worst( 10 ) ),
		];
	}

	/**
	 * @param list<array<string,mixed>> $rows
	 * @return list<array<string,mixed>>
	 */
	private function decorate_products( array $rows ): array {
		foreach ( $rows as $i => $row ) {
			$id                 = (int) $row['product_id'];
			$rows[ $i ]['name'] = get_the_title( $id );
			$rows[ $i ]['edit'] = get_edit_post_link( $id, 'raw' );
			$rows[ $i ]['view'] = get_permalink( $id );
		}
		return $rows;
	}

	public function jobs(): JobStore {
		return $this->jobs;
	}
}
