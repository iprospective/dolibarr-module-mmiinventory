# MMIInventory — « MMI Inventaire (lots et DDM) »

Module Dolibarr (éditeur **iProspective / Mathieu Moulin**, GPL v3) d'inventaire physique par
**produit × entrepôt × lot**, la **DDM** (date de durabilité minimale, `llx_product_lot.sellby`)
étant une donnée de premier rang du comptage.

- **Famille** : products · **Numéro** : 437828 · **Dolibarr** : 19, puis 24 (D073) · **PHP** : ≥ 7.4
- **Version déclarée** : `development` (en cours de développement)
- **Guide utilisateur** : https://dolibarr.pages.iprospective.fr/docs/inventaire-mmiinventory.html
- **Dépend de** : `modMMICommon`, `modMMIProduct`, `modStock`, `modProductBatch` ; lit les paliers de
  péremption de `mmiproductdluo` s'il est installé
- **Spécification** : CDC dolibarr, chapitres 50 à 53 (RM4030) ; développement RM4112.

## Principes (non négociables du CDC)

1. La DDM d'un lot compté est saisie ou confirmée ; jamais de correction silencieuse.
2. Une seule source de vérité pour la DDM : la fiche lot native (`Productlot`), jamais écrite en SQL direct.
3. On vend pendant l'inventaire : écart = compté − (théorique à l'instant de référence + mouvements
   du lot entre cet instant et le comptage) (D064).
4. Rien d'invisible : chaque refus, conflit ou erreur est affiché et laissé à trancher ; chaque saisie
   est tracée, une annulation ne l'efface pas.
5. Les mouvements passent par `MouvementStock` (triggers, synchro boutique, alertes).
6. Les inventaires sont rangés dans `llx_inventory` / `llx_inventorydet` (D063), complétées par les
   tables du module.

## Mise en service

1. Activer le module (Accueil > Configuration > Modules), ou le réactiver après une mise à jour qui
   ajoute une table (voir le ChangeLog).
2. **Donner les droits** aux utilisateurs : être administrateur ne suffit pas, et une activation en ligne
   de commande n'en donne à personne. Sans le droit *Lire*, le menu n'apparaît pas.

| Droit | Pour qui | Permet |
|---|---|---|
| Lire | tous | voir les inventaires, les lignes, l'historique, le rapport |
| Compter | compteurs | saisir à l'écran, feuilles de comptage, import |
| Contrôler | contrôleur | trancher les conflits, remettre à recompter, passer en contrôle ; voir le stock attendu en comptage aveugle |
| Régulariser | responsable | créer les mouvements de stock |
| Administrer | responsable | créer, démarrer, annuler un inventaire ; paramètres |

## Parcours

