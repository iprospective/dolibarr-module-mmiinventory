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
 * \file    mmiinventory/class/mmiinventory_regul.class.php
 * \ingroup mmiinventory
 * \brief   Contrôle, régularisation par paquets et contrôles de fin (chapitre 53 § 6 et § 7).
 */

require_once __DIR__.'/mmiinventory.class.php';
require_once DOL_DOCUMENT_ROOT.'/product/stock/class/mouvementstock.class.php';

/**
 * Régularisation d'un inventaire mmiinventory.
 */
class MMIInventoryRegul
{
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
	 * Prévisualisation : ce que la régularisation ferait maintenant.
	 *
	 * @return array movements, qty_plus, qty_minus, value_plus, value_minus, zero, ignored,
	 *               blocked, errors, lots_create, lots_complete, done, pending
	 */
	public function preview()
	{
		$lines = $this->inv->computeLines($this->inv->getLines());
		$p = array('movements' => 0, 'qty_plus' => 0.0, 'qty_minus' => 0.0, 'value_plus' => 0.0, 'value_minus' => 0.0,
			'zero' => 0, 'ignored' => 0, 'blocked' => 0, 'errors' => 0, 'lots_create' => 0, 'lots_complete' => 0,
			'done' => 0, 'pending' => 0, 'negative_theo' => 0);
		foreach ($lines as $l) {
			if ($l->treatment === 'done') {
				$p['done']++;
				continue;
			}
			if ($l->treatment === 'blocked') {
				$p['blocked']++;
				continue;
			}
			if ($l->state === MMIInventory::LINE_ERROR) {
				$p['errors']++;
			}
			if ($l->treatment === 'ignore') {
				$p['ignored']++;
				continue;
			}
			$p['pending']++;
			if ($l->treatment === 'zero') {
				$p['zero']++;
			}
			if ((float) $l->qty_theo < 0) {
				$p['negative_theo']++;
			}
			if (!empty($l->batch) && empty($l->lot_id) && $l->target > 0) {
				$p['lots_create']++;
			} elseif (!empty($l->batch) && !empty($l->lot_id) && empty($l->ddm_fiche) && ($l->ddm_resolved || $l->ddm_counted)) {
				$p['lots_complete']++;
			}
			if ($l->ecart_calc != 0) {
				$p['movements']++;
				$v = $l->ecart_calc * $l->pmp_calc;
				if ($l->ecart_calc > 0) {
					$p['qty_plus'] += $l->ecart_calc;
					$p['value_plus'] += $v;
				} else {
					$p['qty_minus'] += $l->ecart_calc;
					$p['value_minus'] += $v;
				}
			}
		}
		return $p;
	}

	/**
	 * Lignes à régulariser : comptées ou non comptées (selon l'option), et en erreur si reprise.
	 * Les lignes en conflit ou « lot d'un autre produit » attendent la décision du contrôleur.
	 *
	 * @param  bool  $retryErrors Reprendre les lignes en erreur
	 * @return array              Identifiants de ligne
	 */
	public function pendingLineIds($retryErrors)
	{
		$states = array(MMIInventory::LINE_COUNTED, MMIInventory::LINE_TODO);
		if ($retryErrors) {
			$states[] = MMIInventory::LINE_ERROR;
		}
		$ids = array();
		foreach ($this->inv->getLines(array('state' => $states)) as $l) {
			$ids[] = (int) $l->id;
		}
		return $ids;
	}

