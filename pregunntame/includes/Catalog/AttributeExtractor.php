<?php
/**
 * Extracción y normalización de atributos de WooCommerce.
 *
 * Este es el componente más aburrido y el más importante del plugin. En
 * WooCommerce la misma información vive en sitios distintos según cómo montó
 * la tienda quien la montó:
 *
 *   - atributos globales (taxonomías `pa_*`) con términos
 *   - atributos locales definidos producto a producto
 *   - ejes de variación (que son atributos usados para variar)
 *   - campos personalizados de ACF o del tema
 *   - texto suelto dentro de la descripción
 *
 * Un competidor horizontal no va a invertir meses en esto. Nosotros sí,
 * porque la calidad de las respuestas es función casi lineal de la calidad
 * de la ingesta.
 *
 * @package Pregunntame
 */

declare( strict_types = 1 );

namespace Pregunntame\Catalog;

defined( 'ABSPATH' ) || exit;

final class AttributeExtractor {

	/**
	 * Sinónimos de nombre de atributo → clave canónica.
	 *
	 * Sin esto, "talla", "tallas", "size" y "Talla (EU)" son cuatro atributos
	 * distintos y ninguna agregación funciona. La lista se amplía con la
	 * experiencia de tiendas reales; es un activo que crece.
	 *
	 * @var array<string, list<string>>
	 */
	private const CANONICAL_KEYS = [
		'talla'              => [ 'talla', 'tallas', 'size', 'sizes', 'numero', 'numeracion', 'circunferencia de la cabeza', 'contorno de cabeza', 'circunferencia' ],
		'color'              => [ 'color', 'colores', 'colour', 'tono' ],
		'material'           => [ 'material', 'materiales', 'composicion', 'tejido', 'fabric' ],
		'peso'               => [ 'peso', 'weight', 'gramaje' ],
		'dimensiones'        => [ 'dimensiones', 'medidas', 'tamano', 'dimensions', 'largo', 'longitud' ],
		'marca'              => [ 'marca', 'brand', 'fabricante' ],
		'modelo'             => [ 'modelo', 'model', 'referencia' ],
		'capacidad'          => [ 'capacidad', 'volumen', 'litros', 'capacity' ],
		'potencia'           => [ 'potencia', 'vatios', 'watts', 'power' ],
		'voltaje'            => [ 'voltaje', 'tension', 'voltios', 'voltage' ],
		'garantia'           => [ 'garantia', 'warranty' ],
		'impermeabilidad'    => [ 'impermeable', 'impermeabilidad', 'resistencia al agua', 'waterproof', 'water resistance', 'estanqueidad' ],
		'compatibilidad'     => [ 'compatibilidad', 'compatible con', 'compatible', 'compatibility', 'valido para' ],
		'origen'             => [ 'origen', 'fabricado en', 'pais de origen', 'made in' ],
		'certificaciones'    => [ 'certificacion', 'certificaciones', 'normativa', 'norma', 'certification' ],
		'ingredientes'       => [ 'ingredientes', 'composicion nutricional', 'inci', 'ingredients' ],
		'alergenos'          => [ 'alergenos', 'alergeno', 'allergens' ],
		'tipo_pisada'        => [ 'pisada', 'tipo de pisada', 'pronacion', 'pronation' ],
		'amortiguacion'      => [ 'amortiguacion', 'cushioning', 'drop' ],
		'superficie'         => [ 'superficie', 'terreno', 'uso recomendado', 'surface' ],
		'uso_recomendado'    => [ 'uso', 'uso recomendado', 'nivel', 'indicado para' ],
		'edad_recomendada'   => [ 'edad', 'edad recomendada', 'age' ],
		'consumo'            => [ 'consumo', 'eficiencia energetica', 'clase energetica' ],
	];

