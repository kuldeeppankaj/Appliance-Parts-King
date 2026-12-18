/**
 * Unified search results — client-side controls over the loaded result set.
 *
 * Handles: All/Parts/Models tabs, Sort By, live Filter box
 * (keypress), and pagination. All operate on the cards already in the DOM
 * (#shub-grid .shub-card) — no server round-trips.
 */
(function () {
	var grid = document.getElementById('shub-grid');
	if (!grid) { return; }

	var PER_PAGE   = 20;
	var cards      = Array.prototype.slice.call(grid.querySelectorAll('.shub-card'));
	var pagEl      = document.getElementById('shub-pagination');
	var noResults  = document.querySelector('.shub-noresults');
	var tabEls     = Array.prototype.slice.call(document.querySelectorAll('.shub-tab'));
	var sortSel    = document.querySelector('.shub-sort');
	var filterIn   = document.querySelector('.shub-filter-input');

	// Default 'default' = keep the server order (already in-stock-first). Only
	// re-sort client-side once the user picks something in the sort dropdown.
	var state = { tab: 'all', sort: 'default', text: '', page: 1 };

	function num(el, attr) { return parseInt(el.getAttribute(attr) || '0', 10) || 0; }
	function str(el, attr) { return (el.getAttribute(attr) || '').toLowerCase(); }

	// Which cards pass the current tab/brand/text filters.
	function filtered() {
		return cards.filter(function (c) {
			if (state.tab !== 'all' && c.getAttribute('data-type') !== state.tab) { return false; }
			if (state.text && (c.getAttribute('data-search') || '').indexOf(state.text) === -1) { return false; }
			return true;
		});
	}

	function sorted(list) {
		var s = state.sort;
		// 'default' = server order (in-stock-first from UnifiedSearchService); don't
		// re-sort so the server ranking (and pagination) is preserved.
		if (s === 'default') { return list.slice(); }
		var copy = list.slice();
		copy.sort(function (a, b) {
			switch (s) {
				case 'part_desc':  return str(b, 'data-part').localeCompare(str(a, 'data-part'));
				case 'desc_asc':   return str(a, 'data-desc').localeCompare(str(b, 'data-desc'));
				case 'desc_desc':  return str(b, 'data-desc').localeCompare(str(a, 'data-desc'));
				case 'parts_asc':  return num(a, 'data-parts') - num(b, 'data-parts');
				case 'parts_desc': return num(b, 'data-parts') - num(a, 'data-parts');
				case 'stock_in':   return num(b, 'data-stock') - num(a, 'data-stock');
				case 'stock_out':  return num(a, 'data-stock') - num(b, 'data-stock');
				case 'part_asc':
				default:           return str(a, 'data-part').localeCompare(str(b, 'data-part'));
			}
		});
		return copy;
	}

	function render() {
		// Hide everything, then show the current page of the filtered+sorted set.
		cards.forEach(function (c) { c.style.display = 'none'; });

		var list  = sorted(filtered());
		var total = list.length;
		var pages = Math.max(1, Math.ceil(total / PER_PAGE));
		if (state.page > pages) { state.page = pages; }

		var start = (state.page - 1) * PER_PAGE;
		var end   = start + PER_PAGE;

		// Reorder in the DOM so sort is visible, then show the page slice.
		list.forEach(function (c, i) {
			grid.appendChild(c); // reflow into sorted order
			if (i >= start && i < end) { c.style.display = ''; }
		});

		if (noResults) { noResults.style.display = total === 0 ? '' : 'none'; }
		renderPagination(pages);
	}

	function renderPagination(pages) {
		if (!pagEl) { return; }
		pagEl.innerHTML = '';
		if (pages <= 1) { return; }

		function btn(label, page, opts) {
			opts = opts || {};
			var b = document.createElement('button');
			b.className = 'shub-page' + (opts.active ? ' active' : '');
			b.textContent = label;
			if (opts.disabled) { b.disabled = true; }
			b.addEventListener('click', function () { state.page = page; render(); scrollTop(); });
			pagEl.appendChild(b);
		}

		btn('‹ Prev', Math.max(1, state.page - 1), { disabled: state.page === 1 });
		var startP = Math.max(1, state.page - 2);
		var endP   = Math.min(pages, startP + 4);
		startP = Math.max(1, endP - 4);
		for (var i = startP; i <= endP; i++) { btn(String(i), i, { active: i === state.page }); }
		btn('Next ›', Math.min(pages, state.page + 1), { disabled: state.page === pages });
	}

	function scrollTop() {
		var head = document.querySelector('.shub-search-head');
		if (head && head.scrollIntoView) { head.scrollIntoView({ behavior: 'smooth' }); }
	}

	function reset() { state.page = 1; render(); }

	// --- wire controls ---
	tabEls.forEach(function (t) {
		t.addEventListener('click', function (e) {
			e.preventDefault();
			tabEls.forEach(function (x) { x.classList.remove('active'); });
			t.classList.add('active');
			state.tab = t.getAttribute('data-tab') || 'all';
			reset();
		});
	});

	if (sortSel)  { sortSel.addEventListener('change',  function () { state.sort = sortSel.value; reset(); }); }

	if (filterIn) {
		var t;
		filterIn.addEventListener('input', function () {
			clearTimeout(t);
			t = setTimeout(function () {
				state.text = filterIn.value.trim().toLowerCase();
				reset();
			}, 150);
		});
	}

	render();
})();
