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
 * \file    mmiinventory/control.php
 * \ingroup mmiinventory
 * \brief   Contrôle et régularisation : filtres, conflits DDM, prévisualisation, exécution par paquets.
 */

require_once 'env.inc.php';
require_once 'main_load.inc.php';
require_once __DIR__.'/class/mmiinventory_regul.class.php';
require_once __DIR__.'/lib/mmiinventory.lib.php';

if (!isModEnabled('mmiinventory') || !$user->hasRight('mmiinventory', 'read')) {
	accessforbidden();
}
$langs->loadLangs(array('stocks', 'mmiinventory@mmiinventory'));

$id = GETPOST('id', 'int');
$action = GETPOST('action', 'aZ09');
$filter = GETPOST('filter', 'aZ09');
$inv = new MMIInventory($db);
if ($inv->fetch($id) <= 0) {
	accessforbidden($langs->trans('MMIInventoryNotFound'));
}
$regul = new MMIInventoryRegul($inv);

/*
 * Actions
 */

if (in_array($action, array('resolve', 'regul', 'recount'), true) && !mmiinventory_check_token()) {
	setEventMessages($langs->trans('MMIInventoryBadToken'), null, 'errors');
	$action = '';
}
if ($action === 'resolve' && $user->hasRight('mmiinventory', 'control')) {
	$mode = GETPOST('mode', 'aZ09');
	$ddm = '';
	if ($mode === 'compte' && GETPOST('ddm', 'alphanohtml') !== '') {
		$d = MMIInventoryRules::parseDdm(GETPOST('ddm', 'alphanohtml'));
		if ($d['error'] !== '') {
			setEventMessages($d['error'], null, 'errors');
			$mode = '';
		}
		$ddm = $d['date'];
	}
	if ($mode !== '') {
		if ($inv->resolveConflict($user, GETPOST('lineid', 'int'), $mode, $ddm) > 0) {
			setEventMessages($langs->trans('MMIInventoryConflictResolved'), null, 'mesgs');
		} else {
			setEventMessages($inv->error, null, 'errors');
		}
	}
}
if ($action === 'recount' && $user->hasRight('mmiinventory', 'control')) {
	if ($inv->requestRecount($user, GETPOST('lineid', 'int'), GETPOST('motif', 'alphanohtml')) > 0) {
		setEventMessages($langs->trans('MMIInventoryRecountDone'), null, 'mesgs');
	} else {
		setEventMessages($inv->error, null, 'errors');
	}
}
$batchResult = null;
if ($action === 'regul' && $user->hasRight('mmiinventory', 'regulate')) {
	$batchResult = $regul->runBatch($user, 0, GETPOST('retry', 'int') ? true : false);
	if (!is_array($batchResult)) {
		setEventMessages($regul->error, null, 'errors');
		$batchResult = null;
	} else {
		$msg = $langs->trans('MMIInventoryRegulBatchDone', $batchResult['done'], $batchResult['ignored'], count($batchResult['errors']), $batchResult['remaining']);
		setEventMessages($msg, null, count($batchResult['errors']) ? 'warnings' : 'mesgs');
		if (count($batchResult['errors'])) {
			$list = array();
			foreach (array_slice($batchResult['errors'], 0, 30, true) as $lid => $err) {
				$list[] = $langs->trans('Line').' '.$lid.' : '.$err;
			}
			setEventMessages($langs->trans('MMIInventoryRegulErrors'), $list, 'errors');
		}
		if ($batchResult['finished']) {
			setEventMessages($langs->trans('MMIInventoryRegulFinished'), null, 'mesgs');
		}
		$inv->fetch($inv->id);
	}
}

/*
 * View
 */

llxHeader('', $langs->trans('MMIInventoryTabControl'));
mmiinventory_banner($inv, 'control');

$lines = $inv->computeLines($inv->getLines());

