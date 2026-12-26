<?php
/**
 * RM4112 — mmiinventory, feuilles de comptage (tableurs) sur la base de dev, dans une transaction ANNULÉE.
 *
 * Ce qui est protégé :
 *   · feuilles numérotées par inventaire (F01, F02…), périmètre par texte, lots connus hors liste ;
 *   · export : une ligne par ligne d'inventaire avec son identifiant, stock attendu masqué en aveugle ;
 *   · import d'une feuille : quantité vide = non comptée, lignes ajoutées en bas (lot connu, nouveau lot
 *     avec DDM, DDM au mois) rattachées à la feuille, nouveau lot sans DDM rejeté ;
 *   · plusieurs feuilles s'additionnent sans se gêner ;
 *   · réexport pré-rempli puis réimport : les saisies de la feuille sont REMPLACÉES (pas de double
 *     compte), les autres feuilles et les saisies faites à l'écran sont gardées ;
 *   · garde-fous : feuille d'un autre inventaire, deux feuilles dans un fichier, ligne inconnue,
 *     référence changée sur une ligne existante, lot changé sur une ligne existante.
 *
 * Lancer : php7.4 htdocs/custom/mmiinventory/test/integration/sheets_test.php — NE PAS lancer en prod.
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
require_once DOL_DOCUMENT_ROOT.'/product/class/product.class.php';
require_once DOL_DOCUMENT_ROOT.'/product/stock/class/entrepot.class.php';
require_once DOL_DOCUMENT_ROOT.'/product/stock/class/mouvementstock.class.php';
require_once __DIR__.'/../../class/mmiinventory_import.class.php';
require_once __DIR__.'/../../class/mmiinventory_sheet.class.php';

global $db, $conf, $user, $langs;

$fails = 0;
function check($label, $cond, $detail = '')
{
	global $fails;
	echo ($cond ? 'ok   ' : 'FAIL ').$label.(!$cond && $detail !== '' ? ' — '.$detail : '')."\n";
	if (!$cond) {
		$fails++;
	}
}
function q1($sql)
{
	global $db;
	$res = $db->query($sql);
	return $res ? $db->fetch_object($res) : null;
}
/** CSV d'une feuille → tableau de lignes (en-tête en clés). */
function readCsv($csv)
{
	$lines = explode("\n", trim(preg_replace('/^\xEF\xBB\xBF/', '', $csv)));
	$head = str_getcsv(array_shift($lines), ';');
	$out = array();
	foreach ($lines as $l) {
		$out[] = array_combine($head, str_getcsv($l, ';'));
	}
	return array($head, $out);
}
/** Tableau de lignes → CSV. */
function writeCsv($head, $rows)
{
	$fh = fopen('php://temp', 'r+');
	fputcsv($fh, $head, ';');
	foreach ($rows as $r) {
		$line = array();
		foreach ($head as $h) {
			$line[] = isset($r[$h]) ? $r[$h] : '';
		}
		fputcsv($fh, $line, ';');
	}
	rewind($fh);
	return stream_get_contents($fh);
}
/** Importe un CSV : analyse puis application. */
function import($inv, $csv, $apply = true)
{
	global $user;
	$imp = new MMIInventoryImport($inv);
	$rows = $imp->parseCsv($csv);
	if (!is_array($rows)) {
		return array('error' => $imp->error, 'imp' => $imp, 'entries' => array(), 'sum' => array());
	}
	$entries = $imp->analyse($rows);
	$n = $apply ? $imp->apply($user, $entries, 'test.csv') : 0;
	return array('error' => $n < 0 ? $imp->error : '', 'imp' => $imp, 'entries' => $entries, 'sum' => MMIInventoryImport::summary($entries), 'n' => $n);
}

$conf->global->MAIN_DISABLE_ALL_MAILS = 1;
$conf->global->MMIPRESTASYNC_SYNC = 0;
$conf->global->MMIPRODUCT_STOCK_NEGATIVE_ALERT = 0;
if (empty($conf->mmiinventory)) {
	$conf->mmiinventory = new stdClass();
}
$conf->mmiinventory->enabled = 1;
if (empty($user) || empty($user->id)) {
	$user = new User($db);
	$o = q1('SELECT rowid FROM '.MAIN_DB_PREFIX.'user WHERE admin=1 AND statut=1 ORDER BY rowid LIMIT 1');
	$user->fetch($o->rowid);
	$user->getrights();
}
$langs->load('main');

