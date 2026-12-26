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
 * \file    mmiinventory/class/mmiinventory_import.class.php
 * \ingroup mmiinventory
 * \brief   Import CSV des comptages (F008, D065, chapitre 53 § 4 et § 5.4).
 *
 * Deux temps, toujours : analyse (passage à blanc, aucune écriture) puis application. Les deux
 * passent par la même analyse : ce que montre le passage à blanc est exactement ce qui est
 * appliqué. Chaque ligne du fichier finit « appliquée », « créée » ou « rejetée », avec son motif.
 */

require_once DOL_DOCUMENT_ROOT.'/core/lib/date.lib.php';
require_once __DIR__.'/mmiinventory.class.php';
require_once __DIR__.'/mmiinventory_sheet.class.php';

/**
 * Import CSV des comptages.
 */
class MMIInventoryImport
{
	const APPLIED = 'appliquee';
	const CREATED = 'creee';
	const REJECTED = 'rejetee';
	const SKIPPED = 'vide';		// feuille de comptage : quantité laissée vide = ligne non comptée

	/** @var MMIInventory */
	public $inv;
	/** @var DoliDB */
	public $db;
	public $error = '';
	/** @var array Colonnes reconnues : champ => index */
	public $map = array();
	/** @var string[] Intitulés lus */
	public $headers = array();
	/** @var int Feuille de comptage importée (0 : import libre) */
	public $sheetNum = 0;
	/** @var string Code de la feuille */
	public $sheetCode = '';
	/** @var string Motif de refus de la feuille (fichier entier) */
	public $sheetError = '';
	/** @var int Saisies actives du précédent import de la feuille, remplacées à l'application */
	public $replaced = 0;

	/** @var array Caches */
	protected $productCache = array();
	protected $warehouseOk = array();

	/**
	 * @param MMIInventory $inv Inventaire chargé
	 */
	public function __construct($inv)
	{
		$this->inv = $inv;
		$this->db = $inv->db;
	}

	/**
	 * Lit le contenu d'un CSV : encodage (UTF-8 ou Windows-1252), séparateur deviné, en-tête.
	 *
	 * @param  string     $content Contenu brut
	 * @return array|int           Lignes : array('num' => n° de ligne du fichier, 'cols' => array) ; -1 si erreur
	 */
	public function parseCsv($content)
	{
		$content = (string) $content;
		if (substr($content, 0, 3) === "\xEF\xBB\xBF") {
			$content = substr($content, 3);
		}
		if (!preg_match('//u', $content)) {
			$content = mb_convert_encoding($content, 'UTF-8', 'Windows-1252');
		}
		$content = str_replace(array("\r\n", "\r"), "\n", $content);
		$lines = explode("\n", $content);
		$first = '';
		foreach ($lines as $l) {
			if (trim($l) !== '') {
				$first = $l;
				break;
			}
		}
		if ($first === '') {
			$this->error = 'Fichier vide';
			return -1;
		}
		$sep = MMIInventoryRules::detectSeparator($first);
		$rows = array();
		$headerDone = false;
		foreach ($lines as $i => $l) {
			if (trim($l) === '') {
				continue;
			}
			$cols = str_getcsv($l, $sep, '"');
			if (!$headerDone) {
				$this->headers = $cols;
				$this->map = MMIInventoryRules::mapHeaders($cols);
				$headerDone = true;
				continue;
			}
			$rows[] = array('num' => $i + 1, 'cols' => $cols);
		}
		$missing = array();
		if (!isset($this->map['ref']) && !isset($this->map['barcode']) && !isset($this->map['product'])) {
			$missing[] = 'référence produit ou code-barres';
		}
		if (!isset($this->map['qty'])) {
			$missing[] = 'quantité';
		}
		if (!isset($this->map['batch'])) {
			$missing[] = 'lot';
		}
		if (count($missing)) {
			$this->error = 'Colonnes absentes : '.implode(', ', $missing).' (en-tête lu : '.implode(' | ', $this->headers).')';
			return -1;
		}
		return $rows;
	}

	/**
	 * Valeur d'un champ d'une ligne.
	 *
	 * @param  array  $cols  Colonnes
	 * @param  string $field Champ
	 * @return string
	 */
	protected function val($cols, $field)
	{
		if (!isset($this->map[$field])) {
			return '';
		}
		$idx = $this->map[$field];
		return isset($cols[$idx]) ? trim((string) $cols[$idx]) : '';
	}

