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
 * \file    mmiinventory/list.php
 * \ingroup mmiinventory
 * \brief   Liste des inventaires mmiinventory (seulement ceux du module, pas ceux du cœur ni d'ATM).
 */

require_once 'env.inc.php';
require_once 'main_load.inc.php';
require_once __DIR__.'/class/mmiinventory.class.php';
require_once __DIR__.'/lib/mmiinventory.lib.php';

if (!isModEnabled('mmiinventory') || !$user->hasRight('mmiinventory', 'read')) {
	accessforbidden();
}
$langs->loadLangs(array('stocks', 'mmiinventory@mmiinventory'));

$search_state = GETPOST('search_state', 'aZ09');

/*
 * View
 */

llxHeader('', $langs->trans('MMIInventoryList'));

$newbutton = '';
if ($user->hasRight('mmiinventory', 'admin')) {
	$newbutton = dolGetButtonTitle($langs->trans('MMIInventoryNew'), '', 'fa fa-plus-circle', dol_buildpath('/mmiinventory/card.php', 1).'?action=create');
}
print load_fiche_titre($langs->trans('MMIInventoryList'), $newbutton, 'inventory');

$p = $db->prefix();
$sql = "SELECT i.rowid, i.ref, i.title, i.fk_warehouse, e.ref as wh_ref, m.state, m.date_ref, m.datec,";
$sql .= " (SELECT COUNT(*) FROM ".$p."mmiinventory_line as l WHERE l.fk_inventory = i.rowid) as nb_lines,";
$sql .= " (SELECT COUNT(*) FROM ".$p."mmiinventory_line as l WHERE l.fk_inventory = i.rowid AND l.qty_counted IS NOT NULL) as nb_counted";
$sql .= " FROM ".$p."inventory as i";
$sql .= " INNER JOIN ".$p."mmiinventory_inventory as m ON m.fk_inventory = i.rowid";
$sql .= " LEFT JOIN ".$p."entrepot as e ON e.rowid = i.fk_warehouse";
$sql .= " WHERE i.entity IN (".getEntity('inventory').")";
if ($search_state !== '') {
	$sql .= " AND m.state = '".$db->escape($search_state)."'";
}
$sql .= " ORDER BY i.rowid DESC";
$res = $db->query($sql);
if (!$res) {
	dol_print_error($db);
}

print '<form method="GET" action="'.$_SERVER['PHP_SELF'].'">';
print '<div class="div-table-responsive">';
print '<table class="tagtable liste">';
print '<tr class="liste_titre_filter"><td></td><td></td><td></td><td></td><td>';
$states = array('' => '');
foreach (array('brouillon', 'comptage', 'controle', 'regularise', 'annule') as $s) {
	$states[$s] = MMIInventory::stateLabel($s);
}
print Form::selectarray('search_state', $states, $search_state, 0, 0, 0, '', 0, 0, 0, '', 'maxwidth150');
print '</td><td></td><td class="right"><input type="submit" class="button small" value="'.$langs->trans('Search').'"></td></tr>';
print '<tr class="liste_titre">';
print '<th>'.$langs->trans('Ref').'</th><th>'.$langs->trans('Label').'</th><th>'.$langs->trans('Warehouse').'</th>';
print '<th>'.$langs->trans('MMIInventoryDateRef').'</th><th>'.$langs->trans('Status').'</th><th class="right">'.$langs->trans('MMIInventoryLines').'</th><th class="right">'.$langs->trans('MMIInventoryCounted').'</th>';
print '</tr>';
$n = 0;
while ($res && ($o = $db->fetch_object($res))) {
	$n++;
	print '<tr class="oddeven">';
	print '<td><a href="'.dol_buildpath('/mmiinventory/card.php', 1).'?id='.$o->rowid.'">'.img_picto('', 'inventory', 'class="pictofixedwidth"').dol_escape_htmltag($o->ref).'</a></td>';
	print '<td>'.dol_escape_htmltag($o->title).'</td>';
	print '<td>'.dol_escape_htmltag($o->wh_ref).'</td>';
	print '<td>'.($o->date_ref ? dol_print_date($db->jdate($o->date_ref), 'dayhour') : '—').'</td>';
	print '<td>'.mmiinventory_state_badge($o->state).'</td>';
	print '<td class="right">'.((int) $o->nb_lines).'</td>';
	print '<td class="right">'.((int) $o->nb_counted).'</td>';
	print '</tr>';
}
if ($n == 0) {
	print '<tr><td colspan="7"><span class="opacitymedium">'.$langs->trans('NoRecordFound').'</span></td></tr>';
}
print '</table></div></form>';

llxFooter();
$db->close();
