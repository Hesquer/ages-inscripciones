(function () {
	'use strict';

	var passEl = document.getElementById('ages-enrollment-pass');
	var waitingEl = document.getElementById('ages-pass-waiting');
	var reviewEl = document.getElementById('ages-pass-review');
	var reviewDetailEl = document.getElementById('ages-pass-review-detail');
	var printBtn = document.getElementById('ages-print-pass-btn');

	var folioEl = document.getElementById('ages-pass-folio');
	var groupEl = document.getElementById('ages-pass-group');
	var scheduleEl = document.getElementById('ages-pass-schedule');
	var childEl = document.getElementById('ages-pass-child');
	var tutorEl = document.getElementById('ages-pass-tutor');
	var kitEl = document.getElementById('ages-pass-kit');

	const steps = passEl?.closest('.ages-thankyou-section')?.querySelector('.ages-steps');
	const confirmation = passEl?.closest('.woocommerce-order') || passEl?.closest('main.wp-block-group');
	if (steps && confirmation) {
		confirmation.prepend(steps);
	}

	if (printBtn) {
		printBtn.addEventListener('click', function () {
			window.print();
		});
	}

	function hideNode(node) {
		if (!node) {
			return;
		}
		node.setAttribute('hidden', 'hidden');
		node.style.display = 'none';
	}

	function showNode(node) {
		if (!node) {
			return;
		}
		node.removeAttribute('hidden');
		node.style.display = '';
	}

	function setTextIfPresent(node, value) {
		if (node && value !== undefined && value !== null && String(value) !== '') {
			node.textContent = String(value);
		}
	}

	document.addEventListener('codiGwPaymentConfirmed', function (event) {
		if (!passEl) {
			return;
		}

		var detail = (event && event.detail && typeof event.detail === 'object') ? event.detail : {};

		var childDisplay = detail.childName ? String(detail.childName) : '';
		if (childDisplay && detail.childAge) {
			childDisplay += ' (' + String(detail.childAge) + ' años)';
		}

		setTextIfPresent(folioEl, detail.folio);
		setTextIfPresent(groupEl, detail.groupName);
		setTextIfPresent(scheduleEl, detail.schedule);
		setTextIfPresent(childEl, childDisplay);
		setTextIfPresent(tutorEl, detail.tutorName);
		setTextIfPresent(kitEl, detail.kitName);

		hideNode(waitingEl);
		hideNode(reviewEl);
		showNode(passEl);
		if (steps) {
			steps.querySelector('[aria-current]')?.removeAttribute('aria-current');
			steps.lastElementChild.setAttribute('aria-current', 'step');
		}

		if (detail.folio && typeof event.preventDefault === 'function') {
			event.preventDefault();
		}
	});

	document.addEventListener('codiGwPaymentReviewRequired', function (event) {
		if (!reviewEl) {
			return;
		}

		var detail = (event && event.detail && typeof event.detail === 'object') ? event.detail : {};
		var reason = detail.reviewReason ? String(detail.reviewReason) : 'REVIEW_REQUIRED';
		var msg = 'Detectamos una incidencia en el pago CoDi (' + reason + '). Nuestro equipo revisará tu orden antes de emitir el folio.';
		if (detail.transactionId) {
			msg += ' Transacción: ' + String(detail.transactionId) + '.';
		}

		setTextIfPresent(reviewDetailEl, msg);
		hideNode(waitingEl);
		hideNode(passEl);
		showNode(reviewEl);
	});
})();
