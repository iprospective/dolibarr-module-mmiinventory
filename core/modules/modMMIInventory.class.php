<?php
/* Copyright (C) 2004-2018  Laurent Destailleur     <eldy@users.sourceforge.net>
 * Copyright (C) 2018-2019  Nicolas ZABOURI         <info@inovea-conseil.com>
 * Copyright (C) 2019-2020  Frédéric France         <frederic.france@netlogic.fr>
 * Copyright (C) 2026 Mathieu Moulin <mathieu@iprospective.fr>
 *
 * This program is free software; you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation; either version 3 of the License, or
 * (at your option) any later version.
 *
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
 * GNU General Public License for more details.
 *
 * You should have received a copy of the GNU General Public License
 * along with this program. If not, see <https://www.gnu.org/licenses/>.
 */

/**
 * \defgroup   mmiinventory     Module MMIInventory
 * \brief      Inventaire physique par lot avec DDM (iProspective).
 *
 * \file       htdocs/custom/mmiinventory/core/modules/modMMIInventory.class.php
 * \ingroup    mmiinventory
 * \brief      Descripteur du module MMIInventory
 */
include_once DOL_DOCUMENT_ROOT.'/core/modules/DolibarrModules.class.php';

/**
 * Descripteur du module MMIInventory.
 *
 * Inventaire physique par produit × entrepôt × lot, DDM comprise (RM4030 / RM4112).
 * Les inventaires sont rangés dans les tables du cœur (llx_inventory, llx_inventorydet — D063),
 * complétées par les tables du module (llx_mmiinventory_*).
 */
