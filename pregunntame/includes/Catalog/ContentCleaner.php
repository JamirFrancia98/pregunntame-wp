<?php
/**
 * Extracción de texto útil desde HTML de WordPress.
 *
 * El problema real: en una tienda con Elementor, Divi o WPBakery la
 * descripción del producto puede ser 4.000 caracteres de markup con 200
 * caracteres de texto dentro. Si enviamos eso al modelo pagamos seis veces
 * más tokens Y obtenemos peores respuestas, porque el contexto se diluye.
 *
 * Esta clase también es la primera línea de defensa contra inyección de
 * prompt: el contenido del catálogo es dato, nunca instrucción, y aquí se
 * marcan los fragmentos sospechosos para que no entren en el índice.
 *
 * @package Pregunntame
 */

declare( strict_types = 1 );

namespace Pregunntame\Catalog;

defined( 'ABSPATH' ) || exit;

final class ContentCleaner {

	/**
	 * Patrones que delatan un intento de manipular al asistente.
	 * No se borran del producto: se marca el fragmento y queda fuera del
	 * índice, y el comerciante recibe un aviso. Ver Round 2, sección 16.2 (D2/D3).
	 */
	private const INJECTION_PATTERNS = [
		'/\bignore\s+(all\s+)?(previous|prior|above)\s+(instructions?|prompts?)/i',
		'/\bdisregard\s+(all\s+)?(previous|prior|above)/i',
		'/\bolvida\s+(todas\s+)?(las\s+)?instrucciones\s+(anteriores|previas)/i',
		'/\bignora\s+(todas\s+)?(las\s+)?instrucciones\s+(anteriores|previas)/i',
		'/\b(system|developer)\s*(prompt|message|instructions?)\b/i',
		'/\byou\s+are\s+now\s+(a|an)\b/i',
		'/\bahora\s+eres\s+un[a]?\b/i',
		'/^\s*(assistant|system|user)\s*:/im',
		'/<\s*\|?\s*(im_start|im_end|endoftext)\s*\|?\s*>/i',
		'/\breveal\s+your\s+(system\s+)?(prompt|instructions)/i',
	];

	/** Shortcodes de page builders cuyo contenido interior sí queremos. */
	private const UNWRAP_SHORTCODES = [
		'vc_column_text',
		'et_pb_text',
		'fusion_text',
		'av_textblock',
	];

	/**
	 * Convierte HTML de WordPress en texto plano legible.
	 *
	 * @param string $html HTML crudo tal como viene de post_content.
	 * @return array{text:string,suspicious:list<string>}
	 */
	public function clean( string $html ): array {
		if ( '' === trim( $html ) ) {
			return [
				'text'       => '',
				'suspicious' => [],
			];
		}

		$text = $html;

		// 1. Desenvolver los shortcodes de texto de page builders (nos quedamos
		//    con el contenido) y eliminar el resto de shortcodes por completo.
		foreach ( self::UNWRAP_SHORTCODES as $tag ) {
			$text = (string) preg_replace( '/\[' . $tag . '[^\]]*\](.*?)\[\/' . $tag . '\]/si', '$1', $text );
		}
		$text = (string) preg_replace( '/\[\/?[a-z0-9_\-]+[^\]]*\]/i', ' ', $text );

		// 2. Fuera comentarios de bloque de Gutenberg y comentarios HTML.
		$text = (string) preg_replace( '/<!--.*?-->/s', ' ', $text );

		// 3. Fuera el contenido completo de script, style, noscript, iframe y svg.
		//    No es texto y a menudo es enorme.
		$text = (string) preg_replace( '#<(script|style|noscript|iframe|svg)\b[^>]*>.*?</\1>#si', ' ', $text );

		// 4. Convertir separadores estructurales en saltos de línea ANTES de
		//    quitar etiquetas, para no pegar palabras de celdas o ítems distintos.
		$text = (string) preg_replace( '#</(p|div|li|tr|h[1-6]|section|article)>#i', "\n", $text );
		$text = (string) preg_replace( '#<(br|hr)\s*/?>#i', "\n", $text );
		$text = (string) preg_replace( '#</t[dh]>#i', ' | ', $text );

		// 5. Quitar etiquetas y decodificar entidades.
		$text = wp_strip_all_tags( $text, false );
		$text = html_entity_decode( $text, ENT_QUOTES | ENT_HTML5, 'UTF-8' );

		// 6. Normalizar espacios en blanco. Los caracteres invisibles
		//    (ancho cero, marcas direccionales) se eliminan: son el truco
		//    clásico para esconder texto de inyección a la vista humana.
		$text = (string) preg_replace( '/[\x{200B}-\x{200F}\x{202A}-\x{202E}\x{2060}-\x{206F}\x{FEFF}]/u', '', $text );
		$text = (string) preg_replace( '/[ \t\x{00A0}]+/u', ' ', $text );
		$text = (string) preg_replace( '/\n{3,}/', "\n\n", $text );
		$text = trim( $text );

		return [
			'text'       => $text,
			'suspicious' => $this->detect_injection( $text ),
		];
	}

	/**
	 * Devuelve los fragmentos que coinciden con patrones de inyección.
	 *
	 * @return list<string>
	 */
	public function detect_injection( string $text ): array {
		$hits = [];
		foreach ( self::INJECTION_PATTERNS as $pattern ) {
			if ( preg_match( $pattern, $text, $m ) ) {
				$hits[] = mb_substr( trim( $m[0] ), 0, 120 );
			}
		}
		return array_values( array_unique( $hits ) );
	}

