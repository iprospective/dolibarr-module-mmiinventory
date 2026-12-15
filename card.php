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
 * \file    mmiinventory/card.php
 * \ingroup mmiinventory
 * \brief   Fiche d'inventaire : création, démarrage (photo), avancement, changements d'état.
 */

require_once 'env.inc.php';
require_once 'main_load.inc.php';
require_once DOL_DOCUMENT_ROOT.'/product/class/html.formproduct.class.php';
require_once __DIR__.'/class/mmiinventory.class.php';
require_once __DIR__.'/lib/mmiinventory.lib.php';

if (!isModEnabled('mmiinventory') || !$user->hasRight('mmiinventory', 'read')) {
	accessforbidden();
}
$langs->loadLangs(array('stocks', 'mmiinventory@mmiinventory'));

$id = GETPOST('id', 'int');
$action = GETPOST('action', 'aZ09');

$inv = new MMIInventory($db);
if ($id > 0 && $inv->fetch($id) <= 0) {
	accessforbidden($langs->trans('MMIInventoryNotFound'));
}

/*
 * Actions
 */

$writeActions = array('add', 'start', 'tocontrol', 'tocounting', 'cancel');
if (in_array($action, $writeActions, true) && !mmiinventory_check_token()) {
	setEventMessages($langs->trans('MMIInventoryBadToken'), null, 'errors');
	$action = '';
}

if ($action === 'add' && $user->hasRight('mmiinventory', 'admin')) {
	$newid = $inv->create($user, GETPOST('title', 'alphanohtml'), GETPOST('fk_warehouse', 'int'), array(
		'include_zero' => GETPOST('include_zero', 'int') ? 1 : 0,
		'uncounted_mode' => GETPOST('uncounted_mode', 'aZ09'),
		'blind' => GETPOST('blind', 'int') ? 1 : 0,
	));
	if ($newid > 0) {
		if (GETPOST('start_now', 'int')) {
			$report = $inv->start($user);
			if (is_array($report)) {
				mmiinventory_photo_messages($report);
			} else {
				setEventMessages($inv->error, null, 'errors');
			}
		}
		header('Location: '.$_SERVER['PHP_SELF'].'?id='.$newid);
		exit;
	}
	setEventMessages($inv->error, $inv->errors, 'errors');
	$action = 'create';
}
if ($action === 'start' && $inv->id && $user->hasRight('mmiinventory', 'admin')) {
	$report = $inv->start($user);
	if (is_array($report)) {
		mmiinventory_photo_messages($report);
	} else {
		setEventMessages($inv->error, null, 'errors');
	}
}
if ($action === 'tocontrol' && $inv->id && $user->hasRight('mmiinventory', 'control')) {
	if ($inv->setState($user, MMIInventory::STATE_CONTROL) <= 0) {
		setEventMessages($inv->error, null, 'errors');
	}
}
if ($action === 'tocounting' && $inv->id && $user->hasRight('mmiinventory', 'control')) {
	if ($inv->setState($user, MMIInventory::STATE_COUNTING) <= 0) {
		setEventMessages($inv->error, null, 'errors');
	}
}
if ($action === 'cancel' && $inv->id && $user->hasRight('mmiinventory', 'admin')) {
	if ($inv->setState($user, MMIInventory::STATE_CANCELED) <= 0) {
		setEventMessages($inv->error, null, 'errors');
	}
}

/**
 * Messages du compte rendu de photo.
 *
 * @param  array $report Compte rendu de MMIInventory::start()
 * @return void
 */
function mmiinventory_photo_messages($report)
{
	setEventMessages('Photo prise : '.$report['lines'].' ligne(s), dont '.$report['batches'].' lot(s) et '.$report['zero'].' produit(s) à stock nul.', null, 'mesgs');
	if (count($report['anomalies'])) {
		$list = array_slice($report['anomalies'], 0, 30);
		if (count($report['anomalies']) > 30) {
			$list[] = '… et '.(count($report['anomalies']) - 30).' autre(s)';
		}
		setEventMessages(count($report['anomalies']).' anomalie(s) de stock relevée(s) à la photo :', $list, 'warnings');
	}
}

