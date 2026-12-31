<?php
/**
 * The bots without a warning on the tab "AI bots", and what can hide a refusal.
 *
 * Included from Page::view(), so every variable here is local to that method.
 * $view: data (Report::data()).
 *
 * @package GenReady
 */

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- included inside Page::view(); these variables are local.

use GenReady\Bots\FixSteps;
use GenReady\Bots\Report;
use GenReady\Bots\Texts;

defined( 'ABSPATH' ) || exit;

$data      = $view['data'];
$gaps      = Texts::gaps( $data );
$proxies   = array_filter(
	$data['proxy'],
	function ( $proxy ) {
		return ! $proxy['counted'];
	}
);
$has_lines = $data['refused'] || $data['training'] || $data['on_purpose'];
// Without the counts we do not know if a bot came.
$is_counted = $data['on'] && '' === $data['problem'] && ! array_intersect( array( 'counts', 'lines' ), $data['failed'] );
$is_unseen  = $is_counted && 0 === $data['visits'] && ! $has_lines;
$is_unsure  = $is_unseen && $data['unconfirmed'] > 0; // Bots can come while the site hides their address.
$is_empty   = $is_unseen && ! $is_unsure;
// The list of visitors covers more days than these groups, so it can show bots that did not come this week.
$has_list = Texts::has_visitors( $data );
$came     = $has_list && $data['visitors']['groups'];
$groups   = array(); // Each: title, items (texts), note, and undo (a line for each item).

if ( $data['server_errors'] ) {
	$items = array();
	foreach ( $data['server_errors'] as $row ) {
		/* translators: 1: name of a bot, 2: a number. */
		$items[] = sprintf( _n( '%1$s: %2$s visit', '%1$s: %2$s visits', $row['count'], 'genready' ), $row['label'], number_format_i18n( $row['count'] ) );
	}
	$groups[] = array( __( 'Server errors', 'genready' ), $items, __( 'We do not know what sent these errors. A security plugin can send one too, so this can be a refusal.', 'genready' ) );
}
if ( $data['on_purpose'] ) {
	$groups[] = array( __( 'You block these on purpose', 'genready' ), array_map( array( Texts::class, 'quiet_line' ), $data['on_purpose'] ), '', $data['on_purpose'] );
}
if ( $data['training'] ) {
	$groups[] = array( __( 'Refused, training bots', 'genready' ), array_map( array( Texts::class, 'quiet_line' ), $data['training'] ), __( 'These bots collect text to train AI models. Many owners block them on purpose, so this is no warning.', 'genready' ) );
}
$unsure = array_diff( $data['unsure'], ...array_merge( array( array() ), array_column( $data['refused'], 'could_be' ), array_column( $data['training'], 'could_be' ), array_column( $data['on_purpose'], 'could_be' ) ) );
if ( $unsure ) {
	$groups[] = array( __( 'Not sure', 'genready' ), array( wp_sprintf( '%l', array_values( $unsure ) ) ), __( 'The log of All-In-One Security has refusals of the companies behind these bots. It does not say which bot it was.', 'genready' ) );
}
if ( $data['unread'] ) {
	$groups[] = array( __( 'Came, but got no page', 'genready' ), array( wp_sprintf( '%l', $data['unread'] ) ), _n( 'It got "page not found" or a server error.', 'They got "page not found" or a server error.', count( $data['unread'] ), 'genready' ) );
}
if ( $data['none'] && ! $is_empty && ! $has_list ) {
	$groups[] = array( $is_unsure ? __( 'Not confirmed', 'genready' ) : __( 'No confirmed visit yet', 'genready' ), array( wp_sprintf( '%l', $data['none'] ) ), '' );
}
if ( $data['no_list'] && ! $is_empty && ! $has_list ) {
	$groups[] = array( __( 'We cannot confirm', 'genready' ), array( wp_sprintf( '%l', $data['no_list'] ) ), __( 'These companies do not publish the addresses of their bots, so we cannot tell a real visit from a false one.', 'genready' ) );
}
// Otherwise "What this check cannot see" has these sentences.
if ( ! $data['on'] && ! in_array( 'check', $data['failed'], true ) && Texts::logs( $data ) ) {
	$groups[] = array( __( 'Firewall', 'genready' ), Texts::logs( $data ), '' );
}
$rules = Texts::rules( $data );
if ( $rules ) {
	$groups[] = array( __( 'Rules in .htaccess', 'genready' ), $rules, '' );
}
?>
<?php if ( $data['clear'] ) : ?>
	<div class="genready-bots__clear">
		<h3><?php esc_html_e( 'No refusal seen', 'genready' ); ?></h3>
		<p class="genready-bots__count"><?php echo esc_html( wp_sprintf( '%l', $data['clear'] ) ); ?></p>
		<p><?php echo esc_html( _n( 'This bot got pages from your site. We only see visits that reach WordPress.', 'These bots got pages from your site. We only see visits that reach WordPress.', count( $data['clear'] ), 'genready' ) ); ?></p>
	</div>
