// Native form submission remains available if JavaScript is unavailable.
for (const notice of document.querySelectorAll('.onz-payments-root [data-onz-payments-pending-message]')) {
	window.setTimeout(() => {
		notice.textContent = notice.dataset.onzPaymentsPendingMessage;
	}, 75000);
}

for (const form of document.querySelectorAll('form.onz-payments-fields')) {
	const button = form.querySelector('.onz-payments-pay');
	const caption = form.querySelector('[role="status"]');
	const initiallyDisabled = button.disabled;
	form.addEventListener('submit', (event) => {
		if (button.disabled) {
			event.preventDefault();
			return;
		}
		button.disabled = true;
		caption.textContent = form.dataset.onzPaymentsOpening;
	});
	window.addEventListener('pageshow', (event) => {
		if (event.persisted && !initiallyDisabled) {
			window.location.replace(form.action);
		}
	});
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