	/**
	 * Retrouve un produit par référence, sinon par code-barres.
	 *
	 * @param  string      $ref     Référence (ou valeur de la colonne « produit »)
	 * @param  string      $barcode Code-barres
	 * @return object|null          rowid, ref, tobatch, fk_product_type, is_kit
	 */
	protected function findProduct($ref, $barcode)
	{
		$key = $ref.'|'.$barcode;
		if (array_key_exists($key, $this->productCache)) {
			return $this->productCache[$key];
		}
		$p = $this->db->prefix();
		$found = null;
		$tries = array();
		if ($ref !== '') {
			$tries[] = "p.ref = '".$this->db->escape($ref)."'";
		}
		if ($barcode !== '') {
			$tries[] = "p.barcode = '".$this->db->escape($barcode)."'";
		}
		if ($ref !== '' && $barcode === '') {
			$tries[] = "p.barcode = '".$this->db->escape($ref)."'";
		}
		foreach ($tries as $where) {
			$sql = "SELECT p.rowid, p.ref, p.tobatch, p.fk_product_type,";
			$sql .= " (SELECT COUNT(*) FROM ".$p."product_association as pa WHERE pa.fk_product_pere = p.rowid) as nb_children";
			$sql .= " FROM ".$p."product as p WHERE ".$where." AND p.entity IN (".getEntity('product').")";
			$res = $this->db->query($sql);
			if ($res && $this->db->num_rows($res) == 1) {
				$found = $this->db->fetch_object($res);
				break;
			}
			if ($res && $this->db->num_rows($res) > 1) {
				$found = (object) array('ambiguous' => 1);
				break;
			}
		}
		$this->productCache[$key] = $found;
		return $found;
	}

	/**
	 * L'entrepôt saisi est-il celui de l'inventaire ? (id, référence ou libellé)
	 *
	 * @param  string $value Valeur saisie
	 * @return bool
	 */
	protected function warehouseMatches($value)
	{
		if (isset($this->warehouseOk[$value])) {
			return $this->warehouseOk[$value];
		}
		$ok = false;
		if (ctype_digit($value) && (int) $value === (int) $this->inv->fk_warehouse) {
			$ok = true;
		} else {
			$res = $this->db->query("SELECT ref, lieu FROM ".$this->db->prefix()."entrepot WHERE rowid = ".((int) $this->inv->fk_warehouse));
			$o = $res ? $this->db->fetch_object($res) : null;
			if ($o) {
				$v = MMIInventoryRules::normalizeBatch($value);
				$ok = ($v === MMIInventoryRules::normalizeBatch($o->ref) || ($o->lieu !== null && $v === MMIInventoryRules::normalizeBatch($o->lieu)));
			}
		}
		$this->warehouseOk[$value] = $ok;
		return $ok;
	}

