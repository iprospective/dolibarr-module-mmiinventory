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
 * \file    mmiinventory/lib/mmiinventory.lib.php
 * \ingroup mmiinventory
 * \brief   Fonctions d'affichage communes aux écrans du module.
 */

/**
 * Onglets de la fiche d'inventaire.
 *
 * @param  MMIInventory $inv Inventaire
 * @return array             Onglets pour dol_get_fiche_head
 */
function mmiinventory_prepare_head($inv)
{
	global $langs, $user;
	$h = 0;
	$head = array();
	$head[$h][0] = dol_buildpath('/mmiinventory/card.php', 1).'?id='.$inv->id;
	$head[$h][1] = $langs->trans('MMIInventoryTabCard');
	$head[$h][2] = 'card';
	$h++;
	$head[$h][0] = dol_buildpath('/mmiinventory/lines.php', 1).'?id='.$inv->id;
	$head[$h][1] = $langs->trans('MMIInventoryTabLines');
	$head[$h][2] = 'lines';
	$h++;
	$head[$h][0] = dol_buildpath('/mmiinventory/count.php', 1).'?id='.$inv->id;
	$head[$h][1] = $langs->trans('MMIInventoryTabCount');
	$head[$h][2] = 'count';
	$h++;
	if ($user->hasRight('mmiinventory', 'count')) {
		$head[$h][0] = dol_buildpath('/mmiinventory/import.php', 1).'?id='.$inv->id;
		$head[$h][1] = $langs->trans('MMIInventoryTabImport');
		$head[$h][2] = 'import';
		$h++;
	}
	$head[$h][0] = dol_buildpath('/mmiinventory/control.php', 1).'?id='.$inv->id;
	$head[$h][1] = $langs->trans('MMIInventoryTabControl');
	$head[$h][2] = 'control';
	$h++;
	$head[$h][0] = dol_buildpath('/mmiinventory/history.php', 1).'?id='.$inv->id;
	$head[$h][1] = $langs->trans('MMIInventoryTabHistory');
	$head[$h][2] = 'history';
	$h++;
	$head[$h][0] = dol_buildpath('/mmiinventory/report.php', 1).'?id='.$inv->id;
	$head[$h][1] = $langs->trans('MMIInventoryTabReport');
	$head[$h][2] = 'report';
	$h++;
	return $head;
}

/**
 * En-tête commun d'une fiche d'inventaire (onglets + bandeau).
 *
 * @param  MMIInventory $inv Inventaire
 * @param  string       $tab Onglet actif
 * @return void
 */
function mmiinventory_banner($inv, $tab)
{
	global $langs, $db;
	require_once DOL_DOCUMENT_ROOT.'/product/stock/class/entrepot.class.php';
	print dol_get_fiche_head(mmiinventory_prepare_head($inv), $tab, $langs->trans('MMIInventory'), -1, 'inventory');
	$wh = new Entrepot($db);
	$wh->fetch($inv->fk_warehouse);
	$linkback = '<a href="'.dol_buildpath('/mmiinventory/list.php', 1).'">'.$langs->trans('BackToList').'</a>';
	print '<div class="arearef heightref valignmiddle centpercent">';
	print '<table class="centpercent"><tr><td>';
	print '<div class="refidno"><span class="refid">'.dol_escape_htmltag($inv->ref).'</span> — '.dol_escape_htmltag($inv->title).'</div>';
	print '<div>'.$langs->trans('Warehouse').' : '.$wh->getNomUrl(1).'</div>';
	print '<div>'.$langs->trans('MMIInventoryDateRef').' : <b>'.($inv->date_ref ? dol_print_date($inv->date_ref, 'dayhoursec') : '—').'</b></div>';
	print '</td><td class="right">'.mmiinventory_state_badge($inv->state).'<br>'.$linkback.'</td></tr></table>';
	print '</div>';
	print dol_get_fiche_end();
}

