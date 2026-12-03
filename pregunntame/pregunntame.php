<?php
/**
 * Plugin Name:       PREGUNNTAME
 * Plugin URI:        https://pregunntame.com
 * Description:       Descubre qué pregunta tu cliente antes de comprar y qué información le falta a tus fichas de producto.
 * Version:           0.2.0-dev
 * Requires at least: 6.4
 * Requires PHP:      8.0
 * Requires Plugins:  woocommerce
 * Author:            PREGUNNTAME
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       pregunntame
 * Domain Path:       /languages
 *
 * WC requires at least: 8.2
 * WC tested up to:      10.0
 *
 * @package Pregunntame
 */

declare( strict_types = 1 );

namespace Pregunntame;

defined( 'ABSPATH' ) || exit;

const VERSION     = '0.2.0-dev';
const PLUGIN_FILE = __FILE__;
const DB_VERSION  = 1;

define( 'PREGUNNTAME_PATH', plugin_dir_path( __FILE__ ) );
define( 'PREGUNNTAME_URL', plugin_dir_url( __FILE__ ) );

require_once PREGUNNTAME_PATH . 'includes/Support/Autoloader.php';
Support\Autoloader::register( __NAMESPACE__, PREGUNNTAME_PATH . 'includes' );

/**
 * Declaración de compatibilidad con funcionalidades de WooCommerce.
 *
 * HPOS (custom_order_tables) es el almacenamiento por defecto en instalaciones
 * nuevas desde WooCommerce 8.2. Sin esta declaración WooCommerce marca el plugin
 * como incompatible y puede impedir activar HPOS en la tienda.
 *
 * Se engancha a 'before_woocommerce_init' porque FeaturesUtil solo existe a
 * partir de ese punto del arranque.
 */
add_action(
	'before_woocommerce_init',
	static function (): void {
		if ( ! class_exists( \Automattic\WooCommerce\Utilities\FeaturesUtil::class ) ) {
			return;
		}
		\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', PLUGIN_FILE, true );
		\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'cart_checkout_blocks', PLUGIN_FILE, true );
		\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'product_block_editor', PLUGIN_FILE, true );
	}
);

register_activation_hook( __FILE__, [ Install::class, 'activate' ] );
register_deactivation_hook( __FILE__, [ Install::class, 'deactivate' ] );

/**
 * Arranque.
 *
 * Se difiere a 'plugins_loaded' con prioridad tardía para que WooCommerce ya
 * esté cargado y podamos comprobar requisitos contra su versión real.
 */
add_action(
	'plugins_loaded',
	static function (): void {
		$requirements = new Requirements();

		if ( ! $requirements->met() ) {
			$requirements->render_admin_notice();
			return;
		}

		Plugin::instance()->boot();
	},
	20
);