	/**
	 * Analyse (passage à blanc) : décide du sort de chaque ligne, sans rien écrire.
	 *
	 * Règles (chapitre 53 § 4) :
	 *   - lot normalisé, alerte si un lot proche existe pour le produit ;
	 *   - lot connu absent de la liste (stock 0 ou hors photo) : ligne ajoutée, origine import,
	 *     théorique = stock du lot à l'instant de référence ;
	 *   - lot connu avec une DDM différente : conflit DDM (jamais de correction silencieuse) ;
	 *   - lot inconnu : DDM obligatoire, sinon rejet ;
	 *   - lot connu sous un autre produit (et pas sous celui-ci) : rejet, sauf confirmation explicite ;
	 *   - produit géré par lots sans lot : rejet ;
	 *   - les saisies s'additionnent (plusieurs lignes du même lot = plusieurs saisies).
	 *
	 * @param  array    $rows       Lignes (parseCsv)
	 * @param  int|null $defaultTs  Date-heure de comptage par défaut (sinon : maintenant)
	 * @return array                Une entrée par ligne : num, status, reason, warnings[], et le plan
	 */
	public function analyse($rows, $defaultTs = null)
	{
		$inv = $this->inv;
		$out = array();
		if (!$this->detectSheet($rows)) {
			foreach ($rows as $row) {
				$out[] = array('num' => $row['num'], 'status' => self::REJECTED, 'reason' => $this->sheetError, 'warnings' => array(),
					'ref' => '', 'batch_input' => $this->val($row['cols'], 'batch'), 'qty' => null, 'ddm' => '', 'count_ts' => null,
					'fk_product' => 0, 'batch' => null, 'lineid' => 0, 'create' => null);
			}
			return $out;
		}
		$planned = array();	// clé de ligne => array('ddm' => DDM portée par la ligne à créer)
		$now = dol_now();
		foreach ($rows as $row) {
			$cols = $row['cols'];
			$e = array('num' => $row['num'], 'status' => self::REJECTED, 'reason' => '', 'warnings' => array(),
				'ref' => $this->val($cols, 'ref') !== '' ? $this->val($cols, 'ref') : ($this->val($cols, 'product') !== '' ? $this->val($cols, 'product') : $this->val($cols, 'barcode')),
				'batch_input' => $this->val($cols, 'batch'), 'qty' => null, 'ddm' => '', 'count_ts' => null,
				'fk_product' => 0, 'batch' => null, 'lineid' => 0, 'create' => null);

			// Ligne ajoutée en bas d'une feuille avec la quantité dans « stock_attendu » (colonne jamais lue) et
			// « qte » vide : sans ce refus elle passait pour « non comptée », en silence (RM4112, 23/12/2026).
			if ($this->sheetNum && $this->val($cols, 'qty') === '' && $this->val($cols, 'line') === '' && $this->val($cols, 'expected') !== '') {
				$e['reason'] = 'Quantité dans la colonne stock_attendu : la mettre dans la colonne qte (stock_attendu n\'est jamais lu)';
				$out[] = $e;
				continue;
			}
			if ($this->sheetNum && $this->val($cols, 'qty') === '') {
				$e['status'] = self::SKIPPED;
				$e['reason'] = 'Non comptée (quantité vide)';
				$out[] = $e;
				continue;
			}
			$q = MMIInventoryRules::parseQty($this->val($cols, 'qty'));
			if ($q['error'] !== '') {
				$e['reason'] = ucfirst($q['error']);
				$out[] = $e;
				continue;
			}
			$e['qty'] = $q['qty'];

			$ref = $this->val($cols, 'ref') !== '' ? $this->val($cols, 'ref') : $this->val($cols, 'product');
			$prod = $this->findProduct($ref, $this->val($cols, 'barcode'));
			if (!$prod) {
				$e['reason'] = 'Produit introuvable (référence ou code-barres « '.$e['ref'].' »)';
				$out[] = $e;
				continue;
			}
			if (!empty($prod->ambiguous)) {
				$e['reason'] = 'Plusieurs produits pour « '.$e['ref'].' »';
				$out[] = $e;
				continue;
			}
			$e['fk_product'] = (int) $prod->rowid;
			$e['ref'] = $prod->ref;
			if ((int) $prod->fk_product_type !== 0 && !getDolGlobalString('STOCK_SUPPORTS_SERVICES')) {
				$e['reason'] = 'Service : non inventorié';
				$out[] = $e;
				continue;
			}
			if (getDolGlobalInt('PRODUIT_SOUSPRODUITS') && $prod->nb_children > 0) {
				$e['reason'] = 'Kit : compter ses composants, pas le kit';
				$out[] = $e;
				continue;
			}

			$wh = $this->val($cols, 'warehouse');
			if ($wh !== '' && !$this->warehouseMatches($wh)) {
				$e['reason'] = 'Entrepôt « '.$wh.' » hors de l\'inventaire';
				$out[] = $e;
				continue;
			}

			$d = MMIInventoryRules::parseDdm($this->val($cols, 'ddm'));
			if ($d['error'] !== '') {
				$e['reason'] = $d['error'];
				$out[] = $e;
				continue;
			}
			$e['ddm'] = $d['date'];

			$dt = MMIInventoryRules::parseDateTime($this->val($cols, 'date'));
			if ($dt['error'] !== '') {
				$e['reason'] = ucfirst($dt['error']);
				$out[] = $e;
				continue;
			}
			if ($dt['datetime'] !== '') {
				$e['count_ts'] = dol_stringtotime($dt['datetime'], 0);
			} else {
				$e['count_ts'] = $defaultTs ? $defaultTs : $now;
			}
			if ($inv->date_ref && $e['count_ts'] < $inv->date_ref) {
				$e['reason'] = 'Date de comptage antérieure à l\'instant de référence de l\'inventaire';
				$out[] = $e;
				continue;
			}

			$batch = MMIInventoryRules::normalizeBatch($e['batch_input']);
			if (!empty($prod->tobatch)) {
				if ($batch === '' && $e['ddm'] !== '') {
					// Lot inconnu du compteur mais DDM relevée (RM4112, 23/12/2026) : le lot du produit qui porte
					// cette DDM (d'abord dans l'inventaire), sinon un nouveau lot, annoncé au passage à blanc.
					$batch = $this->batchFromDdm($e['fk_product'], $e['ddm'], $e['warnings']);
				}
				if ($batch === '') {
					$e['reason'] = 'Produit géré par lots compté sans lot ni DDM';
					$out[] = $e;
					continue;
				}
			} else {
				if ($batch !== '') {
					$e['reason'] = 'Produit non géré par lots : lot « '.$e['batch_input'].' » refusé';
					$out[] = $e;
					continue;
				}
				$batch = null;
			}

			$key = MMIInventoryRules::lineKey($e['fk_product'], $batch);
			// Feuille de comptage : la ligne est désignée par son identifiant (jamais par sa position).
			$lineCol = $this->val($cols, 'line');
			$forced = 0;
			if ($lineCol !== '') {
				$fl = ctype_digit($lineCol) ? $inv->getLine((int) $lineCol) : null;
				if (!$fl) {
					$e['reason'] = 'Ligne n° '.$lineCol.' inconnue dans cet inventaire';
					$out[] = $e;
					continue;
				}
				if ((int) $fl->fk_product !== (int) $e['fk_product']) {
					$e['reason'] = 'La ligne n° '.$lineCol.' est le produit '.$fl->product_ref.' : ne pas changer la référence d\'une ligne existante, ajouter une ligne en bas de la feuille';
					$out[] = $e;
					continue;
				}
				if (MMIInventoryRules::normalizeBatch((string) $fl->batch) === MMIInventoryRules::normalizeBatch((string) $batch)) {
					$forced = (int) $fl->id;
				} else {
					$e['warnings'][] = 'Lot modifié sur la ligne n° '.$lineCol.' (était « '.$fl->batch.' ») : traité comme un lot ajouté';
				}
			}
			$lineid = $forced ? $forced : $inv->findLine($e['fk_product'], $batch);
			if ($lineid > 0) {
				$line = $inv->getLine($lineid);
				if ($line->state === MMIInventory::LINE_DONE) {
					$e['reason'] = 'Ligne déjà régularisée';
					$out[] = $e;
					continue;
				}
				$e['lineid'] = $lineid;
				$e['batch'] = $line->batch;
				$e['status'] = self::APPLIED;
				if ($batch !== null) {
					$ref_ddm = !empty($line->ddm_fiche) ? $line->ddm_fiche : (isset($planned[$key]) ? $planned[$key]['ddm'] : (string) $line->ddm_counted);
					if ($e['ddm'] !== '' && $ref_ddm !== '' && $e['ddm'] !== $ref_ddm) {
						$e['warnings'][] = 'Conflit DDM : '.$inv->formatDdm($e['ddm']).' ≠ '.$inv->formatDdm($ref_ddm).' (à trancher au contrôle)';
					}
					if ($e['ddm'] === '' && empty($line->ddm_fiche) && empty($line->ddm_counted)) {
						$e['warnings'][] = 'DDM non renseignée : la ligne sera en conflit jusqu\'à saisie de la DDM';
					}
				}
				$out[] = $e;
				continue;
			}
			if (isset($planned[$key])) {
				// Déjà créée plus haut dans ce fichier : nouvelle saisie sur la même ligne.
				$e['status'] = self::APPLIED;
				$e['batch'] = $planned[$key]['batch'];
				$e['planned'] = $key;
				if ($e['ddm'] !== '' && $planned[$key]['ddm'] !== '' && $e['ddm'] !== $planned[$key]['ddm']) {
					$e['warnings'][] = 'Conflit DDM : '.$inv->formatDdm($e['ddm']).' ≠ '.$inv->formatDdm($planned[$key]['ddm']).' (à trancher au contrôle)';
				}
				$out[] = $e;
				continue;
			}

			// Ligne absente de l'inventaire.
			if ($batch === null) {
				$e['create'] = array('batch' => null, 'fk_lot' => null, 'ddm_photo' => '', 'theo' => $inv->lotQtyAt($e['fk_product'], null, $inv->date_ref));
				$e['status'] = self::CREATED;
				$e['reason'] = 'Produit absent de la liste : ligne ajoutée';
				$planned[$key] = array('ddm' => '', 'batch' => null);
				$out[] = $e;
				continue;
			}
			$lot = $inv->findLot($e['fk_product'], $batch);
			if ($lot) {
				// Cas le plus fréquent : lot connu, absent de la liste (stock 0 ou non listé), retrouvé
				// en rayon. Ajouté sur le bon produit, avec le numéro exact de la fiche : jamais de doublon.
				$e['batch'] = $lot->batch;
				$e['create'] = array('batch' => $lot->batch, 'fk_lot' => (int) $lot->rowid, 'ddm_photo' => (string) $lot->ddm,
					'theo' => $inv->lotQtyAt($e['fk_product'], $lot->batch, $inv->date_ref));
				$e['status'] = self::CREATED;
				$e['reason'] = 'Lot connu absent de la liste : ligne ajoutée (théorique '.price2num($e['create']['theo'], 'MS').')';
				if ($e['ddm'] !== '' && !empty($lot->ddm) && $e['ddm'] !== $lot->ddm) {
					$e['warnings'][] = 'Conflit DDM : '.$inv->formatDdm($e['ddm']).' ≠ fiche lot '.$inv->formatDdm($lot->ddm).' (à trancher au contrôle)';
				}
				if ($e['ddm'] === '' && empty($lot->ddm)) {
					$e['warnings'][] = 'DDM non renseignée : la ligne sera en conflit jusqu\'à saisie de la DDM';
				}
				$planned[$key] = array('ddm' => (string) $lot->ddm, 'batch' => $lot->batch);
				$out[] = $e;
				continue;
			}
			$others = $inv->lotOtherProducts($e['fk_product'], $batch);
			if (count($others) && !MMIInventoryRules::isTruthy($this->val($cols, 'confirm'))) {
				$refs = array();
				foreach ($others as $o) {
					$refs[] = $o->ref;
				}
				$e['reason'] = 'Lot « '.$batch.' » connu sous un autre produit ('.implode(', ', $refs).') : vérifier l\'étiquette ; colonne confirme_autre_produit = 1 pour le créer quand même';
				$out[] = $e;
				continue;
			}
			if ($e['ddm'] === '') {
				$e['reason'] = 'Lot inconnu « '.$batch.' » : DDM obligatoire (JJ/MM/AAAA ou MM/AAAA)';
				$out[] = $e;
				continue;
			}
			// Lots proches : fiches lot du produit, et lots inconnus déjà créés plus haut dans ce fichier.
			$known = $inv->productLots($e['fk_product']);
			foreach ($planned as $pk => $pv) {
				if (strpos($pk, $e['fk_product'].'|') === 0 && $pv['batch'] !== null) {
					$known[] = $pv['batch'];
				}
			}
			$similar = MMIInventoryRules::similarBatches($batch, $known);
			if (count($similar)) {
				$e['warnings'][] = 'Lot proche existant pour ce produit : '.implode(', ', $similar).' — vérifier qu\'il ne s\'agit pas du même lot';
			}
			if (count($others)) {
				$e['warnings'][] = 'Lot connu aussi sous un autre produit : création confirmée';
			}
			$e['batch'] = $batch;
			$e['create'] = array('batch' => $batch, 'fk_lot' => null, 'ddm_photo' => '', 'theo' => 0.0,
				'warning' => count($similar) ? 'Lot proche : '.implode(', ', $similar) : (count($others) ? 'Lot aussi connu sous un autre produit (confirmé)' : ''));
			$e['status'] = self::CREATED;
			$e['reason'] = 'Lot inconnu : ligne ajoutée, fiche lot créée à la régularisation avec la DDM '.$inv->formatDdm($e['ddm']);
			$planned[$key] = array('ddm' => $e['ddm'], 'batch' => $batch);
			$out[] = $e;
		}
		return $out;
	}

