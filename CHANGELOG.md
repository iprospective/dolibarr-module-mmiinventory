# Changelog — MMIInventory (« MMI Inventaire (lots et DDM) »)

Module Dolibarr d'iProspective. Branche d'intégration `19.0`.

## Non publié — branche `4112-mmiinventory-v1-lot1` (2026-12)
- Version déclarée `development` (module en cours de développement, posé dans le fork 19.0-mmi pour essai).
- Tables complémentaires `llx_mmiinventory_inventory`, `_line`, `_count` ; inventaires dans les tables du
  cœur (D063), colonnes ATM jamais écrites, garde sur l'écran du cœur (hook `inventorycard`, clés étrangères).
- Création d'un inventaire et photo du stock par lot à l'instant de référence (F001, D064).
- Import CSV des comptages avec passage à blanc obligatoire et compte rendu (F008) : lot manquant de la
  liste ajouté, lot inconnu avec DDM obligatoire (D065), conflit DDM, lot d'un autre produit, lot proche.
- Écart = compté − (théorique + mouvements entre la référence et le comptage) (F006).
- Contrôle (filtres, conflits DDM tranchés), régularisation par paquets avec reprise (F009), contrôles de
  fin, totaux, export CSV valorisé (F010).
- Tests : unitaires, intégration (base de dev, transaction annulée), rendu des écrans.

## Squelette (2026-12)
- Descripteur `modMMIInventory` (numéro 437828, famille products), dépendances mmicommon, mmiproduct,
  stock et lots ; droits lire, compter, contrôler, régulariser, administrer (RM4112).
- Page de configuration en onglets (moteur mmicommon RM4001), page « À propos », langues fr_FR / en_US.
