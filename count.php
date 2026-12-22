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
 * \file    mmiinventory/count.php
 * \ingroup mmiinventory
 * \brief   Écran de comptage (chapitre 53 § 5.2) : recherche ou scan, lots du produit y compris à
 *          stock 0, saisie ligne par ligne en ajax, nouveau lot avec DDM obligatoire, historique et
 *          annulation des saisies. Plusieurs compteurs peuvent compter en même temps : les saisies
 *          s'additionnent.
 */

require_once 'env.inc.php';
require_once 'main_load.inc.php';
require_once __DIR__.'/class/mmiinventory.class.php';
require_once __DIR__.'/lib/mmiinventory.lib.php';

if (!isModEnabled('mmiinventory') || !$user->hasRight('mmiinventory', 'read')) {
	accessforbidden();
}
$langs->loadLangs(array('stocks', 'productbatch', 'mmiinventory@mmiinventory'));

$id = GETPOST('id', 'int');
$inv = new MMIInventory($db);
if (!($id > 0) || $inv->fetch($id) <= 0) {
	accessforbidden($langs->trans('MMIInventoryNotFound'));
}
$canCount = $user->hasRight('mmiinventory', 'count') && in_array($inv->state, array(MMIInventory::STATE_COUNTING, MMIInventory::STATE_CONTROL), true);

llxHeader('', $langs->trans('MMIInventoryTabCount'));
mmiinventory_banner($inv, 'count');

if ($inv->state === MMIInventory::STATE_CONTROL) {
	print '<div class="info" id="mmiinv-recount-only">'.$langs->trans('MMIInventoryCountRecountOnly').'</div>';
} elseif ($inv->state !== MMIInventory::STATE_COUNTING) {
	print '<div class="warning" id="mmiinv-readonly">'.$langs->trans('MMIInventoryCountClosed', MMIInventory::stateLabel($inv->state)).'</div>';
} elseif (!$user->hasRight('mmiinventory', 'count')) {
	print '<div class="warning" id="mmiinv-readonly">'.$langs->trans('MMIInventoryCountNoRight').'</div>';
}

$cfg = array(
	'url' => dol_buildpath('/mmiinventory/ajax/counting.php', 1),
	'id' => (int) $inv->id,
	'token' => newToken(),
	'canCount' => $canCount ? 1 : 0,
	'counting' => $inv->state === MMIInventory::STATE_COUNTING ? 1 : 0,
	'blind' => (int) $inv->blind,
	'fk_product' => GETPOST('fk_product', 'int'),
	'txt' => array(
		'batch' => $langs->transnoentitiesnoconv('Batch'),
		'ddmFiche' => $langs->transnoentitiesnoconv('MMIInventoryDdmFiche'),
		'theo' => $langs->transnoentitiesnoconv('MMIInventoryTheo'),
		'counted' => $langs->transnoentitiesnoconv('MMIInventoryCounted'),
		'state' => $langs->transnoentitiesnoconv('Status'),
		'qty' => $langs->transnoentitiesnoconv('Qty'),
		'add' => $langs->transnoentitiesnoconv('Add'),
		'cancel' => $langs->transnoentitiesnoconv('MMIInventoryCountCancel'),
		'cancelAsk' => $langs->transnoentitiesnoconv('MMIInventoryCountCancelAsk'),
		'noResult' => $langs->transnoentitiesnoconv('MMIInventoryCountNoResult'),
		'newBatch' => $langs->transnoentitiesnoconv('MMIInventoryCountNewBatch'),
		'ddmRule' => $langs->transnoentitiesnoconv('MMIInventoryDdmRule'),
		'noBatch' => $langs->transnoentitiesnoconv('MMIInventoryCountNoBatch'),
		'tobatch' => $langs->transnoentitiesnoconv('ManageLotSerial'),
		'history' => $langs->transnoentitiesnoconv('MMIInventoryCountHistory'),
		'error' => $langs->transnoentitiesnoconv('Error'),
		'otherLots' => $langs->transnoentitiesnoconv('MMIInventoryCountOtherLots'),
	),
);

