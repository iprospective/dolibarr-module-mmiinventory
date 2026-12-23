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
 * \file    mmiinventory/class/mmiinventory_rules.class.php
 * \ingroup mmiinventory
 * \brief   Règles pures de l'inventaire (sans base) : DDM, lots, quantités, écart.
 *
 * Tout ce qui décide se trouve ici, testable sans Dolibarr (test/unit/rules_test.php).
 */

/**
 * Règles pures de l'inventaire.
 */
class MMIInventoryRules
{
	/**
	 * Lit une DDM saisie (D065) : JJ/MM/AAAA ou MM/AAAA, le mois valant son dernier jour.
	 *
	 * Acceptés aussi, parce qu'un tableur les produit : séparateurs « - » et « . », jour et mois
	 * sur un chiffre, année sur deux chiffres (20AA), format ISO AAAA-MM-JJ et AAAA-MM.
	 *
	 * @param  string $value Valeur saisie
	 * @return array         array('date' => 'AAAA-MM-JJ' ou '', 'precision' => 'day'|'month'|'', 'error' => '')
	 *                       Valeur vide : date '' sans erreur. Valeur illisible : error renseignée.
	 */
	public static function parseDdm($value)
	{
		$out = array('date' => '', 'precision' => '', 'error' => '');
		$v = trim(str_replace("\xc2\xa0", ' ', (string) $value));
		if ($v === '') {
			return $out;
		}
		$d = $m = $y = 0;
		$precision = '';
		if (preg_match('/^(\d{4})[\-\/.](\d{1,2})[\-\/.](\d{1,2})(?:[ T]\d{1,2}:\d{2}(?::\d{2})?)?$/', $v, $r)) {
			$y = (int) $r[1]; $m = (int) $r[2]; $d = (int) $r[3]; $precision = 'day';
		} elseif (preg_match('/^(\d{4})[\-\/.](\d{1,2})$/', $v, $r)) {
			$y = (int) $r[1]; $m = (int) $r[2]; $precision = 'month';
		} elseif (preg_match('/^(\d{1,2})[\-\/.](\d{1,2})[\-\/.](\d{2}|\d{4})$/', $v, $r)) {
			$d = (int) $r[1]; $m = (int) $r[2]; $y = (int) $r[3]; $precision = 'day';
		} elseif (preg_match('/^(\d{1,2})[\-\/.](\d{4})$/', $v, $r)) {
			$m = (int) $r[1]; $y = (int) $r[2]; $precision = 'month';
		} else {
			$out['error'] = 'DDM illisible « '.$v.' » (attendu JJ/MM/AAAA ou MM/AAAA)';
			return $out;
		}
		if ($y < 100) {
			$y += 2000;
		}
		if ($m < 1 || $m > 12 || $y < 1970 || $y > 2200) {
			$out['error'] = 'DDM invalide « '.$v.' »';
			return $out;
		}
		if ($precision === 'month') {
			$d = self::lastDayOfMonth($m, $y);
		}
		if (!checkdate($m, $d, $y)) {
			$out['error'] = 'DDM invalide « '.$v.' »';
			return $out;
		}
		$out['date'] = sprintf('%04d-%02d-%02d', $y, $m, $d);
		$out['precision'] = $precision;
		return $out;
	}

	/**
	 * Dernier jour d'un mois.
	 *
	 * @param  int $month Mois 1-12
	 * @param  int $year  Année
	 * @return int        28 à 31
	 */
	public static function lastDayOfMonth($month, $year)
	{
		$month = (int) $month; $year = (int) $year;
		if ($month == 2) {
			return (($year % 4 == 0 && $year % 100 != 0) || $year % 400 == 0) ? 29 : 28;
		}
		return in_array($month, array(4, 6, 9, 11)) ? 30 : 31;
	}

