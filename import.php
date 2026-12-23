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
require_once __DIR__.'/class/mmiinventory_sheet.class.php';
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

$sheets = new MMIInventorySheet($inv);

// Feuille de comptage : création (puis téléchargement immédiat) ou réexport pré-rempli.
if ($action === 'createsheet') {
	if (!mmiinventory_check_token()) {
		setEventMessages($langs->trans('MMIInventoryBadToken'), null, 'errors');
		$action = '';
	} elseif ($inv->state !== MMIInventory::STATE_COUNTING) {
		setEventMessages($langs->trans('MMIInventoryImportNotCounting'), null, 'errors');
		$action = '';
	} else {
		$num = $sheets->create($user, GETPOST('sheet_label', 'alphanohtml'), array(
			'filter_text' => GETPOST('sheet_filter', 'alphanohtml'),
			'fk_categorie' => GETPOST('sheet_categ', 'int') > 0 ? GETPOST('sheet_categ', 'int') : 0,
			'only_uncounted' => GETPOST('sheet_uncounted', 'int') ? 1 : 0,
			'with_known_lots' => GETPOST('sheet_knownlots', 'int') ? 1 : 0,
		));
		if ($num > 0) {
			header('Location: '.$_SERVER['PHP_SELF'].'?id='.$inv->id.'&created='.$num);
			exit;
		}
		setEventMessages($sheets->error, null, 'errors');
		$action = '';
	}
}
if ($action === 'sheet') {
	$sheet = $sheets->fetch(GETPOST('num', 'int'));
	if ($sheet) {
		$csv = $sheets->exportCsv($sheet);
		header('Content-Type: text/csv; charset=UTF-8');
		header('Content-Disposition: attachment; filename="'.dol_sanitizeFileName($sheet->code).'.csv"');
		print $csv;
		$db->close();
		exit;
	}
	setEventMessages($langs->trans('MMIInventorySheetNotFound'), null, 'errors');
	$action = '';
}
if (GETPOST('created', 'int') > 0) {
	$created = $sheets->fetch(GETPOST('created', 'int'));
	if ($created) {
		setEventMessages($langs->trans('MMIInventorySheetCreated', $created->code), null, 'mesgs');
	}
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

// ── Feuilles de comptage ────────────────────────────────────────────────────
print load_fiche_titre($langs->trans('MMIInventorySheets'), '', '');
print '<div class="opacitymedium">'.$langs->trans('MMIInventorySheetsHelp').'</div><br>';
$list = $sheets->fetchAll();
print '<div class="div-table-responsive"><table class="noborder centpercent" id="mmiinv-sheets">';
print '<tr class="liste_titre"><th>'.$langs->trans('MMIInventorySheet').'</th><th>'.$langs->trans('Label').'</th><th>'.$langs->trans('MMIInventorySheetScope').'</th><th>'.$langs->trans('Author').'</th>';
print '<th class="right">'.$langs->trans('MMIInventorySheetImports').'</th><th class="right">'.$langs->trans('MMIInventorySheetCounts').'</th><th></th></tr>';
foreach ($list as $s) {
	$scope = array();
	if ($s->filter_text) {
		$scope[] = '« '.dol_escape_htmltag($s->filter_text).' »';
	}
	if ($s->fk_categorie) {
		require_once DOL_DOCUMENT_ROOT.'/categories/class/categorie.class.php';
		$cat = new Categorie($db);
		$scope[] = $cat->fetch($s->fk_categorie) > 0 ? dol_escape_htmltag($cat->label) : '#'.((int) $s->fk_categorie);
	}
	if ($s->only_uncounted) {
		$scope[] = $langs->trans('MMIInventorySheetOnlyUncountedShort');
	}
	print '<tr class="oddeven"><td><b>'.dol_escape_htmltag($s->code).'</b></td><td>'.dol_escape_htmltag((string) $s->label).'</td>';
	print '<td>'.(count($scope) ? implode(', ', $scope) : $langs->trans('All')).'</td><td>'.dol_escape_htmltag((string) $s->author).'<br><span class="opacitymedium">'.dol_print_date($db->jdate($s->datec), 'dayhour').'</span></td>';
	print '<td class="right">'.((int) $s->nb_import).($s->date_last_import ? '<br><span class="opacitymedium">'.dol_print_date($db->jdate($s->date_last_import), 'dayhour').'</span>' : '').'</td>';
	print '<td class="right">'.$s->nb_counts.' / '.$s->nb_lines.' '.$langs->trans('MMIInventoryLines').'</td>';
	print '<td class="right"><a class="butAction" href="'.$_SERVER['PHP_SELF'].'?id='.$inv->id.'&action=sheet&num='.((int) $s->num).'">'.$langs->trans($s->nb_import ? 'MMIInventorySheetDownloadFilled' : 'MMIInventorySheetDownload').'</a></td></tr>';
}
if (!count($list)) {
	print '<tr><td colspan="7"><span class="opacitymedium">'.$langs->trans('MMIInventorySheetNone').'</span></td></tr>';
}
print '</table></div>';
if ($inv->state === MMIInventory::STATE_COUNTING) {
	$form = new Form($db);
	print '<form method="POST" action="'.$_SERVER['PHP_SELF'].'?id='.$inv->id.'">';
	print '<input type="hidden" name="token" value="'.newToken().'">';
	print '<input type="hidden" name="action" value="createsheet">';
	print '<table class="border centpercent">';
	print '<tr><td class="titlefield">'.$langs->trans('Label').'</td><td><input type="text" name="sheet_label" class="minwidth300" placeholder="'.dol_escape_htmltag($langs->trans('MMIInventorySheetLabelHelp')).'"></td></tr>';
	print '<tr><td>'.$langs->trans('MMIInventorySheetFilter').'</td><td><input type="text" name="sheet_filter" class="minwidth200"></td></tr>';
	print '<tr><td>'.$langs->trans('Category').'</td><td>'.$form->select_all_categories('product', '', 'sheet_categ', 64, 0, 0, 0, 'minwidth200').'</td></tr>';
	print '<tr><td>'.$langs->trans('MMIInventorySheetOnlyUncounted').'</td><td><input type="checkbox" name="sheet_uncounted" value="1"></td></tr>';
	print '<tr><td>'.$langs->trans('MMIInventorySheetKnownLots').'</td><td><input type="checkbox" name="sheet_knownlots" value="1"> <span class="opacitymedium">'.$langs->trans('MMIInventorySheetKnownLotsHelp').'</span></td></tr>';
	print '</table>';
	print '<div class="center"><input type="submit" class="button" value="'.$langs->trans('MMIInventorySheetCreate').'"></div>';
	print '</form>';
}
print '<br>';

// ── Import d'un fichier (feuille remplie, ou CSV libre) ──────────────────────
print load_fiche_titre($langs->trans('MMIInventoryImportTitle'), '', '');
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
	if (!empty($imp) && $imp->sheetNum) {
		print '<br><b>'.$langs->trans('MMIInventorySheetImportInfo', $imp->sheetCode, $summary['skipped']).'</b>';
		if ($imp->replaced && $action === 'dryrun') {
			print '<br>'.img_warning().' '.$langs->trans('MMIInventorySheetReplaceInfo', $imp->replaced);
		}
	}
	print '</div>';

	// Réimport d'une feuille : ce qui change par rapport à son import précédent (avant d'écraser).
	if ($action === 'dryrun' && !empty($imp) && ($diff = $imp->diffWithPrevious($entries)) !== null) {
		$c = $diff['counts'];
		print load_fiche_titre($langs->trans('MMIInventorySheetDiffTitle', $imp->sheetCode), '', '');
		print '<div class="opacitymedium marginbottomonly">'.$langs->trans('MMIInventorySheetDiffSummary', $c['modifie'], $c['ajoute'], $c['retire'], $c['nouveau'], $c['inchange']).'</div>';
		$changes = array_filter($diff['rows'], function ($r) {
			return $r['kind'] !== 'inchange';
		});
		if (count($changes)) {
			$badge = array('retire' => 'status8', 'modifie' => 'status1', 'nouveau' => 'status4', 'ajoute' => 'status4');
			$fmt = function ($q) {
				return $q === null ? '<span class="opacitymedium">—</span>' : price2num($q, 'MS');
			};
			print '<div class="div-table-responsive"><table class="tagtable liste" id="mmiinv-sheet-diff">';
			print '<tr class="liste_titre"><th>'.$langs->trans('Status').'</th><th>'.$langs->trans('Product').'</th><th>'.$langs->trans('Batch').'</th>';
			print '<th class="right">'.$langs->trans('MMIInventorySheetDiffBefore').'</th><th class="right">'.$langs->trans('MMIInventorySheetDiffAfter').'</th><th>DDM</th></tr>';
			foreach ($changes as $r) {
				$ddm = ($r['old_ddm'] !== '' && $r['new_ddm'] !== '' && $r['old_ddm'] !== $r['new_ddm'])
					? $inv->formatDdm($r['old_ddm']).' → <b>'.$inv->formatDdm($r['new_ddm']).'</b>' : $inv->formatDdm($r['new_ddm'] !== '' ? $r['new_ddm'] : $r['old_ddm']);
				print '<tr class="oddeven"><td>'.dolGetBadge($langs->trans('MMIInventorySheetDiff_'.$r['kind']), '', $badge[$r['kind']]).'</td>';
				print '<td>'.dol_escape_htmltag($r['ref']).'</td><td>'.dol_escape_htmltag($r['batch']).'</td>';
				print '<td class="right">'.$fmt($r['old_qty']).'</td><td class="right"><b>'.$fmt($r['new_qty']).'</b></td><td class="nowraponall">'.$ddm.'</td></tr>';
			}
			print '</table></div>';
		} else {
			print '<div class="info">'.$langs->trans('MMIInventorySheetDiffNone').'</div>';
		}
		print '<br>';
	}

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
