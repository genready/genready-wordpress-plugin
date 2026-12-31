<?php
/**
 * The first screen of the tab "AI bots": what the check does, before the owner turns it on.
 *
 * Included from Page::view(), so every variable here is local to that method.
 *
 * @package GenReady
 */

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- included inside Page::view(); these variables are local.

use GenReady\Bots\Catalog;
use GenReady\Bots\VisitStore;

defined( 'ABSPATH' ) || exit;

$facts = array(
	__( 'It counts', 'genready' )         => sprintf(
		/* translators: %d: number of bots. */
		_n( 'The visits of %d known bot, and the answer that each visit got.', 'The visits of %d known bots, and the answer that each visit got.', count( Catalog::BOTS ), 'genready' ),
		count( Catalog::BOTS )
	),
	__( 'It stores', 'genready' )         => sprintf(
		/* translators: %d: number of days. */
		_n( 'The counts of each day and the pages that the bots asked for, in your own database, for %d day.', 'The counts of each day and the pages that the bots asked for, in your own database, for %d days.', VisitStore::KEEP_DAYS, 'genready' ),
		VisitStore::KEEP_DAYS
	),
	__( 'It does not store', 'genready' ) => __( 'IP addresses, or anything about your human visitors.', 'genready' ),
	__( 'It adds', 'genready' )           => __( 'One small file in wp-content/mu-plugins. With it, the check starts before your other plugins. "Turn off" removes the file.', 'genready' ),
	__( 'It downloads', 'genready' )      => __( 'The public address lists of the bots from genready.ai: soon after you turn on the check, after an update or a new activation of the plugin, and then once a week. The lists show if a visitor is the real bot or only uses its name. GenReady receives the IP address of your server and the plugin version, but not your site address.', 'genready' ),
);
?>
<section class="genready-card" aria-labelledby="genready-bots-intro">
	<h2 id="genready-bots-intro"><?php esc_html_e( 'Which AI bots visit your site, and which ones does it refuse?', 'genready' ); ?></h2>
	<p class="genready-bots__lead"><?php esc_html_e( 'This check shows which AI bots come to your site, how often, and which pages they open. It also finds bots that a security plugin or a rule on your server refuses without telling you, and says what you can change.', 'genready' ); ?></p>
	<dl class="genready-bots__facts">
		<?php foreach ( $facts as $name => $text ) : ?>
			<div>
				<dt><?php echo esc_html( $name ); ?></dt>
				<dd><?php echo esc_html( $text ); ?></dd>
			</div>
		<?php endforeach; ?>
	</dl>
	<p><?php esc_html_e( 'It works without a GenReady account. You can turn it off at any time.', 'genready' ); ?></p>
	<p><button type="button" class="button button-primary" data-genready-bots="on" data-genready-done="<?php esc_attr_e( 'The check is on.', 'genready' ); ?>"><?php esc_html_e( 'Turn on', 'genready' ); ?></button></p>
</section>
