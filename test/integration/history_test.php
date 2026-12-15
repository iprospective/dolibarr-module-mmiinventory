<?php
/**
 * RM4112 — mmiinventory, lignes et historique des saisies sur la base de dev, dans une transaction ANNULÉE.
 *
 * Ce qui est protégé :
 *   · chaque saisie est retrouvée dans l'historique : qui, quand, d'où (écran, feuille, import), annulée
 *     par qui et quand ;
 *   · filtres de l'historique (personne, origine, ligne, texte, actives / annulées) ;
 *   · récapitulatif par personne et comptages par ligne (nombre de fois, compteurs) ;
 *   · la date de création de l'inventaire est renseignée dans la table du cœur.
 *
 * Lancer : php7.4 htdocs/custom/mmiinventory/test/integration/history_test.php — NE PAS lancer en prod.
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

$conf->global->MAIN_DISABLE_ALL_MAILS = 1;
$conf->global->MMIPRESTASYNC_SYNC = 0;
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
$user2 = new User($db);
$o = q1('SELECT rowid FROM '.MAIN_DB_PREFIX.'user WHERE statut=1 AND rowid <> '.((int) $user->id).' ORDER BY rowid LIMIT 1');
$user2->fetch($o->rowid);
check('données : deux utilisateurs distincts', $user2->id > 0 && $user2->id != $user->id);

$db->begin();
$sx = dol_print_date(dol_now(), '%H%M%S');
$wh = new Entrepot($db);
$wh->ref = 'RM4112H'.$sx;
$wh->label = $wh->ref;
$wh->statut = 1;
$whid = $wh->create($user);
$p = new Product($db);
$p->ref = 'RM4112HA'.$sx;
$p->label = 'Historique RM4112';
$p->type = 0; $p->status = 1; $p->status_buy = 1; $p->status_batch = 1;
$pid = $p->create($user);
foreach (array('H1' => '2027-03-31', 'H2' => '2027-06-30') as $b => $d) {
	$m = new MouvementStock($db);
	$m->_create($user, $pid, $whid, 10, 0, 0, 'Test RM4112 historique', '', dol_now() - 7200, '', dol_mktime(0, 0, 0, (int) substr($d, 5, 2), (int) substr($d, 8, 2), (int) substr($d, 0, 4), 'tzserver'), $b);
}
$inv = new MMIInventory($db);
$invid = $inv->create($user, 'Historique RM4112', $whid, array('uncounted_mode' => 'zero'));
$inv->start($user);
$inv->fetch($invid);
$core = q1('SELECT date_creation FROM '.MAIN_DB_PREFIX.'inventory WHERE rowid = '.((int) $invid));
check('date de création renseignée dans la table du cœur', $core && !empty($core->date_creation));
$H1 = $inv->findLine($pid, 'H1');
$H2 = $inv->findLine($pid, 'H2');

// Saisies : écran (deux personnes), feuille, import libre ; une annulation.
$c1 = $inv->addCount($user, $H1, 4, '2027-03-31', dol_now(), 'ecran');
$c2 = $inv->addCount($user2, $H1, 5, '2027-03-31', dol_now(), 'scan');
$inv->cancelCount($user2, $c1);
$sh = new MMIInventorySheet($inv);
$num = $sh->create($user, 'Rayon H', array('filter_text' => $p->ref));
$sheet = $sh->fetch($num);
$imp = new MMIInventoryImport($inv);
$imp->apply($user2, $imp->analyse($imp->parseCsv("feuille;ligne;ref;lot;ddm;qte\n".$sheet->code.";".$H2.";".$p->ref.";H2;30/06/2027;9\n")), 'x');
$imp = new MMIInventoryImport($inv);
$imp->apply($user, $imp->analyse($imp->parseCsv("ref;lot;ddm;qte\n".$p->ref.";H2;30/06/2027;1\n")), 'libre.csv');

// ── Historique ───────────────────────────────────────────────────────────────
$all = $inv->getHistory();
check('historique : 4 saisies, la plus récente d\'abord', count($all) == 4 && $all[0]->source === 'import' && strpos($all[0]->import_ref, 'libre.csv') === 0, count($all).' '.$all[0]->import_ref);
$labels = array_map(function ($r) {
	return $r->origin_label;
}, $all);
check('origines lisibles : écran, scan, feuille F01 (ligne n), import du fichier', in_array('Écran', $labels, true) && in_array('Écran (scan)', $labels, true)
	&& count(preg_grep('/^Feuille F01 \(ligne \d+\)$/', $labels)) == 1 && count(preg_grep('/^Import libre\.csv:/', $labels)) == 1, implode(' | ', $labels));
$cancelled = $inv->getHistory(array('cancelled' => '1'));
check('annulée : retrouvée, avec qui l\'a annulée', count($cancelled) == 1 && (int) $cancelled[0]->rowid === (int) $c1 && $cancelled[0]->cancel_login === $user2->login && !empty($cancelled[0]->date_cancel));
check('filtre par personne', count($inv->getHistory(array('user' => $user2->id))) == 2);
check('filtre par origine : écran (écran + scan)', count($inv->getHistory(array('source' => 'ecran'))) == 2);
check('filtre par origine : feuilles', count($inv->getHistory(array('source' => 'feuille'))) == 1);
check('filtre par origine : import libre', count($inv->getHistory(array('source' => 'import'))) == 1);
check('filtre par ligne', count($inv->getHistory(array('lineid' => $H2))) == 2);
check('filtre texte (lot)', count($inv->getHistory(array('q' => 'H1'))) == 2);
check('filtre actives', count($inv->getHistory(array('cancelled' => '0'))) == 3);

// ── Par personne, par ligne ──────────────────────────────────────────────────
$by = array();
foreach ($inv->historyByUser() as $u) {
	$by[$u->login] = $u;
}
check('par personne : ' . $user->login . ' 2 actives + 1 annulée, ' . $user2->login . ' 2 actives', (int) $by[$user->login]->active == 2 && (int) $by[$user->login]->cancelled == 1 && (int) $by[$user2->login]->active == 2 && (int) $by[$user2->login]->cancelled == 0);
check('par personne : quantité des saisies actives', (float) $by[$user2->login]->qty == 14 && (float) $by[$user->login]->qty == 1);
$cs = $inv->lineCountStats();
check('par ligne : H1 comptée 1 fois (+1 annulée), H2 comptée 2 fois', $cs[$H1]['active'] == 1 && $cs[$H1]['cancelled'] == 1 && $cs[$H2]['active'] == 2);
check('par ligne : compteurs nommés', strpos($cs[$H2]['users'], $user->login) !== false && strpos($cs[$H2]['users'], $user2->login) !== false);

$db->rollback();
echo "\n".($fails ? $fails.' ÉCHEC(S)' : 'TOUT EST VERT')."\n";
exit($fails ? 1 : 0);
