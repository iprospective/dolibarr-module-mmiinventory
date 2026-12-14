<?php
/**
 * RM4112 — règles pures de mmiinventory (sans base, sans Dolibarr).
 *
 * Ce qui est protégé :
 *   · DDM au jour (JJ/MM/AAAA) ou au mois (MM/AAAA), le mois valant son dernier jour (D065),
 *     années bissextiles comprises ; refus des dates impossibles, jamais de date inventée ;
 *   · normalisation du numéro de lot (espaces de bord, casse) et détection des lots proches ;
 *   · quantités saisies au format français, refus du négatif ;
 *   · formule d'écart : une vente entre la photo et le comptage n'est pas retirée deux fois (D064) ;
 *   · conflit de DDM, DDM absente ;
 *   · lecture des en-têtes CSV ;
 *   · alerte de péremption (proche, dépassée, périmé) sur les paliers de mmiproductdluo.
 *
 * Lancer : php7.4 test/unit/rules_test.php (depuis n'importe où).
 */
if (php_sapi_name() !== 'cli') {
	exit(1);
}
require_once __DIR__.'/../../class/mmiinventory_rules.class.php';

$fails = 0;
function check($label, $cond, $detail = '')
{
	global $fails;
	echo ($cond ? 'ok   ' : 'FAIL ').$label.(!$cond && $detail !== '' ? ' — '.$detail : '')."\n";
	if (!$cond) {
		$fails++;
	}
}
function ddm($v)
{
	$r = MMIInventoryRules::parseDdm($v);
	return $r['error'] !== '' ? 'ERR' : $r['date'];
}

// ── DDM (D065) ───────────────────────────────────────────────────────────────
check('DDM au jour JJ/MM/AAAA', ddm('15/03/2027') === '2027-03-15', ddm('15/03/2027'));
check('DDM au jour J/M/AAAA', ddm('5/3/2027') === '2027-03-05');
check('DDM au jour, séparateur tiret ou point', ddm('05-03-2027') === '2027-03-05' && ddm('05.03.2027') === '2027-03-05');
check('DDM au jour, année sur deux chiffres', ddm('05/03/27') === '2027-03-05');
check('DDM ISO (export tableur)', ddm('2027-03-05') === '2027-03-05');
check('DDM au mois MM/AAAA = dernier jour du mois', ddm('03/2027') === '2027-03-31', ddm('03/2027'));
check('DDM au mois : avril = 30', ddm('04/2027') === '2027-04-30');
check('DDM au mois : février non bissextile = 28', ddm('02/2027') === '2027-02-28', ddm('02/2027'));
check('DDM au mois : février bissextile = 29', ddm('02/2028') === '2028-02-29', ddm('02/2028'));
check('DDM au mois : 2100 non bissextile', ddm('2/2100') === '2100-02-28');
check('DDM au mois : M/AAAA', ddm('9/2027') === '2027-09-30');
check('DDM au mois ISO AAAA-MM', ddm('2027-12') === '2027-12-31');
check('DDM vide : pas d\'erreur, pas de date', ddm('') === '' && ddm('  ') === '');
$r = MMIInventoryRules::parseDdm('03/2027');
check('précision « mois » signalée', $r['precision'] === 'month');
check('DDM impossible 31/02 refusée', ddm('31/02/2027') === 'ERR');
check('mois 13 refusé', ddm('13/2027') === 'ERR');
check('texte refusé', ddm('mars 2027') === 'ERR');
check('jour sans année refusé', ddm('15/03') === 'ERR');

// ── Date-heure de comptage ───────────────────────────────────────────────────
$d = MMIInventoryRules::parseDateTime('04/01/2027 10:30');
check('date de comptage JJ/MM/AAAA HH:MM', $d['datetime'] === '2027-01-04 10:30:00', $d['datetime'].$d['error']);
$d = MMIInventoryRules::parseDateTime('2027-01-04 10:30:15');
check('date de comptage ISO avec secondes', $d['datetime'] === '2027-01-04 10:30:15');
$d = MMIInventoryRules::parseDateTime('04/01/2027');
check('date de comptage sans heure = minuit', $d['datetime'] === '2027-01-04 00:00:00');
$d = MMIInventoryRules::parseDateTime('04/01/2027 25:00');
check('heure impossible refusée', $d['error'] !== '');

// ── Lots ─────────────────────────────────────────────────────────────────────
check('lot : espaces de bord retirés, majuscules', MMIInventoryRules::normalizeBatch("  ab12c \xc2\xa0") === 'AB12C');
check('lot : espaces intérieurs gardés', MMIInventoryRules::normalizeBatch(' L 12 ') === 'L 12');
check('lot : accents mis en majuscules', MMIInventoryRules::normalizeBatch('lé1') === 'LÉ1');
check('clé : séparateurs et zéros de tête ignorés', MMIInventoryRules::batchKey('L-0123/04') === MMIInventoryRules::batchKey('l1234'), MMIInventoryRules::batchKey('L-0123/04').' / '.MMIInventoryRules::batchKey('l1234'));
check('clé : « 00123 » ~ « 123 »', MMIInventoryRules::batchKey('00123') === MMIInventoryRules::batchKey('123'));
check('clé : « 1230 » ≠ « 123 » (zéro final significatif)', MMIInventoryRules::batchKey('1230') !== MMIInventoryRules::batchKey('123'));
check('clé : « 0 » reste « 0 »', MMIInventoryRules::batchKey('000') === '0');
$s = MMIInventoryRules::similarBatches('123-45', array('0123/45', '12345B', '123-45', 'XYZ'));
check('lots proches : même chiffres, séparateurs et zéros de tête', $s === array('0123/45'), json_encode($s));
$s = MMIInventoryRules::similarBatches('abc', array('ABC'));
check('lot identique après normalisation : pas « proche » (c\'est le même)', $s === array());
check('clé de ligne insensible à la casse', MMIInventoryRules::lineKey(12, 'ab1') === MMIInventoryRules::lineKey('12', ' AB1 '));
check('clé de ligne sans lot', MMIInventoryRules::lineKey(12, null) === MMIInventoryRules::lineKey(12, ''));

