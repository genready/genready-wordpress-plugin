<?php
/**
 * The rules in .htaccess that can refuse a bot, on the tab "AI bots". Rules for training bots only are in
 * bots-groups.php.
 *
 * Included from Page::view(), so every variable here is local to that method.
 * $view: rules (from Report::data()).
 *
 * @package GenReady
 */

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- included inside Page::view(); these variables are local.

use GenReady\Bots\FixSteps;

defined( 'ABSPATH' ) || exit;

$rules  = array_values(
	array_filter(
		$view['rules'],
		static function ( array $rule ): bool {
			return $rule['warn'];
		}
	)
);
$shown  = 3; // A list of bad bots can have 50 lines.
$hidden = count( $rules ) - $shown;

foreach ( $rules as $i => $rule ) :
	/* translators: 1: name of a file, 2: names of bots. */
	$heading = sprintf( __( 'A rule in %1$s can refuse %2$s', 'genready' ), $rule['file'], wp_sprintf( '%l', $rule['labels'] ) );
	/* translators: %d: line number. */
	$place = sprintf( __( 'Line %d', 'genready' ), $rule['line'] );
	if ( $i === $shown ) :
		?>
		<details class="genready-bots__more">
			<?php /* translators: %s: a number. */ ?>
			<summary><?php echo esc_html( sprintf( _n( 'Show %s more rule', 'Show %s more rules', $hidden, 'genready' ), number_format_i18n( $hidden ) ) ); ?></summary>
	<?php endif; ?>
	<div class="genready-bots__line genready-bots__line--rule">
		<h3><?php echo esc_html( $heading ); ?></h3>
		<p><?php echo esc_html( $place ); ?>: <code><?php echo esc_html( $rule['text'] ); ?></code></p>
		<?php if ( '' !== $rule['by'] ) : ?>
			<?php /* translators: %s: name of a plugin. */ ?>
			<p><?php echo esc_html( sprintf( __( 'This part of the file belongs to %s.', 'genready' ), FixSteps::plugin_name( $rule['by'] ) ) ); ?></p>
		<?php endif; ?>
		<details class="genready-bots__fix">
			<?php /* translators: 1: name of a file, 2: for example "Line 41". Only screen readers say it. */ ?>
			<summary><?php esc_html_e( 'How to fix', 'genready' ); ?><span class="screen-reader-text"> <?php echo esc_html( sprintf( __( '(%1$s, %2$s)', 'genready' ), $rule['file'], $place ) ); ?></span></summary>
			<ol>
				<?php foreach ( FixSteps::rule_steps( $rule ) as $step ) : ?>
					<?php $added = explode( "\n", $step ); // The step, then lines for the file. ?>
					<li>
						<?php echo esc_html( array_shift( $added ) ); ?>
						<?php foreach ( $added as $file_line ) : ?>
							<br><code><?php echo esc_html( $file_line ); ?></code>
						<?php endforeach; ?>
					</li>
				<?php endforeach; ?>
			</ol>
		</details>
	</div>
	<?php
endforeach;
if ( $hidden > 0 ) :
	?>
	</details>
	<?php
endif;
