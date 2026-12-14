<?php
/**
 * RM4112 — répétition technique au volume réel (chapitre 53 § 9), dans une transaction ANNULÉE.
 *
 * Sur un entrepôt réel de la base (par défaut celui qui a le plus de produits en stock) :
 *   1. création de l'inventaire et photo du stock par lot ;
 *   2. comptage simulé par import CSV : la plupart des lignes comptées juste, des écarts, des lignes
 *      non comptées, des conflits de DDM, des saisies en deux fois (deux compteurs), des lots connus à
 *      stock 0 retrouvés en rayon (cas RM3997), des lots inconnus avec DDM au mois, et sans DDM ;
 *   3. passage à blanc puis application de l'import ;
 *   4. conflits tranchés, passage en contrôle, prévisualisation ;
 *   5. régularisation par paquets, reprise des erreurs ;
 *   6. contrôles de fin et totaux ;
 *   7. PDF de synthèse. La photo relève aussi les lots proches, dépassés ou périmés.
 * Chaque étape est chronométrée. Tout est annulé à la fin : la base n'est pas modifiée.
 *
 * Mesures légèrement optimistes : dans la vraie régularisation chaque ligne est validée à part
 * (une écriture disque par ligne) ; ici tout reste dans une seule transaction.
 *
 * Mode --feuilles : le comptage passe par une feuille de comptage (export, remplissage, import, réexport
 * pré-rempli, corrections, réimport) au lieu d'un CSV libre ; vérifie qu'aucune saisie n'est comptée deux fois.
 *
 * Lancer : php7.4 htdocs/custom/mmiinventory/test/rehearsal/volume_rehearsal.php [id_entrepôt] [graine] [--feuilles]
 * Refusé si la conf déclare une prod ($dolibarr_main_prod). NE PAS lancer en prod.
 */
if (php_sapi_name() !== 'cli') {
	exit(1);
}
define('NOREQUIREMENU', 1);
define('NOREQUIREHTML', 1);
define('NOCSRFCHECK', 1);
$racine = realpath(__DIR__.'/../../../..');
$_SERVER['DOCUMENT_ROOT'] = $racine;
chdir($racine);
require_once $racine.'/master.inc.php';
require_once __DIR__.'/../../class/mmiinventory_import.class.php';
require_once __DIR__.'/../../class/mmiinventory_regul.class.php';
require_once __DIR__.'/../../class/mmiinventory_pdf.class.php';
require_once __DIR__.'/../../class/mmiinventory_sheet.class.php';

global $db, $conf, $user, $dolibarr_main_prod;
if (!empty($dolibarr_main_prod)) {
	echo "Refusé : la conf déclare une prod.\n";
	exit(2);
}

$conf->global->MAIN_DISABLE_ALL_MAILS = 1;
$conf->global->MMIPRESTASYNC_SYNC = 0;
$conf->global->MMIPRODUCT_STOCK_NEGATIVE_ALERT = 0;
if (empty($conf->mmiinventory)) {
	$conf->mmiinventory = new stdClass();
}
$conf->mmiinventory->enabled = 1;
$user = new User($db);
$o = $db->fetch_object($db->query('SELECT rowid FROM '.MAIN_DB_PREFIX.'user WHERE admin=1 AND statut=1 ORDER BY rowid LIMIT 1'));
$user->fetch($o->rowid);
$user->getrights();

$sheetsMode = in_array('--feuilles', $argv, true);
$args = array_values(array_filter(array_slice($argv, 1), 'ctype_digit'));
$whid = isset($args[0]) ? (int) $args[0] : 0;
$seed = isset($args[1]) ? (int) $args[1] : 4112;
mt_srand($seed);
if (!$whid) {
	$o = $db->fetch_object($db->query('SELECT fk_entrepot, COUNT(*) as n FROM '.MAIN_DB_PREFIX.'product_stock WHERE reel <> 0 GROUP BY fk_entrepot ORDER BY n DESC LIMIT 1'));
	$whid = (int) $o->fk_entrepot;
}

