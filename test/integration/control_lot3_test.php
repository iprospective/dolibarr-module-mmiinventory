<?php
/**
 * RM4112 — mmiinventory, compléments du contrôle (chapitre 53 § 4, 5.3 et 7) sur la base de dev, dans
 * une transaction ANNULÉE.
 *
 * Ce qui est protégé :
 *   · remise à recompter : saisies annulées et tracées, ligne exclue de la régularisation, signalée
 *     par les contrôles de fin ; en contrôle, seule une ligne à recompter accepte une saisie ;
 *   · alertes de péremption à l'instant de référence (proche, dépassée, périmé) ;
 *   · PDF de synthèse : un vrai PDF, avec contrôles, totaux, péremption et écarts.
 *
 * Lancer : php7.4 htdocs/custom/mmiinventory/test/integration/control_lot3_test.php — NE PAS lancer en prod.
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
$conf->global->MMIPRODUCTDLUO_ANTIGASPI = 2;
$conf->global->MMIPRODUCTDLUO_PERIME = 59;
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
$wh->ref = 'RM4112K'.$sx;
$wh->label = $wh->ref;
$wh->statut = 1;
$whid = $wh->create($user);
$p = new Product($db);
$p->ref = 'RM4112KA'.$sx;
$p->label = 'Contrôle RM4112';
$p->type = 0; $p->status = 1; $p->status_buy = 1; $p->status_batch = 1;
$pid = $p->create($user);
check('données : entrepôt et produit', $whid > 0 && $pid > 0);
function mvt($pid, $whid, $qty, $batch, $ddmTs)
{
	global $db, $user;
	$m = new MouvementStock($db);
	return $m->_create($user, $pid, $whid, $qty, 0, 10, 'Test RM4112 contrôle', '', dol_now() - 7200, '', $ddmTs, $batch);
}
$today = dol_mktime(0, 0, 0, (int) date('n'), (int) date('j'), (int) date('Y'), 'tzserver');
mvt($pid, $whid, 10, 'LOIN', $today + 200 * 86400);
mvt($pid, $whid, 3, 'PROCHE', $today + 1 * 86400);
mvt($pid, $whid, 2, 'DEPASSE', $today - 10 * 86400);
mvt($pid, $whid, 1, 'PERIME', $today - 80 * 86400);

$inv = new MMIInventory($db);
$invid = $inv->create($user, 'Contrôle RM4112', $whid, array('uncounted_mode' => 'zero'));
$inv->start($user);
$inv->fetch($invid);
$cnt = new MMIInventoryCounting($inv);
$ids = array();
foreach ($inv->getLines() as $l) {
	$ids[$l->batch] = (int) $l->id;
}
check('photo : 4 lots', count($ids) == 4, implode(',', array_keys($ids)));
foreach (array('LOIN' => 10, 'PROCHE' => 3, 'DEPASSE' => 2, 'PERIME' => 1) as $b => $q) {
	$cnt->save($user, array('lineid' => $ids[$b], 'qty' => (string) $q));
}

// ── Péremption ───────────────────────────────────────────────────────────────
$alerts = array();
foreach ($inv->computeLines($inv->getLines()) as $l) {
	$alerts[$l->batch] = $l->ddm_alert;
}
check('DDM lointaine : pas d\'alerte', $alerts['LOIN'] === '');
check('DDM dans le seuil antigaspi : proche', $alerts['PROCHE'] === 'proche', $alerts['PROCHE']);
check('DDM passée de 10 jours : dépassée', $alerts['DEPASSE'] === 'depassee', $alerts['DEPASSE']);
check('DDM passée de 80 jours : périmé', $alerts['PERIME'] === 'perime', $alerts['PERIME']);

// ── Recomptage en comptage ───────────────────────────────────────────────────
$r = $inv->requestRecount($user, $ids['LOIN'], 'étiquette illisible');
$l = $inv->getLine($ids['LOIN']);
$active = q1('SELECT COUNT(*) as n FROM '.MAIN_DB_PREFIX.'mmiinventory_count WHERE fk_inventorydet = '.$ids['LOIN'].' AND cancelled = 0')->n;
$all = q1('SELECT COUNT(*) as n FROM '.MAIN_DB_PREFIX.'mmiinventory_count WHERE fk_inventorydet = '.$ids['LOIN'])->n;
check('remise à recompter : ligne « à recompter », non comptée', $r > 0 && $l->state === 'a_recompter' && $l->qty_counted === null, $l->state);
check('… saisies annulées mais tracées', $active == 0 && $all == 1);
check('… motif et auteur notés', strpos((string) $l->error, 'étiquette illisible') !== false && strpos((string) $l->error, $user->login) !== false);
$rg = new MMIInventoryRegul($inv);
check('… exclue de la régularisation (bloquée, pas mise à zéro)', !in_array($ids['LOIN'], $rg->pendingLineIds(false), true) && $rg->preview()['blocked'] >= 1);

// ── En contrôle : seule la ligne à recompter accepte une saisie ──────────────
$inv->setState($user, MMIInventory::STATE_CONTROL);
$r = $cnt->save($user, array('lineid' => $ids['PROCHE'], 'qty' => '1'));
check('en contrôle : saisie refusée sur une ligne ordinaire', $r['status'] === 'erreur');
$v = $cnt->productView($pid);
$canCount = array();
foreach ($v['rows'] as $row) {
	$canCount[$row['batch']] = $row['can_count'];
}
check('en contrôle : l\'écran n\'ouvre la saisie que sur la ligne à recompter', $canCount['LOIN'] === true && $canCount['PROCHE'] === false);
$r = $cnt->save($user, array('lineid' => $ids['LOIN'], 'qty' => '9'));
$l = $inv->getLine($ids['LOIN']);
check('en contrôle : recomptage saisi, la ligne redevient « compté » (9)', $r['status'] === 'ok' && $l->state === 'compte' && (float) $l->qty_counted == 9, $r['message']);
$r = $cnt->save($user, array('lineid' => $ids['LOIN'], 'qty' => '1'));
check('en contrôle : une fois recomptée, la ligne n\'accepte plus de saisie', $r['status'] === 'erreur');

// ── Recomptage oublié : contrôles de fin ─────────────────────────────────────
$inv->requestRecount($user, $ids['PROCHE']);
$res = $rg->runBatch($user, 50);
$l = $inv->getLine($ids['PROCHE']);
$pending = null;
foreach ($rg->finalChecks() as $c) {
	if ($c['code'] === 'nothing_pending') {
		$pending = $c;
	}
}
$inv->fetch($invid);
check('régularisation : la ligne à recompter n\'est pas régularisée', is_array($res) && $l->state === 'a_recompter');
check('… et l\'inventaire n\'est PAS clôturé tant qu\'elle reste à recompter', empty($res['finished']) && $inv->state === MMIInventory::STATE_CONTROL, $inv->state);
check('contrôles de fin : la ligne à recompter est signalée', $pending && !$pending['ok'] && strpos(implode(' ', $pending['details']), 'PROCHE') !== false);
$cnt->save($user, array('lineid' => $ids['PROCHE'], 'qty' => '3'));
$res = $rg->runBatch($user, 50);
$inv->fetch($invid);
check('recomptée puis régularisée : inventaire terminé', is_array($res) && $res['finished'] && $inv->state === MMIInventory::STATE_DONE, $inv->state);
$r = $inv->requestRecount($user, $ids['PROCHE']);
check('ligne régularisée : recomptage refusé', $r < 0);

// ── PDF de synthèse ──────────────────────────────────────────────────────────
$html = MMIInventoryPdf::html($inv, $rg);
check('synthèse : contrôles de fin, totaux, péremption et écarts', strpos($html, 'Contrôles de fin') !== false && strpos($html, 'Totaux') !== false
	&& strpos($html, 'Périmé (hors vente)') !== false && strpos($html, 'Plus gros écarts') !== false && strpos($html, 'LOIN') !== false);
$pdf = MMIInventoryPdf::build($inv, $rg);
check('synthèse : un vrai PDF', substr($pdf, 0, 5) === '%PDF-' && strlen($pdf) > 3000, strlen($pdf).' octets');

$db->rollback();
echo "\n".($fails ? $fails.' ÉCHEC(S)' : 'TOUT EST VERT')."\n";
exit($fails ? 1 : 0);