	/**
	 * Lit une date-heure de comptage : JJ/MM/AAAA HH:MM[:SS] ou AAAA-MM-JJ HH:MM[:SS].
	 *
	 * @param  string $value Valeur saisie
	 * @return array         array('datetime' => 'AAAA-MM-JJ HH:MM:SS' ou '', 'error' => '')
	 */
	public static function parseDateTime($value)
	{
		$out = array('datetime' => '', 'error' => '');
		$v = trim((string) $value);
		if ($v === '') {
			return $out;
		}
		$h = $i = $s = 0;
		if (preg_match('/^(\d{1,2})\/(\d{1,2})\/(\d{4})(?:[ T](\d{1,2})[:h](\d{2})(?::(\d{2}))?)?$/', $v, $r)) {
			$d = (int) $r[1]; $m = (int) $r[2]; $y = (int) $r[3];
		} elseif (preg_match('/^(\d{4})-(\d{1,2})-(\d{1,2})(?:[ T](\d{1,2}):(\d{2})(?::(\d{2}))?)?$/', $v, $r)) {
			$y = (int) $r[1]; $m = (int) $r[2]; $d = (int) $r[3];
		} else {
			$out['error'] = 'date de comptage illisible « '.$v.' » (attendu JJ/MM/AAAA HH:MM)';
			return $out;
		}
		if (isset($r[4]) && $r[4] !== '') {
			$h = (int) $r[4]; $i = (int) $r[5]; $s = isset($r[6]) && $r[6] !== '' ? (int) $r[6] : 0;
		}
		if (!checkdate($m, $d, $y) || $h > 23 || $i > 59 || $s > 59) {
			$out['error'] = 'date de comptage invalide « '.$v.' »';
			return $out;
		}
		$out['datetime'] = sprintf('%04d-%02d-%02d %02d:%02d:%02d', $y, $m, $d, $h, $i, $s);
		return $out;
	}

	/**
	 * Normalise un numéro de lot (chapitre 53 § 4) : espaces (y compris insécables) retirés en
	 * tête et en fin, casse unifiée en majuscules. Les caractères intérieurs sont gardés.
	 *
	 * @param  string $batch Numéro saisi
	 * @return string        Numéro normalisé ('' si vide)
	 */
	public static function normalizeBatch($batch)
	{
		$b = str_replace("\xc2\xa0", ' ', (string) $batch);
		$b = trim($b);
		return function_exists('mb_strtoupper') ? mb_strtoupper($b, 'UTF-8') : strtoupper($b);
	}

	/**
	 * Clé de rapprochement de deux numéros de lot « proches » : mêmes caractères une fois les
	 * séparateurs retirés et les zéros de tête de chaque groupe de chiffres ôtés.
	 * « L-0123/04 », « l 123 4 » et « L1234 » ont la même clé.
	 *
	 * @param  string $batch Numéro de lot
	 * @return string        Clé ('' si vide)
	 */
	public static function batchKey($batch)
	{
		$b = self::normalizeBatch($batch);
		$parts = preg_split('/[^\p{L}\p{N}]+/u', $b, -1, PREG_SPLIT_NO_EMPTY);
		$key = '';
		foreach ($parts as $p) {
			// Zéros de tête de chaque groupe de chiffres, y compris collé à des lettres (L0123).
			$key .= preg_replace_callback('/\d+/', function ($m) {
				$t = ltrim($m[0], '0');
				return $t === '' ? '0' : $t;
			}, $p);
		}
		return $key;
	}

	/**
	 * Lots existants proches d'un numéro, sans être le même (après normalisation).
	 *
	 * @param  string   $batch    Numéro saisi
	 * @param  string[] $existing Numéros de lot connus du produit
	 * @return string[]           Lots proches
	 */
	public static function similarBatches($batch, $existing)
	{
		$norm = self::normalizeBatch($batch);
		$key = self::batchKey($batch);
		$out = array();
		if ($key === '') {
			return $out;
		}
		foreach ((array) $existing as $e) {
			if (self::normalizeBatch($e) === $norm) {
				continue;
			}
			if (self::batchKey($e) === $key) {
				$out[] = $e;
			}
		}
		return $out;
	}