// Lots attendus non trouvés : à vérifier avant de régulariser (le cas typique de l'oubli).
if (in_array($inv->state, array(MMIInventory::STATE_COUNTING, MMIInventory::STATE_CONTROL), true)) {
	$missing = array_filter($lines, function ($l) {
		return $l->state !== MMIInventory::LINE_DONE && MMIInventory::isMissing($l);
	});
	if (count($missing)) {
		$q = 0.0;
		foreach ($missing as $l) {
			$q += (float) $l->qty_theo;
		}
		print '<div class="warning">'.$langs->trans('MMIInventoryMissingWarning', count($missing), price2num($q, 'MS'))
			.' <a href="'.$_SERVER['PHP_SELF'].'?id='.$inv->id.'&filter=manquants">'.$langs->trans('MMIInventoryMissingSee').'</a></div>';
	}
}

// Prévisualisation et exécution
if (in_array($inv->state, array(MMIInventory::STATE_CONTROL, MMIInventory::STATE_DONE), true)) {
	$pv = $regul->preview();
	print load_fiche_titre($langs->trans('MMIInventoryPreview'), '', '');
	print '<table class="noborder centpercent">';
	print '<tr class="liste_titre"><th>'.$langs->trans('MMIInventoryPreviewMovements').'</th><th class="right">'.$langs->trans('MMIInventoryQtyPlus').'</th><th class="right">'.$langs->trans('MMIInventoryQtyMinus').'</th>';
	print '<th class="right">'.$langs->trans('MMIInventoryValuePlus').'</th><th class="right">'.$langs->trans('MMIInventoryValueMinus').'</th><th class="right">'.$langs->trans('MMIInventoryPreviewLotsCreate').'</th>';
	print '<th class="right">'.$langs->trans('MMIInventoryPreviewZero').'</th><th class="right">'.$langs->trans('MMIInventoryPreviewIgnored').'</th><th class="right">'.$langs->trans('MMIInventoryPreviewBlocked').'</th><th class="right">'.$langs->trans('MMIInventoryPreviewDone').'</th></tr>';
	print '<tr class="oddeven"><td><b>'.$pv['movements'].'</b> / '.$pv['pending'].' '.$langs->trans('MMIInventoryLines').'</td>';
	print '<td class="right">'.price2num($pv['qty_plus'], 'MS').'</td><td class="right">'.price2num($pv['qty_minus'], 'MS').'</td>';
	print '<td class="right">'.price($pv['value_plus'], 0, $langs, 1, -1, 2, $conf->currency).'</td><td class="right">'.price($pv['value_minus'], 0, $langs, 1, -1, 2, $conf->currency).'</td>';
	print '<td class="right">'.$pv['lots_create'].' (+'.$pv['lots_complete'].' '.$langs->trans('MMIInventoryPreviewLotsComplete').')</td>';
	print '<td class="right">'.$pv['zero'].'</td><td class="right">'.$pv['ignored'].'</td><td class="right">'.$pv['blocked'].($pv['errors'] ? ' + '.$pv['errors'].' '.$langs->trans('MMIInventoryInError') : '').'</td><td class="right">'.$pv['done'].'</td></tr>';
	print '</table>';

	if ($inv->state === MMIInventory::STATE_CONTROL && $user->hasRight('mmiinventory', 'regulate')) {
		$auto = GETPOST('auto', 'int') ? 1 : 0;
		print '<form id="mmiinvregul" method="POST" action="'.$_SERVER['PHP_SELF'].'?id='.$inv->id.'">';
		print '<input type="hidden" name="token" value="'.newToken().'">';
		print '<input type="hidden" name="action" value="regul">';
		print '<div class="center">';
		print '<label><input type="checkbox" name="auto" value="1"'.($auto ? ' checked' : '').'> '.$langs->trans('MMIInventoryRegulAuto').'</label> &nbsp; ';
		print '<label><input type="checkbox" name="retry" value="1"'.(GETPOST('retry', 'int') ? ' checked' : '').'> '.$langs->trans('MMIInventoryRegulRetry').'</label> &nbsp; ';
		print '<input type="submit" class="button" value="'.$langs->trans('MMIInventoryRegulRun', getDolGlobalInt('MMIINVENTORY_REGUL_BATCH_SIZE', 50)).'">';
		print '</div></form>';
		// Enchaînement automatique des paquets tant qu'il en reste et qu'aucune erreur n'est apparue.
		if ($auto && is_array($batchResult) && $batchResult['remaining'] > 0 && $batchResult['processed'] > 0 && count($batchResult['errors']) == 0) {
			print '<div class="center opacitymedium">'.$langs->trans('MMIInventoryRegulContinuing', $batchResult['remaining']).'</div>';
			print '<script>setTimeout(function () { document.getElementById("mmiinvregul").submit(); }, 800);</script>';
		}
	}
	print '<br>';
}

