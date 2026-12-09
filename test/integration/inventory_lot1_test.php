<?php
/**
 * RM4112 — mmiinventory lot 1 : parcours complet sur la base de dev, dans une transaction ANNULÉE.
 *
 * Ce qui est protégé :
 *   · photo du stock par lot à l'instant de référence (D064), colonnes ATM jamais écrites (D063) ;
 *   · import CSV à blanc (aucune écriture) puis réel, avec compte rendu appliquées / créées / rejetées ;
 *   · lot connu manquant de la liste (stock 0) ajouté sur le bon produit, sans doublon de lot ;
 *   · lot inconnu avec DDM (au mois → dernier jour) / sans DDM (rejet) ; lot proche signalé ;
 *   · conflit DDM jamais corrigé en silence, puis tranché ; lot d'un autre produit rejeté ;
 *   · produit à lots sans lot rejeté ; saisies additionnées ;
 *   · vente pendant l'inventaire non retirée deux fois, vente après comptage acquise ;
 *   · régularisation par paquets, ligne en erreur puis reprise, alerte stock négatif en sourdine ;
 *   · mouvements datés à l'instant de référence avec code d'inventaire et DDM, fiche lot par Productlot ;
 *   · contrôles de fin, totaux, export CSV ; garde sur l'écran du cœur ;
 *   · photo sur un entrepôt réel (volume).
 *
 * Aucun email (MAIN_DISABLE_ALL_MAILS), aucune synchro boutique (MMIPRESTASYNC_SYNC = 0).
 * Lancer : php7.4 htdocs/custom/mmiinventory/test/integration/inventory_lot1_test.php — NE PAS lancer en prod.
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
require_once DOL_DOCUMENT_ROOT.'/product/stock/class/productlot.class.php';
require_once __DIR__.'/../../class/mmiinventory_import.class.php';
require_once __DIR__.'/../../class/mmiinventory_regul.class.php';
require_once __DIR__.'/../../class/actions_mmiinventory.class.php';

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
	if (!$res) {
		echo 'SQL KO : '.$db->lasterror()."\n";
		return null;
	}
	return $db->fetch_object($res);
}

$conf->global->MAIN_DISABLE_ALL_MAILS = 1;
$conf->global->MMIPRESTASYNC_SYNC = 0;
$conf->global->MMIPRODUCT_STOCK_NEGATIVE_ALERT = 1;	// pour vérifier la sourdine puis le retour
$conf->global->MMIPRODUCT_STOCK_NEGATIVE_ALERT_EMAIL_TO = 'stock-test@example.invalid';
$conf->global->STOCK_ALLOW_NEGATIVE_TRANSFER = 1;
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
$suffix = dol_print_date(dol_now(), '%H%M%S');

// ── Données de test ──────────────────────────────────────────────────────────
$wh = new Entrepot($db);
$wh->ref = 'RM4112W'.$suffix;
$wh->label = $wh->ref;
$wh->lieu = 'Test RM4112';
$wh->statut = 1;
$whid = $wh->create($user);
check('entrepôt de test créé', $whid > 0, $wh->error);
$wh2 = new Entrepot($db);
$wh2->ref = 'RM4112X'.$suffix;
$wh2->label = $wh2->ref;
$wh2->statut = 1;
$wh2id = $wh2->create($user);

function mkprod($ref, $batch)
{
	global $db, $user;
	$p = new Product($db);
	$p->ref = $ref;
	$p->label = 'Test RM4112 '.$ref;
	$p->type = 0; $p->status = 1; $p->status_buy = 1; $p->status_batch = $batch ? 1 : 0;
	$id = $p->create($user);
	if ($id <= 0) {
		echo 'produit KO : '.$p->error."\n";
	}
	return $id;
}
$PA = mkprod('RM4112PA'.$suffix, 1);
$PB = mkprod('RM4112PB'.$suffix, 1);
$PC = mkprod('RM4112PC'.$suffix, 1);
$PN = mkprod('RM4112PN'.$suffix, 0);
$PZ = mkprod('RM4112PZ'.$suffix, 0);	// sans lots, sans stock
check('produits créés', $PA > 0 && $PB > 0 && $PC > 0 && $PN > 0 && $PZ > 0);
$refA = 'RM4112PA'.$suffix; $refB = 'RM4112PB'.$suffix; $refC = 'RM4112PC'.$suffix; $refN = 'RM4112PN'.$suffix;
$eanN = '2'.substr(str_pad($suffix.'4112', 12, '7'), 0, 12);
$db->query("UPDATE ".MAIN_DB_PREFIX."product SET barcode = '".$db->escape($eanN)."' WHERE rowid = ".((int) $PN));

/** Mouvement de test (entrée > 0, sortie < 0), DDM en AAAA-MM-JJ. */
function mvt($pid, $whid, $qty, $batch, $ddm, $ts, $label = 'Test RM4112')
{
	global $db, $user;
	$m = new MouvementStock($db);
	$sellby = $ddm ? dol_mktime(0, 0, 0, (int) substr($ddm, 5, 2), (int) substr($ddm, 8, 2), (int) substr($ddm, 0, 4), 'tzserver') : '';
	$r = $m->_create($user, $pid, $whid, $qty, $qty > 0 ? 0 : 1, 0, $label, '', $ts, '', $sellby, $batch);
	if ($r <= 0) {
		echo 'mouvement KO : '.$m->error.' '.implode(', ', $m->errors)."\n";
	}
	return $r;
}
$before = dol_now() - 7200;
mvt($PA, $whid, 10, 'A1', '2027-03-31', $before);
mvt($PA, $whid, 5, 'A2', '2027-06-30', $before);
mvt($PA, $whid, 2, 'A0', '2027-01-31', $before);
mvt($PA, $whid, -2, 'A0', '', $before + 60);		// lot connu, stock 0 : absent de la photo
mvt($PB, $whid, 3, 'B1', '2027-05-31', $before);
mvt($PB, $whid, -1, 'BNEG', '2027-02-28', $before);	// lot négatif
mvt($PC, $whid, 2, 'XLOT9', '2027-04-30', $before);
mvt($PN, $whid, 8, '', '', $before);
mvt($PA, $wh2id, 4, 'A1', '2027-03-31', $before);	// autre entrepôt : hors périmètre

