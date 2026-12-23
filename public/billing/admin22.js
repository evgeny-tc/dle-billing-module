/**
 * DLE Billing: admin helpers for DLE 22
 */
(function () {
	if (typeof window.ShowLoading !== 'function') {
		window.ShowLoading = function () {};
	}

	if (typeof window.HideLoading !== 'function') {
		window.HideLoading = function () {};
	}

	if (typeof window.DLEalert !== 'function') {
		window.DLEalert = function (message, title) {
			if (window.DLEPush && typeof window.DLEPush.error === 'function') {
				window.DLEPush.error(message || title || '');
				return;
			}
			window.alert(message || title || '');
		};
	}

	var modalReturnFocus = null;

	function closest(el, selector) {
		return el && el.closest ? el.closest(selector) : null;
	}

	function focusable(modal) {
		return Array.prototype.filter.call(
			modal.querySelectorAll('a[href], button:not([disabled]), input:not([disabled]), select:not([disabled]), textarea:not([disabled]), [tabindex]:not([tabindex="-1"])'),
			function (node) {
				return node.offsetParent !== null || node === document.activeElement;
			}
		);
	}

	function showTab(link) {
		var href = link.getAttribute('href') || '';
		if (href.charAt(0) !== '#') return;

		var pane = document.querySelector(href);
		var tabs = closest(link, '.nav-tabs');
		var panel = closest(link, '.panel') || document;

		if (tabs) {
			tabs.querySelectorAll('li').forEach(function (item) {
				item.classList.remove('active');
			});
			var li = closest(link, 'li');
			if (li) li.classList.add('active');
		}

		panel.querySelectorAll('.tab-pane').forEach(function (item) {
			item.classList.remove('active');
		});
		if (pane) pane.classList.add('active');
	}

	function closeModal(modal) {
		if (!modal) return;
		modal.classList.remove('in');
		modal.style.display = 'none';
		modal.setAttribute('aria-hidden', 'true');
		document.body.classList.remove('billing-modal-open');

		if (modalReturnFocus && typeof modalReturnFocus.focus === 'function') {
			modalReturnFocus.focus();
		}
		modalReturnFocus = null;
	}

	function openModal(modal, trigger) {
		if (!modal) return;
		modalReturnFocus = trigger || document.activeElement;
		modal.classList.add('in');
		modal.style.display = 'block';
		modal.setAttribute('aria-hidden', 'false');
		modal.setAttribute('role', 'dialog');
		modal.setAttribute('aria-modal', 'true');
		document.body.classList.add('billing-modal-open');

		var items = focusable(modal);
		var first = items[0] || modal;
		if (!modal.hasAttribute('tabindex')) modal.setAttribute('tabindex', '-1');
		(first === modal ? modal : first).focus();
	}

	function restoreScreen(root) {
		if (!root || !root.id) return;

		var prefix = root.id + '--';

		root.querySelectorAll('[id]').forEach(function (node) {
			var id = node.getAttribute('id') || '';
			if (id.indexOf(prefix) === 0) node.setAttribute('id', id.slice(prefix.length));
		});

		root.querySelectorAll('[href], [data-target], [for], [form], [list], [headers]').forEach(function (node) {
			['href', 'data-target', 'for', 'form', 'list', 'headers'].forEach(function (attr) {
				var value = node.getAttribute(attr);
				if (!value) return;
				if (value.charAt(0) === '#' && value.indexOf('#' + prefix) === 0) {
					node.setAttribute(attr, '#' + value.slice(prefix.length + 1));
					return;
				}
				if (value.indexOf(prefix) === 0) node.setAttribute(attr, value.slice(prefix.length));
			});
		});
	}

	function prefixScreen(root, html, baseUrl) {
		var parsed = new DOMParser().parseFromString(html, 'text/html');
		var prefix = root.id + '--';
		var ids = {};

		parsed.body.querySelectorAll('[id]').forEach(function (node) {
			var id = node.getAttribute('id');
			if (!id || ids[id]) return;
			ids[id] = prefix + id;
			node.setAttribute('id', ids[id]);
		});

		parsed.body.querySelectorAll('*').forEach(function (node) {
			['href', 'data-target', 'for', 'form', 'list', 'headers'].forEach(function (attr) {
				var value = node.getAttribute(attr);
				if (!value) return;
				if (value.charAt(0) === '#' && ids[value.slice(1)]) {
					node.setAttribute(attr, '#' + ids[value.slice(1)]);
				}
			});
			['href', 'src', 'action'].forEach(function (attr) {
				var value = node.getAttribute(attr);
				if (!value || value.charAt(0) === '#' || /^[a-z][a-z0-9+.-]*:/i.test(value)) return;
				try {
					node.setAttribute(attr, new URL(value, baseUrl).href);
				} catch (error) {}
			});
		});

		root.replaceChildren.apply(root, Array.prototype.slice.call(parsed.body.childNodes));
	}

	function runInlineScripts(root) {
		root.querySelectorAll('script').forEach(function (old) {
			if (old.src || old.dataset.dleScreenData) return;
			var script = document.createElement('script');
			Array.prototype.forEach.call(old.attributes, function (attr) {
				script.setAttribute(attr.name, attr.value);
			});
			script.textContent = old.textContent;
			old.replaceWith(script);
		});
	}

	function bindBilling(root) {
		if (!window.jQuery) return;

		window.jQuery(root).find('input[data-tokenfield="users"]').each(function () {
			var field = window.jQuery(this);
			if (!window.jQuery.fn.tokenfield || field.data('tokenfield') || field.parent().hasClass('tokenfield')) return;
			field.tokenfield({
				autocomplete: { source: '?mod=billing&c=ajax&m=searchUser' },
				showAutocompleteOnFocus: true,
				limit: field.data('limit') ? field.data('limit') : 0
			});
		});
	}

	function moduleTitle() {
		var nav = window.dle_workspace && window.dle_workspace.nav;
		if (nav) {
			var item = nav.find(function (entry) {
				return entry.route && entry.route.mod === 'billing' && entry.title;
			});
			if (item) return String(item.title).trim();
		}

		return 'DLE-Billing';
	}

	function screenTitle(screen) {
		if (!screen) return '';

		var current = screen.querySelector('.billing-crumbs [aria-current="page"], .wb-crumbs [aria-current="page"]');
		if (current && current.textContent.trim()) return current.textContent.trim();

		var crumbs = screen.querySelectorAll('.billing-crumbs li, .wb-crumbs li');
		if (crumbs.length) return crumbs[crumbs.length - 1].textContent.trim();

		return '';
	}

	function tabTitle(screen) {
		var module = moduleTitle();
		var section = screenTitle(screen);

		if (!section || section === module) return module;
		if (section.indexOf(module + ' - ') === 0) return section;

		return module + ' - ' + section;
	}

	function paintTabTitles() {
		var tabs = window.DLEShell && window.DLEShell.tabs;
		var strip = document.getElementById('wb-tabs');
		if (!tabs || !tabs.items || !strip) return;

		tabs.items.forEach(function (item) {
			if (!item.route || item.route.mod !== 'billing') return;

			var link = strip.querySelector('[data-tab="' + CSS.escape(item.id) + '"]');
			if (!link) return;

			var screenId = link.getAttribute('aria-controls');
			var screen = screenId ? document.getElementById(screenId) : null;
			if (!screen) return;

			var title = tabTitle(screen);

			var label = link.querySelector('.tab-label');
			if (label && label.textContent !== title) label.textContent = title;
			if (link.getAttribute('aria-label') !== title) link.setAttribute('aria-label', title);
			if (link.dataset.tooltip !== title) link.dataset.tooltip = title;

			var close = strip.querySelector('[data-tab-close="' + CSS.escape(item.id) + '"]');
			if (close) {
				var closeLabel = (window.dle_workspace && window.dle_workspace.lang && window.dle_workspace.lang.close ? window.dle_workspace.lang.close : 'Закрыть') + ': ' + title;
				if (close.getAttribute('aria-label') !== closeLabel) close.setAttribute('aria-label', closeLabel);
			}
		});
	}

	function watchTabTitles() {
		var strip = document.getElementById('wb-tabs');
		if (!strip || strip.dataset.billingTitles) return;

		strip.dataset.billingTitles = '1';
		new MutationObserver(paintTabTitles).observe(strip, { childList: true, subtree: true, characterData: true });
		paintTabTitles();
	}

	function billingTabId(link) {
		var tabs = window.DLEShell && window.DLEShell.tabs;
		if (!tabs || !tabs.items) return '';

		var screen = closest(link, '[data-dle-screen="billing"]');
		if (screen) {
			var active = tabs.items.find(function (item) {
				return item.id === tabs.active && item.route && item.route.mod === 'billing';
			});
			if (active) return active.id;
		}

		var existing = tabs.items.find(function (item) {
			return item.route && item.route.mod === 'billing';
		});

		return existing ? existing.id : '';
	}

	function openBillingLink(event) {
		if (event.defaultPrevented || event.button !== 0 || event.ctrlKey || event.metaKey || event.shiftKey || event.altKey) return;

		var link = closest(event.target, 'a[href]');
		if (!link || link.dataset.tab || link.target || link.hasAttribute('download')) return;

		var href = link.getAttribute('href') || '';
		if (!href || href.charAt(0) === '#' || href.indexOf('javascript:') === 0) return;

		var url;
		try {
			url = new URL(href, window.location.href);
		} catch (error) {
			return;
		}

		if (url.origin !== window.location.origin || url.searchParams.get('mod') !== 'billing') return;
		if (!window.DLEShell || typeof window.DLEShell.open !== 'function') return;

		event.preventDefault();
		event.stopPropagation();

		if (typeof link.onclick === 'function' && link.onclick(event) === false) return;

		var tab = billingTabId(link);
		var settings = { fresh: false };
		if (tab) settings.tab = tab;

		window.DLEShell.open(url.href, settings).then(paintTabTitles);
	}

	function bootScreen(owner) {
		restoreScreen(owner.root);
		runInlineScripts(owner.root);
		bindBilling(owner.root);
		watchTabTitles();
		paintTabTitles();
	}

	function registerScreen() {
		if (!window.DLEWorkspace || typeof window.DLEWorkspace.register !== 'function' || window.__billingScreenRegistered) return;

		try {
			window.DLEWorkspace.register('billing', function (owner) {
				bootScreen(owner);
				return {
					saved: function (payload) {
						if (payload && typeof payload.billing === 'string') {
							prefixScreen(owner.root, payload.billing, owner.url);
							bootScreen(owner);
						}
						return true;
					}
				};
			});
			window.__billingScreenRegistered = true;
		} catch (error) {}
	}

	document.addEventListener('click', function (event) {
		var tab = closest(event.target, '[data-toggle="tab"]');
		if (tab) {
			event.preventDefault();
			showTab(tab);
			return;
		}

		var modalOpen = closest(event.target, '[data-toggle="modal"]');
		if (modalOpen) {
			event.preventDefault();
			openModal(document.querySelector(modalOpen.getAttribute('data-target')), modalOpen);
			return;
		}

		var modalClose = closest(event.target, '[data-dismiss="modal"]');
		if (modalClose) {
			event.preventDefault();
			closeModal(closest(modalClose, '.modal'));
			return;
		}

		if (event.target.classList && event.target.classList.contains('modal')) {
			closeModal(event.target);
			return;
		}

		var dropdown = closest(event.target, '[data-toggle="dropdown"]');
		document.querySelectorAll('.btn-group.open').forEach(function (group) {
			if (!dropdown || !group.contains(dropdown)) group.classList.remove('open');
		});
		if (dropdown) {
			event.preventDefault();
			var group = closest(dropdown, '.btn-group') || dropdown.parentElement;
			if (group) group.classList.toggle('open');
		}
	});

	document.addEventListener('keydown', function (event) {
		if (event.key === 'Escape') {
			document.querySelectorAll('.modal.in').forEach(closeModal);
			document.querySelectorAll('.btn-group.open').forEach(function (group) {
				group.classList.remove('open');
			});
			return;
		}

		if (event.key !== 'Tab') return;

		var modal = document.querySelector('.modal.in');
		if (!modal) return;

		var items = focusable(modal);
		if (!items.length) {
			event.preventDefault();
			modal.focus();
			return;
		}

		var first = items[0];
		var last = items[items.length - 1];
		if (event.shiftKey && document.activeElement === first) {
			event.preventDefault();
			last.focus();
		} else if (!event.shiftKey && document.activeElement === last) {
			event.preventDefault();
			first.focus();
		} else if (!modal.contains(document.activeElement)) {
			event.preventDefault();
			first.focus();
		}
	});

	document.addEventListener('click', openBillingLink, true);
	registerScreen();
	document.addEventListener('DOMContentLoaded', function () {
		registerScreen();
		watchTabTitles();
	});
})();
