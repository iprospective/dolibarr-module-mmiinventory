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

ALTER TABLE llx_mmiinventory_line ADD UNIQUE INDEX uk_mmiinventory_line_fk_inventorydet (fk_inventorydet);
ALTER TABLE llx_mmiinventory_line ADD INDEX idx_mmiinventory_line_inventory_state (fk_inventory, state);
ALTER TABLE llx_mmiinventory_line ADD INDEX idx_mmiinventory_line_product (fk_inventory, fk_product);
-- Garde : la validation du cœur efface les lignes (DELETE FROM llx_inventorydet) ; elle échoue
-- tant que les compléments existent.
ALTER TABLE llx_mmiinventory_line ADD CONSTRAINT fk_mmiinventory_line_fk_inventorydet FOREIGN KEY (fk_inventorydet) REFERENCES llx_inventorydet (rowid);