// ── 1. Création et photo (F001, D064) ────────────────────────────────────────
$inv = new MMIInventory($db);
$invid = $inv->create($user, 'Test RM4112', $whid, array('uncounted_mode' => 'zero', 'include_zero' => 0));
check('inventaire créé en brouillon', $invid > 0 && $inv->state === MMIInventory::STATE_DRAFT, $inv->error);
check('référence INVMMI + id', $inv->ref === 'INVMMI'.sprintf('%05d', $invid), $inv->ref);
check('marqueur mmiinventory posé', MMIInventory::isManaged($db, $invid));
$o = q1('SELECT COUNT(*) n FROM '.MAIN_DB_PREFIX.'inventorydet WHERE fk_inventory = '.((int) $invid));
check('brouillon : aucune ligne', (int) $o->n === 0);

$t0 = dol_now();
$photo = $inv->start($user);
check('photo prise', is_array($photo), $inv->error);
check('instant de référence = heure du démarrage', $inv->date_ref >= $t0 && $inv->date_ref <= dol_now(), dol_print_date($inv->date_ref, 'dayhoursec'));
check('état « en comptage »', $inv->state === MMIInventory::STATE_COUNTING);
$o = q1('SELECT status FROM '.MAIN_DB_PREFIX.'inventory WHERE rowid = '.((int) $invid));
check('statut du cœur = validé (en cours), sans validation du cœur', (int) $o->status === 1);
$o = q1('SELECT date_inventory FROM '.MAIN_DB_PREFIX.'inventory WHERE rowid = '.((int) $invid));
check('date de valeur du cœur (date_inventory) = instant de référence', $db->jdate($o->date_inventory) == $inv->date_ref);
check('photo : 6 lignes (5 lots en stock dont 1 négatif + 1 produit sans lots)', $photo['lines'] == 6 && $photo['batches'] == 5, json_encode($photo));
$L = array();
foreach ($inv->getLines() as $l) {
	$L[$l->product_ref.'|'.$l->batch] = $l;
}
check('lot A1 : théorique 10, DDM de la fiche 31/03/2027', isset($L[$refA.'|A1']) && $L[$refA.'|A1']->qty_theo == 10 && $L[$refA.'|A1']->ddm_photo === '2027-03-31');
check('lot négatif BNEG : théorique −1', isset($L[$refB.'|BNEG']) && $L[$refB.'|BNEG']->qty_theo == -1);
check('lot A0 à stock 0 : absent de la photo', !isset($L[$refA.'|A0']));
check('produit sans lots : une ligne, théorique 8', isset($L[$refN.'|']) && $L[$refN.'|']->qty_theo == 8);
check('lignes de la photo : origine « photo », à compter', $L[$refA.'|A1']->origin === 'photo' && $L[$refA.'|A1']->state === 'a_compter');
$o = q1('SELECT qty_stock, qty_view, lot, date_cre, date_maj, new_pmp, pmp, pa FROM '.MAIN_DB_PREFIX.'inventorydet WHERE rowid = '.((int) $L[$refA.'|A1']->id));
check('ligne du cœur : qty_stock = théorique, qty_view vide', $o->qty_stock == 10 && $o->qty_view === null);
check('colonnes ATM non écrites (lot, date_cre, date_maj, new_pmp, pmp, pa)', $o->lot === null && $o->date_cre === null && $o->date_maj === null && $o->new_pmp == 0 && $o->pmp == 0 && $o->pa == 0, json_encode($o));
$o = q1('SELECT per_batch, date_cre FROM '.MAIN_DB_PREFIX.'inventory WHERE rowid = '.((int) $invid));
check('colonnes ATM de l\'inventaire non écrites (per_batch, date_cre)', (int) $o->per_batch === 0 && $o->date_cre === null);

