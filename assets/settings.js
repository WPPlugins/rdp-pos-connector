(function () {
	var tabs = document.querySelectorAll('.rdp-pos-tabs [role="tab"]');
	var panels = document.querySelectorAll('.rdp-pos-tab-panel[role="tabpanel"]');
	var activeField = document.getElementById('rdp-pos-settings-tab-value');
	var requested = new URLSearchParams(window.location.search).get('tab');
	function activate(tab) {
		if (!tab) return;
		if (activeField) activeField.value = tab.id.replace('rdp-pos-tab-', '');
		tabs.forEach(function (item) { item.setAttribute('aria-selected', item === tab ? 'true' : 'false'); });
		panels.forEach(function (panel) { panel.hidden = panel.id !== tab.getAttribute('aria-controls'); });
	}
	tabs.forEach(function (tab) {
		tab.addEventListener('click', function () { activate(tab); });
	});
	activate(document.getElementById('rdp-pos-tab-' + (requested || 'identity')) || tabs[0]);
})();
(function () {
	var radios = document.querySelectorAll('input[name="documents[barcode_prefix_mode]"]');
	var row = document.getElementById('rdp-pos-user-prefixes-row');
	if (!row || !radios.length) return;
	function update() {
		var selected = document.querySelector('input[name="documents[barcode_prefix_mode]"]:checked');
		row.style.display = selected && selected.value === 'user_defined' ? '' : 'none';
	}
	radios.forEach(function (radio) { radio.addEventListener('change', update); });
	update();
})();
(function () {
	var search = document.getElementById('rdp-pos-customer-search');
	var selectedId = document.getElementById('rdp-pos-default-customer');
	var results = document.getElementById('rdp-pos-customer-results');
	var status = document.getElementById('rdp-pos-customer-status');
	var walkIn = document.getElementById('rdp-pos-use-walk-in');
	var current = document.getElementById('rdp-pos-current-customer');
	if (!search || !selectedId || !status || !results || !walkIn || !current) return;
	var timer = null;
	var requestId = 0;
	function closeResults() {
		results.hidden = true;
		search.setAttribute('aria-expanded', 'false');
	}
	function renderCustomers(items) {
		results.querySelectorAll('.rdp-pos-customer-option').forEach(function (node) { node.remove(); });
		if (!items.length) {
			status.textContent = 'No matching customers.';
			status.hidden = false;
			return;
		}
		status.hidden = true;
		items.forEach(function (item) {
			var option = document.createElement('button');
			option.type = 'button';
			option.setAttribute('role', 'option');
			option.setAttribute('aria-selected', 'false');
			option.className = 'rdp-pos-customer-option';
			option.textContent = item.label;
			option.style.cssText = 'display:block;width:100%;padding:9px 12px;border:0;border-bottom:1px solid #f0f0f1;background:#fff;text-align:left;cursor:pointer;';
			option.addEventListener('click', function () { selectCustomer(item.id, item.label); });
			results.appendChild(option);
		});
	}
	function selectCustomer(id, label) {
		selectedId.value = id;
		search.value = '';
		current.textContent = 'Current customer: ' + label;
		closeResults();
	}
	search.addEventListener('input', function () {
		var term = search.value.trim();
		clearTimeout(timer);
		requestId++;
		var currentRequest = requestId;
		if (term.length < 2) {
			closeResults();
			return;
		}
		results.querySelectorAll('.rdp-pos-customer-option').forEach(function (node) { node.remove(); });
		results.hidden = false;
		search.setAttribute('aria-expanded', 'true');
		status.textContent = 'Searching customers…';
		status.hidden = false;
		timer = setTimeout(function () {
			var body = new URLSearchParams({
				action: 'rdp_pos_search_customers',
				nonce: rdpPosSettings.nonce,
				term: term
			});
			fetch(rdpPosSettings.url, {
				method: 'POST',
				credentials: 'same-origin',
				headers: { 'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8' },
				body: body.toString()
			}).then(function (response) { return response.json(); }).then(function (response) {
				if (currentRequest !== requestId) return;
			if (!response.success) throw new Error((response.data && response.data.message) || 'Customer search failed.');
			renderCustomers(response.data.items || []);
		}).catch(function () {
			if (currentRequest !== requestId) return;
			status.textContent = 'Customer search failed. Please try again.';
			status.hidden = false;
		});
		}, 250);
	});
	walkIn.addEventListener('click', function () {
		selectCustomer('0', 'Store walk-in / no registered customer');
	});
	search.addEventListener('keydown', function (event) {
		if (event.key === 'Escape') closeResults();
		if (event.key === 'Enter') {
			event.preventDefault();
			var first = results.querySelector('.rdp-pos-customer-option');
			if (first) first.click();
		}
	});
	document.addEventListener('click', function (event) {
		if (!results.contains(event.target) && event.target !== search) closeResults();
	});
}());
