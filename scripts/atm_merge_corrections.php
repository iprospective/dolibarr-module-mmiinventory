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
 * Fusionne dans un inventaire du module ATM « inventory » les corrections de stock faites après sa
 * régulation (lots absents de l'inventaire, ajoutés par « Corriger le stock » avec le titre de
 * l'inventaire en libellé ou en code). Voir class/mmiinventory_atmmerge.class.php.
 *
 * Passage à blanc par défaut : rien n'est écrit sans --apply. Rejouable : un mouvement déjà rattaché
 * n'est jamais repris.
 *
 *   php7.4 scripts/atm_merge_corrections.php --inventory=<id> --pattern="INVENTAIRE 01-2027" [--apply] [--csv=fichier]
 *        [--until="AAAA-MM-JJ HH:MM:SS"] [--since="AAAA-MM-JJ HH:MM:SS"]
 *
 * Le motif est cherché sans tenir compte de la casse. Si les libellés ont été saisis librement (« INVENTAIRE
 * AB1063 »…), prendre un motif court (« INVENTAIRE ») et borner la période par --until.
 *
 * Faire un instantané de la base avant --apply en prod.
 */
if (php_sapi_name() !== 'cli') {
	exit(1);
}
$opt = getopt('', array('inventory:', 'pattern:', 'apply', 'csv:', 'until:', 'since:'));
if (empty($opt['inventory']) || empty($opt['pattern'])) {
	fwrite(STDERR, "Usage : php7.4 scripts/atm_merge_corrections.php --inventory=<id> --pattern=\"<titre>\" [--apply] [--csv=fichier]\n");
	exit(2);
}
define('NOREQUIREMENU', 1);
define('NOREQUIREHTML', 1);
define('NOCSRFCHECK', 1);
$racine = realpath(__DIR__.'/../../..');
$_SERVER['DOCUMENT_ROOT'] = $racine;
chdir($racine);
require_once $racine.'/master.inc.php';
require_once __DIR__.'/../class/mmiinventory_atmmerge.class.php';
global $db;

if (!MMIInventoryAtmMerge::available($db)) {
	fwrite(STDERR, "Tables d'inventaire sans les colonnes du module ATM : rien à faire.\n");
	exit(1);
}
if (!MMIInventoryAtmMerge::ensureTable($db)) {
	fwrite(STDERR, 'Table de suivi des fusions impossible à créer : '.$db->lasterror()."\n");
	exit(1);
}
$merge = new MMIInventoryAtmMerge($db);
if ($merge->load((int) $opt['inventory']) < 0) {
	fwrite(STDERR, $merge->error."\n");
	exit(1);
}
$inv = $merge->inventory;
$apply = isset($opt['apply']);
echo ($apply ? 'FUSION' : 'PASSAGE À BLANC (rien n\'est écrit ; --apply pour fusionner)')."\n";
echo 'Inventaire '.$inv->rowid.' « '.$inv->title.' », entrepôt des lignes '.$merge->warehouse.', créé le '.$inv->date_cre."\n";
echo 'Motif cherché dans le libellé ou le code des mouvements : « '.$opt['pattern']." »"
	.(!empty($opt['since']) ? ', depuis le '.$opt['since'] : '').(!empty($opt['until']) ? ', jusqu\'au '.$opt['until'] : '')."\n\n";

$plan = $merge->plan($merge->findMovements($opt['pattern'], isset($opt['until']) ? $opt['until'] : null, isset($opt['since']) ? $opt['since'] : null));
if (!count($plan)) {
	echo "Aucun mouvement à fusionner (déjà fusionnés, ou motif sans correspondance).\n";
	exit(0);
}
$rows = array(array('mouvement', 'date', 'produit', 'lot', 'quantite', 'action', 'ligne_produit_creee', 'libelle'));
$qty = 0.0;
$n = array(MMIInventoryAtmMerge::INSERT => 0, MMIInventoryAtmMerge::UPDATE => 0);
foreach ($plan as $e) {
	$m = $e['movement'];
	$rows[] = array($m->rowid, $m->datem, $m->ref, $m->batch, $m->value, $e['action'], $e['parent'] ? 'oui' : '', strip_tags((string) $m->label));
	printf("%-8s %-19s %-12s %-12s %8s  %-10s %s\n", $m->rowid, $m->datem, $m->ref, $m->batch, $m->value, $e['action'], $e['parent'] ? '+ ligne produit' : '');
	$qty += (float) $m->value;
	$n[$e['action']]++;
}
printf("\n%d mouvement(s), %s unité(s) : %d lot(s) ajouté(s) à l'inventaire, %d ligne(s) complétée(s).\n", count($plan), $qty, $n[MMIInventoryAtmMerge::INSERT], $n[MMIInventoryAtmMerge::UPDATE]);
if (!empty($opt['csv'])) {
	$fh = fopen($opt['csv'], 'w');
	foreach ($rows as $r) {
		fputcsv($fh, $r, ';');
	}
	fclose($fh);
	echo 'Compte rendu : '.$opt['csv']."\n";
}
if ($apply) {
	$r = $merge->apply($plan);
	if (!is_array($r)) {
		fwrite(STDERR, 'ÉCHEC, rien n\'a été écrit : '.$merge->error."\n");
		exit(1);
	}
	printf("Fusionné : %d ligne(s) ajoutée(s), %d complétée(s), %d ligne(s) produit créée(s), %s unité(s).\n", $r['inserted'], $r['updated'], $r['parents'], $r['qty']);
}