// ── 2. Ventes pendant l'inventaire, après la photo ───────────────────────────
$ref = $inv->date_ref;
mvt($PA, $whid, -3, 'A1', '', $ref + 60, 'Vente pendant inventaire');	// avant le comptage
mvt($PN, $whid, -1, '', '', $ref + 60, 'Vente pendant inventaire');
$countTs = $ref + 120;
$countTxt = dol_print_date($countTs, '%d/%m/%Y %H:%M:%S', 'tzserver');

// ── 3. Import CSV : passage à blanc ──────────────────────────────────────────
$csv = "Référence;Entrepôt;Lot;DDM;Quantité;Date comptage;confirme_autre_produit\n"
	."$refA;{$wh->ref};a1 ;31/03/2027;4;$countTxt;\n"		// 2 : A1 (casse, espace), saisie 4
	."$refA;;A1;;3;$countTxt;\n"							// 3 : A1, seconde saisie (+3)
	."$refA;;A0;;2;$countTxt;\n"							// 4 : lot connu absent de la liste
	."$refA;;A2;15/06/2027;5;$countTxt;\n"					// 5 : conflit DDM (fiche 30/06)
	."$refA;;NEW1;;1;;\n"									// 6 : lot inconnu sans DDM
	."$refA;;NEW2;04/2027;6;;\n"							// 7 : lot inconnu, DDM au mois
	."$refA;;A-2;30/06/2027;1;;\n"							// 8 : lot inconnu proche de A2
	."$refA;;XLOT9;30/04/2027;1;;\n"						// 9 : lot d'un autre produit
	."$refA;;;;2;;\n"										// 10 : produit à lots sans lot
	."$eanN;;;;7;$countTxt;\n"								// 11 : produit sans lots, par code-barres
	."$refN;;L1;;1;;\n"										// 12 : produit sans lots avec un lot
	."INCONNU$suffix;;L;01/2027;1;;\n"						// 13 : produit introuvable
	."$refB;;B1;31/05/2027;1;$countTxt;\n"					// 14 : écart −2
	."$refC;{$wh2->ref};XLOT9;;2;;\n"						// 15 : entrepôt hors inventaire
	."$refB;;bneg;;1;$countTxt;\n"							// 16 : lot négatif, compté 1
	."$refA;;A1;;abc;;\n"									// 17 : quantité illisible
	."$refA;;NEW2;30/04/2027;2;;\n"						// 18 : même lot inconnu, 2e saisie
	."$refA;;new-02;30/04/2027;0;;\n";						// 19 : lot inconnu proche d'un lot créé plus haut
