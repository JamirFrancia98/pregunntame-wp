<?php
/**
 * Persistencia del documento canónico.
 *
 * @package Pregunntame
 */

declare( strict_types = 1 );

namespace Pregunntame\Catalog;

use Pregunntame\Install;

defined( 'ABSPATH' ) || exit;

final class DocStore {

	private function table(): string {
		return Install::table( 'products' );
	}

	/**
	 * Guarda el documento. Devuelve true si el contenido cambió respecto a
	 * lo que ya había (y por tanto hay que resincronizar y reauditar).
	 *
	 * @param array<string,mixed> $doc
	 */
	public function save( array $doc, int $audit_score, int $gap_count ): bool {
		global $wpdb;

		$product_id = (int) $doc['product_id'];
		$hash       = (string) ( $doc['content_hash'] ?? '' );
		$previous   = $this->hash_of( $product_id );
		$changed    = $previous !== $hash;

		$data = [
			'product_id'        => $product_id,
			'lang'              => $this->language_of( $product_id ),
			'translation_group' => $this->translation_group_of( $product_id ),
			'content_hash'      => $hash,
			'doc'               => (string) wp_json_encode( $doc ),
			'fact_count'        => count( (array) ( $doc['facts'] ?? [] ) ),
			'gap_count'         => $gap_count,
			'audit_score'       => max( 0, min( 100, $audit_score ) ),
			'updated_at'        => current_time( 'mysql', true ),
		];

		// Si el contenido cambió, lo marcamos como pendiente de enviar al
		// SaaS poniendo synced_at a NULL.
		if ( $changed ) {
			$data['synced_at'] = null;
		}

		$wpdb->query(
			$wpdb->prepare(
				'INSERT INTO ' . $this->table() . '
					(product_id, lang, translation_group, content_hash, doc, fact_count, gap_count, audit_score, updated_at, synced_at)
				 VALUES (%d, %s, %d, %s, %s, %d, %d, %d, %s, NULL)
				 ON DUPLICATE KEY UPDATE
					lang = VALUES(lang),
					translation_group = VALUES(translation_group),
					content_hash = VALUES(content_hash),
					doc = VALUES(doc),
					fact_count = VALUES(fact_count),
					gap_count = VALUES(gap_count),
					audit_score = VALUES(audit_score),
					updated_at = VALUES(updated_at),
					synced_at = IF(content_hash <> VALUES(content_hash), NULL, synced_at)',
				$data['product_id'],
				$data['lang'],
				$data['translation_group'],
				$data['content_hash'],
				$data['doc'],
				$data['fact_count'],
				$data['gap_count'],
				$data['audit_score'],
				$data['updated_at']
			)
		);

		return $changed;
	}

	public function hash_of( int $product_id ): string {
		global $wpdb;

		return (string) $wpdb->get_var(
			$wpdb->prepare( 'SELECT content_hash FROM ' . $this->table() . ' WHERE product_id = %d', $product_id )
		);
	}

	/** @return array<string,mixed>|null */
	public function get( int $product_id ): ?array {
		global $wpdb;

		$json = $wpdb->get_var(
			$wpdb->prepare( 'SELECT doc FROM ' . $this->table() . ' WHERE product_id = %d', $product_id )
		);

		if ( ! is_string( $json ) || '' === $json ) {
			return null;
		}

		$doc = json_decode( $json, true );
		return is_array( $doc ) ? $doc : null;
	}

	public function delete( int $product_id ): void {
		global $wpdb;
		$wpdb->delete( $this->table(), [ 'product_id' => $product_id ], [ '%d' ] );
	}

	/** Número de productos ya analizados. */
	public function count(): int {
		global $wpdb;
		return (int) $wpdb->get_var( 'SELECT COUNT(product_id) FROM ' . $this->table() );
	}

	/**
	 * Productos peor documentados.
	 *
	 * @return list<array<string,mixed>>
	 */
	public function worst( int $limit = 10 ): array {
		global $wpdb;

		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT p.product_id, p.audit_score, p.gap_count, p.fact_count
				 FROM ' . $this->table() . ' p
				 ORDER BY p.audit_score ASC, p.gap_count DESC
				 LIMIT %d',
				max( 1, min( 100, $limit ) )
			),
			ARRAY_A
		);

		return is_array( $rows ) ? $rows : [];
	}

	/** Puntuación media del catálogo analizado. */
	public function average_score(): float {
		global $wpdb;
		return (float) $wpdb->get_var( 'SELECT AVG(audit_score) FROM ' . $this->table() );
	}

	/**
	 * Idioma del producto.
	 *
	 * WPML y Polylang guardan cada traducción como un post distinto. Sin
	 * registrar el idioma mezclaríamos preguntas y respuestas de idiomas
	 * diferentes sobre lo que el comerciante considera un solo producto.
	 */
	private function language_of( int $product_id ): string {
		// Polylang.
		if ( function_exists( 'pll_get_post_language' ) ) {
			$lang = pll_get_post_language( $product_id, 'slug' );
			if ( is_string( $lang ) && '' !== $lang ) {
				return substr( $lang, 0, 12 );
			}
		}

		// WPML.
		if ( function_exists( 'apply_filters' ) ) {
			$info = apply_filters( 'wpml_post_language_details', null, $product_id );
			if ( is_array( $info ) && ! empty( $info['language_code'] ) ) {
				return substr( (string) $info['language_code'], 0, 12 );
			}
		}

		return substr( (string) get_locale(), 0, 12 );
	}

	/**
	 * Identificador del grupo de traducción, para agrupar el mismo producto
	 * en distintos idiomas. 0 si el sitio es monolingüe.
	 */
	private function translation_group_of( int $product_id ): int {
		if ( function_exists( 'pll_get_post_translations' ) ) {
			$translations = pll_get_post_translations( $product_id );
			if ( is_array( $translations ) && [] !== $translations ) {
				return (int) min( array_map( 'intval', $translations ) );
			}
		}

		$trid = apply_filters( 'wpml_element_trid', null, $product_id, 'post_product' );
		if ( is_numeric( $trid ) ) {
			return (int) $trid;
		}

		return 0;
	}
}