// Filtres
$filters = array(
	'' => $langs->trans('All'),
	'ecarts' => $langs->trans('MMIInventoryFilterEcarts'),
	'conflits' => $langs->trans('MMIInventoryFilterConflicts'),
	'ajoutes' => $langs->trans('MMIInventoryFilterAdded'),
	'manquants' => $langs->trans('MMIInventoryFilterMissing'),
	'noncomptes' => $langs->trans('MMIInventoryFilterUncounted'),
	'erreurs' => $langs->trans('MMIInventoryFilterErrors'),
	'alertes' => $langs->trans('MMIInventoryFilterWarnings'),
	'peremption' => $langs->trans('MMIInventoryFilterExpiry'),
	'recompter' => $langs->trans('MMIInventoryFilterRecount'),
);
print '<div class="tabsElem">';
foreach ($filters as $k => $label) {
	$cls = ($k === $filter) ? 'butActionRefused' : 'butAction';
	print '<a class="'.$cls.'" href="'.$_SERVER['PHP_SELF'].'?id='.$inv->id.'&filter='.$k.'">'.$label.'</a> ';
}
print '</div>';

$shown = array();
foreach ($lines as $l) {
	$keep = true;
	switch ($filter) {
		case 'ecarts':
			$keep = ($l->ecart_calc != 0);
			break;
		case 'conflits':
			$keep = in_array($l->state, array(MMIInventory::LINE_CONFLICT, MMIInventory::LINE_OTHERPRODUCT), true);
			break;
		case 'ajoutes':
			$keep = ($l->origin !== MMIInventory::ORIGIN_PHOTO);
			break;
		case 'manquants':
			$keep = MMIInventory::isMissing($l);
			break;
		case 'noncomptes':
			$keep = ($l->qty_counted === null);
			break;
		case 'erreurs':
			$keep = ($l->state === MMIInventory::LINE_ERROR);
			break;
		case 'alertes':
			$keep = !empty($l->warning);
			break;
		case 'peremption':
			$keep = ($l->ddm_alert !== '');
			break;
		case 'recompter':
			$keep = ($l->state === MMIInventory::LINE_RECOUNT);
			break;
	}
	if ($keep) {
		$shown[] = $l;
	}
}