$imp = new MMIInventoryImport($inv);
$rows = $imp->parseCsv($csv);
check('CSV lu : 18 lignes', is_array($rows) && count($rows) == 18, $imp->error);
$an = $imp->analyse($rows);
$by = array();
foreach ($an as $e) {
	$by[$e['num']] = $e;
}
$st = function ($n) use ($by) {
	return isset($by[$n]) ? $by[$n]['status'] : '?';
};
check('2 : A1 appliquée (lot normalisé)', $st(2) === 'appliquee', $by[2]['reason']);
check('4 : lot connu à stock 0 → ligne créée', $st(4) === 'creee', $by[4]['reason']);
check('5 : DDM différente → appliquée avec alerte de conflit', $st(5) === 'appliquee' && count($by[5]['warnings']) && strpos($by[5]['warnings'][0], 'Conflit DDM') === 0, json_encode($by[5]['warnings']));
check('6 : lot inconnu sans DDM → rejet motivé', $st(6) === 'rejetee' && strpos($by[6]['reason'], 'DDM obligatoire') !== false, $by[6]['reason']);
check('7 : lot inconnu avec DDM au mois → créée, DDM 30/04/2027', $st(7) === 'creee' && $by[7]['ddm'] === '2027-04-30', $by[7]['ddm']);
check('8 : lot proche signalé', $st(8) === 'creee' && strpos(implode(' ', $by[8]['warnings']), 'Lot proche') !== false, json_encode($by[8]['warnings']));
check('9 : lot connu sous un autre produit → rejet', $st(9) === 'rejetee' && strpos($by[9]['reason'], $refC) !== false, $by[9]['reason']);
check('10 : produit à lots sans lot → rejet', $st(10) === 'rejetee' && strpos($by[10]['reason'], 'sans lot') !== false, $by[10]['reason']);
check('11 : produit trouvé par code-barres', $st(11) === 'appliquee' && $by[11]['fk_product'] == $PN, $by[11]['reason']);
check('12 : produit sans lots compté avec un lot → rejet', $st(12) === 'rejetee');
check('13 : produit introuvable → rejet', $st(13) === 'rejetee' && strpos($by[13]['reason'], 'introuvable') !== false);
check('15 : entrepôt hors inventaire → rejet', $st(15) === 'rejetee' && strpos($by[15]['reason'], 'hors de l') !== false, $by[15]['reason']);
check('17 : quantité illisible → rejet', $st(17) === 'rejetee');
check('18 : 2e saisie du même lot inconnu → appliquée sur la ligne à créer', $st(18) === 'appliquee', $by[18]['reason']);
check('19 : lot proche d\'un lot inconnu créé plus haut dans le fichier signalé', $st(19) === 'creee' && strpos(implode(' ', $by[19]['warnings']), 'NEW2') !== false, json_encode($by[19]['warnings']));
$sum = MMIInventoryImport::summary($an);
check('compte rendu : 7 appliquées, 4 créées, 7 rejetées', $sum['applied'] == 7 && $sum['created'] == 4 && $sum['rejected'] == 7, json_encode($sum));
$o = q1('SELECT COUNT(*) n FROM '.MAIN_DB_PREFIX.'mmiinventory_count WHERE fk_inventory = '.((int) $invid));
$o2 = q1('SELECT COUNT(*) n FROM '.MAIN_DB_PREFIX.'mmiinventory_line WHERE fk_inventory = '.((int) $invid));
check('passage à blanc : aucune saisie, aucune ligne écrite', (int) $o->n === 0 && (int) $o2->n === 6);

