<?php
/**
 * RM4112 — mmiinventory lot 2 : écran de comptage (MMIInventoryCounting) sur la base de dev, dans une
 * transaction ANNULÉE.
 *
 * Ce qui est protégé (chapitre 53 § 4 et § 5.2) :
 *   · recherche : référence ou code-barres exact → le seul produit (scan) ; recherche partielle ;
 *   · vue produit : lignes de l'inventaire + lots connus hors liste, y compris à stock 0, triés par DDM ;
 *   · saisie sur une ligne par son identifiant ; deux compteurs s'additionnent ; annulation tracée ;
 *   · lot connu hors liste ajouté sur le bon produit (origine comptage, théorique à la référence),
 *     numéro exact de la fiche, aucun doublon de fiche lot ;
 *   · nouveau lot : DDM obligatoire, MM/AAAA = dernier jour du mois ;
 *   · lot d'un autre produit et lot proche : confirmation demandée, puis acceptée ;
 *   · produit à lots sans lot / produit sans lots avec un lot : refusés ;
 *   · DDM différente de la fiche : conflit, jamais de correction silencieuse ;
 *   · comptage aveugle : théorique masqué ; hors comptage : saisie refusée.
 *
 * Lancer : php7.4 htdocs/custom/mmiinventory/test/integration/counting_lot2_test.php — NE PAS lancer en prod.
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
// Second compteur : un autre utilisateur actif s'il y en a un, sinon le même.
$user2 = new User($db);
$o = q1('SELECT rowid FROM '.MAIN_DB_PREFIX.'user WHERE statut=1 AND rowid <> '.((int) $user->id).' ORDER BY rowid LIMIT 1');
$user2->fetch($o ? $o->rowid : $user->id);

$db->begin();
$sx = dol_print_date(dol_now(), '%H%M%S');

// ── Données de test ──────────────────────────────────────────────────────────
$wh = new Entrepot($db);
$wh->ref = 'RM4112C'.$sx;
$wh->label = $wh->ref;
$wh->statut = 1;
$whid = $wh->create($user);
function mkprod($ref, $batch)
{
	global $db, $user;
	$p = new Product($db);
	$p->ref = $ref;
	$p->label = 'Comptage RM4112 '.$ref;
	$p->type = 0; $p->status = 1; $p->status_buy = 1; $p->status_batch = $batch ? 1 : 0;
	return $p->create($user);
}
function mvt($pid, $whid, $qty, $batch, $ddm, $ts)
{
	global $db, $user;
	$m = new MouvementStock($db);
	$sellby = $ddm ? dol_mktime(0, 0, 0, (int) substr($ddm, 5, 2), (int) substr($ddm, 8, 2), (int) substr($ddm, 0, 4), 'tzserver') : '';
	return $m->_create($user, $pid, $whid, $qty, $qty > 0 ? 0 : 1, 0, 'Test RM4112 comptage', '', $ts, '', $sellby, $batch);
}
$refA = 'RM4112CA'.$sx; $refB = 'RM4112CB'.$sx; $refN = 'RM4112CN'.$sx;
$PA = mkprod($refA, 1);
$PB = mkprod($refB, 1);
$PN = mkprod($refN, 0);
check('données : entrepôt et produits', $whid > 0 && $PA > 0 && $PB > 0 && $PN > 0);
$ean = '3'.substr(str_pad($sx.'41120', 12, '9'), 0, 12);
$db->query("UPDATE ".MAIN_DB_PREFIX."product SET barcode = '".$db->escape($ean)."' WHERE rowid = ".((int) $PA));
$before = dol_now() - 7200;
mvt($PA, $whid, 10, 'S1', '2027-03-31', $before);
mvt($PA, $whid, 4, 'S2', '2027-06-30', $before);
mvt($PA, $whid, 3, 'Z0', '2027-01-31', $before);
mvt($PA, $whid, -3, 'Z0', '', $before + 60);		// lot connu à stock 0 : absent de la photo
mvt($PB, $whid, 2, 'AUTRE1', '2027-08-31', $before);	// lot d'un autre produit
mvt($PN, $whid, 5, '', '', $before);
mvt($PA, $whid, 1, 'VIEUX', date('Y-m-d', dol_now() - 400 * 86400), $before);
mvt($PA, $whid, -1, 'VIEUX', '', $before + 60);	// lot connu ancien (DDM dépassée depuis plus d'un an), stock 0

$inv = new MMIInventory($db);
$invid = $inv->create($user, 'Comptage RM4112', $whid, array('uncounted_mode' => 'zero'));
$rep = $inv->start($user);
check('inventaire créé et photo prise', $invid > 0 && is_array($rep), $inv->error);
$inv->fetch($invid);
$cnt = new MMIInventoryCounting($inv);

// ── Recherche ────────────────────────────────────────────────────────────────
$r = $cnt->searchProducts($refA);
check('recherche par référence exacte : un seul produit, marqué exact', count($r) == 1 && (int) $r[0]->id === (int) $PA && $r[0]->exact == 1);
$r = $cnt->searchProducts($ean);
check('recherche par code-barres (scan) : le produit', count($r) == 1 && (int) $r[0]->id === (int) $PA && $r[0]->exact == 1);
$r = $cnt->searchProducts('RM4112C');
$ids = array_map(function ($o) {
	return (int) $o->id;
}, $r);
check('recherche partielle : plusieurs produits, non exacts', in_array((int) $PA, $ids, true) && in_array((int) $PB, $ids, true) && $r[0]->exact == 0);
check('recherche vide : rien', count($cnt->searchProducts('  ')) == 0);

// ── Vue produit ──────────────────────────────────────────────────────────────
$v = $cnt->productView($PA);
$byBatch = array();
foreach ($v['rows'] as $row) {
	$byBatch[(string) $row['batch']] = $row;
}
check('vue : lots de la photo S1 et S2 avec leur ligne', isset($byBatch['S1'], $byBatch['S2']) && $byBatch['S1']['lineid'] > 0 && $byBatch['S2']['lineid'] > 0);
check('vue : lot connu à stock 0 (Z0) proposé hors liste, avec la DDM de sa fiche', isset($byBatch['Z0']) && $byBatch['Z0']['lineid'] === 0 && $byBatch['Z0']['ddm_fiche'] === '2027-01-31');
check('vue : lots triés par DDM (Z0, S1, S2)', array_column($v['rows'], 'batch') === array('Z0', 'S1', 'S2'), implode(',', array_column($v['rows'], 'batch')));
check('vue : théorique affiché hors comptage aveugle', $byBatch['S1']['qty_theo'] == 10);
check('vue : lot connu trop ancien (DDM dépassée de plus de 90 jours) non proposé', !isset($byBatch['VIEUX']));
$lineS1 = $byBatch['S1']['lineid'];
$lineS2 = $byBatch['S2']['lineid'];

// ── Saisies sur une ligne ────────────────────────────────────────────────────
$r = $cnt->save($user, array('lineid' => $lineS1, 'qty' => '6', 'ddm' => '31/03/2027'));
check('saisie sur S1 par son identifiant de ligne', $r['status'] === 'ok' && $r['lineid'] == $lineS1, $r['message']);
$r2 = $cnt->save($user2, array('lineid' => $lineS1, 'qty' => '3,5', 'ddm' => '31/03/2027'));
$l = $inv->getLine($lineS1);
check('deux compteurs sur la même ligne : les saisies s\'additionnent (9,5)', $r2['status'] === 'ok' && (float) $l->qty_counted == 9.5 && $l->state === 'compte', $l->qty_counted.' '.$l->state);
$r3 = $cnt->cancel($user, $r2['countid']);
$l = $inv->getLine($lineS1);
$c = q1('SELECT cancelled FROM '.MAIN_DB_PREFIX.'mmiinventory_count WHERE rowid = '.((int) $r2['countid']));
check('annulation d\'une saisie : la ligne revient à 6, la saisie reste tracée', $r3['status'] === 'ok' && (float) $l->qty_counted == 6 && $c && (int) $c->cancelled === 1);
$r = $cnt->save($user, array('lineid' => $lineS1, 'qty' => '-2'));
check('quantité négative refusée', $r['status'] === 'erreur');
$r = $cnt->save($user, array('lineid' => $lineS2, 'qty' => '4', 'ddm' => '15/06/2027'));
$l = $inv->getLine($lineS2);
check('DDM différente de la fiche : saisie gardée, ligne en conflit, signalée', $r['status'] === 'ok' && $l->state === 'conflit_ddm' && strpos($r['message'], 'à trancher') !== false, $l->state);
$ddmFiche = q1("SELECT DATE(sellby) as d FROM ".MAIN_DB_PREFIX."product_lot WHERE fk_product = ".((int) $PA)." AND batch = 'S2'");
check('conflit : la fiche lot n\'est pas corrigée en silence', $ddmFiche && $ddmFiche->d === '2027-06-30');

// ── Lot connu hors liste ─────────────────────────────────────────────────────
$nbLots = q1("SELECT COUNT(*) as n FROM ".MAIN_DB_PREFIX."product_lot WHERE fk_product = ".((int) $PA))->n;
$r = $cnt->save($user, array('fk_product' => $PA, 'batch' => ' z0 ', 'qty' => '2', 'ddm' => '31/01/2027'));
$l = $r['lineid'] ? $inv->getLine($r['lineid']) : null;
check('lot connu à stock 0 retrouvé en rayon : ligne ajoutée', $r['status'] === 'ok' && $l && $l->origin === 'comptage', $r['message']);
check('… avec le numéro exact de la fiche, théorique 0, DDM de la fiche', $l && $l->batch === 'Z0' && (float) $l->qty_theo == 0 && $l->ddm_photo === '2027-01-31' && $l->state === 'compte');
check('… sans doublon de fiche lot', q1("SELECT COUNT(*) as n FROM ".MAIN_DB_PREFIX."product_lot WHERE fk_product = ".((int) $PA))->n == $nbLots);
$r = $cnt->save($user, array('fk_product' => $PA, 'batch' => 'Z0', 'qty' => '1'));
check('nouvelle saisie du même lot par produit + lot : même ligne (3)', $r['status'] === 'ok' && $r['lineid'] == $l->id && (float) $inv->getLine($l->id)->qty_counted == 3);

$nbLots = q1("SELECT COUNT(*) as n FROM ".MAIN_DB_PREFIX."product_lot WHERE fk_product = ".((int) $PA))->n;
$r = $cnt->save($user, array('fk_product' => $PA, 'batch' => 'vieux', 'qty' => '1'));
$l = $r['lineid'] ? $inv->getLine($r['lineid']) : null;
check('lot ancien tapé comme nouveau lot : rattaché à sa fiche (numéro exact), sans doublon', $r['status'] === 'ok' && $l && $l->batch === 'VIEUX' && (int) $l->fk_product_lot > 0
	&& q1("SELECT COUNT(*) as n FROM ".MAIN_DB_PREFIX."product_lot WHERE fk_product = ".((int) $PA))->n == $nbLots, $r['message']);

// ── Nouveau lot ──────────────────────────────────────────────────────────────
$r = $cnt->save($user, array('fk_product' => $PA, 'batch' => 'NEW1', 'qty' => '2', 'ddm' => ''));
check('nouveau lot sans DDM : refusé, aucune ligne', $r['status'] === 'erreur' && strpos($r['message'], 'DDM obligatoire') !== false && !$inv->findLine($PA, 'NEW1'));
$r = $cnt->save($user, array('fk_product' => $PA, 'batch' => 'NEW1', 'qty' => '2', 'ddm' => '05/2027'));
$l = $r['lineid'] ? $inv->getLine($r['lineid']) : null;
check('nouveau lot avec DDM au mois : ligne ajoutée, DDM = dernier jour du mois', $r['status'] === 'ok' && $l && $l->ddm_counted === '2027-05-31' && $l->origin === 'comptage' && (float) $l->qty_theo == 0, $r['message']);
$r = $cnt->save($user, array('fk_product' => $PA, 'batch' => 'NEW2', 'qty' => '1', 'ddm' => '35/2027'));
check('DDM illisible : refusée', $r['status'] === 'erreur');

// ── Confirmations ────────────────────────────────────────────────────────────
$r = $cnt->save($user, array('fk_product' => $PA, 'batch' => 'autre1', 'qty' => '1', 'ddm' => '31/08/2027'));
check('lot connu sous un autre produit : confirmation demandée, rien d\'écrit', $r['status'] === 'confirmer' && $r['confirm'] === 'autre_produit' && strpos($r['message'], $refB) !== false && !$inv->findLine($PA, 'AUTRE1'));
$r = $cnt->save($user, array('fk_product' => $PA, 'batch' => 'autre1', 'qty' => '1', 'ddm' => '31/08/2027', 'confirm' => array('autre_produit')));
$l = $r['lineid'] ? $inv->getLine($r['lineid']) : null;
check('… confirmé : ligne créée sur ce produit, avec l\'alerte', $r['status'] === 'ok' && $l && (int) $l->fk_product === (int) $PA && strpos((string) $l->warning, 'autre produit') !== false);
$r = $cnt->save($user, array('fk_product' => $PA, 'batch' => 's-01', 'qty' => '1', 'ddm' => '31/03/2027'));
check('lot proche d\'un lot du produit (S-01 / S1) : confirmation demandée', $r['status'] === 'confirmer' && $r['confirm'] === 'lot_proche' && strpos($r['message'], 'S1') !== false);
$r = $cnt->save($user, array('fk_product' => $PA, 'batch' => 's-01', 'qty' => '1', 'ddm' => '31/03/2027', 'confirm' => array('lot_proche')));
check('… confirmé : lot S-01 créé, alerte gardée', $r['status'] === 'ok' && strpos((string) $inv->getLine($r['lineid'])->warning, 'Lot proche') !== false);

// ── Lots et produits ─────────────────────────────────────────────────────────
$r = $cnt->save($user, array('fk_product' => $PA, 'batch' => '', 'qty' => '1'));
check('produit à lots compté sans lot : refusé', $r['status'] === 'erreur');
$r = $cnt->save($user, array('fk_product' => $PN, 'batch' => 'X', 'qty' => '1'));
check('produit sans lots avec un lot : refusé', $r['status'] === 'erreur');
$r = $cnt->save($user, array('fk_product' => $PN, 'batch' => '', 'qty' => '5'));
$vN = $cnt->productView($PN);
check('produit sans lots : saisie sur sa ligne de la photo', $r['status'] === 'ok' && count($vN['rows']) == 1 && $vN['rows'][0]['lineid'] == $r['lineid'] && $vN['rows'][0]['qty_counted'] == 5);
$v = $cnt->productView($PA);
$hist = array();
foreach ($v['rows'] as $row) {
	if ($row['batch'] === 'S1') {
		$hist = $row['counts'];
	}
}
check('vue : historique des saisies de la ligne (2, dont 1 annulée)', count($hist) == 2 && $hist[1]['cancelled'] == 1);

// ── Aveugle, hors comptage ───────────────────────────────────────────────────
$inv->blind = 1;
$v = $cnt->productView($PA);
check('comptage aveugle : théorique masqué', $v['blind'] == 1 && $v['rows'][0]['qty_theo'] === null);
$inv->blind = 0;
$inv->setState($user, MMIInventory::STATE_CONTROL);
$r = $cnt->save($user, array('lineid' => $lineS1, 'qty' => '1'));
check('inventaire en contrôle : saisie refusée', $r['status'] === 'erreur');
$r = $cnt->cancel($user, $r2['countid']);
check('inventaire en contrôle : annulation refusée', $r['status'] === 'erreur');

$db->rollback();
echo "\n".($fails ? $fails.' ÉCHEC(S)' : 'TOUT EST VERT')."\n";
exit($fails ? 1 : 0);
