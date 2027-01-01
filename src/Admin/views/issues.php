<?php
/**
 * The tab "Site issues": the problems of the last site scan, or why there are none to show.
 *
 * Included from Page::view(), so every variable here is local to that method.
 * $view: data (Issues::data()).
 *
 * @package GenReady
 */

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- included inside Page::view(); these variables are local.

use GenReady\Admin\Issues;
use GenReady\Admin\Page;

defined( 'ABSPATH' ) || exit;

$data     = $view['data'];
$state    = $data['state'];
$overview = admin_url( 'options-general.php?page=' . Page::SLUG );
$on_site  = GENREADY_API_BASE . '/dashboard/domains/' . rawurlencode( (string) ( $data['domain_id'] ?? '' ) );

if ( 'list' !== $state ) :
	$message = (string) ( $data['message'] ?? '' );
	// For each state: the text, the text of the link, its address, and whether it opens genready.ai.
	$states = array(
		'disconnected' => array( __( 'A site scan checks your pages together and shows which problems repeat. Site scans are part of the paid plans. Connect your GenReady account to see the results here.', 'genready' ), __( 'Go to the Overview', 'genready' ), $overview, false ),
		'upgrade'      => array( __( 'A site scan checks your pages together and shows which problems repeat. It is part of the paid plans.', 'genready' ), __( 'See the plans', 'genready' ), 'https://genready.ai/pricing', true ),
		'none'         => array( __( 'No site scan yet. Start one on genready.ai, and its results show here.', 'genready' ), __( 'Start a site scan on genready.ai', 'genready' ), $on_site, true ),
		'waiting'      => array( __( 'The site scan waits for you. Choose the pages to scan on genready.ai.', 'genready' ), __( 'Choose the pages on genready.ai', 'genready' ), $on_site, true ),
		'paused'       => array( __( 'The site scan is paused. Continue it on genready.ai.', 'genready' ), __( 'Open this site on genready.ai', 'genready' ), $on_site, true ),
		'running'      => array( __( 'The site scan is not finished yet. Come back later, or follow it on genready.ai.', 'genready' ), __( 'Open this site on genready.ai', 'genready' ), $on_site, true ),
		'failed'       => array( __( 'The last site scan did not finish.', 'genready' ), __( 'Start a site scan on genready.ai', 'genready' ), $on_site, true ),
		'refused'      => array( $message, __( 'Open this site on genready.ai', 'genready' ), $on_site, true ),
		'error'        => array( $message, __( 'Try again', 'genready' ), $overview . '&tab=issues', false ),
	);

	list( $text, $label, $href, $outside ) = $states[ $state ];
	?>
	<section class="genready-card genready-issues" id="genready-issues" aria-labelledby="genready-issues-title">
		<h2 id="genready-issues-title"><?php esc_html_e( 'Site issues', 'genready' ); ?></h2>
		<p><?php echo esc_html( $text ); ?></p>
		<p><a class="button button-primary" href="<?php echo esc_url( $href ); ?>"<?php echo $outside ? ' target="_blank" rel="noopener noreferrer"' : ''; ?>><?php echo esc_html( $label ); ?></a></p>
	</section>
	<?php
	return;
endif;

$list = $data['list'];
?>
<section class="genready-card genready-issues" id="genready-issues" aria-labelledby="genready-issues-title">
	<h2 id="genready-issues-title"><?php esc_html_e( 'Site issues', 'genready' ); ?></h2>
	<div class="genready-issues__top">
		<p>
			<?php
			if ( $list['scanned_at'] > 0 ) {
				/* translators: %s: date of the site scan. */
				echo esc_html( sprintf( __( 'Site scan of %s.', 'genready' ), wp_date( (string) get_option( 'date_format' ), $list['scanned_at'] ) ) ) . ' ';
			}
			/* translators: %s: number of pages. */
			echo esc_html( sprintf( _n( '%s page scanned.', '%s pages scanned.', $list['pages'], 'genready' ), number_format_i18n( $list['pages'] ) ) );
			if ( $list['failed'] > 0 ) {
				/* translators: %s: number of pages. */
				echo ' ' . esc_html( sprintf( _n( 'GenReady could not scan %s page.', 'GenReady could not scan %s pages.', $list['failed'], 'genready' ), number_format_i18n( $list['failed'] ) ) );
			}
			?>
		</p>
		<button type="button" class="button" data-genready-issues="refresh"><?php esc_html_e( 'Refresh', 'genready' ); ?></button>
	</div>
	<div class="genready-result" data-genready-field="result" role="status" aria-live="polite" tabindex="-1"></div>
	<?php if ( '' !== $list['blocked'] ) : ?>
		<div class="notice notice-warning inline genready-gap"><p><?php echo esc_html( __( 'The newest site scan did not work, so you see the one before it.', 'genready' ) . ' ' . $list['blocked'] ); ?></p></div>
	<?php endif; ?>
	<?php if ( $list['unchecked'] ) : ?>
		<div class="notice notice-warning inline genready-gap"><p><?php esc_html_e( 'GenReady could not check if your robots.txt lets AI bots in.', 'genready' ); ?></p></div>
	<?php endif; ?>
	<?php if ( array() === $list['issues'] ) : ?>
		<p><strong><?php esc_html_e( 'The last site scan found no problems.', 'genready' ); ?></strong></p>
	<?php else : ?>
		<ul class="genready-checks">
			<?php foreach ( $list['issues'] as $issue ) : ?>
				<li class="genready-check genready-check--<?php echo esc_attr( $issue['severity'] ); ?>">
					<span class="genready-verdict"><?php echo esc_html( Issues::severity_label( $issue['severity'] ) ); ?></span>
					<div class="genready-check__body">
						<strong><?php echo esc_html( $issue['name'] ); ?></strong>
						<?php if ( '' !== $issue['problem'] ) : ?>
							<span class="genready-check__reason"><?php echo esc_html( $issue['problem'] ); ?></span>
						<?php endif; ?>
						<?php if ( '' !== $issue['how'] ) : ?>
							<details class="genready-how"><summary><?php esc_html_e( 'How to fix', 'genready' ); ?></summary><p><?php echo esc_html( $issue['how'] ); ?></p></details>
						<?php endif; ?>
						<?php if ( $issue['count'] > 0 && array() !== $issue['urls'] ) : ?>
							<details class="genready-how" data-genready-issue="<?php echo esc_attr( $issue['id'] ); ?>"><summary><?php esc_html_e( 'Pages', 'genready' ); ?></summary><div data-genready-field="pages" role="status"></div></details>
						<?php endif; ?>
					</div>
					<span class="genready-issues__count"><?php echo esc_html( Issues::count_text( $issue ) ); ?></span>
					<?php if ( null !== $issue['fix'] ) : ?>
						<a class="button genready-check__fix" href="<?php echo esc_url( $overview . '#genready-' . $issue['fix'] ); ?>"><?php esc_html_e( 'Fix with one click', 'genready' ); ?></a>
					<?php endif; ?>
				</li>
			<?php endforeach; ?>
		</ul>
	<?php endif; ?>
	<?php if ( $data['can_start'] ?? true ) : ?>
		<p class="genready-footer">
			<a href="<?php echo esc_url( $on_site ); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Start a new site scan on genready.ai', 'genready' ); ?></a>
		</p>
	<?php endif; ?>
</section>
