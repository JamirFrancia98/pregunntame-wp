<?php
/**
 * Construcción del documento canónico de producto.
 *
 * Este documento es el único artefacto que consume el motor de respuestas.
 * Dos reglas de diseño que no se negocian:
 *
 * REGLA A — Los campos volátiles (precio, precio rebajado, stock, plazo) NO
 * se guardan aquí ni se convierten en embeddings. Se inyectan en el momento
 * de cada petición como dato estructurado. Así desaparece de un plumazo la
 * clase entera de errores «el bot dijo que costaba 89 € y cuesta 129 €».
 *
 * REGLA B — La cantidad exacta de stock nunca se expone. Se traduce a estado.
 * «Quedan 3 unidades» es información comercial que el comerciante no ha
 * consentido publicar.
 *
 * @package Pregunntame
 */

declare( strict_types = 1 );

namespace Pregunntame\Catalog;

defined( 'ABSPATH' ) || exit;

final class Normalizer {

	public const DOC_SCHEMA_VERSION = 1;

	private ContentCleaner $cleaner;
	private AttributeExtractor $attributes;

	public function __construct( ?ContentCleaner $cleaner = null, ?AttributeExtractor $attributes = null ) {
		$this->cleaner    = $cleaner ?? new ContentCleaner();
		$this->attributes = $attributes ?? new AttributeExtractor();
	}

	/**
	 * Convierte un producto de WooCommerce en documento canónico.
	 *
	 * @param \WC_Product $product Producto.
	 * @return array<string,mixed>
	 */
	public function build( \WC_Product $product ): array {
		$short = $this->cleaner->clean( (string) $product->get_short_description() );
		$long  = $this->cleaner->clean( (string) $product->get_description() );

		$attrs = $this->attributes->extract( $product );

		$chunks     = [];
		$suspicious = array_merge( $short['suspicious'], $long['suspicious'] );
		$index      = 0;

		if ( '' !== $short['text'] && [] === $short['suspicious'] ) {
			$chunks[] = [
				'id'     => 'c' . ++$index,
				'text'   => $short['text'],
				'source' => 'short_description',
			];
		}

		if ( [] === $long['suspicious'] ) {
			foreach ( $this->cleaner->chunk( $long['text'] ) as $piece ) {
				$chunks[] = [
					'id'     => 'c' . ++$index,
					'text'   => $piece,
					'source' => 'description',
				];
			}
		}

		// Los hechos obtenidos de texto libre se extraen DESPUÉS del troceado
		// para poder citar el fragmento concreto que los sostiene.
		// Las especificaciones «Etiqueta: valor» van primero porque son mucho
		// más fiables que adivinar por expresión regular: la tienda ha dicho
		// explícitamente qué campo es.
		$text_facts = array_merge(
			$this->facts_from_spec_lines( $short['text'], $long['text'], $chunks ),
			$this->facts_from_text( $chunks )
		);

		$facts = $attrs['facts'];
		foreach ( $text_facts as $fact ) {
			// Un hecho de texto nunca pisa a uno estructurado: la jerarquía de
			// fuentes manda. Si ya existe la clave, se descarta el de texto.
			$exists = false;
			foreach ( $facts as $existing ) {
				if ( $existing['key'] === $fact['key'] ) {
					$exists = true;
					break;
				}
			}
			if ( ! $exists ) {
				$facts[] = $fact;
			}
		}

		// Identificadores estables para poder citar.
		foreach ( $facts as $i => $fact ) {
			$facts[ $i ] = [ 'id' => 'f' . ( $i + 1 ) ] + $fact;
		}

		$doc = [
			'schema'            => self::DOC_SCHEMA_VERSION,
			'product_id'        => $product->get_id(),
			'identity'          => $this->identity( $product ),
			'facts'             => array_values( $facts ),
			'chunks'            => $chunks,
			'variation_axes'    => $attrs['axes'],
			'media'             => $this->media( $product ),
			'review_summary'    => $this->review_summary( $product ),
			'text_stats'        => [
				'short_words' => $this->cleaner->word_count( $short['text'] ),
				'long_words'  => $this->cleaner->word_count( $long['text'] ),
			],
			'suspicious_content' => array_values( array_unique( $suspicious ) ),
			// Marcador explícito: estos campos existen pero se resuelven en
			// tiempo de petición, nunca se almacenan ni se indexan.
			'volatile'          => 'NOT_STORED — resolved at request time',
			'built_at'          => gmdate( 'c' ),
		];

		$doc['content_hash'] = $this->hash( $doc );

		return $doc;
	}

