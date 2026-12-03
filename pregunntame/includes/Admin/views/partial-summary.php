<?php
/**
 * Resumen de la auditoría.
 *
 * @package Pregunntame
 *
 * @var array<string,mixed> $summary
 */

defined( 'ABSPATH' ) || exit;

$analyzed  = (int) ( $summary['analyzed'] ?? 0 );
$avg_score = (int) ( $summary['avg_score'] ?? 0 );
$open_gaps = (int) ( $summary['open_gaps'] ?? 0 );
$ranking   = (array) ( $summary['ranking'] ?? [] );
$worst     = (array) ( $summary['worst'] ?? [] );

$severity_labels = [
	3 => __( 'Crítico', 'pregunntame' ),
	2 => __( 'Alto', 'pregunntame' ),
	1 => __( 'Medio', 'pregunntame' ),
	0 => __( 'Bajo', 'pregunntame' ),
];
?>

<div class="pgn-stats">
	<div class="pgn-stat">
		<span class="pgn-stat__value"><?php echo esc_html( number_format_i18n( $analyzed ) ); ?></span>
		<span class="pgn-stat__label"><?php esc_html_e( 'productos analizados', 'pregunntame' ); ?></span>
	</div>
	<div class="pgn-stat pgn-stat--score pgn-score-<?php echo esc_attr( $avg_score >= 70 ? 'good' : ( $avg_score >= 45 ? 'mid' : 'bad' ) ); ?>">
		<span class="pgn-stat__value"><?php echo esc_html( (string) $avg_score ); ?><small>/100</small></span>
		<span class="pgn-stat__label"><?php esc_html_e( 'completitud media de tus fichas', 'pregunntame' ); ?></span>
	</div>
	<div class="pgn-stat">
		<span class="pgn-stat__value"><?php echo esc_html( number_format_i18n( $open_gaps ) ); ?></span>
		<span class="pgn-stat__label"><?php esc_html_e( 'carencias detectadas', 'pregunntame' ); ?></span>
	</div>
</div>

<?php if ( [] !== $ranking ) : ?>
<div class="pgn-card">
	<h2><?php esc_html_e( 'Lo que falta en tus fichas, por impacto', 'pregunntame' ); ?></h2>
	<p class="pgn-muted">
		<?php
		esc_html_e(
			'Ordenado por cuánto te cuesta: la importancia del dato multiplicada por el número de productos a los que les falta.',
			'pregunntame'
		);
		?>
	</p>

	<table class="widefat striped pgn-table">
		<thead>
			<tr>
				<th><?php esc_html_e( 'Información que falta', 'pregunntame' ); ?></th>
				<th><?php esc_html_e( 'La duda del comprador', 'pregunntame' ); ?></th>
				<th class="pgn-num"><?php esc_html_e( 'Productos', 'pregunntame' ); ?></th>
				<th><?php esc_html_e( 'Prioridad', 'pregunntame' ); ?></th>
				<th></th>
			</tr>
		</thead>
		<tbody>
		<?php foreach ( $ranking as $row ) : ?>
			<?php $severity = (int) ( $row['severity'] ?? 0 ); ?>
			<tr>
				<td>
					<strong><?php echo esc_html( (string) $row['label'] ); ?></strong>
					<?php if ( ! empty( $row['risk'] ) ) : ?>
						<span class="pgn-pill pgn-pill--risk" title="<?php esc_attr_e( 'Afirmación de riesgo: el asistente solo podrá confirmarla si existe como atributo estructurado.', 'pregunntame' ); ?>">
							<?php esc_html_e( 'dato sensible', 'pregunntame' ); ?>
						</span>
					<?php endif; ?>
					<?php if ( ! empty( $row['weak'] ) ) : ?>
						<span class="pgn-pill pgn-pill--weak">
							<?php
							printf(
								/* translators: %s: número de productos */
								esc_html__( 'en %s solo está en el texto', 'pregunntame' ),
								esc_html( number_format_i18n( (int) $row['weak'] ) )
							);
							?>
						</span>
					<?php endif; ?>
					<?php if ( ! empty( $row['explain'] ) ) : ?>
						<p class="pgn-muted pgn-small"><?php echo esc_html( (string) $row['explain'] ); ?></p>
					<?php endif; ?>
				</td>
				<td class="pgn-question">
					<?php echo $row['question'] ? '«' . esc_html( (string) $row['question'] ) . '»' : '—'; ?>
				</td>
				<td class="pgn-num"><?php echo esc_html( number_format_i18n( (int) $row['products'] ) ); ?></td>
				<td>
					<span class="pgn-sev pgn-sev--<?php echo esc_attr( (string) $severity ); ?>">
						<?php echo esc_html( $severity_labels[ $severity ] ?? '' ); ?>
					</span>
				</td>
				<td>
					<button type="button" class="button button-small pgn-show-products" data-gap="<?php echo esc_attr( (string) $row['gap_key'] ); ?>">
						<?php esc_html_e( 'Ver productos', 'pregunntame' ); ?>
					</button>
				</td>
			</tr>
			<tr class="pgn-products-row" data-gap-row="<?php echo esc_attr( (string) $row['gap_key'] ); ?>" hidden>
				<td colspan="5"><div class="pgn-products"></div></td>
			</tr>
		<?php endforeach; ?>
		</tbody>
	</table>
