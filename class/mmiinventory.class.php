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
 * \file    mmiinventory/class/mmiinventory.class.php
 * \ingroup mmiinventory
 * \brief   Inventaire mmiinventory : inventaire du cœur + complément du module (D063).
 *
 * L'inventaire et ses lignes sont dans llx_inventory / llx_inventorydet (classes Inventory et
 * InventoryLine du cœur). Le module n'écrit que les colonnes du cœur — jamais celles ajoutées par
 * le module ATM (date_cre, date_maj, per_batch, lot, new_pmp…) — et n'appelle pas la validation
 * du cœur (Inventory::validate), qui efface les lignes et recalcule l'écart contre le stock courant.
 * Ce que le cœur ne porte pas est dans llx_mmiinventory_inventory / _line / _count.
 */

require_once DOL_DOCUMENT_ROOT.'/product/inventory/class/inventory.class.php';
require_once DOL_DOCUMENT_ROOT.'/product/stock/class/productlot.class.php';
require_once __DIR__.'/mmiinventory_rules.class.php';

/**
 * Inventaire géré par mmiinventory.
 */
class MMIInventory
{
	// États de l'inventaire (chapitre 53 § 1-2)
	const STATE_DRAFT = 'brouillon';
	const STATE_COUNTING = 'comptage';
	const STATE_CONTROL = 'controle';
	const STATE_DONE = 'regularise';
	const STATE_CANCELED = 'annule';

	// États de ligne
	const LINE_TODO = 'a_compter';
	const LINE_COUNTED = 'compte';
	const LINE_CONFLICT = 'conflit_ddm';
	const LINE_OTHERPRODUCT = 'autre_produit';
	const LINE_ERROR = 'erreur';
	const LINE_DONE = 'regularise';
	const LINE_IGNORED = 'ignore';
	const LINE_RECOUNT = 'a_recompter';

	// Origines de ligne
	const ORIGIN_PHOTO = 'photo';
	const ORIGIN_COUNT = 'comptage';
	const ORIGIN_IMPORT = 'import';

	/** @var DoliDB */
	public $db;
	/** @var int llx_inventory.rowid */
	public $id = 0;
	/** @var Inventory Inventaire du cœur */
	public $inventory;
	/** @var int llx_mmiinventory_inventory.rowid */
	public $extid = 0;
	public $ref = '';
	public $title = '';
	public $fk_warehouse = 0;
	/** @var int|null Instant de référence (timestamp) — D064 */
	public $date_ref = null;
	public $include_zero = 0;
	public $uncounted_mode = 'zero';
	public $blind = 0;
	public $state = self::STATE_DRAFT;
	public $inventorycode = '';
	public $date_start = null;
	public $date_control = null;
	public $date_regul = null;
	public $datec = null;
	public $error = '';
	public $errors = array();

	/** @var array Cache des lots connus par produit */
	protected $lotCache = array();

	/**
	 * @param DoliDB $db Base
	 */
	public function __construct($db)
	{
		$this->db = $db;
	}

	/**
	 * Un inventaire du cœur est-il géré par mmiinventory ?
	 *
	 * @param  DoliDB $db           Base
	 * @param  int    $fk_inventory llx_inventory.rowid
	 * @return bool
	 */
	public static function isManaged($db, $fk_inventory)
	{
		if (!($fk_inventory > 0)) {
			return false;
		}
		$res = $db->query("SELECT rowid FROM ".$db->prefix()."mmiinventory_inventory WHERE fk_inventory = ".((int) $fk_inventory));
		return ($res && $db->num_rows($res) > 0);
	}

	/**
	 * Charge un inventaire.
	 *
	 * @param  int $id llx_inventory.rowid
	 * @return int     1 si trouvé, 0 si absent ou non géré par le module, -1 si erreur
	 */
	public function fetch($id)
	{
		$this->inventory = new Inventory($this->db);
		$r = $this->inventory->fetch($id);
		if ($r <= 0) {
			$this->error = $this->inventory->error;
			return $r < 0 ? -1 : 0;
		}
		$sql = "SELECT * FROM ".$this->db->prefix()."mmiinventory_inventory WHERE fk_inventory = ".((int) $id);
		$res = $this->db->query($sql);
		if (!$res) {
			$this->error = $this->db->lasterror();
			return -1;
		}
		$o = $this->db->fetch_object($res);
		if (!$o) {
			return 0;
		}
		$this->id = (int) $id;
		$this->extid = (int) $o->rowid;
		$this->ref = $this->inventory->ref;
		$this->title = $this->inventory->title;
		$this->fk_warehouse = (int) $this->inventory->fk_warehouse;
		$this->date_ref = $o->date_ref ? $this->db->jdate($o->date_ref) : null;
		$this->include_zero = (int) $o->include_zero;
		$this->uncounted_mode = $o->uncounted_mode;
		$this->blind = (int) $o->blind;
		$this->state = $o->state;
		$this->inventorycode = (string) $o->inventorycode;
		$this->date_start = $o->date_start ? $this->db->jdate($o->date_start) : null;
		$this->date_control = $o->date_control ? $this->db->jdate($o->date_control) : null;
		$this->date_regul = $o->date_regul ? $this->db->jdate($o->date_regul) : null;
		$this->datec = $o->datec ? $this->db->jdate($o->datec) : null;
		return 1;
	}

	/**
	 * Crée un inventaire en brouillon (aucune ligne).
	 *
	 * @param  User   $user         Auteur
	 * @param  string $title        Libellé
	 * @param  int    $fk_warehouse Entrepôt du périmètre
	 * @param  array  $options      include_zero (0|1), uncounted_mode ('zero'|'ignore'), blind (0|1)
	 * @return int                  llx_inventory.rowid, <0 si erreur
	 */
	public function create($user, $title, $fk_warehouse, $options = array())
	{
		global $conf;
		$this->errors = array();
		if (!($fk_warehouse > 0)) {
			$this->error = 'Entrepôt obligatoire';
			return -1;
		}
		$mode = isset($options['uncounted_mode']) ? $options['uncounted_mode'] : getDolGlobalString('MMIINVENTORY_UNCOUNTED_DEFAULT', 'zero');
		if (!in_array($mode, array('zero', 'ignore'), true)) {
			$mode = 'zero';
		}
		$now = dol_now();

		$this->db->begin();

		$inv = new Inventory($this->db);
		// Référence provisoire unique, remplacée par INVMMI<id> une fois l'id connu.
		$inv->ref = 'PROV'.substr(md5(uniqid('', true)), 0, 12);
		$inv->title = trim($title) !== '' ? trim($title) : 'Inventaire '.dol_print_date($now, 'day');
		$inv->fk_warehouse = (int) $fk_warehouse;
		$inv->status = Inventory::STATUS_DRAFT;
		$inv->entity = $conf->entity;
		$inv->date_creation = $now;	// sinon la colonne du cœur reste vide (liste des inventaires du cœur)
		$id = $inv->create($user);
		if ($id <= 0) {
			$this->error = $inv->error ? $inv->error : implode(', ', $inv->errors);
			$this->db->rollback();
			return -1;
		}
		$inv->ref = 'INVMMI'.sprintf('%05d', $id);
		if ($inv->update($user) <= 0) {
			$this->error = $inv->error ? $inv->error : implode(', ', $inv->errors);
			$this->db->rollback();
			return -1;
		}

		$sql = "INSERT INTO ".$this->db->prefix()."mmiinventory_inventory";
		$sql .= " (entity, fk_inventory, include_zero, uncounted_mode, blind, state, inventorycode, datec)";
		$sql .= " VALUES (".((int) $conf->entity).", ".((int) $id).", ".(empty($options['include_zero']) ? 0 : 1).",";
		$sql .= " '".$this->db->escape($mode)."', ".(empty($options['blind']) ? 0 : 1).", '".self::STATE_DRAFT."',";
		$sql .= " '".$this->db->escape('INV-'.$inv->ref)."', '".$this->db->idate($now)."')";
		if (!$this->db->query($sql)) {
			$this->error = $this->db->lasterror();
			$this->db->rollback();
			return -1;
		}
		$this->db->commit();

		return $this->fetch($id) > 0 ? $id : -1;
	}

