<?php
/**
 * Récapitulatif par pilote d'une commande groupée (demande de Régis, 09/12/2026).
 *
 * Le club règle une seule commande ; ce tableau lui permet de dire à chaque
 * membre ce qu'il doit : une ligne par dossier (pilote, n° de commande,
 * matériel, contrôle, prix après remise club, suppléments, total), puis le
 * total du club. Consultable dans la console (onglet Clubs), imprimable
 * (ou enregistrable en PDF depuis le navigateur) et téléchargeable en tableur.
 *
 * Source : les dossiers des pilotes (même calcul que la commande à régler,
 * gacct_clubs_invoice_preview), avec le taux de remise club réellement
 * appliqué sur la commande quand elle existe. Le total est contrôlé contre la
 * commande à régler : un écart est signalé, jamais masqué.
 *
 * @package gacct-module-clubs
 */

defined( 'ABSPATH' ) || exit;

/** Commande à régler du lot, si elle existe et n'est pas annulée. */
function gacct_clubs_recap_invoice( array $lot ) {
	$order = (int) $lot['facture_order_id'] ? wc_get_order( (int) $lot['facture_order_id'] ) : null;
	return $order && ! $order->has_status( array( 'cancelled', 'trash', 'failed' ) ) ? $order : null;
}

/** Taux de remise club appliqué (celui de la commande à régler si elle existe). */
function gacct_clubs_recap_rate( array $lot, array $prev ) {
	$order = gacct_clubs_recap_invoice( $lot );
	if ( ! $order ) {
		return (float) $prev['rate'];
	}
	$meta = $order->get_meta( '_gacct_club_rate' );
	if ( '' !== (string) $meta ) {
		return (float) $meta;
	}
	$fee = 0.0;
	foreach ( $order->get_items( 'fee' ) as $f ) {
		$fee += (float) $f->get_total();
	}
	return $fee < 0 && $prev['base_ht'] > 0 ? round( -$fee / $prev['base_ht'] * 100, 2 ) : 0.0;
}

/**
 * Lignes du récapitulatif.
 *
 * @return array { rows: [ {pilote, commande, materiel, controle, prix, supplements: [ [nom, ttc] ], supp_total, total} ],
 *                 rate, total, port, invoice_total (null sans commande), ecart (string) }
 */
function gacct_clubs_recap( array $lot ) {
	$prev = gacct_clubs_invoice_preview( $lot );
	$rate = gacct_clubs_recap_rate( $lot, $prev );
	$rows = array();

	foreach ( $prev['lines'] as $l ) {
		$oid = (int) $l['order_id'];
		if ( ! isset( $rows[ $oid ] ) ) {
			$o             = wc_get_order( $oid );
			$rows[ $oid ] = array(
				'pilote'      => $l['pilote'],
				'commande'    => $o ? $o->get_order_number() : (string) $oid,
				'materiel'    => $l['materiel'],
				'controle'    => array(),
				'prix'        => 0.0,
				'supplements' => array(),
				'supp_total'  => 0.0,
				'total'       => 0.0,
			);
		}
		$ttc = (float) $l['ttc'];
		if ( $l['remise'] ) {
			$net                         = round( $ttc - $ttc * $rate / 100, 2 );
			$rows[ $oid ]['controle'][]  = $l['name'];
			$rows[ $oid ]['prix']       += $net;
			$rows[ $oid ]['total']      += $net;
		} else {
			$rows[ $oid ]['supplements'][] = array( $l['name'], $ttc );
			$rows[ $oid ]['supp_total']   += $ttc;
			$rows[ $oid ]['total']        += $ttc;
		}
	}

	$rows = array_values( $rows );
	usort( $rows, static function ( $a, $b ) {
		return array( remove_accents( mb_strtolower( $a['pilote'] ) ), $a['commande'] ) <=> array( remove_accents( mb_strtolower( $b['pilote'] ) ), $b['commande'] );
	} );

	$total = round( array_sum( wp_list_pluck( $rows, 'total' ) ), 2 );
	$order = gacct_clubs_recap_invoice( $lot );
	$port  = 0.0;
	$inv   = null;
	$ecart = '';
	if ( $order ) {
		foreach ( $order->get_items( 'line_item' ) as $item ) {
			if ( '' === (string) $item->get_meta( '_gacct_club_member_order' ) ) {
				$taxes = $item->get_taxes();
				$port += (float) $item->get_total() + array_sum( array_map( 'floatval', (array) ( $taxes['total'] ?? array() ) ) );
			}
		}
		$port = round( $port, 2 );
		$inv  = (float) $order->get_total();
		// Arrondis : la remise club est calculée sur le HT de la commande, ici ligne à ligne.
		if ( abs( $total + $port - $inv ) > max( 1, 0.01 * count( $prev['lines'] ) ) ) {
			$ecart = sprintf( 'Ce tableau (%1$s) ne correspond pas à la commande à régler n° %2$s (%3$s) : vérifiez-la avant de le transmettre.', gacct_clubs_recap_eur( $total + $port ), $order->get_order_number(), gacct_clubs_recap_eur( $inv ) );
		}
	}

	return array(
		'rows'          => $rows,
		'rate'          => $rate,
		'total'         => $total,
		'port'          => $port,
		'invoice_total' => $inv,
		'ecart'         => $ecart,
	);
}