	/**
	 * Lit une quantité comptée : « 12 », « 12,5 », « 1 234 ». Refuse le négatif.
	 *
	 * @param  string $value Valeur saisie
	 * @return array         array('qty' => float|null, 'error' => '')
	 */
	public static function parseQty($value)
	{
		$v = str_replace(array("\xc2\xa0", ' '), '', trim((string) $value));
		$v = str_replace(',', '.', $v);
		if ($v === '' || !is_numeric($v)) {
			return array('qty' => null, 'error' => 'quantité illisible « '.trim((string) $value).' »');
		}
		$q = (float) $v;
		if ($q < 0) {
			return array('qty' => null, 'error' => 'quantité négative « '.trim((string) $value).' »');
		}
		return array('qty' => $q, 'error' => '');
	}

	/**
	 * Écart à régulariser (chapitre 53 § 3, D064).
	 *
	 * écart = compté − (théorique à l'instant de référence + mouvements du lot entre cet instant
	 * et le comptage). Une vente faite entre la création et le comptage est déjà dans les
	 * mouvements : elle n'est pas retirée une seconde fois.
	 *
	 * @param  float $counted Quantité comptée
	 * @param  float $theo    Théorique à l'instant de référence
	 * @param  float $between Somme des mouvements entre la référence et le comptage
	 * @return float          Écart (arrondi à 1e-6)
	 */
	public static function ecart($counted, $theo, $between)
	{
		return round((float) $counted - ((float) $theo + (float) $between), 6);
	}

	/**
	 * État d'une ligne comptée au regard de sa DDM (chapitre 53 § 4).
	 *
	 * @param  string $ddmFiche   DDM de la fiche lot (AAAA-MM-JJ, '' si aucune)
	 * @param  string $ddmCounted DDM saisie au comptage ('' si aucune)
	 * @return string             'ok' | 'conflit' (DDM différente) | 'absente' (ni fiche ni saisie)
	 */
	public static function ddmStatus($ddmFiche, $ddmCounted)
	{
		$f = (string) $ddmFiche; $c = (string) $ddmCounted;
		if ($f !== '' && $c !== '' && $f !== $c) {
			return 'conflit';
		}
		if ($f === '' && $c === '') {
			return 'absente';
		}
		return 'ok';
	}