	/**
	 * Régularise un paquet de lignes. Chaque ligne est enregistrée à part (sa propre transaction) :
	 * une erreur met la ligne « en erreur » avec son motif, sans arrêter le paquet ni annuler les
	 * lignes déjà faites. L'alerte de stock négatif de mmiproduct est en sourdine pendant le paquet.
	 *
	 * @param  User  $user        Auteur
	 * @param  int   $limit       Taille du paquet (0 : paramètre MMIINVENTORY_REGUL_BATCH_SIZE)
	 * @param  bool  $retryErrors Reprendre aussi les lignes en erreur
	 * @return array|int          processed, done, ignored, errors (n° ligne => motif), remaining, finished ; -1 si refus
	 */
	public function runBatch($user, $limit = 0, $retryErrors = false)
	{
		global $conf;
		$inv = $this->inv;
		if ($inv->state !== MMIInventory::STATE_CONTROL) {
			$this->error = 'La régularisation se lance depuis l\'état « en contrôle »';
			return -1;
		}
		if (!($limit > 0)) {
			$limit = max(1, getDolGlobalInt('MMIINVENTORY_REGUL_BATCH_SIZE', 50));
		}
		$ids = array_slice($this->pendingLineIds($retryErrors), 0, $limit);
		$out = array('processed' => 0, 'done' => 0, 'ignored' => 0, 'errors' => array(), 'remaining' => 0, 'finished' => false);

		// Sourdine de l'alerte de stock négatif (mmiproduct RM3999), en mémoire seulement.
		$hadAlert = isset($conf->global->MMIPRODUCT_STOCK_NEGATIVE_ALERT);
		$savedAlert = $hadAlert ? $conf->global->MMIPRODUCT_STOCK_NEGATIVE_ALERT : null;
		$conf->global->MMIPRODUCT_STOCK_NEGATIVE_ALERT = 0;
		try {
			// Une seule photo des lignes pour tout le paquet : le calcul de l'écart se fait sur
			// l'état courant des mouvements (computeLines), ligne par ligne.
			$now = dol_now();
			$all = $inv->computeLines($inv->getLines(), $now);
			$byId = array();
			foreach ($all as $l) {
				$byId[(int) $l->id] = $l;
			}
			foreach ($ids as $id) {
				if (!isset($byId[$id])) {
					continue;
				}
				$out['processed']++;
				$r = $this->regulateLine($user, $byId[$id], $now);
				if ($r === 'done') {
					$out['done']++;
				} elseif ($r === 'ignored') {
					$out['ignored']++;
				} else {
					$out['errors'][$id] = $r;
				}
			}
		} finally {
			if ($hadAlert) {
				$conf->global->MMIPRODUCT_STOCK_NEGATIVE_ALERT = $savedAlert;
			} else {
				unset($conf->global->MMIPRODUCT_STOCK_NEGATIVE_ALERT);
			}
		}

		$out['remaining'] = count($this->pendingLineIds(false));
		$blocked = $inv->getLines(array('state' => array(MMIInventory::LINE_CONFLICT, MMIInventory::LINE_OTHERPRODUCT, MMIInventory::LINE_ERROR, MMIInventory::LINE_RECOUNT)));
		if ($out['remaining'] == 0 && count($blocked) == 0) {
			if ($inv->setState($user, MMIInventory::STATE_DONE) > 0) {
				$out['finished'] = true;
			}
		}
		return $out;
	}