$t0 = microtime(true);
$times = array();
function lap($label)
{
	global $t0, $times;
	$t = microtime(true);
	$times[] = array($label, $t - $t0);
	printf("  %-46s %7.1f s\n", $label, $t - $t0);
	$t0 = $t;
}
function pct($n)
{
	return mt_rand(1, 1000) <= $n * 10;
}

echo "Répétition technique mmiinventory — entrepôt ".$whid.", graine ".$seed."\n";
$db->begin();

// 1. Photo
$inv = new MMIInventory($db);
$invid = $inv->create($user, 'Répétition volume RM4112', $whid, array('uncounted_mode' => 'zero'));
$rep = $inv->start($user);
if (!is_array($rep)) {
	echo 'Photo KO : '.$inv->error."\n";
	$db->rollback();
	exit(1);
}
$inv->fetch($invid);
$alerts = array('proche' => 0, 'depassee' => 0, 'perime' => 0);
foreach ($inv->computeLines($inv->getLines()) as $l) {
	if (!empty($l->ddm_alert)) {
		$alerts[$l->ddm_alert]++;
	}
}
lap('1. photo ('.$rep['lines'].' lignes, '.$rep['batches'].' lots)');

if (!$sheetsMode) {
// 2. CSV simulé
$p = MAIN_DB_PREFIX;
$lines = $inv->getLines();
$csv = array('ref;lot;ddm;qte');
$plan = array('juste' => 0, 'ecart' => 0, 'non_compte' => 0, 'conflit' => 0, 'deux_fois' => 0, 'stock0' => 0, 'inconnu' => 0, 'inconnu_sans_ddm' => 0);
foreach ($lines as $l) {
	$theo = max(0, (float) $l->qty_theo);
	if (pct(3)) {
		$plan['non_compte']++;
		continue;
	}
	$qty = $theo;
	if (pct(6)) {
		$qty = max(0, $theo + (mt_rand(0, 1) ? 1 : -1) * mt_rand(1, 3));
		$plan['ecart']++;
	} else {
		$plan['juste']++;
	}
	$ddm = $l->ddm_fiche ? substr($l->ddm_fiche, 8, 2).'/'.substr($l->ddm_fiche, 5, 2).'/'.substr($l->ddm_fiche, 0, 4) : '';
	if ($l->batch && $l->ddm_fiche && pct(2)) {
		$ddm = '15/'.substr($l->ddm_fiche, 5, 2).'/'.substr($l->ddm_fiche, 0, 4);
		if ($ddm === substr($l->ddm_fiche, 8, 2).'/'.substr($l->ddm_fiche, 5, 2).'/'.substr($l->ddm_fiche, 0, 4)) {
			$ddm = '14/'.substr($l->ddm_fiche, 5, 2).'/'.substr($l->ddm_fiche, 0, 4);
		}
		$plan['conflit']++;
	}
	if ($qty >= 2 && pct(5)) {
		$a = floor($qty / 2);
		$csv[] = $l->product_ref.';'.$l->batch.';'.$ddm.';'.$a;
		$csv[] = $l->product_ref.';'.$l->batch.';'.$ddm.';'.($qty - $a);
		$plan['deux_fois']++;
	} else {
		$csv[] = $l->product_ref.';'.$l->batch.';'.$ddm.';'.$qty;
	}
}
// Lots connus à stock 0 (ou hors photo) de produits de l'entrepôt : retrouvés en rayon.
$sql = "SELECT pr.ref, pl.batch, DATE(pl.sellby) as ddm FROM ".$p."product_lot as pl";
$sql .= " INNER JOIN ".$p."product as pr ON pr.rowid = pl.fk_product";
$sql .= " INNER JOIN ".$p."product_stock as ps ON ps.fk_product = pl.fk_product AND ps.fk_entrepot = ".((int) $whid);
$sql .= " LEFT JOIN ".$p."mmiinventory_line as ml ON ml.fk_inventory = ".((int) $invid)." AND ml.fk_product = pl.fk_product AND ml.batch = pl.batch";
$sql .= " WHERE ml.rowid IS NULL AND pr.tobatch = 1 ORDER BY pl.rowid DESC LIMIT 40";
$res = $db->query($sql);
while ($res && ($o = $db->fetch_object($res))) {
	$ddm = $o->ddm ? substr($o->ddm, 8, 2).'/'.substr($o->ddm, 5, 2).'/'.substr($o->ddm, 0, 4) : '12/2027';
	$csv[] = $o->ref.';'.$o->batch.';'.$ddm.';'.mt_rand(1, 3);
	$plan['stock0']++;
}
// Lots inconnus : 15 avec DDM au mois, 3 sans DDM (rejetés).
$batchProducts = array();
foreach ($lines as $l) {
	if ($l->batch) {
		$batchProducts[$l->product_ref] = 1;
	}
}
$refs = array_keys($batchProducts);
for ($i = 0; $i < 18 && count($refs); $i++) {
	$ref = $refs[mt_rand(0, count($refs) - 1)];
	$csv[] = $ref.';REPET'.$seed.'X'.$i.';'.($i < 15 ? sprintf('%02d/2027', mt_rand(1, 12)) : '').';'.mt_rand(1, 6);
	$plan[$i < 15 ? 'inconnu' : 'inconnu_sans_ddm']++;
}
echo '       péremption à la photo : '.$alerts['proche'].' proche(s), '.$alerts['depassee'].' dépassée(s), '.$alerts['perime'].' périmé(s)'."\n";
lap('2. CSV simulé ('.(count($csv) - 1).' lignes de comptage)');
foreach ($plan as $k => $v) {
	echo '       '.$k.' : '.$v."\n";
}

// 3. Import à blanc puis réel
$imp = new MMIInventoryImport($inv);
$rows = $imp->parseCsv(implode("\n", $csv)."\n");
$entries = $imp->analyse($rows);
$sum = MMIInventoryImport::summary($entries);
lap('3a. passage à blanc');
echo '       appliquées '.$sum['applied'].', créées '.$sum['created'].', rejetées '.$sum['rejected'].', alertes '.$sum['warnings']."\n";
$rejets = array();
foreach ($entries as $e) {
	if ($e['status'] === MMIInventoryImport::REJECTED) {
		$k = preg_replace('/« [^»]*»/u', '«…»', $e['reason']);
		$rejets[$k] = isset($rejets[$k]) ? $rejets[$k] + 1 : 1;
	}
}
foreach ($rejets as $k => $n) {
	echo '       rejet × '.$n.' : '.$k."\n";
}
$n = $imp->apply($user, $entries, 'repetition.csv');
lap('3b. import appliqué ('.$n.' saisies)');
if ($n <= 0) {
	echo '       KO : '.$imp->error."\n";
}

} else {
	// 2-3 (mode --feuilles). Une feuille sur tout l'entrepôt, remplie, importée, réexportée
	// pré-remplie, corrigée, réimportée : vérifie le remplacement sans double compte au volume réel.
	$sh = new MMIInventorySheet($inv);
	$num = $sh->create($user, 'Répétition', array('with_known_lots' => 1));
	$sheet = $sh->fetch($num);
	$csv = $sh->exportCsv($sheet);
	$rows = array_map(function ($l) {
		return str_getcsv($l, ';');
	}, explode("\n", trim(substr($csv, 3))));
	$head = array_shift($rows);
	$ix = array_flip($head);
	lap('2. feuille '.$sheet->code.' exportée ('.count($rows).' lignes)');
	$plan = array('juste' => 0, 'ecart' => 0, 'vide' => 0, 'stock0_retrouve' => 0, 'ajout_bas' => 0);
	$expected = array();	// clé produit|lot => quantité attendue après le dernier import
	foreach ($rows as $k => $r) {
		$theo = $r[$ix['ligne']] === '' ? 0 : max(0, (float) str_replace(',', '.', $r[$ix['stock_attendu']]));
		if ($r[$ix['ligne']] === '') {
			if (pct(4)) {
				$rows[$k][$ix['qte']] = (string) mt_rand(1, 3);
				$plan['stock0_retrouve']++;
			}
		} elseif (pct(3)) {
			$plan['vide']++;
		} elseif (pct(6)) {
			$rows[$k][$ix['qte']] = (string) max(0, $theo + (mt_rand(0, 1) ? 1 : -1) * mt_rand(1, 3));
			$plan['ecart']++;
		} else {
			$rows[$k][$ix['qte']] = (string) $theo;
			$plan['juste']++;
		}
	}
	$refs = array();
	foreach ($rows as $r) {
		if ($r[$ix['lot']] !== '') {
			$refs[$r[$ix['ref']]] = 1;
		}
	}
	$refs = array_keys($refs);
	for ($i = 0; $i < 15 && count($refs); $i++) {
		$add = array_fill(0, count($head), '');
		$add[$ix['ref']] = $refs[mt_rand(0, count($refs) - 1)];
		$add[$ix['lot']] = 'REPET'.$seed.'F'.$i;
		$add[$ix['ddm']] = sprintf('%02d/2027', mt_rand(1, 12));
		$add[$ix['qte']] = (string) mt_rand(1, 6);
		$rows[] = $add;
		$plan['ajout_bas']++;
	}
	foreach ($plan as $k => $v) {
		echo '       '.$k.' : '.$v."\n";
	}
	$toCsv = function ($head, $rows) {
		$fh = fopen('php://temp', 'r+');
		fputcsv($fh, $head, ';');
		foreach ($rows as $r) {
			fputcsv($fh, $r, ';');
		}
		rewind($fh);
		return stream_get_contents($fh);
	};
	$imp = new MMIInventoryImport($inv);
	$entries = $imp->analyse($imp->parseCsv($toCsv($head, $rows)));
	$sum = MMIInventoryImport::summary($entries);
	$n = $imp->apply($user, $entries, 'repetition');
	lap('3a. import F01 ('.$n.' saisies, '.$sum['skipped'].' vides, '.$sum['rejected'].' rejets)');
	$before = $db->fetch_object($db->query("SELECT SUM(qty_counted) as s, COUNT(qty_counted) as n FROM ".MAIN_DB_PREFIX."mmiinventory_line WHERE fk_inventory = ".((int) $invid)));
	// Réexport pré-rempli, 30 corrections de +1, réimport : le total doit monter de 30 exactement.
	$csv = $sh->exportCsv($sheet);
	$rows = array_map(function ($l) {
		return str_getcsv($l, ';');
	}, explode("\n", trim(substr($csv, 3))));
	$head = array_shift($rows);
	$fixed = 0;
	foreach ($rows as $k => $r) {
		if ($fixed < 30 && $r[$ix['qte']] !== '' && $r[$ix['ligne']] !== '') {
			$rows[$k][$ix['qte']] = (string) ((float) str_replace(',', '.', $r[$ix['qte']]) + 1);
			$fixed++;
		}
	}
	lap('3b. F01 réexportée pré-remplie, '.$fixed.' corrections');
	$imp = new MMIInventoryImport($inv);
	$entries = $imp->analyse($imp->parseCsv($toCsv($head, $rows)));
	$replaced = $imp->replaced;
	$n = $imp->apply($user, $entries, 'repetition');
	$after = $db->fetch_object($db->query("SELECT SUM(qty_counted) as s, COUNT(qty_counted) as n FROM ".MAIN_DB_PREFIX."mmiinventory_line WHERE fk_inventory = ".((int) $invid)));
	lap('3c. F01 réimportée ('.$replaced.' saisies remplacées, '.$n.' nouvelles)');
	$ok = abs(((float) $after->s - (float) $before->s) - $fixed) < 0.0001 && (int) $after->n === (int) $before->n;
	echo '       '.($ok ? 'ok   ' : 'KO   ').'total compté '.price2num($before->s, 'MS').' → '.price2num($after->s, 'MS').' (+'.$fixed.' attendu), lignes comptées '.$before->n.' → '.$after->n."\n";
}