	/**
	 * Reconnaît une feuille de comptage (colonne « feuille ») : une seule feuille par fichier, de cet
	 * inventaire, connue. Les lignes ajoutées en bas sans code de feuille lui sont rattachées.
	 * Sans colonne « feuille » (ou toute vide) : import libre, comme avant.
	 *
	 * @param  array $rows Lignes (parseCsv)
	 * @return bool        false si le fichier est refusé (motif dans sheetError)
	 */
	public function detectSheet($rows)
	{
		$this->sheetNum = 0;
		$this->sheetCode = '';
		$this->sheetError = '';
		$this->replaced = 0;
		if (!isset($this->map['sheet'])) {
			return true;
		}
		$codes = array();
		foreach ($rows as $row) {
			$c = strtoupper($this->val($row['cols'], 'sheet'));
			if ($c !== '') {
				$codes[$c] = 1;
			}
		}
		if (!count($codes)) {
			return true;
		}
		if (count($codes) > 1) {
			$this->sheetError = 'Plusieurs feuilles dans un même fichier ('.implode(', ', array_keys($codes)).') : importer chaque feuille à part';
			return false;
		}
		$sh = new MMIInventorySheet($this->inv);
		$code = key($codes);
		$num = $sh->numFromCode($code);
		$sheet = $num ? $sh->fetch($num) : null;
		if (!$sheet) {
			$this->sheetError = 'Feuille « '.$code.' » inconnue dans l\'inventaire '.$this->inv->ref.' (feuille d\'un autre inventaire ?)';
			return false;
		}
		$this->sheetNum = $num;
		$this->sheetCode = $sheet->code;
		$o = $this->db->fetch_object($this->db->query("SELECT COUNT(*) as n FROM ".$this->db->prefix()."mmiinventory_count WHERE fk_inventory = ".((int) $this->inv->id)." AND cancelled = 0 AND import_ref LIKE '".$this->db->escape($this->db->escapeforlike($sheet->code)).":%'"));
		$this->replaced = $o ? (int) $o->n : 0;
		return true;
	}

