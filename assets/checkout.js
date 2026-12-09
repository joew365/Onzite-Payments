// Native form submission remains available if JavaScript is unavailable.
for (const notice of document.querySelectorAll('.onzp-root [data-pending-message]')) {
	window.setTimeout(() => {
		notice.textContent = notice.dataset.pendingMessage;
	}, 75000);
}

for (const form of document.querySelectorAll('form.onzp-fields')) {
	const button = form.querySelector('.onzp-pay');
	const caption = form.querySelector('[role="status"]');
	const initiallyDisabled = button.disabled;
	form.addEventListener('submit', (event) => {
		if (button.disabled) {
			event.preventDefault();
			return;
		}
		button.disabled = true;
		caption.textContent = form.dataset.opening;
	});
	window.addEventListener('pageshow', (event) => {
		if (event.persisted && !initiallyDisabled) {
			window.location.replace(form.action);
		}
	});
}

for (const field of document.querySelectorAll('.onzp-root textarea.onzp-input')) {
	const counter = field.parentElement.querySelector('.onzp-counter');
	const update = () => {
		counter.textContent = `${field.value.length} / ${field.maxLength}`;
	};
	field.addEventListener('input', update);
	window.addEventListener('pageshow', update);
	update();
	counter.hidden = false;
}
