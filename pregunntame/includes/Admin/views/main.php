<?php
/**
 * Pantalla principal: bienvenida, escaneo y resultado.
 *
 * El objetivo de esta pantalla es entregar valor ANTES de pedir nada: ni
 * cuenta, ni tarjeta, ni clave de API. Si el comerciante no ve algo útil en
 * los primeros tres minutos, desinstala.
 *
 * @package Pregunntame
 *
 * @var bool                      $has_run
 * @var array<string,mixed>|null  $summary
 * @var array<string,mixed>|null  $last_job
 */

defined( 'ABSPATH' ) || exit;

$resume_job = ( null !== $last_job && 'running' === $last_job['status'] ) ? (int) $last_job['id'] : 0;
?>
<div class="wrap pgn-wrap">

	<div class="pgn-header">
		<h1>PREGUNNTAME</h1>
		<p class="pgn-tagline">
			<?php esc_html_e( 'Descubre qué pregunta tu cliente justo antes de no comprar.', 'pregunntame' ); ?>
		</p>
	</div>

	<?php if ( ! $has_run ) : ?>

		<div class="pgn-card pgn-card--intro" id="pgn-intro">
			<h2><?php esc_html_e( 'Vamos a mirar tus fichas de producto', 'pregunntame' ); ?></h2>
			<p>
				<?php
				esc_html_e(
					'Voy a revisar tu catálogo y a decirte qué información falta en las fichas: los datos que tus compradores buscan antes de decidirse y que hoy no encuentran.',
					'pregunntame'
				);
				?>
			</p>
			<p class="pgn-muted">
				<?php
				esc_html_e(
					'El análisis es local: no se envía nada fuera de tu servidor, no hace falta cuenta ni tarjeta, y no usa inteligencia artificial.',
					'pregunntame'
				);
				?>
			</p>
			<button type="button" class="button button-primary button-hero" id="pgn-start">
				<?php esc_html_e( 'Analizar mi catálogo', 'pregunntame' ); ?>
			</button>
		</div>

	<?php endif; ?>

	<div class="pgn-card pgn-card--progress" id="pgn-progress" hidden>
		<h2 id="pgn-progress-title"><?php esc_html_e( 'Analizando tu catálogo…', 'pregunntame' ); ?></h2>
		<div class="pgn-bar"><div class="pgn-bar__fill" id="pgn-bar-fill" style="width:0%"></div></div>
		<p class="pgn-muted" id="pgn-progress-text">&nbsp;</p>
		<p class="pgn-muted pgn-small">
			<?php esc_html_e( 'Puedes seguir trabajando en otra pestaña, pero no cierres esta: si la cierras, el análisis se detiene y continúa donde lo dejó cuando vuelvas.', 'pregunntame' ); ?>
		</p>
	</div>

	<div id="pgn-results" <?php echo $has_run ? '' : 'hidden'; ?>>
		<?php if ( null !== $summary ) : ?>
			<?php require __DIR__ . '/partial-summary.php'; ?>
		<?php endif; ?>
	</div>

	<?php if ( $resume_job > 0 ) : ?>
		<div class="notice notice-info">
			<p>
				<?php esc_html_e( 'Hay un análisis a medias. Puedes reanudarlo desde donde se quedó.', 'pregunntame' ); ?>
				<button type="button" class="button" id="pgn-resume" data-job="<?php echo esc_attr( (string) $resume_job ); ?>">
					<?php esc_html_e( 'Reanudar', 'pregunntame' ); ?>
				</button>
			</p>
		</div>
	<?php endif; ?>

	<?php if ( $has_run ) : ?>
		<p class="pgn-rescan">
			<button type="button" class="button" id="pgn-rescan">
				<?php esc_html_e( 'Volver a analizar el catálogo', 'pregunntame' ); ?>
			</button>
		</p>
	<?php endif; ?>

</div>