	/**
	 * Régularise une ligne : fiche lot créée ou complétée par Productlot, mouvement créé par
	 * MouvementStock daté à l'instant de référence (D064), avec le code d'inventaire et la DDM.
	 *
	 * @param  User   $user Auteur
	 * @param  object $l    Ligne calculée (computeLines)
	 * @param  int    $now  Instant de la régularisation (date de « comptage » des non-comptés)
	 * @return string       'done' | 'ignored' | motif d'erreur
	 */
	protected function regulateLine($user, $l, $now)
	{
		global $conf;
		$inv = $this->inv;
		$p = $this->db->prefix();

		if ($l->treatment === 'blocked') {
			return 'Ligne en conflit : à trancher au contrôle';
		}
		if ($l->treatment === 'ignore') {
			$this->db->query("UPDATE ".$p."mmiinventory_line SET state = '".MMIInventory::LINE_IGNORED."', error = NULL, date_regul = '".$this->db->idate($now)."' WHERE fk_inventorydet = ".((int) $l->id));
			return 'ignored';
		}

		$counted = (float) $l->target;
		$ecart = (float) $l->ecart_calc;
		$countTs = ($l->treatment === 'counted' && $l->date_counted_ts) ? $l->date_counted_ts : $now;
		$sellby = '';
		$error = '';

		$this->db->begin();

		// 1. Fiche lot : créée ou complétée avant le mouvement, jamais en SQL direct.
		if (!empty($l->batch)) {
			$retained = !empty($l->ddm_resolved) ? $l->ddm_resolved : (string) $l->ddm_counted;
			$lot = new Productlot($this->db);
			$found = $lot->fetch(0, $l->fk_product, $l->batch);
			if ($found > 0) {
				$fiche = $lot->sellby ? dol_print_date($lot->sellby, '%Y-%m-%d', 'tzserver') : '';
				if ($fiche === '' && $retained !== '') {
					$lot->sellby = $inv->ddmToTs($retained);
					if ($lot->update($user) <= 0) {
						$error = 'Fiche lot non complétée : '.($lot->error ? $lot->error : implode(', ', $lot->errors));
					}
				} elseif ($fiche !== '' && $retained !== '' && $fiche !== $retained) {
					$error = 'DDM de la fiche lot ('.$inv->formatDdm($fiche).') différente de la DDM retenue ('.$inv->formatDdm($retained).') : la fiche a changé depuis le comptage, à trancher';
				} elseif ($fiche === '' && $retained === '' && $counted > 0) {
					$error = 'DDM non renseignée : lot en stock sans DDM refusé';
				}
				$sellby = $lot->sellby ? $lot->sellby : '';
			} elseif ($counted > 0 || $ecart != 0) {
				if ($retained === '') {
					$error = 'Lot inconnu sans DDM : fiche lot non créée';
				} else {
					$lot = new Productlot($this->db);
					$lot->entity = $conf->entity;
					$lot->fk_product = (int) $l->fk_product;
					$lot->batch = $l->batch;
					$lot->sellby = $inv->ddmToTs($retained);
					$lot->origin = 'inventory';
					$lot->origin_id = $inv->id;
					if ($lot->create($user) <= 0) {
						$error = 'Fiche lot non créée : '.($lot->error ? $lot->error : implode(', ', $lot->errors));
					} else {
						$sellby = $lot->sellby;
					}
				}
			}
		}

		// 2. Mouvement daté à l'instant de référence.
		$mvid = 0;
		if ($error === '' && $ecart != 0) {
			$mvt = new MouvementStock($this->db);
			$mvt->setOrigin('inventory', $inv->id);
			$label = 'Inventaire '.$inv->ref;
			$r = $mvt->_create($user, (int) $l->fk_product, (int) $l->fk_warehouse, $ecart, ($ecart > 0 ? 0 : 1), 0, $label, $inv->inventorycode, $inv->date_ref, '', $sellby, (string) $l->batch);
			if ($r <= 0) {
				$error = 'Mouvement refusé : '.trim($mvt->error.' '.implode(', ', (array) $mvt->errors));
				if ($error === 'Mouvement refusé :') {
					$error = 'Mouvement refusé (code '.$r.')';
				}
			} else {
				$mvid = (int) $r;
			}
		}

		// 3. Ligne du cœur et complément. Requêtes ciblées sur les colonnes du cœur
		//    (qty_view, qty_regulated, fk_movement, pmp_expected) : InventoryLine::update réécrirait
		//    toute la ligne depuis l'objet, et fk_movement n'est pas déclaré dans ses champs en v19.
		if ($error === '') {
			$sql = "UPDATE ".$p."inventorydet SET qty_view = ".((float) $counted).", qty_regulated = ".((float) $ecart).",";
			$sql .= " fk_movement = ".($mvid > 0 ? $mvid : "NULL").", pmp_expected = ".((float) $l->product_pmp);
			$sql .= " WHERE rowid = ".((int) $l->id);
			if (!$this->db->query($sql)) {
				$error = $this->db->lasterror();
			}
		}
		if ($error === '') {
			$sql = "UPDATE ".$p."mmiinventory_line SET state = '".MMIInventory::LINE_DONE."', error = NULL,";
			$sql .= " qty_counted = ".((float) $counted).", qty_mvt_between = ".((float) $l->mvt_between).",";
			$sql .= " ecart = ".((float) $ecart).", pmp = ".((float) $l->product_pmp).", fk_movement = ".($mvid > 0 ? $mvid : "NULL").",";
			$sql .= " date_counted = '".$this->db->idate($countTs)."', date_regul = '".$this->db->idate($now)."'";
			if ($l->treatment === 'zero') {
				$sql .= ", warning = 'Non compté : mis à zéro'";
			}
			if (!empty($l->batch) && empty($l->fk_product_lot) && !empty($lot->id)) {
				$sql .= ", fk_product_lot = ".((int) $lot->id);
			}
			$sql .= " WHERE fk_inventorydet = ".((int) $l->id);
			if (!$this->db->query($sql)) {
				$error = $this->db->lasterror();
			}
		}

		if ($error !== '') {
			$this->db->rollback();
			$this->db->query("UPDATE ".$p."mmiinventory_line SET state = '".MMIInventory::LINE_ERROR."', error = '".$this->db->escape($error)."' WHERE fk_inventorydet = ".((int) $l->id));
			return $error;
		}
		$this->db->commit();
		return 'done';
	}

