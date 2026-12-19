<?php
/**
 * Icône des boutons « Mon compte » : silhouette de la boutique Plaine Altitude
 * (symbole i-compte), à la place du casque de parapente, que les visiteurs ne
 * reconnaissaient pas comme un accès au compte (Bastien, 19/12/2026).
 *
 * Boutons concernés : tout widget bouton Elementor qui mène à /mon-compte/
 * (en-tête 0b455a0, barre fixe 058e5ea, tiroir mobile 35fb656 du template
 * 1284). L'animation de défilement de l'icône (.ar-btn-swap-icon,
 * assets/js/ar-buttons.js) dédouble l'icône côté navigateur : rien à changer.
 *
 * @package HelloElementorChild
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

add_filter( 'elementor/widget/render_content', function ( $content, $widget ) {
	if ( 'button' !== $widget->get_name() || false === strpos( $content, '/mon-compte/' ) ) {
		return $content;
	}
	$svg = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="12" cy="8" r="4"/><path d="M4.5 21a7.5 7.5 0 0 1 15 0"/></svg>';
	return preg_replace( '~(<span class="elementor-button-icon">\s*)<svg\b.*?</svg>~s', '$1' . $svg, $content, 1 );
}, 10, 2 );