<?php elseif ( $is_unsure ) : ?>
	<div class="genready-bots__clear">
		<h3>
			<?php
			/* translators: %d: number of days. */
			echo esc_html( $came ? sprintf( _n( 'No confirmed visit in the last %d day', 'No confirmed visit in the last %d days', Report::DAYS, 'genready' ), Report::DAYS ) : __( 'No confirmed visit yet', 'genready' ) );
			?>
		</h3>
		<p>
			<?php
			/* translators: %s: a number. */
			echo esc_html( sprintf( _n( '%s visit used the name of an AI bot, but we could not confirm it.', '%s visits used the name of an AI bot, but we could not confirm any of them.', $data['unconfirmed'], 'genready' ), number_format_i18n( $data['unconfirmed'] ) ) );
			?>
			<?php esc_html_e( 'If this stays so, a service in front of your site can hide the address of the visitor. We then cannot tell if your site refuses real bots.', 'genready' ); ?>
		</p>
	</div>
<?php elseif ( $is_empty && $has_list ) : ?>
	<div class="genready-bots__clear">
		<?php /* translators: %d: number of days. */ ?>
		<h3><?php echo esc_html( sprintf( _n( 'No visit in the last %d day', 'No visit in the last %d days', Report::DAYS, 'genready' ), Report::DAYS ) ); ?></h3>
		<?php /* translators: %d: number of days. */ ?>
		<p><?php echo esc_html( sprintf( _n( 'No AI bot reached WordPress in the last %d day. The list on this page shows earlier visits.', 'No AI bot reached WordPress in the last %d days. The list on this page shows earlier visits.', Report::DAYS, 'genready' ), Report::DAYS ) ); ?></p>
	</div>
<?php elseif ( $is_empty ) : ?>
	<div class="genready-bots__clear">
		<h3><?php esc_html_e( 'No visit yet', 'genready' ); ?></h3>
		<p><?php esc_html_e( 'The check is on, but we have not seen an AI bot yet. The first visit can take some days, so come back later.', 'genready' ); ?></p>
	</div>
<?php endif; ?>
<?php if ( $gaps || $proxies ) : ?>
	<div class="genready-bots__gaps">
		<p><strong><?php esc_html_e( 'Refusals can be missing here', 'genready' ); ?></strong></p>
		<ul class="genready-bots__list">
			<?php foreach ( $gaps as $gap ) : ?>
				<li><?php echo esc_html( $gap ); ?></li>
			<?php endforeach; ?>
			<?php foreach ( $proxies as $proxy ) : ?>
				<li>
					<?php foreach ( Texts::proxy( $proxy ) as $text ) : ?>
						<p><?php echo esc_html( $text ); ?></p>
					<?php endforeach; ?>
					<details class="genready-bots__fix">
						<?php /* translators: %s: name of a plugin. Only screen readers say it, after "How to fix". */ ?>
						<summary><?php esc_html_e( 'How to fix', 'genready' ); ?><span class="screen-reader-text"> <?php echo esc_html( sprintf( __( '(the address that %s sees)', 'genready' ), $proxy['name'] ) ); ?></span></summary>
						<ol>
							<?php foreach ( FixSteps::address( $proxy['slug'], $proxy['kind'] ) as $step ) : ?>
								<li><?php echo esc_html( $step ); ?></li>
							<?php endforeach; ?>
							<li><?php esc_html_e( 'Come back to this tab after some days. We can then tell which AI bots it refuses.', 'genready' ); ?></li>
						</ol>
					</details>
				</li>
			<?php endforeach; ?>
		</ul>
	</div>
<?php endif; ?>
<?php if ( $groups ) : ?>
	<dl class="genready-bots__facts">
		<?php foreach ( $groups as $group ) : ?>
			<div>
				<dt><?php echo esc_html( $group[0] ); ?></dt>
				<dd>
					<?php foreach ( $group[1] as $i => $item ) : ?>
						<p>
							<?php echo esc_html( $item ); ?>
							<?php if ( isset( $group[3] ) && $group[3][ $i ]['undo'] ) : ?>
								<?php
								$line = $group[3][ $i ];
								/* translators: %s: name of a bot. */
								$done = sprintf( __( '%s is no longer in the list "You block these on purpose".', 'genready' ), $line['label'] );
								/* translators: %s: name of a bot. Only screen readers say it, after "Undo". */
								$what = sprintf( $line['later'] ? __( 'for %s (error 503)', 'genready' ) : __( 'for %s', 'genready' ), $line['label'] );
								?>
								<button type="button" class="button-link" data-genready-bots="purpose" data-genready-key="<?php echo esc_attr( $line['key'] ); ?>" data-genready-on="0" data-genready-done="<?php echo esc_attr( $done ); ?>"><?php esc_html_e( 'Undo', 'genready' ); ?><span class="screen-reader-text"> <?php echo esc_html( $what ); ?></span></button>
							<?php endif; ?>
						</p>
					<?php endforeach; ?>
					<?php if ( '' !== $group[2] ) : ?>
						<p class="genready-bots__quiet"><?php echo esc_html( $group[2] ); ?></p>
					<?php endif; ?>
				</dd>
			</div>
		<?php endforeach; ?>
	</dl>
<?php endif; ?>
<?php if ( $data['unconfirmed'] > 0 && ! $is_unsure ) : ?>
	<p class="genready-bots__quiet">
		<?php
		/* translators: %s: a number. */
		echo esc_html( sprintf( _n( '%s visit used the name of a bot, but we could not confirm that it was the real one. It is not in these numbers.', '%s visits used the name of a bot, but we could not confirm that they were the real ones. They are not in these numbers.', $data['unconfirmed'], 'genready' ), number_format_i18n( $data['unconfirmed'] ) ) );
		?>
	</p>
<?php endif; ?>
