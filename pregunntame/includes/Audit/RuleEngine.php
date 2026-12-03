<?php
/**
 * Motor de evaluación de carencias de contenido.
 *
 * IMPORTANTE: aquí no se llama a ningún modelo de IA. Es 100% determinista.
 *
 * Dos razones. La primera es económica: la auditoría se ofrece ANTES del
 * registro, así que si costara tokens cualquiera podría instalar el plugin y
 * consumir nuestro presupuesto sin dejar ni un email. La segunda es de
 * producto: un resultado determinista es reproducible, explicable y se puede
 * depurar con el comerciante delante, lo que importa mucho cuando lo que le
 * estás diciendo es «tus fichas están incompletas».
 *
 * @package Pregunntame
 */

declare( strict_types = 1 );

namespace Pregunntame\Audit;

use Pregunntame\Catalog\AttributeExtractor;

defined( 'ABSPATH' ) || exit;

final class RuleEngine {

	private RulePackRegistry $registry;
	private AttributeExtractor $normalizer;

	public function __construct( ?RulePackRegistry $registry = null, ?AttributeExtractor $normalizer = null ) {
		$this->normalizer = $normalizer ?? new AttributeExtractor();
		$this->registry   = $registry ?? new RulePackRegistry( $this->normalizer );
	}

	/**
	 * Evalúa un documento canónico.
	 *
	 * @param array<string,mixed> $doc Documento canónico.
	 * @return array{
	 *   verticals: list<string>,
	 *   score: int,
	 *   gaps: list<array<string,mixed>>,
	 *   satisfied: list<string>,
	 *   max_weight: int,
	 *   lost_weight: int
	 * }
	 */
	public function evaluate( array $doc ): array {
		$selection = $this->registry->for_product( $doc );
		$expected  = $this->registry->merge_expected( $selection['packs'] );

		$index = $this->build_index( $doc );

		$gaps        = [];
		$satisfied   = [];
		$max_weight  = 0;
		$lost_weight = 0;

		foreach ( $expected as $key => $rule ) {
			$weight      = (int) $rule['weight'];
			$max_weight += $weight;

			$result = $this->check( $key, $rule, $index, $doc );

			if ( 'ok' === $result['status'] ) {
				$satisfied[] = $key;
				continue;
			}

			// Una carencia «débil» cuesta la mitad: la información existe, solo
			// que en un sitio donde el asistente no puede apoyarse en ella.
			$is_weak      = ( 'weak' === $result['status'] );
			$lost_weight += $is_weak ? (int) ceil( $weight / 2 ) : $weight;

			$gaps[] = [
				'key'      => $key,
				'kind'     => $is_weak ? 'weak' : 'missing',
				'label'    => (string) ( $rule['label'] ?? $key ),
				'question' => (string) ( $rule['question'] ?? '' ),
				'pack'     => (string) ( $rule['pack'] ?? '' ),
				'weight'   => $is_weak ? (int) ceil( $weight / 2 ) : $weight,
				'severity' => $is_weak
					? max( 0, $this->severity( $weight ) - 1 )
					: $this->severity( $weight ),
				'risk'     => ! empty( $rule['risk'] ),
				'explain'  => (string) ( $rule['explain'] ?? '' ),
				'reason'   => $result['reason'],
			];
		}

		// Ordenar por peso descendente: lo primero que ve el comerciante debe
		// ser lo que más le está costando.
		usort( $gaps, static fn( array $a, array $b ) => $b['weight'] <=> $a['weight'] );

		return [
			'verticals'   => $selection['verticals'],
			'score'       => $max_weight > 0 ? (int) round( 100 * ( $max_weight - $lost_weight ) / $max_weight ) : 100,
			'gaps'        => $gaps,
			'satisfied'   => $satisfied,
			'max_weight'  => $max_weight,
			'lost_weight' => $lost_weight,
		];
	}

	/**
	 * Índice de evidencias disponibles en el documento, para no recorrerlo
	 * una vez por regla.
	 *
	 * @param array<string,mixed> $doc
	 * @return array{facts:array<string,array<string,mixed>>,axes:array<string,bool>,text:string}
	 */
	private function build_index( array $doc ): array {
		$facts = [];
		foreach ( (array) ( $doc['facts'] ?? [] ) as $fact ) {
			if ( isset( $fact['key'] ) ) {
				$facts[ (string) $fact['key'] ] = $fact;
			}
		}

		$axes = [];
		foreach ( (array) ( $doc['variation_axes'] ?? [] ) as $axis ) {
			if ( isset( $axis['key'] ) ) {
				$axes[ (string) $axis['key'] ] = true;
			}
		}

		$text = '';
		foreach ( (array) ( $doc['chunks'] ?? [] ) as $chunk ) {
			$text .= ' ' . (string) ( $chunk['text'] ?? '' );
		}
		$text .= ' ' . (string) ( $doc['media']['main_image_alt'] ?? '' );

		return [
			'facts' => $facts,
			'axes'  => $axes,
			'text'  => $this->normalizer->normalize( $text ),
		];
	}

