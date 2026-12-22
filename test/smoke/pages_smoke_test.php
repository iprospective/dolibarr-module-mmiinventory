<?php
/**
 * RM4112 — écrans des lots 1 et 2 rendus de bout en bout (liste, fiche, comptage et ses appels ajax,
 * import, contrôle avec recomptage et péremption, rapport et son PDF).
 *
 * Chaque écran est exécuté dans un processus à part, en CLI, avec un administrateur et les droits du
 * module injectés, sur des données de test créées dans une transaction jamais validée : à la fin du
 * processus, la connexion se ferme et MySQL annule tout. Rien n'est écrit sur disque (pas de dépôt
 * de fichier : l'analyse d'import est testée par test/integration, son affichage ici).
 *
 * Vérifie : aucune erreur, aucun avertissement PHP, et un repère attendu dans la page.
 *
 * Lancer : php7.4 htdocs/custom/mmiinventory/test/smoke/pages_smoke_test.php — NE PAS lancer en prod.
 */
if (php_sapi_name() !== 'cli') {
	exit(1);
}

$scenarios = array(
	// nom => array(page, état de l'inventaire, méthode, paramètres, repère attendu)
	'list' => array('list.php', 'comptage', 'GET', array(), 'INVMMI'),
	'card_create' => array('card.php', '', 'GET', array('action' => 'create'), 'name="fk_warehouse"'),
	'card' => array('card.php', 'comptage', 'GET', array('id' => '@id'), 'En comptage'),
	'card_start' => array('card.php', 'brouillon', 'POST', array('id' => '@id', 'action' => 'start', 'token' => 'tok'), 'En comptage'),
	'card_tocontrol' => array('card.php', 'comptage', 'POST', array('id' => '@id', 'action' => 'tocontrol', 'token' => 'tok'), 'En contrôle'),
	'card_badtoken' => array('card.php', 'comptage', 'POST', array('id' => '@id', 'action' => 'tocontrol', 'token' => 'faux'), 'En comptage'),
	'import_form' => array('import.php', 'comptage', 'GET', array('id' => '@id'), 'name="csvfile"'),
	'import_report' => array('@import_report', 'comptage', 'GET', array(), 'DDM obligatoire'),
	'control' => array('control.php', 'controle', 'GET', array('id' => '@id'), 'id="mmiinvregul"'),
	'control_conflits' => array('control.php', 'comptage', 'GET', array('id' => '@id', 'filter' => 'conflits'), 'value="fiche"'),
	'control_resolve' => array('control.php', 'comptage', 'POST', array('id' => '@id', 'action' => 'resolve', 'lineid' => '@conflict', 'mode' => 'fiche', 'token' => 'tok'), 'Compté'),
	'control_regul' => array('control.php', 'controle_resolu', 'POST', array('id' => '@id', 'action' => 'regul', 'auto' => '1', 'token' => 'tok'), 'Régularisé'),
	'report' => array('report.php', 'regularise', 'GET', array('id' => '@id'), 'Stock du lot'),
	'report_export' => array('report.php', 'regularise', 'GET', array('id' => '@id', 'action' => 'export'), 'valeur_ecart'),
	'setup' => array('admin/setup.php', '', 'GET', array(), 'MMIINVENTORY_BLIND_DEFAULT'),
	// Lot 2 : écran de comptage et appels ajax
	'count' => array('count.php', 'comptage', 'GET', array('id' => '@id'), 'id="mmiinv-q"'),
	'count_readonly' => array('count.php', 'regularise', 'GET', array('id' => '@id'), 'id="mmiinv-readonly"'),
	'ajax_search' => array('ajax/counting.php', 'comptage', 'GET', array('id' => '@id', 'action' => 'search', 'q' => '@ref'), '"exact":1'),
	'ajax_product' => array('ajax/counting.php', 'comptage', 'GET', array('id' => '@id', 'action' => 'product', 'fk_product' => '@pid'), '"batch":"S1"'),
	'ajax_save' => array('ajax/counting.php', 'comptage', 'POST', array('id' => '@id', 'action' => 'save', 'fk_product' => '@pid', 'batch' => 's2', 'qty' => '3', 'token' => 'tok'), '"status":"ok"'),
	'ajax_save_badtoken' => array('ajax/counting.php', 'comptage', 'POST', array('id' => '@id', 'action' => 'save', 'fk_product' => '@pid', 'batch' => 'S2', 'qty' => '3', 'token' => 'faux'), 'Jeton de s'),
	// Contrôle : recomptage, péremption ; rapport PDF
	'control_peremption' => array('control.php', 'comptage', 'GET', array('id' => '@id', 'filter' => 'peremption'), 'tabsElem'),
	'control_recount_form' => array('control.php', 'comptage', 'GET', array('id' => '@id'), 'value="recount"'),
	'control_recount' => array('control.php', 'comptage', 'POST', array('id' => '@id', 'action' => 'recount', 'lineid' => '@line', 'motif' => 'smoke', 'token' => 'tok'), 'recompter'),
	'count_control' => array('count.php', 'controle', 'GET', array('id' => '@id'), 'id="mmiinv-recount-only"'),
	'report_pdf' => array('report.php', 'regularise', 'GET', array('id' => '@id', 'action' => 'pdf'), '%PDF-'),
	// Feuilles de comptage
	'import_sheets' => array('import.php', 'comptage', 'GET', array('id' => '@id'), 'name="sheet_label"'),
	'sheet_download' => array('import.php', 'comptage', 'GET', array('id' => '@id', 'action' => 'sheet', 'num' => '@sheet'), 'feuille;ligne;ref'),
	// Lignes et historique
	'lines' => array('lines.php', 'comptage', 'GET', array('id' => '@id'), 'id="mmiinv-lines"'),
	'lines_filter' => array('lines.php', 'comptage', 'GET', array('id' => '@id', 'q' => 'S1', 'state' => 'compte'), 'S1'),
	'lines_draft' => array('lines.php', 'brouillon', 'GET', array('id' => '@id'), 'class="warning"'),
	// RM4112 (22/12/2026) : lots sans stock repliés, attendus non trouvés
	'lines_all' => array('lines.php', 'comptage', 'GET', array('id' => '@id', 'all' => '1'), 'name="all" value="1" checked'),
	'control_manquants' => array('control.php', 'comptage', 'GET', array('id' => '@id', 'filter' => 'manquants'), 'filter=manquants'),
	'count_fold' => array('count.php', 'comptage', 'GET', array('id' => '@id'), 'mmiinv-showother'),
	'history' => array('history.php', 'comptage', 'GET', array('id' => '@id'), 'id="mmiinv-history"'),
	'history_filter' => array('history.php', 'comptage', 'GET', array('id' => '@id', 'source' => 'import', 'cancelled' => '0'), 'smoke.csv'),
	'card_seelines' => array('card.php', 'comptage', 'GET', array('id' => '@id'), '/mmiinventory/lines.php'),
	'ajax_newlot_noddm' => array('ajax/counting.php', 'comptage', 'POST', array('id' => '@id', 'action' => 'save', 'fk_product' => '@pid', 'batch' => 'NEUF9', 'qty' => '1', 'token' => 'tok'), 'DDM obligatoire'),
);