$db->begin();
$sx = dol_print_date(dol_now(), '%H%M%S');
$wh = new Entrepot($db);
$wh->ref = 'RM4112F'.$sx;
$wh->label = $wh->ref;
$wh->statut = 1;
$whid = $wh->create($user);
function mkprod($ref, $batch)
{
	global $db, $user;
	$p = new Product($db);
	$p->ref = $ref;
	$p->label = 'Feuille RM4112 '.$ref;
	$p->type = 0; $p->status = 1; $p->status_buy = 1; $p->status_batch = $batch ? 1 : 0;
	return $p->create($user);
}
function mvt($pid, $whid, $qty, $batch, $ddm)
{
	global $db, $user;
	$m = new MouvementStock($db);
	$sellby = $ddm ? dol_mktime(0, 0, 0, (int) substr($ddm, 5, 2), (int) substr($ddm, 8, 2), (int) substr($ddm, 0, 4), 'tzserver') : '';
	return $m->_create($user, $pid, $whid, $qty, $qty > 0 ? 0 : 1, 0, 'Test RM4112 feuilles', '', dol_now() - 7200, '', $sellby, $batch);
}
$refA = 'RM4112FA'.$sx; $refB = 'RM4112FB'.$sx;
$PA = mkprod($refA, 1);
$PB = mkprod($refB, 1);
mvt($PA, $whid, 10, 'S1', '2027-03-31');
mvt($PA, $whid, 4, 'S2', '2027-06-30');
mvt($PA, $whid, 2, 'Z0', '2027-01-31');
mvt($PA, $whid, -2, 'Z0', '');		// lot connu à stock 0 : hors photo
mvt($PB, $whid, 5, 'B1', '2027-05-31');
mvt($PA, $whid, 1, 'VIEUX', date('Y-m-d', dol_now() - 400 * 86400));
mvt($PA, $whid, -1, 'VIEUX', '');	// lot connu, DDM dépassée depuis plus d'un an, stock 0
mvt($PA, $whid, 2, 'SANSDDM', '');	// lot en stock sans DDM
$inv = new MMIInventory($db);
$invid = $inv->create($user, 'Feuilles RM4112', $whid, array('uncounted_mode' => 'zero'));
$inv->start($user);
$inv->fetch($invid);
check('données : inventaire en comptage', $inv->state === MMIInventory::STATE_COUNTING && $whid > 0 && $PA > 0 && $PB > 0);
$line = array();
foreach ($inv->getLines() as $l) {
	$line[$l->batch] = (int) $l->id;
}

// ── Création et export ───────────────────────────────────────────────────────
$sh = new MMIInventorySheet($inv);
$n1 = $sh->create($user, 'Rayon A — Paul', array('filter_text' => $refA, 'with_known_lots' => 1));
$n2 = $sh->create($user, 'Rayon B — Léa', array('filter_text' => $refB));
$s1 = $sh->fetch($n1);
$s2 = $sh->fetch($n2);
check('feuilles numérotées F01, F02 avec le code de l\'inventaire', $n1 == 1 && $n2 == 2 && $s1->code === $inv->ref.'-F01' && $s2->code === $inv->ref.'-F02', $s1->code);
list($head, $rows1) = readCsv($sh->exportCsv($s1));
check('export : colonnes feuille, ligne, ref, libelle, lot, ddm, stock_attendu, qte, a_verifier', $head === array('feuille', 'ligne', 'ref', 'libelle', 'lot', 'ddm', 'stock_attendu', 'qte', 'a_verifier'), implode(',', $head));
$byL = array();
foreach ($rows1 as $rr) {
	$byL[$rr['lot']] = $rr;
}
check('export : lot connu ancien (DDM dépassée de plus de 90 jours) écarté de la feuille', !isset($byL['VIEUX']));
check('export : lot en stock sans DDM signalé « DDM à relever »', isset($byL['SANSDDM']) && $byL['SANSDDM']['ddm'] === '' && strpos($byL['SANSDDM']['a_verifier'], 'relever') !== false);
check('export : lot avec DDM, rien à vérifier', $byL['S1']['a_verifier'] === '');
$lots1 = array_column($rows1, 'lot');
check('export F01 : lignes S1 et S2 du produit A, avec leur identifiant de ligne', in_array('S1', $lots1, true) && in_array('S2', $lots1, true) && !in_array('B1', $lots1, true));
$z0 = array_values(array_filter($rows1, function ($r) {
	return $r['lot'] === 'Z0';
}));
check('export F01 : lot connu à stock 0 (Z0) proposé, sans identifiant de ligne, avec sa DDM', count($z0) == 1 && $z0[0]['ligne'] === '' && $z0[0]['ddm'] === '31/01/2027');
check('export F01 : quantités vides au premier export', count(array_filter(array_column($rows1, 'qte'))) == 0);
$inv->blind = 1;
list($headBlind) = readCsv($sh->exportCsv($s1));
$inv->blind = 0;
check('comptage aveugle : pas de colonne stock attendu', !in_array('stock_attendu', $headBlind, true));