	/**
	 * Résumé d'une analyse.
	 *
	 * @param  array $entries Analyse
	 * @return array          applied, created, rejected, warnings, total
	 */
	public static function summary($entries)
	{
		$s = array('total' => count($entries), 'applied' => 0, 'created' => 0, 'rejected' => 0, 'warnings' => 0, 'skipped' => 0);
		foreach ($entries as $e) {
			if ($e['status'] === self::SKIPPED) {
				$s['skipped']++;
			} elseif ($e['status'] === self::APPLIED) {
				$s['applied']++;
			} elseif ($e['status'] === self::CREATED) {
				$s['created']++;
			} else {
				$s['rejected']++;
			}
			if (count($e['warnings'])) {
				$s['warnings']++;
			}
		}
		return $s;
	}

	/**
	 * Applique une analyse : lignes créées, saisies ajoutées, lignes recalculées. Tout ou rien.
	 * Les lignes rejetées ne sont pas appliquées (elles restent au compte rendu).
	 *
	 * @param  User   $user      Compteur
	 * @param  array  $entries   Analyse (analyse())
	 * @param  string $importRef Référence de l'import (nom du fichier)
	 * @return int               Nombre de saisies enregistrées, <0 si erreur
	 */
	/**
	 * Numéro de lot d'une ligne comptée sans lot mais avec sa DDM (RM4112, demande de Mathieu du 23/12/2026).
	 *
	 * 1. un lot du produit dans l'inventaire dont la DDM (fiche, ou comptée) est celle-là ;
	 * 2. sinon un lot connu du produit (fiche lot) avec cette DDM ;
	 * 3. sinon un NOUVEAU lot : numéro tiré de la DDM selon MMIINVENTORY_NEWLOT_FORMAT (strftime, défaut
	 *    « %d%m%y », la convention où le numéro de lot est la DDM), suffixé -2, -3… s'il est déjà pris par un
	 *    lot d'une autre DDM. Le passage à blanc l'annonce ; appliquer l'import ajoute la ligne d'inventaire, la
 *    fiche lot n'est créée qu'à la régularisation (comme tout lot inconnu).
	 * Plusieurs candidats : le premier (ordre des numéros), avec un avertissement qui les cite.
	 *
	 * @param  int    $fk_product Produit
	 * @param  string $ddm        DDM AAAA-MM-JJ
	 * @param  array  $warnings   Avertissements de la ligne (complétés)
	 * @return string             Numéro de lot
	 */
	public function batchFromDdm($fk_product, $ddm, &$warnings)
	{
		$inv = $this->inv;
		$fr = $inv->formatDdm($ddm);
		$cands = array();
		foreach ($inv->getLines(array('fk_product' => $fk_product)) as $l) {
			$ld = !empty($l->ddm_resolved) ? $l->ddm_resolved : (!empty($l->ddm_counted) ? $l->ddm_counted : (string) $l->ddm_fiche);
			if ((string) $l->batch !== '' && substr($ld, 0, 10) === $ddm) {
				$cands[] = (string) $l->batch;
			}
		}
		$from = 'dans l\'inventaire';
		if (!count($cands)) {
			$res = $this->db->query("SELECT batch FROM ".$this->db->prefix()."product_lot WHERE fk_product = ".((int) $fk_product)
				." AND entity IN (".getEntity('productlot').") AND DATE(sellby) = '".$this->db->escape($ddm)."' ORDER BY batch");
			while ($res && ($o = $this->db->fetch_object($res))) {
				$cands[] = (string) $o->batch;
			}
			$from = 'connu (fiche lot)';
		}
		$cands = array_values(array_unique($cands));
		sort($cands, SORT_STRING);
		if (count($cands)) {
			$warnings[] = 'Lot non saisi : lot « '.$cands[0].' » '.$from.' retenu pour la DDM '.$fr
				.(count($cands) > 1 ? ' (autres lots avec cette DDM : '.implode(', ', array_slice($cands, 1)).')' : '');
			return $cands[0];
		}
		$fmt = getDolGlobalString('MMIINVENTORY_NEWLOT_FORMAT', '%d%m%y');
		$base = MMIInventoryRules::normalizeBatch(dol_print_date(dol_stringtotime($ddm.' 12:00:00', 0), $fmt));
		// Lecture directe (pas le cache de productLots) : un lot créé dans le même traitement compte.
		$known = array();
		$res = $this->db->query("SELECT batch FROM ".$this->db->prefix()."product_lot WHERE fk_product = ".((int) $fk_product)." AND entity IN (".getEntity('productlot').")");
		while ($res && ($o = $this->db->fetch_object($res))) {
			$known[MMIInventoryRules::batchKey($o->batch)] = 1;
		}
		$num = $base;
		for ($i = 2; isset($known[MMIInventoryRules::batchKey($num)]); $i++) {
			$num = $base.'-'.$i;
		}
		$warnings[] = 'Aucun lot avec la DDM '.$fr.' : NOUVEAU lot « '.$num.' » — ligne ajoutée à l\'inventaire à l\'application, fiche lot créée seulement à la régularisation (vérifier avant d\'appliquer)';
		return $num;
	}