if (empty($argv[1])) {
	// Pilote : un processus par écran.
	$fails = 0;
	foreach ($scenarios as $name => $s) {
		$out = array();
		exec('php7.4 '.escapeshellarg(__FILE__).' '.escapeshellarg($name).' 2>&1', $out, $code);
		$txt = implode("\n", $out);
		$errors = array();
		if (preg_match_all('/(PHP )?((Fatal error|Parse error|Warning|Notice|Deprecated):|Uncaught )[^\n]*/', $txt, $m)) {
			$errors = array_unique($m[0]);
		}
		if (strpos($txt, 'SMOKE-FIXTURE-KO') !== false) {
			$errors[] = 'données de test : '.substr($txt, strpos($txt, 'SMOKE-FIXTURE-KO'), 200);
		}
		$found = strpos($txt, $s[4]) !== false;
		$ok = !count($errors) && $found;
		echo ($ok ? 'ok   ' : 'FAIL ').$name.' ('.$s[0].')'.($ok ? '' : ' — '.($found ? '' : 'repère « '.$s[4].' » absent ; ').implode(' | ', array_slice($errors, 0, 3)))."\n";
		if (!$ok) {
			$fails++;
			if (getenv('SMOKE_DEBUG')) {
				echo substr(strip_tags($txt), 0, 3000)."\n";
			}
		}
	}
	echo "\n".($fails ? $fails.' ÉCHEC(S)' : 'TOUT EST VERT')."\n";
	exit($fails ? 1 : 0);
}

// ── Processus d'un écran ─────────────────────────────────────────────────────
$name = $argv[1];
$s = $scenarios[$name];
error_reporting(E_ALL & ~E_DEPRECATED & ~E_STRICT);
ini_set('display_errors', '1');
define('NOLOGIN', 1);
define('NOCSRFCHECK', 1);
define('NOSESSION', 1);
$moduleDir = realpath(__DIR__.'/../..');
$racine = realpath($moduleDir.'/../..');
$page = $s[0][0] === '@' ? '' : $moduleDir.'/'.$s[0];
$_SERVER['DOCUMENT_ROOT'] = $racine;
$_SERVER['SCRIPT_FILENAME'] = $page ? $page : $moduleDir.'/list.php';
$_SERVER['PHP_SELF'] = '/custom/mmiinventory/'.($page ? $s[0] : 'list.php');
$_SERVER['REQUEST_URI'] = $_SERVER['PHP_SELF'];
$_SERVER['REQUEST_METHOD'] = $s[2];
$_SERVER['SERVER_NAME'] = 'localhost';
$_SESSION = array('token' => 'tok', 'newtoken' => 'tok');
chdir($page ? dirname($page) : $moduleDir);
require_once $racine.'/master.inc.php';
require_once DOL_DOCUMENT_ROOT.'/product/class/product.class.php';
require_once DOL_DOCUMENT_ROOT.'/product/stock/class/entrepot.class.php';
require_once DOL_DOCUMENT_ROOT.'/product/stock/class/mouvementstock.class.php';
require_once $moduleDir.'/class/mmiinventory_import.class.php';
require_once $moduleDir.'/class/mmiinventory_regul.class.php';

