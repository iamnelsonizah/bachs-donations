(function () {
	'use strict';

	var STORE = 'bachsDonation';

	function read(key) {
		try {
			return window.sessionStorage.getItem(key);
		} catch (error) {
			return null;
		}
	}

	function write(key, value) {
		try {
			if (value === null) {
				window.sessionStorage.removeItem(key);
			} else {
				window.sessionStorage.setItem(key, value);
			}
		} catch (error) {
			// Private browsing can block storage. The form works without it.
		}
	}

	document.querySelectorAll('.bachs-donation-form').forEach(function (form) {
		var custom = form.querySelector('[name="custom_amount"]');
		var message = form.querySelector('.bachs-donation-validation');
		var button = form.querySelector('button[type="submit"]');
		var symbol = form.querySelector('[data-bachs-symbol]');
		var presets = Array.prototype.slice.call(form.querySelectorAll('[name="preset_amount"]'));
		var key = STORE + form.querySelector('[name="campaign_id"]').value;

		function currency() {
			return form.querySelector('[name="currency"]:checked') || form.querySelector('[name="currency"]');
		}

		var note = form.querySelector('.bachs-donation-monthly-note');

		function isMonthly() {
			return Boolean(form.querySelector('[name="frequency"][value="month"]:checked'));
		}

		// Say plainly what a monthly gift will cost before the donor continues.
		function describe() {
			if (!note) {
				return;
			}
			var preset = form.querySelector('[name="preset_amount"]:checked');
			var typed = custom ? custom.value.replace(/[,\s]/g, '') : '';
			var amount = '';
			if (/^\d+(\.\d{1,2})?$/.test(typed)) {
				amount = '$' + parseFloat(typed).toLocaleString(undefined, { minimumFractionDigits: typed.indexOf('.') === -1 ? 0 : 2 });
			} else if (typed === '' && preset) {
				amount = preset.closest('label').textContent.trim();
			}
			note.hidden = !isMonthly();
			note.textContent = amount ? note.getAttribute('data-amount').replace('%s', amount) : note.getAttribute('data-plain');
		}

		function update() {
			// Bachs can only repeat dollar card payments.
			Array.prototype.forEach.call(form.querySelectorAll('[name="currency"][type="radio"]'), function (input) {
				var allowed = input.value === 'USD' || !isMonthly();
				input.disabled = !allowed;
				if (input.value === 'USD' && isMonthly()) {
					input.checked = true;
				}
			});
			var chosen = currency();
			presets.forEach(function (input) {
				var label = input.closest('label');
				var visible = label.getAttribute('data-currency') === chosen.value;
				label.hidden = !visible;
				if (!visible) {
					input.checked = false;
				}
			});
			if (symbol) {
				symbol.textContent = chosen.getAttribute('data-symbol').trim();
			}
			describe();
		}

		function fail(text, input) {
			message.textContent = text;
			message.hidden = false;
			if (input) {
				input.focus();
			}
		}

		// Keep what the donor typed in this browser tab, so an error does not lose it.
		function remember() {
			var values = {};
			Array.prototype.forEach.call(form.elements, function (input) {
				if (!input.name || input.type === 'hidden' || input.name === 'website') {
					return;
				}
				if (input.type === 'radio' || input.type === 'checkbox') {
					if (input.checked) {
						values[input.name] = input.value;
					}
				} else {
					values[input.name] = input.value;
				}
			});
			write(key, JSON.stringify(values));
		}

		function restore() {
			var values;
			try {
				values = JSON.parse(read(key)) || {};
			} catch (error) {
				return;
			}
			Array.prototype.forEach.call(form.elements, function (input) {
				if (!Object.prototype.hasOwnProperty.call(values, input.name)) {
					return;
				}
				if (input.type === 'radio' || input.type === 'checkbox') {
					input.checked = input.value === values[input.name];
				} else if (input.type !== 'hidden') {
					input.value = values[input.name];
				}
			});
		}

		form.addEventListener('change', function (event) {
			if (event.target.name === 'currency' || event.target.name === 'frequency') {
				update();
			}
			if (event.target.name === 'preset_amount' && custom) {
				custom.value = '';
			}
			describe();
			message.hidden = true;
		});
		if (custom) {
			custom.addEventListener('input', function () {
				if (custom.value !== '') {
					presets.forEach(function (input) {
						input.checked = false;
					});
				}
				describe();
				message.hidden = true;
			});
		}

		form.addEventListener('submit', function (event) {
			var typed = custom ? custom.value.replace(/[,\s]/g, '') : '';
			var minimum = parseFloat(currency().getAttribute('data-minimum'));
			var preset = presets.some(function (input) { return input.checked; });
			if (typed === '' && !preset) {
				event.preventDefault();
				fail(message.getAttribute('data-choose'), presets.filter(function (input) { return !input.closest('label').hidden; })[0] || custom);
			} else if (typed !== '' && !/^\d{1,12}(\.\d{1,2})?$/.test(typed)) {
				event.preventDefault();
				fail(message.getAttribute('data-number'), custom);
			} else if (typed !== '' && parseFloat(typed) < minimum) {
				event.preventDefault();
				fail(message.getAttribute('data-minimum').replace('%s', currency().getAttribute('data-symbol') + minimum), custom);
			} else {
				remember();
				button.disabled = true;
				button.classList.add('is-busy');
			}
		});

		// The browser can bring this page back from memory with the button still off.
		window.addEventListener('pageshow', function () {
			button.disabled = false;
			button.classList.remove('is-busy');
			update();
		});

		if (form.parentNode.querySelector('[data-bachs-restore]')) {
			restore();
		}
		update();
	});

	document.querySelectorAll('[data-bachs-done]').forEach(function (panel) {
		write(STORE + panel.parentNode.id.replace('bachs-donation-', ''), null);
	});

	// Check again while Bachs confirms the payment, then leave the page alone.
	if (document.querySelector('[data-bachs-pending]')) {
		var counter = STORE + 'Checks' + window.location.search;
		var checks = parseInt(read(counter), 10) || 0;
		if (checks < 5) {
			window.setTimeout(function () {
				write(counter, String(checks + 1));
				if (read(counter) !== null) {
					window.location.reload();
				}
			}, 5000 + checks * 4000);
		}
	}
}());
