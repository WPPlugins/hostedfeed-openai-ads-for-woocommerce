(function () {
	'use strict';

	var wrap = document.querySelector('.pf-oai-ads-wrap');
	if (!wrap) {
		return;
	}

	var tabs = Array.prototype.slice.call(wrap.querySelectorAll('.pf-oai-ads-tab[data-tab]'));
	var panes = Array.prototype.slice.call(wrap.querySelectorAll('.pf-oai-ads-pane'));

	// Pane ids carry a prefix so the URL fragment never makes the browser jump to the pane.
	function show(id) {
		var pane = document.getElementById('pf-oai-ads-pane-' + id);
		if (!pane) {
			return false;
		}
		tabs.forEach(function (tab) {
			var selected = tab.dataset.tab === id;
			tab.setAttribute('aria-selected', String(selected));
			tab.tabIndex = selected ? 0 : -1;
		});
		panes.forEach(function (candidate) {
			candidate.classList.toggle('active', candidate === pane);
		});
		if (window.history && window.history.replaceState) {
			window.history.replaceState(null, '', '#' + id);
		}
		return true;
	}

	tabs.forEach(function (tab, index) {
		tab.addEventListener('click', function (event) {
			event.preventDefault();
			show(tab.dataset.tab);
		});
		tab.addEventListener('keydown', function (event) {
			var step = event.key === 'ArrowRight' ? 1 : event.key === 'ArrowLeft' ? -1 : 0;
			if (!step) {
				return;
			}
			event.preventDefault();
			var next = tabs[(index + step + tabs.length) % tabs.length];
			show(next.dataset.tab);
			next.focus();
		});
	});

	wrap.addEventListener('click', function (event) {
		var link = event.target.closest('[data-goto]');
		if (link) {
			event.preventDefault();
			if (show(link.dataset.goto)) {
				window.scrollTo(0, 0);
			}
			return;
		}

		var button = event.target.closest('[data-pf-oai-ads-copy]');
		var input = button && document.getElementById(button.getAttribute('data-pf-oai-ads-copy'));
		if (!input) {
			return;
		}
		input.select();
		input.setSelectionRange(0, input.value.length);
		var copied = function () {
			button.textContent = pfOaiAdsAdmin.copied;
			window.setTimeout(function () {
				button.textContent = pfOaiAdsAdmin.copy;
			}, 1800);
		};
		if (navigator.clipboard && navigator.clipboard.writeText) {
			navigator.clipboard.writeText(input.value).then(copied, function () {
				document.execCommand('copy');
				copied();
			});
		} else {
			document.execCommand('copy');
			copied();
		}
	});

	// One submission per form: the button says it is working and a second click does nothing.
	wrap.addEventListener('submit', function (event) {
		var form = event.target.closest('form[data-pf-oai-ads-lock]');
		if (!form) {
			return;
		}
		if (form.dataset.submitting) {
			event.preventDefault();
			return;
		}
		if (form.dataset.pfOaiAdsConfirm && !window.confirm(form.dataset.pfOaiAdsConfirm)) {
			event.preventDefault();
			return;
		}
		form.dataset.submitting = '1';
		form.setAttribute('aria-busy', 'true');
		var button = event.submitter && event.submitter.form === form ? event.submitter : form.querySelector('button[type=submit]');
		if (button) {
			button.textContent = pfOaiAdsAdmin.processing;
		}
		var progress = form.querySelector('.pf-oai-ads-save-progress');
		if (progress) {
			progress.hidden = false;
		}
	});

	var wanted = (window.location.hash || '').replace(/^#/, '');
	if (!show(wanted)) {
		show(wrap.dataset.tab);
	}
	// A link to another tab of this screen (or the back button) only changes the fragment.
	window.addEventListener('hashchange', function () {
		show((window.location.hash || '').replace(/^#/, ''));
	});
	wrap.classList.add('is-ready');
})();