	/**
	 * Alerte de péremption d'un lot à une date donnée (chapitre 53 § 4), sur les paliers de
	 * mmiproductdluo (jours restants avant la DDM) : « proche » dans le seuil antigaspi, « dépassée »
	 * une fois la DDM passée, « périmé » au-delà du délai de vente après DDM (hors vente).
	 *
	 * @param  string $ddm           DDM retenue (AAAA-MM-JJ, '' si aucune)
	 * @param  int    $refTs         Date de référence (timestamp)
	 * @param  int    $antigaspiDays Seuil antigaspi en jours avant la DDM (MMIPRODUCTDLUO_ANTIGASPI, 2)
	 * @param  int    $perimeDays    Délai de vente après la DDM (MMIPRODUCTDLUO_PERIME, 59)
	 * @return string                '' | 'proche' | 'depassee' | 'perime'
	 */
	public static function ddmAlert($ddm, $refTs, $antigaspiDays = 2, $perimeDays = 59)
	{
		$ddm = (string) $ddm;
		if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})/', $ddm, $m) || !$refTs) {
			return '';
		}
		// Jour calendaire dans le fuseau du serveur (Europe/Paris), pas en UTC : un inventaire créé
		// entre minuit et 1 h ne doit pas être daté de la veille. round() absorbe les changements d'heure.
		$d = mktime(0, 0, 0, (int) $m[2], (int) $m[3], (int) $m[1]);
		$r = mktime(0, 0, 0, (int) date('n', $refTs), (int) date('j', $refTs), (int) date('Y', $refTs));
		$left = (int) round(($d - $r) / 86400);	// jours restants avant la DDM
		if ($left < -((int) $perimeDays)) {
			return 'perime';
		}
		if ($left < 0) {
			return 'depassee';
		}
		if ($left <= (int) $antigaspiDays) {
			return 'proche';
		}
		return '';
	}

	/**
	 * Clé d'une ligne d'inventaire dans un entrepôt : produit + lot (insensible à la casse).
	 *
	 * @param  int         $fk_product Produit
	 * @param  string|null $batch      Lot (null ou '' : produit sans lots)
	 * @return string                  Clé
	 */
	public static function lineKey($fk_product, $batch)
	{
		return ((int) $fk_product).'|'.self::normalizeBatch((string) $batch);
	}

	/**
	 * Normalise un intitulé de colonne CSV : minuscules, sans accents ni ponctuation.
	 *
	 * @param  string $label Intitulé
	 * @return string        Intitulé normalisé
	 */
	public static function normalizeHeader($label)
	{
		$l = trim((string) $label);
		$l = preg_replace('/^\xEF\xBB\xBF/', '', $l);
		$from = array('à', 'â', 'ä', 'é', 'è', 'ê', 'ë', 'î', 'ï', 'ô', 'ö', 'ù', 'û', 'ü', 'ç', 'À', 'Â', 'É', 'È', 'Ê', 'Î', 'Ô', 'Û', 'Ç');
		$to = array('a', 'a', 'a', 'e', 'e', 'e', 'e', 'i', 'i', 'o', 'o', 'u', 'u', 'u', 'c', 'a', 'a', 'e', 'e', 'e', 'i', 'o', 'u', 'c');
		$l = strtolower(str_replace($from, $to, $l));
		return preg_replace('/[^a-z0-9]/', '', $l);
	}

	/**
	 * Correspondance des colonnes du CSV de comptage vers les champs attendus.
	 *
	 * @param  string[] $headers Intitulés lus
	 * @return array             champ => index de colonne ; champs : ref, barcode, product, warehouse,
	 *                           batch, ddm, qty, date, confirm, sheet (code de feuille), line (identifiant de ligne)
	 */
	public static function mapHeaders($headers)
	{
		$aliases = array(
			'ref' => array('ref', 'reference', 'refproduit', 'referenceproduit', 'productref'),
			'barcode' => array('codebarre', 'codebarres', 'barcode', 'ean', 'ean13', 'gtin'),
			'product' => array('produit', 'product', 'refoucodebarre', 'referenceoucodebarre', 'refoucodebarres', 'referenceoucodebarres'),
			'warehouse' => array('entrepot', 'warehouse', 'depot'),
			'batch' => array('lot', 'batch', 'numerodelot', 'numlot', 'nlot'),
			'ddm' => array('ddm', 'dluo', 'sellby', 'datedurabiliteminimale', 'datelimite'),
			'qty' => array('qte', 'qty', 'quantite', 'quantity', 'quantitecomptee', 'compte'),
			'date' => array('datecomptage', 'dateheure', 'dateheurecomptage', 'horodatage', 'countedat'),
			'confirm' => array('confirmeautreproduit', 'confirmation', 'confirme', 'confirm'),
			'sheet' => array('feuille', 'sheet', 'codefeuille', 'feuilledecomptage'),
			'line' => array('ligne', 'idligne', 'line', 'lineid', 'identifiantligne'),
			'expected' => array('stockattendu', 'stocktheorique', 'theorique', 'expected'),
		);
		$map = array();
		foreach ((array) $headers as $idx => $h) {
			$n = self::normalizeHeader($h);
			foreach ($aliases as $field => $list) {
				if (!isset($map[$field]) && in_array($n, $list, true)) {
					$map[$field] = $idx;
					break;
				}
			}
		}
		return $map;
	}

	/**
	 * Devine le séparateur d'une ligne d'en-tête CSV.
	 *
	 * @param  string $line Première ligne
	 * @return string       ';' , ',' ou tabulation
	 */
	public static function detectSeparator($line)
	{
		$best = ';'; $max = -1;
		foreach (array(';', "\t", ',') as $sep) {
			$n = substr_count((string) $line, $sep);
			if ($n > $max) {
				$max = $n; $best = $sep;
			}
		}
		return $best;
	}

	/**
	 * Valeur « vraie » d'une colonne de confirmation (1, oui, o, x, yes, y, true).
	 *
	 * @param  string $value Valeur
	 * @return bool
	 */
	public static function isTruthy($value)
	{
		return in_array(strtolower(trim((string) $value)), array('1', 'oui', 'o', 'x', 'yes', 'y', 'true', 'vrai'), true);
	}
}
