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
 * \file    mmiinventory/class/mmiinventory_sheet.class.php
 * \ingroup mmiinventory
 * \brief   Feuilles de comptage (tableurs) : le second mode de comptage, à côté de l'écran.
 *
 * Une feuille est numérotée dans son inventaire (code « <réf. inventaire>-F01 »), porte un
 * périmètre (texte, catégorie, non comptées seulement) et s'exporte en CSV avec une ligne par ligne
 * d'inventaire, identifiée par son identifiant (colonne « ligne »), plus les lots connus hors liste.
 * Le compteur remplit les quantités, corrige une DDM, ajoute en bas les lots ou DDM absents.
 *
 * Incrémental et sans double compte : chaque import d'une feuille REMPLACE les saisies du précédent
 * import de la même feuille (elles sont annulées, et restent tracées), sans toucher aux autres
 * feuilles ni aux saisies faites à l'écran. Une feuille réexportée revient pré-remplie avec ce
 * qu'elle a déjà apporté, lignes ajoutées comprises : on la complète et on la réimporte.
 */

require_once __DIR__.'/mmiinventory.class.php';

/**
 * Feuilles de comptage d'un inventaire.
 */
class MMIInventorySheet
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
	 * Code d'une feuille : « <réf. inventaire>-F01 ».
	 *
	 * @param  int    $num Numéro
	 * @return string
	 */
	public function code($num)
	{
		return $this->inv->ref.'-F'.sprintf('%02d', (int) $num);
	}

	/**
	 * Numéro d'une feuille d'après son code, s'il appartient à cet inventaire.
	 *
	 * @param  string $code Code lu (casse et espaces de bord indifférents)
	 * @return int          Numéro, 0 si le code n'est pas une feuille de cet inventaire
	 */
	public function numFromCode($code)
	{
		$c = strtoupper(trim((string) $code));
		$prefix = strtoupper($this->inv->ref).'-F';
		if (strpos($c, $prefix) !== 0 || !ctype_digit(substr($c, strlen($prefix)))) {
			return 0;
		}
		return (int) substr($c, strlen($prefix));
	}

	/**
	 * Crée une feuille.
	 *
	 * @param  User   $user  Auteur
	 * @param  string $label Libellé (zone, compteur)
	 * @param  array  $opts  filter_text, fk_categorie, only_uncounted, with_known_lots
	 * @return int           Numéro de la feuille, <0 si erreur
	 */
	public function create($user, $label, $opts = array())
	{
		global $conf;
		$p = $this->db->prefix();
		$this->db->begin();
		$res = $this->db->query("SELECT MAX(num) as m FROM ".$p."mmiinventory_sheet WHERE fk_inventory = ".((int) $this->inv->id)." FOR UPDATE");
		$o = $res ? $this->db->fetch_object($res) : null;
		$num = ($o && $o->m) ? ((int) $o->m + 1) : 1;
		$sql = "INSERT INTO ".$p."mmiinventory_sheet (entity, fk_inventory, num, label, filter_text, fk_categorie, only_uncounted, with_known_lots, fk_user_author, datec)";
		$sql .= " VALUES (".((int) $conf->entity).", ".((int) $this->inv->id).", ".$num.", ".($label !== '' ? "'".$this->db->escape(dol_trunc($label, 250, 'right', 'UTF-8', 1))."'" : "NULL").",";
		$sql .= " ".(!empty($opts['filter_text']) ? "'".$this->db->escape(dol_trunc(trim($opts['filter_text']), 120, 'right', 'UTF-8', 1))."'" : "NULL").",";
		$sql .= " ".(!empty($opts['fk_categorie']) ? ((int) $opts['fk_categorie']) : "NULL").",";
		$sql .= " ".(!empty($opts['only_uncounted']) ? 1 : 0).", ".(isset($opts['with_known_lots']) && !$opts['with_known_lots'] ? 0 : 1).",";
		$sql .= " ".((int) $user->id).", '".$this->db->idate(dol_now())."')";
		if (!$this->db->query($sql)) {
			$this->error = $this->db->lasterror();
			$this->db->rollback();
			return -1;
		}
		$this->db->commit();
		return $num;
	}

	/**
	 * Une feuille.
	 *
	 * @param  int         $num Numéro
	 * @return object|null
	 */
	public function fetch($num)
	{
		$res = $this->db->query("SELECT * FROM ".$this->db->prefix()."mmiinventory_sheet WHERE fk_inventory = ".((int) $this->inv->id)." AND num = ".((int) $num));
		$o = $res ? $this->db->fetch_object($res) : null;
		if ($o) {
			$o->code = $this->code($o->num);
		}
		return $o;
	}

	/**
	 * Feuilles de l'inventaire, avec le nombre de saisies actives apportées par chacune.
	 *
	 * @return array Objets feuille (+ code, author, nb_counts, nb_lines)
	 */
	public function fetchAll()
	{
		$p = $this->db->prefix();
		$out = array();
		$res = $this->db->query("SELECT s.*, u.login as author FROM ".$p."mmiinventory_sheet as s LEFT JOIN ".$p."user as u ON u.rowid = s.fk_user_author WHERE s.fk_inventory = ".((int) $this->inv->id)." ORDER BY s.num");
		while ($res && ($o = $this->db->fetch_object($res))) {
			$o->code = $this->code($o->num);
			$c = $this->db->fetch_object($this->db->query("SELECT COUNT(*) as n, COUNT(DISTINCT fk_inventorydet) as l FROM ".$p."mmiinventory_count WHERE fk_inventory = ".((int) $this->inv->id)." AND cancelled = 0 AND import_ref LIKE '".$this->db->escape($this->db->escapeforlike($o->code)).":%'"));
			$o->nb_counts = $c ? (int) $c->n : 0;
			$o->nb_lines = $c ? (int) $c->l : 0;
			$out[] = $o;
		}
		return $out;
	}

	/**
	 * Saisies actives apportées par une feuille, par ligne : quantité totale et dernière DDM.
	 *
	 * @param  string $code Code de la feuille
	 * @return array        lineid => array('qty' => float, 'ddm' => 'AAAA-MM-JJ'|'')
	 */
	public function sheetCounts($code)
	{
		$out = array();
		$res = $this->db->query("SELECT fk_inventorydet, qty, ddm FROM ".$this->db->prefix()."mmiinventory_count WHERE fk_inventory = ".((int) $this->inv->id)." AND cancelled = 0 AND import_ref LIKE '".$this->db->escape($this->db->escapeforlike($code)).":%' ORDER BY date_count, rowid");
		while ($res && ($o = $this->db->fetch_object($res))) {
			$id = (int) $o->fk_inventorydet;
			if (!isset($out[$id])) {
				$out[$id] = array('qty' => 0.0, 'ddm' => '');
			}
			$out[$id]['qty'] += (float) $o->qty;
			if (!empty($o->ddm)) {
				$out[$id]['ddm'] = substr($o->ddm, 0, 10);
			}
		}
		return $out;
	}

	/**
	 * Lignes d'une feuille à exporter : lignes du périmètre, lignes que la feuille a déjà apportées
	 * (même hors périmètre : lots ajoutés), puis lots connus hors liste des produits du périmètre.
	 *
	 * @param  object $sheet Feuille (fetch)
	 * @return array         Lignes : sheet, line, ref, label, batch, ddm (JJ/MM/AAAA), theo, qty
	 */
	public function rows($sheet)
	{
		$inv = $this->inv;
		$p = $this->db->prefix();
		$mine = $this->sheetCounts($sheet->code);
		$inCat = null;
		if (!empty($sheet->fk_categorie)) {
			$inCat = array();
			$res = $this->db->query("SELECT fk_product FROM ".$p."categorie_product WHERE fk_categorie = ".((int) $sheet->fk_categorie));
			while ($res && ($o = $this->db->fetch_object($res))) {
				$inCat[(int) $o->fk_product] = 1;
			}
		}
		$needle = !empty($sheet->filter_text) ? mb_strtolower($sheet->filter_text, 'UTF-8') : '';
		$out = array();
		$products = array();
		$listed = array();
		foreach ($inv->getLines() as $l) {
			$own = isset($mine[(int) $l->id]);
			$inScope = true;
			if ($inCat !== null && !isset($inCat[(int) $l->fk_product])) {
				$inScope = false;
			}
			if ($needle !== '' && strpos(mb_strtolower($l->product_ref.' '.$l->product_label, 'UTF-8'), $needle) === false) {
				$inScope = false;
			}
			if ($inScope && !empty($sheet->only_uncounted) && $l->qty_counted !== null) {
				$inScope = false;
			}
			if (!$own && (!$inScope || $l->state === MMIInventory::LINE_DONE)) {
				continue;
			}
			if ($inScope) {
				$products[(int) $l->fk_product] = $l;
			}
			$listed[MMIInventoryRules::lineKey($l->fk_product, $l->batch)] = 1;
			$ddm = $own && $mine[(int) $l->id]['ddm'] !== '' ? $mine[(int) $l->id]['ddm'] : (!empty($l->ddm_fiche) ? $l->ddm_fiche : (string) $l->ddm_counted);
			$out[] = array('sheet' => $sheet->code, 'line' => (int) $l->id, 'ref' => $l->product_ref, 'label' => $l->product_label,
				'batch' => (string) $l->batch, 'ddm' => $l->batch ? $inv->formatDdm($ddm) : '', 'ddm_sort' => $ddm,
				'theo' => (float) $l->qty_theo, 'qty' => $own ? $mine[(int) $l->id]['qty'] : null);
		}
		// Lots connus hors liste des produits à lots du périmètre (cas le plus fréquent de l'inventaire),
		// limités à ceux qui peuvent encore être en rayon : DDM pas dépassée de plus que le délai de
		// sortie automatique de mmiproductdluo (MMIPRODUCTDLUO_PERIME_ALLONGE, 90 jours). Sans cette
		// borne, tout l'historique des lots du produit arrive sur la feuille (×5 sur un entrepôt réel).
		if (!empty($sheet->with_known_lots) && count($products)) {
			$ids = array_map('intval', array_keys($products));
			$ref = $inv->date_ref ? $inv->date_ref : dol_now();
			$since = $ref - getDolGlobalInt('MMIPRODUCTDLUO_PERIME_ALLONGE', 90) * 86400;
			$res = $this->db->query("SELECT fk_product, batch, DATE(sellby) as ddm FROM ".$p."product_lot WHERE fk_product IN (".implode(',', $ids).") AND entity IN (".getEntity('productlot').") AND sellby IS NOT NULL AND sellby >= '".$this->db->idate($since)."'");
			while ($res && ($o = $this->db->fetch_object($res))) {
				$l = $products[(int) $o->fk_product];
				if (empty($l->tobatch) || isset($listed[MMIInventoryRules::lineKey($o->fk_product, $o->batch)])) {
					continue;
				}
				$out[] = array('sheet' => $sheet->code, 'line' => '', 'ref' => $l->product_ref, 'label' => $l->product_label,
					'batch' => (string) $o->batch, 'ddm' => $inv->formatDdm((string) $o->ddm), 'ddm_sort' => (string) $o->ddm, 'theo' => 0.0, 'qty' => null);
			}
		}
		usort($out, function ($a, $b) {
			$c = strcmp($a['ref'], $b['ref']);
			if ($c === 0) {
				$c = strcmp($a['ddm_sort'] !== '' ? $a['ddm_sort'] : '9999', $b['ddm_sort'] !== '' ? $b['ddm_sort'] : '9999');
			}
			return $c === 0 ? strcmp($a['batch'], $b['batch']) : $c;
		});
		return $out;
	}

	/**
	 * Feuille au format CSV (« ; », UTF-8 avec BOM, pour le tableur). Le stock attendu n'y figure
	 * pas en comptage aveugle.
	 *
	 * @param  object $sheet Feuille (fetch)
	 * @return string        CSV
	 */
	public function exportCsv($sheet)
	{
		$blind = (int) $this->inv->blind;
		$head = array('feuille', 'ligne', 'ref', 'libelle', 'lot', 'ddm');
		if (!$blind) {
			$head[] = 'stock_attendu';
		}
		$head[] = 'qte';
		$head[] = 'a_verifier';
		$fh = fopen('php://temp', 'r+');
		fwrite($fh, "\xEF\xBB\xBF");
		fputcsv($fh, $head, ';');
		foreach ($this->rows($sheet) as $r) {
			$row = array($r['sheet'], $r['line'], $r['ref'], $r['label'], $r['batch'], $r['ddm']);
			if (!$blind) {
				$row[] = $r['line'] === '' ? '' : str_replace('.', ',', (string) round($r['theo'], 3));
			}
			$row[] = $r['qty'] === null ? '' : str_replace('.', ',', (string) round($r['qty'], 3));
			// Lot sans DDM connue : le compteur doit la relever, sinon la ligne restera en conflit.
			$row[] = ($r['batch'] !== '' && $r['ddm'] === '') ? 'DDM à relever sur l\'étiquette' : '';
			fputcsv($fh, $row, ';');
		}
		rewind($fh);
		$csv = stream_get_contents($fh);
		fclose($fh);
		return $csv;
	}

	/**
	 * Note l'import d'une feuille.
	 *
	 * @param  User $user Auteur
	 * @param  int  $num  Numéro
	 * @return bool
	 */
	public function markImported($user, $num)
	{
		return (bool) $this->db->query("UPDATE ".$this->db->prefix()."mmiinventory_sheet SET nb_import = nb_import + 1, date_last_import = '".$this->db->idate(dol_now())."', fk_user_last_import = ".((int) $user->id)." WHERE fk_inventory = ".((int) $this->inv->id)." AND num = ".((int) $num));
	}
}