	/** @return array<string,mixed> */
	private function identity( \WC_Product $product ): array {
		$categories = wp_get_post_terms( $product->get_id(), 'product_cat', [ 'fields' => 'names' ] );
		$tags       = wp_get_post_terms( $product->get_id(), 'product_tag', [ 'fields' => 'names' ] );

		return [
			'name'       => wp_strip_all_tags( $product->get_name() ),
			'sku'        => $product->get_sku(),
			'type'       => $product->get_type(),
			'permalink'  => $product->get_permalink(),
			'categories' => is_array( $categories ) ? array_values( array_map( 'strval', $categories ) ) : [],
			'tags'       => is_array( $tags ) ? array_values( array_map( 'strval', $tags ) ) : [],
			'parent_id'  => $product->get_parent_id(),
		];
	}

	/** @return array<string,mixed> */
	private function media( \WC_Product $product ): array {
		$main_id = $product->get_image_id();
		$alt     = '';
		if ( $main_id ) {
			$alt = (string) get_post_meta( (int) $main_id, '_wp_attachment_image_alt', true );
		}

		$gallery = $product->get_gallery_image_ids();

		return [
			'has_main_image' => (bool) $main_id,
			'gallery_count'  => is_array( $gallery ) ? count( $gallery ) : 0,
			// Del archivo de imagen solo nos interesa el texto alternativo:
			// es texto real del comerciante y a veces contiene el único dato
			// disponible sobre el producto.
			'main_image_alt' => wp_strip_all_tags( $alt ),
		];
	}

	/**
	 * Resumen de reseñas NATIVAS de WooCommerce.
	 *
	 * Conscientemente no se tocan aquí los plugins de terceros (Judge.me,
	 * Loox, Yotpo): van en un adaptador aparte y en una fase posterior. Lo que
	 * sí se calcula es la DENSIDAD de reseñas, porque si es baja la función de
	 * respuestas basadas en opiniones no se debe ni prometer al comerciante.
	 *
	 * @return array<string,mixed>
	 */
	private function review_summary( \WC_Product $product ): array {
		return [
			'count'    => (int) $product->get_review_count(),
			'average'  => (float) $product->get_average_rating(),
			'provider' => 'woocommerce_native',
			// El análisis temático y de sentimiento se hace en el SaaS por
			// lotes, no aquí: requiere un modelo y este plugin no llama a
			// ninguno. Ver Round 2, sección 6.3.
			'topics'   => [],
		];
	}

	/**
	 * Hechos a partir de especificaciones escritas como «Etiqueta: valor».
	 *
	 * Confianza 0.85: por encima de adivinar con una expresión regular,
	 * porque la tienda ha nombrado el campo; por debajo de un atributo real,
	 * porque sigue siendo texto libre y nadie garantiza su formato. La
	 * fuente lleva el prefijo `description_spec`, que el motor de reglas NO
	 * considera dato estructurado: una afirmación de riesgo seguirá quedando
	 * como carencia débil con la recomendación de convertirla en atributo.
	 *
	 * @param list<array{id:string,text:string,source:string}> $chunks
	 * @return list<array{key:string,label:string,value:string,source:string,confidence:float}>
	 */
	private function facts_from_spec_lines( string $short, string $long, array $chunks ): array {
		$specs = array_merge(
			$this->cleaner->extract_spec_lines( $short ),
			$this->cleaner->extract_spec_lines( $long )
		);

		if ( [] === $specs ) {
			return [];
		}

		$facts = [];
		$seen  = [];

		foreach ( $specs as $spec ) {
			$key = $this->attributes->canonical_key( $spec['label'] );

			// La primera aparición gana: las fichas repiten campos entre la
			// descripción corta y la larga.
			if ( isset( $seen[ $key ] ) ) {
				continue;
			}
			$seen[ $key ] = true;

			$facts[] = [
				'key'        => $key,
				'label'      => $spec['label'],
				'value'      => $spec['value'],
				'source'     => 'description_spec:' . $this->locate_chunk( $spec['line'], $chunks ),
				'confidence' => 0.85,
			];
		}

		return $facts;
	}