function gacct_clubs_recap_eur( $v ) {
	$v = round( (float) $v, 2 );
	$s = number_format( abs( $v ), floor( $v ) == $v ? 0 : 2, ',', "\u{202F}" ) . "\u{00A0}€";
	return ( $v < 0 ? '−' : '' ) . $s;
}

/** Tableau HTML (console et page imprimable). */
function gacct_clubs_recap_table( array $lot, array $r ) {
	$rate = rtrim( rtrim( number_format( $r['rate'], 2, ',', '' ), '0' ), ',' );
	$h    = '<table class="gcl-recap"><thead><tr><th>N°</th><th>Pilote</th><th>N° de commande</th><th>Matériel</th><th>Contrôle</th><th class="n">Prix' . ( $r['rate'] > 0 ? ' remisé (−' . esc_html( $rate ) . '&nbsp;%)' : '' ) . '</th><th>Suppléments et remises de l’atelier</th><th class="n">Montant</th><th class="n">Total pilote</th></tr></thead><tbody>';
	foreach ( $r['rows'] as $i => $row ) {
		$supp = array();
		foreach ( $row['supplements'] as $s ) {
			$supp[] = esc_html( $s[0] ) . ' ' . esc_html( gacct_clubs_recap_eur( $s[1] ) );
		}
		$h .= '<tr><td>' . ( $i + 1 ) . '</td><td>' . esc_html( $row['pilote'] ) . '</td><td>' . esc_html( $row['commande'] ) . '</td><td>' . esc_html( $row['materiel'] ) . '</td><td>' . esc_html( implode( ' + ', $row['controle'] ) ) . '</td>'
			. '<td class="n">' . ( $row['controle'] ? esc_html( gacct_clubs_recap_eur( $row['prix'] ) ) : '' ) . '</td><td class="s">' . implode( '<br>', $supp ) . '</td>'
			. '<td class="n">' . ( $row['supplements'] ? esc_html( gacct_clubs_recap_eur( $row['supp_total'] ) ) : '' ) . '</td><td class="n"><strong>' . esc_html( gacct_clubs_recap_eur( $row['total'] ) ) . '</strong></td></tr>';
	}
	$h .= '</tbody><tfoot>';
	if ( $r['port'] > 0 ) {
		$h .= '<tr><td colspan="8">Total des pilotes</td><td class="n">' . esc_html( gacct_clubs_recap_eur( $r['total'] ) ) . '</td></tr>';
		$h .= '<tr><td colspan="8">Retour groupé du matériel</td><td class="n">' . esc_html( gacct_clubs_recap_eur( $r['port'] ) ) . '</td></tr>';
	}
	$h .= '<tr class="t"><td colspan="8">Total club</td><td class="n">' . esc_html( gacct_clubs_recap_eur( $r['total'] + $r['port'] ) ) . '</td></tr>';
	$h .= '</tfoot></table>';
	return $h;
}

