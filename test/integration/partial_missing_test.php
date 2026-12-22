<?php
/* Copyright (C) 2026 Mathieu Moulin <mathieu@iprospective.fr>
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 */

/**
 * RM4112 (22/12/2026), constats de la simulation sur deux zones :
 *  - totaux d'un inventaire PARTIEL (mode « ignorer ») : les lignes laissées telles quelles sortent de
 *    « avant » comme de « après » (elles affichaient une perte fictive de tout le stock non compté) ;
 *  - lots attendus non trouvés (stock attendu, compté 0 ou mis à zéro faute de comptage) signalés ;
 *  (Pages : lignes sans stock masquées, filtre « attendus non trouvés » : test de fumée des pages.)
 * Tout se passe dans une transaction annulée.
 *
 * Lancer : php7.4 htdocs/custom/mmiinventory/test/integration/partial_missing_test.php — NE PAS lancer en prod.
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
require_once __DIR__.'/../../class/mmiinventory_counting.class.php';
require_once __DIR__.'/../../class/mmiinventory_regul.class.php';
require_once __DIR__.'/../../class/mmiinventory_pdf.class.php';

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
$wh->ref = 'RM4112P'.$sx;
$wh->label = $wh->ref;
$wh->statut = 1;
$whid = $wh->create($user);
$pids = array();
foreach (array('A', 'B') as $k) {
	$p = new Product($db);
	$p->ref = 'RM4112P'.$k.$sx;
	$p->label = 'Partiel RM4112 '.$k;
	$p->type = 0; $p->status = 1; $p->status_buy = 1; $p->status_batch = 1;
	$pids[$k] = $p->create($user);
}
check('données : entrepôt et 2 produits', $whid > 0 && min($pids) > 0);
$ddm = dol_now() + 200 * 86400;
function mvt($pid, $whid, $qty, $batch, $ddmTs)
{
	global $db, $user;
	$m = new MouvementStock($db);
	return $m->_create($user, $pid, $whid, $qty, 0, 10, 'Test RM4112 partiel', '', dol_now() - 7200, '', $ddmTs, $batch);
}
// A : deux lots ; B : un lot qu'on ne comptera pas (inventaire partiel).
mvt($pids['A'], $whid, 10, 'A1', $ddm);
mvt($pids['A'], $whid, 3, 'A2', $ddm);
mvt($pids['B'], $whid, 50, 'B1', $ddm);

$inv = new MMIInventory($db);
$invid = $inv->create($user, 'Partiel RM4112', $whid, array('uncounted_mode' => 'ignore'));
$inv->start($user);
$inv->fetch($invid);
$ids = array();
foreach ($inv->getLines() as $l) {
	$ids[$l->batch] = (int) $l->id;
}
check('photo : A1, A2, B1', count($ids) == 3 && isset($ids['A1'], $ids['A2'], $ids['B1']), implode(',', array_keys($ids)));
$cnt = new MMIInventoryCounting($inv);
// Vente d'une unité de A1 après la photo, avant le comptage : le compteur trouve 8 (écart 8 − (10 − 1) = −1).
// (photo reculée de 10 min, vente il y a 5 min, comptage maintenant)
$db->query('UPDATE '.MAIN_DB_PREFIX.'mmiinventory_inventory SET date_ref = \''.$db->idate(dol_now() - 600).'\' WHERE fk_inventory = '.((int) $invid));
$inv->fetch($invid);
mvt($pids['A'], $whid, -1, 'A1', $ddm);
$db->query('UPDATE '.MAIN_DB_PREFIX.'stock_mouvement SET datem = \''.$db->idate(dol_now() - 300).'\' WHERE fk_product = '.((int) $pids['A']).' AND value = -1');
// A1 compté 8 ; A2 oublié (autre lot du produit compté : mis à zéro) ; B1 pas compté (laissé tel quel).
$cnt->save($user, array('lineid' => $ids['A1'], 'qty' => '8'));

// ── Lots attendus non trouvés ────────────────────────────────────────────────
$missing = array();
foreach ($inv->computeLines($inv->getLines()) as $l) {
	if (MMIInventory::isMissing($l)) {
		$missing[] = $l->batch;
	}
}
check('attendu non trouvé : A2 (non compté, autre lot du produit compté → mis à zéro)', in_array('A2', $missing, true), implode(',', $missing));
check('… pas B1 (non compté, laissé tel quel), ni A1 (compté 8)', !in_array('B1', $missing, true) && !in_array('A1', $missing, true));
$cnt->save($user, array('lineid' => $ids['B1'], 'qty' => '0'));
$missing = array();
foreach ($inv->computeLines($inv->getLines()) as $l) {
	if (MMIInventory::isMissing($l)) {
		$missing[] = $l->batch;
	}
}
check('attendu non trouvé : B1 compté 0 alors que 50 attendus', in_array('B1', $missing, true));
// On remet B1 hors comptage pour la suite (partiel).
foreach ($db->query('SELECT rowid FROM '.MAIN_DB_PREFIX.'mmiinventory_count WHERE fk_inventorydet = '.$ids['B1'].' AND cancelled = 0') as $r) {
	$inv->cancelCount($user, (int) $r['rowid']);
}
check('B1 : saisie annulée, de nouveau non compté', $inv->getLine($ids['B1'])->qty_counted === null);

// ── Totaux d'un inventaire partiel ───────────────────────────────────────────
$rg = new MMIInventoryRegul($inv);
$t = $rg->totals();
check('totaux : « avant » = théorique des lignes traitées (A1 10 + A2 3 = 13), sans B1', $t['qty_before'] == 13, $t['qty_before']);
check('totaux : « après » = 8 (A1 8, A2 mis à 0)', $t['qty_after'] == 8, $t['qty_after']);
check('totaux : la vente pendant l\'inventaire est comptée à part (−1), pas en écart', $t['qty_between'] == -1 && $t['qty_minus'] == -4, $t['qty_between'].' / '.$t['qty_minus']);
check('totaux : avant + mouvements pendant l\'inventaire + écarts = après', abs($t['qty_before'] + $t['qty_between'] + $t['qty_plus'] + $t['qty_minus'] - $t['qty_after']) < 0.001);
check('totaux : ligne laissée telle quelle comptée à part (B1 : 50)', $t['n_ignored'] == 1 && $t['qty_ignored'] == 50, $t['n_ignored'].' / '.$t['qty_ignored']);
$html = MMIInventoryPdf::html($inv, $rg);
check('synthèse PDF : ligne « non comptés, laissés tels quels »', strpos($html, 'tels quels') !== false);

$db->rollback();
echo "\n".($fails ? $fails.' ÉCHEC(S)' : 'TOUT EST VERT')."\n";
exit($fails ? 1 : 0);
