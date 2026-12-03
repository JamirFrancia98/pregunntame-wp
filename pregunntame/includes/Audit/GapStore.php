<?php
/**
 * Persistencia y agregación de carencias de contenido.
 *
 * El ranking agregado de esta clase es la pantalla central del producto: no
 * «este producto está incompleto» sino «88 productos no dicen de qué material
 * son, y eso es lo que más te está costando».
 *
 * @package Pregunntame
 */

declare( strict_types = 1 );

namespace Pregunntame\Audit;

use Pregunntame\Install;

defined( 'ABSPATH' ) || exit;

final class GapStore {

	public const SOURCE_AUDIT    = 'audit';
	public const SOURCE_QUESTION = 'question';

	public const STATUS_OPEN      = 'open';
	public const STATUS_RESOLVED  = 'resolved';
	public const STATUS_DISMISSED = 'dismissed';

	private function table(): string {
		return Install::table( 'gaps' );
	}

	/**
	 * Reemplaza las carencias de auditoría de un producto.
	 *
	 * Se borran y se reinsertan en lugar de actualizarlas una a una porque el
	 * conjunto cambia cuando el comerciante edita la ficha: un gap que ya no
	 * existe debe desaparecer, no quedarse abierto para siempre.
	 *
	 * Se respetan los descartados: si el comerciante dijo «esto no aplica a mi
	 * producto», no se lo volvemos a sacar en cada escaneo. Eso sería un
	 * dark pattern de los molestos.
	 *
	 * @param list<array<string,mixed>> $gaps
	 */
	public function replace_for_product( int $product_id, array $gaps ): void {
		global $wpdb;

		$dismissed = $wpdb->get_col(
			$wpdb->prepare(
				'SELECT gap_key FROM ' . $this->table() . ' WHERE product_id = %d AND status = %s',
				$product_id,
				self::STATUS_DISMISSED
			)
		);
		$dismissed = array_map( 'strval', (array) $dismissed );

		$wpdb->query(
			$wpdb->prepare(
				'DELETE FROM ' . $this->table() . ' WHERE product_id = %d AND source = %s AND status <> %s',
				$product_id,
				self::SOURCE_AUDIT,
				self::STATUS_DISMISSED
			)
		);

		$now = current_time( 'mysql', true );

		foreach ( $gaps as $gap ) {
			$key = (string) $gap['key'];
			if ( in_array( $key, $dismissed, true ) ) {
				continue;
			}

			$wpdb->insert(
				$this->table(),
				[
					'product_id'  => $product_id,
					'gap_key'     => $key,
					'rule_pack'   => (string) ( $gap['pack'] ?? '' ),
					'source'      => self::SOURCE_AUDIT,
					'severity'    => (int) ( $gap['severity'] ?? 0 ),
					'score'       => (float) ( $gap['weight'] ?? 0 ),
					'status'      => self::STATUS_OPEN,
					'evidence'    => (string) wp_json_encode(
						[
							'label'    => $gap['label'] ?? '',
							'question' => $gap['question'] ?? '',
							'reason'   => $gap['reason'] ?? '',
							'explain'  => $gap['explain'] ?? '',
							'risk'     => ! empty( $gap['risk'] ),
							'kind'     => (string) ( $gap['kind'] ?? 'missing' ),
						]
					),
					'detected_at' => $now,
				],
				[ '%d', '%s', '%s', '%s', '%d', '%f', '%s', '%s', '%s' ]
			);
		}
	}

	/**
	 * Ranking agregado por tipo de carencia.
	 *
	 * Se ordena por impacto = peso × número de productos afectados. Un dato
	 * que falta en 88 fichas importa más que uno crítico que falta en una.
	 *
	 * @return list<array<string,mixed>>
	 */
	public function ranking( int $limit = 25 ): array {
		global $wpdb;

		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT
					gap_key,
					rule_pack,
					COUNT(DISTINCT product_id) AS products,
					MAX(severity) AS severity,
					AVG(score) AS avg_weight,
					(AVG(score) * COUNT(DISTINCT product_id)) AS impact,
					MIN(evidence) AS evidence,
					SUM(CASE WHEN evidence LIKE %s THEN 1 ELSE 0 END) AS weak_count
				 FROM ' . $this->table() . '
				 WHERE status = %s
				 GROUP BY gap_key, rule_pack
				 ORDER BY impact DESC
				 LIMIT %d',
				'%"kind":"weak"%',
				self::STATUS_OPEN,
				max( 1, min( 200, $limit ) )
			),
			ARRAY_A
		);

		if ( ! is_array( $rows ) ) {
			return [];
		}

		foreach ( $rows as $i => $row ) {
			$evidence            = json_decode( (string) $row['evidence'], true );
			$rows[ $i ]['label']    = is_array( $evidence ) ? ( $evidence['label'] ?? $row['gap_key'] ) : $row['gap_key'];
			$rows[ $i ]['question'] = is_array( $evidence ) ? ( $evidence['question'] ?? '' ) : '';
			$rows[ $i ]['explain']  = is_array( $evidence ) ? ( $evidence['explain'] ?? '' ) : '';
			$rows[ $i ]['risk']     = is_array( $evidence ) ? ! empty( $evidence['risk'] ) : false;
			$rows[ $i ]['products'] = (int) $row['products'];
			$rows[ $i ]['severity'] = (int) $row['severity'];
			$rows[ $i ]['impact']   = (float) $row['impact'];
			$rows[ $i ]['weak']     = (int) $row['weak_count'];
			unset( $rows[ $i ]['evidence'], $rows[ $i ]['weak_count'] );
		}

		return $rows;
	}

	/**
	 * Productos afectados por un tipo de carencia.
	 *
	 * @return list<int>
	 */
	public function products_with_gap( string $gap_key, int $limit = 200 ): array {
		global $wpdb;

		$ids = $wpdb->get_col(
			$wpdb->prepare(
				'SELECT DISTINCT product_id FROM ' . $this->table() . '
				 WHERE gap_key = %s AND status = %s
				 ORDER BY score DESC
				 LIMIT %d',
				$gap_key,
				self::STATUS_OPEN,
				max( 1, min( 1000, $limit ) )
			)
		);

		return array_map( 'intval', (array) $ids );
	}

	public function count_open(): int {
		global $wpdb;

		return (int) $wpdb->get_var(
			$wpdb->prepare( 'SELECT COUNT(id) FROM ' . $this->table() . ' WHERE status = %s', self::STATUS_OPEN )
		);
	}

	public function dismiss( int $product_id, string $gap_key ): void {
		global $wpdb;

		$wpdb->update(
			$this->table(),
			[
				'status'      => self::STATUS_DISMISSED,
				'resolved_at' => current_time( 'mysql', true ),
			],
			[
				'product_id' => $product_id,
				'gap_key'    => $gap_key,
			],
			[ '%s', '%s' ],
			[ '%d', '%s' ]
		);
	}

	public function delete_for_product( int $product_id ): void {
		global $wpdb;
		$wpdb->delete( $this->table(), [ 'product_id' => $product_id ], [ '%d' ] );
	}

	public function truncate(): void {
		global $wpdb;
		$wpdb->query( 'TRUNCATE TABLE ' . $this->table() );
	}
}
