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
 * \file    mmiinventory/history.php
 * \ingroup mmiinventory
 * \brief   Historique des saisies : chaque ajout à l'inventaire, par qui, quand, d'où (écran, scan,
 *          feuille de comptage, import), et ce qu'il est devenu (actif, annulé par qui et quand).
 *          Récapitulatif par personne en tête.
 */

require_once 'env.inc.php';
require_once 'main_load.inc.php';
require_once __DIR__.'/class/mmiinventory.class.php';
require_once __DIR__.'/lib/mmiinventory.lib.php';

if (!isModEnabled('mmiinventory') || !$user->hasRight('mmiinventory', 'read')) {
	accessforbidden();
}
$langs->loadLangs(array('stocks', 'productbatch', 'mmiinventory@mmiinventory'));

$id = GETPOST('id', 'int');
$inv = new MMIInventory($db);
if ($inv->fetch($id) <= 0) {
	accessforbidden($langs->trans('MMIInventoryNotFound'));
}
$filters = array(
	'user' => GETPOST('fk_user', 'int'),
	'q' => trim(GETPOST('q', 'alphanohtml')),
	'source' => GETPOST('source', 'aZ09'),
	'lineid' => GETPOST('lineid', 'int'),
	'cancelled' => GETPOST('cancelled', 'aZ09'),
);
$limit = 2000;

llxHeader('', $langs->trans('MMIInventoryTabHistory'));
mmiinventory_banner($inv, 'history');

// Récapitulatif par personne
$byUser = $inv->historyByUser();
print load_fiche_titre($langs->trans('MMIInventoryHistoryByUser'), '', '');
print '<div class="div-table-responsive"><table class="noborder centpercent" id="mmiinv-byuser">';
print '<tr class="liste_titre"><th>'.$langs->trans('User').'</th><th class="right">'.$langs->trans('MMIInventoryHistoryActive').'</th><th class="right">'.$langs->trans('MMIInventoryHistoryCancelled').'</th>';
print '<th class="right">'.$langs->trans('MMIInventoryLines').'</th><th class="right">'.$langs->trans('Qty').'</th><th>'.$langs->trans('MMIInventoryHistoryFirst').'</th><th>'.$langs->trans('MMIInventoryHistoryLast').'</th></tr>';
$sum = array('active' => 0, 'cancelled' => 0, 'qty' => 0.0);
foreach ($byUser as $u) {
	print '<tr class="oddeven"><td><a href="'.$_SERVER['PHP_SELF'].'?id='.$inv->id.'&fk_user='.((int) $u->fk_user).'">'.dol_escape_htmltag((string) $u->login).'</a></td>';
	print '<td class="right">'.((int) $u->active).'</td><td class="right">'.((int) $u->cancelled).'</td><td class="right">'.((int) $u->nlines).'</td>';
	print '<td class="right">'.price2num($u->qty, 'MS').'</td><td>'.dol_print_date($u->first, 'dayhour').'</td><td>'.dol_print_date($u->last, 'dayhour').'</td></tr>';
	$sum['active'] += $u->active;
	$sum['cancelled'] += $u->cancelled;
	$sum['qty'] += $u->qty;
}
if (!count($byUser)) {
	print '<tr><td colspan="7"><span class="opacitymedium">'.$langs->trans('MMIInventoryHistoryNone').'</span></td></tr>';
} else {
	print '<tr class="liste_total"><td>'.$langs->trans('Total').'</td><td class="right">'.$sum['active'].'</td><td class="right">'.$sum['cancelled'].'</td><td></td><td class="right">'.price2num($sum['qty'], 'MS').'</td><td colspan="2"></td></tr>';
}
print '</table></div><br>';

