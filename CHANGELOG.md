# Changelog — MMIInventory (« MMI Inventaire (lots et DDM) »)

Module Dolibarr d'iProspective. Branche d'intégration `19.0`.

## Non publié — branche `4112-lot-par-ddm` (2026-12-23)
- **Ligne sans lot mais avec DDM** (feuilles et import, demande de Mathieu en test sur la prod) : lot de même
  DDM retenu (inventaire, puis fiches lot ; le premier, avec avertissement s'il y en a plusieurs), sinon nouveau
  lot annoncé au passage à blanc, numéro tiré de la DDM (`MMIINVENTORY_NEWLOT_FORMAT`, défaut `%d%m%y`,
  suffixe si pris) ; fiche lot créée à la régularisation (`MMIInventoryImport::batchFromDdm`).
- **Quantité mise dans `stock_attendu`** sur une ligne ajoutée : refusée avec un motif explicite (elle passait
  pour « non comptée »).

## Non publié — branche `4112-reimport-diff` (2026-12-23)
- **Réimport d'une feuille : les différences avant d'écraser** (demande de Mathieu en test sur la prod). Au
  passage à blanc, un tableau compare l'import précédent de la feuille et le fichier : lignes modifiées
  (quantité avant → après, DDM changée), ajoutées, retirées (vidées ou supprimées : leur saisie sera
  annulée), nouveaux lots, avec le compte de chaque type et des inchangées
  (`MMIInventoryImport::diffWithPrevious`). Test dans `sheets_test.php`.

## Non publié — branche `4112-totaux-lots-en-stock` (2026-12-22) — constats de la simulation sur deux zones
- **Totaux justes pour un inventaire partiel** : les lignes non comptées laissées telles quelles (mode
  « ignorer ») sortent de « avant » comme de « après » et sont affichées à part (rapport de fin, PDF). Avant,
  « avant » portait tout le théorique de la photo et « après » seulement le compté : une perte fictive de
  tout le stock non compté (20 132 → 6 305 affiché pour −1 réel sur la simulation).
  Les **mouvements pendant l'inventaire** (ventes entre la photo et le comptage) ont leur propre ligne :
  avant + mouvements pendant l'inventaire + écarts = après.
- **Lots attendus non trouvés** (`MMIInventory::isMissing`) : stock attendu, et compté 0 ou mis à zéro faute
  de comptage. Avertissement en tête de l'onglet Contrôle (en comptage et en contrôle) et filtre
  *Attendus non trouvés* : le cas de l'oubli, typiquement un produit rangé dans deux zones.
- **Listes allégées** : onglet Lignes, lots sans stock attendu ni saisie masqués par défaut (case pour les
  afficher, une recherche les retrouve) ; écran de comptage, lots connus sans stock attendu repliés sous un
  lien ; feuilles de comptage, lots connus hors liste décochés par défaut.
- Test `test/integration/partial_missing_test.php` ; test de fumée étendu (lignes, filtre, repli).

## Non publié — branche `3997-fusion-corrections-atm` (2026-12) — inventaire ATM
- Script `scripts/atm_merge_corrections.php` (classe `MMIInventoryAtmMerge`) : fusionne dans un inventaire
  du module ATM les corrections de stock faites après sa régulation (lots absents ajoutés, comptages
  corrigés), passage à blanc par défaut, rejouable (table `llx_mmiinventory_atm_merge`, créée au premier
  lancement si le module n'a pas été réactivé), bornes `--until` / `--since`. Essayé sur l'inventaire réel
  de décembre 2025 (copie) : 93 corrections du 31/12/2025 (27 comptages corrigés « FIX », 58 lots absents
  ajoutés dont 11 produits entiers, 8 compléments ; 1 414 unités), second passage vide.

## Non publié — branche `4112-lignes-historique` (2026-12) — lignes et historique
- Onglet **Lignes** : tous les lots de l'inventaire avec stock attendu, compté, écart, nombre de
  comptages (et d'annulations), compteurs, état, origine, péremption ; filtres texte, état, « comptées
  plusieurs fois ». En comptage aveugle, le stock attendu n'est montré qu'aux contrôleurs.
- Onglet **Historique** : chaque saisie (saisie quand, par qui, lot, DDM, quantité, origine écran / scan /
  feuille Fxx et sa ligne / import, compté quand, annulée par qui et quand), récapitulatif par personne,
  filtres personne, origine, ligne, texte, actives / annulées.
- Fiche : lien vers les lignes, explication du brouillon (aucune ligne avant la photo) et du comptage aveugle.
- Correctif : date de création renseignée dans la table d'inventaire du cœur.
- Documentation (README) mise à jour : mise en service et droits, deux modes de comptage, feuilles,
  recomptage, péremption, historique, tests.

## Non publié — branche `4112-feuilles-de-comptage` (2026-12) — second mode de comptage
- **Feuilles de comptage** (tableurs), à côté de l'écran : numérotées par inventaire (`<réf>-F01`…),
  périmètre (référence ou libellé, catégorie, non comptées seulement), export CSV avec une ligne par
  ligne d'inventaire **identifiée par son identifiant**, plus les lots connus hors liste encore en
  rayon (DDM pas dépassée de plus de `MMIPRODUCTDLUO_PERIME_ALLONGE`, 90 j) ; stock attendu masqué en
  comptage aveugle ; colonne `a_verifier` (« DDM à relever ») pour les lots sans DDM.
- **Import incrémental sans double compte** : chaque import d'une feuille remplace les saisies du
  précédent import de la même feuille (annulées, tracées), sans toucher aux autres feuilles ni aux
  saisies de l'écran ; réexport pré-rempli ; quantité vide = non comptée ; lignes ajoutées en bas
  (lot connu, nouveau lot avec DDM, DDM au mois) rattachées à la feuille ; garde-fous (feuille d'un
  autre inventaire, deux feuilles par fichier, ligne inconnue, référence changée).
- Nouvelle table `llx_mmiinventory_sheet` : **réactiver le module** après déploiement.
- Répétition au volume réel en mode `--feuilles`.

## Non publié — branche `4112-controle-recomptage-pdf` (2026-12) — compléments du contrôle
- **Remise à recompter** (chapitre 53 § 5.3) : depuis le contrôle, avec un motif ; les saisies de la
  ligne sont annulées (tracées), la ligne est exclue de la régularisation et **empêche la clôture**
  tant qu'elle n'est pas recomptée ; en contrôle, seules ces lignes acceptent une saisie (écran de
  comptage compris). Signalée par les contrôles de fin.
- **Alertes de péremption** (§ 4) à l'instant de référence, sur les paliers de mmiproductdluo :
  DDM proche (seuil antigaspi), dépassée, périmée (au-delà du délai de vente) ; pastille sur la ligne
  et filtre « Péremption » au contrôle. Jour calendaire en heure du serveur.
- **PDF de synthèse** (§ 7) depuis le rapport : identité, avancement, contrôles de fin, totaux,
  péremption, 30 plus gros écarts en valeur.
- Répétition au volume réel : mesure du PDF et relevé de la péremption à la photo.

## Non publié — branche `4112-ecran-comptage` (2026-12) — lot 2
- Écran de comptage (onglet « Comptage », chapitre 53 § 5.2) : recherche par référence, libellé ou
  code-barres (un scan ou une référence exacte ouvre le produit), lots du produit **y compris à stock 0
  et hors liste**, triés par DDM ; saisie ligne par ligne en ajax, identifiée par l'identifiant de ligne ;
  DDM de la fiche pré-remplie (confirmée d'un geste) ; nouveau lot avec DDM obligatoire (MM/AAAA accepté) ;
  confirmation demandée pour un lot d'un autre produit ou un lot proche ; historique et annulation des
  saisies ; théorique masqué en comptage aveugle. Plusieurs compteurs : les saisies s'additionnent.
- Classe `MMIInventoryCounting` (mêmes règles que l'import, appliquées à une saisie), point d'entrée
  `ajax/counting.php` (droit « compter » et jeton exigés pour écrire).
- Répétition technique rejouable au volume réel : `test/rehearsal/volume_rehearsal.php` (photo, import simulé
  avec les cas RM3997, conflits, régularisation par paquets, contrôles de fin, chronométrés ; transaction annulée).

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
