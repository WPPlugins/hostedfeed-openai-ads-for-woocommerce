document.addEventListener('click', function (event) {
	var button = event.target.closest('[data-pf-oai-ads-copy]');
	if (!button) {
		return;
	}

	var input = document.getElementById(button.getAttribute('data-pf-oai-ads-copy'));
	if (!input) {
		return;
	}

	input.select();
	input.setSelectionRange(0, input.value.length);
	navigator.clipboard.writeText(input.value).then(function () {
		button.textContent = 'Copied';
		window.setTimeout(function () {
			button.textContent = 'Copy URL';
		}, 1600);
	});
});