// ── Quantités ────────────────────────────────────────────────────────────────
$q = MMIInventoryRules::parseQty('12,5');
check('quantité décimale à virgule', $q['qty'] === 12.5);
$q = MMIInventoryRules::parseQty('1 234');
check('quantité avec séparateur de milliers', $q['qty'] === 1234.0);
$q = MMIInventoryRules::parseQty('0');
check('quantité zéro acceptée (lot vide constaté)', $q['qty'] === 0.0 && $q['error'] === '');
$q = MMIInventoryRules::parseQty('-3');
check('quantité négative refusée', $q['qty'] === null && $q['error'] !== '');
$q = MMIInventoryRules::parseQty('');
check('quantité vide refusée', $q['qty'] === null);

// ── Écart (D064) ─────────────────────────────────────────────────────────────
// Photo : 10 en stock. Vente de 3 entre la photo et le comptage : le stock vaut 7, on compte 7.
check('vente pendant l\'inventaire : écart nul, pas retirée deux fois', MMIInventoryRules::ecart(7, 10, -3) == 0);
check('vente pendant l\'inventaire + casse de 1 : écart −1', MMIInventoryRules::ecart(6, 10, -3) == -1);
check('réception pendant l\'inventaire comptée : écart nul', MMIInventoryRules::ecart(15, 10, 5) == 0);
check('lot absent de la photo, retrouvé : écart = compté', MMIInventoryRules::ecart(4, 0, 0) == 4);
check('théorique négatif ramené au compté', MMIInventoryRules::ecart(2, -1, 0) == 3);
check('arrondi des décimales', MMIInventoryRules::ecart(0.3, 0.1, 0.2) == 0);

// ── DDM : conflit ────────────────────────────────────────────────────────────
check('DDM identique : ok', MMIInventoryRules::ddmStatus('2027-03-31', '2027-03-31') === 'ok');
check('DDM différente : conflit', MMIInventoryRules::ddmStatus('2027-03-31', '2027-03-15') === 'conflit');
check('DDM de la fiche confirmée sans saisie : ok', MMIInventoryRules::ddmStatus('2027-03-31', '') === 'ok');
check('fiche sans DDM complétée par la saisie : ok', MMIInventoryRules::ddmStatus('', '2027-03-31') === 'ok');
check('ni fiche ni saisie : DDM absente', MMIInventoryRules::ddmStatus('', '') === 'absente');

// ── En-têtes CSV ─────────────────────────────────────────────────────────────
$m = MMIInventoryRules::mapHeaders(array("\xEF\xBB\xBFRéférence", 'Entrepôt', 'Lot', 'DDM', 'Quantité', 'Date comptage'));
check('en-têtes français reconnus', $m === array('ref' => 0, 'warehouse' => 1, 'batch' => 2, 'ddm' => 3, 'qty' => 4, 'date' => 5), json_encode($m));
$m = MMIInventoryRules::mapHeaders(array('EAN', 'batch', 'qty'));
check('en-têtes anglais / code-barres reconnus', $m === array('barcode' => 0, 'batch' => 1, 'qty' => 2), json_encode($m));
check('séparateur « ; » deviné', MMIInventoryRules::detectSeparator('ref;lot;ddm;qte') === ';');
check('séparateur tabulation deviné', MMIInventoryRules::detectSeparator("ref\tlot\tqte") === "\t");
check('séparateur « , » deviné', MMIInventoryRules::detectSeparator('ref,lot,ddm,qte') === ',');

// ── Alerte de péremption (paliers mmiproductdluo : antigaspi 2 j, vente 59 j après DDM) ──
date_default_timezone_set('Europe/Paris');
$ref = mktime(10, 30, 0, 1, 4, 2027);	// 04/01/2027 10:30
check('DDM lointaine : pas d\'alerte', MMIInventoryRules::ddmAlert('2027-03-31', $ref) === '');
check('DDM à 3 jours : pas encore proche', MMIInventoryRules::ddmAlert('2027-01-07', $ref) === '');
check('DDM à 2 jours : proche (borne incluse)', MMIInventoryRules::ddmAlert('2027-01-06', $ref) === 'proche');
check('DDM le jour même : proche', MMIInventoryRules::ddmAlert('2027-01-04', $ref) === 'proche');
check('DDM la veille : dépassée', MMIInventoryRules::ddmAlert('2027-01-03', $ref) === 'depassee');
check('DDM dépassée de 59 jours : encore en vente (dépassée)', MMIInventoryRules::ddmAlert('2026-11-06', $ref) === 'depassee');
check('DDM dépassée de 60 jours : périmé', MMIInventoryRules::ddmAlert('2026-11-05', $ref) === 'perime');
check('seuils paramétrables (antigaspi 10 j)', MMIInventoryRules::ddmAlert('2027-01-12', $ref, 10, 59) === 'proche');
check('inventaire créé à 00:30 (heure de Paris) : jour du 04/01, pas la veille', MMIInventoryRules::ddmAlert('2027-01-03', mktime(0, 30, 0, 1, 4, 2027)) === 'depassee');
check('sans DDM : pas d\'alerte', MMIInventoryRules::ddmAlert('', $ref) === '');

echo "\n".($fails ? $fails.' ÉCHEC(S)' : 'TOUT EST VERT')."\n";
exit($fails ? 1 : 0);