	/**
	 * Démarre le comptage : l'instant de référence est fixé maintenant (D064) et la photo du stock
	 * par lot est prise à cet instant (F001).
	 *
	 * @param  User  $user Auteur
	 * @return array|int   Compte rendu de la photo (lines, batches, zero, anomalies[]) ou <0 si erreur
	 */
	public function start($user)
	{
		if ($this->state !== self::STATE_DRAFT) {
			$this->error = 'Seul un inventaire en brouillon peut être démarré';
			return -1;
		}
		$now = dol_now();
		$this->db->begin();
		$report = $this->takePhoto($user, $now);
		if (!is_array($report)) {
			$this->db->rollback();
			return -1;
		}
		$sql = "UPDATE ".$this->db->prefix()."mmiinventory_inventory SET date_ref = '".$this->db->idate($now)."',";
		$sql .= " state = '".self::STATE_COUNTING."', date_start = '".$this->db->idate($now)."', fk_user_start = ".((int) $user->id);
		$sql .= " WHERE rowid = ".((int) $this->extid);
		if (!$this->db->query($sql)) {
			$this->error = $this->db->lasterror();
			$this->db->rollback();
			return -1;
		}
		// Date de valeur de l'inventaire du cœur = instant de référence (colonne du cœur date_inventory).
		$this->inventory->date_inventory = $now;
		if ($this->inventory->update($user) <= 0) {
			$this->error = $this->inventory->error ? $this->inventory->error : implode(', ', $this->inventory->errors);
			$this->db->rollback();
			return -1;
		}
		// Statut du cœur « validé » (en cours), sans déclencher INVENTORY_VALIDATED : ce n'est pas
		// la validation du cœur, qui aurait refait sa propre photo.
		if ($this->inventory->setStatut(Inventory::STATUS_VALIDATED, null, '', '', 'status') < 0) {
			$this->error = $this->inventory->error;
			$this->db->rollback();
			return -1;
		}
		$this->db->commit();
		$this->fetch($this->id);
		return $report;
	}

	/**
	 * Photo du stock par lot de l'entrepôt à l'instant de référence.
	 *
	 * Une ligne par produit × lot en stock (qté ≠ 0, négatif compris), avec la DDM de la fiche lot ;
	 * une ligne par produit sans lots en stock ; si demandé, une ligne à 0 par produit sans lots et
	 * sans stock. Kits et services exclus, comme dans le cœur.
	 *
	 * @param  User      $user Auteur
	 * @param  int       $now  Instant de référence
	 * @return array|int       Compte rendu ou -1
	 */
	protected function takePhoto($user, $now)
	{
		$report = array('lines' => 0, 'batches' => 0, 'zero' => 0, 'anomalies' => array());
		$p = $this->db->prefix();
		$sql = "SELECT ps.fk_product, ps.reel, pb.batch, pb.qty, p.ref as product_ref, p.tobatch,";
		$sql .= " pl.rowid as lot_id, pl.batch as lot_batch, DATE(pl.sellby) as ddm";
		$sql .= " FROM ".$p."product_stock as ps";
		$sql .= " INNER JOIN ".$p."product as p ON p.rowid = ps.fk_product";
		$sql .= " LEFT JOIN ".$p."product_batch as pb ON pb.fk_product_stock = ps.rowid";
		$sql .= " LEFT JOIN ".$p."product_lot as pl ON pl.fk_product = ps.fk_product AND pl.batch = pb.batch";
		$sql .= " WHERE ps.fk_entrepot = ".((int) $this->fk_warehouse);
		$sql .= " AND p.entity IN (".getEntity('product').")";
		$sql .= $this->sqlStockableProduct('p');
		$sql .= " ORDER BY p.ref, pb.batch";
		$res = $this->db->query($sql);
		if (!$res) {
			$this->error = $this->db->lasterror();
			return -1;
		}
		$seen = array();
		while ($o = $this->db->fetch_object($res)) {
			if (!empty($o->tobatch)) {
				if ($o->batch === null || $o->batch === '') {
					if ((float) $o->reel != 0) {
						$report['anomalies'][] = $o->product_ref.' : stock '.$o->reel.' sans détail par lot';
					}
					continue;
				}
				if ((float) $o->qty == 0) {
					continue;
				}
				$batch = $o->lot_batch !== null ? $o->lot_batch : $o->batch;
				if ($o->lot_id === null) {
					$report['anomalies'][] = $o->product_ref.' lot '.$o->batch.' : en stock sans fiche lot';
				} elseif (empty($o->ddm)) {
					$report['anomalies'][] = $o->product_ref.' lot '.$o->batch.' : fiche lot sans DDM';
				}
				$r = $this->addLine($user, (int) $o->fk_product, $batch, self::ORIGIN_PHOTO, (float) $o->qty, $o->lot_id, (string) $o->ddm, $now);
				if ($r <= 0) {
					return -1;
				}
				$report['lines']++;
				$report['batches']++;
			} else {
				if ((float) $o->reel == 0 || isset($seen[$o->fk_product])) {
					continue;
				}
				$seen[$o->fk_product] = 1;
				$r = $this->addLine($user, (int) $o->fk_product, null, self::ORIGIN_PHOTO, (float) $o->reel, null, '', $now);
				if ($r <= 0) {
					return -1;
				}
				$report['lines']++;
			}
		}
		if ($this->include_zero) {
			// Produits sans lots, achetables ou vendables, sans stock dans l'entrepôt. Les produits à
			// lots sans stock n'ont pas de ligne : leurs lots s'ajoutent au comptage (lot manquant).
			$sql = "SELECT p.rowid FROM ".$p."product as p";
			$sql .= " WHERE p.entity IN (".getEntity('product').") AND (p.tobatch = 0 OR p.tobatch IS NULL)";
			$sql .= " AND (p.tosell = 1 OR p.tobuy = 1)";
			$sql .= $this->sqlStockableProduct('p');
			$sql .= " AND NOT EXISTS (SELECT ps.rowid FROM ".$p."product_stock as ps WHERE ps.fk_product = p.rowid";
			$sql .= " AND ps.fk_entrepot = ".((int) $this->fk_warehouse)." AND ps.reel <> 0)";
			$res = $this->db->query($sql);
			if (!$res) {
				$this->error = $this->db->lasterror();
				return -1;
			}
			while ($o = $this->db->fetch_object($res)) {
				$r = $this->addLine($user, (int) $o->rowid, null, self::ORIGIN_PHOTO, 0, null, '', $now);
				if ($r <= 0) {
					return -1;
				}
				$report['lines']++;
				$report['zero']++;
			}
		}
		return $report;
	}

