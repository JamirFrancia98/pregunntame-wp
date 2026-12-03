<?php
/**
 * Pantalla de huecos de contenido.
 *
 * @package Pregunntame
 *
 * @var array<string,mixed> $summary
 */

defined( 'ABSPATH' ) || exit;
?>
<div class="wrap pgn-wrap">
	<div class="pgn-header">
		<h1><?php esc_html_e( 'Huecos de contenido', 'pregunntame' ); ?></h1>
		<p class="pgn-tagline">
			<?php esc_html_e( 'Información que tus compradores esperan encontrar y que tus fichas no dan.', 'pregunntame' ); ?>
		</p>
	</div>

	<?php if ( 0 === (int) ( $summary['analyzed'] ?? 0 ) ) : ?>
		<div class="pgn-card">
			<p><?php esc_html_e( 'Todavía no he analizado tu catálogo.', 'pregunntame' ); ?></p>
			<a class="button button-primary" href="<?php echo esc_url( admin_url( 'admin.php?page=pregunntame' ) ); ?>">
				<?php esc_html_e( 'Analizar ahora', 'pregunntame' ); ?>
			</a>
		</div>
	<?php else : ?>
		<?php require __DIR__ . '/partial-summary.php'; ?>
	<?php endif; ?>
</div>
