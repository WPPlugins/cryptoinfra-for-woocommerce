/*
 * Cryptoinfra for WooCommerce — the payment page embedded on the order's pay page.
 *
 * The order's pay page prints <div class="cryptoinfra-checkout" data-checkout="…">.
 * This script turns it into a frame of the Cryptoinfra payment page on its own
 * origin, keeps the frame exactly as tall as the page (the page posts its
 * height), and when the payment is paid sends the window to the order's
 * thank-you page (the payment's return_url) after three seconds. Messages are
 * trusted only from that frame and that origin. No cookies, no tracking.
 */
(function () {
	'use strict';
	function mount(box) {
		var given = box.getAttribute('data-checkout') || '';
		var u;
		try {
			u = new URL(given);
		} catch (e) {
			return;
		}
		if (u.protocol !== 'https:' || !/^\/pay\/[A-Za-z0-9_-]{16,64}$/.test(u.pathname)) {
			return;
		}
		var query = new URLSearchParams();
		if (u.searchParams.get('sandbox') === '1') {
			query.set('sandbox', '1');
		}
		var theme = box.getAttribute('data-theme');
		if (theme === 'light' || theme === 'dark') {
			query.set('theme', theme);
		}
		var qs = query.toString();
		var frame = document.createElement('iframe');
		frame.src = u.origin + u.pathname + (qs ? '?' + qs : '');
		frame.title = box.getAttribute('data-title') || 'Pay with crypto';
		frame.setAttribute('allow', 'clipboard-write');
		frame.setAttribute('referrerpolicy', 'no-referrer');
		frame.style.cssText = 'display:block;width:100%;min-width:300px;height:720px;border:0;background:transparent';
		box.innerHTML = '';
		box.appendChild(frame);

		var leaving = false;
		window.addEventListener('message', function (e) {
			if (e.origin !== u.origin || e.source !== frame.contentWindow) {
				return;
			}
			var d = e.data;
			if (!d || d.source !== 'cryptoinfra') {
				return;
			}
			if (d.type === 'resize' && typeof d.height === 'number' && d.height > 0) {
				frame.style.height = Math.ceil(d.height) + 'px';
			} else if (d.type === 'status') {
				var paid = d.status === 'paid' || d.status === 'overpaid';
				if (paid && !leaving && typeof d.return_url === 'string' && /^https?:\/\//.test(d.return_url)) {
					leaving = true;
					setTimeout(function () {
						window.location.assign(d.return_url);
					}, 3000);
				}
			}
		});
	}
	function start() {
		var boxes = document.querySelectorAll('.cryptoinfra-checkout[data-checkout]');
		for (var i = 0; i < boxes.length; i++) {
			mount(boxes[i]);
		}
	}
	if (document.readyState === 'loading') {
		document.addEventListener('DOMContentLoaded', start);
	} else {
		start();
	}
})();
