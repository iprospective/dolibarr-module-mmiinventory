<?php
/* Copyright (C) 2026 Mathieu Moulin <mathieu@iprospective.fr>
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 *
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
 * GNU General Public License for more details.
 *
 * You should have received a copy of the GNU General Public License
 * along with this program.  If not, see <https://www.gnu.org/licenses/>.
 */

/**
 * \file    mmiinventory/class/mmiinventory_pdf.class.php
 * \ingroup mmiinventory
 * \brief   PDF de synthèse d'un inventaire (chapitre 53 § 7) : identité, avancement, contrôles de
 *          fin, totaux, alertes de péremption, plus gros écarts. Généré à la demande, non stocké.
 */

require_once DOL_DOCUMENT_ROOT.'/core/lib/pdf.lib.php';
require_once DOL_DOCUMENT_ROOT.'/product/stock/class/entrepot.class.php';
require_once __DIR__.'/mmiinventory_regul.class.php';

/**
 * Synthèse PDF.
 */
class MMIInventoryPdf
{
	/** Nombre d'écarts détaillés */
	const TOP_ECARTS = 30;

	/**
	 * Contenu HTML de la synthèse (aussi utilisé par les tests).
	 *
	 * @param  MMIInventory      $inv   Inventaire
	 * @param  MMIInventoryRegul $regul Régularisation (contrôles, totaux)
	 * @return string                   HTML pour TCPDF::writeHTML
	 */
	public static function html($inv, $regul)
	{
		global $conf, $langs;
		$e = function ($s) {
			return dol_escape_htmltag((string) $s);
		};
		$money = function ($v) use ($langs, $conf) {
			return price($v, 0, $langs, 1, -1, 2, $conf->currency);
		};
		$wh = new Entrepot($inv->db);
		$wh->fetch($inv->fk_warehouse);
		$lines = $inv->computeLines($inv->getLines());
		$stats = $inv->stats();
		$totals = $regul->totals();
		$checks = $regul->finalChecks();

		$h = '<h2>Inventaire '.$e($inv->ref).' — '.$e($inv->title).'</h2>';
		$h .= '<table cellpadding="2"><tr><td width="35%">Entrepôt</td><td>'.$e($wh->ref).($wh->lieu ? ' — '.$e($wh->lieu) : '').'</td></tr>';
		$h .= '<tr><td>Instant de référence</td><td>'.$e(dol_print_date($inv->date_ref, 'dayhoursec')).'</td></tr>';
		$h .= '<tr><td>État</td><td><b>'.$e(MMIInventory::stateLabel($inv->state)).'</b></td></tr>';
		$h .= '<tr><td>Passage en contrôle</td><td>'.$e(dol_print_date($inv->date_control, 'dayhour')).'</td></tr>';
		$h .= '<tr><td>Régularisation terminée</td><td>'.$e(dol_print_date($inv->date_regul, 'dayhour')).'</td></tr>';
		$h .= '<tr><td>Code des mouvements</td><td>'.$e($inv->inventorycode).'</td></tr>';
		$h .= '<tr><td>Édité le</td><td>'.$e(dol_print_date(dol_now(), 'dayhour')).'</td></tr></table>';

		$h .= '<h3>Avancement ('.((int) $stats['total']).' lignes)</h3><table border="0.3" cellpadding="2">';
		foreach ($stats['state'] as $st => $n) {
			$h .= '<tr><td width="60%">'.$e(MMIInventory::stateLabel($st)).'</td><td width="20%" align="right">'.((int) $n).'</td></tr>';
		}
		foreach ($stats['origin'] as $o => $n) {
			$h .= '<tr><td>Origine : '.$e(MMIInventory::originLabel($o)).'</td><td align="right">'.((int) $n).'</td></tr>';
		}
		$h .= '</table>';

		$h .= '<h3>Contrôles de fin</h3><table border="0.3" cellpadding="2">';
		foreach ($checks as $c) {
			$h .= '<tr><td width="75%">'.$e($c['label']).'</td><td width="25%" align="center">'.($c['ok'] ? '<b>OK</b>' : '<b>'.count($c['details']).' KO</b>').'</td></tr>';
			foreach (array_slice($c['details'], 0, 10) as $d) {
				$h .= '<tr><td colspan="2"><small>'.$e($d).'</small></td></tr>';
			}
			if (count($c['details']) > 10) {
				$h .= '<tr><td colspan="2"><small>… '.(count($c['details']) - 10).' de plus (voir le rapport)</small></td></tr>';
			}
		}
		$h .= '</table>';

		$h .= '<h3>Totaux (valeur au PMP)</h3><table border="0.3" cellpadding="2">';
		$h .= '<tr><th width="50%"></th><th width="25%" align="right">Quantité</th><th width="25%" align="right">Valeur</th></tr>';
		foreach (array(
			array('Avant (théorique des lignes comptées ou mises à zéro)', $totals['qty_before'], $totals['value_before']),
			array('Mouvements pendant l\'inventaire (ventes…)', $totals['qty_between'], $totals['value_between']),
			array('Après (compté)', $totals['qty_after'], $totals['value_after']),
			array('Écarts positifs', $totals['qty_plus'], $totals['value_plus']),
			array('Écarts négatifs', $totals['qty_minus'], $totals['value_minus']),
			array('Non comptés, laissés tels quels ('.$totals['n_ignored'].' ligne(s), hors calcul)', $totals['qty_ignored'], $totals['value_ignored']),
		) as $r) {
			$h .= '<tr><td>'.$e($r[0]).'</td><td align="right">'.price2num($r[1], 'MS').'</td><td align="right">'.$money($r[2]).'</td></tr>';
		}
		$h .= '</table>';

		$alerts = array('proche' => 0, 'depassee' => 0, 'perime' => 0);
		foreach ($lines as $l) {
			if (!empty($l->ddm_alert)) {
				$alerts[$l->ddm_alert]++;
			}
		}
		$h .= '<h3>Péremption (à l\'instant de référence)</h3><table border="0.3" cellpadding="2">';
		$h .= '<tr><td width="60%">DDM proche (seuil antigaspi)</td><td width="20%" align="right">'.$alerts['proche'].'</td></tr>';
		$h .= '<tr><td>DDM dépassée</td><td align="right">'.$alerts['depassee'].'</td></tr>';
		$h .= '<tr><td>Périmé (hors vente)</td><td align="right">'.$alerts['perime'].'</td></tr></table>';

		$ecarts = array();
		foreach ($lines as $l) {
			if ((float) $l->ecart_calc != 0) {
				$ecarts[] = $l;
			}
		}
		usort($ecarts, function ($a, $b) {
			$va = abs($a->ecart_calc * $a->pmp_calc);
			$vb = abs($b->ecart_calc * $b->pmp_calc);
			return $va == $vb ? 0 : ($va < $vb ? 1 : -1);
		});
		$h .= '<h3>Plus gros écarts en valeur ('.min(count($ecarts), self::TOP_ECARTS).' sur '.count($ecarts).')</h3>';
		$h .= '<table border="0.3" cellpadding="2"><tr><th width="28%">Produit</th><th width="18%">Lot</th><th width="12%">DDM</th><th width="10%" align="right">Théo.</th><th width="10%" align="right">Compté</th><th width="10%" align="right">Écart</th><th width="12%" align="right">Valeur</th></tr>';
		foreach (array_slice($ecarts, 0, self::TOP_ECARTS) as $l) {
			$ddm = !empty($l->ddm_resolved) ? $l->ddm_resolved : (!empty($l->ddm_counted) ? $l->ddm_counted : $l->ddm_fiche);
			$h .= '<tr><td>'.$e($l->product_ref).'</td><td>'.$e($l->batch).'</td><td>'.$e($inv->formatDdm($ddm)).'</td>';
			$h .= '<td align="right">'.price2num($l->qty_theo, 'MS').'</td><td align="right">'.($l->qty_counted === null ? '—' : price2num($l->qty_counted, 'MS')).'</td>';
			$h .= '<td align="right">'.price2num($l->ecart_calc, 'MS').'</td><td align="right">'.$money($l->ecart_calc * $l->pmp_calc).'</td></tr>';
		}
		$h .= '</table>';

		if (count($totals['negative_lots'])) {
			$h .= '<h3>Lots à théorique négatif, ramenés à la quantité comptée</h3><p><small>'.implode('<br>', array_map($e, $totals['negative_lots'])).'</small></p>';
		}
		return $h;
	}

	/**
	 * PDF de synthèse.
	 *
	 * @param  MMIInventory      $inv   Inventaire
	 * @param  MMIInventoryRegul $regul Régularisation
	 * @return string                   Contenu PDF
	 */
	public static function build($inv, $regul)
	{
		global $langs;
		$pdf = pdf_getInstance('A4');
		$pdf->SetCreator('Dolibarr — MMI Inventaire');
		$pdf->SetTitle('Inventaire '.$inv->ref);
		if (method_exists($pdf, 'setPrintHeader')) {
			$pdf->setPrintHeader(false);
			$pdf->setPrintFooter(false);
		}
		$pdf->SetMargins(12, 12, 12);
		$pdf->SetAutoPageBreak(true, 12);
		$pdf->SetFont(pdf_getPDFFont($langs), '', 9);
		$pdf->AddPage();
		$pdf->writeHTML(self::html($inv, $regul), true, false, true, false, '');
		return $pdf->Output('', 'S');
	}
}
