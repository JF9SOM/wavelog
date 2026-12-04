// Fork-only: JCC/JCG completion page
$('#jccfillOpen').on('click', function () {
	const prefix = $('#jccfillPrefix').val().trim().toUpperCase();
	if (!/^[A-Z0-9]{2,12}$/.test(prefix)) {
		$('#jccfillPrefix').trigger('focus');
		return;
	}
	window.open($(this).data('url') + encodeURIComponent(prefix), '_blank', 'noopener,noreferrer');
});

// PHP silently drops files beyond its limit
$('#jccfillFiles').on('change', function () {
	const max = $(this).data('max');
	if (this.files.length > max) {
		alert('一度に選べるのは' + max + '個までです。');
		this.value = '';
	}
});