	/**
	 * Filtre SQL des produits inventoriés : produits (pas services sauf STOCK_SUPPORTS_SERVICES),
	 * hors kits (seuls les composants se comptent), comme la photo du cœur.
	 *
	 * @param  string $alias Alias de llx_product
	 * @return string        SQL (commence par « AND »)
	 */
	public function sqlStockableProduct($alias)
	{
		$sql = '';
		if (!getDolGlobalString('STOCK_SUPPORTS_SERVICES')) {
			$sql .= " AND ".$alias.".fk_product_type = 0";
		}
		if (getDolGlobalInt('PRODUIT_SOUSPRODUITS')) {
			$sql .= " AND NOT EXISTS (SELECT pa.rowid FROM ".$this->db->prefix()."product_association as pa WHERE pa.fk_product_pere = ".$alias.".rowid)";
		}
		return $sql;
	}

	/**
	 * Ajoute une ligne (produit × entrepôt × lot) : ligne du cœur par InventoryLine, puis complément.
	 * Ne crée jamais de doublon : renvoie la ligne existante si elle est déjà là.
	 *
	 * @param  User        $user      Auteur
	 * @param  int         $fk_product Produit
	 * @param  string|null $batch     Lot (null : produit sans lots)
	 * @param  string      $origin    photo | comptage | import
	 * @param  float       $qty_theo  Théorique à l'instant de référence
	 * @param  int|null    $fk_lot    Fiche lot
	 * @param  string      $ddm_photo DDM de la fiche lot (AAAA-MM-JJ)
	 * @param  int|null    $now       Date de création
	 * @return int                    Identifiant de ligne (llx_inventorydet.rowid), <0 si erreur
	 */
	public function addLine($user, $fk_product, $batch, $origin, $qty_theo, $fk_lot = null, $ddm_photo = '', $now = null)
	{
		global $conf;
		$existing = $this->findLine($fk_product, $batch);
		if ($existing > 0) {
			return $existing;
		}
		$now = $now ? $now : dol_now();
		$batch = ($batch === null || $batch === '') ? null : (string) $batch;

		$line = new InventoryLine($this->db);
		$line->fk_inventory = $this->id;
		$line->fk_warehouse = $this->fk_warehouse;
		$line->fk_product = (int) $fk_product;
		$line->batch = $batch;
		$line->datec = $now;
		$line->qty_stock = (float) $qty_theo;
		$line->qty_view = null;
		$line->qty_regulated = null;
		$lineid = $line->create($user);
		if ($lineid <= 0) {
			$this->error = $line->error ? $line->error : implode(', ', $line->errors);
			return -1;
		}
		$sql = "INSERT INTO ".$this->db->prefix()."mmiinventory_line";
		$sql .= " (entity, fk_inventory, fk_inventorydet, fk_product, fk_warehouse, batch, fk_product_lot, ddm_photo, qty_theo, origin, state, datec)";
		$sql .= " VALUES (".((int) $conf->entity).", ".((int) $this->id).", ".((int) $lineid).", ".((int) $fk_product).", ".((int) $this->fk_warehouse).",";
		$sql .= " ".($batch === null ? "NULL" : "'".$this->db->escape($batch)."'").",";
		$sql .= " ".($fk_lot > 0 ? ((int) $fk_lot) : "NULL").",";
		$sql .= " ".($ddm_photo ? "'".$this->db->escape($ddm_photo)."'" : "NULL").",";
		$sql .= " ".((float) $qty_theo).", '".$this->db->escape($origin)."', '".self::LINE_TODO."', '".$this->db->idate($now)."')";
		if (!$this->db->query($sql)) {
			$this->error = $this->db->lasterror();
			return -1;
		}
		return (int) $lineid;
	}

	/**
	 * Ligne existante pour un produit et un lot (lot comparé sans tenir compte de la casse).
	 *
	 * @param  int         $fk_product Produit
	 * @param  string|null $batch      Lot
	 * @return int                     Identifiant de ligne, 0 si absente
	 */
	public function findLine($fk_product, $batch)
	{
		$sql = "SELECT fk_inventorydet FROM ".$this->db->prefix()."mmiinventory_line";
		$sql .= " WHERE fk_inventory = ".((int) $this->id)." AND fk_product = ".((int) $fk_product);
		if ($batch === null || $batch === '') {
			$sql .= " AND (batch IS NULL OR batch = '')";
		} else {
			$sql .= " AND UPPER(batch) = '".$this->db->escape(MMIInventoryRules::normalizeBatch($batch))."'";
		}
		$res = $this->db->query($sql);
		if ($res && ($o = $this->db->fetch_object($res))) {
			return (int) $o->fk_inventorydet;
		}
		return 0;
	}

	/**
	 * Lignes de l'inventaire, avec produit, fiche lot (DDM actuelle) et colonnes du cœur.
	 *
	 * @param  array $filters state (string|array), origin (string|array), lineid (int), fk_product (int)
	 * @return array          Objets ligne ; ->id = llx_inventorydet.rowid
	 */
	public function getLines($filters = array())
	{
		$p = $this->db->prefix();
		$sql = "SELECT l.*, l.fk_inventorydet as id, d.qty_stock, d.qty_view, d.qty_regulated,";
		$sql .= " p.ref as product_ref, p.label as product_label, p.pmp as product_pmp, p.tobatch,";
		$sql .= " pl.rowid as lot_id, DATE(pl.sellby) as ddm_fiche";
		$sql .= " FROM ".$p."mmiinventory_line as l";
		$sql .= " INNER JOIN ".$p."inventorydet as d ON d.rowid = l.fk_inventorydet";
		$sql .= " INNER JOIN ".$p."product as p ON p.rowid = l.fk_product";
		$sql .= " LEFT JOIN ".$p."product_lot as pl ON pl.fk_product = l.fk_product AND pl.batch = l.batch";
		$sql .= " WHERE l.fk_inventory = ".((int) $this->id);
		foreach (array('state', 'origin') as $f) {
			if (!empty($filters[$f])) {
				$vals = array();
				foreach ((array) $filters[$f] as $v) {
					$vals[] = "'".$this->db->escape($v)."'";
				}
				$sql .= " AND l.".$f." IN (".implode(',', $vals).")";
			}
		}
		if (!empty($filters['lineid'])) {
			$sql .= " AND l.fk_inventorydet = ".((int) $filters['lineid']);
		}
		if (!empty($filters['fk_product'])) {
			$sql .= " AND l.fk_product = ".((int) $filters['fk_product']);
		}
		$sql .= " ORDER BY p.ref, l.batch";
		$out = array();
		$res = $this->db->query($sql);
		if (!$res) {
			$this->error = $this->db->lasterror();
			return $out;
		}
		while ($o = $this->db->fetch_object($res)) {
			$o->date_counted_ts = $o->date_counted ? $this->db->jdate($o->date_counted) : null;
			$out[] = $o;
		}
		return $out;
	}

	/**
	 * Une ligne.
	 *
	 * @param  int         $lineid llx_inventorydet.rowid
	 * @return object|null
	 */
	public function getLine($lineid)
	{
		$l = $this->getLines(array('lineid' => $lineid));
		return count($l) ? $l[0] : null;
	}