// Filtres
$users = array('' => $langs->trans('MMIInventoryHistoryAllUsers'));
foreach ($byUser as $u) {
	$users[(int) $u->fk_user] = (string) $u->login;
}
$sources = array('' => $langs->trans('MMIInventoryHistoryAllSources'), 'ecran' => $langs->trans('MMIInventorySourceScreen'), 'feuille' => $langs->trans('MMIInventorySourceSheet'), 'import' => $langs->trans('MMIInventorySourceImport'));
$cancel = array('' => $langs->trans('MMIInventoryHistoryAllEntries'), '0' => $langs->trans('MMIInventoryHistoryActive'), '1' => $langs->trans('MMIInventoryHistoryCancelled'));
print load_fiche_titre($langs->trans('MMIInventoryHistoryEntries'), '', '');
print '<form method="GET" action="'.$_SERVER['PHP_SELF'].'" class="marginbottomonly">';
print '<input type="hidden" name="id" value="'.((int) $inv->id).'">';
if ($filters['lineid']) {
	print '<input type="hidden" name="lineid" value="'.((int) $filters['lineid']).'">';
}
print '<input type="text" name="q" class="minwidth200" value="'.dol_escape_htmltag($filters['q']).'" placeholder="'.dol_escape_htmltag($langs->trans('MMIInventoryLinesSearch')).'"> ';
print Form::selectarray('fk_user', $users, $filters['user'], 0, 0, 0, '', 0, 0, 0, '', 'minwidth100').' ';
print Form::selectarray('source', $sources, $filters['source'], 0, 0, 0, '', 0, 0, 0, '', 'minwidth150').' ';
print Form::selectarray('cancelled', $cancel, $filters['cancelled'], 0, 0, 0, '', 0, 0, 0, '', 'minwidth100').' ';
print '<input type="submit" class="button smallpaddingimp" value="'.$langs->trans('Search').'">';
if ($filters['lineid']) {
	print ' <a href="'.$_SERVER['PHP_SELF'].'?id='.$inv->id.'">'.$langs->trans('MMIInventoryHistoryAllLines').'</a>';
}
print '</form>';

$rows = $inv->getHistory($filters, $limit);
print '<div class="div-table-responsive"><table class="tagtable liste" id="mmiinv-history">';
print '<tr class="liste_titre"><th>'.$langs->trans('MMIInventoryHistoryEnteredAt').'</th><th>'.$langs->trans('User').'</th><th>'.$langs->trans('Product').'</th><th>'.$langs->trans('Batch').'</th>';
print '<th>DDM</th><th class="right">'.$langs->trans('Qty').'</th><th>'.$langs->trans('MMIInventoryHistorySource').'</th><th>'.$langs->trans('MMIInventoryHistoryCountedAt').'</th><th>'.$langs->trans('Status').'</th></tr>';
foreach ($rows as $r) {
	print '<tr class="oddeven'.($r->cancelled ? ' opacitymedium' : '').'">';
	print '<td class="nowraponall">'.dol_print_date($db->jdate($r->datec), 'dayhoursec').'</td>';
	print '<td>'.dol_escape_htmltag((string) $r->login).'</td>';
	print '<td class="tdoverflowmax200" title="'.dol_escape_htmltag($r->product_label).'"><a href="'.$_SERVER['PHP_SELF'].'?id='.$inv->id.'&lineid='.((int) $r->fk_inventorydet).'">'.dol_escape_htmltag($r->product_ref).'</a></td>';
	print '<td>'.dol_escape_htmltag((string) $r->batch).'</td>';
	print '<td class="nowraponall">'.$inv->formatDdm(substr((string) $r->ddm, 0, 10)).'</td>';
	print '<td class="right">'.($r->cancelled ? '<s>'.price2num($r->qty, 'MS').'</s>' : '<b>'.price2num($r->qty, 'MS').'</b>').'</td>';
	print '<td>'.dol_escape_htmltag($r->origin_label).'</td>';
	print '<td class="nowraponall">'.dol_print_date($db->jdate($r->date_count), 'dayhour').'</td>';
	print '<td>'.($r->cancelled ? $langs->trans('MMIInventoryHistoryCancelledBy', dol_escape_htmltag((string) $r->cancel_login), dol_print_date($db->jdate($r->date_cancel), 'dayhour')) : $langs->trans('MMIInventoryHistoryActiveOne')).'</td>';
	print '</tr>';
}
if (!count($rows)) {
	print '<tr><td colspan="9"><span class="opacitymedium">'.$langs->trans('NoRecordFound').'</span></td></tr>';
}
print '</table></div>';
if (count($rows) >= $limit) {
	print '<div class="warning">'.$langs->trans('MMIInventoryHistoryLimit', $limit).'</div>';
}

llxFooter();
$db->close();
