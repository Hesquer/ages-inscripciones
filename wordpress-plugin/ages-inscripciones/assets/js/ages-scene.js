(function () {
	'use strict';

	// Keep the sun on one curve in both directions, including interrupted trips.
	function setSunPath(city, width, height) {
		const compact = width <= 960;
		const start = compact
			? `M ${width * .17} 40 Q ${width * .34} 44 ${width * .5} 44`
			: `M ${width * .23} 48 Q ${width * .365} 57 ${width * .5} 57`;
		const end = compact
			? ` C ${width * 1.16} 44 ${width * 1.01} ${height * .55} ${width * .67} ${height * .707}`
			: ` C ${width * .8} 57 ${width * .8} ${height * .09} ${width * .86} ${57 + height * .26}`;
		const arc = document.createElementNS('http://www.w3.org/2000/svg', 'path');
		arc.setAttribute('d', start);
		const noon = arc.getTotalLength();
		arc.setAttribute('d', start + end);
		const sun = city.querySelector('.ages-sun');
		sun.style.offsetPath = 'path("' + start + end + '")';
		sun.style.setProperty('--noon', 100 * noon / arc.getTotalLength() + '%');
	}

	function setupScene(landing) {
		const canHover = window.matchMedia('(any-hover: hover)');
		const city = landing.querySelector('.ages-city-svg');
		const sun = city.querySelector('.ages-sun');
		let touched = null;
		let hovered = null;
		let focused = null;
		let resetTimer;

		// Only a completed sunset can switch on the lights. Interrupted
		// transitions never emit transitionend.
		function checkSunset() {
			if (landing.dataset.scene === 'evening' && getComputedStyle(sun).offsetDistance === '100%') {
				landing.classList.add('ages-lit');
			}
		}

		sun.addEventListener('transitionend', function (event) {
			if (event.target === sun && event.propertyName === 'offset-distance') {
				checkSunset();
			}
		});

		// Establish noon before enabling transitions, including on the first visit.
		setSunPath(city, city.clientWidth, city.clientHeight);
		const resize = new ResizeObserver(function (entries) {
			const bounds = entries[0].contentRect;
			setSunPath(city, bounds.width, bounds.height);
		});
		resize.observe(city);

		// Checkout keeps the cart's time of day, even when the form gains focus.
		if (landing.classList.contains('ages-checkout-city')) {
			const billing = document.querySelector('#customer_details .woocommerce-billing-fields > h3');
			const review = document.getElementById('order_review_heading');
			if (billing) billing.textContent = 'Datos de contacto';
			if (review) review.textContent = 'Resumen de inscripción';
			return;
		}

		function updateScene() {
			clearTimeout(resetTimer);
			const time = touched || focused || hovered || 'noon';
			if (landing.dataset.scene === time) {
				return;
			}
			const across = time !== 'noon' && landing.dataset.scene !== 'noon';
			landing.classList.add('ages-ready');
			landing.classList.toggle('ages-crossing', across);
			landing.dataset.scene = time;
			landing.classList.remove('ages-lit');
			// Also handle returning to evening before the sun has moved away.
			checkSunset();
		}

		landing.addEventListener('click', function (event) {
			const card = event.target.closest('[data-ages-group]');
			touched = event.pointerType === 'touch' && card
				? (card.dataset.agesGroup === 'A' ? 'morning' : 'evening')
				: null;
			updateScene();
		});

		landing.querySelectorAll('[data-ages-group]').forEach(function (card) {
			const time = card.dataset.agesGroup === 'A' ? 'morning' : 'evening';
			card.addEventListener('mouseenter', function () {
				if (canHover.matches) {
					touched = null;
					hovered = time;
					updateScene();
				}
			});
			card.addEventListener('mouseleave', function () {
				hovered = null;
				// Cross the gutter between cards without starting a trip back to noon.
				resetTimer = setTimeout(updateScene, 110);
			});
			card.addEventListener('focusin', function () {
				focused = time;
				updateScene();
			});
			card.addEventListener('focusout', function (event) {
				if (!card.contains(event.relatedTarget)) {
					focused = null;
					updateScene();
				}
			});
		});
	}

	document.querySelectorAll('.ages-landing[data-scene], .ages-checkout-city[data-scene]').forEach(setupScene);
}());