global $db, $conf, $user;
$conf->global->MAIN_DISABLE_ALL_MAILS = 1;
$conf->global->MMIPRESTASYNC_SYNC = 0;
$conf->global->MMIPRODUCT_STOCK_NEGATIVE_ALERT = 0;
$conf->modules['mmiinventory'] = 'mmiinventory';
$conf->mmiinventory = new stdClass();
$conf->mmiinventory->enabled = 1;
$user = new User($db);
$o = $db->fetch_object($db->query('SELECT rowid FROM '.MAIN_DB_PREFIX.'user WHERE admin=1 AND statut=1 ORDER BY rowid LIMIT 1'));
$user->fetch($o->rowid);
$user->getrights();
$user->rights->mmiinventory = new stdClass();
foreach (array('read', 'count', 'control', 'regulate', 'admin') as $r) {
	$user->rights->mmiinventory->$r = 1;
}

// Transaction jamais validée : annulée à la fermeture de la connexion.
$db->begin();
$params = $s[3];
if ($s[1] !== '') {
	$sx = substr(md5(uniqid('', true)), 0, 6);
	$wh = new Entrepot($db);
	$wh->ref = 'SMK'.$sx;
	$wh->label = $wh->ref;
	$wh->statut = 1;
	$whid = $wh->create($user);
	$p = new Product($db);
	$p->ref = 'SMKP'.$sx;
	$p->label = 'Smoke RM4112';
	$p->type = 0; $p->status = 1; $p->status_buy = 1; $p->status_batch = 1;
	$pid = $p->create($user);
	$m = new MouvementStock($db);
	$m->_create($user, $pid, $whid, 10, 0, 0, 'smoke', '', dol_now() - 3600, '', dol_mktime(0, 0, 0, 3, 31, 2027, 'tzserver'), 'S1');
	$m = new MouvementStock($db);
	$m->_create($user, $pid, $whid, 4, 0, 0, 'smoke', '', dol_now() - 3600, '', dol_mktime(0, 0, 0, 6, 30, 2027, 'tzserver'), 'S2');
	$inv = new MMIInventory($db);
	$invid = $inv->create($user, 'Smoke RM4112', $whid, array('uncounted_mode' => 'zero'));
	if (!($whid > 0 && $pid > 0 && $invid > 0)) {
		echo 'SMOKE-FIXTURE-KO '.$wh->error.' '.$p->error.' '.$inv->error."\n";
	}
	$conflict = 0;
	if ($s[1] !== 'brouillon') {
		$inv->start($user);
		$imp = new MMIInventoryImport($inv);
		$rows = $imp->parseCsv("ref;lot;ddm;qte\n".$p->ref.";s1;;9\n".$p->ref.";S2;15/06/2027;4\n".$p->ref.";NEWX;03/2027;2\n".$p->ref.";NOPE;;1\n");
		$entries = $imp->analyse($rows);
		if ($imp->apply($user, $entries, 'smoke.csv') <= 0) {
			echo 'SMOKE-FIXTURE-KO import '.$imp->error."\n";
		}
		$c = $inv->getLines(array('state' => 'conflit_ddm'));
		$conflict = count($c) ? $c[0]->id : 0;
		if (in_array($s[1], array('controle_resolu', 'regularise', 'controle'), true)) {
			$inv->resolveConflict($user, $conflict, 'fiche');
			$inv->setState($user, MMIInventory::STATE_CONTROL);
		}
		if ($s[1] === 'regularise') {
			$rg = new MMIInventoryRegul($inv);
			$rg->runBatch($user, 50);
		}
	}
	foreach ($params as $k => $v) {
		if ($v === '@id') {
			$params[$k] = $invid;
		} elseif ($v === '@conflict') {
			$params[$k] = $conflict;
		} elseif ($v === '@line') {
			$ll = $inv->getLines(array('state' => 'compte'));
			$params[$k] = count($ll) ? $ll[0]->id : 0;
		} elseif ($v === '@sheet') {
			require_once $moduleDir.'/class/mmiinventory_sheet.class.php';
			$shs = new MMIInventorySheet($inv);
			$params[$k] = $shs->create($user, 'Smoke', array());
		} elseif ($v === '@pid') {
			$params[$k] = $pid;
		} elseif ($v === '@ref') {
			$params[$k] = $p->ref;
		}
	}
}
if ($s[2] === 'POST') {
	$_POST = $params;
} else {
	$_GET = $params;
}

if ($s[0] === '@import_report') {
	require_once $moduleDir.'/env.inc.php';
	require_once $moduleDir.'/main_load.inc.php';
	require_once $moduleDir.'/lib/mmiinventory.lib.php';
	$imp = new MMIInventoryImport($inv);
	$rows = $imp->parseCsv("ref;lot;ddm;qte\n".$p->ref.";S1;;1\n".$p->ref.";INCONNU;;1\nNIMPORTE;L;;1\n");
	mmiinventory_print_import_report($inv, $imp->analyse($rows));
	exit(0);
}
include $page;
