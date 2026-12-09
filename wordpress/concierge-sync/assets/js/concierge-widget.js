(function () {
	'use strict';

	var config = window.TTC_WIDGET;
	if (!config || !config.endpoint) {
		return;
	}

	var LINK_TAG = /\[PAGE_LINK:\s*url\s*=\s*"([^"]*)"(?:\s*\|\s*label\s*=\s*"([^"]*)")?\s*\]/gi;
	var MAX_STORED = 20;

	var root = null;
	var panel = null;
	var messagesEl = null;
	var threadEl = null;
	var startersEl = null;
	var chipsEl = null;
	var inputEl = null;
	var sendEl = null;
	var launcherEl = null;
	var headerEl = null;
	var teaserEl = null;
	var typingEl = null;

	var positionKey = config.posKey || 'ttc_widget_pos';
	var launcherKey = config.launcherKey || 'ttc_launcher_pos';
	var teaserKey = config.teaserKey || 'ttc_teaser_seen';
	var nudgeKey = config.nudgeKey || 'ttc_nudge_count';
	var drag = null;
	var suppressClickUntil = 0;
	var nudgeTimer = null;
	var nudgeCount = 0;
	var nudgeStopped = false;
	var teaserDismissed = false;

	var history = loadHistory();
	var pending = false;
	var inflight = null;
	var lastPayload = null;
	var TIMEOUT_MS = 25000;

	function loadHistory() {
		try {
			var raw = window.sessionStorage.getItem(config.storageKey);
			if (!raw) {
				return [];
			}
			var parsed = JSON.parse(raw);
			if (!Array.isArray(parsed)) {
				return [];
			}
			return parsed.filter(function (item) {
				return item && typeof item.content === 'string' && (item.role === 'user' || item.role === 'assistant');
			}).slice(-MAX_STORED);
		} catch (error) {
			return [];
		}
	}

	function saveHistory() {
		try {
			window.sessionStorage.setItem(config.storageKey, JSON.stringify(history.slice(-MAX_STORED)));
		} catch (error) {
			/* sessionStorage can be unavailable in private mode. */
		}
	}

	function isOpen() {
		return root && root.getAttribute('data-open') === '1';
	}

	function setOpen(open) {
		if (!root) {
			return;
		}

		var anchor = null;
		if (open) {
			var launcherRect = root.getBoundingClientRect();
			anchor = { left: launcherRect.left, top: launcherRect.top, width: launcherRect.width, height: launcherRect.height };
		}

		root.setAttribute('data-open', open ? '1' : '0');
		if (launcherEl) {
			launcherEl.setAttribute('aria-expanded', open ? 'true' : 'false');
		}
		try {
			window.sessionStorage.setItem(config.openKey, open ? '1' : '0');
		} catch (error) {
			/* ignore */
		}

		if (open) {
			stopNudges();
			hideTeaser();
			resetPosition();

			var saved = loadPosition();
			if (saved) {
				positionTo(saved.left, saved.top, saved.width, panel);
			} else {
				var panelWidth = root.offsetWidth;
				var panelHeight = panel.offsetHeight;
				positionTo(
					anchor.left + anchor.width - panelWidth,
					anchor.top + anchor.height - panelHeight,
					panelWidth,
					panel
				);
			}

			window.setTimeout(function () {
				inputEl.focus();
				scrollToBottom();
			}, 60);
		} else {
			resetPosition();
			var launcherPosition = loadLauncherPosition();
			if (launcherPosition) {
				positionTo(launcherPosition.left, launcherPosition.top, launcherEl.offsetWidth, launcherEl);
			}
		}
	}

	function readStoredPosition(key) {
		try {
			var raw = window.sessionStorage.getItem(key);
			if (!raw) {
				return null;
			}
			var pos = JSON.parse(raw);
			if (!pos || 'number' !== typeof pos.left || 'number' !== typeof pos.top) {
				return null;
			}
			return {
				left: pos.left,
				top: pos.top,
				width: 'number' === typeof pos.width ? pos.width : 0
			};
		} catch (error) {
			return null;
		}
	}

	function writeStoredPosition(key, pos) {
		try {
			window.sessionStorage.setItem(key, JSON.stringify(pos));
		} catch (error) {
			/* ignore */
		}
	}

	function loadPosition() {
		return readStoredPosition(positionKey);
	}

	function loadLauncherPosition() {
		return readStoredPosition(launcherKey);
	}

	function savePosition(pos) {
		writeStoredPosition(positionKey, pos);
	}

	function saveLauncherPosition(pos) {
		writeStoredPosition(launcherKey, { left: pos.left, top: pos.top });
	}

	/**
	 * Place the widget at explicit viewport coordinates, keeping it on screen and
	 * pinning the width so it no longer follows the root's anchor edges.
	 */
	function positionTo(left, top, width, heightEl) {
		if (!root || !panel) {
			return null;
		}

		var margin = 8;
		var vw = document.documentElement.clientWidth;
		var vh = window.innerHeight || document.documentElement.clientHeight;
		var height = (heightEl || panel).offsetHeight;

		width = width || root.offsetWidth || panel.offsetWidth;
		width = Math.max(240, Math.min(width, vw - margin * 2));

		left = Math.max(margin, Math.min(left, vw - width - margin));
		top = Math.max(margin, Math.min(top, vh - height - margin));

		root.style.left = left + 'px';
		root.style.top = top + 'px';
		root.style.right = 'auto';
		root.style.bottom = 'auto';
		root.style.width = width + 'px';
		root.classList.add('ttc-positioned');

		return { left: left, top: top, width: width };
	}

	function resetPosition() {
		if (!root) {
			return;
		}
		root.classList.remove('ttc-positioned', 'ttc-dragging');
		root.style.left = '';
		root.style.top = '';
		root.style.right = '';
		root.style.bottom = '';
		root.style.width = '';
	}

	function forgetPosition() {
		resetPosition();
		try {
			window.sessionStorage.removeItem(positionKey);
			window.sessionStorage.removeItem(launcherKey);
		} catch (error) {
			/* ignore */
		}
	}

	function startDrag(event, target) {
		drag = null;
		if (!root || !panel || event.button > 0) {
			return;
		}
		if ('panel' === target && !isOpen()) {
			return;
		}
		if ('launcher' === target && isOpen()) {
			return;
		}

		var guard = 'launcher' === target ? '.ttc-teaser-close' : 'button, a, input, textarea, select';
		if (event.target.closest(guard)) {
			return;
		}

		var rect = root.getBoundingClientRect();
		drag = {
			target: target,
			pointerId: event.pointerId,
			startX: event.clientX,
			startY: event.clientY,
			left: rect.left,
			top: rect.top,
			width: root.offsetWidth,
			moved: false
		};
	}

	function moveDrag(event) {
		if (!drag || event.pointerId !== drag.pointerId) {
			return;
		}

		var dx = event.clientX - drag.startX;
		var dy = event.clientY - drag.startY;

		if (!drag.moved) {
			if (Math.abs(dx) < 3 && Math.abs(dy) < 3) {
				return;
			}
			drag.moved = true;
			root.classList.add('ttc-dragging');
			hideTeaser();
		}

		event.preventDefault();
		positionTo(drag.left + dx, drag.top + dy, drag.width, 'launcher' === drag.target ? launcherEl : panel);
	}

	function endDrag(event) {
		if (!drag) {
			return;
		}
		if (event && 'number' === typeof event.pointerId && event.pointerId !== drag.pointerId) {
			return;
		}
		root.classList.remove('ttc-dragging');
		if (drag.moved) {
			var pos = {
				left: parseFloat(root.style.left) || 0,
				top: parseFloat(root.style.top) || 0,
				width: parseFloat(root.style.width) || 0
			};
			if ('launcher' === drag.target) {
				saveLauncherPosition(pos);
				suppressClickUntil = Date.now() + 300;
				stopNudges();
				teaserDismissed = true;
			} else {
				savePosition(pos);
			}
		}
		drag = null;
	}

	function keepOnScreen() {
		if (!root) {
			return;
		}
		if (inputEl && document.activeElement === inputEl) {
			return;
		}
		if (!root.classList.contains('ttc-positioned')) {
			return;
		}
		positionTo(
			parseFloat(root.style.left) || 0,
			parseFloat(root.style.top) || 0,
			parseFloat(root.style.width) || root.offsetWidth,
			isOpen() ? panel : launcherEl
		);
	}

	function stopNudges() {
		nudgeStopped = true;
		if (nudgeTimer) {
			window.clearTimeout(nudgeTimer);
			nudgeTimer = null;
		}
		writeSession(nudgeKey, '99');
	}

	function scheduleNudge(delay) {
		if (nudgeStopped) {
			return;
		}
		if (nudgeTimer) {
			window.clearTimeout(nudgeTimer);
		}
		nudgeTimer = window.setTimeout(runNudge, Math.max(1000, delay));
	}

	function startNudges() {
		var settings = config.nudge || {};
		var max = Number(settings.max) || 3;
		if (nudgeStopped || isOpen() || nudgeCount >= max) {
			return;
		}
		scheduleNudge(Number(settings.delay) || 4000);
	}

	function runNudge() {
		nudgeTimer = null;
		var settings = config.nudge || {};
		var max = Number(settings.max) || 3;

		if (nudgeStopped || !root || isOpen() || nudgeCount >= max) {
			return;
		}
		if (document.hidden) {
			scheduleNudge(Number(settings.interval) || 12000);
			return;
		}

		nudgeCount += 1;
		writeSession(nudgeKey, String(nudgeCount));
		launcherEl.classList.remove('ttc-nudge');
		void launcherEl.offsetWidth;
		launcherEl.classList.add('ttc-nudge');
		window.setTimeout(function () {
			launcherEl.classList.remove('ttc-nudge');
		}, 900);

		if (1 === nudgeCount && !teaserDismissed) {
			showTeaser();
		}
		if (nudgeCount < max) {
			scheduleNudge(Number(settings.interval) || 12000);
		}
	}

	function readSession(key) {
		try {
			return window.sessionStorage.getItem(key);
		} catch (error) {
			return null;
		}
	}

	function writeSession(key, value) {
		try {
			window.sessionStorage.setItem(key, value);
		} catch (error) {
			/* ignore */
		}
	}

	function showTeaser() {
		if (!teaserEl) {
			return;
		}
		teaserDismissed = true;
		writeSession(teaserKey, '1');
		teaserEl.hidden = false;
	}

	function hideTeaser() {
		if (!teaserEl) {
			return;
		}
		teaserEl.hidden = true;
	}

	function markHtml() {
		return '<span class="ttc-mark" aria-hidden="true">' + escapeHtml(config.brandMark || 'T') + '</span>';
	}

	function buildShell() {
		root = document.createElement('div');
		root.id = 'ttc-concierge';
		root.setAttribute('data-open', '0');
		root.innerHTML = [
			'<button type="button" class="ttc-launcher" aria-expanded="false" aria-controls="ttc-sync-panel" aria-label="' + escapeAttr(config.strings.open) + '">',
			'<span class="ttc-face">' + markHtml() + '</span>',
			'<span class="ttc-launcher-text"><strong class="ttc-launcher-title"></strong><span class="ttc-launcher-sub"></span></span>',
			'</button>',
			'<section class="ttc-teaser" hidden>',
			'<button type="button" class="ttc-teaser-close" aria-label="' + escapeAttr(config.strings.teaserClose) + '">&times;</button>',
			'<span class="ttc-teaser-status"><span class="ttc-dot-live" aria-hidden="true"></span><span class="ttc-teaser-online"></span></span>',
			'<p class="ttc-teaser-text"></p>',
			'</section>',
			'<section class="ttc-panel" id="ttc-sync-panel" role="dialog" aria-modal="true" aria-label="' + escapeAttr(config.strings.title) + '">',
			'<header class="ttc-header">',
			'<span class="ttc-header-avatar">' + markHtml() + '</span>',
			'<div class="ttc-heading"><strong class="ttc-title"></strong><span class="ttc-status"><span class="ttc-status-dot" aria-hidden="true"></span><span class="ttc-status-text"></span></span></div>',
			'<button type="button" class="ttc-clear" title="' + escapeAttr(config.strings.clear) + '" aria-label="' + escapeAttr(config.strings.clear) + '"><svg viewBox="0 0 24 24" width="14" height="14" aria-hidden="true" focusable="false"><path fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" d="M3 6h18M8 6V4h8v2M6 6l1 14h10l1-14M10 11v5M14 11v5"/></svg></button>',
			'<button type="button" class="ttc-close" title="' + escapeAttr(config.strings.close) + '" aria-label="' + escapeAttr(config.strings.close) + '"><svg viewBox="0 0 24 24" width="14" height="14" aria-hidden="true" focusable="false"><path fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" d="M6 6l12 12M18 6L6 18"/></svg></button>',
			'</header>',
			'<div class="ttc-messages" role="log" aria-live="polite">',
			'<div class="ttc-thread"></div>',
			'<div class="ttc-starters">',
			'<p class="ttc-starters-label"></p>',
			'<div class="ttc-starters-grid"></div>',
			'</div>',
			'</div>',
			'<form class="ttc-form">',
			'<textarea class="ttc-input" rows="1" maxlength="' + Number(config.maxChars) + '" placeholder="' + escapeAttr(config.strings.placeholder) + '"></textarea>',
			'<button type="submit" class="ttc-send" aria-label="' + escapeAttr(config.strings.send) + '"><svg viewBox="0 0 24 24" width="17" height="17" aria-hidden="true" focusable="false"><path fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" d="M22 2 11 13"/><path fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" d="m22 2-7 20-4-9-9-4Z"/></svg></button>',
			'</form>',
			'<p class="ttc-disclaimer"></p>',
			'</section>'
		].join('');

		document.body.appendChild(root);

		panel = root.querySelector('.ttc-panel');
		messagesEl = root.querySelector('.ttc-messages');
		threadEl = root.querySelector('.ttc-thread');
		startersEl = root.querySelector('.ttc-starters');
		chipsEl = root.querySelector('.ttc-starters-grid');
		inputEl = root.querySelector('.ttc-input');
		sendEl = root.querySelector('.ttc-send');
		launcherEl = root.querySelector('.ttc-launcher');
		headerEl = root.querySelector('.ttc-header');
		teaserEl = root.querySelector('.ttc-teaser');

		root.querySelector('.ttc-launcher-title').textContent = config.strings.open;
		root.querySelector('.ttc-launcher-sub').textContent = config.strings.online;
		root.querySelector('.ttc-teaser-online').textContent = config.strings.online;
		root.querySelector('.ttc-teaser-text').textContent = config.strings.teaser;
		root.querySelector('.ttc-title').textContent = config.strings.title;
		root.querySelector('.ttc-status-text').textContent = config.strings.status || config.strings.online;
		root.querySelector('.ttc-starters-label').textContent = config.strings.starters;
		root.querySelector('.ttc-disclaimer').textContent = config.strings.disclaimer;

		if (config.strings.drag) {
			headerEl.title = config.strings.drag;
		}

		launcherEl.addEventListener('pointerdown', function (event) {
			startDrag(event, 'launcher');
		});
		launcherEl.addEventListener('click', function () {
			if (Date.now() < suppressClickUntil) {
				return;
			}
			setOpen(!isOpen());
		});

		teaserEl.querySelector('.ttc-teaser-close').addEventListener('click', function (event) {
			event.stopPropagation();
			teaserDismissed = true;
			hideTeaser();
			stopNudges();
		});
		teaserEl.addEventListener('click', function () {
			setOpen(true);
		});

		headerEl.addEventListener('pointerdown', function (event) {
			startDrag(event, 'panel');
		});
		headerEl.addEventListener('dblclick', function (event) {
			if (event.target.closest('button, a')) {
				return;
			}
			forgetPosition();
		});
		window.addEventListener('pointermove', moveDrag, { passive: false });
		window.addEventListener('pointerup', endDrag);
		window.addEventListener('pointercancel', endDrag);
		window.addEventListener('blur', endDrag);
		window.addEventListener('resize', keepOnScreen);
		document.addEventListener('visibilitychange', function () {
			if (document.hidden || nudgeStopped || !root || isOpen()) {
				return;
			}
			var max = Number((config.nudge || {}).max) || 3;
			if (nudgeCount < max) {
				scheduleNudge(1200);
			}
		});

		root.querySelector('.ttc-close').addEventListener('click', function () {
			setOpen(false);
			launcherEl.focus();
		});

		root.querySelector('.ttc-clear').addEventListener('click', function () {
			clearConversation();
			inputEl.focus();
		});

		root.addEventListener('keydown', function (event) {
			if ('Escape' === event.key) {
				setOpen(false);
				launcherEl.focus();
				return;
			}

			if ('Tab' !== event.key || !isOpen()) {
				return;
			}

			var focusables = panel.querySelectorAll('button:not([disabled]), a[href], textarea:not([disabled])');
			if (!focusables.length) {
				return;
			}

			var first = focusables[0];
			var last = focusables[focusables.length - 1];

			if (event.shiftKey && document.activeElement === first) {
				event.preventDefault();
				last.focus();
			} else if (!event.shiftKey && document.activeElement === last) {
				event.preventDefault();
				first.focus();
			}
		});

		inputEl.addEventListener('keydown', function (event) {
			if ('Enter' === event.key && !event.shiftKey && !event.isComposing) {
				event.preventDefault();
				submit();
			}
		});
		inputEl.addEventListener('input', autoGrow);

		root.querySelector('.ttc-form').addEventListener('submit', function (event) {
			event.preventDefault();
			submit();
		});

		renderChips();
		restoreConversation();
	}

	function autoGrow() {
		inputEl.style.height = 'auto';
		inputEl.style.height = Math.min(inputEl.scrollHeight, 110) + 'px';
	}

	function restoreConversation() {
		var hasUser = false;

		history.forEach(function (message) {
			if ('user' === message.role) {
				hasUser = true;
			}
			appendMessage(message.role, message.content, message.at || 0);
		});

		if (!hasUser) {
			appendMessage('assistant', config.greeting, Date.now());
		}

		if (history.some(function (message) {
			return 'user' === message.role;
		})) {
			startersEl.hidden = true;
		}

		scrollToBottom();
	}

	function clearConversation() {
		history = [];
		lastPayload = null;
		try {
			window.sessionStorage.removeItem(config.storageKey);
		} catch (error) {
			/* ignore */
		}
		threadEl.innerHTML = '';
		hideTyping();
		startersEl.hidden = false;
		appendMessage('assistant', config.greeting, Date.now());
		scrollToBottom();
	}

	function renderChips() {
		chipsEl.innerHTML = '';
		(config.chips || []).forEach(function (label) {
			var chip = document.createElement('button');
			chip.type = 'button';
			chip.className = 'ttc-starter';
			chip.textContent = label;
			chip.addEventListener('click', function () {
				send(label);
			});
			chipsEl.appendChild(chip);
		});
	}

	function formatTime(value) {
		if (!value) {
			return '';
		}
		var date = new Date(value);
		if (isNaN(date.getTime())) {
			return '';
		}
		try {
			return date.toLocaleTimeString(undefined, { hour: '2-digit', minute: '2-digit' });
		} catch (error) {
			return '';
		}
	}

	function appendMessage(role, text, at) {
		var row = document.createElement('div');
		row.className = 'ttc-row ttc-row-' + role;

		var bubble = document.createElement('div');
		bubble.className = 'ttc-bubble';

		if ('assistant' === role) {
			var avatar = document.createElement('div');
			avatar.className = 'ttc-msg-avatar';
			avatar.innerHTML = markHtml();

			var body = document.createElement('div');
			body.className = 'ttc-msg-body';

			var meta = document.createElement('div');
			meta.className = 'ttc-meta';
			var time = formatTime(at);
			meta.textContent = config.strings.concierge + (time ? ' · ' + time : '');

			renderAssistantContent(bubble, text);

			body.appendChild(meta);
			body.appendChild(bubble);
			row.appendChild(avatar);
			row.appendChild(body);
		} else {
			bubble.textContent = text;
			row.appendChild(bubble);
		}

		threadEl.appendChild(row);

		return bubble;
	}

	function renderAssistantContent(bubble, text) {
		var last = 0;
		var match;

		LINK_TAG.lastIndex = 0;
		while ((match = LINK_TAG.exec(text)) !== null) {
			if (match.index > last) {
				appendText(bubble, text.slice(last, match.index));
			}
			appendCta(bubble, match[1], match[2] || 'Open page');
			last = match.index + match[0].length;
		}

		if (last < text.length) {
			appendText(bubble, text.slice(last));
		}
	}

	function appendText(bubble, raw) {
		var text = raw.replace(/^\s+|\s+$/g, '');
		if (!text) {
			return;
		}
		var block = document.createElement('div');
		block.className = 'ttc-text';
		block.textContent = text;
		bubble.appendChild(block);
	}

	function appendCta(bubble, url, label) {
		if (!url) {
			return;
		}

		var link = document.createElement('a');
		link.className = 'ttc-cta';
		link.href = url;
		link.rel = 'nofollow';
		link.textContent = label;
		bubble.appendChild(link);
	}

	function showTyping() {
		if (typingEl) {
			return;
		}
		typingEl = document.createElement('div');
		typingEl.className = 'ttc-row ttc-row-assistant ttc-typing';
		typingEl.innerHTML = '<div class="ttc-msg-avatar">' + markHtml() + '</div><div class="ttc-msg-body"><div class="ttc-bubble" aria-hidden="true"><span class="ttc-dot"></span><span class="ttc-dot"></span><span class="ttc-dot"></span></div><span class="ttc-sr">' + escapeHtml(config.strings.typing) + '</span></div>';
		threadEl.appendChild(typingEl);
		scrollToBottom();
	}

	function hideTyping() {
		if (typingEl && typingEl.parentNode) {
			typingEl.parentNode.removeChild(typingEl);
		}
		typingEl = null;
	}

	function scrollToBottom() {
		messagesEl.scrollTop = messagesEl.scrollHeight;
	}

	function setPending(value) {
		pending = value;
		sendEl.disabled = value;
		inputEl.disabled = value;
	}

	function submit() {
		send(inputEl.value);
	}

	function send(text) {
		var message = (text || '').replace(/^\s+|\s+$/g, '');
		if (!message || pending) {
			return;
		}

		message = message.slice(0, Number(config.maxChars) || 500);
		var at = Date.now();

		history.push({ role: 'user', content: message, at: at });
		appendMessage('user', message, at);
		startersEl.hidden = true;
		inputEl.value = '';
		autoGrow();
		saveHistory();
		scrollToBottom();

		requestReply();
	}

	function requestReply(retryPayload) {
		if (pending) {
			return;
		}

		setPending(true);
		showTyping();

		var payload = retryPayload || history.slice(-Number(config.maxHistory || 10)).map(function (message) {
			return { role: message.role, content: message.content };
		});
		lastPayload = payload;

		var headers = { 'Content-Type': 'application/json' };
		if (config.token) {
			headers['x-csync-token'] = config.token;
		}

		inflight = 'undefined' !== typeof AbortController ? new AbortController() : null;
		var timer = window.setTimeout(function () {
			if (inflight) {
				inflight.abort();
			}
		}, TIMEOUT_MS);

		var options = {
			method: 'POST',
			headers: headers,
			body: JSON.stringify({ messages: payload }),
			credentials: 'same-origin'
		};
		if (inflight) {
			options.signal = inflight.signal;
		}

		window.fetch(config.endpoint, options).then(function (response) {
			if (!response.ok) {
				throw new Error('HTTP ' + response.status);
			}
			return response.json();
		}).then(function (data) {
			window.clearTimeout(timer);
			inflight = null;
			hideTyping();
			setPending(false);

			if (!data || typeof data.reply !== 'string' || !data.reply) {
				showFailure(false);
				return;
			}

			lastPayload = null;
			var at = Date.now();
			var bubble = appendMessage('assistant', data.reply, at);
			appendFallbackLinks(bubble, data.links);

			history.push({ role: 'assistant', content: data.reply, at: at });
			saveHistory();
			scrollToBottom();
		}).catch(function (error) {
			window.clearTimeout(timer);
			inflight = null;
			hideTyping();
			setPending(false);
			showFailure(!!error && 'AbortError' === error.name);
			scrollToBottom();
		});
	}

	function showFailure(timedOut) {
		var bubble = appendMessage('assistant', timedOut ? config.strings.timeout : config.strings.error, Date.now());

		if (!lastPayload) {
			return;
		}

		var retry = document.createElement('button');
		retry.type = 'button';
		retry.className = 'ttc-retry';
		retry.textContent = config.strings.retry;
		retry.addEventListener('click', function () {
			retry.disabled = true;
			requestReply(lastPayload);
		});
		bubble.appendChild(retry);
	}

	function appendFallbackLinks(bubble, links) {
		if (!links || 'object' !== typeof links) {
			return;
		}
		var items = [
			{ key: 'messenger', label: config.strings.messenger },
			{ key: 'whatsapp', label: config.strings.whatsapp },
			{ key: 'email', label: config.strings.email }
		];
		var found = false;

		items.forEach(function (item) {
			if (!links[item.key]) {
				return;
			}
			var link = document.createElement('a');
			link.className = 'ttc-contact';
			link.href = links[item.key];
			if (0 !== link.href.indexOf('mailto:')) {
				link.target = '_blank';
				link.rel = 'noopener noreferrer';
			}
			link.textContent = item.label;
			bubble.appendChild(link);
			found = true;
		});

		if (found) {
			bubble.classList.add('ttc-has-links');
		}
	}

	function escapeHtml(value) {
		return String(value).replace(/[&<>"']/g, function (char) {
			return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[char];
		});
	}

	function escapeAttr(value) {
		return escapeHtml(value).replace(/`/g, '&#96;');
	}

	function init() {
		buildShell();

		var open = false;
		try {
			open = window.sessionStorage.getItem(config.openKey) === '1';
		} catch (error) {
			/* ignore */
		}

		if (open) {
			setOpen(true);
			return;
		}

		var launcherPosition = loadLauncherPosition();
		if (launcherPosition) {
			positionTo(launcherPosition.left, launcherPosition.top, launcherEl.offsetWidth, launcherEl);
		}

		nudgeCount = parseInt(readSession(nudgeKey), 10) || 0;
		teaserDismissed = '1' === readSession(teaserKey);
		startNudges();
	}

	if (document.readyState === 'loading') {
		document.addEventListener('DOMContentLoaded', init);
	} else {
		init();
	}
})();