function gacct_clubs_recap_css() {
	return '.gcl-recap{width:100%;border-collapse:collapse;font-size:14px}.gcl-recap th,.gcl-recap td{border:1px solid #c9d3d6;padding:6px 8px;vertical-align:top;text-align:left}.gcl-recap thead th{background:#eef3f4}.gcl-recap tbody tr:nth-child(even) td{background:#f7fafa}.gcl-recap .n{text-align:right;white-space:nowrap}.gcl-recap .s{font-size:13px;color:#33454b}.gcl-recap tfoot td{font-weight:600}.gcl-recap tr.t td{background:#20323a;color:#fff;font-size:15px}';
}

/** URL signée d'un export (print | csv). */
function gacct_clubs_recap_url( $lot_id, $format ) {
	return wp_nonce_url( add_query_arg( array( 'action' => 'gacct_clubs_recap', 'lot' => (int) $lot_id, 'format' => $format ), admin_url( 'admin-post.php' ) ), 'gacct_clubs_recap_' . (int) $lot_id );
}

/** Bloc de la console. */
function gacct_clubs_recap_box( array $lot ) {
	$r = gacct_clubs_recap( $lot );
	if ( ! $r['rows'] ) {
		return '<p class="description">Aucune prestation pour l’instant.</p>';
	}
	$h  = '<style>' . gacct_clubs_recap_css() . '</style>';
	$h .= '<p class="description">Ce qu’a coûté chaque pilote, pour que le club répartisse la commande entre ses membres. Suppléments, réparations et remises saisies à l’atelier comptent dans le total de chaque pilote.</p>';
	if ( $r['ecart'] ) {
		$h .= '<div class="notice notice-error inline"><p><strong>' . esc_html( $r['ecart'] ) . '</strong></p></div>';
	} elseif ( null === $r['invoice_total'] ) {
		$h .= '<div class="notice notice-info inline"><p>Commande à régler pas encore créée : montants provisoires, au taux de remise du palier.</p></div>';
	}
	$h .= '<p><a class="button button-primary" href="' . esc_url( gacct_clubs_recap_url( (int) $lot['id'], 'print' ) ) . '" target="_blank" rel="noopener">Imprimer ou enregistrer en PDF</a> <a class="button" href="' . esc_url( gacct_clubs_recap_url( (int) $lot['id'], 'csv' ) ) . '">Télécharger pour Excel</a></p>';
	$h .= '<div style="overflow-x:auto">' . gacct_clubs_recap_table( $lot, $r ) . '</div>';
	return $h;
}

add_action( 'admin_post_gacct_clubs_recap', 'gacct_clubs_recap_export' );