</div>
<?php endif; ?>

<?php if ( [] !== $worst ) : ?>
<div class="pgn-card">
	<h2><?php esc_html_e( 'Tus fichas más incompletas', 'pregunntame' ); ?></h2>
	<table class="widefat striped pgn-table">
		<thead>
			<tr>
				<th><?php esc_html_e( 'Producto', 'pregunntame' ); ?></th>
				<th class="pgn-num"><?php esc_html_e( 'Completitud', 'pregunntame' ); ?></th>
				<th class="pgn-num"><?php esc_html_e( 'Datos presentes', 'pregunntame' ); ?></th>
				<th class="pgn-num"><?php esc_html_e( 'Carencias', 'pregunntame' ); ?></th>
				<th></th>
			</tr>
		</thead>
		<tbody>
		<?php foreach ( $worst as $row ) : ?>
			<tr>
				<td><?php echo esc_html( (string) ( $row['name'] ?: __( '(sin título)', 'pregunntame' ) ) ); ?></td>
				<td class="pgn-num"><?php echo esc_html( (string) (int) $row['audit_score'] ); ?></td>
				<td class="pgn-num"><?php echo esc_html( (string) (int) $row['fact_count'] ); ?></td>
				<td class="pgn-num"><?php echo esc_html( (string) (int) $row['gap_count'] ); ?></td>
				<td>
					<?php if ( ! empty( $row['edit'] ) ) : ?>
						<a class="button button-small" href="<?php echo esc_url( (string) $row['edit'] ); ?>">
							<?php esc_html_e( 'Editar', 'pregunntame' ); ?>
						</a>
					<?php endif; ?>
				</td>
			</tr>
		<?php endforeach; ?>
		</tbody>
	</table>
</div>
<?php endif; ?>

<div class="pgn-card pgn-card--next">
	<h2><?php esc_html_e( 'Esto es solo la mitad del problema', 'pregunntame' ); ?></h2>
	<p>
		<?php
		esc_html_e(
			'Lo que acabas de ver son carencias deducidas de lo que suele importar en tus categorías. Es útil, pero son hipótesis.',
			'pregunntame'
		);
		?>
	</p>
	<p>
		<?php
		esc_html_e(
			'Lo que de verdad cambia las decisiones es saber qué preguntan tus visitantes reales, cuántos se van sin comprar después de preguntarlo, y si arreglar la ficha mejora el añadir al carrito. Eso llega con el asistente conversacional.',
			'pregunntame'
		);
		?>
	</p>
</div>
