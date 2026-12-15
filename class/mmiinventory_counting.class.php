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
 * \file    mmiinventory/class/mmiinventory_counting.class.php
 * \ingroup mmiinventory
 * \brief   Écran de comptage (lot 2, chapitre 53 § 4 et § 5.2) : recherche, lots du produit, saisie.
 *
 * Les règles sont celles de l'import (MMIInventoryImport::analyse), appliquées à une seule saisie,
 * avec une différence : là où l'import rejette faute de confirmation (lot d'un autre produit, lot
 * proche), l'écran demande la confirmation au compteur et renvoie le même appel confirmé.
 */

require_once __DIR__.'/mmiinventory.class.php';

/**
 * Comptage à l'écran (multi-compteurs : chaque saisie s'ajoute, rien ne s'écrase).
 */
class MMIInventoryCounting
{
	// Issues d'une saisie
	const OK = 'ok';
	const ERROR = 'erreur';
	const CONFIRM = 'confirmer';

	// Confirmations demandées au compteur
	const CONFIRM_OTHER = 'autre_produit';
	const CONFIRM_SIMILAR = 'lot_proche';

	/** @var MMIInventory */
	public $inv;
	/** @var DoliDB */
	public $db;
	public $error = '';

	/**
	 * @param MMIInventory $inv Inventaire chargé
	 */
	public function __construct($inv)
	{
		$this->inv = $inv;
		$this->db = $inv->db;
	}

	/**
	 * Recherche de produits par référence, libellé ou code-barres.
	 *
	 * Une référence ou un code-barres exact (scan douchette) ne renvoie que ce produit, pour que
	 * l'écran l'ouvre directement. Sinon : recherche partielle, limitée.
	 *
	 * @param  string $q     Saisie
	 * @param  int    $limit Nombre maximal de résultats
	 * @return array         Objets (id, ref, label, barcode, tobatch, exact)
	 */
	public function searchProducts($q, $limit = 20)
	{
		$q = trim((string) $q);
		if ($q === '') {
			return array();
		}
		$p = $this->db->prefix();
		$base = "SELECT p.rowid as id, p.ref, p.label, p.barcode, p.tobatch FROM ".$p."product as p";
		$base .= " WHERE p.entity IN (".getEntity('product').")";
		if (!getDolGlobalString('STOCK_SUPPORTS_SERVICES')) {
			$base .= " AND p.fk_product_type = 0";
		}
		$out = array();
		$e = $this->db->escape($q);
		foreach (array("p.ref = '".$e."'", "p.barcode = '".$e."'") as $where) {
			$res = $this->db->query($base." AND ".$where);
			if ($res && $this->db->num_rows($res) == 1) {
				$o = $this->db->fetch_object($res);
				$o->exact = 1;
				return array($o);
			}
		}
		$like = $this->db->escape($this->db->escapeforlike($q));
		$sql = $base." AND (p.ref LIKE '%".$like."%' OR p.label LIKE '%".$like."%' OR p.barcode LIKE '%".$like."%')";
		$sql .= " ORDER BY p.ref".$this->db->plimit((int) $limit);
		$res = $this->db->query($sql);
		while ($res && ($o = $this->db->fetch_object($res))) {
			$o->exact = 0;
			$out[] = $o;
		}
		return $out;
	}