	/**
	 * Enregistre une saisie de comptage sur une ligne, puis recalcule la ligne.
	 *
	 * @param  User   $user       Compteur
	 * @param  int    $lineid     Ligne (llx_inventorydet.rowid) — jamais une position à l'écran
	 * @param  float  $qty        Quantité comptée (≥ 0)
	 * @param  string $ddm        DDM saisie (AAAA-MM-JJ) ou ''
	 * @param  int    $count_ts   Date-heure du comptage
	 * @param  string $source     ecran | scan | import
	 * @param  string $import_ref Fichier et ligne d'origine
	 * @param  bool   $refresh    Recalculer la ligne tout de suite
	 * @return int                Identifiant de saisie, <0 si erreur
	 */
	public function addCount($user, $lineid, $qty, $ddm, $count_ts, $source = 'ecran', $import_ref = '', $refresh = true)
	{
		global $conf;
		$line = $this->getLine($lineid);
		// En contrôle, seules les lignes remises à recompter acceptent une saisie (chapitre 53 § 2).
		if ($this->state !== self::STATE_COUNTING && !($this->state === self::STATE_CONTROL && $line && $line->state === self::LINE_RECOUNT)) {
			$this->error = 'Saisie refusée : l\'inventaire n\'est pas en comptage';
			return -1;
		}
		if (!$line) {
			$this->error = 'Ligne '.$lineid.' introuvable dans l\'inventaire';
			return -1;
		}
		if ($line->state === self::LINE_DONE) {
			$this->error = 'Ligne déjà régularisée';
			return -1;
		}
		if ($qty < 0) {
			$this->error = 'Quantité négative';
			return -1;
		}
		$now = dol_now();
		$sql = "INSERT INTO ".$this->db->prefix()."mmiinventory_count";
		$sql .= " (entity, fk_inventory, fk_inventorydet, qty, ddm, date_count, source, import_ref, fk_user_author, datec)";
		$sql .= " VALUES (".((int) $conf->entity).", ".((int) $this->id).", ".((int) $lineid).", ".((float) $qty).",";
		$sql .= " ".($ddm ? "'".$this->db->escape($ddm)."'" : "NULL").", '".$this->db->idate($count_ts ? $count_ts : $now)."',";
		$sql .= " '".$this->db->escape($source)."', ".($import_ref !== '' ? "'".$this->db->escape(dol_trunc($import_ref, 120, 'right', 'UTF-8', 1))."'" : "NULL").",";
		$sql .= " ".((int) $user->id).", '".$this->db->idate($now)."')";
		if (!$this->db->query($sql)) {
			$this->error = $this->db->lasterror();
			return -1;
		}
		$id = $this->db->last_insert_id($this->db->prefix()."mmiinventory_count");
		if ($refresh && $this->refreshLine($lineid) < 0) {
			return -1;
		}
		return $id;
	}

	/**
	 * Annule une saisie (elle reste tracée), puis recalcule la ligne.
	 *
	 * @param  User $user    Auteur
	 * @param  int  $countid Saisie
	 * @return int           1 si OK, <0 si erreur
	 */
	public function cancelCount($user, $countid)
	{
		$res = $this->db->query("SELECT fk_inventorydet FROM ".$this->db->prefix()."mmiinventory_count WHERE rowid = ".((int) $countid)." AND fk_inventory = ".((int) $this->id)." AND cancelled = 0");
		$o = $res ? $this->db->fetch_object($res) : null;
		if (!$o) {
			$this->error = 'Saisie introuvable ou déjà annulée';
			return -1;
		}
		$line = $this->getLine($o->fk_inventorydet);
		if ($line && $line->state === self::LINE_DONE) {
			$this->error = 'Ligne déjà régularisée';
			return -1;
		}
		$sql = "UPDATE ".$this->db->prefix()."mmiinventory_count SET cancelled = 1, date_cancel = '".$this->db->idate(dol_now())."', fk_user_cancel = ".((int) $user->id);
		$sql .= " WHERE rowid = ".((int) $countid);
		if (!$this->db->query($sql)) {
			$this->error = $this->db->lasterror();
			return -1;
		}
		return $this->refreshLine($o->fk_inventorydet);
	}

	/**
	 * Saisies d'une ligne.
	 *
	 * @param  int   $lineid Ligne
	 * @return array         Objets saisie
	 */
	public function getCounts($lineid)
	{
		$out = array();
		$res = $this->db->query("SELECT c.*, u.login FROM ".$this->db->prefix()."mmiinventory_count as c LEFT JOIN ".$this->db->prefix()."user as u ON u.rowid = c.fk_user_author WHERE c.fk_inventorydet = ".((int) $lineid)." ORDER BY c.date_count, c.rowid");
		while ($res && ($o = $this->db->fetch_object($res))) {
			$out[] = $o;
		}
		return $out;
	}

	/**
	 * Recalcule une ligne depuis ses saisies actives : quantité comptée (somme), date du comptage
	 * (dernière saisie), DDM comptée, état (compté, conflit DDM, à compter).
	 *
	 * La quantité comptée est aussi reportée dans la colonne du cœur qty_view. Requête ciblée sur
	 * cette seule colonne (et non InventoryLine::update, qui réécrit toutes les colonnes de la
	 * ligne à partir de l'objet) : rien d'autre de la ligne du cœur ne change ici.
	 *
	 * @param  int $lineid Ligne
	 * @return int         1 si OK, <0 si erreur
	 */
	public function refreshLine($lineid)
	{
		$p = $this->db->prefix();
		$line = $this->getLine($lineid);
		if (!$line) {
			$this->error = 'Ligne '.$lineid.' introuvable';
			return -1;
		}
		if ($line->state === self::LINE_DONE) {
			return 1;
		}
		$res = $this->db->query("SELECT qty, ddm, date_count FROM ".$p."mmiinventory_count WHERE fk_inventorydet = ".((int) $lineid)." AND cancelled = 0 ORDER BY date_count, rowid");
		if (!$res) {
			$this->error = $this->db->lasterror();
			return -1;
		}
		$n = 0; $sum = 0.0; $last = null; $ddms = array();
		while ($o = $this->db->fetch_object($res)) {
			$n++;
			$sum += (float) $o->qty;
			$last = $o->date_count;
			if (!empty($o->ddm)) {
				$ddms[substr($o->ddm, 0, 10)] = 1;
			}
		}
		$ddmCounted = '';
		$reason = '';
		if (count($ddms) == 1) {
			$ddmCounted = key($ddms);
		} elseif (count($ddms) > 1) {
			$keys = array_keys($ddms);
			$ddmCounted = end($keys);
			$reason = 'DDM différentes selon les saisies : '.implode(', ', array_map(array($this, 'formatDdm'), array_keys($ddms)));
		}

		$state = self::LINE_TODO;
		if ($n > 0) {
			$state = self::LINE_COUNTED;
			if (!empty($line->batch)) {
				$retained = !empty($line->ddm_resolved) ? $line->ddm_resolved : $ddmCounted;
				$st = MMIInventoryRules::ddmStatus((string) $line->ddm_fiche, (string) $retained);
				if ($reason !== '' && empty($line->ddm_resolved)) {
					$state = self::LINE_CONFLICT;
				} elseif ($st === 'conflit') {
					$state = self::LINE_CONFLICT;
					$reason = 'DDM comptée '.$this->formatDdm($retained).' ≠ DDM de la fiche lot '.$this->formatDdm($line->ddm_fiche);
				} elseif ($st === 'absente') {
					$state = self::LINE_CONFLICT;
					$reason = 'DDM non renseignée (ni sur la fiche lot, ni au comptage)';
				} else {
					$reason = '';
				}
			}
		}
		if ($state === self::LINE_COUNTED || $state === self::LINE_TODO) {
			$reason = '';
		}
		// Une ligne remise à recompter le reste tant qu'aucune nouvelle saisie n'est faite.
		if ($line->state === self::LINE_RECOUNT && $n == 0) {
			$state = self::LINE_RECOUNT;
			$reason = (string) $line->error;
		}
		// Une ligne en erreur de régularisation garde son état tant qu'elle n'est pas reprise.
		if ($line->state === self::LINE_ERROR && $state === self::LINE_COUNTED) {
			$state = self::LINE_ERROR;
			$reason = (string) $line->error;
		}

		$sql = "UPDATE ".$p."mmiinventory_line SET";
		$sql .= " qty_counted = ".($n > 0 ? ((float) $sum) : "NULL").",";
		$sql .= " date_counted = ".($last ? "'".$this->db->escape($last)."'" : "NULL").",";
		$sql .= " ddm_counted = ".($ddmCounted !== '' ? "'".$this->db->escape($ddmCounted)."'" : "NULL").",";
		$sql .= " state = '".$this->db->escape($state)."',";
		$sql .= " error = ".($reason !== '' ? "'".$this->db->escape($reason)."'" : "NULL");
		$sql .= " WHERE fk_inventorydet = ".((int) $lineid);
		if (!$this->db->query($sql)) {
			$this->error = $this->db->lasterror();
			return -1;
		}
		$sql = "UPDATE ".$p."inventorydet SET qty_view = ".($n > 0 ? ((float) $sum) : "NULL")." WHERE rowid = ".((int) $lineid);
		if (!$this->db->query($sql)) {
			$this->error = $this->db->lasterror();
			return -1;
		}
		return 1;
	}

