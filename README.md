# MMIInventory — « MMI Inventaire (lots et DDM) »

Module Dolibarr (éditeur **iProspective / Mathieu Moulin**, GPL v3) d'inventaire physique par
**produit × entrepôt × lot**, la **DDM** (date de durabilité minimale, `llx_product_lot.sellby`)
étant une donnée de premier rang du comptage.

- **Famille** : products · **Numéro** : 437828 · **Dolibarr** : 19, puis 24 (D073) · **PHP** : ≥ 7.4
- **Dépend de** : `modMMICommon`, `modMMIProduct`, `modStock`, `modProductBatch`
- **Spécification** : CDC dolibarr, chapitres 50 à 53 (RM4030) ; développement RM4112.

## Principes (non négociables du CDC)

1. La DDM d'un lot compté est saisie ou confirmée ; jamais de correction silencieuse.
2. Une seule source de vérité pour la DDM : la fiche lot native (`Productlot`), jamais écrite en SQL direct.
3. On vend pendant l'inventaire : écart = compté − (théorique à l'instant de référence + mouvements
   du lot entre cet instant et le comptage) (D064).
4. Rien d'invisible : chaque refus, conflit ou erreur est affiché et laissé à trancher.
5. Les mouvements passent par `MouvementStock` (triggers, synchro boutique, alertes).
6. Les inventaires sont rangés dans `llx_inventory` / `llx_inventorydet` (D063), complétées par les
   tables du module.

## Configuration

Accueil > Configuration > Modules > MMI Inventaire : traitement par défaut des non-comptés,
produits à stock nul, comptage aveugle, taille des paquets de régularisation.

## Ne pas toucher

- Le module externe ATM `custom/inventory`, qui partage les tables d'inventaire du cœur.
- Le cœur Dolibarr : aucun patch.