	/**
	 * Le produit et ses lignes à compter : les lignes de l'inventaire, puis tous les lots connus du
	 * produit qui n'y sont pas encore, y compris ceux à stock 0 (cas le plus fréquent, § 4).
	 *
	 * Ligne de l'inventaire : lineid > 0. Lot connu hors inventaire : lineid = 0, la ligne est
	 * créée à la première saisie. Théorique masqué (null) en comptage aveugle.
	 *
	 * @param  int        $fk_product Produit
	 * @return array|null             array('product' => objet, 'rows' => array, 'blind' => 0|1), null si introuvable
	 */
	public function productView($fk_product)
	{
		$p = $this->db->prefix();
		$res = $this->db->query("SELECT rowid as id, ref, label, barcode, tobatch, fk_product_type FROM ".$p."product WHERE rowid = ".((int) $fk_product)." AND entity IN (".getEntity('product').")");
		$prod = $res ? $this->db->fetch_object($res) : null;
		if (!$prod) {
			$this->error = 'Produit introuvable';
			return null;
		}
		$blind = (int) $this->inv->blind;
		$rows = array();
		$inList = array();
		foreach ($this->inv->getLines(array('fk_product' => $fk_product)) as $l) {
			$inList[MMIInventoryRules::normalizeBatch((string) $l->batch)] = 1;
			$rows[] = array(
				'lineid' => (int) $l->id,
				'batch' => $l->batch,
				'ddm_fiche' => (string) $l->ddm_fiche,
				'ddm_counted' => (string) $l->ddm_counted,
				'qty_theo' => $blind ? null : (float) $l->qty_theo,
				'qty_counted' => $l->qty_counted === null ? null : (float) $l->qty_counted,
				'state' => $l->state,
				'state_label' => MMIInventory::stateLabel($l->state),
				'origin' => $l->origin,
				'message' => (string) ($l->error ? $l->error : $l->warning),
				'counts' => $this->countsOf((int) $l->id),
				'can_count' => ($this->inv->state === MMIInventory::STATE_COUNTING && $l->state !== MMIInventory::LINE_DONE)
					|| ($this->inv->state === MMIInventory::STATE_CONTROL && $l->state === MMIInventory::LINE_RECOUNT),
			);
		}
		if (!empty($prod->tobatch)) {
			// Lots connus hors liste encore susceptibles d'être en rayon : DDM pas dépassée de plus que le
			// délai de sortie automatique de mmiproductdluo (90 j) ; sinon tout l'historique du produit
			// s'affiche et noie les lots en stock. Un lot plus ancien se saisit comme « nouveau lot » : il
			// est retrouvé par son numéro et rattaché à sa fiche (jamais de doublon).
			$ref = $this->inv->date_ref ? $this->inv->date_ref : dol_now();
			$since = $ref - getDolGlobalInt('MMIPRODUCTDLUO_PERIME_ALLONGE', 90) * 86400;
			$res = $this->db->query("SELECT rowid, batch, DATE(sellby) as ddm FROM ".$p."product_lot WHERE fk_product = ".((int) $fk_product)." AND entity IN (".getEntity('productlot').") AND sellby IS NOT NULL AND sellby >= '".$this->db->idate($since)."' ORDER BY sellby, batch");
			while ($res && ($o = $this->db->fetch_object($res))) {
				if (isset($inList[MMIInventoryRules::normalizeBatch((string) $o->batch)])) {
					continue;
				}
				$rows[] = array(
					'lineid' => 0,
					'batch' => $o->batch,
					'ddm_fiche' => (string) $o->ddm,
					'ddm_counted' => '',
					'qty_theo' => null,
					'qty_counted' => null,
					'state' => '',
					'state_label' => 'Hors liste',
					'origin' => '',
					'message' => '',
					'counts' => array(),
					'can_count' => $this->inv->state === MMIInventory::STATE_COUNTING,
				);
			}
		} elseif (!count($rows)) {
			$rows[] = array('lineid' => 0, 'batch' => null, 'ddm_fiche' => '', 'ddm_counted' => '', 'qty_theo' => null,
				'qty_counted' => null, 'state' => '', 'state_label' => 'Hors liste', 'origin' => '', 'message' => '', 'counts' => array(),
				'can_count' => $this->inv->state === MMIInventory::STATE_COUNTING);
		}
		// Lots par DDM (le plus ancien d'abord : c'est l'ordre du rayon), lignes sans DDM à la fin.
		usort($rows, function ($a, $b) {
			$da = $a['ddm_fiche'] !== '' ? $a['ddm_fiche'] : '9999';
			$dbb = $b['ddm_fiche'] !== '' ? $b['ddm_fiche'] : '9999';
			return $da === $dbb ? strcmp((string) $a['batch'], (string) $b['batch']) : strcmp($da, $dbb);
		});
		foreach ($rows as $k => $r) {
			$rows[$k]['ddm_fiche_fr'] = $this->inv->formatDdm($r['ddm_fiche']);
			$rows[$k]['ddm_counted_fr'] = $this->inv->formatDdm($r['ddm_counted']);
		}
		return array('product' => $prod, 'rows' => $rows, 'blind' => $blind);
	}

	/**
	 * Saisies d'une ligne, mises en forme pour l'écran.
	 *
	 * @param  int   $lineid Ligne
	 * @return array
	 */
	public function countsOf($lineid)
	{
		$out = array();
		foreach ($this->inv->getCounts($lineid) as $c) {
			$out[] = array(
				'id' => (int) $c->rowid,
				'qty' => (float) $c->qty,
				'ddm' => $this->inv->formatDdm(substr((string) $c->ddm, 0, 10)),
				'date' => dol_print_date($this->db->jdate($c->date_count), 'dayhour'),
				'login' => (string) $c->login,
				'source' => $c->source,
				'cancelled' => (int) $c->cancelled,
			);
		}
		return $out;
	}