// ── Import de F01 : quantités, vides, lignes ajoutées ────────────────────────
foreach ($rows1 as $k => $r) {
	if ($r['lot'] === 'S1') {
		$rows1[$k]['qte'] = '6';
	} elseif ($r['lot'] === 'Z0') {
		$rows1[$k]['qte'] = '2';
	}	// S2 laissé vide
}
$rows1[] = array('ref' => $refA, 'lot' => 'NEW1', 'ddm' => '05/2027', 'qte' => '3');	// ajout sans code de feuille
$rows1[] = array('ref' => $refA, 'lot' => 'NEW2', 'ddm' => '', 'qte' => '1');		// nouveau lot sans DDM
$r = import($inv, writeCsv($head, $rows1));
check('import F01 : feuille reconnue', $r['imp']->sheetNum == 1 && $r['error'] === '', $r['error']);
check('… S2 (et SANSDDM) laissés vides : non comptés, ni rejetés ni saisis', $r['sum']['skipped'] == 2 && $inv->getLine($line['S2'])->qty_counted === null);
check('… nouveau lot sans DDM rejeté avec son motif', $r['sum']['rejected'] == 1);
$c = q1("SELECT COUNT(*) as n FROM ".MAIN_DB_PREFIX."mmiinventory_count WHERE fk_inventory = ".$invid." AND cancelled = 0 AND import_ref LIKE '".$db->escape($s1->code).":%'");
check('… 3 saisies rattachées à la feuille F01 (S1, Z0, NEW1 ajouté en bas)', $c && $c->n == 3, $c ? $c->n : '');
$new1 = $inv->findLine($PA, 'NEW1');
check('… lot ajouté en bas : ligne créée, DDM au mois = dernier jour', $new1 && $inv->getLine($new1)->ddm_counted === '2027-05-31');
check('… lot connu à stock 0 : ligne ajoutée, comptée 2', ($z = $inv->findLine($PA, 'Z0')) && (float) $inv->getLine($z)->qty_counted == 2);

// ── F02 en parallèle ─────────────────────────────────────────────────────────
list($h2, $rows2) = readCsv($sh->exportCsv($s2));
foreach ($rows2 as $k => $rr) {
	$rows2[$k]['qte'] = '5';
}
$dry2 = import($inv, writeCsv($h2, $rows2), false);
check('premier import d\'une feuille (F02) : pas de différences à montrer', $dry2['imp']->diffWithPrevious($dry2['entries']) === null);
$r = import($inv, writeCsv($h2, $rows2));
check('import F02 : B1 compté 5, F01 intact', $r['imp']->sheetNum == 2 && (float) $inv->getLine($line['B1'])->qty_counted == 5 && (float) $inv->getLine($line['S1'])->qty_counted == 6);

// ── Une saisie à l'écran sur S1, puis réexport et réimport de F01 ───────────
$inv->addCount($user, $line['S1'], 1, '', dol_now(), 'ecran');
list($head, $again) = readCsv($sh->exportCsv($s1));
$byLot = array();
foreach ($again as $rr) {
	$byLot[$rr['lot']] = $rr;
}
check('réexport F01 pré-rempli : S1 = 6 (sa part seulement), Z0 = 2, NEW1 = 3 avec sa ligne et sa DDM', $byLot['S1']['qte'] === '6' && $byLot['Z0']['qte'] === '2'
	&& isset($byLot['NEW1']) && $byLot['NEW1']['qte'] === '3' && $byLot['NEW1']['ligne'] !== '' && $byLot['NEW1']['ddm'] === '31/05/2027' && $byLot['S2']['qte'] === '');
