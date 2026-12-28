<?php
/**
 * One refused bot on the tab "AI bots".
 *
 * Included from Page::view(), so every variable here is local to that method.
 * $view: line, early and proxy (all from Report::data()), now (Unix time).
 *
 * @package GenReady
 */

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- included inside Page::view(); these variables are local.

use GenReady\Bots\FixSteps;
use GenReady\Bots\Texts;

defined( 'ABSPATH' ) || exit;

$line   = $view['line'];
$label  = $line['label'];
$causes = array_slice( $line['by'], 0, 3 ); // Most refusals first. A log can name many rules.
$known  = Texts::names( $line );
$log    = Texts::from_log( $line, $view['early'] );
$proxy  = Texts::hiding_proxy( $line, $view['proxy'] );

/* translators: %s: name of a bot. */
$heading = sprintf( $line['later'] ? __( 'Your site tells %s to come back later', 'genready' ) : __( 'Your site refuses %s', 'genready' ), $label );
/* translators: %s: name of a bot. */
$on_purpose = sprintf( $line['later'] ? __( 'I send %s away on purpose', 'genready' ) : __( 'I block %s on purpose', 'genready' ), $label );
/* translators: %s: name of a bot. */
$done = sprintf( __( '%s is now in the list "You block these on purpose".', 'genready' ), $label );
?>
<div class="genready-bots__line">
	<h3><?php echo esc_html( $heading ); ?></h3>
	<?php if ( $line['could_be'] ) : ?>
		<p><?php echo esc_html( Texts::could_be( $line ) ); ?></p>
	<?php endif; ?>
	<?php if ( '' !== $known ) : ?>
		<p><?php echo esc_html( $known ); ?></p>
	<?php endif; ?>
	<p class="genready-bots__count"><?php echo esc_html( Texts::refusals( $line ) ); ?></p>
	<?php if ( $line['total'] > 0 ) : ?>
		<div class="genready-bots__share" aria-hidden="true"><span style="width: <?php echo esc_attr( (string) (int) round( 100 * $line['refused'] / $line['total'] ) ); ?>%"></span></div>
	<?php endif; ?>
	<?php if ( 0 === $line['read'] ) : ?>
		<?php /* translators: %s: name of a bot. */ ?>
		<p><?php echo esc_html( sprintf( __( 'We saw no visit where %s got a page.', 'genready' ), $label ) ); ?></p>
	<?php endif; ?>
	<?php if ( 1 === count( $line['by'] ) ) : ?>
		<p><?php esc_html_e( 'Refused by:', 'genready' ); ?> <?php echo esc_html( Texts::cause( $causes[0] ) ); ?></p>
	<?php else : ?>
		<p><?php esc_html_e( 'Refused by:', 'genready' ); ?></p>
		<ul class="genready-bots__list">
			<?php foreach ( $causes as $cause ) : ?>
				<li><?php echo esc_html( Texts::cause( $cause ) ); ?></li>
			<?php endforeach; ?>
			<?php if ( count( $line['by'] ) > count( $causes ) ) : ?>
				<?php $hidden = count( $line['by'] ) - count( $causes ); ?>
				<?php /* translators: %s: a number. */ ?>
				<li><?php echo esc_html( sprintf( _n( '%s more rule', '%s more rules', $hidden, 'genready' ), number_format_i18n( $hidden ) ) ); ?></li>
			<?php endif; ?>
		</ul>
	<?php endif; ?>
	<?php if ( $line['last_at'] > 0 ) : ?>
		<p><?php echo esc_html( Texts::last_refused( $line['last_at'], $view['now'] ) ); ?></p>
	<?php endif; ?>
	<?php foreach ( null === $proxy ? array() : Texts::hidden_rule( $line, $proxy ) as $text ) : ?>
		<p class="genready-bots__quiet"><?php echo esc_html( $text ); ?></p>
	<?php endforeach; ?>
	<?php if ( '' !== $log ) : ?>
		<p class="genready-bots__quiet"><?php echo esc_html( $log ); ?></p>
	<?php endif; ?>
	<div class="genready-bots__actions">
		<details class="genready-bots__fix">
			<?php /* translators: %s: what is wrong, for example "Your site refuses Googlebot". Only screen readers say it. */ ?>
			<summary><?php esc_html_e( 'How to fix', 'genready' ); ?><span class="screen-reader-text"> <?php echo esc_html( sprintf( __( '(%s)', 'genready' ), $heading ) ); ?></span></summary>
			<?php foreach ( $causes as $cause ) : ?>
				<?php if ( count( $causes ) > 1 ) : ?>
					<h4><?php echo esc_html( Texts::cause( $cause ) ); ?></h4>
				<?php endif; ?>
				<ol>
					<?php foreach ( FixSteps::steps( $cause['slug'], $cause['rule'], $line['later'], $cause['name'], $proxy['kind'] ?? '' ) as $step ) : ?>
						<li><?php echo esc_html( $step ); ?></li>
					<?php endforeach; ?>
				</ol>
			<?php endforeach; ?>
			<?php if ( $line['pages'] ) : ?>
				<h4><?php esc_html_e( 'Refused pages', 'genready' ); ?></h4>
				<p class="genready-bots__quiet"><?php esc_html_e( 'Text after a "?" is not shown here.', 'genready' ); ?></p>
				<ul class="genready-bots__list">
					<?php foreach ( $line['pages'] as $refused_page ) : ?>
						<li><code><?php echo esc_html( $refused_page ); ?></code></li>
					<?php endforeach; ?>
				</ul>
			<?php endif; ?>
		</details>
		<button type="button" class="button" data-genready-bots="purpose" data-genready-key="<?php echo esc_attr( $line['key'] ); ?>" data-genready-on="1" data-genready-done="<?php echo esc_attr( $done ); ?>"><?php echo esc_html( $on_purpose ); ?></button>
	</div>
</div>
