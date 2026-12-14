(() => {
	'use strict';
	const dialog = document.getElementById('onz-mode');
	const open = document.getElementById('onz-mode-open');
	const cancel = document.getElementById('onz-mode-cancel');
	if (!dialog?.showModal || !open || !cancel) {
		return;
	}
	open.hidden = false;
	open.addEventListener('click', () => {
		dialog.querySelector('form').reset();
		dialog.showModal();
		cancel.focus();
	});
	cancel.addEventListener('click', () => dialog.close());
	dialog.addEventListener('close', () => open.focus());
})();