print '<div class="mmiinv-count">';
print '<form id="mmiinv-search" class="marginbottomonly" onsubmit="return false;">';
print '<input type="text" id="mmiinv-q" class="minwidth300 maxwidth500" autocomplete="off" autofocus placeholder="'.dol_escape_htmltag($langs->trans('MMIInventoryCountSearch')).'"> ';
print '<button type="submit" class="button smallpaddingimp">'.$langs->trans('Search').'</button>';
print ' <span class="opacitymedium">'.$langs->trans('MMIInventoryCountSearchHelp').'</span>';
print '</form>';
print '<div id="mmiinv-msg"></div>';
print '<div id="mmiinv-results"></div>';
print '<div id="mmiinv-product"></div>';
print '</div>';
?>
<style>
.mmiinv-count .mmiinv-hist { font-size: 0.9em; }
.mmiinv-count .mmiinv-hist .cancelled { text-decoration: line-through; opacity: 0.6; }
.mmiinv-count input.qty { width: 6em; text-align: right; }
.mmiinv-count input.ddm { width: 7.5em; }
.mmiinv-count tr.mmiinv-flash { background: #e3f6e3 !important; }
</style>
<script>
(function () {
	var C = <?php echo json_encode($cfg); ?>;
	var T = C.txt;
	var current = 0;	// produit affiché

	function esc(s) {
		return String(s === null || s === undefined ? '' : s).replace(/[&<>"']/g, function (c) {
			return {'&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;'}[c];
		});
	}
	function num(v) {
		if (v === null || v === undefined) return '';
		return (Math.round(v * 1000) / 1000).toString().replace('.', ',');
	}
	function msg(text, kind) {
		var cls = kind === 'ok' ? 'ok' : (kind === 'warning' ? 'warning' : 'error');
		$('#mmiinv-msg').html(text ? '<div class="' + cls + '">' + esc(text) + '</div>' : '');
	}
	function focusSearch() {
		$('#mmiinv-q').trigger('focus').trigger('select');
	}

	function search() {
		var q = $.trim($('#mmiinv-q').val());
		if (q === '') return;
		$.getJSON(C.url, {id: C.id, action: 'search', q: q}, function (r) {
			var list = r.products || [];
			$('#mmiinv-results').empty();
			if (list.length === 1) {
				loadProduct(list[0].id, list[0].exact ? 'scan' : 'ecran');
				return;
			}
			if (!list.length) {
				msg(T.noResult, 'warning');
				$('#mmiinv-product').empty();
				return;
			}
			msg('');
			var h = '<table class="noborder centpercent"><tbody>';
			$.each(list, function (i, p) {
				h += '<tr class="oddeven"><td><a href="#" class="mmiinv-pick" data-id="' + p.id + '">' + esc(p.ref) + '</a></td><td>' + esc(p.label) + '</td><td class="opacitymedium">' + esc(p.barcode) + '</td></tr>';
			});
			$('#mmiinv-results').html(h + '</tbody></table>');
		}).fail(ajaxFail);
	}

	function loadProduct(pid, source) {
		$.getJSON(C.url, {id: C.id, action: 'product', fk_product: pid}, function (v) {
			$('#mmiinv-results').empty();
			render(v, source);
			var first = $('#mmiinv-product input.qty:first');
			if (first.length) first.trigger('focus');
		}).fail(ajaxFail);
	}

	function render(v, source) {
		if (!v || !v.product) return;
		current = v.product.id;
		var p = v.product;
		var h = '<div class="div-table-responsive-no-min"><table class="noborder centpercent" data-source="' + esc(source || 'ecran') + '">';
		h += '<tr class="liste_titre"><th colspan="' + (C.blind ? 6 : 7) + '">' + esc(p.ref) + ' — ' + esc(p.label)
			+ (p.barcode ? ' <span class="opacitymedium">(' + esc(p.barcode) + ')</span>' : '')
			+ (parseInt(p.tobatch, 10) ? ' <span class="badge badge-info">' + esc(T.tobatch) + '</span>' : '') + '</th></tr>';
		h += '<tr class="liste_titre"><th>' + esc(T.batch) + '</th><th>' + esc(T.ddmFiche) + '</th>' + (C.blind ? '' : '<th class="right">' + esc(T.theo) + '</th>')
			+ '<th class="right">' + esc(T.counted) + '</th><th>' + esc(T.state) + '</th><th>' + esc(T.qty) + ' / DDM</th><th></th></tr>';
		// Lots sans stock attendu ni saisie (connus hors liste, ou à stock 0) : repliés par défaut, pour ne
		// garder sous les yeux que les lots en stock ; un clic les déplie (un lot retrouvé se saisit là).
		var isOther = function (r) { return (r.lineid === 0 || (r.qty_theo !== null && parseFloat(r.qty_theo) === 0)) && r.qty_counted === null && !(r.counts && r.counts.length); };
		var nOther = 0, nMain = 0;
		$.each(v.rows, function (i, r) { if (isOther(r)) nOther++; else nMain++; });
		var fold = nOther > 0 && nMain > 0;
		$.each(v.rows, function (i, r) {
			var lot = r.batch === null || r.batch === '' ? '<span class="opacitymedium">' + esc(T.noBatch) + '</span>' : esc(r.batch);
			var ddmVal = r.ddm_counted_fr || r.ddm_fiche_fr;
			var other = fold && isOther(r);
			h += '<tr class="oddeven mmiinv-row' + (other ? ' mmiinv-other" style="display:none' : '') + '" data-lineid="' + r.lineid + '" data-batch="' + esc(r.batch === null ? '' : r.batch) + '">';
			h += '<td>' + lot + '</td><td>' + esc(r.ddm_fiche_fr) + '</td>';
			if (!C.blind) h += '<td class="right">' + num(r.qty_theo) + '</td>';
			h += '<td class="right"><b>' + num(r.qty_counted) + '</b></td>';
			h += '<td>' + esc(r.state_label) + (r.message ? '<br><span class="warning">' + esc(r.message) + '</span>' : '') + '</td>';
			h += '<td>';
			if (C.canCount && r.can_count) {
				h += '<input type="text" class="qty flat" inputmode="decimal" placeholder="' + esc(T.qty) + '"> ';
				if (r.batch !== null && r.batch !== '') {
					h += '<input type="text" class="ddm flat" value="' + esc(ddmVal) + '" placeholder="JJ/MM/AAAA" title="' + esc(T.ddmRule) + '">';
				}
			}
			h += '</td><td>' + (C.canCount && r.can_count ? '<button type="button" class="button smallpaddingimp mmiinv-save">' + esc(T.add) + '</button>' : '') + '</td></tr>';
			if (r.counts && r.counts.length) {
				h += '<tr class="oddeven mmiinv-hist"><td></td><td colspan="' + (C.blind ? 5 : 6) + '">' + esc(T.history) + ' : ';
				$.each(r.counts, function (j, c) {
					h += '<span class="' + (c.cancelled ? 'cancelled' : '') + '">' + esc(c.date) + ' ' + esc(c.login) + ' : <b>' + num(c.qty) + '</b>'
						+ (c.ddm ? ' (DDM ' + esc(c.ddm) + ')' : '') + ' [' + esc(c.source) + ']</span>';
					if (C.canCount && C.counting && !c.cancelled && r.state !== 'regularise') {
						h += ' <a href="#" class="mmiinv-cancel" data-countid="' + c.id + '">' + esc(T.cancel) + '</a>';
					}
					h += ' · ';
				});
				h += '</td></tr>';
			}
		});
		h += '</table></div>';
		if (fold) {
			h += '<div class="margintoponly"><a href="#" class="mmiinv-showother">' + esc(T.otherLots.replace('%s', nOther)) + '</a></div>';
		}
		if (C.canCount && C.counting && parseInt(p.tobatch, 10)) {
			h += '<div class="marginbottomonly margintoponly"><b>' + esc(T.newBatch) + '</b> : '
				+ '<input type="text" id="mmiinv-newbatch" class="flat minwidth100" placeholder="' + esc(T.batch) + '"> '
				+ '<input type="text" id="mmiinv-newddm" class="ddm flat" placeholder="JJ/MM/AAAA"> '
				+ '<input type="text" id="mmiinv-newqty" class="qty flat" inputmode="decimal" placeholder="' + esc(T.qty) + '"> '
				+ '<button type="button" class="button smallpaddingimp" id="mmiinv-newsave">' + esc(T.add) + '</button>'
				+ ' <span class="opacitymedium">' + esc(T.ddmRule) + '</span></div>';
		}
		$('#mmiinv-product').html(h);
	}

	$(document).on('click', '.mmiinv-showother', function (e) {
		e.preventDefault();
		$('#mmiinv-product tr.mmiinv-other').show();
		$(this).remove();
	});

	function post(data, onDone) {
		data.id = C.id;
		data.token = C.token;
		data.fk_product = current;
		$.ajax({url: C.url, type: 'POST', data: data, dataType: 'json', traditional: false}).done(onDone).fail(ajaxFail);
	}

	function save(data) {
		post($.extend({action: 'save'}, data), function (r) {
			if (r.status === 'confirmer') {
				if (window.confirm(r.message)) {
					var c = (data.confirm || []).slice();
					c.push(r.confirm);
					save($.extend({}, data, {confirm: c}));
				}
				return;
			}
			if (r.view) render(r.view, data.source);
			msg(r.message, r.status === 'ok' ? (r.message.indexOf('à trancher') >= 0 ? 'warning' : 'ok') : 'error');
			if (r.status === 'ok') {
				$('#mmiinv-product tr.mmiinv-row[data-lineid="' + r.lineid + '"]').addClass('mmiinv-flash');
				focusSearch();
			}
		});
	}

	function ajaxFail(x) {
		var m = T.error;
		try { m = JSON.parse(x.responseText).message || m; } catch (e) {}
		msg(m, 'error');
	}

	$(function () {
		$('#mmiinv-search').on('submit', function () { search(); return false; });
		$(document).on('click', '.mmiinv-pick', function (e) {
			e.preventDefault();
			loadProduct($(this).data('id'), 'ecran');
		});
		$(document).on('click', '.mmiinv-save', function () {
			var tr = $(this).closest('tr');
			save({lineid: tr.data('lineid'), batch: tr.attr('data-batch'), qty: tr.find('input.qty').val(),
				ddm: tr.find('input.ddm').val() || '', source: $('#mmiinv-product table').data('source')});
		});
		$(document).on('keydown', '#mmiinv-product input', function (e) {
			if (e.key !== 'Enter') return;
			e.preventDefault();
			if (this.id && this.id.indexOf('mmiinv-new') === 0) {
				$('#mmiinv-newsave').trigger('click');
			} else {
				$(this).closest('tr').find('.mmiinv-save').trigger('click');
			}
		});
		$(document).on('click', '#mmiinv-newsave', function () {
			save({lineid: 0, batch: $('#mmiinv-newbatch').val(), ddm: $('#mmiinv-newddm').val(), qty: $('#mmiinv-newqty').val(), source: 'ecran'});
		});
		$(document).on('click', '.mmiinv-cancel', function (e) {
			e.preventDefault();
			if (!window.confirm(T.cancelAsk)) return;
			post({action: 'cancel', countid: $(this).data('countid')}, function (r) {
				if (r.view) render(r.view, 'ecran');
				msg(r.message, r.status === 'ok' ? 'ok' : 'error');
			});
		});
		if (C.fk_product) loadProduct(C.fk_product, 'ecran');
	});
})();
</script>
<?php
llxFooter();
$db->close();
