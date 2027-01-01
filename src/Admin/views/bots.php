<?php
/**
 * The tab "AI bots": which AI bots visit this site, which ones does it refuse, and what refuses them?
 *
 * Included from Page::view(), so every variable here is local to that method.
 * $view: data (Report::data()), now (Unix time).
 *
 * @package GenReady
 */

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- included inside Page::view(); these variables are local.

use GenReady\Admin\Page;
use GenReady\Bots\Texts;

defined( 'ABSPATH' ) || exit;

$data = $view['data'];

if ( ! $data['available'] ) :
	?>
	<section class="genready-card genready-bots" aria-labelledby="genready-bots-title">
		<h2 id="genready-bots-title"><?php esc_html_e( 'AI bots', 'genready' ); ?></h2>
		<p><?php esc_html_e( 'This check does not work on a multisite network yet.', 'genready' ); ?></p>
	</section>
	<?php
	return;
endif;

// When we could not read the switch, 'on' is false too.
$is_off = ! $data['on'] && ! in_array( 'check', $data['failed'], true );
$period = Texts::period( $data );
// Unless the check is off, these parts have their own place, see Texts::gaps() and Texts::limits().
$failed   = array_diff( $data['failed'], Texts::HIDING_PARTS, $is_off ? array() : array( 'caches' ) );
$problems = array(
	'no_table'    => __( 'The check is on, but it cannot save the counts: its table in your database is missing.', 'genready' ),
	'not_started' => __( 'The check is on, but WordPress does not start it, so nothing is counted now.', 'genready' ),
);
$visitors = '';
if ( Texts::has_visitors( $data ) ) {
	$visitors_view = array(
		'visitors' => $data['visitors'],
		'caches'   => $data['caches'],
		'now'      => $view['now'],
	);
	$visitors      = Page::view( 'bots-visitors', $visitors_view );
}
// A problem comes first, the list of visitors after it.
$is_trouble = $data['refused'] || in_array( true, array_column( $data['rules'], 'warn' ), true ) || '' !== $data['problem'] || $data['failed'];
?>
<div class="genready-bots" id="genready-bots">
	<div class="genready-result" data-genready-field="result" role="status" aria-live="polite" tabindex="-1"></div>
	<?php
	if ( $is_off ) {
		echo Page::view( 'bots-off', array() ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- the view escapes every value.
	}
	if ( ! $is_trouble ) {
		echo $visitors; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- the view escapes every value.
	}
	?>
	<section class="genready-card" aria-labelledby="genready-bots-title">
		<div class="genready-bots__head">
			<h2 id="genready-bots-title">
				<?php
				if ( $is_off ) {
					esc_html_e( 'What we can already see', 'genready' );
				} else {
					esc_html_e( 'Refusals', 'genready' );
				}
				?>
			</h2>
			<?php if ( '' !== $period ) : ?>
				<p class="genready-bots__period"><?php echo esc_html( $period ); ?></p>
			<?php endif; ?>
		</div>
		<?php if ( isset( $problems[ $data['problem'] ] ) ) : ?>
			<div class="genready-bots__notice">
				<p><strong><?php echo esc_html( $problems[ $data['problem'] ] ); ?></strong></p>
				<p><button type="button" class="button button-primary" data-genready-bots="on" data-genready-done="<?php esc_attr_e( 'The check is on.', 'genready' ); ?>"><?php esc_html_e( 'Try again', 'genready' ); ?></button></p>
			</div>
		<?php endif; ?>
		<?php if ( $failed ) : ?>
			<div class="genready-bots__notice">
				<?php foreach ( $failed as $part ) : ?>
					<p><strong><?php echo esc_html( Texts::failed( $part ) ); ?></strong></p>
				<?php endforeach; ?>
				<p><?php esc_html_e( 'Load this page again. If the message stays, ask your host to look for PHP errors at this time.', 'genready' ); ?></p>
			</div>
		<?php endif; ?>
		<?php
		foreach ( $data['refused'] as $line ) {
			$line_view = array(
				'line'  => $line,
				'early' => $data['early'],
				'proxy' => $data['proxy'],
				'now'   => $view['now'],
			);
			echo Page::view( 'bots-line', $line_view ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- the view escapes every value.
		}
		echo Page::view( 'bots-rules', array( 'rules' => $data['rules'] ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- the view escapes every value.
		echo Page::view( 'bots-groups', array( 'data' => $data ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- the view escapes every value.
		?>
	</section>
	<?php
	if ( $is_trouble ) {
		echo $visitors; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- the view escapes every value.
	}
	?>
	<?php if ( ! $is_off ) : ?>
		<details class="genready-card genready-bots__limits">
			<summary><?php esc_html_e( 'What this check cannot see', 'genready' ); ?></summary>
			<ul class="genready-bots__list">
				<?php foreach ( Texts::limits( $data ) as $limit ) : ?>
					<li><?php echo esc_html( $limit ); ?></li>
				<?php endforeach; ?>
			</ul>
			<p>
				<?php esc_html_e( 'A GenReady scan opens your site from outside, so it can find some of these refusals.', 'genready' ); ?>
				<a href="<?php echo esc_url( admin_url( 'options-general.php?page=' . Page::SLUG ) ); ?>"><?php esc_html_e( 'Scan a page', 'genready' ); ?></a>
			</p>
		</details>
	<?php endif; ?>
	<?php if ( $data['on'] ) : ?>
		<div class="genready-bots__off">
			<button type="button" class="button" data-genready-bots="ask" aria-expanded="false" aria-controls="genready-bots-confirm"><?php esc_html_e( 'Turn off', 'genready' ); ?></button>
			<div class="genready-bots__confirm" id="genready-bots-confirm" role="group" aria-labelledby="genready-bots-question" tabindex="-1" hidden>
				<p id="genready-bots-question"><strong><?php esc_html_e( 'Turn off this check?', 'genready' ); ?></strong> <?php esc_html_e( 'GenReady stops counting and deletes all counts. You cannot get them back.', 'genready' ); ?></p>
				<p class="genready-bots__actions">
					<button type="button" class="button button-primary" data-genready-bots="off" data-genready-done="<?php esc_attr_e( 'The check is off and the counts are deleted.', 'genready' ); ?>"><?php esc_html_e( 'Turn off and delete the counts', 'genready' ); ?></button>
					<button type="button" class="button" data-genready-bots="cancel"><?php esc_html_e( 'Cancel', 'genready' ); ?></button>
				</p>
			</div>
		</div>
	<?php endif; ?>
</div>
