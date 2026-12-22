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
 * \file    mmiinventory/lines.php
 * \ingroup mmiinventory
 * \brief   Lignes de l'inventaire : chaque lot avec son stock attendu (photo), le compté, le nombre de
 *          comptages et les compteurs. En comptage aveugle, le stock attendu n'est montré qu'aux
 *          contrôleurs (droit « contrôler »).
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
$q = trim(GETPOST('q', 'alphanohtml'));
$state = GETPOST('state', 'aZ09');
$multi = GETPOST('multi', 'int') ? 1 : 0;
// Par défaut, seulement les lots qui ont du stock attendu ou une saisie : les autres alourdissent la liste.
$all = GETPOST('all', 'int') ? 1 : 0;
$inv = new MMIInventory($db);
if ($inv->fetch($id) <= 0) {
	accessforbidden($langs->trans('MMIInventoryNotFound'));
}
$showTheo = !$inv->blind || $user->hasRight('mmiinventory', 'control');

llxHeader('', $langs->trans('MMIInventoryTabLines'));
mmiinventory_banner($inv, 'lines');

$lines = $inv->computeLines($inv->getLines());
$cs = $inv->lineCountStats();

if ($inv->state === MMIInventory::STATE_DRAFT) {
	print '<div class="warning">'.$langs->trans('MMIInventoryLinesDraft').'</div>';
}
if ($inv->blind) {
	print '<div class="info">'.$langs->trans($showTheo ? 'MMIInventoryLinesBlindControl' : 'MMIInventoryLinesBlindCounter').'</div>';
}

// Filtres
$states = array('' => $langs->trans('All'));
foreach (array('a_compter', 'compte', 'a_recompter', 'conflit_ddm', 'autre_produit', 'erreur', 'regularise', 'ignore') as $s) {
	$states[$s] = MMIInventory::stateLabel($s);
}
print '<form method="GET" action="'.$_SERVER['PHP_SELF'].'" class="marginbottomonly">';
print '<input type="hidden" name="id" value="'.((int) $inv->id).'">';
print '<input type="text" name="q" class="minwidth200" value="'.dol_escape_htmltag($q).'" placeholder="'.dol_escape_htmltag($langs->trans('MMIInventoryLinesSearch')).'"> ';
print Form::selectarray('state', $states, $state, 0, 0, 0, '', 0, 0, 0, '', 'minwidth150').' ';
print '<label><input type="checkbox" name="multi" value="1"'.($multi ? ' checked' : '').'> '.$langs->trans('MMIInventoryLinesMulti').'</label> ';
print '<label><input type="checkbox" name="all" value="1"'.($all ? ' checked' : '').'> '.$langs->trans('MMIInventoryLinesAll').'</label> ';
print '<input type="submit" class="button smallpaddingimp" value="'.$langs->trans('Search').'">';
print '</form>';

$shown = array();
$tot = array('theo' => 0.0, 'counted' => 0.0, 'n_counted' => 0);
foreach ($lines as $l) {
	$c = isset($cs[(int) $l->id]) ? $cs[(int) $l->id] : array('active' => 0, 'cancelled' => 0, 'users' => '', 'last' => null);
	if ($q !== '' && stripos($l->product_ref.' '.$l->product_label.' '.$l->batch, $q) === false) {
		continue;
	}
	if ($state !== '' && $l->state !== $state) {
		continue;
	}
	if ($multi && $c['active'] < 2) {
		continue;
	}
	// Une recherche voit tout : un lot sans stock se retrouve en le cherchant.
	if (!$all && $q === '' && $state === '' && (float) $l->qty_theo == 0 && $l->qty_counted === null && ($c['active'] + $c['cancelled']) == 0) {
		$hidden = isset($hidden) ? $hidden + 1 : 1;
		continue;
	}
	$l->cs = $c;
	$shown[] = $l;
	$tot['theo'] += (float) $l->qty_theo;
	if ($l->qty_counted !== null) {
		$tot['counted'] += (float) $l->qty_counted;
		$tot['n_counted']++;
	}
}

