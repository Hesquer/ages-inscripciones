(function () {
	'use strict';

	const password = document.querySelector('.ages-login-card input[type="password"]');
	if (password) {
		const toggle = document.createElement('button');
		toggle.type = 'button';
		toggle.className = 'ages-show-password';
		toggle.textContent = 'Mostrar contraseña';
		toggle.addEventListener('click', () => {
			const hidden = password.type === 'password';
			password.type = hidden ? 'text' : 'password';
			toggle.textContent = hidden ? 'Ocultar contraseña' : 'Mostrar contraseña';
		});
		password.after(toggle);
	}

	var root = document.getElementById('ages-dashboard-root');
	if (!root) {
		return;
	}

	var rawConfig = window.agesDashboardConfig || {};
	var config = {
		restUrl: rawConfig.restUrl || root.getAttribute('data-rest-url') || '',
		nonce: rawConfig.nonce || root.getAttribute('data-nonce') || '',
		pollIntervalMs: rawConfig.pollIntervalMs || root.getAttribute('data-poll-ms') || 4000,
		canManageOrders: typeof rawConfig.canManageOrders === 'boolean'
			? rawConfig.canManageOrders
			: (root.getAttribute('data-can-manage') === '1')
	};
	if (!config.restUrl) {
		return;
	}

	var pollIntervalMs = parseInt(config.pollIntervalMs, 10) || 4000;
	var canManageOrders = Boolean(config.canManageOrders);

	var livePillEl = document.getElementById('ages-live-indicator');
	var lastUpdatedEl = document.getElementById('ages-last-updated');
	var refreshBtn = document.getElementById('ages-refresh-btn');
	var reviewBannerEl = document.getElementById('ages-review-banner');

	var groupAFractionEl = document.getElementById('ages-kpi-a-fraction');
	var groupABarEl = document.getElementById('ages-kpi-a-bar');
	var groupAMetaEl = document.getElementById('ages-kpi-a-meta');

	var groupBFractionEl = document.getElementById('ages-kpi-b-fraction');
	var groupBBarEl = document.getElementById('ages-kpi-b-bar');
	var groupBMetaEl = document.getElementById('ages-kpi-b-meta');

	var kitsTotalEl = document.getElementById('ages-kpi-kits-total');
	var kitsBreakdownEl = document.getElementById('ages-kpi-kits-breakdown');

	var reviewsTotalEl = document.getElementById('ages-kpi-reviews-total');
	var reviewsNoteEl = document.getElementById('ages-kpi-reviews-note');

	var enrollmentsCountEl = document.getElementById('ages-enrollments-count');
	var tbodyEl = document.getElementById('ages-enrollments-tbody');
	var actionsHeaderEl = document.getElementById('ages-th-actions');

	if (actionsHeaderEl && !canManageOrders) {
		actionsHeaderEl.style.display = 'none';
	}

	var pollTimer = null;
	var countdownTimer = null;
	var inFlight = false;
	var serverOffsetSec = 0;

	function clearNode(node) {
		if (!node) {
			return;
		}
		while (node.firstChild) {
			node.removeChild(node.firstChild);
		}
	}

	function createEl(tag, className, text) {
		var el = document.createElement(tag);
		if (className) {
			el.className = className;
		}
		if (text !== undefined && text !== null) {
			el.textContent = String(text);
		}
		return el;
	}

	function isSafeHttpUrl(url) {
		if (!url || typeof url !== 'string') {
			return false;
		}
		return /^https?:\/\//i.test(url) || url.indexOf('/') === 0;
	}

	function formatRemaining(seconds) {
		var safe = Math.max(0, seconds);
		var mins = Math.floor(safe / 60);
		var secs = safe % 60;
		return (mins < 10 ? '0' : '') + mins + ':' + (secs < 10 ? '0' : '') + secs;
	}

	function updatePendingCountdowns() {
		if (!tbodyEl) {
			return;
		}
		var nowServerSec = Math.floor(Date.now() / 1000) + serverOffsetSec;
		var badges = tbodyEl.querySelectorAll('[data-expires-at]');
		for (var i = 0; i < badges.length; i++) {
			var badge = badges[i];
			var expiresAt = parseInt(badge.getAttribute('data-expires-at') || '0', 10) || 0;
			if (expiresAt > 0) {
				var remaining = expiresAt - nowServerSec;
				badge.textContent = remaining > 0
					? 'Pendiente (' + formatRemaining(remaining) + ')'
					: 'Pendiente (por liberar)';
			}
		}
	}

	function setLiveStatus(state, message) {
		if (livePillEl) {
			if (state === 'loading') {
				livePillEl.className = 'ages-live-pill ages-live-pill--busy';
				livePillEl.textContent = 'Actualizando…';
			} else if (state === 'error') {
				livePillEl.className = 'ages-live-pill ages-live-pill--err';
				livePillEl.textContent = 'Sin conexión · reintentando';
			} else {
				livePillEl.className = 'ages-live-pill ages-live-pill--ok';
				livePillEl.textContent = 'En vivo · cada 4 s';
			}
		}
		if (lastUpdatedEl && message) {
			lastUpdatedEl.textContent = message;
		}
	}

	function renderGroupKpi(groupData, fractionEl, barEl, metaEl) {
		if (!groupData || !fractionEl || !barEl || !metaEl) {
			return;
		}
		var capacity = Number(groupData.capacity || 10);
		var confirmed = Number(groupData.confirmed || 0);
		var pending = Number(groupData.pending || 0);
		var available = Number(groupData.available || 0);
		var pct = capacity > 0 ? Math.min(100, Math.round((confirmed / capacity) * 100)) : 0;

		fractionEl.textContent = confirmed + ' / ' + capacity;
		barEl.style.width = pct + '%';
		metaEl.textContent = 'En reserva: ' + pending + ' · Disponibles: ' + available;
	}

	function renderReviewBanner(reviewCases) {
		if (!reviewBannerEl) {
			return;
		}
		clearNode(reviewBannerEl);

		if (!Array.isArray(reviewCases) || reviewCases.length === 0) {
			reviewBannerEl.setAttribute('hidden', 'hidden');
			reviewBannerEl.style.display = 'none';
			return;
		}

		reviewBannerEl.removeAttribute('hidden');
		reviewBannerEl.style.display = '';

		var title = createEl(
			'h3',
			'ages-review-banner-title',
			'Alerta operativa: ' + reviewCases.length + (reviewCases.length === 1 ? ' caso requiere revisión manual' : ' casos requieren revisión manual')
		);
		reviewBannerEl.appendChild(title);

		var list = createEl('ul', 'ages-review-list');
		for (var i = 0; i < reviewCases.length; i++) {
			var item = reviewCases[i] || {};
			var li = createEl('li', 'ages-review-item');

			var head = createEl('strong', '', 'Pedido #' + String(item.orderNumber || item.orderId || '—') + ' · Grupo ' + String(item.groupCode || '—'));
			li.appendChild(head);

			var codeTag = createEl('code', 'ages-reason-code', String(item.reasonCode || 'REVIEW_REQUIRED'));
			li.appendChild(document.createTextNode(' '));
			li.appendChild(codeTag);

			var details = ' — ' + String(item.reasonLabel || '');
			if (item.childName || item.tutorName) {
				details += ' (Inventor: ' + String(item.childName || '—') + ' / Tutor: ' + String(item.tutorName || '—') + ')';
			}
			if (item.numRef) {
				details += ' · Ref: ' + String(item.numRef);
			}
			if (item.chargeId) {
				details += ' · Charge: ' + String(item.chargeId);
			}
			li.appendChild(createEl('span', '', details));

			if (canManageOrders && isSafeHttpUrl(item.adminUrl)) {
				li.appendChild(document.createTextNode(' '));
				var link = createEl('a', 'ages-inline-link', 'Revisar en WooCommerce');
				link.href = item.adminUrl;
				link.target = '_blank';
				link.rel = 'noopener noreferrer';
				li.appendChild(link);
			}

			list.appendChild(li);
		}
		reviewBannerEl.appendChild(list);
	}

	function buildStatusBadge(row) {
		var statusKey = String(row.statusKey || 'expired');
		var label = String(row.statusLabel || 'Expirado');
		var badgeClass = 'ages-status-badge ages-status-badge--' + statusKey;
		var badge = createEl('span', badgeClass, label);

		if (statusKey === 'pending' && Number(row.expiresAt || 0) > 0) {
			badge.setAttribute('data-expires-at', String(row.expiresAt));
		}
		return badge;
	}

	const search = document.getElementById('ages-search');
	const groupFilter = document.getElementById('ages-group-filter');
	const statusFilter = document.getElementById('ages-status-filter');
	const pesos = new Intl.NumberFormat('es-MX', { style: 'currency', currency: 'MXN' });
	let records = [];
	let loaded = false;

	function normalize(value) {
		return String(value).normalize('NFD').replace(/[\u0300-\u036f]/g, '').toLowerCase().trim();
	}

	function filterRows(newIds = new Set()) {
		const term = normalize(search.value);
		const matches = records.filter(row => {
			const name = [row.folio, row.childName, row.tutorName].join(' ');
			return (!groupFilter.value || row.groupCode === groupFilter.value)
				&& (!statusFilter.value || row.statusKey === statusFilter.value)
				&& (!term || normalize(name).includes(term));
		});
		renderEnrollmentsTable(matches, newIds);
	}

	search.addEventListener('input', () => filterRows());
	[groupFilter, statusFilter].forEach(el => el.addEventListener('change', () => filterRows()));
	document.getElementById('ages-clear').addEventListener('click', () => {
		search.value = groupFilter.value = statusFilter.value = '';
		filterRows();
		search.focus();
	});

	function updateRecords(next) {
		if (loaded && JSON.stringify(records) === JSON.stringify(next)) return;
		const previous = new Map(records.map(row => [row.orderId, row.statusKey]));
		const newIds = new Set();
		if (loaded) {
			next.forEach(row => {
				if (row.statusKey === 'confirmed' && previous.get(row.orderId) !== 'confirmed') {
					newIds.add(row.orderId);
				}
			});
		}
		records = next;
		loaded = true;
		filterRows(newIds);
	}

	function renderEnrollmentsTable(enrollments, newIds) {
		if (!tbodyEl) {
			return;
		}
		const expanded = new Set(Array.from(tbodyEl.querySelectorAll('details[open]'), el => el.dataset.order));
		clearNode(tbodyEl);

		var rows = Array.isArray(enrollments) ? enrollments : [];
		if (enrollmentsCountEl) {
			enrollmentsCountEl.textContent = rows.length + (rows.length === 1 ? ' registro' : ' registros');
		}

		var colSpan = canManageOrders ? 9 : 8;
		if (rows.length === 0) {
			var emptyTr = document.createElement('tr');
			var emptyTd = createEl('td', 'ages-table-empty', records.length ? 'No hay resultados para estos filtros.' : 'Aún no hay inscripciones.');
			emptyTd.colSpan = colSpan;
			emptyTr.appendChild(emptyTd);
			tbodyEl.appendChild(emptyTr);
			return;
		}

		for (var i = 0; i < rows.length; i++) {
			var row = rows[i] || {};
			var tr = document.createElement('tr');
			if (row.statusKey === 'review') {
				tr.className = 'ages-row-review';
			}

			if (newIds.has(row.orderId)) tr.classList.add('ages-new-confirmation');
			var tdFolio = document.createElement('td');
			tdFolio.appendChild(createEl('strong', 'ages-folio-cell', String(row.folio || '—')));
			tr.appendChild(tdFolio);

			const group = createEl('td');
			group.appendChild(createEl('span', row.groupCode === 'A' ? 'ages-tag-a' : 'ages-tag-b', 'Grupo ' + row.groupCode));
			tr.appendChild(group);

			var tdFamily = document.createElement('td');
			var childText = String(row.childName || '—');
			if (row.childAge) {
				childText += ' (' + String(row.childAge) + ' años)';
			}
			tdFamily.appendChild(createEl('div', 'ages-family-child', childText));
			tdFamily.appendChild(createEl('div', 'ages-family-tutor', 'Tutor: ' + String(row.tutorName || '—')));
			tr.appendChild(tdFamily);

			tr.appendChild(createEl('td', '', String(row.modeLabel || '—')));


			var tdStatus = document.createElement('td');
			tdStatus.appendChild(buildStatusBadge(row));
			if (row.statusKey === 'review' && row.reviewReason) {
				tdStatus.appendChild(createEl('div', 'ages-review-subnote', String(row.reviewReason) + ': ' + String(row.reviewReasonLabel || '')));
			}
			tr.appendChild(tdStatus);

			tr.appendChild(createEl('td', '', String(row.kitStatus || '—')));
			tr.appendChild(createEl('td', 'ages-mono', String(row.timeLabel || '—')));
			const cell = createEl('td');
			const details = createEl('details');
			details.dataset.order = String(row.orderId);
			details.open = expanded.has(details.dataset.order);
			details.appendChild(createEl('summary', '', 'Ver datos'));
			details.appendChild(createEl('div', '', 'Referencia: ' + (row.numRef || '—')));
			details.appendChild(createEl('div', '', 'Transacción: ' + (row.transactionId || '—')));
			cell.appendChild(details);
			tr.appendChild(cell);

			if (canManageOrders) {
				var tdAction = document.createElement('td');
				if (isSafeHttpUrl(row.adminUrl)) {
					var link = createEl('a', 'ages-inline-link', 'Pedido #' + String(row.orderNumber || row.orderId || ''));
					link.href = row.adminUrl;
					link.target = '_blank';
					link.rel = 'noopener noreferrer';
					tdAction.appendChild(link);
				} else {
					tdAction.textContent = '—';
				}
				tr.appendChild(tdAction);
			}

			Array.from(tr.cells).forEach((cell, index) => {
				cell.dataset.label = tbodyEl.parentElement.tHead.rows[0].cells[index].textContent;
			});
			tbodyEl.appendChild(tr);
		}

		updatePendingCountdowns();
	}

	function renderDashboardData(data) {
		if (!data || typeof data !== 'object') {
			return;
		}

		if (typeof data.serverTime === 'number' && data.serverTime > 0) {
			serverOffsetSec = data.serverTime - Math.floor(Date.now() / 1000);
		}

		var groups = data.groups || {};
		renderGroupKpi(groups.A, groupAFractionEl, groupABarEl, groupAMetaEl);
		renderGroupKpi(groups.B, groupBFractionEl, groupBBarEl, groupBMetaEl);

		var kits = data.kits || {};
		if (kitsTotalEl) {
			kitsTotalEl.textContent = String(kits.total || 0);
		}
		if (kitsBreakdownEl) {
			kitsBreakdownEl.textContent = 'Grupo A: ' + kits.groupA + ' · Grupo B: ' + kits.groupB;
		}

		const capacity = Number(groups.A.capacity) + Number(groups.B.capacity);
		const count = Number(groups.A.confirmed) + Number(groups.B.confirmed);
		const payments = data.payments;
		document.getElementById('ages-confirmed').textContent = count;
		document.getElementById('ages-occupancy').textContent = capacity ? Math.round(count * 100 / capacity) + ' %' : '—';
		if (payments) {
			document.getElementById('ages-revenue').textContent = pesos.format(payments.cents / 100) + ' MXN';
			document.getElementById('ages-modes').textContent = payments.qr + ' QR · ' + payments.pn + ' Push';
		}

		var reviewCases = Array.isArray(data.reviewCases) ? data.reviewCases : [];
		if (reviewsTotalEl) {
			reviewsTotalEl.textContent = String(reviewCases.length);
		}
		if (reviewsNoteEl) {
			reviewsNoteEl.textContent = reviewCases.length > 0
				? 'Revisa la alerta superior para validar incidencias CoDi'
				: 'Sin incidencias CoDi pendientes';
		}

		renderReviewBanner(reviewCases);
		document.getElementById('ages-kpi-reviews').classList.toggle('ages-kpi-card--alert', reviewCases.length > 0);
		updateRecords(Array.isArray(data.enrollments) ? data.enrollments : []);

		var updatedLabel = data.generatedAtLabel ? ('Actualizado ' + String(data.generatedAtLabel)) : 'Actualizado';
		setLiveStatus('ok', updatedLabel);
	}

	function scheduleNextPoll() {
		if (pollTimer !== null) {
			window.clearTimeout(pollTimer);
		}
		pollTimer = window.setTimeout(fetchDashboard, pollIntervalMs);
	}

	function fetchDashboard() {
		if (inFlight) {
			return;
		}
		inFlight = true;
		if (!loaded) setLiveStatus('loading');

		window.fetch(config.restUrl, {
			method: 'GET',
			credentials: 'same-origin',
			cache: 'no-store',
			headers: {
				'Accept': 'application/json',
				'X-WP-Nonce': String(config.nonce || '')
			}
		})
			.then(function (resp) {
				if (!resp.ok) {
					throw new Error('HTTP ' + resp.status);
				}
				return resp.json();
			})
			.then(function (data) {
				renderDashboardData(data);
			})
			.catch(function () {
				setLiveStatus('error', 'No se pudo actualizar; reintentando en 4 s…');
			})
			.finally(function () {
				inFlight = false;
				scheduleNextPoll();
			});
	}

	if (refreshBtn) {
		refreshBtn.addEventListener('click', function () {
			if (pollTimer !== null) {
				window.clearTimeout(pollTimer);
				pollTimer = null;
			}
			fetchDashboard();
		});
	}

	function init() {
		countdownTimer = window.setInterval(updatePendingCountdowns, 1000);
		fetchDashboard();
	}

	if (document.readyState === 'loading') {
		document.addEventListener('DOMContentLoaded', init);
	} else {
		init();
	}
})();
