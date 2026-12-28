/*!
 * SPDX-License-Identifier: GPL-3.0-or-later
 * Copyright 2026 The moOde audio player project / Tim Curtis
*/

//
// Headbox control panel, hosted in an iframe in either:
// - the overlay: #headbox-overlay in footer.php, on top of the WebUI and the config pages
// - the popout window: headbox.php
// This file is loaded by both. It can't use the other moOde scripts at load time because headbox.php doesn't
// have them.
//
var Headbox = (function() { 'use strict';
	const PORT = 9090;
	const POPOUT_NAME = 'headboxWindow';
	// Size of the popout window, also sets the aspect ratio of the overlay
	const DEFAULT_W = 1357;
	const DEFAULT_H = 388;
	// The overlay uses the available space up to this width, with a margin when there is room for it
	const OVERLAY_MAX_W = 1800;
	const OVERLAY_MARGIN = 16;
	// Headbox scales itself down to this size. Below it the iframe is scaled.
	const MIN_W = 1152;
	const MIN_H = 330;
	const HEADER_H = 36; // Same as .headbox-header in panels.css
	const PROBE_TIMEOUT = 4000;
	const POPOUT_CHECK_INTERVAL = 1000;

	var popout = null;
	var popoutTimer = null;
	var probeId = 0;

	function url() {
		// Same host name as the WebUI, this is localhost on the local display
		return 'http://' + window.location.hostname + ':' + PORT + '/';
	}

	// The part of the page that is available for the panel
	function availableSize(panel) {
		var height = window.innerHeight;
		if (panel.id == 'headbox-overlay') {
			// Keep the Playbar usable
			var footer = document.getElementById('panel-footer');
			if (footer && getComputedStyle(footer).display != 'none') {
				height -= footer.offsetHeight;
			}
		}
		return {width: window.innerWidth, height: height};
	}

	function layout(panel) {
		var isOverlay = panel.id == 'headbox-overlay';
		var avail = availableSize(panel);
		var maxWidth = avail.width;
		if (isOverlay) {
			maxWidth -= Math.min(2 * OVERLAY_MARGIN, Math.max(0, avail.width - MIN_W));
			maxWidth = Math.min(maxWidth, OVERLAY_MAX_W);
		}
		var ratio = Math.min(maxWidth / DEFAULT_W, (avail.height - HEADER_H) / DEFAULT_H);
		var width = Math.max(1, Math.floor(DEFAULT_W * ratio));
		var height = Math.max(1, Math.floor(DEFAULT_H * ratio));
		var scale = Math.min(width / MIN_W, height / MIN_H, 1);

		var body = panel.querySelector('.headbox-body');
		body.style.width = width + 'px';
		body.style.height = height + 'px';
		if (isOverlay) {
			panel.style.width = width + 'px';
			panel.style.left = Math.floor((avail.width - width) / 2) + 'px';
			panel.style.top = Math.max(0, Math.floor((avail.height - height - HEADER_H) / 2)) + 'px';
		}

		var frame = panel.querySelector('iframe');
		if (frame) {
			frame.style.width = Math.ceil(width / scale) + 'px';
			frame.style.height = Math.ceil(height / scale) + 'px';
			frame.style.transform = scale < 1 ? 'scale(' + scale + ')' : '';
		}
	}

	function unload(panel) {
		probeId++; // Ignore the result of a pending probe
		var frame = panel.querySelector('iframe');
		if (frame) {
			frame.remove();
		}
	}

	function showMessage(panel, text, retry) {
		panel.querySelector('.headbox-msg span').textContent = text;
		panel.querySelector('.headbox-retry').style.display = retry ? '' : 'none';
		panel.querySelector('.headbox-msg').style.display = text ? '' : 'none';
	}

	// An iframe doesn't report a failed load, so check first if Headbox responds
	function load(panel) {
		unload(panel);
		showMessage(panel, 'Loading...', false);
		layout(panel);

		var id = probeId;
		var abort = new AbortController();
		var timer = setTimeout(function() {abort.abort();}, PROBE_TIMEOUT);
		fetch(url(), {mode: 'no-cors', cache: 'no-store', signal: abort.signal}).then(function() {
			clearTimeout(timer);
			if (id != probeId) {
				return;
			}
			// The logo comes from Headbox itself, so it's only shown when Headbox responds
			var logo = panel.querySelector('.headbox-logo');
			logo.src = url() + 'logo.svg';
			logo.style.display = '';
			var frame = document.createElement('iframe');
			frame.title = 'Headbox';
			// Headbox always fits, see layout(). But it overflows until it has scaled itself and then the scrollbars
			// can stay, because they take the space it needs. A larger iframe doesn't help, Headbox grows with it.
			frame.scrolling = 'no';
			frame.src = url();
			panel.querySelector('.headbox-body').appendChild(frame);
			showMessage(panel, '', false);
			layout(panel);
		}).catch(function() {
			clearTimeout(timer);
			if (id == probeId) {
				showMessage(panel, 'Headbox is not running', true);
			}
		});
	}

	function init(panel) {
		panel.querySelector('.headbox-retry').addEventListener('click', function() {
			load(panel);
		});
		window.addEventListener('resize', function() {
			if (panel.style.display != 'none') {
				layout(panel);
			}
		});
	}

	//
	// Overlay
	//

	function overlay() {
		return document.getElementById('headbox-overlay');
	}

	function isOverlayOpen() {
		var panel = overlay();
		return panel !== null && panel.style.display != 'none';
	}

	function isPopoutOpen() {
		return popout !== null && !popout.closed;
	}

	// CoverView is suppressed while Headbox is open. Restart its timeout when Headbox is closed.
	function resetScreenSaver() {
		if (SESSION.json['scnsaver_timeout'] != 'Never') {
			$.post('command/playback.php?cmd=reset_screen_saver');
		}
	}

	function open() {
		if (isPopoutOpen()) {
			popout.focus();
		} else if (window.location.protocol == 'https:') {
			// The browser blocks an http iframe in an https page
			attach(window.open(url(), POPOUT_NAME, popoutFeatures(0)));
		} else if (!isOverlayOpen()) {
			var panel = overlay();
			// The local display has no window controls and only shows one window
			var isLocalDisplay = GLOBAL.chromium || window.location.hostname == 'localhost';
			panel.querySelector('.headbox-popout').style.display = isLocalDisplay ? 'none' : '';
			panel.style.display = '';
			load(panel);
		}
	}

	function close() {
		if (isOverlayOpen()) {
			var panel = overlay();
			panel.style.display = 'none';
			unload(panel);
			resetScreenSaver();
		}
	}

	function popoutFeatures(headerHeight) {
		return 'popup=yes,width=' + DEFAULT_W + ',height=' + (DEFAULT_H + headerHeight) + ',top=100';
	}

	function openPopout() {
		var win = window.open('headbox.php', POPOUT_NAME, popoutFeatures(HEADER_H));
		if (win) { // Keep the overlay when the browser blocks the popout
			attach(win);
			close();
		}
	}

	// Also called by the popout itself, so that a page which is loaded later knows about it
	function attach(win) {
		if (!win || win === popout) {
			return;
		}
		popout = win;
		clearInterval(popoutTimer);
		popoutTimer = setInterval(function() {
			if (!isPopoutOpen()) {
				clearInterval(popoutTimer);
				popout = null;
				resetScreenSaver();
			}
		}, POPOUT_CHECK_INTERVAL);
	}

	function initOverlay() {
		var panel = overlay();
		if (panel) {
			init(panel);
			panel.querySelector('.headbox-close').addEventListener('click', close);
			panel.querySelector('.headbox-popout').addEventListener('click', openPopout);
		}
	}

	//
	// Popout window
	//

	function backToMoode() {
		if (window.opener && !window.opener.closed) {
			window.opener.focus();
			window.close();
		}
		// Still here: the WebUI was closed or the browser refused to close this window
		setTimeout(function() {
			window.location.href = '/index.php';
		}, 300);
	}

	function initPopout() {
		var panel = document.getElementById('headbox-window');
		init(panel);
		panel.querySelector('.headbox-close').addEventListener('click', backToMoode);
		load(panel);

		// The WebUI forgets this window when it goes to another page or is reloaded
		function announce() {
			try {
				if (window.opener && window.opener.Headbox) {
					window.opener.Headbox.attach(window);
				}
			} catch (e) {
				// The opener went to another site
			}
		}
		announce();
		setInterval(announce, POPOUT_CHECK_INTERVAL);
	}

	document.addEventListener('DOMContentLoaded', function() {
		document.getElementById('headbox-window') ? initPopout() : initOverlay();
	});

	return {
		open: open,
		close: close,
		attach: attach,
		isOpen: function() {return isOverlayOpen() || isPopoutOpen();}
	};
})();
