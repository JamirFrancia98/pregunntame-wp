<?php
/**
 * Autoloader PSR-4 propio.
 *
 * No usamos Composer en el paquete distribuido a propósito: el autoloader de
 * Composer carga las clases de la PRIMERA copia de una librería que se registre,
 * así que dos plugins con versiones distintas de la misma dependencia rompen el
 * sitio. Es un problema real y frecuente en WordPress. Sin dependencias externas
 * el problema desaparece.
 *
 * @package Pregunntame
 */

declare( strict_types = 1 );

namespace Pregunntame\Support;

defined( 'ABSPATH' ) || exit;

final class Autoloader {

	/**
	 * Registra el autoloader para un prefijo de namespace.
	 *
	 * @param string $prefix  Prefijo de namespace, p. ej. "Pregunntame".
	 * @param string $base_dir Directorio base que lo contiene.
	 */
	public static function register( string $prefix, string $base_dir ): void {
		$prefix   = trim( $prefix, '\\' ) . '\\';
		$base_dir = rtrim( $base_dir, '/\\' ) . '/';

		spl_autoload_register(
			static function ( string $class ) use ( $prefix, $base_dir ): void {
				if ( 0 !== strncmp( $prefix, $class, strlen( $prefix ) ) ) {
					return;
				}

				$relative = substr( $class, strlen( $prefix ) );
				$path     = $base_dir . str_replace( '\\', '/', $relative ) . '.php';

				// Defensa contra traversal: la ruta resuelta debe quedar dentro
				// de base_dir. Nunca debería fallar, pero el coste es cero.
				$real_base = realpath( $base_dir );
				$real_path = realpath( $path );

				if ( false === $real_base || false === $real_path ) {
					return;
				}
				if ( 0 !== strncmp( $real_base, $real_path, strlen( $real_base ) ) ) {
					return;
				}

				require_once $real_path;
			}
		);
	}
}