/**
 * Pastille d'état.
 *
 * @param  string $state État d'inventaire ou de ligne
 * @return string        HTML
 */
function mmiinventory_state_badge($state)
{
	$map = array(
		'brouillon' => 'status0', 'comptage' => 'status1', 'controle' => 'status3', 'regularise' => 'status4', 'annule' => 'status9',
		'a_compter' => 'status0', 'compte' => 'status1', 'conflit_ddm' => 'status8', 'autre_produit' => 'status8',
		'erreur' => 'status8', 'ignore' => 'status5', 'a_recompter' => 'status7',
	);
	$cls = isset($map[$state]) ? $map[$state] : 'status0';
	return dolGetBadge(MMIInventory::stateLabel($state), '', $cls);
}

/**
 * Vérifie le jeton CSRF d'une action qui écrit (en plus du contrôle de main.inc.php).
 *
 * @return bool
 */
function mmiinventory_check_token()
{
	$token = GETPOST('token', 'alpha');
	return $token !== '' && $token === currentToken();
}

/**
 * Tableau du compte rendu d'import (passage à blanc ou application) : rejets d'abord.
 *
 * @param  MMIInventory $inv     Inventaire
 * @param  array        $entries Analyse (MMIInventoryImport::analyse)
 * @return void
 */
function mmiinventory_print_import_report($inv, $entries)
{
	global $langs;
	$labels = array(MMIInventoryImport::APPLIED => $langs->trans('MMIInventoryImportApplied'), MMIInventoryImport::CREATED => $langs->trans('MMIInventoryImportCreated'), MMIInventoryImport::REJECTED => $langs->trans('MMIInventoryImportRejected'));
	// Lignes de feuille laissées vides (non comptées) : comptées au résumé, pas détaillées.
	$entries = array_filter($entries, function ($e) {
		return $e['status'] !== MMIInventoryImport::SKIPPED;
	});
	$badge = array(MMIInventoryImport::APPLIED => 'status4', MMIInventoryImport::CREATED => 'status1', MMIInventoryImport::REJECTED => 'status8');
	print '<div class="div-table-responsive"><table class="tagtable liste">';
	print '<tr class="liste_titre"><th>'.$langs->trans('Line').'</th><th>'.$langs->trans('Status').'</th><th>'.$langs->trans('Product').'</th><th>'.$langs->trans('Batch').'</th><th>DDM</th><th class="right">'.$langs->trans('Qty').'</th><th>'.$langs->trans('MMIInventoryImportReason').'</th></tr>';
	// Rejets d'abord : ce sont eux qu'il faut traiter.
	usort($entries, function ($a, $b) {
		$ra = $a['status'] === MMIInventoryImport::REJECTED ? 0 : (count($a['warnings']) ? 1 : 2);
		$rb = $b['status'] === MMIInventoryImport::REJECTED ? 0 : (count($b['warnings']) ? 1 : 2);
		return $ra === $rb ? $a['num'] - $b['num'] : $ra - $rb;
	});
	foreach ($entries as $e) {
		print '<tr class="oddeven">';
		print '<td>'.$e['num'].'</td>';
		print '<td>'.dolGetBadge($labels[$e['status']], '', $badge[$e['status']]).'</td>';
		print '<td>'.dol_escape_htmltag($e['ref']).'</td>';
		print '<td>'.dol_escape_htmltag($e['batch'] !== null ? $e['batch'] : $e['batch_input']).'</td>';
		print '<td>'.dol_escape_htmltag($inv->formatDdm($e['ddm'])).'</td>';
		print '<td class="right">'.($e['qty'] !== null ? price2num($e['qty'], 'MS') : '').'</td>';
		print '<td>'.dol_escape_htmltag($e['reason']);
		foreach ($e['warnings'] as $w) {
			print '<br>'.img_warning().' '.dol_escape_htmltag($w);
		}
		print '</td></tr>';
	}
	print '</table></div>';
}
