// The counter enhances the native maxlength. No customer data leaves the page.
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
