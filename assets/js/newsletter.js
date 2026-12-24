(function () {
	'use strict';
	var action = document.querySelector('[data-newsletter-action]');
	if (action && /^#(confirm|cancel)\.\d+\.[a-f0-9]{64}$/.test(location.hash)) {
		var button = action.querySelector('button');
		action.elements.code.value = location.hash.slice(1);
		button.textContent = location.hash.startsWith('#cancel.') ? button.dataset.cancel : button.dataset.confirm;
		action.querySelector('p').hidden = true;
		button.hidden = false;
		history.replaceState(null, '', location.pathname + location.search);
	}
	document.querySelectorAll('form.motored-newsletter').forEach(function (form) {
		var email = form.elements.email;
		var submit = form.querySelector('button');
		var feedback = form.querySelector('[role=status]');
		form.addEventListener('submit', async function (event) {
			event.preventDefault();
			if (submit.disabled) return;
			if (!email.validity.valid) {
				feedback.textContent = form.dataset.invalid;
				email.focus();
				return;
			}
			submit.disabled = true;
			email.readOnly = true;
			feedback.textContent = '…';
			try {
				var response = await fetch(form.action, { method: 'POST', body: new FormData(form), cache: 'no-store' });
				var result = await response.json();
				feedback.textContent = typeof result.data === 'string' ? result.data : form.dataset.error;
				if (response.ok && result.success === true) email.value = '';
			} catch (error) {
				feedback.textContent = form.dataset.error;
			} finally {
				submit.disabled = false;
				email.readOnly = false;
			}
		});
	});
})();