// 4. Conflits tranchés, contrôle, prévisualisation
$conf_lines = $inv->getLines(array('state' => array(MMIInventory::LINE_CONFLICT)));
$nc = 0;
foreach ($conf_lines as $l) {
	// DDM relevée par le contrôleur quand ni la fiche ni le comptage n'en donnent (lot sans DDM).
	$res = !empty($l->ddm_fiche) ? $inv->resolveConflict($user, $l->id, 'fiche')
		: $inv->resolveConflict($user, $l->id, 'compte', !empty($l->ddm_counted) ? '' : '2027-12-31');
	if ($res > 0) {
		$nc++;
	}
}
$inv->setState($user, MMIInventory::STATE_CONTROL);
$rg = new MMIInventoryRegul($inv);
$pv = $rg->preview();
lap('4. '.$nc.'/'.count($conf_lines).' conflits tranchés, prévisualisation');
printf("       %d mouvements, +%s / %s unités, +%s / %s € au PMP, %d mis à zéro, %d lots à créer\n",
	$pv['movements'], price2num($pv['qty_plus'], 'MS'), price2num($pv['qty_minus'], 'MS'), price2num($pv['value_plus'], 'MT'), price2num($pv['value_minus'], 'MT'), $pv['zero'], $pv['lots_create']);

