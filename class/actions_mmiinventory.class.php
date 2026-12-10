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
 * \file    mmiinventory/class/actions_mmiinventory.class.php
 * \ingroup mmiinventory
 * \brief   Hooks : garde sur les écrans d'inventaire du cœur (chapitre 53 § 1).
 */

/**
 * Hooks du module MMIInventory.
 */
class ActionsMMIInventory
{
	/** @var DoliDB */
	public $db;
	public $error = '';
	public $errors = array();
	public $results = array();
	public $resprints = '';

	/**
	 * @param DoliDB $db Base
	 */
	public function __construct($db)
	{
		$this->db = $db;
	}

	/**
	 * Écrans d'inventaire du cœur (contexte inventorycard) : toute action sur un inventaire géré
	 * par mmiinventory est refusée (validation, enregistrement, remise en brouillon, suppression,
	 * modification des quantités…). La validation du cœur effacerait les lignes et recalculerait
	 * l'écart contre le stock courant (D063). La simple consultation reste possible.
	 *
	 * @param  array  $parameters Paramètres du hook
	 * @param  object $object     Inventaire du cœur
	 * @param  string $action     Action demandée
	 * @return int                0 : rien à dire ; -1 : action refusée
	 */
	public function doActions($parameters, &$object, &$action)
	{
		$contexts = explode(':', isset($parameters['context']) ? $parameters['context'] : '');
		if (!in_array('inventorycard', $contexts) || empty($action) || in_array($action, array('view', 'list'), true)) {
			return 0;
		}
		if (!is_object($object) || empty($object->id)) {
			return 0;
		}
		dol_include_once('/mmiinventory/class/mmiinventory.class.php');
		if (!class_exists('MMIInventory') || !MMIInventory::isManaged($this->db, $object->id)) {
			return 0;
		}
		global $langs;
		$langs->load('mmiinventory@mmiinventory');
		$this->errors[] = $langs->trans('MMIInventoryCoreActionRefused', $object->ref);
		$action = '';
		return -1;
	}
}