	/**
	 * Remet une ligne à recompter (chapitre 53 § 5.3) : ses saisies actives sont annulées (elles
	 * restent tracées) et la ligne attend un nouveau comptage. Elle est exclue de la régularisation
	 * tant qu'elle n'est pas recomptée ; en contrôle, elle seule accepte encore une saisie.
	 *
	 * @param  User   $user   Contrôleur
	 * @param  int    $lineid Ligne
	 * @param  string $motif  Motif (facultatif)
	 * @return int            1 si OK, <0 si erreur
	 */
	public function requestRecount($user, $lineid, $motif = '')
	{
		if (!in_array($this->state, array(self::STATE_COUNTING, self::STATE_CONTROL), true)) {
			$this->error = 'Recomptage possible seulement en comptage ou en contrôle';
			return -1;
		}
		$line = $this->getLine($lineid);
		if (!$line || $line->state === self::LINE_DONE) {
			$this->error = 'Ligne introuvable ou déjà régularisée';
			return -1;
		}
		$p = $this->db->prefix();
		$now = dol_now();
		$why = 'À recompter'.(trim($motif) !== '' ? ' : '.trim($motif) : '').' (demandé par '.$user->login.' le '.dol_print_date($now, 'dayhour').')';
		$this->db->begin();
		$ok = $this->db->query("UPDATE ".$p."mmiinventory_line SET state = '".self::LINE_RECOUNT."', error = '".$this->db->escape(dol_trunc($why, 250, 'right', 'UTF-8', 1))."' WHERE fk_inventorydet = ".((int) $lineid));
		$ok = $ok && $this->db->query("UPDATE ".$p."mmiinventory_count SET cancelled = 1, date_cancel = '".$this->db->idate($now)."', fk_user_cancel = ".((int) $user->id)." WHERE fk_inventorydet = ".((int) $lineid)." AND cancelled = 0");
		if (!$ok) {
			$this->error = $this->db->lasterror();
			$this->db->rollback();
			return -1;
		}
		if ($this->refreshLine($lineid) < 0) {
			$this->db->rollback();
			return -1;
		}
		$this->db->commit();
		return 1;
	}

	/**
	 * Tranche un conflit de DDM (chapitre 53 § 4 — jamais de correction silencieuse).
	 *
	 * 'compte' : la DDM comptée (ou celle donnée) est la bonne ; la fiche lot, si elle existe, est
	 *            corrigée tout de suite par Productlot::update. Sinon elle sera créée avec cette DDM.
	 * 'fiche'  : la DDM de la fiche est la bonne ; la DDM comptée est écartée pour cette ligne.
	 *
	 * @param  User   $user   Contrôleur
	 * @param  int    $lineid Ligne
	 * @param  string $mode   'compte' | 'fiche'
	 * @param  string $ddm    DDM imposée (AAAA-MM-JJ) pour le mode 'compte' ; '' = DDM comptée
	 * @return int            1 si OK, <0 si erreur
	 */
	public function resolveConflict($user, $lineid, $mode, $ddm = '')
	{
		$line = $this->getLine($lineid);
		if (!$line || $line->state === self::LINE_DONE) {
			$this->error = 'Ligne introuvable ou déjà régularisée';
			return -1;
		}
		if ($mode === 'fiche') {
			if (empty($line->ddm_fiche)) {
				$this->error = 'La fiche lot n\'a pas de DDM : saisir la DDM retenue';
				return -1;
			}
			$retained = $line->ddm_fiche;
		} elseif ($mode === 'compte') {
			$retained = $ddm !== '' ? $ddm : (string) $line->ddm_counted;
			if ($retained === '') {
				$this->error = 'Aucune DDM à retenir';
				return -1;
			}
			if ($line->lot_id > 0 && $retained !== (string) $line->ddm_fiche) {
				$lot = new Productlot($this->db);
				if ($lot->fetch($line->lot_id) <= 0) {
					$this->error = 'Fiche lot introuvable';
					return -1;
				}
				$lot->sellby = $this->ddmToTs($retained);
				if ($lot->update($user) <= 0) {
					$this->error = 'Mise à jour de la fiche lot : '.($lot->error ? $lot->error : implode(', ', $lot->errors));
					return -1;
				}
			}
		} else {
			$this->error = 'Mode inconnu';
			return -1;
		}
		$sql = "UPDATE ".$this->db->prefix()."mmiinventory_line SET ddm_resolved = '".$this->db->escape($retained)."', fk_user_resolve = ".((int) $user->id);
		$sql .= " WHERE fk_inventorydet = ".((int) $lineid);
		if (!$this->db->query($sql)) {
			$this->error = $this->db->lasterror();
			return -1;
		}
		return $this->refreshLine($lineid);
	}