	/**
	 * Réimport d'une feuille : différences avec ce que son import précédent a apporté (RM4112, demande de
	 * Mathieu du 23/12/2026 — « là ça écrase, j'aimerais voir les modifs de ligne »), pour le passage à blanc.
	 *
	 * Par ligne d'inventaire : 'modifie' (quantité ou DDM changée), 'ajoute' (comptée maintenant, pas la fois
	 * précédente), 'retire' (comptée la fois précédente, plus maintenant : sa saisie sera annulée),
	 * 'nouveau' (ligne à créer : lot absent de la photo), 'inchange'.
	 *
	 * @param  array $entries Entrées de analyse()
	 * @return array|null     null si ce n'est pas le réimport d'une feuille ;
	 *                        sinon array('counts' => kind => n, 'rows' => liste de array(kind, ref, batch, old_qty,
	 *                        new_qty, old_ddm, new_ddm, lineid))
	 */
	public function diffWithPrevious($entries)
	{
		if (!$this->sheetNum || !$this->replaced) {
			return null;
		}
		require_once __DIR__.'/mmiinventory_sheet.class.php';
		$sh = new MMIInventorySheet($this->inv);
		$prev = $sh->sheetCounts($this->sheetCode);
		$new = array();
		$created = array();
		foreach ($entries as $e) {
			if ($e['status'] === self::APPLIED && $e['lineid']) {
				$id = (int) $e['lineid'];
				if (!isset($new[$id])) {
					$new[$id] = array('qty' => 0.0, 'ddm' => '', 'ref' => $e['ref'], 'batch' => (string) $e['batch']);
				}
				$new[$id]['qty'] += (float) $e['qty'];
				if ($e['ddm'] !== '') {
					$new[$id]['ddm'] = $e['ddm'];
				}
			} elseif ($e['status'] === self::CREATED || ($e['status'] === self::APPLIED && !$e['lineid'])) {
				$created[] = $e;
			}
		}
		$rows = array();
		$counts = array('modifie' => 0, 'ajoute' => 0, 'retire' => 0, 'nouveau' => 0, 'inchange' => 0);
		foreach ($new as $id => $n) {
			if (!isset($prev[$id])) {
				$kind = 'ajoute';
				$old = null;
			} else {
				$old = $prev[$id];
				$ddmChanged = $n['ddm'] !== '' && $old['ddm'] !== '' && $n['ddm'] !== $old['ddm'];
				$kind = (abs($n['qty'] - $old['qty']) > 0.0001 || $ddmChanged) ? 'modifie' : 'inchange';
			}
			$counts[$kind]++;
			$rows[] = array('kind' => $kind, 'lineid' => $id, 'ref' => $n['ref'], 'batch' => $n['batch'],
				'old_qty' => $old ? $old['qty'] : null, 'new_qty' => $n['qty'], 'old_ddm' => $old ? $old['ddm'] : '', 'new_ddm' => $n['ddm']);
		}
		foreach ($prev as $id => $old) {
			if (isset($new[$id])) {
				continue;
			}
			$l = $this->inv->getLine($id);
			$counts['retire']++;
			$rows[] = array('kind' => 'retire', 'lineid' => $id, 'ref' => $l ? $l->product_ref : '#'.$id, 'batch' => $l ? (string) $l->batch : '',
				'old_qty' => $old['qty'], 'new_qty' => null, 'old_ddm' => $old['ddm'], 'new_ddm' => '');
		}
		foreach ($created as $e) {
			$counts['nouveau']++;
			$rows[] = array('kind' => 'nouveau', 'lineid' => 0, 'ref' => $e['ref'], 'batch' => (string) $e['batch'],
				'old_qty' => null, 'new_qty' => (float) $e['qty'], 'old_ddm' => '', 'new_ddm' => $e['ddm']);
		}
		$order = array('retire' => 0, 'modifie' => 1, 'nouveau' => 2, 'ajoute' => 3, 'inchange' => 4);
		usort($rows, function ($a, $b) use ($order) {
			return $order[$a['kind']] === $order[$b['kind']] ? strcmp($a['ref'].$a['batch'], $b['ref'].$b['batch']) : $order[$a['kind']] - $order[$b['kind']];
		});
		return array('counts' => $counts, 'rows' => $rows);
	}

