<?php
/**
 * Lectura del catálogo por lotes, sin tumbar el hosting.
 *
 * Restricciones reales que condicionan todo este archivo:
 *
 *  - Muchas tiendas están en hosting compartido con 128 MB de memoria y
 *    max_execution_time de 30 s. Un `wc_get_products(['limit' => -1])` sobre
 *    5.000 SKUs provoca un error fatal en blanco.
 *  - WooCommerce cachea objetos de producto en memoria. Sin vaciar la caché
 *    de ejecución entre lotes, el uso de memoria crece monótonamente hasta
 *    morir, aunque cada lote sea pequeño.
 *  - WP-Cron depende de las visitas al sitio: en tiendas de poco tráfico no
 *    se ejecuta con fiabilidad. Por eso el escaneo lo empuja el navegador por
 *    AJAX y el cursor se persiste en base de datos para poder reanudar.
 *
 * El cursor es el ID de producto, no un número de página. Paginar por offset
 * se descoloca si un producto cambia de estado a mitad del escaneo.
 *
 * @package Pregunntame
 */

declare( strict_types = 1 );

namespace Pregunntame\Catalog;

use Pregunntame\Support\Logger;

defined( 'ABSPATH' ) || exit;

final class ProductReader {

	/** Umbral de memoria a partir del cual se corta el lote, en tanto por uno. */
	private const MEMORY_CEILING = 0.80;

	/** Segundos de margen que se reservan frente al límite de ejecución. */
	private const TIME_SAFETY_MARGIN = 5;

	/**
	 * IDs de productos publicados a partir de un cursor.
	 *
	 * Se consulta directamente por SQL en lugar de usar wc_get_products
	 * porque solo necesitamos IDs: construir 200 objetos WC_Product para
	 * después descartarlos es exactamente lo que agota la memoria.
	 *
	 * @param int $after_id Devuelve productos con ID mayor que este.
	 * @param int $limit    Tamaño del lote.
	 * @return list<int>
	 */
	public function ids_after( int $after_id, int $limit = 100 ): array {
		global $wpdb;

		$limit = max( 1, min( 500, $limit ) );

		$ids = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT ID FROM {$wpdb->posts}
				 WHERE post_type = 'product'
				   AND post_status IN ('publish', 'private')
				   AND ID > %d
				 ORDER BY ID ASC
				 LIMIT %d",
				$after_id,
				$limit
			)
		);

		return array_map( 'intval', (array) $ids );
	}

	/** Número total de productos que entran en el escaneo. */
	public function total_count(): int {
		global $wpdb;

		return (int) $wpdb->get_var(
			"SELECT COUNT(ID) FROM {$wpdb->posts}
			 WHERE post_type = 'product'
			   AND post_status IN ('publish', 'private')"
		);
	}

	/**
	 * Carga un producto. Devuelve null si ya no existe o no es procesable.
	 */
	public function load( int $product_id ): ?\WC_Product {
		$product = wc_get_product( $product_id );
		if ( ! $product instanceof \WC_Product ) {
			return null;
		}
		// Las variaciones no se procesan por separado: sus datos se agregan
		// al producto padre como ejes de variación.
		if ( $product->is_type( 'variation' ) ) {
			return null;
		}
		return $product;
	}

	/**
	 * Libera la memoria acumulada entre lotes.
	 *
	 * wp_cache_flush_runtime() (WP 6.0+) vacía solo la caché en memoria del
	 * proceso actual. A diferencia de wp_cache_flush(), NO borra una caché
	 * persistente externa (Redis, Memcached), que sería destructivo para toda
	 * la tienda y una forma excelente de que nos desinstalen.
	 */
	public function free_memory(): void {
		global $wpdb;

		$wpdb->queries = [];

		if ( function_exists( 'wp_cache_flush_runtime' ) ) {
			wp_cache_flush_runtime();
		}

		if ( function_exists( 'gc_collect_cycles' ) ) {
			gc_collect_cycles();
		}
	}

	/** ¿Conviene cortar el lote por memoria o por tiempo? */
	public function should_yield( float $started_at ): bool {
		if ( $this->memory_pressure() >= self::MEMORY_CEILING ) {
			Logger::debug( 'Lote interrumpido por presión de memoria.' );
			return true;
		}

		$max = (int) ini_get( 'max_execution_time' );
		if ( $max > 0 && ( microtime( true ) - $started_at ) > ( $max - self::TIME_SAFETY_MARGIN ) ) {
			Logger::debug( 'Lote interrumpido por límite de tiempo.' );
			return true;
		}

		return false;
	}

	/** Uso de memoria como fracción del límite. 0.0 si no hay límite. */
	public function memory_pressure(): float {
		$limit = $this->memory_limit_bytes();
		if ( $limit <= 0 ) {
			return 0.0;
		}
		return memory_get_usage( true ) / $limit;
	}

	private function memory_limit_bytes(): int {
		$raw = ini_get( 'memory_limit' );
		if ( false === $raw || '' === $raw || '-1' === $raw ) {
			return 0;
		}

		$value = (int) $raw;
		$unit  = strtolower( substr( trim( $raw ), -1 ) );

		return match ( $unit ) {
			'g'     => $value * 1024 * 1024 * 1024,
			'm'     => $value * 1024 * 1024,
			'k'     => $value * 1024,
			default => $value,
		};
	}

	/**
	 * Tamaño de lote recomendado según la memoria disponible.
	 * Un hosting con 128 MB no puede con lo mismo que uno con 512 MB, y
	 * pedirle al comerciante que lo configure sería absurdo.
	 */
	public function suggested_batch_size(): int {
		$limit_mb = (int) ( $this->memory_limit_bytes() / 1024 / 1024 );

		if ( 0 === $limit_mb ) {
			return 100;
		}
		if ( $limit_mb <= 128 ) {
			return 25;
		}
		if ( $limit_mb <= 256 ) {
			return 50;
		}
		if ( $limit_mb <= 512 ) {
			return 100;
		}
		return 150;
	}
}
