// Use only server-resolved destinations. Unsaved translations are always text nodes.
document.querySelectorAll('[data-ack-editor]').forEach((editor) => {
	const form = editor.closest('form');
	const field = (name) => form.querySelector('#onz-payments-text-' + name);
	const value = (name) => field(name).value.trim() ||
		(name === 'cancellation_policy' && field('policy').value.trim()) || field(name).dataset.default;
	const key = editor.dataset.ackEditor;
	const input = field(key);
	const buttons = new Map();
	editor.querySelectorAll('button[data-token]').forEach((button) => {
		const token = button.dataset.token;
		buttons.set(token, button);
		button.addEventListener('click', () => {
			input.setRangeText(token, input.selectionStart, input.selectionEnd, 'end');
			input.focus();
			input.dispatchEvent(new Event('input', { bubbles: true }));
		});
	});
	function preview() {
		const output = editor.querySelector('[data-preview]');
		const missing = new Set();
		if (editor.dataset.missing) missing.add('{' + editor.dataset.missing + '}');
		output.replaceChildren();
		for (const part of (value(key) || value('acknowledge')).split(/(\{[^{}]*\})/)) {
			const button = buttons.get(part);
			if (!button || !button.dataset.url) {
				if (/[{}]/.test(part)) missing.add(part);
				output.append(part);
				continue;
			}
			const link = document.createElement('a');
			link.textContent = value(part.slice(1, -1));
			link.href = button.dataset.url;
			link.target = '_blank';
			link.rel = 'noopener noreferrer';
			output.append(link);
		}
		editor.querySelector('[data-warning]').textContent = missing.size
			? 'Unknown placeholder or missing document in Legal & Information: ' + [...missing].join(', ')
			: '';
	}
	form.addEventListener('input', preview);
	preview();
});
