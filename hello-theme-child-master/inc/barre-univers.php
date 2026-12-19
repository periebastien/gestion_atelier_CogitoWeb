<?php
/**
 * Barre « univers Plaine Altitude » : liens vers la boutique et l'école,
 * comme la barre haute du nouveau site de l'école (ecole-dev, parts/entete.php).
 *
 * - Ordinateur (≥1025) : barre haute calée sur celle de la boutique (téléphone
 *   compris, monté du header le 19/12/2026), au-dessus du header Elementor,
 *   posée par le hook `elementor/theme/before_do_header` (donc hors du
 *   wrapper sticky `header.elementor-location-header`, elle part au scroll ;
 *   la barre fixe `.ar-fp-wrap` n'est pas concernée).
 * - Mobile (≤1024) : les deux mêmes liens en fin du menu du panneau
 *   `#arPanelMenu` (widget nav-menu de classe `ar-acc`, template 1284).
 *
 * Styles : bloc « Barre univers » en fin de assets/css/header.css.
 * Adresses de production : www.plaine-altitude.com sera le nouveau site de
 * l'école à sa mise en ligne, rien à changer ce jour-là (19/12/2026).
 *
 * @package HelloElementorChild
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Liens de la barre : libellé, adresse, icône (tracés repris de l'école). */
function ar_univers_liens() {
	return array(
		array(
			'txt'   => 'Boutique',
			'url'   => 'https://boutique.plaine-altitude.com/',
			'titre' => 'La boutique Plaine Altitude',
			'svg'   => '<path d="M3.5 9 5 4h14l1.5 5"/><path d="M3.5 9a2.8 2.8 0 0 0 5.7 0 2.8 2.8 0 0 0 5.6 0 2.8 2.8 0 0 0 5.7 0"/><path d="M5 11.5V20h14v-8.5"/><path d="M10 20v-5h4v5"/>',
		),
		array(
			'txt'   => 'École de parapente',
			'url'   => 'https://www.plaine-altitude.com/',
			'titre' => 'L\'école de parapente Plaine Altitude',
			'svg'   => '<path d="M22 10 12 5 2 10l10 5 10-5Z"/><path d="M6 12v5c3 2 9 2 12 0v-5"/>',
		),
		array(
			'txt'    => '02 31 69 39 31',
			'url'    => 'tel:0231693931',
			'titre'  => 'Appeler l\'atelier',
			'classe' => 'ar-univers-tel',
			'svg'    => '<path d="M22 16.9v3a2 2 0 0 1-2.2 2 19.8 19.8 0 0 1-8.6-3.1 19.5 19.5 0 0 1-6-6A19.8 19.8 0 0 1 2.1 4.2 2 2 0 0 1 4.1 2h3a2 2 0 0 1 2 1.7c.1.9.4 1.8.7 2.7a2 2 0 0 1-.5 2.1L8 9.8a16 16 0 0 0 6 6l1.3-1.3a2 2 0 0 1 2.1-.4c.9.3 1.8.6 2.7.7a2 2 0 0 1 1.7 2Z"/>',
		),
		array(
			'txt'    => 'Contact',
			'url'    => home_url( '/contact/' ),
			'titre'  => 'Écrire à l\'atelier',
			'classe' => 'ar-univers-contact',
			'svg'    => '<rect x="2" y="4" width="20" height="16" rx="2"/><path d="m22 7-10 6L2 7"/>',
		),
	);
}

function ar_univers_lien_html( $l ) {
	return sprintf(
		'<a%s href="%s" title="%s"><svg viewBox="0 0 24 24" aria-hidden="true" focusable="false"><g fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">%s</g></svg><span>%s</span></a>',
		empty( $l['classe'] ) ? '' : ' class="' . esc_attr( $l['classe'] ) . '"',
		esc_url( $l['url'], array( 'http', 'https', 'tel' ) ),
		esc_attr( $l['titre'] ),
		$l['svg'],
		esc_html( $l['txt'] )
	);
}

add_action( 'elementor/theme/before_do_header', function () {
	echo '<nav class="ar-univers" aria-label="Plaine Altitude"><div class="ar-univers-in"><span class="ar-univers-nom">Aussi chez Plaine Altitude</span>';
	foreach ( ar_univers_liens() as $l ) {
		echo ar_univers_lien_html( $l ); // phpcs:ignore WordPress.Security.EscapeOutput -- échappé dans la fonction.
	}
	echo '</div></nav>';
} );

add_filter( 'elementor/widget/render_content', function ( $content, $widget ) {
	if ( 'nav-menu' !== $widget->get_name() ) {
		return $content;
	}
	$classes = (string) $widget->get_settings( '_css_classes' );
	if ( false === strpos( ' ' . $classes . ' ', ' ar-acc ' ) ) {
		return $content;
	}
	$html = '<nav class="ar-univers-mob" aria-label="Plaine Altitude"><span class="ar-univers-nom">Aussi chez Plaine Altitude</span>';
	foreach ( ar_univers_liens() as $l ) {
		$html .= ar_univers_lien_html( $l );
	}
	return $content . $html . '</nav>';
}, 10, 2 );
