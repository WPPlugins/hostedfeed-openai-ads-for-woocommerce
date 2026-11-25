(function () {
	'use strict';

	var container = document.querySelector('[data-pf-oai-ads-pixel-test]');
	if (!container || typeof pfOaiAdsPixelTest !== 'object') {
		return;
	}

	var texts = pfOaiAdsPixelTest;
	var form = container.querySelector('form');
	var tokenInput = form && form.querySelector('input[name="token"]');
	var submitButton = form && form.querySelector('button[type="submit"]');
	var progress = container.querySelector('.pf-oai-ads-test-progress');
	var signalList = container.querySelector('.pf-oai-ads-test-signals');
	var order = Object.keys(texts.signals);
	var failures = ['consent_api_unavailable', 'consent_type_missing'];
	var settled = ['sdk_script_loaded', 'sdk_script_failed', 'sdk_already_present'];

	function createToken() {
		if (!window.crypto || typeof window.crypto.getRandomValues !== 'function') {
			return null;
		}
		var bytes = new Uint8Array(32);
		window.crypto.getRandomValues(bytes);
		var binary = Array.prototype.map.call(bytes, function (value) {
			return String.fromCharCode(value);
		}).join('');
		return window.btoa(binary).replace(/\+/g, '-').replace(/\//g, '_').replace(/=+$/g, '');
	}

	function showSignals(signals) {
		signalList.replaceChildren();
		order.forEach(function (signal) {
			if (signals.indexOf(signal) === -1) {
				return;
			}
			var item = document.createElement('li');
			item.textContent = texts.signals[signal];
			signalList.appendChild(item);
		});
	}

	function has(signals, names) {
		return names.some(function (name) {
			return signals.indexOf(name) !== -1;
		});
	}

	function isComplete(signals) {
		return (signals.indexOf('sdk_call_invoked') !== -1 && has(signals, settled)) ||
			signals.indexOf('relay_sent') !== -1 || has(signals, failures);
	}

	function readStatus(token) {
		var body = new URLSearchParams({ action: 'pf_oai_ads_pixel_test_status', token: token, _ajax_nonce: texts.nonce });
		return fetch(texts.statusUrl, { method: 'POST', credentials: 'same-origin', cache: 'no-store', body: body })
			.then(function (response) {
				if (!response.ok) {
					throw new Error('status unavailable');
				}
				return response.json();
			})
			.then(function (result) {
				return result && result.success && Array.isArray(result.data.signals) ? result.data.signals : [];
			});
	}

	function finish(signals, failed) {
		if (failed) {
			progress.textContent = texts.readFailed;
		} else if (isComplete(signals)) {
			progress.textContent = texts.done;
		} else if (!signals.length) {
			progress.textContent = texts.noAnswer;
		} else if (signals.indexOf('marketing_consent_not_granted') !== -1 && signals.indexOf('marketing_consent_granted') === -1) {
			progress.textContent = texts.noConsent;
		} else if (signals.indexOf('marketing_consent_withdrawn') !== -1) {
			progress.textContent = texts.withdrawn;
		} else {
			progress.textContent = texts.partial;
		}
		submitButton.disabled = false;
	}

	function poll(token, startedAt, lastSignals) {
		if (Date.now() - startedAt >= texts.timeoutMs) {
			finish(lastSignals, false);
			return;
		}
		readStatus(token).then(function (signals) {
			showSignals(signals);
			if (isComplete(signals)) {
				finish(signals, false);
				return;
			}
			progress.textContent = texts.waiting;
			window.setTimeout(function () {
				poll(token, startedAt, signals);
			}, 2000);
		}, function () {
			finish(lastSignals, true);
		});
	}

	if (!form || !tokenInput || !submitButton || !progress || !signalList) {
		return;
	}
	form.addEventListener('submit', function (event) {
		var token = createToken();
		if (!token) {
			event.preventDefault();
			progress.textContent = texts.noToken;
			return;
		}
		tokenInput.value = token;
		submitButton.disabled = true;
		progress.textContent = texts.opening;
		signalList.replaceChildren();
		window.setTimeout(function () {
			poll(token, Date.now(), []);
		}, 1500);
	});
})();