	/**
	 * Contrôles de fin (chapitre 53 § 7), à afficher au rapport.
	 *
	 * @return array Liste de array('code', 'label', 'ok' => bool, 'details' => string[])
	 */
	public function finalChecks()
	{
		$inv = $this->inv;
		$p = $this->db->prefix();
		$checks = array();
		$lines = $inv->getLines();

		// 1. Stock du lot = compté + mouvements postérieurs au comptage.
		$bad = array(); $n = 0;
		foreach ($lines as $l) {
			if ($l->state !== MMIInventory::LINE_DONE) {
				continue;
			}
			$n++;
			$after = $inv->movementsSum($l->fk_product, $l->batch, $l->date_counted_ts, null);
			$expected = round((float) $l->qty_counted + $after, 6);
			$current = round($inv->currentQty($l->fk_product, $l->batch), 6);
			if (abs($expected - $current) > 0.000001) {
				$bad[] = $l->product_ref.($l->batch ? ' lot '.$l->batch : '').' : stock '.$current.' ≠ compté '.$l->qty_counted.' + mouvements postérieurs '.$after;
			}
		}
		$checks[] = array('code' => 'stock_equals_count', 'label' => 'Stock du lot = compté + mouvements postérieurs au comptage ('.$n.' ligne(s) régularisée(s))',
			'ok' => count($bad) == 0, 'details' => $bad);

		// 2. Aucun lot en stock du périmètre sans DDM.
		$bad = array();
		$sql = "SELECT pr.ref, pb.batch, pb.qty FROM ".$p."product_batch as pb";
		$sql .= " INNER JOIN ".$p."product_stock as ps ON ps.rowid = pb.fk_product_stock";
		$sql .= " INNER JOIN ".$p."product as pr ON pr.rowid = ps.fk_product";
		$sql .= " LEFT JOIN ".$p."product_lot as pl ON pl.fk_product = ps.fk_product AND pl.batch = pb.batch";
		$sql .= " WHERE ps.fk_entrepot = ".((int) $inv->fk_warehouse)." AND pb.qty <> 0 AND (pl.rowid IS NULL OR pl.sellby IS NULL)";
		$res = $this->db->query($sql);
		while ($res && ($o = $this->db->fetch_object($res))) {
			$bad[] = $o->ref.' lot '.$o->batch.' ('.$o->qty.')';
		}
		$checks[] = array('code' => 'no_lot_without_ddm', 'label' => 'Aucun lot en stock de l\'entrepôt sans DDM', 'ok' => count($bad) == 0, 'details' => $bad);

		// 3. Aucune ligne non traitée.
		$bad = array();
		foreach ($lines as $l) {
			if (in_array($l->state, array(MMIInventory::LINE_CONFLICT, MMIInventory::LINE_OTHERPRODUCT, MMIInventory::LINE_ERROR, MMIInventory::LINE_TODO, MMIInventory::LINE_COUNTED, MMIInventory::LINE_RECOUNT), true)) {
				$bad[] = $l->product_ref.($l->batch ? ' lot '.$l->batch : '').' : '.MMIInventory::stateLabel($l->state).($l->error ? ' — '.$l->error : '');
			}
		}
		$checks[] = array('code' => 'nothing_pending', 'label' => 'Aucune ligne en conflit, en erreur ou non traitée', 'ok' => count($bad) == 0, 'details' => $bad);

		return $checks;
	}