// 5. Régularisation par paquets
$batches = 0; $errors = array(); $done = 0;
do {
	$r = $rg->runBatch($user, 50);
	if (!is_array($r)) {
		echo '       KO : '.$rg->error."\n";
		break;
	}
	$batches++;
	$done += $r['done'];
	$errors += $r['errors'];
} while (empty($r['finished']) && $r['processed'] > 0 && $batches < 1000);
lap('5. régularisation ('.$batches.' paquets, '.$done.' lignes, '.count($errors).' erreurs)');
foreach (array_slice($errors, 0, 10, true) as $lid => $m) {
	echo '       erreur ligne '.$lid.' : '.$m."\n";
}
if (count($errors)) {
	$r = $rg->runBatch($user, 50, true);
	lap('5b. reprise des erreurs ('.(is_array($r) ? count($r['errors']) : '?').' restantes)');
}
$inv->fetch($invid);

// 6. Contrôles de fin, totaux
$checks = $rg->finalChecks();
$tot = $rg->totals();
lap('6. contrôles de fin et totaux');
foreach ($checks as $c) {
	echo '       '.($c['ok'] ? 'ok   ' : 'KO   ').$c['label'].(count($c['details']) ? ' — '.count($c['details']).' cas, ex. : '.implode(' | ', array_slice($c['details'], 0, 3)) : '')."\n";
}
printf("       avant %s u / %s € ; après %s u / %s € ; écarts +%s / %s €\n",
	price2num($tot['qty_before'], 'MS'), price2num($tot['value_before'], 'MT'), price2num($tot['qty_after'], 'MS'), price2num($tot['value_after'], 'MT'),
	price2num($tot['value_plus'], 'MT'), price2num($tot['value_minus'], 'MT'));
echo '       état de l\'inventaire : '.MMIInventory::stateLabel($inv->state)."\n";
$pdf = MMIInventoryPdf::build($inv, $rg);
lap('7. PDF de synthèse ('.round(strlen($pdf) / 1024).' Ko, '.(substr($pdf, 0, 5) === '%PDF-' ? 'valide' : 'INVALIDE').')');

$total = 0;
foreach ($times as $t) {
	$total += $t[1];
}
printf("\nDurée totale : %.1f s\n", $total);
$db->rollback();
echo "(transaction annulée : aucune donnée conservée)\n";