foreach ($again as $k => $rr) {
	if ($rr['lot'] === 'S1') {
		$again[$k]['qte'] = '7';
	} elseif ($rr['lot'] === 'S2') {
		$again[$k]['qte'] = '4';
	}
}
$dry = import($inv, writeCsv($head, $again), false);
check('passage à blanc de la réimportation : 3 saisies précédentes annoncées comme remplacées', $dry['imp']->replaced == 3, (string) $dry['imp']->replaced);
// Différences avec l'import précédent (RM4112, 23/12) : S1 6→7 modifiée, S2 ajoutée, Z0 et NEW1 inchangées.
$d = $dry['imp']->diffWithPrevious($dry['entries']);
$kinds = array();
foreach ($d['rows'] as $dr) {
	$kinds[$dr['batch']] = $dr['kind'];
}
check('différences : S1 modifiée (6 → 7), S2 ajoutée, Z0 et NEW1 inchangées', $kinds['S1'] === 'modifie' && $kinds['S2'] === 'ajoute' && $kinds['Z0'] === 'inchange' && $kinds['NEW1'] === 'inchange',
	json_encode($kinds));
$s1row = array_values(array_filter($d['rows'], function ($dr) {
	return $dr['batch'] === 'S1';
}))[0];
check('… S1 : avant 6, après 7', $s1row['old_qty'] == 6 && $s1row['new_qty'] == 7);
// Variante : Z0 vidé (retirée), un nouveau lot NEW3 en bas.
$variant = $again;
foreach ($variant as $k => $rr) {
	if ($rr['lot'] === 'Z0') {
		$variant[$k]['qte'] = '';
	}
}
$variant[] = array('feuille' => $s1->code, 'ligne' => '', 'ref' => $refA, 'lot' => 'NEW3', 'ddm' => '30/09/2027', 'qte' => '2');
$dv = import($inv, writeCsv($head, $variant), false);
$d = $dv['imp']->diffWithPrevious($dv['entries']);
$kinds = array();
foreach ($d['rows'] as $dr) {
	$kinds[$dr['batch']] = $dr['kind'];
}
check('différences : ligne vidée → retirée (Z0), lot inconnu ajouté en bas → nouveau (NEW3)', $kinds['Z0'] === 'retire' && $kinds['NEW3'] === 'nouveau', json_encode($kinds));
check('… compteurs par type', $d['counts']['retire'] == 1 && $d['counts']['nouveau'] == 1 && $d['counts']['modifie'] == 1 && $d['counts']['ajoute'] == 1, json_encode($d['counts']));
$r = import($inv, writeCsv($head, $again));
$l = $inv->getLine($line['S1']);
check('réimport F01 : S1 = 7 de la feuille + 1 de l\'écran = 8 (pas 14 : aucun double compte)', $r['error'] === '' && (float) $l->qty_counted == 8, $l->qty_counted);
check('… S2 = 4, Z0 = 2, NEW1 = 3', (float) $inv->getLine($line['S2'])->qty_counted == 4 && (float) $inv->getLine($inv->findLine($PA, 'Z0'))->qty_counted == 2
	&& (float) $inv->getLine($new1)->qty_counted == 3);
check('… F02 intacte (B1 = 5)', (float) $inv->getLine($line['B1'])->qty_counted == 5);
$c = q1("SELECT SUM(cancelled = 1) as annulees, SUM(cancelled = 0) as actives FROM ".MAIN_DB_PREFIX."mmiinventory_count WHERE fk_inventory = ".$invid." AND import_ref LIKE '".$db->escape($s1->code).":%'");
check('… anciennes saisies de F01 annulées mais tracées (3), nouvelles actives (4)', $c && $c->annulees == 3 && $c->actives == 4, $c ? $c->annulees.'/'.$c->actives : '');
$sheet = $sh->fetch($n1);
check('… feuille notée importée deux fois', (int) $sheet->nb_import == 2 && !empty($sheet->date_last_import));

// ── Ligne ajoutée sans lot mais avec sa DDM ; quantité mal placée (RM4112, 23/12) ──
$conf->global->MMIINVENTORY_NEWLOT_FORMAT = '%d%m%y';
$add = function ($row) use ($inv, $head, $s1) {
	$r = import($inv, writeCsv($head, array(array_merge(array('feuille' => $s1->code, 'ligne' => ''), $row))), false);
	return $r['entries'][0];
};
$e = $add(array('ref' => $refA, 'lot' => '', 'ddm' => '31/03/2027', 'qte' => '1'));
check('sans lot, DDM d\'un lot de l\'inventaire : ce lot est retenu (S1), avec un avertissement', $e['status'] === MMIInventoryImport::APPLIED && $e['batch'] === 'S1'
	&& strpos(implode(' ', $e['warnings']), 'retenu') !== false, $e['status'].' '.$e['batch'].' '.$e['reason']);