	/**
	 * Totaux avant / après (chapitre 53 § 7) : quantités et valeur au PMP, écarts positifs et négatifs.
	 *
	 * @return array
	 */
	public function totals()
	{
		$lines = $this->inv->computeLines($this->inv->getLines());
		$t = array('qty_before' => 0.0, 'value_before' => 0.0, 'qty_after' => 0.0, 'value_after' => 0.0,
			'qty_plus' => 0.0, 'value_plus' => 0.0, 'qty_minus' => 0.0, 'value_minus' => 0.0, 'negative_lots' => array(),
			'n_ignored' => 0, 'qty_ignored' => 0.0, 'value_ignored' => 0.0, 'qty_between' => 0.0, 'value_between' => 0.0);
		foreach ($lines as $l) {
			$pmp = $l->pmp_calc;
			// Ligne laissée telle quelle (non comptée, mode « ignorer ») : ni avant ni après, comptée à part.
			// Sinon « avant » porte tout le théorique de la photo et « après » seulement le compté : un
			// inventaire partiel affichait une perte fictive de tout le stock non compté (RM4112, 22/12/2026).
			if ($l->treatment === 'ignore' || $l->state === MMIInventory::LINE_IGNORED) {
				$t['n_ignored']++;
				$t['qty_ignored'] += (float) $l->qty_theo;
				$t['value_ignored'] += (float) $l->qty_theo * $pmp;
				continue;
			}
			$t['qty_before'] += (float) $l->qty_theo;
			$t['value_before'] += (float) $l->qty_theo * $pmp;
			if ((float) $l->qty_theo < 0) {
				$t['negative_lots'][] = $l->product_ref.($l->batch ? ' lot '.$l->batch : '').' : théorique '.$l->qty_theo;
			}
			// Mouvements entre la photo et le comptage (ventes…) : ni stock d'avant, ni écart d'inventaire.
			// avant + mouvements pendant l'inventaire + écarts = après.
			$t['qty_between'] += (float) $l->mvt_between;
			$t['value_between'] += (float) $l->mvt_between * $pmp;
			$after = $l->target === null ? 0.0 : (float) $l->target;
			$t['qty_after'] += $after;
			$t['value_after'] += $after * $pmp;
			$e = (float) $l->ecart_calc;
			if ($e > 0) {
				$t['qty_plus'] += $e;
				$t['value_plus'] += $e * $pmp;
			} elseif ($e < 0) {
				$t['qty_minus'] += $e;
				$t['value_minus'] += $e * $pmp;
			}
		}
		return $t;
	}

	/**
	 * Export CSV valorisé (comptable) : une ligne par ligne d'inventaire.
	 *
	 * @return string CSV (séparateur « ; », UTF-8 avec BOM pour le tableur)
	 */
	public function exportCsv()
	{
		$inv = $this->inv;
		$lines = $inv->computeLines($inv->getLines());
		$rows = array();
		$rows[] = array('inventaire', 'reference_produit', 'libelle', 'lot', 'ddm_fiche', 'ddm_comptee', 'origine', 'etat',
			'theorique_reference', 'mouvements_entre_reference_et_comptage', 'compte', 'ecart', 'pmp', 'valeur_ecart',
			'valeur_avant', 'valeur_apres', 'date_comptage', 'mouvement', 'erreur');
		foreach ($lines as $l) {
			$pmp = $l->pmp_calc;
			$target = $l->target === null ? '' : $l->target;
			$rows[] = array($inv->ref, $l->product_ref, $l->product_label, (string) $l->batch, $inv->formatDdm($l->ddm_fiche),
				$inv->formatDdm($l->ddm_resolved ? $l->ddm_resolved : $l->ddm_counted), MMIInventory::originLabel($l->origin), MMIInventory::stateLabel($l->state),
				$this->num($l->qty_theo), $this->num($l->mvt_between), $target === '' ? '' : $this->num($target), $this->num($l->ecart_calc),
				$this->num($pmp), $this->num($l->ecart_calc * $pmp), $this->num($l->qty_theo * $pmp), $target === '' ? '' : $this->num($target * $pmp),
				$l->date_counted ? $l->date_counted : '', $l->fk_movement ? $l->fk_movement : '', (string) $l->error);
		}
		$fh = fopen('php://temp', 'r+');
		foreach ($rows as $r) {
			fputcsv($fh, $r, ';');
		}
		rewind($fh);
		$csv = stream_get_contents($fh);
		fclose($fh);
		return "\xEF\xBB\xBF".$csv;
	}

	/**
	 * Nombre au format tableur français (virgule décimale).
	 *
	 * @param  float  $v Valeur
	 * @return string
	 */
	protected function num($v)
	{
		return str_replace('.', ',', (string) round((float) $v, 6));
	}
}