// ── 4. Import réel ───────────────────────────────────────────────────────────
$n = $imp->apply($user, $an, 'test.csv');
check('import appliqué : 11 saisies', $n == 11, $imp->error);
$L = array();
foreach ($inv->getLines() as $l) {
	$L[$l->product_ref.'|'.$l->batch] = $l;
}
check('10 lignes après import (4 ajoutées)', count($L) == 10, implode(', ', array_keys($L)));
check('saisies additionnées : A1 compté 4 + 3 = 7', $L[$refA.'|A1']->qty_counted == 7 && $L[$refA.'|A1']->state === 'compte', $L[$refA.'|A1']->qty_counted);
$o = q1('SELECT qty_view FROM '.MAIN_DB_PREFIX.'inventorydet WHERE rowid = '.((int) $L[$refA.'|A1']->id));
check('qty_view du cœur = somme des saisies', $o->qty_view == 7);
$a0 = isset($L[$refA.'|A0']) ? $L[$refA.'|A0'] : null;
check('lot manquant A0 : ligne ajoutée sur le bon produit, origine import, théorique 0', $a0 && $a0->fk_product == $PA && $a0->origin === 'import' && $a0->qty_theo == 0 && $a0->qty_counted == 2);
$lotA0 = new Productlot($db);
$lotA0->fetch(0, $PA, 'A0');
check('lot manquant A0 : rattaché à sa fiche lot existante, DDM de la fiche', $a0 && $a0->fk_product_lot == $lotA0->id && $a0->ddm_photo === '2027-01-31');
$o = q1("SELECT COUNT(*) n FROM ".MAIN_DB_PREFIX."product_lot WHERE fk_product = ".((int) $PA)." AND UPPER(batch) = 'A0'");
check('pas de doublon de fiche lot', (int) $o->n === 1);
check('conflit DDM : ligne A2 en conflit, fiche non touchée', $L[$refA.'|A2']->state === 'conflit_ddm' && $L[$refA.'|A2']->ddm_fiche === '2027-06-30', $L[$refA.'|A2']->state.' '.$L[$refA.'|A2']->ddm_fiche);
check('lot inconnu NEW2 : DDM comptée 30/04/2027, 2 saisies = 8, pas encore de fiche lot', $L[$refA.'|NEW2']->ddm_counted === '2027-04-30' && $L[$refA.'|NEW2']->qty_counted == 8 && empty($L[$refA.'|NEW2']->lot_id));
check('lot proche A-2 : alerte conservée sur la ligne', strpos((string) $L[$refA.'|A-2']->warning, 'A2') !== false, (string) $L[$refA.'|A-2']->warning);
$o = q1('SELECT source, import_ref FROM '.MAIN_DB_PREFIX.'mmiinventory_count WHERE fk_inventorydet = '.((int) $L[$refA.'|A1']->id).' ORDER BY rowid LIMIT 1');
check('saisie tracée : source import, fichier et ligne', $o->source === 'import' && $o->import_ref === 'test.csv:2', json_encode($o));

// Annulation d'une saisie puis rétablissement (la somme suit).
$c = q1('SELECT rowid FROM '.MAIN_DB_PREFIX.'mmiinventory_count WHERE fk_inventorydet = '.((int) $L[$refA.'|A1']->id).' ORDER BY rowid DESC LIMIT 1');
$inv->cancelCount($user, $c->rowid);
check('saisie annulée : A1 retombe à 4', $inv->getLine($L[$refA.'|A1']->id)->qty_counted == 4);
$inv->addCount($user, $L[$refA.'|A1']->id, 3, '', $countTs, 'ecran');
check('nouvelle saisie : A1 de nouveau à 7', $inv->getLine($L[$refA.'|A1']->id)->qty_counted == 7);