/*
 * View
 */

$form = new Form($db);
llxHeader('', $langs->trans('MMIInventory'));

if ($action === 'create' && $user->hasRight('mmiinventory', 'admin')) {
	$formproduct = new FormProduct($db);
	print load_fiche_titre($langs->trans('MMIInventoryNew'), '', 'inventory');
	print '<form method="POST" action="'.$_SERVER['PHP_SELF'].'">';
	print '<input type="hidden" name="token" value="'.newToken().'">';
	print '<input type="hidden" name="action" value="add">';
	print dol_get_fiche_head(array(), '');
	print '<table class="border centpercent tableforfieldcreate">';
	print '<tr><td class="titlefieldcreate">'.$langs->trans('Label').'</td><td><input type="text" name="title" class="minwidth300" value="'.dol_escape_htmltag(GETPOST('title', 'alphanohtml')).'"></td></tr>';
	print '<tr><td class="fieldrequired">'.$langs->trans('Warehouse').'</td><td>'.$formproduct->selectWarehouses(GETPOST('fk_warehouse', 'int'), 'fk_warehouse', 'warehouseopen', 1).'</td></tr>';
	$mode = getDolGlobalString('MMIINVENTORY_UNCOUNTED_DEFAULT', 'zero');
	print '<tr><td>'.$langs->trans('MMIINVENTORY_UNCOUNTED_DEFAULT').'</td><td>'.Form::selectarray('uncounted_mode', array('zero' => $langs->trans('MMIInventoryUncountedZero'), 'ignore' => $langs->trans('MMIInventoryUncountedIgnore')), $mode).'</td></tr>';
	print '<tr><td>'.$langs->trans('MMIINVENTORY_INCLUDE_ZERO_DEFAULT').'</td><td><input type="checkbox" name="include_zero" value="1"'.(getDolGlobalInt('MMIINVENTORY_INCLUDE_ZERO_DEFAULT') ? ' checked' : '').'></td></tr>';
	print '<tr><td>'.$langs->trans('MMIINVENTORY_BLIND_DEFAULT').'</td><td><input type="checkbox" name="blind" value="1"'.(getDolGlobalInt('MMIINVENTORY_BLIND_DEFAULT') ? ' checked' : '').'></td></tr>';
	print '<tr><td>'.$langs->trans('MMIInventoryStartNow').'</td><td><input type="checkbox" name="start_now" value="1" checked> <span class="opacitymedium">'.$langs->trans('MMIInventoryStartNowHelp').'</span></td></tr>';
	print '</table>';
	print dol_get_fiche_end();
	print '<div class="center"><input type="submit" class="button button-save" value="'.$langs->trans('Create').'"> ';
	print '<a class="button button-cancel" href="'.dol_buildpath('/mmiinventory/list.php', 1).'">'.$langs->trans('Cancel').'</a></div>';
	print '</form>';
	llxFooter();
	$db->close();
	exit;
}

if (!$inv->id) {
	accessforbidden($langs->trans('MMIInventoryNotFound'));
}

mmiinventory_banner($inv, 'card');

