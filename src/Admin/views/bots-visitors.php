<?php
/**
 * The bots that visited the site, on the tab "AI bots".
 *
 * Included from Page::view(), so every variable here is local to that method.
 * $view: visitors and caches (both from Report::data()), now (Unix time).
 *
 * @package GenReady
 */

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- included inside Page::view(); these variables are local.

use GenReady\Bots\Texts;

defined( 'ABSPATH' ) || exit;

$visitors = $view['visitors'];
$titles   = array(
	'answers'  => __( 'Answers a user now', 'genready' ),
	'search'   => __( 'AI search', 'genready' ),
	'training' => __( 'Training', 'genready' ),
	'engines'  => __( 'Google and Bing', 'genready' ),
);
$others   = array(); // Each: title, items (texts), note.
if ( $visitors['none'] ) {
	$others[] = array( __( 'No confirmed visit yet', 'genready' ), array( wp_sprintf( '%l', $visitors['none'] ) ), '' );
}
if ( $visitors['logged'] ) {
	$others[] = array( __( 'Only refused visits', 'genready' ), array( wp_sprintf( '%l', $visitors['logged'] ) ), __( 'They are in the log of your firewall. See the refusals on this page.', 'genready' ) );
}
if ( $visitors['maybe'] ) {
	$others[] = array( __( 'Perhaps refused', 'genready' ), array( wp_sprintf( '%l', $visitors['maybe'] ) ), __( 'The log of your firewall does not say which bot it was.', 'genready' ) );
}
if ( $visitors['not_confirmed'] ) {
	$items = array();
	foreach ( $visitors['not_confirmed'] as $row ) {
		/* translators: 1: name of a bot, 2: a number. */
		$items[] = sprintf( _n( '%1$s: %2$s visit', '%1$s: %2$s visits', $row['visits'], 'genready' ), $row['label'], number_format_i18n( $row['visits'] ) );
	}
	$others[] = array( __( 'Not confirmed', 'genready' ), $items, __( 'These companies do not publish the addresses of their bots, so we cannot tell a real visit from a false one.', 'genready' ) );
}
?>
<section class="genready-card genready-bots__visitors" aria-labelledby="genready-bots-visitors">
	<div class="genready-bots__head">
		<h2 id="genready-bots-visitors"><?php esc_html_e( 'AI bots that visited your site', 'genready' ); ?></h2>
		<p class="genready-bots__period"><?php echo esc_html( Texts::visit_period( $visitors['since'] ) ); ?></p>
	</div>
	<p><?php echo esc_html( Texts::cache_note( $view['caches'] ) ); ?></p>
	<?php foreach ( $visitors['groups'] as $group => $rows ) : ?>
		<h3><?php echo esc_html( $titles[ $group ] ); ?></h3>
		<ul class="genready-bots__visitor-list">
			<?php foreach ( $rows as $row ) : ?>
				<li class="genready-bots__visitor">
					<div class="genready-bots__name">
						<strong><?php echo esc_html( $row['label'] ); ?></strong>
						<?php if ( false === stripos( $row['label'], $row['bot'] ) ) : ?>
							<code><?php echo esc_html( $row['bot'] ); ?></code>
						<?php endif; ?>
					</div>
					<p><?php echo esc_html( Texts::last_visit( $row['last_at'], $view['now'] ) ); ?></p>
					<p><?php echo esc_html( Texts::visits_seen( $row['visits'] ) ); ?></p>
					<div class="genready-bots__days" aria-hidden="true">
						<?php
						$most = max( 1, (int) max( $row['days'] ) );
						foreach ( $row['days'] as $visits ) {
							if ( null === $visits ) {
								echo '<span class="is-unknown"></span>';
							} elseif ( 0 === $visits ) {
								echo '<span></span>';
							} else {
								// A day with one visit of a thousand must still show.
								echo '<span style="height: ' . esc_attr( (string) max( 8, (int) round( 100 * $visits / $most ) ) ) . '%"></span>';
							}
						}
						?>
					</div>
					<p class="screen-reader-text"><?php echo esc_html( Texts::days_seen( $row['days'] ) ); ?></p>
					<?php if ( $row['in_log'] ) : ?>
						<p class="genready-bots__quiet genready-bots__in-log"><?php esc_html_e( 'The log of your firewall can have refusals of this bot that are not in these numbers.', 'genready' ); ?></p>
					<?php endif; ?>
					<?php if ( $row['has_pages'] ) : ?>
						<details class="genready-bots__pages" data-genready-pages="<?php echo esc_attr( $row['bot'] ); ?>">
							<?php /* translators: %s: name of a bot. Only screen readers say it, after "Pages". */ ?>
							<summary><?php esc_html_e( 'Pages', 'genready' ); ?><span class="screen-reader-text"> <?php echo esc_html( sprintf( __( 'that %s opened', 'genready' ), $row['label'] ) ); ?></span></summary>
							<div data-genready-field="pages" aria-live="polite"></div>
						</details>
					<?php endif; ?>
				</li>
			<?php endforeach; ?>
		</ul>
	<?php endforeach; ?>
	<?php if ( $visitors['groups'] ) : ?>
		<p><?php esc_html_e( 'A day without a bar does not prove that the bot stayed away.', 'genready' ); ?></p>
	<?php endif; ?>
	<?php if ( $others ) : ?>
		<dl class="genready-bots__facts">
			<?php foreach ( $others as $other ) : ?>
				<div>
					<dt><?php echo esc_html( $other[0] ); ?></dt>
					<dd>
						<?php foreach ( $other[1] as $item ) : ?>
							<p><?php echo esc_html( $item ); ?></p>
						<?php endforeach; ?>
						<?php if ( '' !== $other[2] ) : ?>
							<p class="genready-bots__quiet"><?php echo esc_html( $other[2] ); ?></p>
						<?php endif; ?>
					</dd>
				</div>
			<?php endforeach; ?>
		</dl>
	<?php endif; ?>
</section>
