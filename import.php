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
 * \file    mmiinventory/import.php
 * \ingroup mmiinventory
 * \brief   Import CSV des comptages : dépôt, passage à blanc obligatoire, compte rendu, application.
 */

require_once 'env.inc.php';
require_once 'main_load.inc.php';
require_once DOL_DOCUMENT_ROOT.'/core/lib/files.lib.php';
require_once __DIR__.'/class/mmiinventory_import.class.php';
require_once __DIR__.'/lib/mmiinventory.lib.php';

if (!isModEnabled('mmiinventory') || !$user->hasRight('mmiinventory', 'read') || !$user->hasRight('mmiinventory', 'count')) {
	accessforbidden();
}
$langs->loadLangs(array('stocks', 'mmiinventory@mmiinventory'));

$id = GETPOST('id', 'int');
$action = GETPOST('action', 'aZ09');
$inv = new MMIInventory($db);
if ($inv->fetch($id) <= 0) {
	accessforbidden($langs->trans('MMIInventoryNotFound'));
}

$upload_dir = DOL_DATA_ROOT.'/mmiinventory/import/'.((int) $inv->id);
$defaultDate = GETPOST('default_date', 'alphanohtml');

/**
 * Date-heure de comptage par défaut saisie sur l'écran.
 *
 * @param  string   $value Valeur saisie
 * @return int|null        Timestamp, null si vide ; false si illisible
 */
function mmiinventory_default_ts($value)
{
	if (trim($value) === '') {
		return null;
	}
	$d = MMIInventoryRules::parseDateTime($value);
	if ($d['error'] !== '') {
		return false;
	}
	return dol_stringtotime($d['datetime'], 0);
}

$entries = null;
$summary = null;
$applied = null;
$fileKey = '';

if (in_array($action, array('dryrun', 'apply'), true)) {
	if (!mmiinventory_check_token()) {
		setEventMessages($langs->trans('MMIInventoryBadToken'), null, 'errors');
		$action = '';
	} elseif ($inv->state !== MMIInventory::STATE_COUNTING) {
		setEventMessages($langs->trans('MMIInventoryImportNotCounting'), null, 'errors');
		$action = '';
	}
}

if ($action === 'dryrun') {
	// Dépôt du fichier, conservé pour l'application (qui refait la même analyse).
	if (empty($_FILES['csvfile']['tmp_name']) || !is_uploaded_file($_FILES['csvfile']['tmp_name'])) {
		setEventMessages($langs->trans('MMIInventoryImportNoFile'), null, 'errors');
		$action = '';
	} else {
		dol_mkdir($upload_dir);
		$fileKey = dol_print_date(dol_now(), '%Y%m%d%H%M%S').'_'.dol_sanitizeFileName(basename($_FILES['csvfile']['name']));
		$moved = dol_move_uploaded_file($_FILES['csvfile']['tmp_name'], $upload_dir.'/'.$fileKey, 1, 0, $_FILES['csvfile']['error']);
		if (!(is_numeric($moved) && $moved > 0)) {
			setEventMessages($langs->trans('ErrorFileNotUploaded'), null, 'errors');
			$action = '';
		}
	}
}
if ($action === 'apply') {
	$fileKey = dol_sanitizeFileName(basename(GETPOST('filekey', 'alphanohtml')));
	if ($fileKey === '' || !is_file($upload_dir.'/'.$fileKey)) {
		setEventMessages($langs->trans('MMIInventoryImportNoDryRun'), null, 'errors');
		$action = '';
	}
}
if (in_array($action, array('dryrun', 'apply'), true)) {
	$ts = mmiinventory_default_ts($defaultDate);
	if ($ts === false) {
		setEventMessages($langs->trans('MMIInventoryImportBadDefaultDate'), null, 'errors');
		$action = '';
	} else {
		$imp = new MMIInventoryImport($inv);
		$rows = $imp->parseCsv(file_get_contents($upload_dir.'/'.$fileKey));
		if (!is_array($rows)) {
			setEventMessages($imp->error, null, 'errors');
			$action = '';
		} else {
			$entries = $imp->analyse($rows, $ts);
			$summary = MMIInventoryImport::summary($entries);
			if ($action === 'apply') {
				$applied = $imp->apply($user, $entries, $fileKey);
				if ($applied < 0) {
					setEventMessages($langs->trans('MMIInventoryImportFailed').' : '.$imp->error, null, 'errors');
				} else {
					setEventMessages($langs->trans('MMIInventoryImportDone', $applied), null, 'mesgs');
				}
			}
		}
	}
}

/*
 * View
 */

llxHeader('', $langs->trans('MMIInventoryTabImport'));
mmiinventory_banner($inv, 'import');

print '<div class="opacitymedium">'.$langs->trans('MMIInventoryImportHelp').'</div><br>';

if ($inv->state !== MMIInventory::STATE_COUNTING) {
	print '<div class="warning">'.$langs->trans('MMIInventoryImportNotCounting').'</div>';
} else {
	print '<form method="POST" enctype="multipart/form-data" action="'.$_SERVER['PHP_SELF'].'?id='.$inv->id.'">';
	print '<input type="hidden" name="token" value="'.newToken().'">';
	print '<input type="hidden" name="action" value="dryrun">';
	print '<table class="border centpercent">';
	print '<tr><td class="titlefield fieldrequired">'.$langs->trans('MMIInventoryImportFile').'</td><td><input type="file" name="csvfile" accept=".csv,.txt,text/csv"></td></tr>';
	print '<tr><td>'.$langs->trans('MMIInventoryImportDefaultDate').'</td><td><input type="text" name="default_date" class="minwidth150" placeholder="JJ/MM/AAAA HH:MM" value="'.dol_escape_htmltag($defaultDate).'"> <span class="opacitymedium">'.$langs->trans('MMIInventoryImportDefaultDateHelp').'</span></td></tr>';
	print '</table>';
	print '<div class="center"><input type="submit" class="button" value="'.$langs->trans('MMIInventoryImportDryRun').'"></div>';
	print '</form>';
}

if (is_array($entries)) {
	print '<br>';
	$title = ($action === 'apply' && $applied >= 0) ? $langs->trans('MMIInventoryImportReportApplied') : $langs->trans('MMIInventoryImportReportDryRun');
	print load_fiche_titre($title.' — '.dol_escape_htmltag($fileKey), '', '');
	print '<div class="info">'.$langs->trans('MMIInventoryImportSummary', $summary['total'], $summary['applied'], $summary['created'], $summary['rejected']);
	if ($summary['warnings']) {
		print '<br>'.img_warning().' '.$langs->trans('MMIInventoryImportSummaryWarnings', $summary['warnings']);
	}
	print '</div>';

	if ($action === 'dryrun' && ($summary['applied'] + $summary['created']) > 0) {
		print '<form method="POST" action="'.$_SERVER['PHP_SELF'].'?id='.$inv->id.'">';
		print '<input type="hidden" name="token" value="'.newToken().'">';
		print '<input type="hidden" name="action" value="apply">';
		print '<input type="hidden" name="filekey" value="'.dol_escape_htmltag($fileKey).'">';
		print '<input type="hidden" name="default_date" value="'.dol_escape_htmltag($defaultDate).'">';
		print '<div class="center"><input type="submit" class="button button-save" value="'.$langs->trans('MMIInventoryImportApply', $summary['applied'] + $summary['created']).'"></div>';
		print '</form><br>';
	}

	mmiinventory_print_import_report($inv, $entries);
}

llxFooter();
$db->close();