class modMMIInventory extends DolibarrModules
{
	/**
	 * Constructeur : nom, constantes, répertoires, droits, menus.
	 *
	 * @param DoliDB $db Database handler
	 */
	public function __construct($db)
	{
		global $langs, $conf;
		$this->db = $db;

		// Identifiant unique du module (vérifié libre, RM4112).
		$this->numero = 437828;

		$this->rights_class = 'mmiinventory';
		$this->family = "products";
		$this->module_position = '91';
		$this->name = preg_replace('/^mod/i', '', get_class($this));
		$this->description = "MMIInventoryDescription";
		$this->descriptionlong = "MMIInventoryDescription";

		$this->editor_name = 'MMI Mathieu Moulin iProspective';
		$this->editor_url = 'https://iprospective.fr';

		$this->version = 'development';
		$this->const_name = 'MAIN_MODULE_'.strtoupper($this->name);
		$this->picto = 'inventory';

		$this->module_parts = array(
			'triggers' => 0,
			'login' => 0,
			'substitutions' => 0,
			'menus' => 0,
			'tpl' => 0,
			'barcode' => 0,
			'models' => 0,
			'printing' => 0,
			'theme' => 0,
			'css' => array(),
			'js' => array(),
			// Garde sur les écrans d'inventaire du cœur : un inventaire mmiinventory n'y est ni
			// validé, ni enregistré, ni supprimé (chapitre 53 § 1).
			'hooks' => array('inventorycard'),
			'moduleforexternal' => 0,
		);

		$this->dirs = array("/mmiinventory/temp");

		$this->config_page_url = array("setup.php@mmiinventory");

		$this->hidden = false;
		// mmiproduct : stock d'un lot à un instant, alerte de stock négatif mise en sourdine
		// pendant la régularisation (chapitre 53 § 0).
		$this->depends = array('modMMICommon', 'modMMIProduct', 'modStock', 'modProductBatch');
		$this->requiredby = array();
		$this->conflictwith = array();

		$this->langfiles = array("mmiinventory@mmiinventory");

		$this->phpmin = array(7, 4);
		// Cible : Dolibarr 19 (inventaire de janvier 2027), puis 24 (D073).
		$this->need_dolibarr_version = array(19, -3);

		$this->warnings_activation = array();
		$this->warnings_activation_ext = array();

		// Les constantes viennent de core/parameters.inc.php (fusionnées dans init()).
		$this->const = array();

		if (!isset($conf->mmiinventory) || !isset($conf->mmiinventory->enabled)) {
			$conf->mmiinventory = new stdClass();
			$conf->mmiinventory->enabled = 0;
		}

		$this->tabs = array();
		$this->dictionaries = array();
		$this->boxes = array();
		$this->cronjobs = array();

		// Droits (chapitre 53 § 8) : lire · compter · contrôler · régulariser · administrer.
		// Test dans le code : $user->hasRight('mmiinventory', '<droit>').
		$this->rights = array();
		$r = 0;
		$this->rights[$r][0] = $this->numero.sprintf("%02d", $r + 1);
		$this->rights[$r][1] = 'Lire les inventaires';
		$this->rights[$r][4] = 'read';
		$r++;
		$this->rights[$r][0] = $this->numero.sprintf("%02d", $r + 1);
		$this->rights[$r][1] = 'Compter (saisies et import des comptages)';
		$this->rights[$r][4] = 'count';
		$r++;
		$this->rights[$r][0] = $this->numero.sprintf("%02d", $r + 1);
		$this->rights[$r][1] = 'Contrôler (conflits, recomptages, passage en contrôle)';
		$this->rights[$r][4] = 'control';
		$r++;
		$this->rights[$r][0] = $this->numero.sprintf("%02d", $r + 1);
		$this->rights[$r][1] = 'Régulariser (création des mouvements de stock)';
		$this->rights[$r][4] = 'regulate';
		$r++;
		$this->rights[$r][0] = $this->numero.sprintf("%02d", $r + 1);
		$this->rights[$r][1] = 'Administrer (création, annulation, paramètres)';
		$this->rights[$r][4] = 'admin';
		$r++;

		// Menu Produits > Stock, distinct de l'inventaire du cœur (« Inventaires ») et du module ATM.
		$this->menu = array();
		$r = 0;
		$this->menu[$r++] = array(
			'fk_menu' => 'fk_mainmenu=products,fk_leftmenu=stock',
			'type' => 'left',
			'titre' => 'MMIInventoryMenu',
			'prefix' => img_picto('', 'inventory', 'class="paddingright pictofixedwidth"'),
			'mainmenu' => 'products',
			// Jamais le leftmenu du parent (stock), sinon les entrées suivantes s'y rattachent (RM3411).
			'leftmenu' => 'mmiinventory',
			'url' => '/mmiinventory/list.php',
			'langs' => 'mmiinventory@mmiinventory',
			'position' => 1100 + $r,
			'enabled' => 'isModEnabled("mmiinventory")',
			'perms' => '$user->hasRight("mmiinventory", "read")',
			'target' => '',
			'user' => 0,
		);
		$this->menu[$r++] = array(
			'fk_menu' => 'fk_mainmenu=products,fk_leftmenu=mmiinventory',
			'type' => 'left',
			'titre' => 'MMIInventoryMenuNew',
			'mainmenu' => 'products',
			'leftmenu' => 'mmiinventory_new',
			'url' => '/mmiinventory/card.php?action=create',
			'langs' => 'mmiinventory@mmiinventory',
			'position' => 1100 + $r,
			'enabled' => 'isModEnabled("mmiinventory")',
			'perms' => '$user->hasRight("mmiinventory", "admin")',
			'target' => '',
			'user' => 0,
		);
	}

	/**
	 * Activation du module : constantes, tables, droits, menus.
	 *
	 * Rien de destructif : les tables sont créées si absentes, aucune donnée n'est effacée.
	 *
	 * @param  string $options Options ('', 'noboxes')
	 * @return int             1 si OK, 0 si KO
	 */
	public function init($options = '')
	{
		global $conf, $langs;

		require_once __DIR__.'/../../../mmicommon/lib/mmi_parameters.lib.php';
		$paramFile = __DIR__.'/../../core/parameters.inc.php';
		if (is_file($paramFile)) {
			$arrayofparameters = array();
			require $paramFile;
			$this->const = mmi_parameters_merge_const($this->const, $arrayofparameters);
		}

		$result = $this->_load_tables('/mmiinventory/sql/');
		if ($result < 0) {
			return -1;
		}

		$sql = array();

		return $this->_init($sql, $options);
	}

	/**
	 * Désactivation : retire constantes, droits et menus. Les tables et les données restent.
	 *
	 * @param  string $options Options ('', 'noboxes')
	 * @return int             1 si OK, 0 si KO
	 */
	public function remove($options = '')
	{
		$sql = array();
		return $this->_remove($sql, $options);
	}
}
