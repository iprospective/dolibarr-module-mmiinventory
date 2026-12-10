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

-- Saisies de comptage : une par comptage d'un compteur sur une ligne. La quantité comptée d'une
-- ligne est la somme de ses saisies actives (deux compteurs s'additionnent).

CREATE TABLE llx_mmiinventory_count(
	rowid				integer AUTO_INCREMENT PRIMARY KEY NOT NULL,
	entity				integer DEFAULT 1 NOT NULL,
	fk_inventory		integer NOT NULL,
	fk_inventorydet		integer NOT NULL,				-- ligne comptée
	qty					double NOT NULL,
	ddm					date NULL,						-- DDM saisie avec ce comptage
	date_count			datetime NOT NULL,				-- date-heure du comptage
	source				varchar(16) DEFAULT 'ecran' NOT NULL,	-- ecran | scan | import
	import_ref			varchar(128) NULL,				-- fichier et ligne d'origine pour un import
	fk_user_author		integer NOT NULL,
	cancelled			smallint DEFAULT 0 NOT NULL,
	date_cancel			datetime NULL,
	fk_user_cancel		integer NULL,
	datec				datetime NULL,
	tms					timestamp DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=innodb;
