<?php
/**
 * Console atelier — écran « Fiche intervention 360° » (CDC §4.3).
 *
 * Rendu serveur pur ; toutes les actions passent par les endpoints AJAX
 * de gacct-operator-api.php, pilotés par assets/js/operator.js via des
 * attributs data-op-action.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Créneau (occupation_atelier) lié à une révision — 1 ligne max.
 *
 * Renvoie aussi _ID et cct_status (28/09/2026, replanification depuis la
 * fiche) : une occupation en brouillon (dossier « Sans suite ») est trouvée,
 * l'occupation publiée est préférée s'il y en a plusieurs.
 *
 * @return array|null { _ID, cct_status, date_reservee, duree_totale_commande }
 */
function gacct_op_fiche_get_slot( array $revision ) {
	global $wpdb;

	$table    = $wpdb->prefix . 'jet_cct_' . JWCCT_CCT_OCCUPATION;
	$rev_id   = absint( $revision['_ID'] ?? 0 );
	$order_id = absint( $revision['order_id'] ?? 0 );

	$row = $wpdb->get_row( $wpdb->prepare(
		"SELECT _ID, cct_status, date_reservee, duree_totale_commande FROM {$table}
		 WHERE revision_id = %d OR ( %d > 0 AND order_id = %d )
		 ORDER BY ( cct_status = 'publish' ) DESC, _ID DESC
		 LIMIT 1",
		$rev_id,
		$order_id,
		$order_id
	), ARRAY_A );

	return $row ? $row : null;
}

/**
 * Carte « Devis complémentaire » :
 * - état 3 : formulaire d'envoi (produits réparation/suspentes + lignes libres
 *   avec quantités + commentaire client) — seule porte d'entrée du 3→4 ;
 * - état 4 : récapitulatif du devis en attente + modification/ré-envoi ;
 * - état 5 : décision du client (validé / refusé, mode retour ou prestations
 *   initiales) ;
 * - états ≥ 6 : rappel de la décision si un devis a existé.
 */
function gacct_op_render_quote_card( $revision_id, array $revision, $order, $state ) {
	if ( ! $order || ! function_exists( 'gacct_quote_send' ) ) {
		return;
	}

	$decision = gacct_quote_decision( $order );
	$extras   = gacct_quote_extra_items( $order );
	$comment  = (string) $order->get_meta( GACCT_QUOTE_META_COMMENT );
	$sent_at  = (string) $order->get_meta( GACCT_QUOTE_META_SENT_AT );

	// Rien à afficher hors des états concernés et sans historique de devis.
	$show_form   = in_array( $state, array( 3, 4 ), true );
	$has_history = $extras || '' !== $decision['decision'] || '' !== $sent_at;

	if ( ! $show_form && ! $has_history ) {
		return;
	}

	echo '<div class="gacct-op-card gacct-op-quote-card">';
	echo '<h2>' . esc_html__( 'Devis complémentaire', 'gestion-atelier-cct' ) . '</h2>';
	echo '<div class="gacct-op-feedback gacct-op-quote-feedback" aria-live="polite"></div>';

	// ---- Décision du client / état du devis. ----
	if ( 'accepted' === $decision['decision'] ) {
		echo '<p class="gacct-op-quote-status is-accepted">✓ ' . esc_html( sprintf(
			__( 'Devis accepté par le client le %s.', 'gestion-atelier-cct' ),
			$decision['decided_at'] ? date_i18n( get_option( 'date_format' ) . ' H:i', strtotime( $decision['decided_at'] ) ) : '?'
		) ) . '</p>';
	} elseif ( 'refused' === $decision['decision'] ) {
		echo '<p class="gacct-op-quote-status is-refused">✗ ' . esc_html( sprintf(
			'return' === $decision['mode']
				? __( 'Devis REFUSÉ le %s : pure demande de devis : retourner le matériel au client.', 'gestion-atelier-cct' )
				: __( 'Devis REFUSÉ le %s : réaliser uniquement les prestations initiales.', 'gestion-atelier-cct' ),
			$decision['decided_at'] ? date_i18n( get_option( 'date_format' ) . ' H:i', strtotime( $decision['decided_at'] ) ) : '?'
		) ) . '</p>';
	} elseif ( 4 === $state && $sent_at ) {
		echo '<p class="gacct-op-quote-status is-pending">⏳ ' . esc_html( sprintf(
			__( 'Devis envoyé le %s : en attente de la réponse du client.', 'gestion-atelier-cct' ),
			date_i18n( get_option( 'date_format' ) . ' H:i', strtotime( $sent_at ) )
		) ) . '</p>';
	}

	// ---- Devis demandé par le client mais inutile : dispense (état 3). ----
	$waiver     = function_exists( 'gacct_quote_waiver' ) ? gacct_quote_waiver( $order ) : array();
	$can_waive  = 3 === $state && '' === $sent_at && gacct_quote_order_has_devis_product( $order );

	if ( $can_waive && $waiver ) {
		echo '<p class="gacct-op-quote-status is-accepted">✓ ' . esc_html( sprintf(
			/* translators: 1: date, 2: opérateur, 3: motif */
			__( 'Pas de devis nécessaire (le %1$s par %2$s) : %3$s. Vous pouvez clore l\'intervention.', 'gestion-atelier-cct' ),
			date_i18n( get_option( 'date_format' ) . ' H:i', strtotime( $waiver['at'] ) ),
			'' !== (string) ( $waiver['by'] ?? '' ) ? $waiver['by'] : '?',
			$waiver['reason'] ?? ''
		) ) . ' <button type="button" class="button-link" data-op-action="quote-unwaive">' . esc_html__( 'Annuler', 'gestion-atelier-cct' ) . '</button></p>';
	} elseif ( $can_waive ) {
		echo '<p class="gacct-op-muted">' . esc_html__( 'Le client a demandé un devis. S\'il n\'est pas nécessaire, indiquez-le : vous pourrez clore l\'intervention sans rien lui envoyer.', 'gestion-atelier-cct' ) . '</p>';
		echo '<div class="gacct-op-force">';
		echo '<button type="button" class="button" data-op-action="toggle-force" aria-expanded="false">' . esc_html__( 'Pas de devis nécessaire…', 'gestion-atelier-cct' ) . '</button>';
		echo '<div class="gacct-op-force-form" hidden>';
		echo '<label class="gacct-op-label">' . esc_html__( 'Motif (obligatoire, journalisé)', 'gestion-atelier-cct' ) . '</label>';
		echo '<textarea rows="2" data-op-field="waive-reason" placeholder="' . esc_attr__( 'Ex. : contrôle sans réparation à prévoir', 'gestion-atelier-cct' ) . '"></textarea>';
		echo '<button type="button" class="button button-primary" data-op-action="quote-waive">' . esc_html__( 'Confirmer : pas de devis', 'gestion-atelier-cct' ) . '</button>';
		echo '</div></div>';
	}

	// ---- Lignes du devis en cours (états 4+ : lecture). ----
	if ( $extras ) {
		echo '<ul class="gacct-op-items gacct-op-quote-lines">';
		foreach ( $extras as $item ) {
			$line = function_exists( 'gacct_kojito_montant_ligne' )
				? gacct_kojito_montant_ligne( $item )
				: (float) $item->get_total() + (float) $item->get_total_tax();
			echo '<li><span class="gacct-op-item-name">' . esc_html( $item->get_name() )
				. ( $item->get_quantity() > 1 ? ' × ' . (int) $item->get_quantity() : '' )
				. '</span><span class="gacct-op-item-total">' . wp_kses_post( wc_price( $line, array( 'currency' => $order->get_currency() ) ) ) . '</span></li>';
		}
		echo '</ul>';

		if ( '' !== trim( $comment ) ) {
			echo '<p class="gacct-op-muted"><strong>' . esc_html__( 'Mot de l\'atelier :', 'gestion-atelier-cct' ) . '</strong> ' . esc_html( $comment ) . '</p>';
		}
	}

	// ---- Formulaire (état 3 : ouvert ; état 4 : replié derrière « Modifier »). ----
	if ( $show_form ) {
		$products = gacct_quote_products();

		// Pré-remplissage à l'état 4 : les lignes du devis en attente.
		$prefill = array();
		foreach ( $extras as $item ) {
			$prefill[] = array(
				'product_id' => (int) $item->get_product_id(),
				'label'      => $item->get_name(),
				'qty'        => (int) $item->get_quantity(),
				'unit'       => (float) $item->get_meta( '_kojito_prix_unitaire_initial' ),
			);
		}

		// Dispense posée : le formulaire reste accessible, replié.
		$form_folded = 4 === $state || ( $can_waive && $waiver );

		if ( 4 === $state ) {
			echo '<button type="button" class="button" data-op-action="toggle-quote-form" aria-expanded="false">' . esc_html__( 'Modifier le devis…', 'gestion-atelier-cct' ) . '</button>';
		} elseif ( $form_folded ) {
			echo '<button type="button" class="button" data-op-action="toggle-quote-form" aria-expanded="false">' . esc_html__( 'Envoyer quand même un devis…', 'gestion-atelier-cct' ) . '</button>';
		}

		echo '<div class="gacct-op-quote-form"' . ( $form_folded ? ' hidden' : '' ) . ' data-quote-prefill="' . esc_attr( wp_json_encode( $prefill ) ) . '">';
		echo '<script type="application/json" data-quote-products>' . wp_json_encode( $products ) . '</script>';

		echo '<p class="gacct-op-muted">' . esc_html__( 'Ajoutez les travaux constatés : prestations du catalogue (Réparation, Suspentes & travaux) ou lignes libres. Rien n\'est facturé maintenant : le montant s\'ajoute au solde de fin d\'intervention.', 'gestion-atelier-cct' ) . '</p>';

		echo '<table class="gacct-op-quote-table"><thead><tr>'
			. '<th>' . esc_html__( 'Prestation', 'gestion-atelier-cct' ) . '</th>'
			. '<th class="col-qty">' . esc_html__( 'Qté', 'gestion-atelier-cct' ) . '</th>'
			. '<th class="col-price">' . esc_html__( 'PU TTC', 'gestion-atelier-cct' ) . '</th>'
			. '<th class="col-total">' . esc_html__( 'Total', 'gestion-atelier-cct' ) . '</th>'
			. '<th class="col-del"></th>'
			. '</tr></thead><tbody data-quote-rows></tbody></table>';

		echo '<div class="gacct-op-quote-add">';
		echo '<button type="button" class="button button-small" data-op-action="quote-add-catalog">+ ' . esc_html__( 'Prestation du catalogue', 'gestion-atelier-cct' ) . '</button> ';
		echo '<button type="button" class="button button-small" data-op-action="quote-add-free">+ ' . esc_html__( 'Ligne libre', 'gestion-atelier-cct' ) . '</button>';
		echo '</div>';

		echo '<p class="gacct-op-quote-total">' . esc_html__( 'Total des travaux supplémentaires :', 'gestion-atelier-cct' ) . ' <strong data-quote-total>0,00 €</strong></p>';

		echo '<label class="gacct-op-label">' . esc_html__( 'Mot pour le client (affiché dans l\'email et sur la page du devis)', 'gestion-atelier-cct' ) . '</label>';
		echo '<textarea rows="3" data-op-field="quote-comment" placeholder="' . esc_attr__( 'Ex. : les suspentes basses présentent une usure avancée, nous recommandons leur remplacement…', 'gestion-atelier-cct' ) . '">' . esc_textarea( $comment ) . '</textarea>';

		echo '<button type="button" class="button button-primary" data-op-action="send-quote">'
			. ( 4 === $state ? esc_html__( 'Remplacer et renvoyer le devis', 'gestion-atelier-cct' ) : esc_html__( 'Envoyer le devis au client', 'gestion-atelier-cct' ) )
			. '</button>';
		echo '<p class="gacct-op-muted">' . esc_html__( 'Le client reçoit un email avec un lien sécurisé pour accepter ou refuser en un clic.', 'gestion-atelier-cct' ) . '</p>';

		echo '</div>'; // .gacct-op-quote-form
	}

	// ---- État 5 : consigne selon la décision du client. ----
	if ( 5 === $state && 'refused' === $decision['decision'] ) {
		if ( 'return' === $decision['mode'] ) {
			echo '<div class="gacct-op-warning">' . esc_html__( 'Aucun travail supplémentaire : préparer le RETOUR du matériel au client (adresse de la commande), puis clore l\'intervention.', 'gestion-atelier-cct' ) . '</div>';
		} else {
			echo '<p class="gacct-op-muted">' . esc_html__( 'Réalisez uniquement les prestations initialement commandées, puis « Intervention terminée, demander le solde ».', 'gestion-atelier-cct' ) . '</p>';
		}
	} elseif ( 5 === $state && 'accepted' === $decision['decision'] ) {
		echo '<p class="gacct-op-muted">' . esc_html__( 'Devis validé : réalisez les travaux complémentaires, puis « Intervention terminée, demander le solde ».', 'gestion-atelier-cct' ) . '</p>';
	}

	echo '</div>'; // .gacct-op-quote-card
}