	/**
	 * Claves de metadatos permitidas explícitamente.
	 *
	 * LISTA BLANCA, nunca lista negra. Los metadatos de WooCommerce contienen
	 * costes, márgenes, notas de proveedor e identificadores internos; una
	 * lista negra siempre se queda corta y acabaríamos enviando el margen del
	 * comerciante a un modelo de lenguaje. Solo entra lo que esté aquí o lo
	 * que el comerciante marque a mano en los ajustes.
	 *
	 * @var list<string>
	 */
	private const META_ALLOWLIST = [
		'_wc_gla_gtin',
		'_gtin',
		'_ean',
		'_barcode',
		'_hs_code',
		'_country_of_origin',
	];

	/**
	 * Extrae todos los atributos de un producto en forma canónica.
	 *
	 * @param \WC_Product $product Producto.
	 * @return array{facts:list<array{key:string,label:string,value:string,source:string,confidence:float}>,axes:list<array{key:string,label:string,values:list<string>}>}
	 */
	public function extract( \WC_Product $product ): array {
		$facts = [];
		$axes  = [];

		foreach ( $product->get_attributes() as $attribute ) {
			if ( ! $attribute instanceof \WC_Product_Attribute ) {
				continue;
			}

			$label     = $this->attribute_label( $attribute );
			$canonical = $this->canonical_key( $label );
			$values    = $this->attribute_values( $attribute, $product );

			if ( [] === $values ) {
				continue;
			}

			// Un atributo usado para variaciones es un EJE, no un hecho fijo:
			// "tallas disponibles: 40, 41, 42" no es lo mismo que "talla: 42".
			if ( $attribute->get_variation() ) {
				$axes[] = [
					'key'    => $canonical,
					'label'  => $label,
					'values' => $values,
				];
				continue;
			}

			$facts[] = [
				'key'        => $canonical,
				'label'      => $label,
				'value'      => implode( ', ', $values ),
				// Un atributo global de taxonomía es dato estructurado puro
				// (nivel 1 de la jerarquía de fuentes); uno local es nivel 2.
				'source'     => $attribute->is_taxonomy()
					? 'attribute_global:' . $attribute->get_name()
					: 'attribute_local:' . sanitize_key( $label ),
				'confidence' => $attribute->is_taxonomy() ? 1.0 : 0.95,
			];
		}

		foreach ( $this->structured_facts( $product ) as $fact ) {
			$facts[] = $fact;
		}

		foreach ( $this->allowlisted_meta( $product ) as $fact ) {
			$facts[] = $fact;
		}

		return [
			'facts' => $facts,
			'axes'  => $axes,
		];
	}

	/**
	 * Hechos que vienen de campos propios de WooCommerce, no de atributos.
	 * Son nivel 1: dato estructurado, confianza 1.0.
	 *
	 * @return list<array{key:string,label:string,value:string,source:string,confidence:float}>
	 */
	private function structured_facts( \WC_Product $product ): array {
		$facts = [];

		$weight = $product->get_weight();
		if ( '' !== (string) $weight ) {
			$facts[] = [
				'key'        => 'peso',
				'label'      => __( 'Peso', 'pregunntame' ),
				'value'      => $weight . ' ' . get_option( 'woocommerce_weight_unit', 'kg' ),
				'source'     => 'wc_field:weight',
				'confidence' => 1.0,
			];
		}

		$dims = array_filter(
			[
				'length' => $product->get_length(),
				'width'  => $product->get_width(),
				'height' => $product->get_height(),
			],
			static fn( $v ) => '' !== (string) $v
		);
		if ( [] !== $dims ) {
			$unit    = get_option( 'woocommerce_dimension_unit', 'cm' );
			$facts[] = [
				'key'        => 'dimensiones',
				'label'      => __( 'Dimensiones', 'pregunntame' ),
				'value'      => implode( ' × ', $dims ) . ' ' . $unit,
				'source'     => 'wc_field:dimensions',
				'confidence' => 1.0,
			];
		}

		$sku = $product->get_sku();
		if ( '' !== $sku ) {
			$facts[] = [
				'key'        => 'sku',
				'label'      => 'SKU',
				'value'      => $sku,
				'source'     => 'wc_field:sku',
				'confidence' => 1.0,
			];
		}

		return $facts;
	}

