<?php
/* Copyright (C) 2026 Mathieu Moulin <mathieu@iprospective.fr>
 * GPL-3.0-or-later
 */

// Onglets de la page de configuration (moteur mmicommon RM4001). Chaque séparateur nomme son
// onglet ('tab') ; les paramètres qui le suivent en héritent. Un mmicommon sans gestion des
// onglets ignore ces clés et affiche la page à plat.
$arrayofparametertabs = array(
	'inventory'=>array('label'=>'MMIInventoryTabInventory'),
	'regul'=>array('label'=>'MMIInventoryTabRegul'),
);

// Paramètres du module : source unique pour la page de configuration et l'activation.
// L'ordre et les séparateurs font la mise en page de l'écran de configuration.
$arrayofparameters = array(

	// ------------------------------------------- Valeurs proposées à la création d'un inventaire
	'MMIINVENTORY_SEC_DEFAULTS'=>array('type'=>'separator', 'enabled'=>1, 'tab'=>'inventory'),
	// Traitement des lots du théorique non comptés : « zero » (mis à zéro) ou « ignore ».
	'MMIINVENTORY_UNCOUNTED_DEFAULT'=>array('type'=>'array', 'enabled'=>1, 'default'=>'zero',
		'list'=>array(
			'zero'=>'MMIInventoryUncountedZero',
			'ignore'=>'MMIInventoryUncountedIgnore',
		)),
	// Produits sans stock dans l'entrepôt inclus dans la photo (produits sans lots seulement).
	'MMIINVENTORY_INCLUDE_ZERO_DEFAULT'=>array('type'=>'yesno', 'enabled'=>1, 'default'=>0),
	// Comptage aveugle : le théorique n'est pas montré au compteur (écran de comptage, lot 2).
	'MMIINVENTORY_BLIND_DEFAULT'=>array('type'=>'yesno', 'enabled'=>1, 'default'=>0),
	'MMIINVENTORY_NEWLOT_FORMAT'=>array('type'=>'string', 'enabled'=>1, 'default'=>'%d%m%y'),

	// ------------------------------------------------------------------------- Régularisation
	'MMIINVENTORY_SEC_REGUL'=>array('type'=>'separator', 'enabled'=>1, 'tab'=>'regul'),
	// Nombre de lignes traitées par paquet de régularisation.
	'MMIINVENTORY_REGUL_BATCH_SIZE'=>array('type'=>'numeric', 'enabled'=>1, 'default'=>'50'),
);