Menu **Produits › Stock › Inventaires lots et DDM** (distinct de l'inventaire du cœur et du module ATM).
Onglets d'un inventaire : *Fiche*, *Lignes*, *Comptage*, *Import CSV*, *Contrôle et régularisation*,
*Historique*, *Rapport de fin*.

1. **Créer** l'inventaire : entrepôt, non-comptés mis à zéro ou ignorés, produits à stock nul, comptage
   aveugle. Par défaut la photo est prise à la création : son heure est l'**instant de référence** (D064).
   Laissée décochée, l'inventaire reste en brouillon, **sans aucune ligne**, jusqu'au bouton
   *Démarrer (photo du stock)*.
2. **Photo** : une ligne par produit × entrepôt × lot en stock (négatif compris), avec la DDM de la fiche
   lot et le **stock attendu**. L'onglet **Lignes** les liste : stock attendu, compté, écart, nombre
   de comptages, compteurs, état. Les lots sans stock attendu ni saisie y sont **masqués par défaut**
   (case *Afficher aussi les lots sans stock* ; une recherche les retrouve). En **comptage aveugle**, le stock attendu est caché aux compteurs
   (écran, feuilles) et n'est montré qu'aux utilisateurs ayant le droit *Contrôler*.
3. **Compter**, de deux façons qui peuvent cohabiter (une zone se compte d'une seule façon) :
   - **à l'écran** (onglet *Comptage*) : recherche ou scan (une référence ou un code-barres exact ouvre le
     produit), les lots en stock du produit, les autres lots connus (stock 0, hors liste) **repliés** sous un
     lien *Afficher les N autres lots connus*, saisie ajax par ligne,
     DDM de la fiche pré-remplie, nouveau lot avec DDM obligatoire, confirmation pour un lot d'un autre
     produit ou un lot proche, historique et annulation des saisies de la ligne ;
   - **sur feuilles de comptage** (onglet *Import CSV*) : voir ci-dessous.
   Plusieurs compteurs peuvent compter le même lot : leurs saisies s'additionnent.
4. **Contrôle** : un avertissement en tête signale les **lots attendus non trouvés** — stock attendu, et
   compté 0 ou mis à zéro faute de comptage (option « zéro », ou lot non compté d'un produit compté
   ailleurs, typiquement un produit rangé dans deux zones) : c'est le cas de l'oubli, à vérifier avant de
   régulariser (filtre *Attendus non trouvés*). Filtres écarts, conflits, lots ajoutés, non comptés, erreurs, alertes, péremption
   (DDM proche, dépassée, périmée à l'instant de référence, paliers de mmiproductdluo), à recompter. Un
   conflit de DDM se tranche (garder la DDM de la fiche, ou retenir la DDM comptée qui corrige la fiche par
   `Productlot`). Une ligne douteuse se **remet à recompter** (motif) : ses saisies sont annulées, elle est
   exclue de la régularisation et empêche la clôture jusqu'au recomptage ; en contrôle, seules ces lignes
   acceptent une saisie.
5. **Régularisation** par paquets (prévisualisation : mouvements et valeur au PMP) ; mouvements
   `MouvementStock` datés à l'instant de référence, code `INV-<réf>`, DDM du lot ; fiche lot créée ou
   complétée avant le mouvement ; reprise des lignes en erreur ; alerte de stock négatif de mmiproduct en
   sourdine pendant les paquets.
6. **Rapport de fin** : contrôles automatiques, totaux avant / après **sur les lignes comptées ou mises à
   zéro** (les lignes non comptées d'un inventaire partiel, laissées telles quelles, sont comptées à part),
   export CSV valorisé, **PDF de synthèse**.

### Feuilles de comptage (tableur)

- Une feuille par zone ou par compteur, numérotée dans l'inventaire : `<réf>-F01`, `<réf>-F02`…
  Périmètre : référence ou libellé contient, catégorie de produits, lignes encore non comptées.
- Export CSV (`;`, UTF-8 avec BOM) : `feuille;ligne;ref;libelle;lot;ddm;stock_attendu;qte;a_verifier`.
  Une ligne par ligne d'inventaire, **identifiée par son identifiant** (colonne `ligne`, jamais par sa
  position). Sont ajoutés les lots connus du produit absents de la photo et encore en rayon (DDM pas
  dépassée de plus de `MMIPRODUCTDLUO_PERIME_ALLONGE`, 90 jours) **si la case est cochée à la création de la
  feuille** (décochée par défaut : elle alourdit beaucoup la feuille). `stock_attendu` est absent en comptage
  aveugle ; `a_verifier` signale les lots dont il faut relever la DDM.
- Remplissage : `qte` (vide = non comptée), `ddm` corrigée si l'étiquette diffère. Un lot ou une DDM absents
  s'ajoutent **en bas**, colonne `ligne` vide : ils sont rattachés à la feuille à l'import.
- **Réimport incrémental** : chaque import d'une feuille remplace les saisies du précédent import de la
  même feuille (annulées, tracées), sans toucher aux autres feuilles ni aux saisies de l'écran. Le passage à
  blanc d'un réimport montre **ce qui change** par rapport à l'import précédent : lignes modifiées (avant →
  après, DDM comprise), ajoutées, retirées (vidées : leur saisie sera annulée), nouveaux lots. Une feuille
  retéléchargée revient pré-remplie avec ce qu'elle a déjà apporté.
- Refusés : feuille d'un autre inventaire, deux feuilles dans un fichier, ligne inconnue, référence changée
  sur une ligne existante (un lot changé sur une ligne existante est traité comme un lot ajouté, avec alerte).

### Import CSV libre

`Référence;Entrepôt;Lot;DDM;Quantité;Date comptage;confirme_autre_produit` (en-têtes reconnus sans accents
ni casse, séparateur `;`, `,` ou tabulation, UTF-8 ou Windows-1252). La référence peut être un code-barres.
Entrepôt, date du comptage et confirmation sont facultatifs. Plusieurs lignes du même lot s'additionnent.
Passage à blanc obligatoire, compte rendu appliquées / créées / rejetées avec motif, puis application.

**Ligne sans numéro de lot mais avec sa DDM** (feuille ou import) : le lot du produit qui porte cette DDM est
retenu (d'abord parmi les lignes de l'inventaire, puis les fiches lot ; le premier s'il y en a plusieurs, avec
un avertissement) ; sinon un **nouveau lot** est annoncé au passage à blanc, numéroté d'après la DDM
(`MMIINVENTORY_NEWLOT_FORMAT`, défaut `%d%m%y` : 100127 pour le 10/01/2027 ; suffixe -2… si le numéro est pris).
Comme tout lot inconnu, sa fiche n'est créée qu'à la régularisation. Une ligne ajoutée avec la quantité dans
`stock_attendu` (colonne jamais lue) et `qte` vide est refusée avec ce motif, au lieu de passer pour non comptée.

Règles communes à l'écran, aux feuilles et à l'import : lot connu absent de la liste ajouté sur le bon
produit, sans doublon de fiche lot ; lot inconnu avec DDM obligatoire (JJ/MM/AAAA, ou MM/AAAA = dernier
jour du mois, D065) ; DDM différente de la fiche = conflit à trancher ; produit à lots sans lot refusé.

### Historique

L'onglet **Historique** retrace chaque ajout à l'inventaire : saisi quand, par qui, lot, DDM, quantité,
origine (écran, scan, feuille F01 et sa ligne, import de fichier), compté quand, et le cas échéant annulé
par qui et quand. Récapitulatif par personne (saisies actives et annulées, lignes, quantités) ; filtres par
personne, origine, ligne, texte, actives / annulées. Depuis l'onglet *Lignes*, le nombre de comptages d'une
ligne mène à son historique.

## Inventaire avec le module ATM : fusion des corrections d'après régulation

Tant que l'inventaire annuel se fait avec le module ATM « inventory », les lots absents de l'inventaire
sont notés sur une feuille, puis ajoutés **après la régulation** par « Corriger le stock » (titre de
l'inventaire en libellé ou en code). Le script suivant les **fusionne dans l'inventaire ATM** pour qu'il
soit complet (compté, écart, valorisation) :

```
php7.4 htdocs/custom/mmiinventory/scripts/atm_merge_corrections.php --inventory=<id> --pattern="INVENTAIRE 01-2027" [--until=…] [--since=…] [--apply] [--csv=compte-rendu.csv]
```

- Passage à blanc par défaut : liste chaque mouvement retenu et ce qu'il deviendra.
- Motif cherché sans tenir compte de la casse. Si les libellés ont été saisis librement (cas de décembre
  2025 : « INVENTAIRE AB1063 », « ◊INVENTAIRE »…), prendre un motif court (`--pattern=INVENTAIRE`) et
  borner la période (`--until="2025-12-31 23:59:59"`, `--since` au besoin).
- Retient les mouvements de l'**entrepôt des lignes** de l'inventaire (celui de l'en-tête peut être faux
  chez ATM), postérieurs à sa création, dont le libellé ou le code contient le motif ; exclut la
  régulation de l'inventaire lui-même.
- Lot absent : ligne ajoutée (théorique 0, compté = écart = mouvement), plus la ligne produit si le
  produit entier manquait. Lot présent mais mal compté : ligne complétée (compté et écart augmentés).
- **Rejouable** : chaque mouvement fusionné est noté dans `llx_mmiinventory_atm_merge`, jamais repris.
- Refuse un inventaire **pas encore régularisé** : la régulation d'ATM transformerait ensuite les quantités
  fusionnées en mouvements (stock compté deux fois). Ne jamais réenregistrer un inventaire ATM validé :
  `TInventory::save()` relance la régulation à chaque enregistrement au statut 1.
- Ne touche ni au stock ni aux mouvements. Faire un instantané de la base avant `--apply` en prod.

## Modèle de données (D063)

- `llx_inventory` / `llx_inventorydet` (cœur, partagées avec ATM) : seules les colonnes du cœur sont écrites ;
  la validation du cœur n'est jamais appelée.
- `llx_mmiinventory_inventory` : marqueur, instant de référence, options, état, code des mouvements.
- `llx_mmiinventory_line` : complément d'une ligne (lot, fiche lot, DDM photo / comptée / retenue,
  théorique, compté, mouvements entre référence et comptage, origine, état, alerte, erreur, écart, PMP, mouvement).
- `llx_mmiinventory_count` : saisies (quantité, DDM, date, auteur, source, référence d'import — le code de
  la feuille pour une feuille —, annulation et son auteur).
- `llx_mmiinventory_sheet` : feuilles de comptage (numéro, libellé, périmètre, imports).
- `llx_mmiinventory_atm_merge` : mouvements fusionnés dans un inventaire ATM (script de fusion).
- Garde : hook `inventorycard` (actions refusées sur l'écran du cœur) et clés étrangères vers les tables du
  cœur (la validation du cœur, qui efface les lignes, échoue).

## Tests

À lancer sur un env de dev uniquement (transactions annulées, aucun email), depuis `htdocs/custom` :

```
php7.4 mmiinventory/test/unit/rules_test.php                  # règles pures (DDM, lots, écart, péremption)
php7.4 mmiinventory/test/integration/inventory_lot1_test.php  # photo, import, contrôle, régularisation
php7.4 mmiinventory/test/integration/counting_lot2_test.php   # écran de comptage
php7.4 mmiinventory/test/integration/control_lot3_test.php    # recomptage, péremption, PDF
php7.4 mmiinventory/test/integration/sheets_test.php          # feuilles de comptage
php7.4 mmiinventory/test/integration/history_test.php         # lignes et historique
php7.4 mmiinventory/test/integration/atm_merge_test.php       # fusion des corrections dans un inventaire ATM
php7.4 mmiinventory/test/integration/partial_missing_test.php # inventaire partiel : totaux, attendus non trouvés
php7.4 mmiinventory/test/smoke/pages_smoke_test.php           # rendu de tous les écrans
php7.4 mmiinventory/test/rehearsal/volume_rehearsal.php [entrepôt] [graine] [--feuilles]
                                                              # répétition chronométrée au volume réel
```

## Configuration

Accueil > Configuration > Modules > MMI Inventaire : traitement par défaut des non-comptés,
produits à stock nul, comptage aveugle, taille des paquets de régularisation. Les seuils de péremption
viennent de mmiproductdluo (`MMIPRODUCTDLUO_ANTIGASPI`, `_PERIME`, `_PERIME_ALLONGE`).

## Ne pas toucher

- Le module externe ATM `custom/inventory`, qui partage les tables d'inventaire du cœur.
- Le cœur Dolibarr : aucun patch.