$e = $add(array('ref' => $refA, 'lot' => '', 'ddm' => '10/01/2031', 'qte' => '2'));
check('sans lot, DDM inconnue : nouveau lot 100131 annoncé (fiche lot créée à la régularisation)', $e['status'] === MMIInventoryImport::CREATED && $e['batch'] === '100131'
	&& strpos(implode(' ', $e['warnings']), 'NOUVEAU lot') !== false, $e['status'].' '.$e['batch'].' '.$e['reason']);
$e = $add(array('ref' => $refA, 'lot' => '', 'ddm' => '', 'qte' => '2'));
check('sans lot ni DDM : refusé', $e['status'] === MMIInventoryImport::REJECTED && strpos($e['reason'], 'ni DDM') !== false, $e['reason']);
$e = $add(array('ref' => $refA, 'lot' => '', 'ddm' => '31/03/2027', 'stock_attendu' => '5', 'qte' => ''));
check('ligne ajoutée avec la quantité dans stock_attendu : refusée, motif explicite', $e['status'] === MMIInventoryImport::REJECTED && strpos($e['reason'], 'stock_attendu') !== false, $e['status'].' '.$e['reason']);
// Numéro déjà pris par un lot d'une autre DDM : suffixe
mvt($PA, $whid, 1, '100132', '2027-06-30');
$e = $add(array('ref' => $refA, 'lot' => '', 'ddm' => '10/01/2032', 'qte' => '1'));
check('numéro tiré de la DDM déjà pris par un autre lot : suffixe -2', $e['status'] === MMIInventoryImport::CREATED && $e['batch'] === '100132-2', $e['batch']);

// ── Garde-fous ───────────────────────────────────────────────────────────────
$r = import($inv, writeCsv($head, array(array('feuille' => 'INVAUTRE-F01', 'ligne' => '', 'ref' => $refA, 'lot' => 'S1', 'ddm' => '', 'qte' => '1'))), false);
check('feuille d\'un autre inventaire : fichier refusé', $r['sum']['rejected'] == 1 && strpos($r['entries'][0]['reason'], 'inconnue') !== false);
$r = import($inv, writeCsv($head, array(array('feuille' => $s1->code, 'ref' => $refA, 'lot' => 'S1', 'qte' => '1'), array('feuille' => $s2->code, 'ref' => $refB, 'lot' => 'B1', 'qte' => '1'))), false);
check('deux feuilles dans un fichier : refusé', $r['sum']['rejected'] == 2 && strpos($r['entries'][0]['reason'], 'Plusieurs feuilles') !== false);
$r = import($inv, writeCsv($head, array(array('feuille' => $s1->code, 'ligne' => '99999999', 'ref' => $refA, 'lot' => 'S1', 'qte' => '1'))), false);
check('ligne inconnue : rejetée', $r['sum']['rejected'] == 1);
$r = import($inv, writeCsv($head, array(array('feuille' => $s1->code, 'ligne' => (string) $line['S1'], 'ref' => $refB, 'lot' => 'B1', 'qte' => '1'))), false);
check('référence changée sur une ligne existante : rejetée', $r['sum']['rejected'] == 1 && strpos($r['entries'][0]['reason'], 'ajouter une ligne') !== false);
$r = import($inv, writeCsv($head, array(array('feuille' => $s1->code, 'ligne' => (string) $line['S1'], 'ref' => $refA, 'lot' => 'S2', 'ddm' => '30/06/2027', 'qte' => '1'))), false);
check('lot changé sur une ligne existante : traité comme ajout, avec alerte', $r['sum']['rejected'] == 0 && $r['entries'][0]['lineid'] == $line['S2'] && count($r['entries'][0]['warnings']) >= 1);
$r = import($inv, "ref;lot;ddm;qte\n".$refA.";S1;;\n", false);
check('import libre (sans colonne feuille) : quantité vide toujours rejetée', $r['imp']->sheetNum == 0 && $r['sum']['rejected'] == 1);

$db->rollback();
echo "\n".($fails ? $fails.' ÉCHEC(S)' : 'TOUT EST VERT')."\n";
exit($fails ? 1 : 0);