	/**
	 * @return list<array{key:string,label:string,value:string,source:string,confidence:float}>
	 */
	private function allowlisted_meta( \WC_Product $product ): array {
		$extra = (array) apply_filters( 'pregunntame_meta_allowlist', [] );
		$allow = array_unique( array_merge( self::META_ALLOWLIST, array_map( 'strval', $extra ) ) );

		$facts = [];
		foreach ( $allow as $meta_key ) {
			$value = $product->get_meta( $meta_key, true );
			if ( ! is_scalar( $value ) || '' === (string) $value ) {
				continue;
			}
			$facts[] = [
				'key'        => $this->canonical_key( ltrim( $meta_key, '_' ) ),
				'label'      => ltrim( $meta_key, '_' ),
				'value'      => (string) $value,
				'source'     => 'meta:' . $meta_key,
				'confidence' => 0.95,
			];
		}
		return $facts;
	}

	/**
	 * Valores legibles de un atributo, sea global o local.
	 *
	 * @return list<string>
	 */
	private function attribute_values( \WC_Product_Attribute $attribute, \WC_Product $product ): array {
		if ( $attribute->is_taxonomy() ) {
			$terms = wc_get_product_terms( $product->get_id(), $attribute->get_name(), [ 'fields' => 'names' ] );
			return is_array( $terms ) ? array_values( array_map( 'strval', $terms ) ) : [];
		}

		$options = $attribute->get_options();
		if ( ! is_array( $options ) ) {
			return [];
		}

		$values = [];
		foreach ( $options as $option ) {
			$option = trim( wp_strip_all_tags( (string) $option ) );
			if ( '' !== $option ) {
				$values[] = $option;
			}
		}
		return $values;
	}

	private function attribute_label( \WC_Product_Attribute $attribute ): string {
		if ( $attribute->is_taxonomy() ) {
			$label = wc_attribute_label( $attribute->get_name() );
			return '' !== $label ? $label : $attribute->get_name();
		}
		return (string) $attribute->get_name();
	}

	/**
	 * Mapea una etiqueta arbitraria a una clave canónica.
	 * Si no hay coincidencia, devuelve un slug de la propia etiqueta: mejor un
	 * atributo propio bien identificado que forzarlo a una categoría errónea.
	 */
	public function canonical_key( string $label ): string {
		$normalized = $this->normalize( $label );

		foreach ( self::CANONICAL_KEYS as $key => $synonyms ) {
			foreach ( $synonyms as $synonym ) {
				if ( $normalized === $synonym ) {
					return $key;
				}
			}
		}

		// Coincidencia parcial como segundo intento, exigiendo límite de
		// palabra para que "color" no capture "colorante".
		foreach ( self::CANONICAL_KEYS as $key => $synonyms ) {
			foreach ( $synonyms as $synonym ) {
				if ( preg_match( '/\b' . preg_quote( $synonym, '/' ) . '\b/u', $normalized ) ) {
					return $key;
				}
			}
		}

		$slug = sanitize_key( str_replace( ' ', '_', $normalized ) );
		return '' !== $slug ? $slug : 'desconocido';
	}

	/** Minúsculas, sin acentos, sin puntuación. */
	public function normalize( string $text ): string {
		$text = mb_strtolower( trim( $text ), 'UTF-8' );
		$text = strtr(
			$text,
			[
				'á' => 'a', 'é' => 'e', 'í' => 'i', 'ó' => 'o', 'ú' => 'u', 'ü' => 'u', 'ñ' => 'n',
				'à' => 'a', 'è' => 'e', 'ì' => 'i', 'ò' => 'o', 'ù' => 'u', 'ç' => 'c',
			]
		);
		$text = (string) preg_replace( '/[^\p{L}\p{N}\s]/u', ' ', $text );
		$text = (string) preg_replace( '/\s+/u', ' ', $text );
		return trim( $text );
	}

	/** @return list<string> Las claves canónicas conocidas. */
	public static function known_keys(): array {
		return array_keys( self::CANONICAL_KEYS );
	}
}
