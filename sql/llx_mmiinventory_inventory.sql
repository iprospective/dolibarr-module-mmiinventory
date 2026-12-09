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

-- Complément d'un inventaire du cœur (llx_inventory) géré par mmiinventory (D063).
-- Une ligne ici = marqueur « inventaire mmiinventory » : les écrans du cœur refusent de le
-- valider ou de le régulariser (hook inventorycard).

CREATE TABLE llx_mmiinventory_inventory(
	rowid				integer AUTO_INCREMENT PRIMARY KEY NOT NULL,
	entity				integer DEFAULT 1 NOT NULL,
	fk_inventory		integer NOT NULL,				-- llx_inventory.rowid
	date_ref			datetime NULL,					-- instant de référence = photo (D064)
	include_zero		smallint DEFAULT 0 NOT NULL,	-- produits à stock nul inclus dans la photo
	uncounted_mode		varchar(16) DEFAULT 'zero' NOT NULL,	-- zero | ignore
	blind				smallint DEFAULT 0 NOT NULL,	-- comptage aveugle
	state				varchar(16) DEFAULT 'brouillon' NOT NULL,	-- brouillon | comptage | controle | regularise | annule
	inventorycode		varchar(128) NULL,				-- code des mouvements de régularisation
	date_start			datetime NULL,
	fk_user_start		integer NULL,
	date_control		datetime NULL,
	fk_user_control		integer NULL,
	date_regul			datetime NULL,
	fk_user_regul		integer NULL,
	note				text NULL,
	datec				datetime NULL,
	tms					timestamp DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=innodb;