	/**
	 * Change l'état de l'inventaire (comptage ↔ contrôle, annulation).
	 *
	 * @param  User   $user  Auteur
	 * @param  string $state Nouvel état
	 * @return int           1 si OK, <0 si erreur
	 */
	public function setState($user, $state)
	{
		$allowed = array(
			self::STATE_COUNTING => array(self::STATE_CONTROL, self::STATE_CANCELED),
			self::STATE_CONTROL => array(self::STATE_COUNTING, self::STATE_CANCELED, self::STATE_DONE),
			self::STATE_DRAFT => array(self::STATE_CANCELED),
		);
		if (empty($allowed[$this->state]) || !in_array($state, $allowed[$this->state], true)) {
			$this->error = 'Passage de « '.$this->state.' » à « '.$state.' » refusé';
			return -1;
		}
		if ($state === self::STATE_CANCELED && $this->countRegularized() > 0) {
			$this->error = 'Des lignes sont déjà régularisées : l\'annulation par contre-mouvements viendra en V2';
			return -1;
		}
		$now = dol_now();
		$sql = "UPDATE ".$this->db->prefix()."mmiinventory_inventory SET state = '".$this->db->escape($state)."'";
		if ($state === self::STATE_CONTROL) {
			$sql .= ", date_control = '".$this->db->idate($now)."', fk_user_control = ".((int) $user->id);
		}
		if ($state === self::STATE_DONE) {
			$sql .= ", date_regul = '".$this->db->idate($now)."', fk_user_regul = ".((int) $user->id);
		}
		$sql .= " WHERE rowid = ".((int) $this->extid);
		$this->db->begin();
		if (!$this->db->query($sql)) {
			$this->error = $this->db->lasterror();
			$this->db->rollback();
			return -1;
		}
		$core = null;
		if ($state === self::STATE_CANCELED) {
			$core = Inventory::STATUS_CANCELED;
		} elseif ($state === self::STATE_DONE) {
			$core = Inventory::STATUS_RECORDED;
		}
		if ($core !== null && $this->inventory->setStatut($core, null, '', '', 'status') < 0) {
			$this->error = $this->inventory->error;
			$this->db->rollback();
			return -1;
		}
		$this->db->commit();
		return $this->fetch($this->id);
	}

	/**
	 * Nombre de lignes régularisées.
	 *
	 * @return int
	 */
	public function countRegularized()
	{
		$res = $this->db->query("SELECT COUNT(*) as n FROM ".$this->db->prefix()."mmiinventory_line WHERE fk_inventory = ".((int) $this->id)." AND state = '".self::LINE_DONE."'");
		$o = $res ? $this->db->fetch_object($res) : null;
		return $o ? (int) $o->n : 0;
	}

	/**
	 * Avancement : nombre de lignes par état et par origine.
	 *
	 * @return array array('total' => n, 'state' => array(état => n), 'origin' => array(origine => n))
	 */
	public function stats()
	{
		$out = array('total' => 0, 'state' => array(), 'origin' => array());
		$res = $this->db->query("SELECT state, origin, COUNT(*) as n FROM ".$this->db->prefix()."mmiinventory_line WHERE fk_inventory = ".((int) $this->id)." GROUP BY state, origin");
		while ($res && ($o = $this->db->fetch_object($res))) {
			$out['total'] += $o->n;
			$out['state'][$o->state] = (isset($out['state'][$o->state]) ? $out['state'][$o->state] : 0) + $o->n;
			$out['origin'][$o->origin] = (isset($out['origin'][$o->origin]) ? $out['origin'][$o->origin] : 0) + $o->n;
		}
		return $out;
	}

	/**
	 * Stock actuel d'un lot (ou d'un produit sans lots) dans l'entrepôt de l'inventaire.
	 *
	 * @param  int         $fk_product Produit
	 * @param  string|null $batch      Lot
	 * @return float
	 */
	public function currentQty($fk_product, $batch)
	{
		$p = $this->db->prefix();
		if ($batch === null || $batch === '') {
			$sql = "SELECT SUM(ps.reel) as q FROM ".$p."product_stock as ps WHERE ps.fk_product = ".((int) $fk_product)." AND ps.fk_entrepot = ".((int) $this->fk_warehouse);
		} else {
			$sql = "SELECT SUM(pb.qty) as q FROM ".$p."product_batch as pb INNER JOIN ".$p."product_stock as ps ON ps.rowid = pb.fk_product_stock";
			$sql .= " WHERE ps.fk_product = ".((int) $fk_product)." AND ps.fk_entrepot = ".((int) $this->fk_warehouse)." AND pb.batch = '".$this->db->escape($batch)."'";
		}
		$res = $this->db->query($sql);
		$o = $res ? $this->db->fetch_object($res) : null;
		return $o ? (float) $o->q : 0.0;
	}

	/**
	 * Somme des mouvements d'un lot dans l'entrepôt entre deux instants (]from, to]), hors
	 * mouvements de régularisation de cet inventaire.
	 *
	 * @param  int         $fk_product Produit
	 * @param  string|null $batch      Lot
	 * @param  int         $from       Borne basse exclue
	 * @param  int|null    $to         Borne haute incluse (null : sans borne)
	 * @return float
	 */
	public function movementsSum($fk_product, $batch, $from, $to = null)
	{
		$sql = "SELECT SUM(m.value) as q FROM ".$this->db->prefix()."stock_mouvement as m";
		$sql .= " WHERE m.fk_product = ".((int) $fk_product)." AND m.fk_entrepot = ".((int) $this->fk_warehouse);
		if ($batch === null || $batch === '') {
			$sql .= " AND (m.batch IS NULL OR m.batch = '')";
		} else {
			$sql .= " AND m.batch = '".$this->db->escape($batch)."'";
		}
		$sql .= " AND m.datem > '".$this->db->idate($from)."'";
		if ($to !== null) {
			$sql .= " AND m.datem <= '".$this->db->idate($to)."'";
		}
		$sql .= $this->sqlNotOwnMovements('m');
		$res = $this->db->query($sql);
		$o = $res ? $this->db->fetch_object($res) : null;
		return $o ? (float) $o->q : 0.0;
	}

	/**
	 * Exclut les mouvements de régularisation de cet inventaire.
	 *
	 * @param  string $alias Alias de llx_stock_mouvement
	 * @return string        SQL
	 */
	protected function sqlNotOwnMovements($alias)
	{
		return " AND (".$alias.".inventorycode IS NULL OR ".$alias.".inventorycode <> '".$this->db->escape($this->inventorycode)."')";
	}

	/**
	 * Stock d'un lot à un instant : stock actuel moins les mouvements postérieurs (hors
	 * régularisation de cet inventaire). Sert au théorique d'un lot ajouté après la photo.
	 *
	 * @param  int         $fk_product Produit
	 * @param  string|null $batch      Lot
	 * @param  int         $ts         Instant
	 * @return float
	 */
	public function lotQtyAt($fk_product, $batch, $ts)
	{
		return round($this->currentQty($fk_product, $batch) - $this->movementsSum($fk_product, $batch, $ts, null), 6);
	}

	/**
	 * Mouvements de l'entrepôt postérieurs à l'instant de référence, indexés par ligne.
	 *
	 * @return array clé de ligne => liste de array(ts, qty)
	 */
	public function movementsAfterRef()
	{
		$out = array();
		if (!$this->date_ref) {
			return $out;
		}
		$sql = "SELECT m.fk_product, m.batch, m.datem, m.value FROM ".$this->db->prefix()."stock_mouvement as m";
		$sql .= " WHERE m.fk_entrepot = ".((int) $this->fk_warehouse)." AND m.datem > '".$this->db->idate($this->date_ref)."'";
		$sql .= $this->sqlNotOwnMovements('m');
		$res = $this->db->query($sql);
		while ($res && ($o = $this->db->fetch_object($res))) {
			$out[MMIInventoryRules::lineKey($o->fk_product, $o->batch)][] = array($this->db->jdate($o->datem), (float) $o->value);
		}
		return $out;
	}

