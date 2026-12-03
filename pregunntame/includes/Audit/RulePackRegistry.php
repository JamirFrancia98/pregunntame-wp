<?php
/**
 * Carga y selección de packs de reglas por vertical.
 *
 * Los packs son JSON en /data/rules. Están fuera del código a propósito:
 * las reglas por vertical son el activo que más va a crecer con la
 * experiencia de tiendas reales, y debe poder ampliarse sin tocar PHP ni
 * publicar una versión nueva del plugin.
 *
 * La lista de preguntas canónicas de cada pack es también el insumo de las
 * preguntas sugeridas del widget (nivel 3 de la sección 3.3 de la
 * especificación): se construye una vez y se usa dos veces.
 *
 * @package Pregunntame
 */

declare( strict_types = 1 );

namespace Pregunntame\Audit;

use Pregunntame\Catalog\AttributeExtractor;
use Pregunntame\Support\Logger;

defined( 'ABSPATH' ) || exit;

final class RulePackRegistry {

	/** @var array<string, array<string,mixed>>|null */
	private ?array $packs = null;

	private AttributeExtractor $normalizer;

	public function __construct( ?AttributeExtractor $normalizer = null ) {
		$this->normalizer = $normalizer ?? new AttributeExtractor();
	}

	/** @return array<string, array<string,mixed>> */
	public function all(): array {
		if ( null !== $this->packs ) {
			return $this->packs;
		}

		$this->packs = [];
		$dir         = PREGUNNTAME_PATH . 'data/rules';
		$files       = glob( $dir . '/*.json' ) ?: [];

		foreach ( $files as $file ) {
			$raw  = file_get_contents( $file );
			$pack = is_string( $raw ) ? json_decode( $raw, true ) : null;

			if ( ! is_array( $pack ) || ! isset( $pack['id'], $pack['expected'] ) ) {
				Logger::warning( 'Pack de reglas inválido, se ignora.', [ 'file' => basename( $file ) ] );
				continue;
			}

			$this->packs[ (string) $pack['id'] ] = $pack;
		}

		/**
		 * Permite a terceros (o a nosotros mismos desde el SaaS) añadir packs.
		 *
		 * @param array<string, array<string,mixed>> $packs
		 */
		$this->packs = (array) apply_filters( 'pregunntame_rule_packs', $this->packs );

		return $this->packs;
	}

	public function get( string $id ): ?array {
		return $this->all()[ $id ] ?? null;
	}

	/**
	 * Packs aplicables a un producto.
	 *
	 * Siempre entra el pack genérico. Después, los verticales cuyas palabras
	 * clave coincidan con categorías, etiquetas o nombre del producto.
	 *
	 * Decisión: se permite que coincida MÁS DE UN vertical (una zapatilla de
	 * ciclismo es calzado y es ciclismo). Las claves duplicadas se fusionan
	 * quedándose con el peso mayor, porque si dos verticales consideran
	 * importante el mismo dato, lo es más, no menos.
	 *
	 * @param array<string,mixed> $doc Documento canónico.
	 * @return array{packs:list<array<string,mixed>>,verticals:list<string>}
	 */
	public function for_product( array $doc ): array {
		// Solo nombre y categorías. Las etiquetas de WooCommerce quedan FUERA
		// a propósito: son etiquetas de marketing, no clasificación. Una
		// etiqueta «maquillaje» en un paquete de fotos de graduación activaba
		// el pack de cosmética y acababa preguntándole su lista de
		// ingredientes y cuántos mililitros traía. Caso real, diciembre 2026.
		$haystack = $this->normalizer->normalize(
			implode(
				' ',
				array_merge(
					[ (string) ( $doc['identity']['name'] ?? '' ) ],
					(array) ( $doc['identity']['categories'] ?? [] )
				)
			)
		);

		$packs     = [];
		$verticals = [];

		foreach ( $this->all() as $id => $pack ) {
			if ( ! empty( $pack['always'] ) ) {
				$packs[] = $pack;
				continue;
			}

			$terms    = (array) ( $pack['match']['terms'] ?? [] );
			$min_hits = max( 1, (int) ( $pack['match']['min_hits'] ?? 1 ) );
			$hits     = 0;

			foreach ( $terms as $term ) {
				$term = $this->normalizer->normalize( (string) $term );
				if ( '' === $term ) {
					continue;
				}
				if ( preg_match( '/\b' . preg_quote( $term, '/' ) . '\b/u', $haystack ) ) {
					++$hits;
					if ( $hits >= $min_hits ) {
						break;
					}
				}
			}

			if ( $hits >= $min_hits ) {
				$packs[]     = $pack;
				$verticals[] = (string) $id;
			}
		}

		return [
			'packs'     => $packs,
			'verticals' => $verticals,
		];
	}

	/**
	 * Fusiona las reglas esperadas de varios packs, resolviendo duplicados
	 * por peso máximo.
	 *
	 * @param list<array<string,mixed>> $packs
	 * @return array<string, array<string,mixed>> Clave canónica => regla.
	 */
	public function merge_expected( array $packs ): array {
		$merged = [];

		foreach ( $packs as $pack ) {
			$pack_id = (string) ( $pack['id'] ?? '' );

			foreach ( (array) ( $pack['expected'] ?? [] ) as $rule ) {
				if ( ! is_array( $rule ) || ! isset( $rule['key'] ) ) {
					continue;
				}

				$key           = (string) $rule['key'];
				$rule['pack']  = $pack_id;
				$rule['weight'] = (int) ( $rule['weight'] ?? 5 );

				if ( ! isset( $merged[ $key ] ) || $rule['weight'] > (int) $merged[ $key ]['weight'] ) {
					$merged[ $key ] = $rule;
				}
			}
		}

		return $merged;
	}

	/**
	 * Preguntas canónicas de un conjunto de packs.
	 * Reutilizable como semilla de las preguntas sugeridas del widget.
	 *
	 * @param list<array<string,mixed>> $packs
	 * @return array<string,string> Clave canónica => pregunta.
	 */
	public function canonical_questions( array $packs ): array {
		$questions = [];
		foreach ( $this->merge_expected( $packs ) as $key => $rule ) {
			if ( ! empty( $rule['question'] ) ) {
				$questions[ $key ] = (string) $rule['question'];
			}
		}
		return $questions;
	}
}
