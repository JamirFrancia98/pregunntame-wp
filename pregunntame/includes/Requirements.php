<?php
/**
 * Comprobación de requisitos.
 *
 * Regla de diseño: el plugin NUNCA se activa a medias. Si falta algo, no
 * arranca nada y muestra un aviso que dice exactamente qué falta y qué hacer.
 * Un plugin que arranca con requisitos incompletos produce errores fatales
 * incomprensibles para el comerciante, que es la vía más rápida a una reseña
 * de una estrella.
 *
 * @package Pregunntame
 */

declare( strict_types = 1 );

namespace Pregunntame;

defined( 'ABSPATH' ) || exit;

final class Requirements {

	public const MIN_PHP = '8.0';
	public const MIN_WP  = '6.4';
	public const MIN_WC  = '8.2';

	/** @var list<string> */
	private array $errors = [];

	private bool $checked = false;

	public function met(): bool {
		$this->check();
		return [] === $this->errors;
	}

	/** @return list<string> */
	public function errors(): array {
		$this->check();
		return $this->errors;
	}

	private function check(): void {
		if ( $this->checked ) {
			return;
		}
		$this->checked = true;

		if ( version_compare( PHP_VERSION, self::MIN_PHP, '<' ) ) {
			$this->errors[] = sprintf(
				/* translators: 1: versión de PHP actual, 2: versión mínima requerida */
				__( 'Tu servidor usa PHP %1$s y PREGUNNTAME necesita PHP %2$s o superior. Pídele a tu proveedor de hosting que actualice la versión de PHP: es gratis y además hará tu tienda más rápida.', 'pregunntame' ),
				PHP_VERSION,
				self::MIN_PHP
			);
		}

		if ( version_compare( get_bloginfo( 'version' ), self::MIN_WP, '<' ) ) {
			$this->errors[] = sprintf(
				/* translators: 1: versión de WordPress actual, 2: versión mínima requerida */
				__( 'Tienes WordPress %1$s y PREGUNNTAME necesita la versión %2$s o superior. Actualiza WordPress desde Escritorio → Actualizaciones.', 'pregunntame' ),
				get_bloginfo( 'version' ),
				self::MIN_WP
			);
		}

		if ( ! class_exists( 'WooCommerce' ) ) {
			$this->errors[] = __( 'PREGUNNTAME necesita WooCommerce y no lo encuentro activo en este sitio. Instálalo y actívalo antes de continuar.', 'pregunntame' );
		} elseif ( defined( 'WC_VERSION' ) && version_compare( (string) WC_VERSION, self::MIN_WC, '<' ) ) {
			$this->errors[] = sprintf(
				/* translators: 1: versión de WooCommerce actual, 2: versión mínima requerida */
				__( 'Tienes WooCommerce %1$s y PREGUNNTAME necesita la versión %2$s o superior.', 'pregunntame' ),
				(string) WC_VERSION,
				self::MIN_WC
			);
		}

		foreach ( [ 'json', 'mbstring' ] as $ext ) {
			if ( ! extension_loaded( $ext ) ) {
				$this->errors[] = sprintf(
					/* translators: %s: nombre de la extensión de PHP */
					__( 'Falta la extensión de PHP «%s». Pídele a tu proveedor de hosting que la active.', 'pregunntame' ),
					$ext
				);
			}
		}
	}

	public function render_admin_notice(): void {
		add_action(
			'admin_notices',
			function (): void {
				if ( ! current_user_can( 'activate_plugins' ) ) {
					return;
				}
				echo '<div class="notice notice-error"><p><strong>PREGUNNTAME</strong></p><ul style="list-style:disc;margin-left:20px">';
				foreach ( $this->errors() as $error ) {
					echo '<li>' . esc_html( $error ) . '</li>';
				}
				echo '</ul></div>';
			}
		);
	}
}
