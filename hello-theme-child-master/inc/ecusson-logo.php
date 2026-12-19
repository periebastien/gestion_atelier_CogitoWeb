<?php
/**
 * Écusson noir du logo (19/12/2026), comme sur la boutique et le nouveau site
 * de l'école : onglet sombre qui pend du haut de page, logo en blanc.
 *
 * Le widget « Logo du site » d'Elementor (classe `ar-brand`) ne rend que le
 * logo de la charte. On lui ajoute ici une seconde image, la version blanche
 * (assets/img/altitude-revision-logo-blanc.png : le gris « Altitude » passé en
 * blanc, le turquoise intact). La CSS (bloc « Écusson » de header.css) montre
 * la blanche dans l'en-tête et garde l'originale dans la barre fixe du scroll
 * et dans la pilule mobile, qui restent sur fond clair.
 *
 * @package HelloElementorChild
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

add_filter( 'elementor/widget/render_content', function ( $content, $widget ) {
	if ( 'theme-site-logo' !== $widget->get_name() ) {
		return $content;
	}
	$classes = (string) $widget->get_settings( '_css_classes' );
	if ( false === strpos( ' ' . $classes . ' ', ' ar-brand ' ) || false === strpos( $content, '</a>' ) ) {
		return $content;
	}
	$fichier = '/assets/img/altitude-revision-logo-blanc.png';
	$chemin  = get_stylesheet_directory() . $fichier;
	if ( ! file_exists( $chemin ) ) {
		return $content;
	}
	$img = sprintf(
		'<img class="ar-logo-blanc" src="%s" alt="" aria-hidden="true" width="593" height="292" decoding="async">',
		esc_url( get_stylesheet_directory_uri() . $fichier . '?v=' . filemtime( $chemin ) )
	);
	$pos = strrpos( $content, '</a>' );
	return substr_replace( $content, $img . '</a>', $pos, 4 );
}, 10, 2 );