	/**
	 * Localiza el fragmento que contiene una línea, para poder citarlo.
	 *
	 * @param list<array{id:string,text:string,source:string}> $chunks
	 */
	private function locate_chunk( string $needle, array $chunks ): string {
		foreach ( $chunks as $chunk ) {
			if ( str_contains( $chunk['text'], $needle ) ) {
				return $chunk['id'];
			}
		}
		return 'short_description';
	}

	/**
	 * Hechos inferidos del texto libre.
	 *
	 * Confianza deliberadamente baja (0.80): es nivel 4 de la jerarquía de
	 * fuentes. Sirve para saber que la información EXISTE en algún sitio, que
	 * es lo que necesita la auditoría. No sirve para afirmar propiedades de
	 * riesgo: para eso hace falta nivel 1 o 2.
	 *
	 * @param list<array{id:string,text:string,source:string}> $chunks
	 * @return list<array{key:string,label:string,value:string,source:string,confidence:float}>
	 */
	private function facts_from_text( array $chunks ): array {
		if ( [] === $chunks ) {
			return [];
		}

		$haystack = '';
		$map      = [];
		foreach ( $chunks as $chunk ) {
			$normalized      = $this->attributes->normalize( $chunk['text'] );
			$map[ $chunk['id'] ] = $normalized;
			$haystack       .= ' ' . $normalized;
		}

		$patterns = [
			'impermeabilidad' => '/\b(impermeable|waterproof|gore[\s\-]?tex|resistente al agua|sumergible|ip6[78]|ipx[4-8])\b/u',
			'material'        => '/\b(algodon|poliester|nylon|cuero|piel|acero inoxidable|aluminio|silicona|titanio|carbono|madera|laton)\b/u',
			'garantia'        => '/\b(garantia de \d+|anos de garantia|meses de garantia)\b/u',
			'compatibilidad'  => '/\b(compatible con|valido para|apto para|encaja en)\b/u',
			'origen'          => '/\b(fabricado en|hecho en|made in|origen)\b/u',
			'certificaciones' => '/\b(certificado|certificacion|norma en \d+|iso \d+|ce\b|rohs)\b/u',
			'alergenos'       => '/\b(sin gluten|sin lactosa|apto para celiacos|contiene frutos secos|alergenos)\b/u',
			'tipo_pisada'     => '/\b(pisada (neutra|pronadora|supinadora)|pronacion|supinacion)\b/u',
			'amortiguacion'   => '/\b(amortiguacion|drop de \d+|\d+ ?mm de drop)\b/u',
			'superficie'      => '/\b(asfalto|trail|montana|pista|interior|exterior|todo terreno)\b/u',
		];

		$facts = [];
		foreach ( $patterns as $key => $pattern ) {
			if ( ! preg_match( $pattern, $haystack, $m ) ) {
				continue;
			}

			// Localizar el fragmento concreto para poder citarlo después.
			$source_id = '';
			foreach ( $map as $chunk_id => $normalized ) {
				if ( preg_match( $pattern, $normalized ) ) {
					$source_id = $chunk_id;
					break;
				}
			}

			$facts[] = [
				'key'        => $key,
				'label'      => $key,
				'value'      => trim( $m[0] ),
				'source'     => 'description_chunk:' . $source_id,
				'confidence' => 0.80,
			];
		}

		return $facts;
	}

	/**
	 * Hash de invalidación.
	 *
	 * Se calcula sobre el contenido semántico, excluyendo marcas de tiempo.
	 * Si el hash no cambia, nada que dependa de este producto necesita
	 * recalcularse: ni embeddings, ni respuestas cacheadas, ni auditoría.
	 */
	public function hash( array $doc ): string {
		unset( $doc['built_at'], $doc['content_hash'] );
		return sha1( (string) wp_json_encode( $doc ) );
	}
}
