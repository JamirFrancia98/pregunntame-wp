<?php
/**
 * Arranque y cableado de hooks.
 *
 * @package Pregunntame
 */

declare( strict_types = 1 );

namespace Pregunntame;

use Pregunntame\Admin\Ajax;
use Pregunntame\Admin\Menu;
use Pregunntame\Audit\AuditRunner;
use Pregunntame\Audit\GapStore;
use Pregunntame\Catalog\DocStore;

defined( 'ABSPATH' ) || exit;

final class Plugin {

	private static ?self $instance = null;

	private AuditRunner $runner;

	/** Productos marcados para reanálisis en esta petición. @var array<int,true> */
	private array $dirty = [];

	private function __construct() {
		$this->runner = new AuditRunner();
	}

	public static function instance(): self {
		return self::$instance ??= new self();
	}

	public function boot(): void {
		Install::migrate();

		load_plugin_textdomain( 'pregunntame', false, dirname( plugin_basename( PLUGIN_FILE ) ) . '/languages' );

		if ( is_admin() ) {
			( new Menu( $this->runner ) )->register();
			( new Ajax( $this->runner ) )->register();
		}

		$this->register_sync_hooks();
		$this->register_privacy_hooks();
	}

	/**
	 * Sincronización incremental.
	 *
	 * Empuje por hooks, nunca sondeo por WP-Cron: en tiendas de poco tráfico
	 * WP-Cron no se dispara y el catálogo se quedaría desactualizado sin que
	 * nadie se enterase. El reanálisis se difiere a 'shutdown' para no
	 * añadir trabajo a la petición que el comerciante está esperando.
	 */
	private function register_sync_hooks(): void {
		$mark = function ( $product_id ): void {
			$product_id = (int) ( is_object( $product_id ) && method_exists( $product_id, 'get_id' )
				? $product_id->get_id()
				: $product_id );

			if ( $product_id > 0 ) {
				$this->dirty[ $product_id ] = true;
			}
		};

		add_action( 'woocommerce_update_product', $mark, 10, 1 );
		add_action( 'woocommerce_new_product', $mark, 10, 1 );

		// Una variación que cambia afecta a los ejes de variación del padre.
		add_action(
			'woocommerce_update_product_variation',
			function ( $variation_id ): void {
				$parent = (int) wp_get_post_parent_id( (int) $variation_id );
				if ( $parent > 0 ) {
					$this->dirty[ $parent ] = true;
				}
			},
			10,
			1
		);

		// Una reseña nueva o moderada cambia el resumen de opiniones.
		add_action(
			'comment_post',
			function ( $comment_id, $approved, $comment_data ): void {
				if ( 'review' !== ( $comment_data['comment_type'] ?? '' ) ) {
					return;
				}
				$post_id = (int) ( $comment_data['comment_post_ID'] ?? 0 );
				if ( $post_id > 0 && 'product' === get_post_type( $post_id ) ) {
					$this->dirty[ $post_id ] = true;
				}
			},
			10,
			3
		);

		add_action(
			'before_delete_post',
			function ( $post_id ): void {
				if ( 'product' !== get_post_type( (int) $post_id ) ) {
					return;
				}
				( new DocStore() )->delete( (int) $post_id );
				( new GapStore() )->delete_for_product( (int) $post_id );
			},
			10,
			1
		);

		add_action( 'shutdown', [ $this, 'flush_dirty' ] );
	}

	/**
	 * Reanaliza los productos marcados al final de la petición.
	 *
	 * Tope de 20 por petición: si alguien importa 5.000 productos de golpe,
	 * reanalizarlos todos aquí tumbaría la importación. El resto se recoge en
	 * el siguiente escaneo completo.
	 */
	public function flush_dirty(): void {
		if ( [] === $this->dirty ) {
			return;
		}

		$ids         = array_slice( array_keys( $this->dirty ), 0, 20 );
		$this->dirty = [];

		foreach ( $ids as $product_id ) {
			try {
				$this->runner->audit_one( $product_id );
			} catch ( \Throwable $e ) {
				Support\Logger::error(
					'Fallo al reanalizar un producto tras un cambio.',
					[
						'product_id' => $product_id,
						'error'      => $e->getMessage(),
					]
				);
			}
		}
	}

	/**
	 * Integración con las herramientas nativas de privacidad de WordPress.
	 *
	 * En esta fase el plugin no guarda ningún dato personal: solo documentos
	 * de producto y carencias de contenido. El exportador se declara de todos
	 * modos para que el comerciante vea en su panel de privacidad que
	 * PREGUNNTAME está contemplado, y para tener el cableado listo cuando
	 * lleguen las conversaciones.
	 */
	private function register_privacy_hooks(): void {
		add_filter(
			'wp_privacy_personal_data_exporters',
			static function ( array $exporters ): array {
				$exporters['pregunntame'] = [
					'exporter_friendly_name' => __( 'PREGUNNTAME', 'pregunntame' ),
					'callback'               => static fn( string $email, int $page = 1 ): array => [
						'data' => [],
						'done' => true,
					],
				];
				return $exporters;
			}
		);

		add_filter(
			'wp_privacy_personal_data_erasers',
			static function ( array $erasers ): array {
				$erasers['pregunntame'] = [
					'eraser_friendly_name' => __( 'PREGUNNTAME', 'pregunntame' ),
					'callback'             => static fn( string $email, int $page = 1 ): array => [
						'items_removed'  => false,
						'items_retained' => false,
						'messages'       => [],
						'done'           => true,
					],
				];
				return $erasers;
			}
		);
	}

	public function runner(): AuditRunner {
		return $this->runner;
	}
}