	public function apply($user, $entries, $importRef)
	{
		$inv = $this->inv;
		if ($inv->state !== MMIInventory::STATE_COUNTING) {
			$this->error = 'L\'inventaire n\'est pas en comptage : import refusé';
			return -1;
		}
		$this->db->begin();
		$created = array();
		$touched = array();
		$n = 0;
		if ($this->sheetNum) {
			// Feuille réimportée : les saisies de son précédent import sont remplacées (annulées, tracées).
			$p = $this->db->prefix();
			$like = "import_ref LIKE '".$this->db->escape($this->db->escapeforlike($this->sheetCode)).":%'";
			$res = $this->db->query("SELECT DISTINCT fk_inventorydet FROM ".$p."mmiinventory_count WHERE fk_inventory = ".((int) $inv->id)." AND cancelled = 0 AND ".$like);
			while ($res && ($o = $this->db->fetch_object($res))) {
				$touched[(int) $o->fk_inventorydet] = 1;
			}
			if (!$this->db->query("UPDATE ".$p."mmiinventory_count SET cancelled = 1, date_cancel = '".$this->db->idate(dol_now())."', fk_user_cancel = ".((int) $user->id)." WHERE fk_inventory = ".((int) $inv->id)." AND cancelled = 0 AND ".$like)) {
				$this->error = $this->db->lasterror();
				$this->db->rollback();
				return -1;
			}
			$importRef = $this->sheetCode;
		}
		foreach ($entries as $e) {
			if (!in_array($e['status'], array(self::APPLIED, self::CREATED), true)) {
				continue;
			}
			$lineid = $e['lineid'];
			$key = MMIInventoryRules::lineKey($e['fk_product'], $e['batch']);
			if (!$lineid && isset($created[$key])) {
				$lineid = $created[$key];
			}
			if (!$lineid && $e['create']) {
				$c = $e['create'];
				$lineid = $inv->addLine($user, $e['fk_product'], $c['batch'], MMIInventory::ORIGIN_IMPORT, $c['theo'], $c['fk_lot'], $c['ddm_photo']);
				if ($lineid <= 0) {
					$this->error = 'Ligne '.$e['num'].' : '.$inv->error;
					$this->db->rollback();
					return -1;
				}
				if (!empty($c['warning'])) {
					$this->db->query("UPDATE ".$this->db->prefix()."mmiinventory_line SET warning = '".$this->db->escape(dol_trunc($c['warning'], 250, 'right', 'UTF-8', 1))."' WHERE fk_inventorydet = ".((int) $lineid));
				}
				$created[$key] = $lineid;
			}
			if (!$lineid) {
				$this->error = 'Ligne '.$e['num'].' : ligne d\'inventaire introuvable';
				$this->db->rollback();
				return -1;
			}
			$r = $inv->addCount($user, $lineid, $e['qty'], $e['ddm'], $e['count_ts'], 'import', $importRef.':'.$e['num'], false);
			if ($r <= 0) {
				$this->error = 'Ligne '.$e['num'].' : '.$inv->error;
				$this->db->rollback();
				return -1;
			}
			$touched[$lineid] = 1;
			$n++;
		}
		foreach (array_keys($touched) as $lineid) {
			if ($inv->refreshLine($lineid) < 0) {
				$this->error = $inv->error;
				$this->db->rollback();
				return -1;
			}
		}
		if ($this->sheetNum) {
			$sh = new MMIInventorySheet($inv);
			$sh->markImported($user, $this->sheetNum);
		}
		$this->db->commit();
		return $n;
	}
}
