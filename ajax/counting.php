<?php
/* Copyright (C) 2026 Mathieu Moulin <mathieu@iprospective.fr>
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 *
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
 * GNU General Public License for more details.
 *
 * You should have received a copy of the GNU General Public License
 * along with this program.  If not, see <https://www.gnu.org/licenses/>.
 */

/**
 * \file    mmiinventory/ajax/counting.php
 * \ingroup mmiinventory
 * \brief   Écran de comptage, appels ajax (réponse JSON).
 *
 * action=search  (GET)  q            → produits trouvés
 * action=product (GET)  fk_product   → produit, lignes et lots connus, saisies
 * action=save    (POST) lineid | fk_product + batch, qty, ddm, confirm[] → issue de la saisie + produit à jour
 * action=cancel  (POST) countid      → issue + produit à jour
 *
 * Les écritures exigent le droit « compter » et le jeton de la page.
 */

if (!defined('NOTOKENRENEWAL')) {
	define('NOTOKENRENEWAL', 1);
}
if (!defined('NOREQUIREMENU')) {
	define('NOREQUIREMENU', 1);
}
if (!defined('NOREQUIREHTML')) {
	define('NOREQUIREHTML', 1);
}
if (!defined('NOREQUIREAJAX')) {
	define('NOREQUIREAJAX', 1);
}

require_once __DIR__.'/../env.inc.php';
require_once __DIR__.'/../main_load.inc.php';
require_once __DIR__.'/../class/mmiinventory_counting.class.php';
require_once __DIR__.'/../lib/mmiinventory.lib.php';

/**
 * Réponse JSON et fin.
 *
 * @param  array $data Données
 * @param  int   $code Code HTTP
 * @return void
 */
function mmiinventory_json($data, $code = 200)
{
	if (!headers_sent()) {
		http_response_code($code);
		header('Content-Type: application/json; charset=UTF-8');
	}
	print json_encode($data);
	exit;
}

if (!isModEnabled('mmiinventory') || !$user->hasRight('mmiinventory', 'read')) {
	mmiinventory_json(array('status' => 'erreur', 'message' => 'Accès refusé'), 403);
}

$id = GETPOST('id', 'int');
$action = GETPOST('action', 'aZ09');
$inv = new MMIInventory($db);
if (!($id > 0) || $inv->fetch($id) <= 0) {
	mmiinventory_json(array('status' => 'erreur', 'message' => 'Inventaire introuvable'), 404);
}
$counting = new MMIInventoryCounting($inv);

if (in_array($action, array('save', 'cancel'), true)) {
	if (!$user->hasRight('mmiinventory', 'count')) {
		mmiinventory_json(array('status' => 'erreur', 'message' => 'Droit « compter » manquant'), 403);
	}
	if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !mmiinventory_check_token()) {
		mmiinventory_json(array('status' => 'erreur', 'message' => 'Jeton de sécurité invalide : recharger la page'), 400);
	}
}

switch ($action) {
	case 'search':
		$found = $counting->searchProducts(GETPOST('q', 'alphanohtml'));
		mmiinventory_json(array('status' => 'ok', 'products' => $found));
		break;

	case 'product':
		$view = $counting->productView(GETPOST('fk_product', 'int'));
		if ($view === null) {
			mmiinventory_json(array('status' => 'erreur', 'message' => $counting->error), 404);
		}
		$view['status'] = 'ok';
		mmiinventory_json($view);
		break;

	case 'save':
		$confirm = GETPOST('confirm', 'array');
		$r = $counting->save($user, array(
			'lineid' => GETPOST('lineid', 'int'),
			'fk_product' => GETPOST('fk_product', 'int'),
			'batch' => GETPOST('batch', 'alphanohtml'),
			'qty' => GETPOST('qty', 'alphanohtml'),
			'ddm' => GETPOST('ddm', 'alphanohtml'),
			'confirm' => is_array($confirm) ? $confirm : array(),
			'source' => GETPOST('source', 'aZ09'),
		));
		$r['view'] = $counting->productView(GETPOST('fk_product', 'int'));
		mmiinventory_json($r);
		break;

	case 'cancel':
		$r = $counting->cancel($user, GETPOST('countid', 'int'));
		$r['view'] = $counting->productView(GETPOST('fk_product', 'int'));
		mmiinventory_json($r);
		break;

	default:
		mmiinventory_json(array('status' => 'erreur', 'message' => 'Action inconnue'), 400);
}