	/**
	 * Comprueba una regla contra las evidencias.
	 *
	 * Devuelve tres estados, no dos:
	 *
	 *   ok      — la información está donde debe estar.
	 *   weak    — la información existe, pero solo en texto libre y la regla
	 *             exige dato estructurado. El comprador puede leerla, pero el
	 *             asistente NO podrá afirmarla, porque afirmar una propiedad
	 *             de seguridad, salud o compatibilidad apoyándose en una frase
	 *             suelta de la descripción es precisamente el escenario que
	 *             genera una reclamación de conformidad contra el comerciante.
	 *   missing — no está en ninguna parte.
	 *
	 * Dos marcas distintas, que al principio confundí en una sola:
	 *
	 *   risk                — el asistente no podrá AFIRMARLO sin fuente de
	 *                         nivel 1 o 2. Es metadato para el motor de
	 *                         respuestas y para avisar al comerciante.
	 *   requires_structured — además, la AUDITORÍA exige que esté como
	 *                         atributo. Solo se pone donde estructurarlo es
	 *                         realista. La lista INCI de un cosmético, por
	 *                         ejemplo, es de riesgo pero vive legítimamente
	 *                         en el texto: exigirle un atributo generaría una
	 *                         carencia perpetua e inútil.
	 *
	 * El estado intermedio existe porque sin él la auditoría mentía en los dos
	 * sentidos: o daba por buena una propiedad que el asistente nunca podrá
	 * confirmar, o marcaba como ausente algo que sí está escrito en la ficha.
	 * Y además produce la recomendación más accionable de todas: «mueve esto de
	 * la descripción a un atributo».
	 *
	 * @param array<string,mixed> $rule
	 * @param array{facts:array<string,array<string,mixed>>,axes:array<string,bool>,text:string} $index
	 * @param array<string,mixed> $doc
	 * @return array{status:string,reason:string}
	 */
	private function check( string $key, array $rule, array $index, array $doc ): array {
		$accept     = (array) ( $rule['accept'] ?? [ 'attribute', 'text' ] );
		$is_risk    = ! empty( $rule['risk'] );
		$needs_attr = ! empty( $rule['requires_structured'] );
		$text_only  = false;

		foreach ( $accept as $mode ) {
			switch ( $mode ) {

				case 'attribute':
					// Solo cuenta un hecho procedente de atributo o campo
					// estructurado (niveles 1 y 2 de la jerarquía de fuentes).
					// Un hecho sacado de la descripción se trata en 'text',
					// aunque venga de una línea «Etiqueta: valor» con pinta
					// de ficha técnica: sigue siendo texto libre.
					$fact = $index['facts'][ $key ] ?? null;
					if ( null !== $fact && self::is_structured_source( (string) $fact['source'] ) ) {
						return [ 'status' => 'ok', 'reason' => '' ];
					}
					break;

				case 'axis':
					if ( ! empty( $index['axes'][ $key ] ) ) {
						return [ 'status' => 'ok', 'reason' => '' ];
					}
					break;

				case 'text':
					$found = isset( $index['facts'][ $key ] );

					if ( ! $found ) {
						foreach ( (array) ( $rule['text_patterns'] ?? [] ) as $pattern ) {
							$needle = $this->normalizer->normalize( (string) $pattern );
							if ( '' !== $needle && str_contains( $index['text'], $needle ) ) {
								$found = true;
								break;
							}
						}
					}

					if ( ! $found ) {
						break;
					}

					// Encontrado en texto. Para una regla normal basta; si la
					// regla exige dato estructurado, queda como carencia débil.
					if ( ! $needs_attr ) {
						return [ 'status' => 'ok', 'reason' => '' ];
					}

					$text_only = true;
					break;

				case 'text_length':
					$words = (int) ( $doc['text_stats']['long_words'] ?? 0 );
					if ( $words >= (int) ( $rule['min_words'] ?? 40 ) ) {
						return [ 'status' => 'ok', 'reason' => '' ];
					}
					return [
						'status' => 'missing',
						'reason' => sprintf(
							/* translators: 1: número de palabras actual, 2: mínimo recomendado */
							__( 'La descripción tiene %1$d palabras; el mínimo razonable son %2$d.', 'pregunntame' ),
							$words,
							(int) ( $rule['min_words'] ?? 40 )
						),
					];

				case 'short_length':
					$words = (int) ( $doc['text_stats']['short_words'] ?? 0 );
					if ( $words >= (int) ( $rule['min_words'] ?? 10 ) ) {
						return [ 'status' => 'ok', 'reason' => '' ];
					}
					return [
						'status' => 'missing',
						'reason' => __( 'No hay descripción corta o es demasiado breve.', 'pregunntame' ),
					];

				case 'main_image':
					if ( ! empty( $doc['media']['has_main_image'] ) ) {
						return [ 'status' => 'ok', 'reason' => '' ];
					}
					return [
						'status' => 'missing',
						'reason' => __( 'El producto no tiene imagen principal.', 'pregunntame' ),
					];

				case 'gallery':
					$count = (int) ( $doc['media']['gallery_count'] ?? 0 );
					if ( $count >= (int) ( $rule['min_gallery'] ?? 2 ) ) {
						return [ 'status' => 'ok', 'reason' => '' ];
					}
					return [
						'status' => 'missing',
						'reason' => sprintf(
							/* translators: %d: número de imágenes de galería */
							__( 'Solo hay %d imágenes además de la principal.', 'pregunntame' ),
							$count
						),
					];

				case 'fact_count':
					$count = count( $index['facts'] );
					if ( $count >= (int) ( $rule['min_facts'] ?? 3 ) ) {
						return [ 'status' => 'ok', 'reason' => '' ];
					}
					return [
						'status' => 'missing',
						'reason' => sprintf(
							/* translators: %d: número de atributos detectados */
							__( 'Solo he encontrado %d atributos estructurados.', 'pregunntame' ),
							$count
						),
					];
			}
		}

		if ( $text_only ) {
			return [
				'status' => 'weak',
				'reason' => __( 'El dato aparece en la descripción, pero no como atributo estructurado. Al ser información sensible, el asistente no podrá confirmarla: conviene convertirla en un atributo del producto.', 'pregunntame' ),
			];
		}

		// La regla solo acepta atributo o eje de variación, pero el dato SÍ
		// está en la descripción. Decir «no lo he encontrado» sería falso y
		// es justo el tipo de error que hace que el comerciante deje de
		// creerse el informe entero.
		if ( isset( $index['facts'][ $key ] ) ) {
			return [
				'status' => 'weak',
				'reason' => in_array( 'axis', $accept, true )
					? __( 'El dato está escrito en la descripción, pero el comprador no puede seleccionarlo. Conviene convertirlo en un atributo con variaciones.', 'pregunntame' )
					: __( 'El dato está escrito en la descripción, pero no como atributo. Convertirlo en atributo permite filtrar, comparar y responder con precisión.', 'pregunntame' ),
			];
		}

		return [
			'status' => 'missing',
			'reason' => $is_risk
				? __( 'No hay ningún atributo estructurado que lo confirme. Por seguridad, el asistente no podrá afirmarlo aunque aparezca en el texto.', 'pregunntame' )
				: __( 'No he encontrado este dato ni en los atributos ni en la descripción.', 'pregunntame' ),
		];
	}

	/**
	 * ¿Esta fuente es dato estructurado (nivel 1 o 2)?
	 *
	 * Lista blanca deliberada. Con una lista negra, cada fuente nueva que
	 * añadiéramos contaría como estructurada por descuido, y la primera vez
	 * que eso pase será con una afirmación de riesgo.
	 */
	private static function is_structured_source( string $source ): bool {
		foreach ( [ 'attribute_global:', 'attribute_local:', 'wc_field:', 'meta:' ] as $prefix ) {
			if ( str_starts_with( $source, $prefix ) ) {
				return true;
			}
		}
		return false;
	}

	private function severity( int $weight ): int {
		if ( $weight >= 9 ) {
			return 3; // Crítico.
		}
		if ( $weight >= 7 ) {
			return 2; // Alto.
		}
		if ( $weight >= 5 ) {
			return 1; // Medio.
		}
		return 0; // Bajo.
	}

	public function registry(): RulePackRegistry {
		return $this->registry;
	}
}
