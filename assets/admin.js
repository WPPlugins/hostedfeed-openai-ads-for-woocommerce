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
		button.textContent = pfOaiAdsAdmin.copied;
		window.setTimeout(function () {
			button.textContent = pfOaiAdsAdmin.copyUrl;
		}, 1600);
	});
});
