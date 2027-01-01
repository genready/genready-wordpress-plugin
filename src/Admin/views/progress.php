<?php
/**
 * What changed since the scan before: the move of the score, the solved problems and the new ones.
 *
 * Included from Page::view(), so every variable here is local to that method.
 * $view: text, tone (up, down or same), note and lists (label and names), from Progress::text().
 *
 * @package GenReady
 */

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- included inside Page::view(); these variables are local.

defined( 'ABSPATH' ) || exit;
?>
<div class="genready-progress">
	<p class="genready-progress__text genready-progress__text--<?php echo esc_attr( $view['tone'] ); ?>"><?php echo esc_html( $view['text'] ); ?></p>
	<?php if ( '' !== $view['note'] ) : ?>
		<p class="genready-progress__note"><?php echo esc_html( $view['note'] ); ?></p>
	<?php endif; ?>
	<?php foreach ( $view['lists'] as $list ) : ?>
		<details class="genready-progress__list"><summary><?php echo esc_html( $list['label'] ); ?></summary>
			<ul>
				<?php foreach ( $list['names'] as $name ) : ?>
					<li><?php echo esc_html( $name ); ?></li>
				<?php endforeach; ?>
			</ul>
		</details>
	<?php endforeach; ?>
</div>
