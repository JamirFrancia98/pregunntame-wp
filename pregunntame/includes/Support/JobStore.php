<?php
/**
 * Estado persistente de los trabajos por lotes.
 *
 * Existe porque el escaneo lo empuja el navegador por AJAX y hay que poder
 * reanudarlo: el comerciante cierra la pestaña, el hosting corta el proceso,
 * se va la conexión. Sin estado persistente, cada incidente obliga a empezar
 * de cero y en un catálogo grande eso significa que el escaneo nunca termina.
 *
 * @package Pregunntame
 */

declare( strict_types = 1 );

namespace Pregunntame\Support;

use Pregunntame\Install;

defined( 'ABSPATH' ) || exit;

final class JobStore {

	public const STATUS_PENDING = 'pending';
	public const STATUS_RUNNING = 'running';
	public const STATUS_DONE    = 'done';
	public const STATUS_FAILED  = 'failed';

	private function table(): string {
		return Install::table( 'jobs' );
	}

	/**
	 * Crea un trabajo, cancelando cualquier otro del mismo tipo que siguiera
	 * en marcha. Nunca debe haber dos escaneos simultáneos sobre el mismo
	 * catálogo: duplicarían el trabajo y se pisarían el cursor.
	 *
	 * @param array<string,mixed> $payload
	 */
	public function create( string $type, int $total, array $payload = [] ): int {
		global $wpdb;

		$wpdb->query(
			$wpdb->prepare(
				'UPDATE ' . $this->table() . ' SET status = %s, updated_at = %s WHERE type = %s AND status IN (%s, %s)',
				self::STATUS_FAILED,
				current_time( 'mysql', true ),
				$type,
				self::STATUS_PENDING,
				self::STATUS_RUNNING
			)
		);

		$now = current_time( 'mysql', true );

		$wpdb->insert(
			$this->table(),
			[
				'type'       => $type,
				'status'     => self::STATUS_RUNNING,
				'cursor_pos' => 0,
				'total'      => $total,
				'processed'  => 0,
				'failed'     => 0,
				'payload'    => (string) wp_json_encode( $payload ),
				'last_error' => '',
				'created_at' => $now,
				'updated_at' => $now,
			],
			[ '%s', '%s', '%d', '%d', '%d', '%d', '%s', '%s', '%s', '%s' ]
		);

		return (int) $wpdb->insert_id;
	}

	/** @return array<string,mixed>|null */
	public function get( int $id ): ?array {
		global $wpdb;

		$row = $wpdb->get_row(
			$wpdb->prepare( 'SELECT * FROM ' . $this->table() . ' WHERE id = %d', $id ),
			ARRAY_A
		);

		return is_array( $row ) ? $this->hydrate( $row ) : null;
	}

	/** El trabajo activo más reciente de un tipo. @return array<string,mixed>|null */
	public function latest( string $type ): ?array {
		global $wpdb;

		$row = $wpdb->get_row(
			$wpdb->prepare(
				'SELECT * FROM ' . $this->table() . ' WHERE type = %s ORDER BY id DESC LIMIT 1',
				$type
			),
			ARRAY_A
		);

		return is_array( $row ) ? $this->hydrate( $row ) : null;
	}

	/** @param array<string,mixed> $fields */
	public function update( int $id, array $fields ): void {
		global $wpdb;

		if ( isset( $fields['payload'] ) && is_array( $fields['payload'] ) ) {
			$fields['payload'] = (string) wp_json_encode( $fields['payload'] );
		}
		$fields['updated_at'] = current_time( 'mysql', true );

		$wpdb->update( $this->table(), $fields, [ 'id' => $id ] );
	}

	/** Elimina trabajos terminados hace más de N días. */
	public function prune( int $days = 30 ): void {
		global $wpdb;

		$wpdb->query(
			$wpdb->prepare(
				'DELETE FROM ' . $this->table() . ' WHERE status IN (%s, %s) AND updated_at < %s',
				self::STATUS_DONE,
				self::STATUS_FAILED,
				gmdate( 'Y-m-d H:i:s', time() - ( $days * DAY_IN_SECONDS ) )
			)
		);
	}

	/**
	 * @param array<string,mixed> $row
	 * @return array<string,mixed>
	 */
	private function hydrate( array $row ): array {
		$row['id']         = (int) $row['id'];
		$row['cursor_pos'] = (int) $row['cursor_pos'];
		$row['total']      = (int) $row['total'];
		$row['processed']  = (int) $row['processed'];
		$row['failed']     = (int) $row['failed'];
		$decoded           = json_decode( (string) $row['payload'], true );
		$row['payload']    = is_array( $decoded ) ? $decoded : [];
		return $row;
	}
}
