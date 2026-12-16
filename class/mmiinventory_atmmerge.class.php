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
 * \file    mmiinventory/class/mmiinventory_atmmerge.class.php
 * \ingroup mmiinventory
 * \brief   Fusion, dans un inventaire du module ATM « inventory », des corrections de stock faites après
 *          sa régulation (lots absents de l'inventaire, notés sur la feuille « lots absents » puis
 *          ajoutés par « Corriger le stock » avec le titre de l'inventaire en libellé ou en code).
 *
 * Pour chaque mouvement retrouvé, la ligne du lot est complétée (quantité comptée et écart augmentés
 * du mouvement) ou créée (théorique 0, compté = écart = mouvement), avec la référence du mouvement
 * (fk_movement) ; chaque mouvement fusionné est noté dans llx_mmiinventory_atm_merge : il n'est jamais
 * repris (rejouable), même quand plusieurs corrections tombent sur la même ligne. La ligne
 * « produit » (lot vide) est créée si le produit entier manquait. Les mouvements de la régulation de
 * l'inventaire lui-même sont exclus. Rien d'autre n'est modifié : ni le stock, ni les mouvements.
 *
 * Tables du cœur partagées avec ATM (D063) : seules les colonnes de ligne déjà utilisées par ATM sont
 * écrites (fk_inventory, fk_warehouse, fk_product, lot, qty_stock, qty_view, qty_regulated, pmp, pa,
 * new_pmp, entity, date_cre, date_maj, fk_movement).
 */

/**
 * Fusion des corrections d'après-régulation dans un inventaire ATM.
 */
class MMIInventoryAtmMerge
{
	const INSERT = 'ajout';
	const UPDATE = 'complement';

	/** @var DoliDB */
	public $db;
	public $error = '';
	/** @var object|null En-tête de l'inventaire */
	public $inventory;
	/** @var int Entrepôt des lignes de l'inventaire (celui de l'en-tête peut être faux chez ATM) */
	public $warehouse = 0;

	/**
	 * @param DoliDB $db Base
	 */
	public function __construct($db)
	{
		$this->db = $db;
	}

	/**
	 * Les tables portent-elles les colonnes d'ATM (inventaire par lot) ?
	 *
	 * @param  DoliDB $db Base
	 * @return bool
	 */
	public static function available($db)
	{
		$res = $db->query("SHOW COLUMNS FROM ".$db->prefix()."inventorydet LIKE 'lot'");
		return $res && $db->num_rows($res) > 0;
	}

	/**
	 * Crée la table de suivi des fusions si elle manque (module activé avant son ajout). À appeler HORS
	 * transaction : un CREATE TABLE valide implicitement la transaction en cours sous MySQL.
	 *
	 * @param  DoliDB $db Base
	 * @return bool
	 */
	public static function ensureTable($db)
	{
		$res = $db->query("SHOW TABLES LIKE '".$db->prefix()."mmiinventory_atm_merge'");
		if ($res && $db->num_rows($res) > 0) {
			return true;
		}
		$ok = true;
		foreach (array('llx_mmiinventory_atm_merge.sql', 'llx_mmiinventory_atm_merge.key.sql') as $f) {
			$sql = preg_replace('/^--.*$/m', '', file_get_contents(__DIR__.'/../sql/'.$f));
			foreach (array_filter(array_map('trim', explode(';', $sql))) as $q) {
				$ok = $ok && $db->query(str_replace('llx_', $db->prefix(), $q));
			}
		}
		return $ok;
	}

	/**
	 * Charge l'inventaire ATM et l'entrepôt de ses lignes (le plus fréquent).
	 *
	 * @param  int $id llx_inventory.rowid
	 * @return int     1 si OK, <0 si erreur
	 */
	public function load($id)
	{
		$p = $this->db->prefix();
		$res = $this->db->query("SELECT rowid, title, fk_warehouse, status, per_batch, date_cre, date_creation FROM ".$p."inventory WHERE rowid = ".((int) $id));
		$this->inventory = $res ? $this->db->fetch_object($res) : null;
		if (!$this->inventory) {
			$this->error = 'Inventaire '.$id.' introuvable';
			return -1;
		}
		// Seulement un inventaire déjà régularisé (statut 1) : fusionner dans un brouillon ferait créer
		// par la régulation d'ATM des mouvements pour des quantités déjà en stock (stock compté deux fois).
		if ((int) $this->inventory->status !== 1) {
			$this->error = 'Inventaire '.$id.' non régularisé (statut '.((int) $this->inventory->status).') : régulariser d\'abord dans ATM, puis fusionner';
			return -1;
		}
		$o = $this->db->fetch_object($this->db->query("SELECT fk_warehouse, COUNT(*) as n FROM ".$p."inventorydet WHERE fk_inventory = ".((int) $id)." GROUP BY fk_warehouse ORDER BY n DESC LIMIT 1"));
		$this->warehouse = $o ? (int) $o->fk_warehouse : (int) $this->inventory->fk_warehouse;
		if (!$this->warehouse) {
			$this->error = 'Entrepôt de l\'inventaire introuvable';
			return -1;
		}
		return 1;
	}

	/**
	 * Mouvements à fusionner : entrepôt des lignes, postérieurs à la création de l'inventaire, libellé
	 * ou code contenant le motif, pas encore rattachés, hors régulation de l'inventaire lui-même.
	 *
	 * @param  string      $pattern Texte cherché dans le libellé ou le code (ex. « INVENTAIRE 01-2027 »), sans
	 *                              tenir compte de la casse. Des libellés saisis librement (« INVENTAIRE AB1063 »,
	 *                              « ◊INVENTAIRE ») se retrouvent avec un motif court, borné par $until.
	 * @param  string|null $until   Date-heure limite (AAAA-MM-JJ HH:MM:SS) : exclut les corrections plus tardives
	 * @param  string|null $since   Date-heure de début, à la place de la création de l'inventaire
	 * @return array                Objets mouvement (rowid, datem, fk_product, ref, batch, value, label, inventorycode)
	 */
	public function findMovements($pattern, $until = null, $since = null)
	{
		$p = $this->db->prefix();
		$inv = $this->inventory;
		$since = $since ? $since : ($inv->date_cre ? $inv->date_cre : $inv->date_creation);
		$like = $this->db->escape($this->db->escapeforlike(trim($pattern)));
		$sql = "SELECT m.rowid, m.datem, m.fk_product, pr.ref, pr.pmp, m.batch, m.value, m.label, m.inventorycode";
		$sql .= " FROM ".$p."stock_mouvement as m INNER JOIN ".$p."product as pr ON pr.rowid = m.fk_product";
		$sql .= " WHERE m.fk_entrepot = ".((int) $this->warehouse);
		if ($since) {
			$sql .= " AND m.datem >= '".$this->db->escape($since)."'";
		}
		if ($until) {
			$sql .= " AND m.datem <= '".$this->db->escape($until)."'";
		}
		$sql .= " AND (m.label LIKE '%".$like."%' OR m.inventorycode LIKE '%".$like."%')";
		// Régulation de l'inventaire lui-même : libellé ATM « <a href=…inventory.php?id=N&…>titre</a> ».
		$sql .= " AND m.label NOT LIKE '%inventory.php?id=".((int) $inv->rowid)."&%'";
		$sql .= " AND NOT EXISTS (SELECT 1 FROM ".$p."inventorydet as d WHERE d.fk_inventory = ".((int) $inv->rowid)." AND d.fk_movement = m.rowid)";
		$sql .= " AND NOT EXISTS (SELECT 1 FROM ".$p."mmiinventory_atm_merge as t WHERE t.fk_inventory = ".((int) $inv->rowid)." AND t.fk_movement = m.rowid)";
		$sql .= " ORDER BY m.datem, m.rowid";
		$out = array();
		$res = $this->db->query($sql);
		while ($res && ($o = $this->db->fetch_object($res))) {
			$out[] = $o;
		}
		return $out;
	}

	/**
	 * Plan de fusion (passage à blanc) : pour chaque mouvement, la ligne complétée ou créée.
	 *
	 * @param  array $movements Mouvements (findMovements)
	 * @return array            Entrées : movement, action (ajout | complement), lineid, parent (ligne produit à créer)
	 */
	public function plan($movements)
	{
		$p = $this->db->prefix();
		$id = (int) $this->inventory->rowid;
		$lines = array();
		$parents = array();
		$res = $this->db->query("SELECT rowid, fk_product, lot FROM ".$p."inventorydet WHERE fk_inventory = ".$id);
		while ($res && ($o = $this->db->fetch_object($res))) {
			$lot = strtoupper(trim((string) $o->lot));
			if ($lot === '') {
				$parents[(int) $o->fk_product] = (int) $o->rowid;
			}
			$lines[(int) $o->fk_product.'|'.$lot] = (int) $o->rowid;
		}
		$plan = array();
		$planned = array();
		foreach ($movements as $m) {
			$key = (int) $m->fk_product.'|'.strtoupper(trim((string) $m->batch));
			$e = array('movement' => $m, 'action' => self::INSERT, 'lineid' => 0, 'parent' => false);
			if (isset($lines[$key])) {
				$e['action'] = self::UPDATE;
				$e['lineid'] = $lines[$key];
			} elseif (isset($planned[$key])) {
				$e['action'] = self::UPDATE;	// deux corrections du même lot : la seconde complète la première
			} else {
				$planned[$key] = 1;
				$e['parent'] = (trim((string) $m->batch) !== '' && !isset($parents[(int) $m->fk_product]) && !isset($planned[(int) $m->fk_product.'|PARENT']));
				if ($e['parent']) {
					$planned[(int) $m->fk_product.'|PARENT'] = 1;
				}
			}
			$plan[] = $e;
		}
		return $plan;
	}

	/**
	 * Applique un plan, tout ou rien.
	 *
	 * @param  array $plan Plan (plan())
	 * @return array|int   array('inserted' => n, 'updated' => n, 'parents' => n, 'qty' => somme) ; <0 si erreur
	 */
	public function apply($plan)
	{
		global $conf;
		$p = $this->db->prefix();
		$id = (int) $this->inventory->rowid;
		$now = $this->db->idate(dol_now());
		$out = array('inserted' => 0, 'updated' => 0, 'parents' => 0, 'qty' => 0.0);
		$created = array();
		$this->db->begin();
		foreach ($plan as $e) {
			$m = $e['movement'];
			$qty = (float) $m->value;
			$lot = trim((string) $m->batch);
			$key = (int) $m->fk_product.'|'.strtoupper($lot);
			if ($e['parent']) {
				$sql = "INSERT INTO ".$p."inventorydet (fk_inventory, fk_warehouse, fk_product, lot, qty_stock, qty_view, qty_regulated, pmp, pa, new_pmp, entity, date_cre, date_maj)";
				$sql .= " VALUES (".$id.", ".((int) $this->warehouse).", ".((int) $m->fk_product).", '', 0, 0, 0, ".((float) $m->pmp).", 0, 0, ".((int) $conf->entity).", '".$now."', '".$now."')";
				if (!$this->db->query($sql)) {
					return $this->fail();
				}
				$out['parents']++;
			}
			$lineid = $e['lineid'] ? $e['lineid'] : (isset($created[$key]) ? $created[$key] : 0);
			if ($lineid) {
				$sql = "UPDATE ".$p."inventorydet SET qty_view = qty_view + ".$qty.", qty_regulated = qty_regulated + ".$qty.",";
				$sql .= " fk_movement = COALESCE(fk_movement, ".((int) $m->rowid)."), date_maj = '".$now."' WHERE rowid = ".((int) $lineid)." AND fk_inventory = ".$id;
				if (!$this->db->query($sql)) {
					return $this->fail();
				}
				$out['updated']++;
				$done = $lineid;
			} else {
				$sql = "INSERT INTO ".$p."inventorydet (fk_inventory, fk_warehouse, fk_product, lot, qty_stock, qty_view, qty_regulated, pmp, pa, new_pmp, entity, date_cre, date_maj, fk_movement)";
				$sql .= " VALUES (".$id.", ".((int) $this->warehouse).", ".((int) $m->fk_product).", '".$this->db->escape($lot)."', 0, ".$qty.", ".$qty.", 0, 0, 0, ".((int) $conf->entity).", '".$now."', '".$now."', ".((int) $m->rowid).")";
				if (!$this->db->query($sql)) {
					return $this->fail();
				}
				$created[$key] = (int) $this->db->last_insert_id($p.'inventorydet');
				$out['inserted']++;
				$done = $created[$key];
			}
			// Suivi : chaque mouvement fusionné est noté, même si sa ligne porte déjà un autre fk_movement.
			$sql = "INSERT INTO ".$p."mmiinventory_atm_merge (entity, fk_inventory, fk_movement, fk_inventorydet, qty, action, datec)";
			$sql .= " VALUES (".((int) $conf->entity).", ".$id.", ".((int) $m->rowid).", ".((int) $done).", ".$qty.", '".$this->db->escape($lineid ? self::UPDATE : self::INSERT)."', '".$now."')";
			if (!$this->db->query($sql)) {
				return $this->fail();
			}
			$out['qty'] += $qty;
		}
		$this->db->commit();
		return $out;
	}

	/**
	 * Annule la transaction en cours et note l'erreur.
	 *
	 * @return int -1
	 */
	protected function fail()
	{
		$this->error = $this->db->lasterror();
		$this->db->rollback();
		return -1;
	}
}
