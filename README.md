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

## Parcours (lot 1)

Menu **Produits > Stock > Inventaires lots et DDM** (distinct de l'inventaire du cœur et du module ATM).

1. **Créer** l'inventaire (entrepôt, non-comptés mis à zéro ou ignorés, produits à stock nul, comptage
   aveugle). Par défaut la photo est prise à la création : son heure est l'**instant de référence** (D064).
2. **Photo** : une ligne par produit × entrepôt × lot en stock (négatif compris), avec la DDM de la fiche lot.
3. **Import CSV** des comptages (onglet *Import CSV*) : passage à blanc obligatoire, compte rendu
   appliquées / créées / rejetées avec motif, puis application. Un lot connu absent de la liste (stock 0)
   est ajouté sur le bon produit, sans doublon de fiche lot ; un lot inconnu exige sa DDM
   (JJ/MM/AAAA ou MM/AAAA = dernier jour du mois, D065).
4. **Contrôle** : filtres écarts, conflits, lots ajoutés, non comptés, erreurs, alertes ; un conflit de DDM
   se tranche (garder la DDM de la fiche, ou retenir la DDM comptée qui corrige la fiche par `Productlot`).
5. **Régularisation** par paquets (prévisualisation : mouvements et valeur au PMP) ; mouvements
   `MouvementStock` datés à l'instant de référence, code `INV-<réf>`, DDM du lot ; reprise des lignes en
   erreur ; alerte de stock négatif de mmiproduct en sourdine pendant les paquets.
6. **Rapport de fin** : contrôles automatiques, totaux avant / après, export CSV valorisé.

Format CSV : `Référence;Entrepôt;Lot;DDM;Quantité;Date comptage;confirme_autre_produit` (en-têtes reconnus
sans accents ni casse, séparateur `;`, `,` ou tabulation, UTF-8 ou Windows-1252). La référence peut être un
code-barres. Entrepôt, date du comptage et confirmation sont facultatifs. Plusieurs lignes du même lot
s'additionnent.

## Modèle de données (D063)

- `llx_inventory` / `llx_inventorydet` (cœur, partagées avec ATM) : seules les colonnes du cœur sont écrites ;
  la validation du cœur n'est jamais appelée.
- `llx_mmiinventory_inventory` : marqueur, instant de référence, options, état, code des mouvements.
- `llx_mmiinventory_line` : complément d'une ligne (lot, fiche lot, DDM photo / comptée / retenue,
  théorique, compté, mouvements entre référence et comptage, origine, état, alerte, erreur, écart, PMP, mouvement).
- `llx_mmiinventory_count` : saisies (quantité, DDM, date, auteur, source, annulation).
- Garde : hook `inventorycard` (actions refusées sur l'écran du cœur) et clés étrangères vers les tables du
  cœur (la validation du cœur, qui efface les lignes, échoue).

## Tests

À lancer sur l'env de dev uniquement (transactions annulées, aucun email) :

```
php7.4 test/unit/rules_test.php                       # règles pures (DDM, lots, écart)
php7.4 test/integration/inventory_lot1_test.php       # parcours complet sur la base de dev
php7.4 test/smoke/pages_smoke_test.php                # rendu des écrans
```

## Configuration

Accueil > Configuration > Modules > MMI Inventaire : traitement par défaut des non-comptés,
produits à stock nul, comptage aveugle, taille des paquets de régularisation.

## Ne pas toucher

- Le module externe ATM `custom/inventory`, qui partage les tables d'inventaire du cœur.
- Le cœur Dolibarr : aucun patch.