function gacct_clubs_recap_export() {
	$lot_id = isset( $_GET['lot'] ) ? absint( $_GET['lot'] ) : 0;
	if ( ! $lot_id || ! current_user_can( gacct_clubs_op_cap() ) || ! isset( $_GET['_wpnonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_GET['_wpnonce'] ) ), 'gacct_clubs_recap_' . $lot_id ) ) {
		wp_die( 'Action refusée.' );
	}
	$lot = gacct_clubs_get_lot( $lot_id );
	if ( ! $lot ) {
		wp_die( 'Commande groupée introuvable.' );
	}
	$r     = gacct_clubs_recap( $lot );
	$club  = ! empty( $lot['club']['nom'] ) ? $lot['club']['nom'] : $lot['nom'];
	$titre = sprintf( 'Révision groupée %1$s : récapitulatif par pilote', $club );
	$fmt   = isset( $_GET['format'] ) ? sanitize_key( wp_unslash( $_GET['format'] ) ) : 'print';

	if ( 'csv' === $fmt ) {
		$num = static function ( $v ) {
			return number_format( round( (float) $v, 2 ), 2, ',', '' );
		};
		nocache_headers();
		header( 'Content-Type: text/csv; charset=UTF-8' );
		header( 'Content-Disposition: attachment; filename="recap-' . sanitize_file_name( $lot['code'] ? $lot['code'] : 'club-' . $lot_id ) . '.csv"' );
		$out = fopen( 'php://output', 'w' );
		fwrite( $out, "\xEF\xBB\xBF" ); // Excel : UTF-8.
		fputcsv( $out, array( 'N°', 'Pilote', 'N° de commande', 'Matériel', 'Contrôle', 'Prix remisé', 'Suppléments et remises de l’atelier', 'Montant suppléments et remises', 'Total pilote' ), ';' );
		foreach ( $r['rows'] as $i => $row ) {
			$supp = array();
			foreach ( $row['supplements'] as $s ) {
				$supp[] = $s[0] . ' ' . $num( $s[1] );
			}
			fputcsv( $out, array( $i + 1, $row['pilote'], $row['commande'], $row['materiel'], implode( ' + ', $row['controle'] ), $num( $row['prix'] ), implode( ' ; ', $supp ), $num( $row['supp_total'] ), $num( $row['total'] ) ), ';' );
		}
		if ( $r['port'] > 0 ) {
			fputcsv( $out, array( '', 'Retour groupé du matériel', '', '', '', '', '', '', $num( $r['port'] ) ), ';' );
		}
		fputcsv( $out, array( '', 'Total club', '', '', '', '', '', '', $num( $r['total'] + $r['port'] ) ), ';' );
		fclose( $out );
		exit;
	}

	$order = gacct_clubs_recap_invoice( $lot );
	nocache_headers();
	header( 'Content-Type: text/html; charset=UTF-8' );
	echo '<!doctype html><html lang="fr"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>' . esc_html( $titre ) . '</title><style>'
		. 'body{font-family:-apple-system,"Segoe UI",Roboto,Arial,sans-serif;color:#1d2b31;margin:24px;font-size:16px}h1{font-size:22px;margin:0 0 4px}.sub{color:#5f7078;margin:0 0 16px}.bar{margin:0 0 16px}.bar button{font-size:16px;padding:8px 16px;cursor:pointer}.warn{background:#fdecea;border:1px solid #d63638;padding:8px 12px;margin:0 0 16px}'
		. gacct_clubs_recap_css()
		. '@page{size:A4 landscape;margin:10mm}@media print{body{margin:0;font-size:11pt}.bar{display:none}.gcl-recap{font-size:9.5pt}.gcl-recap .s{font-size:8.5pt}.gcl-recap tr{break-inside:avoid}.gcl-recap thead{display:table-header-group}.gcl-recap tfoot{display:table-row-group}*{-webkit-print-color-adjust:exact;print-color-adjust:exact}}'
		. '</style></head><body>';
	echo '<div class="bar"><button type="button" onclick="window.print()">Imprimer ou enregistrer en PDF</button></div>';
	echo '<h1>' . esc_html( $titre ) . '</h1>';
	echo '<p class="sub">' . esc_html( ( $lot['code'] ? 'Commande groupée ' . $lot['code'] . ' · ' : '' ) . ( $order ? 'Commande à régler n° ' . $order->get_order_number() . ' · ' : 'Montants provisoires · ' ) . 'édité le ' . wp_date( 'd/m/Y' ) ) . '</p>';
	if ( $r['ecart'] ) {
		echo '<p class="warn">' . esc_html( $r['ecart'] ) . '</p>';
	}
	echo gacct_clubs_recap_table( $lot, $r ); // phpcs:ignore WordPress.Security.EscapeOutput
	echo '<p class="sub" style="margin-top:12px">Le prix de chaque contrôle tient compte de la remise club. Les suppléments, réparations et remises accordées par l’atelier sont détaillés pilote par pilote.</p>';
	echo '</body></html>';
	exit;
}