// ── 5. Contrôle : conflit tranché, vente après comptage ──────────────────────
$regul = new MMIInventoryRegul($inv);
check('régularisation refusée en comptage', $regul->runBatch($user, 2) === -1);
$r = $inv->resolveConflict($user, $L[$refA.'|A2']->id, 'fiche');
check('conflit A2 tranché (DDM de la fiche gardée)', $r > 0 && $inv->getLine($L[$refA.'|A2']->id)->state === 'compte', $inv->error);
mvt($PA, $whid, -1, 'A1', '', $ref + 300, 'Vente après comptage');
check('passage en contrôle', $inv->setState($user, MMIInventory::STATE_CONTROL) > 0, $inv->error);

$lines = $inv->computeLines($inv->getLines());
$C = array();
foreach ($lines as $l) {
	$C[$l->product_ref.'|'.$l->batch] = $l;
}
check('vente pendant l\'inventaire : A1 mouvements entre −3, écart 0 (pas retirée deux fois)', $C[$refA.'|A1']->mvt_between == -3 && $C[$refA.'|A1']->ecart_calc == 0, 'entre '.$C[$refA.'|A1']->mvt_between.' écart '.$C[$refA.'|A1']->ecart_calc);
check('vente après le comptage : non comptée dans l\'écart', $C[$refA.'|A1']->ecart_calc == 0);
check('produit sans lots : 8 − 1 vendu = 7 compté, écart 0', $C[$refN.'|']->ecart_calc == 0, $C[$refN.'|']->ecart_calc);
check('B1 : écart −2', $C[$refB.'|B1']->ecart_calc == -2);
check('lot négatif BNEG : ramené au compté, écart +2', $C[$refB.'|BNEG']->ecart_calc == 2);
check('XLOT9 non compté (option zéro) : écart −2', $C[$refC.'|XLOT9']->treatment === 'zero' && $C[$refC.'|XLOT9']->ecart_calc == -2);
$pv = $regul->preview();
check('prévisualisation : 6 mouvements, 2 fiches lot à créer, 1 mis à zéro', $pv['movements'] == 6 && $pv['lots_create'] == 2 && $pv['zero'] == 1, json_encode($pv));
check('prévisualisation : +13 / −4', $pv['qty_plus'] == 13 && $pv['qty_minus'] == -4, $pv['qty_plus'].' / '.$pv['qty_minus']);

// ── 6. Régularisation par paquets, erreur puis reprise ───────────────────────
// La fiche du lot B1 change après le comptage : la ligne doit partir en erreur, pas être forcée.
$lotB1 = new Productlot($db);
$lotB1->fetch(0, $PB, 'B1');
$lotB1->sellby = dol_mktime(0, 0, 0, 5, 15, 2027, 'tzserver');
$lotB1->update($user);

$r1 = $regul->runBatch($user, 4);
check('paquet 1 : 4 lignes traitées', is_array($r1) && $r1['processed'] == 4, json_encode($r1));
check('sourdine : alerte de stock négatif remise après le paquet', getDolGlobalInt('MMIPRODUCT_STOCK_NEGATIVE_ALERT') === 1);
$r2 = $regul->runBatch($user, 4);
$r3 = $regul->runBatch($user, 4);
$errs = (isset($r1['errors']) ? count($r1['errors']) : 0) + (isset($r2['errors']) ? count($r2['errors']) : 0) + (isset($r3['errors']) ? count($r3['errors']) : 0);
check('paquets suivants : plus rien à faire, une ligne en erreur (B1)', is_array($r3) && $r3['remaining'] == 0 && $errs == 1, json_encode(array($r2, $r3)));
$lb1 = $inv->getLine($L[$refB.'|B1']->id);
check('B1 en erreur avec son motif, sans mouvement', $lb1->state === 'erreur' && strpos($lb1->error, 'DDM de la fiche') !== false && empty($lb1->fk_movement), $lb1->error);
$inv->fetch($invid);
check('inventaire non clos tant qu\'une ligne est en erreur', $inv->state === MMIInventory::STATE_CONTROL);
$r = $regul->runBatch($user, 4);
check('relance sans reprise : la ligne en erreur n\'est pas retentée', is_array($r) && $r['processed'] == 0);
$lotB1->fetch(0, $PB, 'B1');
$lotB1->sellby = dol_mktime(0, 0, 0, 5, 31, 2027, 'tzserver');
$lotB1->update($user);
$r = $regul->runBatch($user, 4, true);
check('reprise des erreurs : B1 régularisée, inventaire clos', is_array($r) && $r['done'] == 1 && $r['finished'], json_encode($r));
$inv->fetch($invid);
check('état « régularisé », statut du cœur « enregistré »', $inv->state === MMIInventory::STATE_DONE && (int) q1('SELECT status FROM '.MAIN_DB_PREFIX.'inventory WHERE rowid = '.((int) $invid))->status === 2);

