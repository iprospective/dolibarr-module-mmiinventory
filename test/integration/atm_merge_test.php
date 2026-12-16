<?php
/**
 * RM3997 — fusion dans un inventaire ATM des corrections faites après sa régulation, sur la base de dev,
 * dans une transaction ANNULÉE.
 *
 * Ce qui est protégé :
 *   · lot absent d'un produit présent : ligne de lot ajoutée (théorique 0, compté = écart = mouvement),
 *     référence du mouvement ; produit entier absent : ligne produit créée en plus ;
 *   · lot présent mais mal compté : ligne complétée (compté et écart augmentés) ;
 *   · deux corrections du même lot absent : une ligne, quantités additionnées ;
 *   · produit sans lots : ligne produit complétée ;
 *   · exclus : régulation de l'inventaire lui-même, autre entrepôt, mouvement antérieur, autre libellé ;
 *   · rejouable : un second passage ne trouve plus rien ; l'entrepôt est celui des lignes (en-tête faux).
 *
 * Lancer : php7.4 htdocs/custom/mmiinventory/test/integration/atm_merge_test.php — NE PAS lancer en prod.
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
require_once __DIR__.'/../../class/mmiinventory_atmmerge.class.php';

global $db, $conf, $user;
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
if (!MMIInventoryAtmMerge::available($db)) {
	echo "Tables sans les colonnes ATM : test sans objet.\nTOUT EST VERT\n";
	exit(0);
}
$conf->global->MAIN_DISABLE_ALL_MAILS = 1;
$conf->global->MMIPRESTASYNC_SYNC = 0;
$conf->global->MMIPRODUCT_STOCK_NEGATIVE_ALERT = 0;
if (empty($user) || empty($user->id)) {
	$user = new User($db);
	$o = q1('SELECT rowid FROM '.MAIN_DB_PREFIX.'user WHERE admin=1 AND statut=1 ORDER BY rowid LIMIT 1');
	$user->fetch($o->rowid);
	$user->getrights();
}
$p = MAIN_DB_PREFIX;
MMIInventoryAtmMerge::ensureTable($db);	// hors transaction (CREATE TABLE valide implicitement)
$db->begin();
$sx = dol_print_date(dol_now(), '%H%M%S');
function mkwh($ref)
{
	global $db, $user;
	$w = new Entrepot($db);
	$w->ref = $ref; $w->label = $ref; $w->statut = 1;
	return $w->create($user);
}
function mkprod($ref, $batch)
{
	global $db, $user;
	$pr = new Product($db);
	$pr->ref = $ref; $pr->label = 'Fusion ATM '.$ref; $pr->type = 0; $pr->status = 1; $pr->status_buy = 1; $pr->status_batch = $batch ? 1 : 0;
	return $pr->create($user);
}
function mvt($pid, $wh, $qty, $batch, $label, $code, $ts)
{
	global $db, $user;
	$m = new MouvementStock($db);
	$r = $m->_create($user, $pid, $wh, $qty, $qty > 0 ? 0 : 1, 0, $label, $code, $ts, '', $batch !== '' ? dol_now() + 90 * 86400 : '', $batch);
	return $r > 0 ? (int) $db->fetch_object($db->query("SELECT MAX(rowid) as id FROM ".MAIN_DB_PREFIX."stock_mouvement WHERE fk_product = ".((int) $pid)))->id : 0;
}
$WH = mkwh('ATMF'.$sx);
$WH2 = mkwh('ATMG'.$sx);
$PA = mkprod('ATMFA'.$sx, 1);	// présent, avec un lot mal compté et un lot absent
$PB = mkprod('ATMFB'.$sx, 1);	// produit entier absent
$PN = mkprod('ATMFN'.$sx, 0);	// sans lots, mal compté
check('données : entrepôts et produits', $WH > 0 && $WH2 > 0 && $PA > 0 && $PB > 0 && $PN > 0);

$t0 = dol_now() - 3 * 86400;
// Inventaire ATM régularisé ; en-tête sur un autre entrepôt (cas réel), lignes sur $WH.
$db->query("INSERT INTO {$p}inventory (entity, fk_warehouse, status, title, date_cre, date_maj, date_inventory, per_batch, date_creation, ref)
	VALUES (1, ".((int) $WH2).", 1, 'INVENTAIRE TEST {$sx}', '".$db->idate($t0)."', '".$db->idate($t0)."', '".$db->idate($t0)."', 1, '".$db->idate($t0)."', 'ATMF{$sx}')");
$INV = (int) $db->last_insert_id($p.'inventory');
function det($inv, $wh, $pid, $lot, $stock, $view)
{
	global $db;
	$p = MAIN_DB_PREFIX;
	$db->query("INSERT INTO {$p}inventorydet (fk_inventory, fk_warehouse, fk_product, lot, qty_stock, qty_view, qty_regulated, pmp, pa, new_pmp, entity, date_cre, date_maj)
		VALUES ($inv, $wh, $pid, '".$db->escape($lot)."', $stock, $view, ".($view - $stock).", 0, 0, 0, 1, NOW(), NOW())");
	return (int) $db->last_insert_id($p.'inventorydet');
}
det($INV, $WH, $PA, '', 60, 0);
$LA1 = det($INV, $WH, $PA, 'A1', 54, 7);	// compté 7 au lieu de 54 : la régulation a retiré 47
$LN = det($INV, $WH, $PN, '', 10, 4);		// produit sans lots compté 4 au lieu de 10
check('données : inventaire ATM', $INV > 0 && $LA1 > 0 && $LN > 0);

$pat = 'INVENTAIRE TEST '.$sx;
$after = dol_now() - 86400;
$m1 = mvt($PA, $WH, 47, 'A1', $pat, $pat, $after);		// complète A1
$m2 = mvt($PA, $WH, 5, 'a9 ', $pat, $pat, $after);		// lot absent (casse et espace différents)
$m3 = mvt($PA, $WH, 3, 'A9', 'Correction', $pat, $after + 60);	// même lot, retrouvé par le code
$m4 = mvt($PB, $WH, 12, 'B1', $pat, $pat, $after);		// produit entier absent
$m5 = mvt($PN, $WH, 6, '', $pat, $pat, $after);			// produit sans lots
$x1 = mvt($PA, $WH, -2, 'A1', '<a href="/custom/inventory/inventory.php?id='.$INV.'&action=view">'.$pat.'</a>', '', $after);	// régulation elle-même
$x2 = mvt($PA, $WH2, 4, 'A1', $pat, $pat, $after);		// autre entrepôt
$x3 = mvt($PA, $WH, 4, 'A1', $pat, $pat, $t0 - 86400);	// avant l'inventaire
$x4 = mvt($PA, $WH, 4, 'A1', 'Réception fournisseur', '', $after);	// autre libellé
$x5 = mvt($PA, $WH, 4, 'A9', 'Correction ANOMALIE '.strtolower($pat), '', dol_now() + 3600);	// plus tard, motif en minuscules

$db->query("UPDATE {$p}inventory SET status = 0 WHERE rowid = $INV");
$mgd = new MMIInventoryAtmMerge($db);
check('inventaire en brouillon (pas encore régularisé) : fusion refusée', $mgd->load($INV) < 0 && strpos($mgd->error, 'non régularisé') !== false, $mgd->error);
$db->query("UPDATE {$p}inventory SET status = 1 WHERE rowid = $INV");
$mg = new MMIInventoryAtmMerge($db);
check('chargement : entrepôt pris sur les lignes, pas sur l\'en-tête', $mg->load($INV) > 0 && $mg->warehouse === (int) $WH);
$all = array_map(function ($o) {
	return (int) $o->rowid;
}, $mg->findMovements($pat));
check('sans borne : la correction tardive au libellé en minuscules est retrouvée aussi (casse ignorée)', in_array($x5, $all, true));
$mv = $mg->findMovements($pat, dol_print_date(dol_now(), '%Y-%m-%d %H:%M:%S'));
$ids = array_map(function ($o) {
	return (int) $o->rowid;
}, $mv);
sort($ids);
$exp = array($m1, $m2, $m3, $m4, $m5);
sort($exp);
check('bornés par --until : les 5 corrections, ni la régulation, ni l\'autre entrepôt, ni l\'antérieur, ni l\'autre libellé, ni la tardive', $ids === $exp, implode(',', $ids));
$plan = $mg->plan($mv);
$act = array();
foreach ($plan as $e) {
	$act[(int) $e['movement']->rowid] = $e['action'].($e['parent'] ? '+produit' : '');
}
check('plan : A1 complété, A9 ajouté puis complété, B1 ajouté avec sa ligne produit, sans lots complété',
	$act[$m1] === 'complement' && $act[$m2] === 'ajout' && $act[$m3] === 'complement' && $act[$m4] === 'ajout+produit' && $act[$m5] === 'complement', json_encode($act));

$r = $mg->apply($plan);
check('fusion appliquée : 2 ajouts, 3 compléments, 1 ligne produit, 73 unités', is_array($r) && $r['inserted'] == 2 && $r['updated'] == 3 && $r['parents'] == 1 && (float) $r['qty'] == 73, json_encode($r));
$a1 = q1("SELECT qty_stock, qty_view, qty_regulated, fk_movement FROM {$p}inventorydet WHERE rowid = $LA1");
check('A1 : compté 7 + 47 = 54, écart −47 + 47 = 0, mouvement rattaché', (float) $a1->qty_view == 54 && (float) $a1->qty_regulated == 0 && (int) $a1->fk_movement === $m1);
$a9 = q1("SELECT COUNT(*) as n, SUM(qty_stock) as s, SUM(qty_view) as v, SUM(qty_regulated) as g, MAX(fk_movement) as fm, MAX(lot) as lot FROM {$p}inventorydet WHERE fk_inventory = $INV AND fk_product = $PA AND UPPER(TRIM(lot)) = 'A9'");
check('A9 (lot absent) : une seule ligne, théorique 0, compté = écart = 8, lot tel que saisi', $a9->n == 1 && (float) $a9->s == 0 && (float) $a9->v == 8 && (float) $a9->g == 8 && (int) $a9->fm === $m2 && $a9->lot === 'a9');
$b = q1("SELECT SUM(lot = '') as parents, SUM(lot = 'B1') as lots, SUM(qty_view) as v, MAX(fk_warehouse) as wh FROM {$p}inventorydet WHERE fk_inventory = $INV AND fk_product = $PB");
check('produit absent : ligne produit et ligne de lot créées, sur l\'entrepôt des lignes', $b->parents == 1 && $b->lots == 1 && (float) $b->v == 12 && (int) $b->wh === (int) $WH);
$n = q1("SELECT qty_view, qty_regulated FROM {$p}inventorydet WHERE rowid = $LN");
check('produit sans lots : compté 4 + 6 = 10, écart 0', (float) $n->qty_view == 10 && (float) $n->qty_regulated == 0);
$stockA = q1("SELECT reel FROM {$p}product_stock WHERE fk_product = $PA AND fk_entrepot = $WH");
check('stock non touché par la fusion (seuls les mouvements le font)', $stockA && (float) $stockA->reel == 47 + 5 + 3 - 2 + 4 + 4 + 4);

$mg2 = new MMIInventoryAtmMerge($db);
$mg2->load($INV);
check('rejouable : un second passage (même borne) ne trouve plus aucun mouvement', count($mg2->findMovements($pat, dol_print_date(dol_now(), '%Y-%m-%d %H:%M:%S'))) == 0);
$t = q1("SELECT COUNT(*) as n FROM {$p}mmiinventory_atm_merge WHERE fk_inventory = $INV");
check('suivi : les 5 mouvements notés, y compris le second sur la même ligne', $t && $t->n == 5);

$db->rollback();
echo "\n".($fails ? $fails.' ÉCHEC(S)' : 'TOUT EST VERT')."\n";
exit($fails ? 1 : 0);
