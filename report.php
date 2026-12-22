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
 * \file    mmiinventory/report.php
 * \ingroup mmiinventory
 * \brief   Rapport de fin : contrôles automatiques, totaux avant / après, export CSV valorisé, PDF de synthèse.
 */

require_once 'env.inc.php';
require_once 'main_load.inc.php';
require_once __DIR__.'/class/mmiinventory_regul.class.php';
require_once __DIR__.'/class/mmiinventory_pdf.class.php';
require_once __DIR__.'/lib/mmiinventory.lib.php';

if (!isModEnabled('mmiinventory') || !$user->hasRight('mmiinventory', 'read')) {
	accessforbidden();
}
$langs->loadLangs(array('stocks', 'mmiinventory@mmiinventory'));

$id = GETPOST('id', 'int');
$action = GETPOST('action', 'aZ09');
$inv = new MMIInventory($db);
if ($inv->fetch($id) <= 0) {
	accessforbidden($langs->trans('MMIInventoryNotFound'));
}
$regul = new MMIInventoryRegul($inv);

if ($action === 'export') {
	$csv = $regul->exportCsv();
	header('Content-Type: text/csv; charset=UTF-8');
	header('Content-Disposition: attachment; filename="'.dol_sanitizeFileName($inv->ref).'_valorise.csv"');
	print $csv;
	$db->close();
	exit;
}

if ($action === 'pdf') {
	$content = MMIInventoryPdf::build($inv, $regul);
	header('Content-Type: application/pdf');
	header('Content-Disposition: attachment; filename="'.dol_sanitizeFileName($inv->ref).'_synthese.pdf"');
	print $content;
	$db->close();
	exit;
}

/*
 * View
 */

llxHeader('', $langs->trans('MMIInventoryTabReport'));
mmiinventory_banner($inv, 'report');

if ($inv->state !== MMIInventory::STATE_DONE) {
	print '<div class="warning">'.$langs->trans('MMIInventoryReportNotDone').'</div><br>';
}

print load_fiche_titre($langs->trans('MMIInventoryFinalChecks'), '', '');
print '<table class="noborder centpercent"><tr class="liste_titre"><th>'.$langs->trans('MMIInventoryCheck').'</th><th class="center">'.$langs->trans('Result').'</th><th>'.$langs->trans('Details').'</th></tr>';
foreach ($regul->finalChecks() as $c) {
	print '<tr class="oddeven"><td>'.dol_escape_htmltag($c['label']).'</td>';
	print '<td class="center">'.($c['ok'] ? dolGetBadge('OK', '', 'status4') : dolGetBadge(count($c['details']).' KO', '', 'status8')).'</td><td class="small">';
	$list = array_slice($c['details'], 0, 50);
	foreach ($list as $d) {
		print dol_escape_htmltag($d).'<br>';
	}
	if (count($c['details']) > 50) {
		print '… '.(count($c['details']) - 50).' de plus';
	}
	print '</td></tr>';
}
print '</table><br>';

$t = $regul->totals();
print load_fiche_titre($langs->trans('MMIInventoryTotals'), '', '');
print '<table class="noborder centpercent"><tr class="liste_titre"><th></th><th class="right">'.$langs->trans('Qty').'</th><th class="right">'.$langs->trans('MMIInventoryValuePmp').'</th></tr>';
print '<tr class="oddeven"><td>'.$langs->trans('MMIInventoryTotalBefore').'</td><td class="right">'.price2num($t['qty_before'], 'MS').'</td><td class="right">'.price($t['value_before'], 0, $langs, 1, -1, 2, $conf->currency).'</td></tr>';
if ($t['qty_between'] != 0) {
	print '<tr class="oddeven"><td>'.$langs->trans('MMIInventoryTotalBetween').'</td><td class="right">'.price2num($t['qty_between'], 'MS').'</td><td class="right">'.price($t['value_between'], 0, $langs, 1, -1, 2, $conf->currency).'</td></tr>';
}
print '<tr class="oddeven"><td>'.$langs->trans('MMIInventoryTotalAfter').'</td><td class="right">'.price2num($t['qty_after'], 'MS').'</td><td class="right">'.price($t['value_after'], 0, $langs, 1, -1, 2, $conf->currency).'</td></tr>';
print '<tr class="oddeven"><td>'.$langs->trans('MMIInventoryQtyPlus').'</td><td class="right">'.price2num($t['qty_plus'], 'MS').'</td><td class="right">'.price($t['value_plus'], 0, $langs, 1, -1, 2, $conf->currency).'</td></tr>';
print '<tr class="oddeven"><td>'.$langs->trans('MMIInventoryQtyMinus').'</td><td class="right">'.price2num($t['qty_minus'], 'MS').'</td><td class="right">'.price($t['value_minus'], 0, $langs, 1, -1, 2, $conf->currency).'</td></tr>';
if ($t['n_ignored']) {
	print '<tr class="oddeven opacitymedium"><td>'.$langs->trans('MMIInventoryTotalIgnored', $t['n_ignored']).'</td><td class="right">'.price2num($t['qty_ignored'], 'MS').'</td><td class="right">'.price($t['value_ignored'], 0, $langs, 1, -1, 2, $conf->currency).'</td></tr>';
}
print '</table>';
if (count($t['negative_lots'])) {
	print '<br><div class="warning">'.$langs->trans('MMIInventoryNegativeLots').'<br>'.implode('<br>', array_map('dol_escape_htmltag', $t['negative_lots'])).'</div>';
}

print '<div class="tabsAction">';
print dolGetButtonAction('', $langs->trans('MMIInventoryExportCsv'), 'default', $_SERVER['PHP_SELF'].'?id='.$inv->id.'&action=export');
print dolGetButtonAction('', $langs->trans('MMIInventoryExportPdf'), 'default', $_SERVER['PHP_SELF'].'?id='.$inv->id.'&action=pdf');
print '</div>';

llxFooter();
$db->close();
