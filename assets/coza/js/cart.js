/**
 * Live cart: the slide-out drawer (every page) and the cart page.
 *
 * Changes show at once, then are sent one at a time so quick clicks cannot overwrite
 * each other. The server answers with fresh HTML, which replaces what is on screen.
 */
(function () {
	'use strict';

	var API = (window.SHOP_BASE_URL || '/') + 'api/cart_ajax.php';
	var panel = document.querySelector('.js-panel-cart');
	var drawer = document.getElementById('cozaMiniCartContent');
	var page = document.getElementById('cartPageRegion');
	var checkoutForm = document.getElementById('checkoutForm');
	if (!panel || !drawer) return;

	var FAILED = 'Could not update your cart. Please check your connection and try again.';
	var queue = Promise.resolve();
	var waiting = 0;
	var edits = {};          // quantity changes not sent yet: key -> {qty, timer}
	var pointerDown = false;
	var held = null;         // answer that arrived while a finger or mouse button was down
	var missed = false;      // an answer was skipped because a newer change was coming
	var changed = false;

	// ---------- Talking to the server ----------

	function post(fields, url, retried) {
		var body = new FormData();
		Object.keys(fields).forEach(function (name) { body.append(name, fields[name]); });
		body.set('_csrf', window.SHOP_CSRF_TOKEN || '');
		if (page) body.set('view', 'page');

		return fetch(url || API, {
			method: 'POST',
			body: body,
			credentials: 'same-origin',
			keepalive: true, // still delivered when the shopper leaves the page straight away
			headers: { 'X-Requested-With': 'XMLHttpRequest' }
		}).then(function (r) {
			if (r.status === 403 && !retried) {
				// The page was open longer than the session: get a new token and try once more
				return refresh().then(function () { return post(fields, url, true); });
			}
			return r.json();
		});
	}

	function refresh() {
		return fetch(API + '?action=get' + (page ? '&view=page' : ''), { credentials: 'same-origin', cache: 'no-store' })
			.then(function (r) { return r.json(); })
			.then(function (state) {
				if (state.csrf) window.SHOP_CSRF_TOKEN = state.csrf;
				return state;
			});
	}

	// Resolves to the answer, or null when the request failed
	function send(fields, url) {
		waiting++;
		queue = queue.then(function () { return post(fields, url); }).then(function (state) {
			waiting--;
			changed = true;
			if (state.ok) {
				var note = state.warning || (state.alerts || [])[0];
				if (note) toast(note);
			}
			if (state.ok || missed) show(state);
			return state;
		}).catch(function () {
			waiting--;
			toast(FAILED);
			rollBack();
			refresh().then(show).catch(function () {});
			return null;
		});
		return queue;
	}

	// ---------- Showing the result ----------

	function show(state) {
		// A newer change is on its way, so its answer is the one to show
		if (waiting || Object.keys(edits).length) { missed = true; return; }
		if (pointerDown) { held = state; return; }
		held = null;
		missed = false;

		document.querySelectorAll('.js-show-cart').forEach(function (el) { el.setAttribute('data-notify', state.cart_count); });
		document.getElementById('cozaMiniCartTitle').textContent = 'Your Cart (' + state.cart_count + ')';
		if (state.coza_html) swap(drawer, state.coza_html);
		if (page && state.page_html) { swap(page, state.page_html); watchCheckoutButton(); }
	}

	function swap(box, html) {
		var next = document.createElement('div');
		next.innerHTML = html;

		// Keep loaded pictures so they do not flicker
		next.querySelectorAll('[data-cart-row]').forEach(function (row) {
			var old = findRow(box, row.getAttribute('data-cart-row'));
			var a = old && old.querySelector('img'), b = row.querySelector('img');
			if (a && b && a.getAttribute('src') === b.getAttribute('src')) b.parentNode.replaceChild(a, b);
		});

		var list = box.querySelector('.jp-cart-lines');
		var scroll = list ? list.scrollTop : 0;
		var focus = focusSpot(box);

		box.textContent = '';
		while (next.firstChild) box.appendChild(next.firstChild);

		list = box.querySelector('.jp-cart-lines');
		if (list) list.scrollTop = scroll;
		if (focus) restoreFocus(box, focus);
	}

	function focusSpot(box) {
		var el = document.activeElement;
		if (!el || !box.contains(el)) return null;
		var row = el.closest('[data-cart-row]');
		if (!row) return null;
		var rows = Array.prototype.slice.call(box.querySelectorAll('[data-cart-row]'));
		var control = ['[data-cart-step="1"]', '[data-cart-step="-1"]', '[data-cart-qty]', '[data-cart-remove]']
			.filter(function (s) { return el.matches(s); })[0];
		return { key: row.getAttribute('data-cart-row'), index: rows.indexOf(row), control: control || 'a' };
	}

	function restoreFocus(box, spot) {
		var rows = box.querySelectorAll('[data-cart-row]');
		var row = findRow(box, spot.key) || rows[Math.min(spot.index, rows.length - 1)];
		var el = row && (row.querySelector(spot.control + ':not(:disabled)') || row.querySelector('[data-cart-remove]'));
		if (el) el.focus({ preventScroll: true });
		else if (panel.classList.contains('show-header-cart')) panel.querySelector('.jp-cart-drawer').focus({ preventScroll: true });
	}

	function rollBack() {
		document.querySelectorAll('.is-removing').forEach(function (row) { row.classList.remove('is-removing'); });
		document.querySelectorAll('[data-cart-qty]').forEach(function (input) { setInput(input, parseInt(input.defaultValue, 10)); });
	}

	function findRow(box, key) {
		return Array.prototype.filter.call(box.querySelectorAll('[data-cart-row]'), function (r) {
			return r.getAttribute('data-cart-row') === key;
		})[0] || null;
	}

	function rowsFor(key) {
		return [drawer, page].map(function (box) { return box && findRow(box, key); }).filter(Boolean);
	}

	// ---------- Quantity ----------

	function setInput(input, qty) {
		input.value = qty;
		var box = input.closest('.cart-stepper');
		box.querySelector('[data-cart-step="-1"]').disabled = qty <= 1;
		box.querySelector('[data-cart-step="1"]').disabled = qty >= parseInt(input.max, 10);
	}

	function changeQty(row, qty) {
		var key = row.getAttribute('data-cart-row');
		var max = parseInt(row.querySelector('[data-cart-qty]').max, 10) || 1;
		if (qty > max) { toast('Only ' + max + ' available.'); qty = max; }

		rowsFor(key).forEach(function (r) { setInput(r.querySelector('[data-cart-qty]'), qty); });
		if (edits[key]) clearTimeout(edits[key].timer);
		edits[key] = { qty: qty, timer: setTimeout(function () { sendEdit(key); }, 350) };
	}

	function sendEdit(key) {
		var edit = edits[key];
		if (!edit) return;
		clearTimeout(edit.timer);
		delete edits[key];
		send({ action: 'update', cart_key: key, quantity: edit.qty });
	}

	function sendEdits() { Object.keys(edits).forEach(sendEdit); }

	// ---------- Removing, clearing and Undo ----------

	// The drawer is on every page and always lists the whole cart
	function snapshot() {
		var fields = { action: 'restore' };
		drawer.querySelectorAll('[data-cart-row]:not(.is-removing)').forEach(function (row) {
			fields['qty[' + row.getAttribute('data-cart-row') + ']'] = row.querySelector('[data-cart-qty]').value;
		});
		return fields;
	}

	function removeRow(row) {
		var key = row.getAttribute('data-cart-row');
		if (row.classList.contains('is-removing')) return;
		var before = snapshot();
		if (edits[key]) { clearTimeout(edits[key].timer); delete edits[key]; }
		sendEdits();
		rowsFor(key).forEach(function (r) { r.classList.add('is-removing'); });
		toast('Removed "' + row.getAttribute('data-cart-name') + '"', before);
		send({ action: 'remove', cart_key: key });
	}

	function clearCart() {
		var before = snapshot();
		Object.keys(edits).forEach(function (key) { clearTimeout(edits[key].timer); delete edits[key]; });
		document.querySelectorAll('[data-cart-row]').forEach(function (r) { r.classList.add('is-removing'); });
		toast('Cart cleared', before);
		send({ action: 'clear' });
	}

	var toastBox = document.getElementById('cartToast');
	var undoButton = toastBox.querySelector('[data-toast-undo]');
	var toastTimer, undoFields;

	function toast(text, undo) {
		toastBox.querySelector('[data-toast-text]').textContent = text;
		undoFields = undo || null;
		undoButton.hidden = !undo;
		toastBox.classList.add('is-shown');
		startToastTimer();
	}
	function hideToast() { clearTimeout(toastTimer); toastBox.classList.remove('is-shown'); undoFields = null; }
	function startToastTimer() { clearTimeout(toastTimer); toastTimer = setTimeout(hideToast, undoFields ? 8000 : 4000); }

	toastBox.addEventListener('pointerenter', function () { clearTimeout(toastTimer); });
	toastBox.addEventListener('pointerleave', startToastTimer);
	undoButton.addEventListener('click', function () {
		if (!undoFields) return;
		var fields = undoFields;
		hideToast();
		send(fields);
	});

	// ---------- "Added to your cart" ----------

	var addedBox = document.getElementById('cartAdded');

	function showAdded(state) {
		var item = state.added;
		if (!addedBox.showModal) { toast('Added "' + item.name + '" to your cart'); return; } // older browsers

		var values = {
			name: item.name,
			variant: item.variant,
			qty: 'Quantity: ' + item.qty,
			price: item.price,
			count: 'Cart subtotal (' + state.cart_count + (state.cart_count === 1 ? ' item)' : ' items)'),
			subtotal: state.subtotal_fmt
		};
		Object.keys(values).forEach(function (name) {
			addedBox.querySelector('[data-added="' + name + '"]').textContent = values[name];
		});
		addedBox.querySelector('[data-added="image"]').src = item.image;
		hideToast();
		if (!addedBox.open) addedBox.showModal();
	}

	addedBox.addEventListener('click', function (e) {
		// The box fills the dialog, so a click on the dialog itself is a click outside
		if (e.target === addedBox || e.target.closest('[data-added-close]')) addedBox.close();
	});

	// ---------- Clicks, typing and forms ----------

	document.addEventListener('click', function (e) {
		var el = e.target.closest('[data-cart-step], [data-cart-remove], [data-cart-clear], [data-cart-go]');
		if (!el) return;
		var row = el.closest('[data-cart-row]');

		if (el.matches('[data-cart-step]')) {
			changeQty(row, (parseInt(row.querySelector('[data-cart-qty]').value, 10) || 1) + parseInt(el.getAttribute('data-cart-step'), 10));
		} else if (el.matches('[data-cart-remove]')) {
			e.preventDefault();
			removeRow(row);
		} else if (el.matches('[data-cart-clear]')) {
			e.preventDefault();
			clearCart();
		} else if ((waiting || Object.keys(edits).length) && !e.metaKey && !e.ctrlKey && !e.shiftKey) {
			// Leaving for checkout: let the last change reach the server first
			e.preventDefault();
			sendEdits();
			el.classList.add('is-busy');
			queue.then(function (state) {
				el.classList.remove('is-busy');
				if (state) window.location.href = el.href;
			});
		}
	});

	document.addEventListener('focusin', function (e) {
		if (e.target.matches('[data-cart-qty]')) e.target.select();
	});

	document.addEventListener('change', function (e) {
		if (e.target.matches('[data-cart-qty]')) {
			var row = e.target.closest('[data-cart-row]');
			var qty = parseInt(e.target.value, 10);
			if (qty === 0) { e.target.value = e.target.defaultValue; removeRow(row); }
			else if (qty > 0) changeQty(row, qty);
			else setInput(e.target, parseInt(e.target.defaultValue, 10)); // left empty or not a number
		} else if (e.target.matches('[data-cart-shipping]')) {
			submitForm(e.target.form);
		}
	});

	document.addEventListener('keydown', function (e) {
		if (e.key === 'Enter' && e.target.matches && e.target.matches('[data-cart-qty]')) {
			e.preventDefault();
			e.target.blur(); // fires "change", which saves it
		} else if (e.key === 'Escape' && panel.classList.contains('show-header-cart')) {
			panel.querySelector('.jp-cart-close').click();
		} else if ((e.key === 'Enter' || e.key === ' ') && e.target.matches && e.target.matches('.js-show-cart')) {
			e.preventDefault();
			e.target.click();
		}
	});

	document.addEventListener('submit', function (e) {
		if (e.target.id === 'cozaCartForm') { e.preventDefault(); sendEdits(); }
		else if (e.target.matches('[data-cart-form]')) { e.preventDefault(); submitForm(e.target); }
	});

	// Coupon and delivery area
	function submitForm(form) {
		var fields = {};
		new FormData(form).forEach(function (value, name) { fields[name] = value; });
		var button = form.querySelector('button[type="submit"]');
		if (button) button.disabled = true;
		sendEdits();
		// getAttribute, because the field named "action" hides form.action
		send(fields, form.getAttribute('action')).then(function (state) {
			if (button) button.disabled = false;
			if (state && !state.ok) {
				var error = page && page.querySelector('[data-cart-error]');
				if (error) error.textContent = state.message; else toast(state.message || FAILED);
			}
		});
	}

	// Swapping the page under a press would lose the click, so wait until it is over
	document.addEventListener('pointerdown', function () { pointerDown = true; }, true);
	['pointerup', 'pointercancel'].forEach(function (type) {
		document.addEventListener(type, function () {
			setTimeout(function () { pointerDown = false; if (held) show(held); }, 0);
		}, true);
	});

	// ---------- Opening and closing the drawer ----------

	var opener = null;
	document.addEventListener('click', function (e) {
		var open = e.target.closest('.js-show-cart');
		if (open) {
			opener = open;
			document.documentElement.classList.add('jp-cart-open');
			setTimeout(function () { panel.querySelector('.jp-cart-drawer').focus({ preventScroll: true }); }, 60);
		} else if (e.target.closest('.js-hide-cart')) {
			document.documentElement.classList.remove('jp-cart-open');
			if (opener) opener.focus({ preventScroll: true });
			if (checkoutForm && (changed || waiting || Object.keys(edits).length)) reloadCheckout();
		}
	});

	// Checkout totals are worked out on the server, so reload them but keep what was typed
	var DRAFT = 'jp_checkout_draft';
	function reloadCheckout() {
		sendEdits();
		queue.then(function () {
			var draft = [];
			checkoutForm.querySelectorAll('input:not([type="hidden"]), select, textarea').forEach(function (f) {
				if (f.name) draft.push([f.name, f.type === 'radio' || f.type === 'checkbox' ? f.value : null, f.type === 'radio' || f.type === 'checkbox' ? f.checked : f.value]);
			});
			try { sessionStorage.setItem(DRAFT, JSON.stringify(draft)); } catch (_) {}
			window.location.href = window.location.pathname + window.location.search;
		});
	}
	(function restoreDraft() {
		var draft = null;
		try { draft = JSON.parse(sessionStorage.getItem(DRAFT)); sessionStorage.removeItem(DRAFT); } catch (_) {}
		if (!draft || !checkoutForm) return;
		draft.forEach(function (d) {
			checkoutForm.querySelectorAll('input:not([type="hidden"]), select, textarea').forEach(function (f) {
				if (f.name !== d[0] || (d[1] !== null && f.value !== d[1])) return;
				if (d[1] === null) f.value = d[2];
				else if (f.checked !== d[2]) { f.checked = d[2]; if (d[2]) f.dispatchEvent(new Event('change', { bubbles: true })); }
			});
		});
	})();

	// ---------- Phone checkout bar, leaving and coming back ----------

	var watcher = null;
	function watchCheckoutButton() {
		if (watcher) watcher.disconnect();
		document.body.classList.remove('has-cart-bar');
		var button = page && page.querySelector('[data-cart-checkout]');
		if (!button || !window.IntersectionObserver) return;
		watcher = new IntersectionObserver(function (entries) {
			var entry = entries[entries.length - 1];
			document.body.classList.toggle('has-cart-bar', !entry.isIntersecting && entry.boundingClientRect.top > 0);
		});
		watcher.observe(button);
	}
	watchCheckoutButton();

	window.addEventListener('pagehide', function () {
		Object.keys(edits).forEach(function (key) {
			var body = new FormData();
			body.append('action', 'update');
			body.append('cart_key', key);
			body.append('quantity', edits[key].qty);
			body.append('_csrf', window.SHOP_CSRF_TOKEN || '');
			if (navigator.sendBeacon) navigator.sendBeacon(API, body);
		});
	});

	// Back button: the browser may show an old copy of the page
	window.addEventListener('pageshow', function (e) {
		if (e.persisted) refresh().then(show).catch(function () {});
	});

	// Used by the add to cart buttons
	window.cozaUpdateCartUI = function (state) {
		if (!state) return;
		changed = true;
		show(state);
		if (state.added) showAdded(state);
	};
})();