	/**
	 * Enregistre une saisie.
	 *
	 * Données : lineid (ligne existante, toujours privilégiée — jamais une position à l'écran), ou
	 * fk_product + batch (lot connu hors liste, nouveau lot, produit sans lots hors liste) ; qty ;
	 * ddm (JJ/MM/AAAA ou MM/AAAA, obligatoire pour un lot inconnu) ; confirm (liste des
	 * confirmations données : autre_produit, lot_proche).
	 *
	 * @param  User  $user Compteur
	 * @param  array $data Données saisies
	 * @return array       status (ok | erreur | confirmer), message, confirm, lineid, countid
	 */
	public function save($user, $data)
	{
		$inv = $this->inv;
		$r = array('status' => self::ERROR, 'message' => '', 'confirm' => '', 'lineid' => 0, 'countid' => 0);
		$recount = false;
		if ($inv->state === MMIInventory::STATE_CONTROL && !empty($data['lineid'])) {
			$l = $inv->getLine((int) $data['lineid']);
			$recount = ($l && $l->state === MMIInventory::LINE_RECOUNT);
		}
		if ($inv->state !== MMIInventory::STATE_COUNTING && !$recount) {
			$r['message'] = 'L\'inventaire n\'est pas en comptage : saisie refusée';
			return $r;
		}
		$q = MMIInventoryRules::parseQty(isset($data['qty']) ? $data['qty'] : '');
		if ($q['error'] !== '') {
			$r['message'] = ucfirst($q['error']);
			return $r;
		}
		$d = MMIInventoryRules::parseDdm(isset($data['ddm']) ? $data['ddm'] : '');
		if ($d['error'] !== '') {
			$r['message'] = $d['error'];
			return $r;
		}
		$ddm = $d['date'];
		$confirm = isset($data['confirm']) ? (array) $data['confirm'] : array();
		$source = (isset($data['source']) && $data['source'] === 'scan') ? 'scan' : 'ecran';

		$lineid = !empty($data['lineid']) ? (int) $data['lineid'] : 0;
		$create = null;
		if ($lineid > 0) {
			$line = $inv->getLine($lineid);
			if (!$line) {
				$r['message'] = 'Ligne introuvable dans cet inventaire';
				return $r;
			}
			if ($line->state === MMIInventory::LINE_DONE) {
				$r['message'] = 'Ligne déjà régularisée';
				return $r;
			}
		} else {
			$fk_product = !empty($data['fk_product']) ? (int) $data['fk_product'] : 0;
			$res = $this->db->query("SELECT rowid, ref, tobatch, fk_product_type FROM ".$this->db->prefix()."product WHERE rowid = ".$fk_product." AND entity IN (".getEntity('product').")");
			$prod = $res ? $this->db->fetch_object($res) : null;
			if (!$prod) {
				$r['message'] = 'Produit introuvable';
				return $r;
			}
			$batch = MMIInventoryRules::normalizeBatch(isset($data['batch']) ? $data['batch'] : '');
			if (!empty($prod->tobatch)) {
				if ($batch === '') {
					$r['message'] = 'Produit géré par lots : saisir le lot';
					return $r;
				}
			} else {
				if ($batch !== '') {
					$r['message'] = 'Produit non géré par lots : pas de numéro de lot';
					return $r;
				}
				$batch = null;
			}
			$lineid = $inv->findLine($fk_product, $batch);
			if (!$lineid) {
				$create = $this->planLine($fk_product, $batch, $ddm, $confirm, $r);
				if ($create === null) {
					return $r;
				}
			}
		}

		$this->db->begin();
		if (!$lineid) {
			$lineid = $inv->addLine($user, $create['fk_product'], $create['batch'], MMIInventory::ORIGIN_COUNT, $create['theo'], $create['fk_lot'], $create['ddm_photo']);
			if ($lineid <= 0) {
				$this->db->rollback();
				$r['message'] = $inv->error;
				return $r;
			}
			if ($create['warning'] !== '') {
				$this->db->query("UPDATE ".$this->db->prefix()."mmiinventory_line SET warning = '".$this->db->escape(dol_trunc($create['warning'], 250, 'right', 'UTF-8', 1))."' WHERE fk_inventorydet = ".((int) $lineid));
			}
		}
		$countid = $inv->addCount($user, $lineid, $q['qty'], $ddm, dol_now(), $source);
		if ($countid <= 0) {
			$this->db->rollback();
			$r['message'] = $inv->error;
			return $r;
		}
		$this->db->commit();

		$line = $inv->getLine($lineid);
		$r['status'] = self::OK;
		$r['lineid'] = (int) $lineid;
		$r['countid'] = (int) $countid;
		$r['message'] = $create ? $create['message'] : 'Saisie enregistrée';
		if ($line && $line->state === MMIInventory::LINE_CONFLICT) {
			$r['message'] .= ' — '.$line->error.' (à trancher au contrôle)';
		}
		return $r;
	}