/**
 * Carte « Facturation & suppléments » (états 2 à 6, commande non annulée) :
 * l'opérateur ajuste la facture sans passer par le devis — produits du
 * catalogue (toutes catégories hors frais de port), lignes libres et REMISES
 * (montants négatifs). Aucun email client, notes de commande signées ; tout
 * s'ajoute (ou se retranche) au solde de fin d'intervention (API Kojito).
 */
function gacct_op_render_billing_card( $revision_id, array $revision, $order, $state ) {
	if ( ! $order || ! function_exists( 'gacct_billing_add_lines' ) ) {
		return;
	}

	if ( $state < 2 || $state > 6 || $order->has_status( array( 'cancelled', 'refunded', 'trash' ) ) ) {
		return;
	}

	$currency = array( 'currency' => $order->get_currency() );

	// Montants : API Kojito uniquement, aucun recalcul (mêmes sources que view-order).
	$total_due = gacct_kojito_total_initial( $order );
	$deposit   = gacct_quote_deposit_paid( $order );
	$balance   = round( max( 0, $total_due - $deposit ), wc_get_price_decimals() );

	$items = gacct_billing_items( $order );

	echo '<div class="gacct-op-card gacct-op-billing-card">';
	echo '<h2>' . esc_html__( 'Facturation & suppléments', 'gestion-atelier-cct' ) . '</h2>';
	echo '<div class="gacct-op-feedback gacct-op-billing-feedback" aria-live="polite"></div>';

	// ---- Rappel des montants (TTC). ----
	echo '<dl class="gacct-op-facts">';
	echo '<div><dt>' . esc_html__( 'Total dû (TTC)', 'gestion-atelier-cct' ) . '</dt><dd>' . wp_kses_post( wc_price( $total_due, $currency ) ) . '</dd></div>';
	echo '<div><dt>' . esc_html__( 'Acompte réglé', 'gestion-atelier-cct' ) . '</dt><dd>' . wp_kses_post( wc_price( $deposit, $currency ) ) . '</dd></div>';
	echo '<div><dt>' . esc_html__( 'Solde estimé', 'gestion-atelier-cct' ) . '</dt><dd>' . wp_kses_post( wc_price( $balance, $currency ) ) . '</dd></div>';
	echo '</dl>';

	// ---- Lignes de facturation déjà ajoutées. ----
	if ( $items ) {
		echo '<ul class="gacct-op-items gacct-op-billing-lines">';
		foreach ( $items as $item_id => $item ) {
			$line = gacct_kojito_montant_ligne( $item );
			echo '<li' . ( $line < 0 ? ' class="is-discount"' : '' ) . '>';
			echo '<span class="gacct-op-item-name">' . esc_html( $item->get_name() )
				. ( $item->get_quantity() > 1 ? ' × ' . (int) $item->get_quantity() : '' ) . '</span>';
			echo '<span class="gacct-op-item-total">' . wp_kses_post( wc_price( $line, $currency ) )
				. ' <button type="button" class="gacct-op-quote-del" data-op-action="billing-remove" data-item-id="' . esc_attr( $item_id ) . '" aria-label="' . esc_attr__( 'Retirer cette ligne de la facture', 'gestion-atelier-cct' ) . '">×</button></span>';
			echo '</li>';
		}
		echo '</ul>';
	}

	// ---- Éditeur (motif de la carte devis). ----
	$products = gacct_billing_products();

	echo '<div class="gacct-op-billing-form">';
	echo '<script type="application/json" data-bill-products>' . wp_json_encode( $products ) . '</script>';

	echo '<table class="gacct-op-quote-table gacct-op-billing-table"><thead><tr>'
		. '<th>' . esc_html__( 'Prestation', 'gestion-atelier-cct' ) . '</th>'
		. '<th class="col-qty">' . esc_html__( 'Qté', 'gestion-atelier-cct' ) . '</th>'
		. '<th class="col-price">' . esc_html__( 'PU TTC', 'gestion-atelier-cct' ) . '</th>'
		. '<th class="col-total">' . esc_html__( 'Total', 'gestion-atelier-cct' ) . '</th>'
		. '<th class="col-del"></th>'
		. '</tr></thead><tbody data-bill-rows></tbody></table>';

	echo '<div class="gacct-op-quote-add">';
	echo '<button type="button" class="button button-small" data-op-action="bill-add-catalog">+ ' . esc_html__( 'Prestation du catalogue', 'gestion-atelier-cct' ) . '</button> ';
	echo '<button type="button" class="button button-small" data-op-action="bill-add-free">+ ' . esc_html__( 'Ligne libre (ou remise)', 'gestion-atelier-cct' ) . '</button>';
	echo '</div>';

	echo '<p class="gacct-op-quote-total">' . esc_html__( 'Total des lignes à ajouter :', 'gestion-atelier-cct' ) . ' <strong data-bill-total>0,00 €</strong></p>';

	echo '<button type="button" class="button button-primary" data-op-action="billing-add">' . esc_html__( 'Ajouter à la facture', 'gestion-atelier-cct' ) . '</button>';
	echo '<p class="gacct-op-muted">' . esc_html__( 'Remise : ligne libre avec un montant négatif. Aucun email n\'est envoyé au client : chaque mouvement est journalisé en note de commande. Le montant s\'ajoute (ou se retranche) au solde de fin d\'intervention.', 'gestion-atelier-cct' ) . '</p>';

	echo '</div>'; // .gacct-op-billing-form
	echo '</div>'; // .gacct-op-billing-card
}