$canResolve = $user->hasRight('mmiinventory', 'control') && in_array($inv->state, array(MMIInventory::STATE_COUNTING, MMIInventory::STATE_CONTROL), true);
print '<div class="div-table-responsive"><table class="tagtable liste">';
print '<tr class="liste_titre"><th>'.$langs->trans('Product').'</th><th>'.$langs->trans('Batch').'</th><th>'.$langs->trans('MMIInventoryDdmFiche').'</th><th>'.$langs->trans('MMIInventoryDdmCounted').'</th>';
print '<th class="right">'.$langs->trans('MMIInventoryTheo').'</th><th class="right">'.$langs->trans('MMIInventoryMvtBetween').'</th><th class="right">'.$langs->trans('MMIInventoryCounted').'</th>';
print '<th class="right">'.$langs->trans('MMIInventoryEcart').'</th><th class="right">'.$langs->trans('MMIInventoryEcartValue').'</th><th>'.$langs->trans('Status').'</th><th>'.$langs->trans('MMIInventoryOrigin').'</th><th>'.$langs->trans('MMIInventoryRemarks').'</th></tr>';
foreach ($shown as $l) {
	print '<tr class="oddeven">';
	print '<td class="tdoverflowmax200" title="'.dol_escape_htmltag($l->product_label).'"><a href="'.DOL_URL_ROOT.'/product/card.php?id='.$l->fk_product.'">'.dol_escape_htmltag($l->product_ref).'</a></td>';
	print '<td>'.($l->lot_id ? '<a href="'.DOL_URL_ROOT.'/product/stock/productlot_card.php?id='.$l->lot_id.'">'.dol_escape_htmltag($l->batch).'</a>' : dol_escape_htmltag((string) $l->batch)).'</td>';
	print '<td>'.$inv->formatDdm($l->ddm_fiche).'</td>';
	$ddmc = $l->ddm_resolved ? $l->ddm_resolved : $l->ddm_counted;
	print '<td>'.$inv->formatDdm($ddmc).($l->ddm_resolved ? ' '.img_picto($langs->trans('MMIInventoryDdmResolved'), 'tick') : '').'</td>';
	print '<td class="right">'.price2num($l->qty_theo, 'MS').'</td>';
	print '<td class="right">'.price2num($l->mvt_between, 'MS').'</td>';
	print '<td class="right">'.($l->qty_counted === null ? '<span class="opacitymedium">—</span>' : price2num($l->qty_counted, 'MS')).'</td>';
	$ecartTxt = $l->treatment === 'ignore' ? '<span class="opacitymedium">'.$langs->trans('MMIInventoryUncountedIgnore').'</span>' : price2num($l->ecart_calc, 'MS');
	print '<td class="right'.($l->ecart_calc != 0 ? ' error' : '').'">'.$ecartTxt.($l->treatment === 'zero' && $l->state !== MMIInventory::LINE_DONE ? ' <span class="opacitymedium">(→ 0)</span>' : '').'</td>';
	print '<td class="right">'.price($l->ecart_calc * $l->pmp_calc, 0, $langs, 1, -1, 2).'</td>';
	print '<td>'.mmiinventory_state_badge($l->state).'</td>';
	print '<td>'.MMIInventory::originLabel($l->origin).'</td>';
	print '<td class="small">';
	if ($l->error) {
		print img_error().' '.dol_escape_htmltag($l->error).'<br>';
	}
	if ($l->warning) {
		print img_warning().' '.dol_escape_htmltag($l->warning).'<br>';
	}
	if ((float) $l->qty_theo < 0) {
		print img_warning().' '.$langs->trans('MMIInventoryNegativeTheo').'<br>';
	}
	if ($l->ddm_alert !== '') {
		$alertCls = array('proche' => 'status1', 'depassee' => 'status8', 'perime' => 'status9');
		print dolGetBadge($langs->trans('MMIInventoryDdmAlert_'.$l->ddm_alert), '', $alertCls[$l->ddm_alert]).'<br>';
	}
	if ($canResolve && !in_array($l->state, array(MMIInventory::LINE_DONE, MMIInventory::LINE_RECOUNT), true)) {
		print '<form method="POST" action="'.$_SERVER['PHP_SELF'].'?id='.$inv->id.'&filter='.urlencode($filter).'" class="inline-block mmiinv-recount">';
		print '<input type="hidden" name="token" value="'.newToken().'">';
		print '<input type="hidden" name="action" value="recount">';
		print '<input type="hidden" name="lineid" value="'.((int) $l->id).'">';
		print '<input type="text" name="motif" class="width100" placeholder="'.dol_escape_htmltag($langs->trans('MMIInventoryRecountMotif')).'">';
		print ' <button type="submit" class="button small">'.$langs->trans('MMIInventoryRecount').'</button>';
		print '</form><br>';
	}
	if ($l->state === MMIInventory::LINE_CONFLICT && $canResolve) {
		print '<form method="POST" action="'.$_SERVER['PHP_SELF'].'?id='.$inv->id.'&filter='.urlencode($filter).'" class="inline-block">';
		print '<input type="hidden" name="token" value="'.newToken().'">';
		print '<input type="hidden" name="action" value="resolve">';
		print '<input type="hidden" name="lineid" value="'.((int) $l->id).'">';
		print '<input type="text" name="ddm" class="width100" placeholder="JJ/MM/AAAA" value="'.dol_escape_htmltag($inv->formatDdm($l->ddm_counted)).'">';
		print ' <button type="submit" name="mode" value="compte" class="button small">'.$langs->trans('MMIInventoryResolveCounted').'</button>';
		if (!empty($l->ddm_fiche)) {
			print ' <button type="submit" name="mode" value="fiche" class="button small">'.$langs->trans('MMIInventoryResolveFiche').'</button>';
		}
		print '</form>';
	}
	print '</td></tr>';
}
if (!count($shown)) {
	print '<tr><td colspan="12"><span class="opacitymedium">'.$langs->trans('NoRecordFound').'</span></td></tr>';
}
print '</table></div>';

llxFooter();
$db->close();
