<?php
/**
 * Registro mínimo.
 *
 * Usa el logger de WooCommerce cuando está disponible para que el
 * comerciante pueda leer los registros desde WooCommerce → Estado →
 * Registros, sin tocar archivos por FTP.
 *
 * @package Pregunntame
 */

declare( strict_types = 1 );

namespace Pregunntame\Support;

defined( 'ABSPATH' ) || exit;

final class Logger {

	private const SOURCE = 'pregunntame';

	public static function debug( string $message, array $context = [] ): void {
		self::log( 'debug', $message, $context );
	}

	public static function info( string $message, array $context = [] ): void {
		self::log( 'info', $message, $context );
	}

	public static function warning( string $message, array $context = [] ): void {
		self::log( 'warning', $message, $context );
	}

	public static function error( string $message, array $context = [] ): void {
		self::log( 'error', $message, $context );
	}

	private static function log( string $level, string $message, array $context ): void {
		if ( 'debug' === $level && ! ( defined( 'WP_DEBUG' ) && WP_DEBUG ) ) {
			return;
		}

		if ( [] !== $context ) {
			$message .= ' ' . (string) wp_json_encode( $context );
		}

		if ( function_exists( 'wc_get_logger' ) ) {
			wc_get_logger()->log( $level, $message, [ 'source' => self::SOURCE ] );
			return;
		}

		if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
			error_log( '[' . self::SOURCE . '][' . $level . '] ' . $message );
		}
	}
}