/**
 * Écran fiche : une colonne mobile, 2 colonnes >= 1024 px.
 *
 * @param int $revision_id ID du CCT revision.
 */
function gacct_op_render_fiche_screen( $revision_id ) {
	$revision_id = absint( $revision_id );
	$revision    = jwcct_get_cct_item( JWCCT_CCT_REVISION, $revision_id );

	if ( ! $revision ) {
		echo '<div class="wrap gacct-op gacct-op-fiche">';
		echo '<p class="gacct-op-back"><a href="' . esc_url( gacct_op_console_url( 0, array( 'view' => 'list' ) ) ) . '">&larr; ' . esc_html__( 'Interventions', 'gestion-atelier-cct' ) . '</a></p>';
		echo '<div class="gacct-op-card"><h2>' . esc_html__( 'Dossier introuvable', 'gestion-atelier-cct' ) . '</h2>';
		echo '<p>' . esc_html__( 'Aucune fiche ne correspond à cet identifiant.', 'gestion-atelier-cct' ) . '</p></div></div>';
		return;
	}

	$state       = absint( $revision['etat_de_la_commande'] ?? 0 );
	$labels      = gacct_op_state_labels();
	$state_label = isset( $labels[ $state ] ) ? $labels[ $state ] : (string) $state;
	$order       = gacct_op_get_order_for_revision( $revision );
	$slot        = gacct_op_fiche_get_slot( $revision );

	// État 5 : le libellé se précise selon la décision du client sur le devis.
	if ( 5 === $state ) {
		$state_label .= gacct_state5_suffix( $order );
	}

	$is_cancelled = $order && $order->has_status( array( 'cancelled', 'refunded', 'trash' ) );

	// Dossier incomplet (CDC §4.4) : bandeau + verrou du passage en intervention.
	$is_incomplete = ( '1' === (string) ( $revision['dossier_incomplet'] ?? '' ) );
	$reception_url = gacct_op_console_url( 0, array( 'view' => 'reception', 'rev' => $revision_id ) );

	// Mise en attente (drapeau opérateur, pas un état) : badge + bandeau + actions.
	$hold = gacct_hold_info( $revision );

	echo '<div class="wrap gacct-op gacct-op-fiche" data-revision-id="' . esc_attr( $revision_id ) . '">';

	// 1. Lien retour.
	echo '<p class="gacct-op-back"><a href="' . esc_url( gacct_op_console_url( 0, array( 'view' => 'list' ) ) ) . '">&larr; ' . esc_html__( 'Interventions', 'gestion-atelier-cct' ) . '</a></p>';

	// Repère des notices de l'admin : sans lui, WordPress les glisse sous le
	// premier titre h2 de la page, c'est-à-dire DANS une carte de la fiche
	// (vu dans « Avancement », correction n°6 du 26/11/2026).
	echo '<hr class="wp-header-end">';

	echo '<div class="gacct-op-fiche-grid">';
	echo '<div class="gacct-op-fiche-main">';

	// ---------------------------------------------------------------- En-tête.
	echo '<div class="gacct-op-card gacct-op-head">';

	$reference = $order ? $order->get_order_number() : sprintf( __( 'Dossier #%d', 'gestion-atelier-cct' ), $revision_id );
	echo '<div class="gacct-op-head-top">';
	echo '<span class="gacct-op-ref">' . esc_html( $reference ) . '</span> ';
	echo '<span class="gacct-op-badge etat-' . esc_attr( $state ) . '">' . esc_html( $state_label ) . '</span>';
	if ( $hold['active'] ) {
		echo ' <span class="gacct-op-badge gacct-op-badge-hold">' . esc_html__( 'En attente', 'gestion-atelier-cct' ) . '</span>';
	}
	if ( $is_cancelled ) {
		echo ' <span class="gacct-op-badge gacct-op-badge-cancelled">' . esc_html__( 'Commande annulée', 'gestion-atelier-cct' ) . '</span>';
	}
	echo '</div>';

	// Dossier sans commande (repris de l'ancien site) : rapports, clôture et
	// réexpédition restent possibles (retour Hervé du 23/09, 28/09/2026).
	if ( ! $order ) {
		echo '<div class="gacct-op-warning">' . esc_html__( 'Aucune commande liée à ce dossier (intervention reprise de l\'ancien site) : pas d\'e-mail client ni de facturation ; rapports, clôture et réexpédition restent possibles.', 'gestion-atelier-cct' ) . '</div>';
	}

	// Bandeau « dossier incomplet » (CDC §4.4).
	if ( $is_incomplete ) {
		$missing_items = gacct_op_missing_items( $revision );

		echo '<div class="gacct-op-warning gacct-op-incomplete">';
		echo '<strong>' . esc_html__( 'Dossier incomplet', 'gestion-atelier-cct' ) . '</strong>, ' . esc_html__( 'éléments manquants :', 'gestion-atelier-cct' ) . ' ';
		echo esc_html( $missing_items ? implode( ', ', $missing_items ) : __( '(liste non renseignée)', 'gestion-atelier-cct' ) );
		echo ' <a class="gacct-op-incomplete-link" href="' . esc_url( $reception_url ) . '">' . esc_html__( 'Compléter la réception', 'gestion-atelier-cct' ) . '</a>';
		echo '</div>';
	}

	// Bandeau « dossier en attente » (drapeau opérateur).
	if ( $hold['active'] ) {
		echo '<div class="gacct-op-warning gacct-op-hold-banner">';
		echo '<strong>' . esc_html__( 'Dossier en attente', 'gestion-atelier-cct' ) . '</strong>, ' . esc_html__( 'motif :', 'gestion-atelier-cct' ) . ' ';
		echo esc_html( '' !== $hold['motif'] ? $hold['motif'] : __( '(non renseigné)', 'gestion-atelier-cct' ) );
		echo '</div>';
	}

	// État 1 : accès direct à la vue réception du dossier.
	if ( 1 === $state ) {
		echo '<p class="gacct-op-reception-cta"><a href="' . esc_url( $reception_url ) . '">' . esc_html__( 'Réceptionner ce colis', 'gestion-atelier-cct' ) . ' &rarr;</a></p>';
	}

	echo '<dl class="gacct-op-facts">';

	if ( $order ) {
		$client = trim( $order->get_billing_first_name() . ' ' . $order->get_billing_last_name() );
		$phone  = $order->get_billing_phone();
		$email  = $order->get_billing_email();

		echo '<div><dt>' . esc_html__( 'Client', 'gestion-atelier-cct' ) . '</dt><dd>' . esc_html( $client ? $client : '—' ) . '</dd></div>';

		echo '<div><dt>' . esc_html__( 'Téléphone', 'gestion-atelier-cct' ) . '</dt><dd>';
		echo $phone ? '<a href="' . esc_url( 'tel:' . preg_replace( '/[^0-9+]/', '', $phone ) ) . '">' . esc_html( $phone ) . '</a>' : '—';
		echo '</dd></div>';

		echo '<div><dt>' . esc_html__( 'Email', 'gestion-atelier-cct' ) . '</dt><dd>';
		echo $email ? '<a href="' . esc_url( 'mailto:' . $email ) . '">' . esc_html( $email ) . '</a>' : '—';
		echo '</dd></div>';

		// Adresses de la commande (demande de Cyrille, compta ; retour Hervé du
		// 08/09, 28/09/2026). Produit « Retrait atelier » : badge à la place de
		// l'adresse de livraison. IDs filtrables : gacct_pickup_product_ids.
		$billing_addr  = (string) $order->get_formatted_billing_address();
		$shipping_addr = (string) $order->get_formatted_shipping_address();
		$pickup_ids    = array_map( 'absint', (array) apply_filters( 'gacct_pickup_product_ids', array( 20 ) ) );
		$is_pickup     = false;

		foreach ( $order->get_items() as $item ) {
			if ( in_array( (int) $item->get_product_id(), $pickup_ids, true )
				|| in_array( (int) $item->get_variation_id(), $pickup_ids, true )
				|| false !== stripos( (string) $item->get_name(), 'retrait atelier' ) ) {
				$is_pickup = true;
				break;
			}
		}

		echo '<div><dt>' . esc_html__( 'Adresse de facturation', 'gestion-atelier-cct' ) . '</dt><dd>' . ( '' !== $billing_addr ? wp_kses_post( $billing_addr ) : '–' ) . '</dd></div>';

		echo '<div><dt>' . esc_html__( 'Adresse de livraison', 'gestion-atelier-cct' ) . '</dt><dd>';
		if ( $is_pickup ) {
			echo '<span class="gacct-op-badge gacct-op-badge-pickup">' . esc_html__( 'Retrait à l\'atelier', 'gestion-atelier-cct' ) . '</span>';
		} elseif ( '' !== $shipping_addr ) {
			echo wp_kses_post( $shipping_addr );
		} else {
			echo '<span class="gacct-op-muted">' . esc_html__( 'identique à la facturation', 'gestion-atelier-cct' ) . '</span>';
		}
		echo '</dd></div>';
	}

	$materiel = array_filter( array(
		$revision['marque'] ?? '',
		$revision['modele'] ?? '',
		$revision['taille'] ?? '',
		$revision['couleur'] ?? '',
	) );
	// Vente seule (commande de suspente) : ni voile ni créneau, on nomme le
	// dossier et ses prestations (gacct-vente-seule.php, 05/10/2026).
	$vente_seule = $order && function_exists( 'gacct_vente_seule_commande' ) && gacct_vente_seule_commande( $order );
	if ( ! $materiel && $vente_seule ) {
		$materiel = array( gacct_vente_seule_libelle() . ' : ' . gacct_vente_seule_prestations( $order ) );
	}
	echo '<div><dt>' . esc_html__( 'Matériel', 'gestion-atelier-cct' ) . '</dt><dd>' . esc_html( $materiel ? implode( ' · ', $materiel ) : '—' ) . '</dd></div>';

	$serial = trim( (string) ( $revision['numero_de_serie'] ?? '' ) );
	echo '<div><dt>' . esc_html__( 'N° de série', 'gestion-atelier-cct' ) . '</dt><dd>' . esc_html( $serial ? $serial : '—' ) . '</dd></div>';

	$ptv = trim( (string) ( $revision['p_t_v'] ?? '' ) );
	echo '<div><dt>' . esc_html__( 'PTV', 'gestion-atelier-cct' ) . '</dt><dd>' . esc_html( $ptv ? gacct_format_ptv( $ptv ) : '—' ) . '</dd></div>';

	// Envoi déclaré par le client (transporteur + n° de suivi, gacct-shipping.php).
	$ship = function_exists( 'gacct_ship_info' ) ? gacct_ship_info( $revision ) : null;
	if ( $ship ) {
		echo '<div><dt>' . esc_html__( 'Envoi client', 'gestion-atelier-cct' ) . '</dt><dd>';
		$ship_text = trim( $ship['carrier_label'] . ' ' . sprintf( __( 'n° %s', 'gestion-atelier-cct' ), $ship['number'] ) );
		echo $ship['url']
			? '<a href="' . esc_url( $ship['url'] ) . '" target="_blank" rel="noopener">' . esc_html( $ship_text ) . '</a>'
			: esc_html( $ship_text );
		echo '</dd></div>';
	}

	echo '<div><dt>' . esc_html__( 'Créneau', 'gestion-atelier-cct' ) . '</dt><dd>';
	if ( $vente_seule ) {
		echo esc_html__( 'Sans créneau, traitée dès réception', 'gestion-atelier-cct' );
	} elseif ( $slot && ! empty( $slot['date_reservee'] ) ) {
		$ts = is_numeric( $slot['date_reservee'] ) ? (int) $slot['date_reservee'] : strtotime( $slot['date_reservee'] );
		echo esc_html( date_i18n( get_option( 'date_format' ), $ts ) );
		if ( ! empty( $slot['duree_totale_commande'] ) ) {
			echo ' · ' . esc_html( sprintf( __( 'durée %s', 'gestion-atelier-cct' ), $slot['duree_totale_commande'] ) );
		}
		// Créneau futur, matériel à l'atelier (états 2 à 6) : l'atelier peut
		// faire le dossier maintenant et libérer le créneau (11/09/2026).
		$slot_state = absint( $revision['etat_de_la_commande'] ?? 0 );
		if ( $slot_state >= 2 && $slot_state <= 6 && function_exists( 'gacct_op_future_slot' ) && gacct_op_future_slot( absint( $revision['_ID'] ) ) ) {
			echo ' <button type="button" class="button button-small" data-op-action="advance-slot" data-slot-date="' . esc_attr( date_i18n( get_option( 'date_format' ), $ts ) ) . '">'
				. esc_html__( 'Passer ce dossier aujourd\'hui', 'gestion-atelier-cct' ) . '</button>';
			echo '<span class="description" style="display:block">' . esc_html__( 'Libère le créneau réservé et date l\'intervention d\'aujourd\'hui.', 'gestion-atelier-cct' ) . '</span>';
		}
		if ( 'publish' !== (string) ( $slot['cct_status'] ?? 'publish' ) ) {
			echo ' <span class="gacct-op-muted">' . esc_html__( '(créneau libéré)', 'gestion-atelier-cct' ) . '</span>';
		}
	} else {
		echo esc_html__( 'Aucun créneau (libéré ou non planifié)', 'gestion-atelier-cct' );
	}

	// Replanifier depuis la fiche (retour Hervé du 15/09, 28/09/2026) : états
	// 0 à 2, et 9 « Sans suite » (occupation en brouillon, invisible du
	// Planning : la fiche est la seule porte de reprise pour l'atelier).
	// À partir de 3 : replanification réservée à l'admin, via le Planning.
	$can_reschedule = $slot && ! empty( $slot['_ID'] ) && ! $is_cancelled && ! $vente_seule
		&& ( $state <= 2 || ( defined( 'GACCT_STATE_SANS_SUITE' ) && GACCT_STATE_SANS_SUITE === (int) $state ) );

	if ( $can_reschedule ) {
		$is_state9 = defined( 'GACCT_STATE_SANS_SUITE' ) && GACCT_STATE_SANS_SUITE === (int) $state;

		echo '<div class="gacct-op-reschedule-form" data-occupation-id="' . esc_attr( absint( $slot['_ID'] ) ) . '">';
		echo '<label class="gacct-op-label" for="gacct-op-reschedule-date">' . esc_html( $is_state9 ? __( 'Reprendre le dossier : nouvelle date', 'gestion-atelier-cct' ) : __( 'Replanifier : nouvelle date', 'gestion-atelier-cct' ) ) . '</label>';
		echo '<span class="gacct-op-reschedule-row">';
		echo '<input type="date" id="gacct-op-reschedule-date" data-op-field="reschedule-date" min="' . esc_attr( wp_date( 'Y-m-d' ) ) . '">';
		echo '<button type="button" class="button button-small" data-op-action="reschedule-slot">' . esc_html__( 'Replanifier', 'gestion-atelier-cct' ) . '</button>';
		echo '</span>';
		echo '<label class="gacct-op-check"><input type="checkbox" data-op-field="reschedule-notify"' . checked( ! $is_state9, true, false ) . '> ' . esc_html__( 'Prévenir le client par e-mail', 'gestion-atelier-cct' ) . '</label>';
		if ( $is_state9 ) {
			echo '<span class="description" style="display:block">' . esc_html__( 'Le dossier reviendra en « En attente de réception » sur la nouvelle date (le jour même est accepté si le colis est arrivé).', 'gestion-atelier-cct' ) . '</span>';
		}
		echo '<span class="gacct-op-feedback gacct-op-slot-feedback" aria-live="polite"></span>';
		echo '</div>';
	}
	echo '</dd></div>';

	// « Réalisé par ».
	$operator_id = absint( $revision['operateur_id'] ?? 0 );
	$choices     = gacct_op_operator_choices();

	echo '<div class="gacct-op-fact-operator"><dt>' . esc_html__( 'Réalisé par', 'gestion-atelier-cct' ) . '</dt><dd>';
	echo '<span class="gacct-op-operator-row">';
	echo '<select data-op-field="operator" aria-label="' . esc_attr__( 'Opérateur ayant réalisé l\'intervention', 'gestion-atelier-cct' ) . '">';
	echo '<option value="0">' . esc_html__( '—', 'gestion-atelier-cct' ) . '</option>';
	foreach ( $choices as $uid => $name ) {
		echo '<option value="' . esc_attr( $uid ) . '"' . selected( $operator_id, $uid, false ) . '>' . esc_html( $name ) . '</option>';
	}
	echo '</select> ';
	echo '<button type="button" class="button button-small" data-op-action="set-operator">' . esc_html__( 'Enregistrer', 'gestion-atelier-cct' ) . '</button>';
	echo '</span>';
	echo '<span class="gacct-op-operator-feedback" aria-live="polite"></span>';
	echo '</dd></div>';

	echo '</dl>';

	// Outils de l'en-tête (28/09/2026) : bon d'intervention imprimable depuis
	// la fiche (retour Hervé du 08/09 : l'atelier l'imprime quand le client ne
	// l'a pas fait) et modification du matériel (retour du 15/09).
	echo '<div class="gacct-op-head-tools">';
	if ( $order && ! $is_cancelled && function_exists( 'gacct_wo_print_url' ) ) {
		echo '<a class="button" href="' . esc_url( gacct_wo_print_url( $order ) ) . '" target="_blank" rel="noopener">' . esc_html__( 'Imprimer le bon d\'intervention', 'gestion-atelier-cct' ) . '</a>';
		if ( function_exists( 'gacct_wo_pdf_url' ) ) {
			echo '<a class="button" href="' . esc_url( gacct_wo_pdf_url( $order ) ) . '" target="_blank" rel="noopener">' . esc_html__( 'Télécharger (PDF)', 'gestion-atelier-cct' ) . '</a>';
		}
	}
	echo '<button type="button" class="button" data-op-action="toggle-materiel" aria-expanded="false">' . esc_html__( 'Modifier le matériel', 'gestion-atelier-cct' ) . '</button>';
	echo '</div>';

	$materiel_fields = array(
		'marque'          => __( 'Marque', 'gestion-atelier-cct' ),
		'modele'          => __( 'Modèle', 'gestion-atelier-cct' ),
		'taille'          => __( 'Taille', 'gestion-atelier-cct' ),
		'couleur'         => __( 'Couleur', 'gestion-atelier-cct' ),
		'p_t_v'           => __( 'PTV', 'gestion-atelier-cct' ),
		'numero_de_serie' => __( 'N° de série', 'gestion-atelier-cct' ),
	);

	echo '<div class="gacct-op-materiel-form" hidden>';
	echo '<div class="gacct-op-materiel-grid">';
	foreach ( $materiel_fields as $key => $label ) {
		echo '<label class="gacct-op-materiel-field"><span class="gacct-op-label">' . esc_html( $label ) . '</span>';
		echo '<input type="text" data-materiel-field="' . esc_attr( $key ) . '" value="' . esc_attr( trim( (string) ( $revision[ $key ] ?? '' ) ) ) . '"></label>';
	}
	echo '</div>';
	echo '<p class="gacct-op-muted">' . esc_html__( 'Marque, taille et n° de série sont enregistrés en capitales. Les changements sont journalisés dans la commande.', 'gestion-atelier-cct' ) . '</p>';
	echo '<button type="button" class="button button-primary" data-op-action="save-materiel">' . esc_html__( 'Enregistrer', 'gestion-atelier-cct' ) . '</button>';
	echo '<div class="gacct-op-feedback gacct-op-materiel-feedback" aria-live="polite"></div>';
	echo '</div>';

	echo '</div>'; // .gacct-op-head

	// ---------------------------------------------------------------- Commentaire du client.
	// Remonté en tête de fiche (correction n°6 du 26/11/2026) : il était
	// noyé en bas du cadre « Prestations commandées ». Aussi sur le bon.
	if ( ! empty( $revision['commentaire_commande'] ) ) {
		echo '<div class="gacct-op-card gacct-op-client-comment">';
		echo '<h2>' . esc_html__( 'Commentaire du client', 'gestion-atelier-cct' ) . '</h2>';
		echo '<p>' . nl2br( esc_html( $revision['commentaire_commande'] ) ) . '</p>';
		echo '</div>';
	}

	// ---------------------------------------------------------------- Frise 0→8.
	// L'état 9 « Sans suite » est terminal HORS frise : encart dédié à la place.
	echo '<div class="gacct-op-card gacct-op-steps-card">';
	echo '<h2>' . esc_html__( 'Avancement', 'gestion-atelier-cct' ) . '</h2>';

	if ( defined( 'GACCT_STATE_SANS_SUITE' ) && GACCT_STATE_SANS_SUITE === (int) $state ) {
		echo '<p><span class="gacct-op-badge etat-9">' . esc_html__( 'Sans suite', 'gestion-atelier-cct' ) . '</span></p>';
		echo '<p class="description">' . esc_html__( 'Matériel jamais reçu : le créneau a été libéré, l’acompte reste acquis, la commande n’est ni annulée ni remboursée. Pour reprendre ce dossier, replanifiez-le ci-dessus (bloc Créneau) : il reviendra en « En attente de réception » sur la nouvelle date.', 'gestion-atelier-cct' ) . '</p>';
	} else {
		echo '<ol class="gacct-op-steps">';
		foreach ( $labels as $i => $label ) {
			if ( defined( 'GACCT_STATE_SANS_SUITE' ) && GACCT_STATE_SANS_SUITE === (int) $i ) {
				continue;
			}
			$class = 'gacct-op-step';
			if ( $i < $state ) {
				$class .= ' done';
			} elseif ( $i === $state ) {
				$class .= ' current';
			}
			if ( 5 === $i ) {
				$label .= gacct_state5_suffix( $order );
			}
			echo '<li class="' . esc_attr( $class ) . '"><span class="gacct-op-step-dot">' . esc_html( $i ) . '</span><span class="gacct-op-step-label">' . esc_html( $label ) . '</span></li>';
		}
		echo '</ol>';
	}

	echo '</div>';

	// ---------------------------------------------------------------- Actions.
	echo '<div class="gacct-op-card gacct-op-actions-card">';
	echo '<h2>' . esc_html__( 'Actions', 'gestion-atelier-cct' ) . '</h2>';
	echo '<div class="gacct-op-feedback" aria-live="polite"></div>';

	// Sans commande (28/09/2026, retour Hervé du 23/09) : plus de verrou
	// global. Seules la clôture 3→7 et la réexpédition 7→8 sont proposées ;
	// devis, facturation, forçages, attente et annulation exigent une commande.
	if ( ! $order ) {
		echo '<p class="gacct-op-muted">' . esc_html__( 'Aucune commande liée : pas d\'e-mail au client, actions limitées à la clôture du dossier et à la réexpédition.', 'gestion-atelier-cct' ) . '</p>';
	}

	{
		$allowed   = $order ? gacct_op_allowed_transitions() : array();
		$forceable = $order ? gacct_op_forceable_transitions() : array();
		$has_action = false;

		// Sans commande, état 3 : clôture directe (rapport déposé obligatoire,
		// contrôlé par gacct_op_change_state).
		if ( ! $order && 3 === $state ) {
			$has_action = true;
			echo '<button type="button" class="button button-primary" data-op-action="change-state" data-state="7" data-confirm-text="' . esc_attr__( 'Clore ce dossier ? Le rapport doit avoir été déposé dans la carte « Rapports de contrôle ».', 'gestion-atelier-cct' ) . '">' . esc_html__( 'Clore le dossier (rapport disponible)', 'gestion-atelier-cct' ) . '</button>';
		}

		if ( ! empty( $allowed[ $state ] ) ) {
			foreach ( $allowed[ $state ] as $target => $action_label ) {
				if ( 4 === $target && 3 === $state ) {
					continue; // 3→4 passe par la carte « Devis complémentaire » ci-dessous.
				}
				if ( 8 === $target ) {
					continue; // 7→8 passe par le formulaire « Expédition retour » ci-dessous.
				}
				$has_action = true;

				// Dossier incomplet : le démarrage de l'intervention exige un motif de déblocage (CDC §4.4).
				if ( 3 === $target && $is_incomplete ) {
					echo '<div class="gacct-op-force">';
					echo '<button type="button" class="button button-primary" data-op-action="toggle-force" aria-expanded="false">' . esc_html( $action_label ) . '…</button>';
					echo '<div class="gacct-op-force-form" hidden>';
					echo '<p class="gacct-op-muted">' . esc_html__( 'Dossier incomplet : des éléments attendus ne sont pas arrivés.', 'gestion-atelier-cct' ) . '</p>';
					echo '<label class="gacct-op-label">' . esc_html__( 'Motif de déblocage (obligatoire, journalisé)', 'gestion-atelier-cct' ) . '</label>';
					echo '<textarea rows="2" data-op-field="unlock-reason"></textarea>';
					echo '<button type="button" class="button button-primary" data-op-action="change-state" data-state="' . esc_attr( $target ) . '" data-unlock="1">' . esc_html__( 'Débloquer et lancer l\'intervention', 'gestion-atelier-cct' ) . '</button>';
					echo '</div></div>';
					continue;
				}

				echo '<button type="button" class="button button-primary" data-op-action="change-state" data-state="' . esc_attr( $target ) . '">' . esc_html( $action_label ) . '</button>';
			}
		}

		// Le dépôt / la génération des rapports vit désormais dans la carte
		// « Rapports de contrôle » ci-dessous (états 3 à 6).

		// 7→8 : réexpédition du matériel, suivi transporteur obligatoire.
		if ( 7 === $state ) {
			$has_action = true;
			$suivi_pre  = trim( (string) ( $revision['suivi_transporteur'] ?? '' ) );

			echo '<div class="gacct-op-ship-form">';
			echo '<label class="gacct-op-label" for="gacct-op-tracking">' . esc_html__( 'Suivi transporteur (numéro ou lien, obligatoire)', 'gestion-atelier-cct' ) . '</label>';
			echo '<input type="text" id="gacct-op-tracking" data-op-field="tracking" value="' . esc_attr( $suivi_pre ) . '" placeholder="' . esc_attr__( 'Ex. : 6A12345678901 ou https://…', 'gestion-atelier-cct' ) . '">';
			echo '<button type="button" class="button button-primary" data-op-action="change-state" data-state="8" data-tracking="1">' . esc_html__( 'Matériel réexpédié', 'gestion-atelier-cct' ) . '</button>';
			echo '<p class="gacct-op-muted">' . esc_html( $order ? __( 'Le client reçoit un email avec le lien de suivi.', 'gestion-atelier-cct' ) : __( 'Aucune commande liée : aucun e-mail n\'est envoyé.', 'gestion-atelier-cct' ) ) . '</p>';

			// Retrait à la boutique (retour Hervé du 16/09, 28/09/2026) : passe en 8
			// avec le marqueur en guise de suivi ; e-mail « matériel remis » à la place
			// de l'e-mail de suivi colis.
			if ( function_exists( 'gacct_op_pickup_marker' ) ) {
				echo '<p class="gacct-op-pickup-row"><span class="gacct-op-muted">' . esc_html__( 'ou', 'gestion-atelier-cct' ) . '</span> ';
				echo '<button type="button" class="button" data-op-action="change-state" data-state="8" data-tracking-value="' . esc_attr( gacct_op_pickup_marker() ) . '" data-confirm-text="' . esc_attr__( 'Confirmer la remise en main propre à la boutique ? Le dossier passe en « Matériel réexpédié » sans suivi colis ; le client reçoit un e-mail de remise.', 'gestion-atelier-cct' ) . '">' . esc_html__( 'Remis en main propre à la boutique', 'gestion-atelier-cct' ) . '</button></p>';
			}
			echo '</div>';
		}

		// Renvoi d'email (états 4 et 6).
		if ( $order && array_key_exists( $state, gacct_op_resendable_states() ) ) {
			$has_action = true;
			echo '<button type="button" class="button" data-op-action="resend-email">' . esc_html__( 'Renvoyer l\'email au client', 'gestion-atelier-cct' ) . '</button>';
		}

		// État 6 : où en est la demande de solde (demande initiale + relances automatiques).
		if ( 6 === $state && $order && defined( 'GACCT_LC_META_BALANCE_REF' ) ) {
			$lc_settings = gacct_pay_settings();
			$balance_ref = (int) $order->get_meta( GACCT_LC_META_BALANCE_REF );
			$fmt         = get_option( 'date_format' );

			echo '<div class="gacct-op-balance-track">';
			echo '<p class="gacct-op-label">' . esc_html__( 'Suivi de la demande de solde', 'gestion-atelier-cct' ) . '</p>';
			echo '<ul class="gacct-op-muted">';

			if ( $balance_ref ) {
				/* translators: %s: date de la demande */
				echo '<li>' . esc_html( sprintf( __( 'Demande de solde envoyée le %s.', 'gestion-atelier-cct' ), wp_date( $fmt, $balance_ref ) ) ) . '</li>';
			} else {
				echo '<li>' . esc_html__( 'Demande de solde envoyée ; le chronomètre des relances démarre au prochain passage du cron horaire.', 'gestion-atelier-cct' ) . '</li>';
			}

			$rem2_sent = '';

			foreach ( array(
				array( GACCT_LC_META_BALANCE_REM1, (int) $lc_settings['balance_days_1'] ),
				array( GACCT_LC_META_BALANCE_REM2, (int) $lc_settings['balance_days_2'] ),
			) as $palier ) {
				$sent_at = (string) $order->get_meta( $palier[0] );

				if ( '' !== $sent_at ) {
					// Meta posée via current_time('mysql') : déjà en heure locale, pas de conversion de fuseau.
					/* translators: 1: palier en jours, 2: date d'envoi */
					echo '<li>' . esc_html( sprintf( __( 'Relance automatique J+%1$d : envoyée le %2$s.', 'gestion-atelier-cct' ), $palier[1], date_i18n( $fmt, strtotime( $sent_at ) ) ) ) . '</li>';

					if ( GACCT_LC_META_BALANCE_REM2 === $palier[0] ) {
						$rem2_sent = $sent_at;
					}
				} elseif ( $balance_ref ) {
					/* translators: 1: palier en jours, 2: date prévue */
					echo '<li>' . esc_html( sprintf( __( 'Relance automatique J+%1$d : prévue vers le %2$s.', 'gestion-atelier-cct' ), $palier[1], wp_date( $fmt, $balance_ref + $palier[1] * DAY_IN_SECONDS ) ) ) . '</li>';
				}
			}

			if ( '' !== $rem2_sent && $balance_ref ) {
				$days_waiting = max( 0, (int) floor( ( time() - $balance_ref ) / DAY_IN_SECONDS ) );
				/* translators: %d: jours d'attente */
				echo '<li><strong>' . esc_html( sprintf( __( 'Relances épuisées : le solde reste en attente depuis %d jours. Le dossier est signalé chaque matin dans le récapitulatif admin ; un appel est sans doute la prochaine étape.', 'gestion-atelier-cct' ), $days_waiting ) ) . '</strong></li>';
			}

			echo '</ul></div>';
		}

		// Transitions forçables : bouton + formulaire inline motif.
		if ( ! empty( $forceable[ $state ] ) ) {
			foreach ( $forceable[ $state ] as $target => $force_label ) {
				$has_action = true;
				echo '<div class="gacct-op-force">';
				echo '<button type="button" class="button" data-op-action="toggle-force" aria-expanded="false">' . esc_html( $force_label ) . '…</button>';
				echo '<div class="gacct-op-force-form" hidden>';
				echo '<label class="gacct-op-label">' . esc_html__( 'Motif (obligatoire, journalisé)', 'gestion-atelier-cct' ) . '</label>';
				echo '<textarea rows="2" data-op-field="force-reason"></textarea>';

				// Solde réglé hors ligne : date d'arrivée de l'argent (facture).
				if ( 6 === $state && 7 === $target ) {
					echo '<label class="gacct-op-label">' . esc_html__( 'Paiement reçu le', 'gestion-atelier-cct' ) . '</label>';
					echo '<input type="date" data-op-field="paid-date" value="' . esc_attr( current_time( 'Y-m-d' ) ) . '" max="' . esc_attr( current_time( 'Y-m-d' ) ) . '">';
				}

				// Forçage vers l'intervention d'un dossier incomplet : motif de déblocage en plus (CDC §4.4).
				$needs_unlock = ( 3 === $target && $is_incomplete );
				if ( $needs_unlock ) {
					echo '<label class="gacct-op-label">' . esc_html__( 'Motif de déblocage du dossier incomplet (obligatoire, journalisé)', 'gestion-atelier-cct' ) . '</label>';
					echo '<textarea rows="2" data-op-field="unlock-reason"></textarea>';
				}

				echo '<button type="button" class="button button-primary" data-op-action="change-state" data-state="' . esc_attr( $target ) . '" data-force="1" data-confirm="1"' . ( $needs_unlock ? ' data-unlock="1"' : '' ) . '>' . esc_html__( 'Confirmer le forçage', 'gestion-atelier-cct' ) . '</button>';
				echo '</div></div>';
			}
		}

		// États 6+ : lien du rapport pour l'atelier (le client ne le voit qu'à 7).
		if ( $state >= 6 ) {
			$rapport_ids = gacct_report_ids( $revision['rapport_pdf'] ?? '' );
			if ( $rapport_ids ) {
				foreach ( $rapport_ids as $rapport_index => $rapport_id ) {
					$libelle = $rapport_index > 0
						? sprintf( __( 'Voir le rapport PDF %d', 'gestion-atelier-cct' ), $rapport_index + 1 )
						: __( 'Voir le rapport PDF', 'gestion-atelier-cct' );
					echo '<p><a class="button" href="' . esc_url( gacct_report_download_url( $revision_id, $rapport_id ) ) . '" target="_blank" rel="noopener">' . esc_html( $libelle ) . '</a></p>';
				}
			} else {
				echo '<p class="gacct-op-muted">' . esc_html__( 'Rapport introuvable.', 'gestion-atelier-cct' ) . '</p>';
			}
		}

		// Aucun bouton : expliquer qui doit agir.
		if ( ! $has_action && 8 !== $state ) {
			$waiting = array(
				0 => __( 'En attente du paiement du client — rien à faire côté atelier.', 'gestion-atelier-cct' ),
				4 => __( 'En attente de la validation du devis par le client.', 'gestion-atelier-cct' ),
				6 => __( 'En attente du paiement du solde par le client.', 'gestion-atelier-cct' ),
			);
			$msg = isset( $waiting[ $state ] ) ? $waiting[ $state ] : __( 'Aucune action disponible pour cet état.', 'gestion-atelier-cct' );
			echo '<p class="gacct-op-muted">' . esc_html( $msg ) . '</p>';
		}

		// Mise en attente / reprise (drapeau, pas un état) — réunion du 06/08/2026.
		if ( $order && ! $is_cancelled ) {
			if ( $hold['active'] ) {
				echo '<div class="gacct-op-force gacct-op-hold-zone">';
				echo '<button type="button" class="button" data-op-action="toggle-force" aria-expanded="false">' . esc_html__( 'Reprendre le dossier', 'gestion-atelier-cct' ) . '…</button>';
				echo '<div class="gacct-op-force-form" hidden>';
				echo '<p class="gacct-op-muted">' . esc_html__( 'Le client reçoit un email l\'informant que son dossier reprend son cours.', 'gestion-atelier-cct' ) . '</p>';
				echo '<label class="gacct-op-label">' . esc_html__( 'Message pour le client (facultatif, envoyé dans l\'email)', 'gestion-atelier-cct' ) . '</label>';
				echo '<textarea rows="3" data-op-field="resume-message" placeholder="' . esc_attr__( 'Ex. : la pièce constructeur est arrivée, votre voile repasse en atelier cette semaine…', 'gestion-atelier-cct' ) . '"></textarea>';
				echo '<button type="button" class="button button-primary" data-op-action="resume">' . esc_html__( 'Reprendre le dossier et prévenir le client', 'gestion-atelier-cct' ) . '</button>';
				echo '</div></div>';
			} elseif ( $state >= 2 && $state <= 6 ) {
				echo '<div class="gacct-op-force gacct-op-hold-zone">';
				echo '<button type="button" class="button" data-op-action="toggle-force" aria-expanded="false">' . esc_html__( 'Mettre en attente', 'gestion-atelier-cct' ) . '…</button>';
				echo '<div class="gacct-op-force-form" hidden>';
				echo '<p class="gacct-op-muted">' . esc_html__( 'Signale au client que son dossier est en pause (ex. attente d\'une pièce constructeur). Le dossier reste dans son état actuel ; vous lèverez l\'attente vous-même.', 'gestion-atelier-cct' ) . '</p>';
				echo '<label class="gacct-op-label">' . esc_html__( 'Motif (obligatoire, envoyé au client dans l\'email)', 'gestion-atelier-cct' ) . '</label>';
				echo '<textarea rows="3" data-op-field="hold-motif" placeholder="' . esc_attr__( 'Ex. : nous attendons une pièce du constructeur, votre voile est en pause quelques jours…', 'gestion-atelier-cct' ) . '"></textarea>';
				echo '<button type="button" class="button button-primary" data-op-action="hold">' . esc_html__( 'Mettre en attente et prévenir le client', 'gestion-atelier-cct' ) . '</button>';
				echo '</div></div>';
			}
		}

		// Annulation du dossier (séparée), masquée si annulée ou dossier clos.
		if ( $order && ! $is_cancelled && $state < 7 ) {
			echo '<div class="gacct-op-cancel-zone">';
			echo '<button type="button" class="button-link button-link-delete" data-op-action="cancel">' . esc_html__( 'Annuler le dossier', 'gestion-atelier-cct' ) . '</button>';
			echo '</div>';
		}
	}

	echo '</div>'; // actions

	// ---------------------------------------------------------------- Devis complémentaire.
	gacct_op_render_quote_card( $revision_id, $revision, $order, $state );

	// ---------------------------------------------------------------- Facturation & suppléments.
	gacct_op_render_billing_card( $revision_id, $revision, $order, $state );

	// ---------------------------------------------------------------- Rapports de contrôle.
	if ( function_exists( 'gacct_report_render_card' ) ) {
		gacct_report_render_card( $revision_id, $revision, $order, $state );
	}

	// ---------------------------------------------------------------- Notes + journal.
	echo '<div class="gacct-op-card gacct-op-notes-card">';
	echo '<h2>' . esc_html__( 'Notes internes atelier', 'gestion-atelier-cct' ) . '</h2>';
	echo '<p class="gacct-op-muted">' . esc_html__( 'Visible de l\'atelier uniquement (sauf notes client).', 'gestion-atelier-cct' ) . '</p>';

	if ( $order ) {
		echo '<div class="gacct-op-note-form">';
		echo '<textarea rows="3" data-op-field="note" placeholder="' . esc_attr__( 'Votre note…', 'gestion-atelier-cct' ) . '"></textarea>';
		echo '<button type="button" class="button button-primary" data-op-action="add-note">' . esc_html__( 'Ajouter la note', 'gestion-atelier-cct' ) . '</button>';
		echo '</div>';

		$notes = wc_get_order_notes( array( 'order_id' => $order->get_id() ) );

		if ( $notes ) {
			echo '<ul class="gacct-op-journal">';
			foreach ( $notes as $note ) {
				echo '<li class="gacct-op-journal-item' . ( $note->customer_note ? ' is-customer' : '' ) . '">';
				echo '<div class="gacct-op-journal-meta">';
				echo '<span class="gacct-op-journal-date">' . esc_html( $note->date_created ? $note->date_created->date_i18n( 'd/m/Y H:i' ) : '' ) . '</span>';
				if ( $note->customer_note ) {
					echo ' <span class="gacct-op-badge gacct-op-badge-client">' . esc_html__( 'note client', 'gestion-atelier-cct' ) . '</span>';
				}
				echo '</div>';
				echo '<div class="gacct-op-journal-content">' . wp_kses_post( wpautop( $note->content ) ) . '</div>';
				echo '</li>';
			}
			echo '</ul>';
		} else {
			echo '<p class="gacct-op-muted">' . esc_html__( 'Aucune note pour l\'instant.', 'gestion-atelier-cct' ) . '</p>';
		}
	} else {
		echo '<p class="gacct-op-muted">' . esc_html__( 'Notes indisponibles sans commande liée.', 'gestion-atelier-cct' ) . '</p>';
	}

	echo '</div>'; // notes
	echo '</div>'; // .gacct-op-fiche-main

	// ================================================================ Latérale.
	echo '<div class="gacct-op-fiche-side">';

	// Paiements (lecture seule).
	echo '<div class="gacct-op-card">';
	echo '<h2>' . esc_html__( 'Paiements', 'gestion-atelier-cct' ) . '</h2>';

	if ( $order ) {
		$status_name = wc_get_order_status_name( $order->get_status() );
		if ( 'bacs' === $order->get_payment_method() && $order->has_status( array( 'on-hold', 'pending' ) ) ) {
			$status_name = __( 'En attente de virement', 'gestion-atelier-cct' );
		}

		// Acompte réellement réglé (meta Kojito) : le total de la commande, lui,
		// devient le reste à payer dès que le solde est demandé (Hervé, 29/09/2026).
		$deposit = function_exists( 'gacct_quote_deposit_paid' ) ? gacct_quote_deposit_paid( $order ) : (float) $order->get_total();

		echo '<dl class="gacct-op-facts">';
		$vente_seule = function_exists( 'gacct_vente_seule_commande' ) && gacct_vente_seule_commande( $order );
		echo '<div><dt>' . esc_html( $vente_seule ? __( 'Payé en totalité (sans intervention)', 'gestion-atelier-cct' ) : __( 'Acompte', 'gestion-atelier-cct' ) ) . '</dt><dd>' . wp_kses_post( wc_price( $deposit, array( 'currency' => $order->get_currency() ) ) ) . '</dd></div>';
		echo '<div><dt>' . esc_html__( 'Statut', 'gestion-atelier-cct' ) . '</dt><dd>' . esc_html( $status_name ) . '</dd></div>';
		if ( $order->get_payment_method_title() ) {
			echo '<div><dt>' . esc_html__( 'Méthode', 'gestion-atelier-cct' ) . '</dt><dd>' . esc_html( $order->get_payment_method_title() ) . '</dd></div>';
		}

		if ( function_exists( 'gacct_kojito_total_initial' ) ) {
			$total_initial = gacct_kojito_total_initial( $order );
			if ( $total_initial > 0 && abs( $total_initial - $deposit ) > 0.005 ) {
				echo '<div><dt>' . esc_html__( 'Total dû (acompte + solde)', 'gestion-atelier-cct' ) . '</dt><dd>' . wp_kses_post( wc_price( $total_initial, array( 'currency' => $order->get_currency() ) ) ) . '</dd></div>';
			}
		}

		$solde = $order->get_meta( '_kojito_solde_restant' );
		// Solde pris en charge par un tiers (commande groupée d'un club) : le
		// pilote ne paie rien, pas de lien de paiement (Régis, 09/12/2026).
		$tiers = function_exists( 'gacct_order_skip_automation' ) && gacct_order_skip_automation( $order, 'balance_request' );
		if ( '' !== $solde && null !== $solde ) {
			$label = $tiers ? __( 'Montant après remises (réglé par le club)', 'gestion-atelier-cct' ) : __( 'Solde restant', 'gestion-atelier-cct' );
			echo '<div><dt>' . esc_html( $label ) . '</dt><dd>' . wp_kses_post( wc_price( (float) $solde, array( 'currency' => $order->get_currency() ) ) );
			// Solde réglé (meta à 0) : plus de lien de paiement à proposer.
			if ( (float) $solde > 0 && ! $tiers ) {
				echo '<br><a href="' . esc_url( $order->get_checkout_payment_url() ) . '" target="_blank" rel="noopener">' . esc_html__( 'Lien de paiement du solde', 'gestion-atelier-cct' ) . '</a>';
			}
			echo '</dd></div>';
		}
		echo '</dl>';

		// Relance de paiement manuelle — mêmes conditions que gacct_op_manual_payment_reminder().
		$can_remind = ( 'bacs' === $order->get_payment_method() && $order->has_status( array( 'on-hold', 'pending' ) ) )
			|| $order->has_status( array( 'pending', 'failed' ) );

		if ( $can_remind ) {
			echo '<div class="gacct-op-feedback gacct-op-pay-feedback" aria-live="polite"></div>';
			if ( 'bacs' === $order->get_payment_method() && in_array( $order->get_status(), array( 'on-hold', 'pending' ), true ) ) {
				echo '<p><button type="button" class="button button-primary" data-op-action="confirm-deposit">' . esc_html__( 'Acompte encaissé (virement reçu)', 'gestion-atelier-cct' ) . '</button></p>';
			}
			echo '<p><button type="button" class="button" data-op-action="payment-reminder">' . esc_html__( 'Relancer le paiement maintenant', 'gestion-atelier-cct' ) . '</button></p>';
		}

		if ( current_user_can( 'manage_woocommerce' ) ) {
			echo '<p><a class="button" href="' . esc_url( $order->get_edit_order_url() ) . '" target="_blank" rel="noopener">' . esc_html__( 'Ouvrir la commande', 'gestion-atelier-cct' ) . '</a></p>';
		}
	} else {
		echo '<p class="gacct-op-muted">' . esc_html__( 'Aucune commande liée.', 'gestion-atelier-cct' ) . '</p>';
	}
	echo '</div>';

	// Expédition retour.
	echo '<div class="gacct-op-card">';
	echo '<h2>' . esc_html__( 'Expédition retour', 'gestion-atelier-cct' ) . '</h2>';
	$suivi = trim( (string) ( $revision['suivi_transporteur'] ?? '' ) );
	if ( $suivi && function_exists( 'gacct_op_is_pickup_tracking' ) && gacct_op_is_pickup_tracking( $suivi ) ) {
		echo '<p><span class="gacct-op-badge gacct-op-badge-pickup">' . esc_html( $suivi ) . '</span></p>';
	} elseif ( $suivi && preg_match( '#^https?://#i', $suivi ) ) {
		echo '<p><a class="button" href="' . esc_url( $suivi ) . '" target="_blank" rel="noopener">' . esc_html__( 'Suivre le colis', 'gestion-atelier-cct' ) . '</a></p>';
	} elseif ( $suivi ) {
		echo '<p>' . esc_html( $suivi ) . '</p>';
	} else {
		echo '<p class="gacct-op-muted">—</p>';
	}

	// État 8 : correction du suivi sans e-mail (retour Hervé du 16/09,
	// 28/09/2026). Bouton « Retrait à la boutique » : préremplit le marqueur.
	if ( 8 === $state ) {
		echo '<div class="gacct-op-tracking-form">';
		echo '<label class="gacct-op-label" for="gacct-op-tracking-edit">' . esc_html__( 'Modifier le suivi (numéro, lien ou mention)', 'gestion-atelier-cct' ) . '</label>';
		echo '<input type="text" id="gacct-op-tracking-edit" data-op-field="tracking-edit" value="' . esc_attr( $suivi ) . '">';
		echo '<p class="gacct-op-tracking-buttons">';
		if ( function_exists( 'gacct_op_pickup_marker' ) ) {
			echo '<button type="button" class="button button-small" data-op-action="tracking-pickup" data-tracking-value="' . esc_attr( gacct_op_pickup_marker() ) . '">' . esc_html__( 'Retrait à la boutique', 'gestion-atelier-cct' ) . '</button> ';
		}
		echo '<button type="button" class="button button-primary button-small" data-op-action="update-tracking">' . esc_html__( 'Mettre à jour le suivi', 'gestion-atelier-cct' ) . '</button>';
		echo '</p>';
		echo '<p class="gacct-op-muted">' . esc_html__( 'Aucun e-mail n\'est envoyé au client ; la modification est journalisée.', 'gestion-atelier-cct' ) . '</p>';
		echo '<div class="gacct-op-feedback gacct-op-tracking-feedback" aria-live="polite"></div>';
		echo '</div>';
	}
	echo '</div>';

	// Prestations commandées.
	echo '<div class="gacct-op-card">';
	echo '<h2>' . esc_html__( 'Prestations commandées', 'gestion-atelier-cct' ) . '</h2>';
	if ( $order && $order->get_items() ) {
		echo '<ul class="gacct-op-items">';
		foreach ( $order->get_items() as $item ) {
			$line = ( function_exists( 'gacct_kojito_montant_ligne' ) )
				? gacct_kojito_montant_ligne( $item )
				: (float) $item->get_total() + (float) $item->get_total_tax();
			echo '<li><span class="gacct-op-item-name">' . esc_html( $item->get_name() ) . '</span><span class="gacct-op-item-total">' . wp_kses_post( wc_price( $line, array( 'currency' => $order->get_currency() ) ) ) . '</span></li>';
		}
		echo '</ul>';
	} else {
		echo '<p class="gacct-op-muted">' . esc_html__( 'Aucune ligne de commande.', 'gestion-atelier-cct' ) . '</p>';
	}
	// Commentaire client : affiché en tête de fiche (carte dédiée).
	if ( ! empty( $revision['commentaire_reception'] ) ) {
		echo '<p class="gacct-op-muted gacct-op-reception-note"><strong>' . esc_html__( 'Commentaire de réception :', 'gestion-atelier-cct' ) . '</strong> ' . nl2br( esc_html( $revision['commentaire_reception'] ) ) . '</p>';
	}
	// Pièces jointes d'une demande de devis de réparation (gacct-reparation.php).
	do_action( 'gacct_op_fiche_apres_commentaires', $revision, $revision_id );
	echo '</div>';

	echo '</div>'; // side
	echo '</div>'; // grid
	echo '</div>'; // wrap
}