	/**
	 * Ligne à créer pour un produit et un lot absents de l'inventaire (règles du § 4).
	 *
	 * @param  int         $fk_product Produit
	 * @param  string|null $batch      Lot normalisé (null : produit sans lots)
	 * @param  string      $ddm        DDM saisie (AAAA-MM-JJ) ou ''
	 * @param  array       $confirm    Confirmations données
	 * @param  array       $r          Réponse, complétée en cas de refus ou de confirmation à demander
	 * @return array|null              Ligne à créer, null si refus ou confirmation à demander
	 */
	protected function planLine($fk_product, $batch, $ddm, $confirm, &$r)
	{
		$inv = $this->inv;
		$plan = array('fk_product' => (int) $fk_product, 'batch' => $batch, 'fk_lot' => null, 'ddm_photo' => '', 'theo' => 0.0, 'warning' => '', 'message' => '');
		if ($batch === null) {
			$plan['theo'] = $inv->lotQtyAt($fk_product, null, $inv->date_ref);
			$plan['message'] = 'Produit absent de la liste : ligne ajoutée';
			return $plan;
		}
		$lot = $inv->findLot($fk_product, $batch);
		if ($lot) {
			// Lot connu absent de la liste : ajouté sur le bon produit, avec le numéro exact de la fiche.
			$plan['batch'] = $lot->batch;
			$plan['fk_lot'] = (int) $lot->rowid;
			$plan['ddm_photo'] = (string) $lot->ddm;
			$plan['theo'] = $inv->lotQtyAt($fk_product, $lot->batch, $inv->date_ref);
			$plan['message'] = 'Lot connu absent de la liste : ligne ajoutée';
			return $plan;
		}
		$others = $inv->lotOtherProducts($fk_product, $batch);
		if (count($others) && !in_array(self::CONFIRM_OTHER, $confirm, true)) {
			$refs = array();
			foreach ($others as $o) {
				$refs[] = $o->ref;
			}
			$r['status'] = self::CONFIRM;
			$r['confirm'] = self::CONFIRM_OTHER;
			$r['message'] = 'Le lot « '.$batch.' » est connu sous un autre produit ('.implode(', ', $refs).'). Vérifier l\'étiquette : confirmer pour le créer quand même sur ce produit ?';
			return null;
		}
		if ($ddm === '') {
			$r['message'] = 'Lot inconnu « '.$batch.' » : DDM obligatoire (JJ/MM/AAAA, ou MM/AAAA = dernier jour du mois)';
			return null;
		}
		$similar = MMIInventoryRules::similarBatches($batch, $inv->productLots($fk_product));
		if (count($similar) && !in_array(self::CONFIRM_SIMILAR, $confirm, true)) {
			$r['status'] = self::CONFIRM;
			$r['confirm'] = self::CONFIRM_SIMILAR;
			$r['message'] = 'Lot proche existant pour ce produit : '.implode(', ', $similar).'. S\'agit-il bien d\'un autre lot ? Confirmer pour créer « '.$batch.' ».';
			return null;
		}
		$plan['warning'] = count($similar) ? 'Lot proche : '.implode(', ', $similar).' (création confirmée)' : (count($others) ? 'Lot aussi connu sous un autre produit (confirmé)' : '');
		$plan['message'] = 'Nouveau lot ajouté, fiche lot créée à la régularisation avec la DDM '.$inv->formatDdm($ddm);
		return $plan;
	}

	/**
	 * Annule une saisie (elle reste tracée).
	 *
	 * @param  User  $user    Auteur
	 * @param  int   $countid Saisie
	 * @return array          status, message, lineid
	 */
	public function cancel($user, $countid)
	{
		$r = array('status' => self::ERROR, 'message' => '', 'lineid' => 0);
		if ($this->inv->state !== MMIInventory::STATE_COUNTING) {
			$r['message'] = 'L\'inventaire n\'est pas en comptage : annulation refusée';
			return $r;
		}
		$res = $this->db->query("SELECT fk_inventorydet FROM ".$this->db->prefix()."mmiinventory_count WHERE rowid = ".((int) $countid)." AND fk_inventory = ".((int) $this->inv->id));
		$o = $res ? $this->db->fetch_object($res) : null;
		if ($this->inv->cancelCount($user, $countid) <= 0) {
			$r['message'] = $this->inv->error;
			return $r;
		}
		$r['status'] = self::OK;
		$r['message'] = 'Saisie annulée';
		$r['lineid'] = $o ? (int) $o->fk_inventorydet : 0;
		return $r;
	}
}
