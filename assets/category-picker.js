document.addEventListener('DOMContentLoaded', function () {
	var picker = document.querySelector('.pf-oai-ads-category-picker');
	if (!picker) {
		return;
	}

	var search = picker.querySelector('.pf-oai-ads-category-search');
	var list = picker.querySelector('.pf-oai-ads-category-list');
	var chips = picker.querySelector('.pf-oai-ads-category-chips');
	var empty = picker.querySelector('.pf-oai-ads-category-empty');
	var options = Array.from(picker.querySelectorAll('.pf-oai-ads-category-option'));
	if (!search || !list || !chips || !empty) {
		return;
	}

	function refresh() {
		var query = search.value.trim().toLocaleLowerCase();
		var visible = 0;
		chips.replaceChildren();
		options.forEach(function (option) {
			var input = option.querySelector('input');
			var label = option.dataset.path;
			option.classList.toggle('is-selected', input.checked);
			option.hidden = input.checked || !option.dataset.search.toLocaleLowerCase().includes(query);
			if (!option.hidden) {
				visible += 1;
			}
			if (!input.checked) {
				return;
			}

			var chip = document.createElement('span');
			chip.className = 'pf-oai-ads-category-chip';
			var name = document.createElement('span');
			name.textContent = label;
			name.title = label;
			var remove = document.createElement('button');
			remove.type = 'button';
			remove.textContent = '×';
			remove.setAttribute('aria-label', pfOaiAdsAdmin.removeCategory + ' ' + label);
			remove.addEventListener('click', function () {
				input.checked = false;
				refresh();
				search.focus();
			});
			chip.append(name, remove);
			chips.append(chip);
		});
		empty.hidden = visible !== 0;
	}

	function open() {
		picker.classList.add('is-open');
		search.setAttribute('aria-expanded', 'true');
		refresh();
	}

	function close() {
		picker.classList.remove('is-open');
		search.setAttribute('aria-expanded', 'false');
	}

	search.addEventListener('focus', open);
	search.addEventListener('input', open);
	search.addEventListener('keydown', function (event) {
		if (event.key === 'Escape') {
			close();
			search.blur();
		} else if (event.key === 'Enter' || event.key === 'ArrowDown') {
			event.preventDefault();
			var first = options.find(function (option) {
				return !option.hidden;
			});
			if (!first) {
				return;
			}
			if (event.key === 'Enter') {
				first.querySelector('input').checked = true;
				search.value = '';
				refresh();
			} else {
				first.querySelector('input').focus();
			}
		}
	});
	list.addEventListener('change', function () {
		search.value = '';
		refresh();
		search.focus();
	});
	document.addEventListener('click', function (event) {
		if (!picker.contains(event.target)) {
			close();
		}
	});
	picker.classList.add('is-ready');
	refresh();
});
