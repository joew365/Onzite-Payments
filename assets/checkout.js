// The timer only reminds the payer. Never replace a newer status or navigate automatically.
for (const notice of document.querySelectorAll('.onz-payments-root [data-onz-payments-pending-message]')) {
	const initial = notice.textContent;
	window.setTimeout(() => {
		if (notice.isConnected && notice.textContent === initial) {
			notice.textContent = notice.dataset.onzPaymentsPendingMessage;
		}
	}, 75000);
}

// Native form submission remains available if JavaScript is unavailable.
for (const form of document.querySelectorAll('form.onz-payments-fields')) {
	const button = form.querySelector('.onz-payments-pay');
	const caption = form.querySelector('[role="status"]');
	const initiallyDisabled = button.disabled;
	const acknowledgement = form.querySelector('input[name="ack"][required]');
	const updateButton = () => {
		button.disabled = initiallyDisabled || Boolean(acknowledgement && !acknowledgement.checked);
	};
	acknowledgement?.addEventListener('change', updateButton);
	updateButton();
	form.addEventListener('submit', (event) => {
		if (button.disabled) {
			event.preventDefault();
			return;
		}
		acknowledgement?.removeEventListener('change', updateButton);
		button.disabled = true;
		caption.textContent = form.dataset.onzPaymentsOpening;
	});
	window.addEventListener('pageshow', (event) => {
		if (event.persisted && !initiallyDisabled) {
			window.location.replace(form.action);
		}
	});
}

for (const dialog of document.querySelectorAll('dialog.onz-payments-document')) {
	if (typeof dialog.showModal !== 'function') continue;
	const frame = dialog.querySelector('iframe');
	let opener;
	// Keyboard events inside a browsing context do not bubble to its parent dialog.
	frame.addEventListener('load', () => {
		frame.contentDocument?.addEventListener('keydown', (event) => {
			if (event.key === 'Escape') dialog.close();
		});
	});
	dialog.querySelector('button').addEventListener('click', () => dialog.close());
	dialog.addEventListener('close', () => {
		frame.removeAttribute('src');
		opener?.focus();
	});
	for (const link of dialog.parentElement.querySelectorAll('a[data-onz-document]')) {
		link.addEventListener('click', (event) => {
			if (event.ctrlKey || event.metaKey || event.altKey || event.shiftKey || event.button !== 0) return;
			event.preventDefault();
			opener = link;
			frame.title = link.textContent;
			dialog.setAttribute('aria-label', frame.title);
			frame.src = link.href;
			dialog.showModal();
		});
	}
}

for (const field of document.querySelectorAll('.onz-payments-root textarea.onz-payments-input')) {
	const counter = field.parentElement.querySelector('.onz-payments-counter');
	const update = () => {
		counter.textContent = `${field.value.length} / ${field.maxLength}`;
	};
	field.addEventListener('input', update);
	window.addEventListener('pageshow', update);
	update();
	counter.hidden = false;
}