// ── 7. Mouvements : datés à la référence, code d'inventaire, DDM ─────────────
$res = $db->query("SELECT m.rowid, m.datem, m.value, m.batch, m.fk_product, DATE(m.sellby) sellby, m.origintype, m.fk_origin FROM ".MAIN_DB_PREFIX."stock_mouvement m WHERE m.inventorycode = '".$db->escape($inv->inventorycode)."'");
$mv = array();
while ($o = $db->fetch_object($res)) {
	$mv[$o->batch ? $o->batch : '-'] = $o;
}
check('6 mouvements de régularisation', count($mv) == 6, implode(',', array_keys($mv)));
$allRef = true; $allDdm = true;
foreach ($mv as $b => $o) {
	if ($db->jdate($o->datem) != $inv->date_ref) {
		$allRef = false;
	}
	if ($b !== '-' && empty($o->sellby)) {
		$allDdm = false;
	}
}
check('mouvements datés à l\'instant de référence', $allRef);
check('mouvements de lots avec leur DDM', $allDdm);
check('mouvement NEW2 : +8, DDM 30/04/2027', isset($mv['NEW2']) && $mv['NEW2']->value == 8 && $mv['NEW2']->sellby === '2027-04-30');
check('mouvement relié à l\'inventaire (origine)', isset($mv['NEW2']) && $mv['NEW2']->origintype === 'inventory' && $mv['NEW2']->fk_origin == $invid);
$lotNew = new Productlot($db);
check('fiche lot NEW2 créée par Productlot avec sa DDM', $lotNew->fetch(0, $PA, 'NEW2') > 0 && dol_print_date($lotNew->sellby, '%Y-%m-%d', 'tzserver') === '2027-04-30');
$o = q1('SELECT qty_view, qty_regulated, fk_movement FROM '.MAIN_DB_PREFIX.'inventorydet WHERE rowid = '.((int) $L[$refB.'|B1']->id));
check('ligne du cœur B1 : compté 1, écart −2, mouvement relié', $o->qty_view == 1 && $o->qty_regulated == -2 && $o->fk_movement == $mv['B1']->rowid);
check('pas de mouvement pour un écart nul (A1, A2, produit sans lots)', !isset($mv['A1']) && !isset($mv['A2']) && !isset($mv['-']));
check('stock A1 = 7 comptés − 1 vendu après comptage = 6', $inv->currentQty($PA, 'A1') == 6, $inv->currentQty($PA, 'A1'));
check('stock A1 de l\'autre entrepôt intact', (float) q1("SELECT pb.qty FROM ".MAIN_DB_PREFIX."product_batch pb JOIN ".MAIN_DB_PREFIX."product_stock ps ON ps.rowid = pb.fk_product_stock WHERE ps.fk_product = ".((int) $PA)." AND ps.fk_entrepot = ".((int) $wh2id)." AND pb.batch = 'A1'")->qty == 4);

// ── 8. Contrôles de fin, totaux, export ──────────────────────────────────────
$checks = $regul->finalChecks();
foreach ($checks as $c) {
	check('contrôle de fin « '.$c['label'].' »', $c['ok'], implode(' | ', $c['details']));
}
$t = $regul->totals();
check('totaux : avant 27, après 32', $t['qty_before'] == 27 && $t['qty_after'] == 32, $t['qty_before'].' / '.$t['qty_after']);
check('totaux : lot négatif listé', count($t['negative_lots']) == 1);
$csvOut = $regul->exportCsv();
check('export CSV valorisé : en-tête + 10 lignes', substr_count(trim($csvOut), "\n") == 10 && strpos($csvOut, 'valeur_ecart') !== false);
check('addCount refusé après régularisation', $inv->addCount($user, $L[$refA.'|A1']->id, 1, '', dol_now()) < 0);