	/**
	 * Complète les lignes du calcul d'écart (chapitre 53 § 3) :
	 *   ->mvt_between : mouvements entre la référence et le comptage ;
	 *   ->target      : quantité retenue (comptée, 0 si non comptée mise à zéro, null si ignorée) ;
	 *   ->ecart_calc  : écart à régulariser ;
	 *   ->treatment   : 'counted' | 'zero' | 'ignore' | 'done' | 'blocked'.
	 *
	 * @param  array    $lines Lignes (getLines)
	 * @param  int|null $now   Instant de calcul pour les non-comptés
	 * @return array           Lignes complétées
	 */
	public function computeLines($lines, $now = null)
	{
		$now = $now ? $now : dol_now();
		$mv = $this->movementsAfterRef();
		$antigaspi = getDolGlobalInt('MMIPRODUCTDLUO_ANTIGASPI', 2);
		$perime = getDolGlobalInt('MMIPRODUCTDLUO_PERIME', 59);
		$countedProducts = array();
		foreach ($lines as $l) {
			if ($l->qty_counted !== null) {
				$countedProducts[$l->fk_product] = 1;
			}
		}
		foreach ($lines as $l) {
			$key = MMIInventoryRules::lineKey($l->fk_product, $l->batch);
			$ddmRetained = !empty($l->ddm_resolved) ? $l->ddm_resolved : (!empty($l->ddm_counted) ? $l->ddm_counted : (string) $l->ddm_fiche);
			$l->ddm_alert = $l->batch ? MMIInventoryRules::ddmAlert($ddmRetained, $this->date_ref ? $this->date_ref : $now, $antigaspi, $perime) : '';
			$l->pmp_calc = $l->state === self::LINE_DONE && $l->pmp !== null ? (float) $l->pmp : (float) $l->product_pmp;
			if ($l->state === self::LINE_DONE) {
				$l->treatment = 'done';
				$l->target = (float) $l->qty_counted;
				$l->mvt_between = (float) $l->qty_mvt_between;
				$l->ecart_calc = (float) $l->ecart;
				continue;
			}
			if ($l->qty_counted !== null) {
				$l->treatment = 'counted';
				$l->target = (float) $l->qty_counted;
				$until = $l->date_counted_ts ? $l->date_counted_ts : $now;
			} elseif ($this->uncounted_mode === 'zero' || isset($countedProducts[$l->fk_product])) {
				// Non compté : mis à zéro (option), ou lot non compté d'un produit compté (écart de
				// répartition entre lots, chapitre 53 § 4) même si l'option est « ignorés ».
				$l->treatment = 'zero';
				$l->target = 0.0;
				$until = $now;
			} else {
				$l->treatment = 'ignore';
				$l->target = null;
				$until = $now;
			}
			if (in_array($l->state, array(self::LINE_CONFLICT, self::LINE_OTHERPRODUCT, self::LINE_RECOUNT), true)) {
				$l->treatment = 'blocked';
			}
			$between = 0.0;
			if (isset($mv[$key])) {
				foreach ($mv[$key] as $m) {
					if ($m[0] <= $until) {
						$between += $m[1];
					}
				}
			}
			$l->mvt_between = round($between, 6);
			$l->ecart_calc = $l->target === null ? 0.0 : MMIInventoryRules::ecart($l->target, $l->qty_theo, $l->mvt_between);
		}
		return $lines;
	}

	/**
	 * Lot qui devrait avoir du stock et n'en aura plus (RM4112, 22/12/2026) : stock attendu positif, et
	 * compté 0 ou mis à zéro faute de comptage (option « zéro », ou autre lot du produit compté ailleurs).
	 * À vérifier avant de régulariser : c'est le cas typique de l'oubli.
	 *
	 * @param  object $l Ligne passée par computeLines()
	 * @return bool
	 */
	public static function isMissing($l)
	{
		if ((float) $l->qty_theo <= 0) {
			return false;
		}
		if ($l->qty_counted !== null) {
			return (float) $l->qty_counted == 0;
		}
		return isset($l->treatment) && $l->treatment === 'zero';
	}

	/**
	 * Fiche lot d'un produit (numéro comparé sans tenir compte de la casse).
	 *
	 * @param  int    $fk_product Produit
	 * @param  string $batch      Lot normalisé
	 * @return object|null        rowid, batch, ddm
	 */
	public function findLot($fk_product, $batch)
	{
		$sql = "SELECT rowid, batch, DATE(sellby) as ddm FROM ".$this->db->prefix()."product_lot";
		$sql .= " WHERE fk_product = ".((int) $fk_product)." AND UPPER(TRIM(batch)) = '".$this->db->escape(MMIInventoryRules::normalizeBatch($batch))."'";
		$sql .= " AND entity IN (".getEntity('productlot').")";
		$res = $this->db->query($sql);
		return ($res && ($o = $this->db->fetch_object($res))) ? $o : null;
	}

	/**
	 * Numéros de lot connus d'un produit (fiches lot).
	 *
	 * @param  int      $fk_product Produit
	 * @return string[]
	 */
	public function productLots($fk_product)
	{
		if (!isset($this->lotCache[$fk_product])) {
			$this->lotCache[$fk_product] = array();
			$res = $this->db->query("SELECT batch FROM ".$this->db->prefix()."product_lot WHERE fk_product = ".((int) $fk_product)." AND entity IN (".getEntity('productlot').")");
			while ($res && ($o = $this->db->fetch_object($res))) {
				$this->lotCache[$fk_product][] = $o->batch;
			}
		}
		return $this->lotCache[$fk_product];
	}

	/**
	 * Produits (autres que celui donné) qui ont une fiche lot de ce numéro.
	 *
	 * @param  int    $fk_product Produit exclu
	 * @param  string $batch      Lot
	 * @return array              Objets (fk_product, ref)
	 */
	public function lotOtherProducts($fk_product, $batch)
	{
		$out = array();
		$p = $this->db->prefix();
		$sql = "SELECT pl.fk_product, p.ref FROM ".$p."product_lot as pl INNER JOIN ".$p."product as p ON p.rowid = pl.fk_product";
		$sql .= " WHERE UPPER(TRIM(pl.batch)) = '".$this->db->escape(MMIInventoryRules::normalizeBatch($batch))."' AND pl.fk_product <> ".((int) $fk_product);
		$sql .= " AND pl.entity IN (".getEntity('productlot').")";
		$res = $this->db->query($sql);
		while ($res && ($o = $this->db->fetch_object($res))) {
			$out[] = $o;
		}
		return $out;
	}

	/**
	 * DDM AAAA-MM-JJ → timestamp à minuit, heure du serveur (comme Productlot et MouvementStock).
	 *
	 * @param  string   $ddm DDM
	 * @return int|string    Timestamp, '' si vide
	 */
	public function ddmToTs($ddm)
	{
		if (empty($ddm)) {
			return '';
		}
		return dol_mktime(0, 0, 0, (int) substr($ddm, 5, 2), (int) substr($ddm, 8, 2), (int) substr($ddm, 0, 4), 'tzserver');
	}

	/**
	 * DDM AAAA-MM-JJ → JJ/MM/AAAA.
	 *
	 * @param  string $ddm DDM
	 * @return string
	 */
	public function formatDdm($ddm)
	{
		if (empty($ddm)) {
			return '';
		}
		return substr($ddm, 8, 2).'/'.substr($ddm, 5, 2).'/'.substr($ddm, 0, 4);
	}