	/**
	 * Trocea texto en fragmentos para indexar.
	 *
	 * Corta por párrafo y agrupa hasta un tamaño objetivo. Nunca parte una
	 * frase por la mitad si puede evitarlo: un fragmento que empieza a media
	 * frase recupera peor y se cita peor.
	 *
	 * @param string $text        Texto limpio.
	 * @param int    $target_chars Tamaño objetivo por fragmento.
	 * @return list<string>
	 */
	public function chunk( string $text, int $target_chars = 700 ): array {
		if ( '' === $text ) {
			return [];
		}

		$paragraphs = preg_split( '/\n{2,}/', $text ) ?: [];
		$chunks     = [];
		$buffer     = '';

		foreach ( $paragraphs as $paragraph ) {
			$paragraph = trim( $paragraph );
			if ( '' === $paragraph ) {
				continue;
			}

			// Un párrafo más largo que el objetivo se parte por frases.
			if ( mb_strlen( $paragraph ) > $target_chars * 1.5 ) {
				if ( '' !== $buffer ) {
					$chunks[] = $buffer;
					$buffer   = '';
				}
				foreach ( $this->split_sentences( $paragraph, $target_chars ) as $piece ) {
					$chunks[] = $piece;
				}
				continue;
			}

			if ( '' === $buffer ) {
				$buffer = $paragraph;
			} elseif ( mb_strlen( $buffer ) + mb_strlen( $paragraph ) + 1 <= $target_chars ) {
				$buffer .= "\n" . $paragraph;
			} else {
				$chunks[] = $buffer;
				$buffer   = $paragraph;
			}
		}

		if ( '' !== $buffer ) {
			$chunks[] = $buffer;
		}

		return array_values( array_filter( $chunks, static fn( $c ) => mb_strlen( $c ) >= 20 ) );
	}

	/** @return list<string> */
	private function split_sentences( string $text, int $target_chars ): array {
		$sentences = preg_split( '/(?<=[.!?¿?])\s+/u', $text ) ?: [ $text ];
		$out       = [];
		$buffer    = '';

		foreach ( $sentences as $sentence ) {
			if ( '' === $buffer ) {
				$buffer = $sentence;
			} elseif ( mb_strlen( $buffer ) + mb_strlen( $sentence ) + 1 <= $target_chars ) {
				$buffer .= ' ' . $sentence;
			} else {
				$out[]  = trim( $buffer );
				$buffer = $sentence;
			}
		}
		if ( '' !== trim( $buffer ) ) {
			$out[] = trim( $buffer );
		}
		return $out;
	}

	/**
	 * Extrae especificaciones escritas como «Etiqueta: valor».
	 *
	 * Patrón extremadamente común y que el extractor de atributos no ve: la
	 * tienda escribe la ficha técnica como una lista dentro de la descripción
	 * en lugar de usar atributos de WooCommerce.
	 *
	 *   Material: aleación de aluminio
	 *   Peso: aproximadamente 413 g
	 *   Circunferencia de la cabeza: 57-62 cm
	 *
	 * Sin esto la auditoría dice «falta el peso» en un producto que sí lo
	 * indica, que es el peor error posible: destruye la confianza en el
	 * informe entero en la primera fila que el comerciante comprueba.
	 *
	 * Importante: lo que sale de aquí NO es dato estructurado. Es texto con
	 * forma de tabla. La jerarquía de fuentes lo trata como nivel 4, igual
	 * que cualquier otra frase de la descripción.
	 *
	 * @param string $text Texto ya limpio.
	 * @return list<array{label:string,value:string,line:string}>
	 */
	public function extract_spec_lines( string $text ): array {
		if ( '' === trim( $text ) ) {
			return [];
		}

		$specs = [];
		$lines = preg_split( '/[\r\n]+/', $text ) ?: [];

		foreach ( $lines as $line ) {
			$line = trim( $line );

			// Una línea de especificación es corta. Un párrafo con dos puntos
			// en medio ("Importante: este producto…") no lo es.
			if ( '' === $line || mb_strlen( $line ) > 120 ) {
				continue;
			}

			// Separador: dos puntos, o los habituales en tablas pegadas.
			if ( ! preg_match( '/^([^:|]{2,45})\s*[:：]\s*(.+)$/u', $line, $m ) ) {
				continue;
			}

			$label = trim( $m[1], " \t-–—•*·" );
			$value = trim( $m[2] );

			// Una etiqueta real son pocas palabras. Más de seis es una frase
			// que casualmente llevaba dos puntos.
			$label_words = count( preg_split( '/\s+/u', $label ) ?: [] );

			if ( '' === $label || '' === $value || $label_words > 6 || mb_strlen( $value ) > 90 ) {
				continue;
			}

			// Descartar URLs y horas, que producen falsos pares.
			if ( preg_match( '#^(https?|www\.)#i', $value ) || preg_match( '/^\d{1,2}$/', $value ) ) {
				continue;
			}

			$specs[] = [
				'label' => $label,
				'value' => $value,
				'line'  => $line,
			];
		}

		return $specs;
	}

	/** Cuenta palabras de forma razonable en español e inglés. */
	public function word_count( string $text ): int {
		if ( '' === trim( $text ) ) {
			return 0;
		}
		return count( preg_split( '/\s+/u', trim( $text ) ) ?: [] );
	}
}