print '<div class="opacitymedium marginbottomonly">'.$langs->trans('MMIInventoryLinesSummary', count($shown), count($lines), $tot['n_counted'])
	.(!empty($hidden) ? ' · '.$langs->trans('MMIInventoryLinesHidden', $hidden).' <a href="'.$_SERVER['PHP_SELF'].'?id='.$inv->id.'&all=1">'.$langs->trans('MMIInventoryLinesShowAll').'</a>' : '').'</div>';
print '<div class="div-table-responsive"><table class="tagtable liste" id="mmiinv-lines">';
print '<tr class="liste_titre"><th>'.$langs->trans('Product').'</th><th>'.$langs->trans('Batch').'</th><th>'.$langs->trans('MMIInventoryDdmFiche').'</th><th>'.$langs->trans('MMIInventoryDdmCounted').'</th>';
if ($showTheo) {
	print '<th class="right">'.$langs->trans('MMIInventoryExpected').'</th>';
}
print '<th class="right">'.$langs->trans('MMIInventoryCounted').'</th>';
if ($showTheo) {
	print '<th class="right">'.$langs->trans('MMIInventoryEcart').'</th>';
}
print '<th class="right">'.$langs->trans('MMIInventoryCountsNb').'</th><th>'.$langs->trans('MMIInventoryCounters').'</th><th>'.$langs->trans('Status').'</th><th>'.$langs->trans('MMIInventoryOrigin').'</th></tr>';
$hist = dol_buildpath('/mmiinventory/history.php', 1).'?id='.$inv->id.'&lineid=';
foreach ($shown as $l) {
	$ddmc = $l->ddm_resolved ? $l->ddm_resolved : $l->ddm_counted;
	print '<tr class="oddeven">';
	print '<td class="tdoverflowmax200" title="'.dol_escape_htmltag($l->product_label).'"><a href="'.DOL_URL_ROOT.'/product/card.php?id='.$l->fk_product.'">'.dol_escape_htmltag($l->product_ref).'</a></td>';
	print '<td>'.dol_escape_htmltag((string) $l->batch).'</td>';
	print '<td class="nowraponall">'.$inv->formatDdm($l->ddm_fiche);
	if (!empty($l->ddm_alert)) {
		$alertCls = array('proche' => 'status1', 'depassee' => 'status8', 'perime' => 'status9');
		print ' '.dolGetBadge($langs->trans('MMIInventoryDdmAlert_'.$l->ddm_alert), '', $alertCls[$l->ddm_alert]);
	}
	print '</td>';
	print '<td class="nowraponall">'.$inv->formatDdm($ddmc).'</td>';
	if ($showTheo) {
		print '<td class="right">'.price2num($l->qty_theo, 'MS').'</td>';
	}
	print '<td class="right">'.($l->qty_counted === null ? '<span class="opacitymedium">—</span>' : '<b>'.price2num($l->qty_counted, 'MS').'</b>').'</td>';
	if ($showTheo) {
		print '<td class="right'.($l->qty_counted !== null && $l->ecart_calc != 0 ? ' error' : '').'">'.($l->qty_counted === null ? '' : price2num($l->ecart_calc, 'MS')).'</td>';
	}
	$nb = $l->cs['active'].($l->cs['cancelled'] ? ' <span class="opacitymedium">(+'.$l->cs['cancelled'].' '.$langs->trans('MMIInventoryCancelledShort').')</span>' : '');
	print '<td class="right">'.(($l->cs['active'] + $l->cs['cancelled']) ? '<a href="'.$hist.((int) $l->id).'">'.$nb.'</a>' : '0').'</td>';
	print '<td class="small">'.dol_escape_htmltag($l->cs['users']).'</td>';
	print '<td>'.mmiinventory_state_badge($l->state).'</td>';
	print '<td>'.MMIInventory::originLabel($l->origin).'</td>';
	print '</tr>';
}
if (!count($shown)) {
	print '<tr><td colspan="11"><span class="opacitymedium">'.$langs->trans('NoRecordFound').'</span></td></tr>';
}
if (count($shown) && $showTheo) {
	print '<tr class="liste_total"><td colspan="4">'.$langs->trans('Total').'</td><td class="right">'.price2num($tot['theo'], 'MS').'</td><td class="right">'.price2num($tot['counted'], 'MS').'</td><td colspan="5"></td></tr>';
}
print '</table></div>';

llxFooter();
$db->close();