// ── 9. Garde sur les écrans et la validation du cœur ─────────────────────────
$hook = new ActionsMMIInventory($db);
$core = new Inventory($db);
$core->fetch($invid);
$act = 'confirm_validate';
check('écran du cœur : action refusée sur un inventaire mmiinventory', $hook->doActions(array('context' => 'inventorycard:globalcard'), $core, $act) === -1 && $act === '');
$act = 'view';
check('écran du cœur : consultation permise', $hook->doActions(array('context' => 'inventorycard'), $core, $act) === 0);
$core->status = Inventory::STATUS_DRAFT;
$r = $core->validate($user);
$o = q1('SELECT COUNT(*) n FROM '.MAIN_DB_PREFIX.'inventorydet WHERE fk_inventory = '.((int) $invid));
check('validation du cœur : bloquée par la clé étrangère, lignes intactes', $r < 0 && (int) $o->n === 10, 'r='.$r.' n='.$o->n);

// ── 10. Option « ignorés » et produits à stock nul ───────────────────────────
$inv2 = new MMIInventory($db);
$inv2->create($user, 'Test RM4112 ignore', $wh2id, array('uncounted_mode' => 'ignore', 'include_zero' => 1));
$photo2 = $inv2->start($user);
$l2 = $inv2->getLines(array('fk_product' => $PZ));
check('stock nul inclus : produit sans lots ni stock présent, théorique 0', count($l2) == 1 && $l2[0]->qty_theo == 0 && $photo2['zero'] > 0);
$ln = $inv2->computeLines($inv2->getLines(array('fk_product' => $PA)));
check('option « ignorés » : lot non compté d\'un produit non compté ignoré', count($ln) == 1 && $ln[0]->treatment === 'ignore');

// ── 11. Photo sur l'entrepôt réel le plus fourni (volume) ────────────────────
$o = q1("SELECT ps.fk_entrepot, COUNT(*) n FROM ".MAIN_DB_PREFIX."product_batch pb JOIN ".MAIN_DB_PREFIX."product_stock ps ON ps.rowid = pb.fk_product_stock WHERE pb.qty <> 0 GROUP BY ps.fk_entrepot ORDER BY n DESC LIMIT 1");
if ($o) {
	$realWh = (int) $o->fk_entrepot;
	$inv3 = new MMIInventory($db);
	$inv3->create($user, 'Test RM4112 volume', $realWh, array('uncounted_mode' => 'zero'));
	$t1 = microtime(true);
	$photo3 = $inv3->start($user);
	$dt = round(microtime(true) - $t1, 1);
	$sp = $inv3->sqlStockableProduct('p');
	$exp = q1("SELECT COUNT(*) n FROM ".MAIN_DB_PREFIX."product_batch pb JOIN ".MAIN_DB_PREFIX."product_stock ps ON ps.rowid = pb.fk_product_stock JOIN ".MAIN_DB_PREFIX."product p ON p.rowid = ps.fk_product WHERE ps.fk_entrepot = ".$realWh." AND pb.qty <> 0 AND p.tobatch > 0".$sp);
	check('photo réelle : une ligne par lot en stock ('.$photo3['batches'].' lots, '.$photo3['lines'].' lignes, '.$dt.' s, '.count($photo3['anomalies']).' anomalie(s))', is_array($photo3) && $photo3['batches'] == $exp->n, 'attendu '.$exp->n);
}

$db->rollback();
echo "\n(transaction annulée : aucune donnée conservée)\n";
echo ($fails ? $fails.' ÉCHEC(S)' : 'TOUT EST VERT')."\n";
exit($fails ? 1 : 0);
