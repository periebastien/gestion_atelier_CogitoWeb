<?php
/**
 * Liste des commandes WooCommerce : filtres « moyen de paiement » et « type de carte »
 * (19/12/2026, demande Bastien).
 *
 * - Moyen de paiement : `_payment_method` (bacs, cheque, cawl-for-woocommerce…). Les passerelles
 *   qui portent le même libellé (ex. cawl et cawl-for-woocommerce = « Carte bancaire ») sont
 *   regroupées dans une seule option.
 * - Type de carte : `_wlop_payment_method_name`, posé par CAWL au paiement (VISA, MasterCard,
 *   CB, American Express…). Choisir une carte suffit, pas besoin du premier filtre.
 * Les options sont lues dans les commandes existantes : une marque apparaît dès sa première
 * commande. Fonctionne sur la liste « posts » (edit.php?post_type=shop_order) et HPOS.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'GACCT_PAY_FILTER_ARG', 'gacct_paiement' );
define( 'GACCT_CARD_FILTER_ARG', 'gacct_carte' );
define( 'GACCT_CARD_META', '_wlop_payment_method_name' );

function gacct_pay_filter_hpos() {
	return class_exists( '\Automattic\WooCommerce\Utilities\OrderUtil' )
		&& \Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled();
}

/**
 * Moyens de paiement présents dans les commandes, regroupés par libellé.
 *
 * @return array<string,string[]> libellé => identifiants de passerelle
 */
function gacct_pay_filter_methods() {
	global $wpdb;
	if ( gacct_pay_filter_hpos() ) {
		$ids = $wpdb->get_col( "SELECT DISTINCT payment_method FROM {$wpdb->prefix}wc_orders WHERE type = 'shop_order' AND payment_method <> ''" );
	} else {
		$ids = $wpdb->get_col(
			"SELECT DISTINCT m.meta_value FROM {$wpdb->postmeta} m
			 JOIN {$wpdb->posts} p ON p.ID = m.post_id AND p.post_type = 'shop_order'
			 WHERE m.meta_key = '_payment_method' AND m.meta_value <> ''"
		);
	}

	$gateways = function_exists( 'WC' ) && WC()->payment_gateways() ? WC()->payment_gateways()->payment_gateways() : array();
	$groups   = array();
	foreach ( (array) $ids as $id ) {
		if ( 0 === strpos( $id, 'cawl' ) ) {
			// Ancienne (cawl) et nouvelle (cawl-for-woocommerce) passerelle : une seule option.
			$label = __( 'Carte bancaire', 'gestion-atelier-cct' );
		} elseif ( isset( $gateways[ $id ] ) ) {
			$label = wp_strip_all_tags( $gateways[ $id ]->get_title() );
		} else {
			$label = $id;
		}
		$groups[ $label ][] = $id;
	}
	ksort( $groups, SORT_NATURAL | SORT_FLAG_CASE );
	return $groups;
}

/** Libellé affiché d'une marque, quelle que soit la casse posée par CAWL (VISA / Visa…). */
function gacct_pay_filter_card_label( $value ) {
	$known = array(
		'visa'             => 'Visa',
		'mastercard'       => 'Mastercard',
		'cb'               => 'CB',
		'american express' => 'American Express',
		'maestro'          => 'Maestro',
	);
	$key = strtolower( trim( $value ) );
	return isset( $known[ $key ] ) ? $known[ $key ] : trim( $value );
}

/**
 * Marques de carte présentes dans les commandes, regroupées sans tenir compte de la casse.
 *
 * @return array<string,string[]> libellé => valeurs exactes en base
 */
function gacct_pay_filter_cards() {
	global $wpdb;
	if ( gacct_pay_filter_hpos() ) {
		$cards = $wpdb->get_col( $wpdb->prepare(
			"SELECT DISTINCT m.meta_value FROM {$wpdb->prefix}wc_orders_meta m
			 JOIN {$wpdb->prefix}wc_orders o ON o.id = m.order_id AND o.type = 'shop_order'
			 WHERE m.meta_key = %s AND m.meta_value <> ''",
			GACCT_CARD_META
		) );
	} else {
		$cards = $wpdb->get_col( $wpdb->prepare(
			"SELECT DISTINCT m.meta_value FROM {$wpdb->postmeta} m
			 JOIN {$wpdb->posts} p ON p.ID = m.post_id AND p.post_type = 'shop_order'
			 WHERE m.meta_key = %s AND m.meta_value <> ''",
			GACCT_CARD_META
		) );
	}
	$groups = array();
	foreach ( (array) $cards as $value ) {
		$groups[ gacct_pay_filter_card_label( $value ) ][] = $value;
	}
	ksort( $groups, SORT_NATURAL | SORT_FLAG_CASE );
	return $groups;
}

