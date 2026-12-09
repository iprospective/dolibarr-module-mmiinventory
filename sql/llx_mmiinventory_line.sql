-- Copyright (C) 2026 Mathieu Moulin <mathieu@iprospective.fr>
--
-- This program is free software: you can redistribute it and/or modify
-- it under the terms of the GNU General Public License as published by
-- the Free Software Foundation, either version 3 of the License, or
-- (at your option) any later version.
--
-- This program is distributed in the hope that it will be useful,
-- but WITHOUT ANY WARRANTY; without even the implied warranty of
-- MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
-- GNU General Public License for more details.
--
-- You should have received a copy of the GNU General Public License
-- along with this program.  If not, see <https://www.gnu.org/licenses/>.

-- Complément d'une ligne d'inventaire du cœur (llx_inventorydet) : produit × entrepôt × lot.
-- llx_inventorydet n'a pas d'extrafields en v19 (D063).

CREATE TABLE llx_mmiinventory_line(
	rowid				integer AUTO_INCREMENT PRIMARY KEY NOT NULL,
	entity				integer DEFAULT 1 NOT NULL,
	fk_inventory		integer NOT NULL,				-- llx_inventory.rowid
	fk_inventorydet		integer NOT NULL,				-- llx_inventorydet.rowid = identifiant de ligne
	fk_product			integer NOT NULL,
	fk_warehouse		integer NOT NULL,
	batch				varchar(128) NULL,				-- lot normalisé (NULL : produit sans lots)
	fk_product_lot		integer NULL,					-- fiche lot native quand elle existe
	ddm_photo			date NULL,						-- DDM de la fiche lot au moment de la photo / de l'ajout
	ddm_counted			date NULL,						-- DDM saisie au comptage
	ddm_resolved		date NULL,						-- DDM retenue par le contrôleur après un conflit
	fk_user_resolve		integer NULL,
	qty_theo			double DEFAULT 0 NOT NULL,		-- théorique à l'instant de référence
	qty_counted			double NULL,					-- somme des saisies actives (NULL : non compté)
	qty_mvt_between		double NULL,					-- mouvements du lot entre la référence et le comptage (figé à la régularisation)
	date_counted		datetime NULL,					-- date-heure du comptage (dernière saisie active)
	origin				varchar(16) DEFAULT 'photo' NOT NULL,	-- photo | comptage | import
	state				varchar(16) DEFAULT 'a_compter' NOT NULL,	-- a_compter | compte | conflit_ddm | autre_produit | erreur | regularise | ignore
	warning				varchar(255) NULL,				-- alerte non bloquante (lot proche…)
	error				text NULL,						-- erreur de régularisation, ou motif du conflit
	ecart				double NULL,					-- écart régularisé
	pmp					double NULL,					-- PMP retenu pour la valorisation
	fk_movement			integer NULL,					-- mouvement de stock créé
	date_regul			datetime NULL,
	datec				datetime NULL,
	tms					timestamp DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=innodb;