	/**
	 * Comptages par ligne : nombre de saisies actives et annulées, compteurs, dernière saisie.
	 *
	 * @return array lineid => array('active' => n, 'cancelled' => n, 'users' => 'login, login', 'last' => timestamp|null)
	 */
	public function lineCountStats()
	{
		$p = $this->db->prefix();
		$out = array();
		$sql = "SELECT c.fk_inventorydet, SUM(c.cancelled = 0) as active, SUM(c.cancelled = 1) as cancelled,";
		$sql .= " GROUP_CONCAT(DISTINCT u.login ORDER BY u.login SEPARATOR ', ') as users, MAX(c.date_count) as last";
		$sql .= " FROM ".$p."mmiinventory_count as c LEFT JOIN ".$p."user as u ON u.rowid = c.fk_user_author";
		$sql .= " WHERE c.fk_inventory = ".((int) $this->id)." GROUP BY c.fk_inventorydet";
		$res = $this->db->query($sql);
		while ($res && ($o = $this->db->fetch_object($res))) {
			$out[(int) $o->fk_inventorydet] = array('active' => (int) $o->active, 'cancelled' => (int) $o->cancelled,
				'users' => (string) $o->users, 'last' => $o->last ? $this->db->jdate($o->last) : null);
		}
		return $out;
	}

	/**
	 * Origine lisible d'une saisie : écran, scan, feuille de comptage (code), import de fichier.
	 *
	 * @param  string $source     ecran | scan | import
	 * @param  string $import_ref Référence d'import (« <réf>-F01:12 » pour une feuille, « fichier:ligne » sinon)
	 * @return string
	 */
	public static function sourceLabel($source, $import_ref)
	{
		if ($source === 'import' && preg_match('/^([^:]+-F\d+):(\d+)$/', (string) $import_ref, $m)) {
			return 'Feuille '.substr($m[1], strrpos($m[1], '-') + 1).' (ligne '.$m[2].')';
		}
		if ($source === 'import') {
			return 'Import '.(string) $import_ref;
		}
		return $source === 'scan' ? 'Écran (scan)' : 'Écran';
	}

	/**
	 * Historique des saisies de l'inventaire, la plus récente d'abord (chapitre 53 § 1 : chaque saisie
	 * est tracée, une annulation ne l'efface pas).
	 *
	 * @param  array $filters user (id), q (référence, libellé ou lot), source (ecran | import | feuille),
	 *                        lineid, cancelled ('' tout, '0' actives, '1' annulées)
	 * @param  int   $limit   Nombre maximal de saisies
	 * @return array          Objets saisie (+ product_ref, product_label, batch, login, cancel_login, origin_label)
	 */
	public function getHistory($filters = array(), $limit = 2000)
	{
		$p = $this->db->prefix();
		$sql = "SELECT c.*, l.fk_product, l.batch, pr.ref as product_ref, pr.label as product_label, u.login, uc.login as cancel_login";
		$sql .= " FROM ".$p."mmiinventory_count as c";
		$sql .= " INNER JOIN ".$p."mmiinventory_line as l ON l.fk_inventorydet = c.fk_inventorydet";
		$sql .= " INNER JOIN ".$p."product as pr ON pr.rowid = l.fk_product";
		$sql .= " LEFT JOIN ".$p."user as u ON u.rowid = c.fk_user_author";
		$sql .= " LEFT JOIN ".$p."user as uc ON uc.rowid = c.fk_user_cancel";
		$sql .= " WHERE c.fk_inventory = ".((int) $this->id);
		if (!empty($filters['user'])) {
			$sql .= " AND c.fk_user_author = ".((int) $filters['user']);
		}
		if (!empty($filters['lineid'])) {
			$sql .= " AND c.fk_inventorydet = ".((int) $filters['lineid']);
		}
		if (isset($filters['q']) && trim($filters['q']) !== '') {
			$q = $this->db->escape($this->db->escapeforlike(trim($filters['q'])));
			$sql .= " AND (pr.ref LIKE '%".$q."%' OR pr.label LIKE '%".$q."%' OR l.batch LIKE '%".$q."%')";
		}
		if (!empty($filters['source'])) {
			if ($filters['source'] === 'feuille') {
				$sql .= " AND c.source = 'import' AND c.import_ref LIKE '%-F%:%'";
			} elseif ($filters['source'] === 'import') {
				$sql .= " AND c.source = 'import' AND c.import_ref NOT LIKE '%-F%:%'";
			} else {
				$sql .= " AND c.source IN ('ecran', 'scan')";
			}
		}
		if (isset($filters['cancelled']) && $filters['cancelled'] !== '') {
			$sql .= " AND c.cancelled = ".((int) $filters['cancelled'] ? 1 : 0);
		}
		$sql .= " ORDER BY c.datec DESC, c.rowid DESC".$this->db->plimit((int) $limit);
		$out = array();
		$res = $this->db->query($sql);
		while ($res && ($o = $this->db->fetch_object($res))) {
			$o->origin_label = self::sourceLabel($o->source, $o->import_ref);
			$out[] = $o;
		}
		return $out;
	}

	/**
	 * Récapitulatif des saisies par personne.
	 *
	 * @return array Objets (fk_user, login, active, cancelled, lines, qty, first, last)
	 */
	public function historyByUser()
	{
		$p = $this->db->prefix();
		$sql = "SELECT c.fk_user_author as fk_user, u.login, SUM(c.cancelled = 0) as active, SUM(c.cancelled = 1) as cancelled,";
		$sql .= " COUNT(DISTINCT CASE WHEN c.cancelled = 0 THEN c.fk_inventorydet END) as nlines, SUM(CASE WHEN c.cancelled = 0 THEN c.qty ELSE 0 END) as qty,";
		$sql .= " MIN(c.datec) as first, MAX(c.datec) as last";
		$sql .= " FROM ".$p."mmiinventory_count as c LEFT JOIN ".$p."user as u ON u.rowid = c.fk_user_author";
		$sql .= " WHERE c.fk_inventory = ".((int) $this->id)." GROUP BY c.fk_user_author, u.login ORDER BY u.login";
		$out = array();
		$res = $this->db->query($sql);
		while ($res && ($o = $this->db->fetch_object($res))) {
			$o->first = $this->db->jdate($o->first);
			$o->last = $this->db->jdate($o->last);
			$out[] = $o;
		}
		return $out;
	}

	/**
	 * Libellé d'un état d'inventaire ou de ligne.
	 *
	 * @param  string $state État
	 * @return string
	 */
	public static function stateLabel($state)
	{
		$labels = array(
			self::STATE_DRAFT => 'Brouillon', self::STATE_COUNTING => 'En comptage', self::STATE_CONTROL => 'En contrôle',
			self::STATE_DONE => 'Régularisé', self::STATE_CANCELED => 'Annulé',
			self::LINE_TODO => 'À compter', self::LINE_COUNTED => 'Compté', self::LINE_CONFLICT => 'Conflit DDM',
			self::LINE_OTHERPRODUCT => 'Lot d\'un autre produit', self::LINE_ERROR => 'En erreur',
			self::LINE_IGNORED => 'Ignoré', self::LINE_RECOUNT => 'À recompter',
		);
		return isset($labels[$state]) ? $labels[$state] : $state;
	}

	/**
	 * Libellé d'une origine de ligne.
	 *
	 * @param  string $origin Origine
	 * @return string
	 */
	public static function originLabel($origin)
	{
		$labels = array(self::ORIGIN_PHOTO => 'Photo', self::ORIGIN_COUNT => 'Ajout au comptage', self::ORIGIN_IMPORT => 'Import');
		return isset($labels[$origin]) ? $labels[$origin] : $origin;
	}
}