$stats = $inv->stats();
print '<div class="fichecenter"><div class="fichehalfleft">';
print '<table class="border centpercent tableforfield">';
print '<tr><td class="titlefield">'.$langs->trans('MMIINVENTORY_UNCOUNTED_DEFAULT').'</td><td>'.($inv->uncounted_mode === 'ignore' ? $langs->trans('MMIInventoryUncountedIgnore') : $langs->trans('MMIInventoryUncountedZero')).'</td></tr>';
print '<tr><td>'.$langs->trans('MMIINVENTORY_INCLUDE_ZERO_DEFAULT').'</td><td>'.yn($inv->include_zero).'</td></tr>';
print '<tr><td>'.$langs->trans('MMIINVENTORY_BLIND_DEFAULT').'</td><td>'.yn($inv->blind).'</td></tr>';
print '<tr><td>'.$langs->trans('MMIInventoryCode').'</td><td>'.dol_escape_htmltag($inv->inventorycode).'</td></tr>';
print '<tr><td>'.$langs->trans('DateCreation').'</td><td>'.dol_print_date($inv->datec, 'dayhour').'</td></tr>';
print '<tr><td>'.$langs->trans('MMIInventoryDateControl').'</td><td>'.dol_print_date($inv->date_control, 'dayhour').'</td></tr>';
print '<tr><td>'.$langs->trans('MMIInventoryDateRegul').'</td><td>'.dol_print_date($inv->date_regul, 'dayhour').'</td></tr>';
print '</table>';
print '</div><div class="fichehalfright">';
print '<table class="noborder centpercent"><tr class="liste_titre"><th>'.$langs->trans('MMIInventoryProgress').'</th><th class="right">'.$langs->trans('MMIInventoryLines').'</th></tr>';
print '<tr class="oddeven"><td><b>'.$langs->trans('Total').'</b></td><td class="right"><b>'.$stats['total'].'</b></td></tr>';
foreach (array('a_compter', 'a_recompter', 'compte', 'conflit_ddm', 'autre_produit', 'erreur', 'regularise', 'ignore') as $s) {
	if (!empty($stats['state'][$s])) {
		print '<tr class="oddeven"><td>'.mmiinventory_state_badge($s).'</td><td class="right">'.$stats['state'][$s].'</td></tr>';
	}
}
foreach (array('photo', 'comptage', 'import') as $o) {
	if (!empty($stats['origin'][$o])) {
		print '<tr class="oddeven"><td class="opacitymedium">'.$langs->trans('MMIInventoryOrigin').' : '.MMIInventory::originLabel($o).'</td><td class="right">'.$stats['origin'][$o].'</td></tr>';
	}
}
print '</table>';
if ($stats['total'] > 0) {
	print '<div class="margintoponly"><a class="butAction" href="'.dol_buildpath('/mmiinventory/lines.php', 1).'?id='.$inv->id.'">'.$langs->trans('MMIInventorySeeLines', $stats['total']).'</a></div>';
}
print '</div></div><div class="clearboth"></div>';
if ($inv->state === MMIInventory::STATE_DRAFT) {
	print '<div class="warning">'.$langs->trans('MMIInventoryLinesDraft').'</div>';
} elseif ($inv->blind) {
	print '<div class="info">'.$langs->trans('MMIInventoryCardBlind').'</div>';
}

print '<div class="tabsAction">';
$tok = '&token='.newToken();
if ($inv->state === MMIInventory::STATE_DRAFT && $user->hasRight('mmiinventory', 'admin')) {
	print dolGetButtonAction('', $langs->trans('MMIInventoryStart'), 'default', $_SERVER['PHP_SELF'].'?id='.$inv->id.'&action=start'.$tok);
}
if ($inv->state === MMIInventory::STATE_COUNTING && $user->hasRight('mmiinventory', 'count')) {
	print dolGetButtonAction('', $langs->trans('MMIInventoryCountButton'), 'default', dol_buildpath('/mmiinventory/count.php', 1).'?id='.$inv->id);
}
if ($inv->state === MMIInventory::STATE_COUNTING && $user->hasRight('mmiinventory', 'control')) {
	print dolGetButtonAction('', $langs->trans('MMIInventoryToControl'), 'default', $_SERVER['PHP_SELF'].'?id='.$inv->id.'&action=tocontrol'.$tok);
}
if ($inv->state === MMIInventory::STATE_CONTROL && $user->hasRight('mmiinventory', 'control')) {
	print dolGetButtonAction('', $langs->trans('MMIInventoryToCounting'), 'default', $_SERVER['PHP_SELF'].'?id='.$inv->id.'&action=tocounting'.$tok);
}
if (in_array($inv->state, array(MMIInventory::STATE_DRAFT, MMIInventory::STATE_COUNTING, MMIInventory::STATE_CONTROL), true) && $user->hasRight('mmiinventory', 'admin')) {
	print dolGetButtonAction('', $langs->trans('MMIInventoryCancel'), 'danger', $_SERVER['PHP_SELF'].'?id='.$inv->id.'&action=cancel'.$tok);
}
print '</div>';

llxFooter();
$db->close();