/** Valeurs demandées, validées contre les listes. @return array{0:string[],1:string[]} */
function gacct_pay_filter_request() {
	$methods = array();
	$label   = isset( $_GET[ GACCT_PAY_FILTER_ARG ] ) ? sanitize_text_field( wp_unslash( $_GET[ GACCT_PAY_FILTER_ARG ] ) ) : '';
	if ( '' !== $label ) {
		$groups  = gacct_pay_filter_methods();
		$methods = isset( $groups[ $label ] ) ? $groups[ $label ] : array();
	}
	$cards = array();
	$label = isset( $_GET[ GACCT_CARD_FILTER_ARG ] ) ? sanitize_text_field( wp_unslash( $_GET[ GACCT_CARD_FILTER_ARG ] ) ) : '';
	if ( '' !== $label ) {
		$groups = gacct_pay_filter_cards();
		$cards  = isset( $groups[ $label ] ) ? $groups[ $label ] : array();
	}
	return array( $methods, $cards );
}

function gacct_pay_filter_dropdowns() {
	$current_pay  = isset( $_GET[ GACCT_PAY_FILTER_ARG ] ) ? sanitize_text_field( wp_unslash( $_GET[ GACCT_PAY_FILTER_ARG ] ) ) : '';
	$current_card = isset( $_GET[ GACCT_CARD_FILTER_ARG ] ) ? sanitize_text_field( wp_unslash( $_GET[ GACCT_CARD_FILTER_ARG ] ) ) : '';

	echo '<select name="' . esc_attr( GACCT_PAY_FILTER_ARG ) . '" id="gacct-filtre-paiement">';
	echo '<option value="">' . esc_html__( 'Tous les paiements', 'gestion-atelier-cct' ) . '</option>';
	foreach ( array_keys( gacct_pay_filter_methods() ) as $label ) {
		printf( '<option value="%1$s"%2$s>%3$s</option>', esc_attr( $label ), selected( $current_pay, $label, false ), esc_html( $label ) );
	}
	echo '</select>';

	$cards = gacct_pay_filter_cards();
	if ( $cards ) {
		echo '<select name="' . esc_attr( GACCT_CARD_FILTER_ARG ) . '" id="gacct-filtre-carte">';
		echo '<option value="">' . esc_html__( 'Toutes les cartes', 'gestion-atelier-cct' ) . '</option>';
		foreach ( array_keys( $cards ) as $card ) {
			printf( '<option value="%1$s"%2$s>%3$s</option>', esc_attr( $card ), selected( $current_card, $card, false ), esc_html( $card ) );
		}
		echo '</select>';
	}
}

// Liste « posts ».
add_action( 'restrict_manage_posts', function ( $post_type, $which = 'top' ) {
	if ( 'shop_order' === $post_type && 'top' === $which ) {
		gacct_pay_filter_dropdowns();
	}
}, 20, 2 );

add_action( 'pre_get_posts', function ( $query ) {
	if ( ! is_admin() || ! $query->is_main_query() || 'shop_order' !== $query->get( 'post_type' ) ) {
		return;
	}
	list( $methods, $cards ) = gacct_pay_filter_request();
	$meta_query = (array) $query->get( 'meta_query' );
	if ( $methods ) {
		$meta_query[] = array( 'key' => '_payment_method', 'value' => $methods, 'compare' => 'IN' );
	}
	if ( $cards ) {
		$meta_query[] = array( 'key' => GACCT_CARD_META, 'value' => $cards, 'compare' => 'IN' );
	}
	if ( $methods || $cards ) {
		$query->set( 'meta_query', $meta_query );
	}
} );

// Liste HPOS.
add_action( 'woocommerce_order_list_table_restrict_manage_orders', function ( $order_type = 'shop_order', $which = 'top' ) {
	if ( 'shop_order' === $order_type && 'top' === $which ) {
		gacct_pay_filter_dropdowns();
	}
}, 20, 2 );

add_filter( 'woocommerce_order_list_table_prepare_items_query_args', function ( $args ) {
	list( $methods, $cards ) = gacct_pay_filter_request();
	if ( $methods ) {
		$args['payment_method'] = $methods;
	}
	if ( $cards ) {
		$args['meta_query']   = isset( $args['meta_query'] ) ? (array) $args['meta_query'] : array();
		$args['meta_query'][] = array( 'key' => GACCT_CARD_META, 'value' => $cards, 'compare' => 'IN' );
	}
	return $args;
} );
