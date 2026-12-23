/*!
 * SPDX-License-Identifier: GPL-3.0-or-later
 * Copyright 2014 The moOde audio player project / Tim Curtis
 * Copyright 2013 The tsunamp player ui / Andrea Coiutti & Simone De Gregori
*/

jQuery(document).ready(function($){ 'use strict';
    // Call $.pnotify if created by backend
    if( window.ui_notify != undefined ) {
        ui_notify();
    }

    GLOBAL.scriptSection = 'configs';

	$('#config-tabs').css('display', 'flex');
	$('#panel-header').css('margin-top', '.5em');
	$('#panel-footer').css('display', 'none');
	$('#menu-settings').css('top', 'calc(env(safe-area-inset-top))');
    $('.dropdown-menu > li > a').css('color', 'var(--config-text-color)');

    // For ultra-wide screens
    if ($('.container').css('margin-right') != '0px') {
        $('#panel-header').css('margin-right', '25vw');
        $('#panel-header').css('margin-left', '25vw');
    }

	// Compensate for Android popup kbd changing the viewport, also for notch phones
	$("meta[name=viewport]").attr("content", "height=" + $(window).height() + ", width=" + $(window).width() + ", initial-scale=1.0, maximum-scale=1.0, viewport-fit=cover");
	// Store device pixel ratio
    $.post('command/cfg-table.php?cmd=upd_cfg_system', {'library_pixelratio': window.devicePixelRatio});

	// Load current cfg
    $.getJSON('command/cfg-table.php?cmd=get_cfg_tables_no_radio', function(data) {
    	SESSION.json = data['cfg_system'];
    	THEME.json = data['cfg_theme'];
        NETWORK.json = data['cfg_network'];
        SSID.json = data['cfg_ssid'];

        $('#config-back, #config-home').show();
    	UI.mobile = $(window).width() < 480 ? true : false; /* mobile-ish */
    	setFontSize();

    	var tempOp = themeOp;
    	if (themeOp == 0.74902) {tempOp = 0.1};

    	// Set theme
    	themeColor = str2hex(THEME.json[SESSION.json['themename']]['tx_color']);
    	themeBack = 'rgba(' + THEME.json[SESSION.json['themename']]['bg_color'] + ',' + SESSION.json['alphablend'] +')';
    	themeMcolor = str2hex(THEME.json[SESSION.json['themename']]['tx_color']);
    	tempcolor = splitColor($('.dropdown-menu').css('background-color'));
    	themeOp = tempcolor[3];
    	themeMback = 'rgba(' + THEME.json[SESSION.json['themename']]['bg_color'] + ',' + themeOp +')';
    	accentColor = themeToColors(SESSION.json['accent_color']);
    	document.body.style.setProperty('--themetext', themeMcolor);
    	var radio1 = "data:image/svg+xml;utf8,<svg xmlns='http://www.w3.org/2000/svg' width='30' height='30'><circle fill='%23" + accentColor.substr(1) + "' cx='14' cy='14.5' r='11.5'/></svg>";
    	var test = getCSSRule('.toggle .toggle-radio');
    	test.style.backgroundImage='url("' + radio1 + '")';

        $('.modal-footer .btn').css('background-color', 'rgba(128,128,128,.35)');

    	if ($('.lib-config').length) {
    		$('#lib-config-btn').addClass('active');
    	}
    	else if ($('.snd-config').length) {
    		$('#snd-config-btn').addClass('active');
    	}
    	else if ($('.net-config').length) {
    		$('#net-config-btn').addClass('active');
    	}
    	else if ($('.sys-config').length) {
    		$('#sys-config-btn').addClass('active');
    	}
        else if ($('.ren-config').length) {
    		$('#ren-config-btn').addClass('active');
    	}
        else if ($('.per-config').length) {
    		$('#per-config-btn').addClass('active');
    	}

        // Setup pines notify
        $.pnotify.defaults.history = false;

    	// Connect to server engines
        engineMpdLite();
        engineCmd();

        // Busy spinner for Thumbcache update/re-gen initiated
        if (GLOBAL.thmUpdInitiated == true) {
            $('.busy-spinner').show();
        }

        // On-screen keyboard
        if (GLOBAL.chromium && SESSION.json['on_screen_kbd'] == 'On') {
             initializeOSK(SESSION.json['keyboard']);
        }

        // First boot check for userid
        if (SESSION.json['user_id'] == NO_USERID_DEFINED) {
            notify(NOTIFY_TITLE_ERROR, 'userid_error', NOTIFY_MSG_NO_USERID, NOTIFY_DURATION_INFINITE);
        }
});
	//
	// EVENT HANDLERS
	//

	// Back button on header
	$('#config-back a').click(function() {
        // When returning to panels hide the config tabs
		if ($(this).attr('href') == '/index.php') {
			$('#config-tabs').hide();
		}
	});

	// Display spinner when form submitted
	$('.btn-submit').click(function() {
		$('.busy-spinner').show();
	});

    // Dim disabled toggle controls
    $('input[type=radio]:disabled').each (function() {
        $('.' + $(this).attr('id').slice(0, -2)).css('opacity', '.5');
    });

	// EQ configs
	$('#eqp-curve-name').change(function() {
		//console.log('http://' + location.host + 'eqp-config.php?curve=' + $(this).val());
		location.assign('http://' + location.host + location.pathname +'?curve=' + $(this).val());
	});
	$('#eqg-curve-name').change(function() {
		//console.log('http://' + location.host + 'eqg-config.php?curve=' + $(this).val());
		location.assign('http://' + location.host + '/eqg-config.php?curve=' + $(this).val());
	});
    $('#master-gain-up, #master-gain-dn').on('mousedown mouseup click', function(e) {
        //e.stopPropagation();
        e.preventDefault();

    	if (e.type == 'mousedown') {
    		var selector = $(this).attr('id');
    	    eqGainUpdInterval = setInterval(function() {
    			updEqpMasterGainSlider(selector);
    	    },50); // ms
    	}
    	else if (e.type == 'mouseup') {
    		clearInterval(eqGainUpdInterval);
    	}
    	else if (e.type == 'click') {
    		updEqpMasterGainSlider($(this).attr('id'));
    	}
    });
    $('#new-curvename').on('shown.bs.modal', function() {
        setTimeout(function() {
            $('#new-curvename-input').focus();
        }, DEFAULT_TIMEOUT);
	});

	// Network config
    // Ethernet
	if ($('#eth0method').length && $('#eth0method').val() == 'static') {
		$('#eth0-static-section').show();
	}
	if ($('#wlan0method').length && $('#wlan0method').val() == 'static') {
		$('#wlan0-static-section').show();
	}
	$('#eth0method').change(function() {
		if ($(this).val() == 'static') {
			$('#eth0-static-section').show();
		} else {
			$('#eth0-static-section').hide();
		}
	});
    // Wireless
	$('#wlan0method').change(function() {
		if ($(this).val() == 'static') {
			if ($('#wlan0ssid').val() == 'None' || $('#wlan0ssid').val() == 'Activate Hotspot') {
                notify(NOTIFY_TITLE_ALERT, 'dhcp_required');
                $('#wlan0method').val('dhcp').change();
			} else {
                $('#wlan0-static-section').show();
			}
		} else {
            $('#wlan0-static-section').hide();
        }
	});
	$('#manual-ssid').on('shown.bs.modal', function() {
        setTimeout(function() {
            $('#wlan0otherssid').focus();
        }, DEFAULT_TIMEOUT);
	});
	$('#wlan0ssid').change(function() {
        var ssid = $('#wlan0ssid').val();
        if (typeof(SSID.json[ssid]) != 'undefined') {
            // Set to configured values
            $('#wlan0method').val(SSID.json[ssid]['method']).change();
            $('#wlan0ipaddr').val(SSID.json[ssid]['ipaddr']);
            $('#wlan0netmask').val(SSID.json[ssid]['netmask']);
            $('#wlan0gateway').val(SSID.json[ssid]['gateway']);
            $('#wlan0pridns').val(SSID.json[ssid]['pridns']);
            $('#wlan0secdns').val(SSID.json[ssid]['secdns']);
            $('#wlan0security').val(SSID.json[ssid]['security']).change();
        } else {
            $('#wlan0security').val('wpa-psk').change();
        }
	});
    $('#wlan0security').change(function() {
        if ($('#wlan0security').val() == 'wpa-psk') {
            var ssid = $('#wlan0ssid').val();
            if (typeof(SSID.json[ssid]) != 'undefined') {
                $('#wlan0pwd').val('').attr('placeholder', SSID.json[ssid]['security'] == 'wpa-psk' && SSID.json[ssid]['psk'] ? '••••••••••••••••' : '');
            } else {
                $('#wlan0method').val('dhcp').change();
                $('#wlan0pwd').val('').attr('placeholder', '');
            }
            $('#wpa3-sae-msg').css('display', 'none');
        } else if ($('#wlan0security').val() == 'sae') {
            var ssid = $('#wlan0ssid').val();
            var saeKeySet = typeof(SSID.json[ssid]) != 'undefined' && SSID.json[ssid]['security'] == 'sae' && SSID.json[ssid]['saepwd'];
            $('#wlan0method').val('dhcp').change();
            $('#wlan0pwd').val('').attr('placeholder', saeKeySet ? '••••••••••••••••' : '');
            $('#wpa3-sae-msg').css('display', saeKeySet ? 'none' : 'block');
		} else if ($('#wlan0security').val() == 'none') {
            $('#wlan0method').val('dhcp').change();
            $('#wlan0pwd').val('').attr('placeholder', '');
            $('#wpa3-sae-msg').css('display', 'none');
        }
    });
    // Hotspot
    $('#apdssid').on('input', function() {
        if ($('#apdssid').val() == NETWORK.json['apd0']['wlanssid']) {
            $('#apdpwd').val('').attr('placeholder', NETWORK.json['apd0']['wlanpsk'] ? '••••••••••••••••' : '');
        } else {
            $('#apdpwd').val('').attr('placeholder', '');
        }
	});

    // Show/hide password plaintext (the eye icon)
    $('.show-hide-password').click(function(e) {
        var password_field = document.getElementById($(this).data('id'));
        if ($('#' + $(this).data('id')).val() != '') {
            password_field.type == 'password' ? password_field.type = 'text' : password_field.type = 'password';
        }
    });

	// Music source protocols
	if ($('#type').length) {
		$('#mounttype').val($('#type').val()); // Hidden input on manual server entry
	}
	$('#type').change(function() {
		$('#mounttype').val($(this).val()); // Hidden input on manual server entry
		if ($(this).val() == 'cifs') {
			$('#userid-password').show();
			//$('#scan-btn').show();
			$('#edit-server').show();
			$('#advanced-options').show();
            $('#rw-size').show();
            $('#options').val('ro,noserverino,dir_mode=0777,file_mode=0777');
            //$('#info-mount-flags').html('vers=2.0 or 3.0 may be needed and/or sec=ntlm/ntlmssp removed depending on what the NAS requires.');
		}
		else if ($(this).val() == LIB_MOUNT_TYPE_NFS) {
			$('#userid-password').hide();
			//$('#scan-btn').hide();
			$('#edit-server').show();
			$('#advanced-options').show();
            $('#rw-size').hide();
            $('#options').val('soft,timeo=10,retrans=1,ro,nolock');
            //$('#info-mount-flags').html('vers=1.0 or higher may be needed depending on what the NAS requires.');
		}
	});

	// NAS config pre-load manual server entry
	$('#manual-server').on('shown.bs.modal', function() {
        setTimeout(function() {
            $('#manualserver').focus();
        }, DEFAULT_TIMEOUT);
	});
	$('#editserver').click(function(e) {
		$('#manualserver').val($('#address').val().trim());
	});

	// Display MPD db regen status
	$('#view-dbregen-status').click(function(e) {
		$.getJSON('command/music-library.php?cmd=get_dbregen_count', function(count) {
			$('#dbregen-status').html('Files processed: ' + count);
		});
	});

	// Display MPD db analyze status
	$('#view-dbanalyze-status').click(function(e) {
		$.getJSON('command/music-library.php?cmd=get_dbanalyze_count', function(results) {
			var msg = String(results).includes('Artists') ?
				results :
				'Files processed: ' + results;
			$('#dbanalyze-status').html(msg);
		});
	});

	// View thumbnail cache generation status
    $('#view-thmcache-status').click(function(e) {
        $.getJSON('command/music-library.php?cmd=thumcache_status', function(data) {
            $('#thmcache-status').html(data);
        });
	});

    // MPD config show/hide Selective resample
    $('#sox-enabled, #sox-sample-rate').change(function() {
        if ($('#sox-enabled').val() == 'Yes' && $('#sox-sample-rate').val() != '*') {
            $('#selective-resample').show();
        }
        else {
            $('#selective-resample').hide();
        }
	});
    // MPD config show Selective resample field on page load/reload
	if ($('#sox-enabled').length && $('#sox-enabled').val() == 'Yes' && $('#sox-sample-rate').val() != '*') {
		$('#selective-resample').show();
	}
    // MPD config show/hide SoX custom recipe fields
    $('#sox-quality').change(function() {
        if ($('#sox-quality').val() == 'custom') {
            $('#sox-custom-recipe').show();
        }
        else {
            $('#sox-custom-recipe').hide();
        }
	});
    // MPD config show SoX custom recipe fields on page load/reload
	if ($('#sox-quality').length && $('#sox-quality').val() == 'custom') {
		$('#sox-custom-recipe').show();
	}

    // Sysinfo notification
    $('#sysinfo-menu-item').click(function(e) {
        notify(NOTIFY_TITLE_INFO, 'gathering_info', NOTIFY_DURATION_SHORT);
    });

    // Multiroom adv options show/hide
    $('#multiroom-tx-adv-options-label').click(function(e) {
        $('#multiroom-tx-adv-options').toggleClass('hide');
        var labelText = $('#multiroom-tx-adv-options-label').html() == 'Show' ? 'Hide' : 'Show'
        $('#multiroom-tx-adv-options-label').html(labelText);
        $.post('command/multiroom.php?cmd=tx_adv_toggle', {'adv_toggle': labelText});
    });
    $('#multiroom-rx-adv-options-label').click(function(e) {
        $('#multiroom-rx-adv-options').toggleClass('hide');
        var labelText = $('#multiroom-rx-adv-options-label').html() == 'Show' ? 'Hide' : 'Show'
        $('#multiroom-rx-adv-options-label').html(labelText);
        $.post('command/multiroom.php?cmd=rx_adv_toggle', {'adv_toggle': labelText});
    });

    // Button "Create Backup"
    // This global is used to prevent the "Reconnect" screen from being displayed while a backup zip is being created/downloaded
    // NOTE: This global is tested and reset to false in playerlib.js function renderReconnect()
    $('#backup-create').click(function(e) {
        GLOBAL.backupCreate = true;
    });

    // CamillaDSP 2 config description
    $('#cdsp-mode').change(function(e) {
        var selectedConfig = $('#cdsp-mode :selected').text();
        $.getJSON('command/camilla.php?cmd=cdsp_get_config_desc&selected_config=' + selectedConfig, function(data) {
            $('#cdsp-config-description').text(data);
        });
        $('#cdsp-quickconv').toggleClass('hide', $('#cdsp-mode').val() != '__quick_convolution__.yml');
    });
    // CamillaDSP file tables: pass the row's file to the modal
    $('.cdsp-modal-btn').click(function(e) {
        var modal = $(this).attr('href');
        $(modal + ' .cdsp-modal-file').val($(this).attr('data-file'));
        $(modal + ' .cdsp-modal-file-txt').text($(this).attr('data-file'));
    });

    // Format NVMe drive screen
    $('#btn-format-nvme-drive').click(function(e) {
        var parts = $('#nvme-drive').val().split(',');
        $('#modal-nvme-drive-txt').text(parts[0]);
        $('#modal-nvme-drive').val($('#nvme-drive').val());
        $('#modal-nvme-drive-label').val($('#nvme-drive-label').val());
    });
    // Format NVMe drive submit (close modal)
    $('#btn-format-nvme-drive-submit').click(function(e) {
        $('#format-nvme-drive-modal').modal('toggle');
    });

    // Downgrade chromium submit (close modal)
    $('#btn-downgrade-chromium-submit').click(function(e) {
        $('#downgrade-chromium-modal').modal('toggle');
    });

    // Clear secret field submit (close modal)
    $('.btn-clear-secret').click(function(e) {
        $(this).closest('.modal').modal('toggle');
    });

	// Peppy Config
    $('#meter-folder').change(function(e) {
        var selectedFolder = $('#meter-folder :selected').text();
        $.getJSON('command/peripheral.php?cmd=get_peppy_meter_list&selected_folder=' + selectedFolder, function(data) {
            $('#meter-list').text(data);
			$('#meter-name').val('random');
        });
    });
	$('#spectrum-folder').change(function(e) {
        var selectedFolder = $('#spectrum-folder :selected').text();
        $.getJSON('command/peripheral.php?cmd=get_peppy_spectrum_list&selected_folder=' + selectedFolder, function(data) {
            $('#spectrum-list').text(data);
			$('#spectrum-name').val('random');
        });
    });

    // Spotify Connect
    if ($('#zeroconf').length && $('#zeroconf').val() == 'manual') {
        $('#zeroconf-manual-section').show();
    }
    $('#zeroconf').change(function() {
        if ($(this).val() == 'manual') {
            $('#zeroconf-manual-section').show();
        } else {
            $('#zeroconf-manual-section').hide();
        }
    });

	// Open Headbox control panel
	$('#icon-headbox-open').hide();
	$('#btn-headbox-open').click(function(e) {
		if (GLOBAL.headboxWindow === null || GLOBAL.headboxWindow.closed) {
			console.log('open');
			GLOBAL.headboxWindow = window.open(
				'http://' + SESSION.json['ipaddress'] + ':9090',
				'headboxWindow',
				'popup=yes,width=' + HEADBOX_DEFAULT_W + ',height=' + HEADBOX_DEFAULT_H + ',top=100'
			);
		} else {
			console.log('focus');
			GLOBAL.headboxWindow.focus();
		}
	});

	// Info button (i) show/hide toggle
    $('.config-info-toggle').click(function(e) {
		var spanId = '#' + $(this).data('cmd');
		if ($(spanId).css('display') == 'none') {
			$(spanId).css('display', 'block');
		} else {
			$(spanId).css('display', 'none');
		}
    });
	// Equalizer page
	if ($('#eq-editor').length) {
		var eqSaved = JSON.parse($('#eq-form .eq-curve-settings').val());
		var eqDraft = JSON.parse(JSON.stringify(eqSaved));
		// Saved band behind each draft band (-1 for an added band), for Reset band
		var eqOrigin = eqSaved.bands.map(function(band, i) { return i; });
		var eqSel = 0;
		var eqLive = $('#eq-editor').data('live') == 1;
		var eqCurveId = $('#eq-editor').data('curve-id');
		var eqTimer = null;
		var eqDirty = false;
		var EQ_FS = 48000;

		// Biquad coefficients as CamillaDSP computes them (src/filters/biquad.rs, biquadcombo.rs)
		var eqBiquads = function(band) {
			var A = Math.pow(10, band.gain / 40), w = 2 * Math.PI * band.freq / EQ_FS;
			var sn = Math.sin(w), cs = Math.cos(w), tn = Math.tan(w / 2), beta, alpha;
			switch (band.type) {
				case 'Tilt':
					return eqBiquads({type: 'Lowshelf', freq: 110, q: 0.35, gain: -band.gain / 2}).concat(
						eqBiquads({type: 'Highshelf', freq: 3500, q: 0.35, gain: band.gain / 2}));
				case 'Lowshelf':
					beta = sn * Math.sqrt(A) / band.q;
					return [[A * ((A + 1) - (A - 1) * cs + beta), 2 * A * ((A - 1) - (A + 1) * cs), A * ((A + 1) - (A - 1) * cs - beta),
						(A + 1) + (A - 1) * cs + beta, -2 * ((A - 1) + (A + 1) * cs), (A + 1) + (A - 1) * cs - beta]];
				case 'Highshelf':
					beta = sn * Math.sqrt(A) / band.q;
					return [[A * ((A + 1) + (A - 1) * cs + beta), -2 * A * ((A - 1) + (A + 1) * cs), A * ((A + 1) + (A - 1) * cs - beta),
						(A + 1) - (A - 1) * cs + beta, 2 * ((A - 1) - (A + 1) * cs), (A + 1) - (A - 1) * cs - beta]];
				case 'LowshelfFO':
					return [[A * A * tn + A, A * A * tn - A, 0, tn + A, tn - A, 0]];
				case 'HighshelfFO':
					return [[A * tn + A * A, A * tn - A * A, 0, A * tn + 1, A * tn - 1, 0]];
				default: // Peaking
					alpha = sn / (2 * band.q);
					return [[1 + alpha * A, -2 * cs, 1 - alpha * A, 1 + alpha / A, -2 * cs, 1 - alpha / A]];
			}
		};
		// Magnitude in dB of a list of bands at frequency f
		var eqResponse = function(bands, f) {
			var w = 2 * Math.PI * f / EQ_FS, c1 = Math.cos(w), s1 = Math.sin(w), c2 = Math.cos(2 * w), s2 = Math.sin(2 * w), db = 0;
			bands.forEach(function(band) {
				eqBiquads(band).forEach(function(k) {
					var nr = k[0] + k[1] * c1 + k[2] * c2, ni = -k[1] * s1 - k[2] * s2;
					var dr = k[3] + k[4] * c1 + k[5] * c2, di = -k[4] * s1 - k[5] * s2;
					db += 10 * Math.log10((nr * nr + ni * ni) / (dr * dr + di * di));
				});
			});
			return db;
		};
		var eqFreqs = [];
		for (var i = 0; i <= 200; i++) {
			eqFreqs.push(20 * Math.pow(1000, i / 200));
		}

		var EQ_RANGE = 24;
		// Gain range of a fader: bands +-24 dB, output -48 to +24 dB
		var eqLimits = function(key) {
			return key === 'output' ? [-48, 24] : [-EQ_RANGE, EQ_RANGE];
		};
		var eqPos = function(key, gain) {
			var lim = eqLimits(key);
			return (gain - lim[0]) / (lim[1] - lim[0]);
		};
		var eqPlot = function() {
			var W = Math.max(300, Math.round($('#eq-plot').width())), H = Math.round($('#eq-plot').height()) || 160;
			var L = 32, R = 6, T = 8, B = 18, total = [], max = -99, min = 99;
			eqFreqs.forEach(function(f) {
				var db = eqResponse(eqDraft.bands, f) + eqDraft.gain;
				max = Math.max(max, db);
				min = Math.min(min, db);
				total.push(db);
			});
			// Symmetric scale, +-24 dB at least, widened by 6 dB steps to show the whole curve
			var range = Math.max(EQ_RANGE, Math.ceil(Math.max(max, -min) / 6) * 6), step = 6;
			var x = function(f) { return L + (W - L - R) * Math.log(f / 20) / Math.log(1000); };
			var y = function(db) { return T + (H - T - B) * (range - db) / (2 * range); };
			var svg = '';
			[20, 50, 100, 200, 500, 1000, 2000, 5000, 10000, 20000].forEach(function(f) {
				svg += '<line class="eq-grid" x1="' + x(f) + '" y1="' + T + '" x2="' + x(f) + '" y2="' + (H - B) + '"/>';
				if (f > 20 && f < 20000) {
					svg += '<text class="eq-grid-label" x="' + x(f) + '" y="' + (H - 5) + '" text-anchor="middle">' + (f < 1000 ? f : f / 1000 + 'k') + '</text>';
				}
			});
			for (var db = -range; db <= range; db += step) {
				svg += '<line class="' + (db == 0 ? 'eq-zero' : 'eq-grid') + '" x1="' + L + '" y1="' + y(db) + '" x2="' + (W - R) + '" y2="' + y(db) + '"/>';
				if (db % 12 == 0) {
					svg += '<text class="eq-grid-label" x="' + (L - 4) + '" y="' + (y(db) + 3) + '" text-anchor="end">' + (db > 0 ? '+' : '') + db + '</text>';
				}
			}
			svg += '<text class="eq-grid-label" x="' + (L + 4) + '" y="' + (T + 12) + '">dB</text>';
			svg += '<polyline class="eq-curve" points="' + total.map(function(db, i) {
				return x(eqFreqs[i]).toFixed(1) + ',' + y(db).toFixed(1);
			}).join(' ') + '"/>';
			var band = eqDraft.bands[eqSel];
			if (band) {
				var fx = band.type == 'Tilt' ? 620 : band.freq;
				svg += '<circle class="eq-dot" cx="' + x(fx) + '" cy="' + y(eqResponse(eqDraft.bands, fx) + eqDraft.gain) + '" r="4"/>';
			}
			// Highest level of the curve (bands + output gain): above 0 dB a full-scale signal at that frequency clips
			var clip = max > 0.05;
			if (eqLive) {
				svg += '<text class="eq-max' + (clip ? ' eq-clip' : '') + '" x="' + (W - R - 4) + '" y="' + (T + 12) + '" text-anchor="end">Max ' +
					(max > 0 ? '+' : '') + max.toFixed(1) + ' dB</text>';
			}
			$('#eq-plot').attr('viewBox', '0 0 ' + W + ' ' + H).html(svg);
			var suggested = Math.max(-48, Math.round((eqDraft.gain - Math.ceil(max * 10) / 10) * 10) / 10);
			$('.eq-out-suggest').toggleClass('hide', !clip);
			$('#btn-eq-use-gain').data('gain', suggested).text('Apply ' + suggested.toFixed(1) + ' dB');
		};

		var eqFreqLabel = function(band) {
			return band.type == 'Tilt' ? 'Tilt' : (band.freq >= 1000 ? +(band.freq / 1000).toFixed(1) + 'k' : Math.round(band.freq));
		};
		var eqFaderHtml = function(key, gain, label, cls, aria) {
			var lim = eqLimits(key);
			return '<div class="eq-fader eq-slider' + cls + '" data-band="' + key + '">' +
				'<div class="eq-fader-value">' + gain.toFixed(1) + '</div>' +
				'<div class="eq-fader-track" role="slider" tabindex="0" aria-label="' + aria + '" aria-valuemin="' + lim[0] + '" aria-valuemax="' + lim[1] +
				'" aria-valuenow="' + gain + '" style="--zero:' + eqPos(key, 0) + '">' +
				'<div class="eq-fader-thumb" style="--pos:' + eqPos(key, gain) + '"></div></div>' +
				'<div class="eq-fader-freq">' + label + '</div></div>';
		};
		var eqFaders = function() {
			var html = '';
			eqDraft.bands.forEach(function(band, i) {
				html += eqFaderHtml(i, band.gain, eqFreqLabel(band), i == eqSel ? ' eq-fader-selected' : '', 'Band ' + (i + 1) + ' gain');
			});
			html += eqFaderHtml('output', eqDraft.gain, 'Out', ' eq-fader-output', 'Output gain');
			$('#eq-faders').html(html);
		};
		// Editor of the selected fader: a band, or the output gain
		var eqEditor = function() {
			var out = eqSel === 'output', band = out ? undefined : eqDraft.bands[eqSel];
			$('.eq-band-only, #btn-eq-reset-band, #btn-eq-remove-band').toggleClass('hide', !band);
			$('.eq-out-only').toggleClass('hide', !out);
			$('.eq-band-actions').toggleClass('hide', out);
			$('#btn-eq-add-band').prop('disabled', eqDraft.bands.length >= 32);
			if (out) {
				$('#eq-out-gain').val(eqDraft.gain);
			}
			if (band) {
				$('#eq-band-number').text(eqSel + 1);
				$('#eq-band-type').val(band.type);
				if ($.fn.selectpicker) {
					$('#eq-band-type').selectpicker('render');
				}
				$('#eq-band-freq').val(band.freq);
				$('#eq-band-q').val(band.q);
				$('#eq-band-gain').val(band.gain);
				$('#eq-band-editor .eq-band-freq').toggleClass('hide', band.type == 'Tilt');
				$('#eq-band-editor .eq-band-q').toggleClass('hide', band.type == 'Tilt' || band.type.slice(-2) == 'FO');
			}
			var saved = band ? eqSaved.bands[eqOrigin[eqSel]] : undefined;
			$('#btn-eq-reset-band').prop('disabled', !saved || JSON.stringify(saved) == JSON.stringify(band));
		};
		var eqPreview = function(settings) {
			$.post('command/camilla.php?cmd=eq_preview', {'curve_id': eqCurveId, 'settings': JSON.stringify(settings)});
		};
		// Apply the draft: redraw, and hear it when this is the curve in use
		var eqChanged = function(redrawFaders) {
			eqDirty = JSON.stringify(eqDraft) != JSON.stringify(eqSaved);
			$('#eq-unsaved').toggleClass('hide', !eqDirty);
			$('#btn-eq-save, #btn-eq-revert').prop('disabled', !eqDirty);
			$('.eq-curve-settings').val(JSON.stringify(eqDraft));
			if (redrawFaders) {
				eqFaders();
				eqEditor();
			}
			eqPlot();
			if (eqLive) {
				clearTimeout(eqTimer);
				eqTimer = setTimeout(function() { eqPreview(eqDraft); }, 200);
			}
		};
		var eqNum = function(value, min, max) {
			var n = parseFloat(value);
			return isNaN(n) ? min : Math.min(max, Math.max(min, n));
		};
		var eqSelect = function(fader) {
			if (fader.data('band') !== eqSel) {
				eqSel = fader.data('band');
				$('.eq-fader').removeClass('eq-fader-selected');
				fader.addClass('eq-fader-selected');
				eqEditor();
				eqPlot();
			}
		};
		var eqSetGain = function(fader, gain) {
			var lim = eqLimits(fader.data('band'));
			gain = Math.round(eqNum(gain, lim[0], lim[1]) * 10) / 10;
			if (fader.data('band') === 'output') {
				eqDraft.gain = gain;
				$('#eq-out-gain').val(gain);
			} else {
				eqDraft.bands[fader.data('band')].gain = gain;
				$('#eq-band-gain').val(gain);
			}
			fader.find('.eq-fader-value').text(gain.toFixed(1));
			fader.find('.eq-fader-track').attr('aria-valuenow', gain);
			fader.find('.eq-fader-thumb')[0].style.setProperty('--pos', eqPos(fader.data('band'), gain));
			eqChanged(false);
			eqEditor();
		};
		var eqGain = function(fader) {
			return fader.data('band') === 'output' ? eqDraft.gain : eqDraft.bands[fader.data('band')].gain;
		};

		// Faders: a tap selects, a vertical drag moves the value from where it is, a sideways drag scrolls the row
		var eqDrag = null, eqLastTap = {'band': null, 'time': 0};
		$('#eq-faders').on('pointerdown', '.eq-fader', function(e) {
			if (e.pointerType == 'mouse' && e.button != 0) {
				return;
			}
			var fader = $(this);
			eqSelect(fader);
			// Double tap: back to the saved gain
			if (eqLastTap.band === fader.data('band') && e.timeStamp - eqLastTap.time < 350) {
				var key = fader.data('band');
				var saved = key === 'output' ? eqSaved.gain : (eqOrigin[key] >= 0 ? eqSaved.bands[eqOrigin[key]].gain : 0);
				eqSetGain(fader, saved);
				eqLastTap.band = null;
				eqDrag = null;
				e.preventDefault();
				return;
			}
			eqLastTap = {'band': fader.data('band'), 'time': e.timeStamp};
			eqDrag = {'fader': fader, 'x': e.clientX, 'y': e.clientY, 'start': eqGain(fader), 'scroll': $('#eq-faders').scrollLeft(),
				'px': fader.find('.eq-fader-track').height(), 'mode': null};
			if (e.pointerType == 'mouse') {
				this.setPointerCapture(e.pointerId);
				e.preventDefault();
				// Keep the keys on the fader clicked
				fader.find('.eq-fader-track')[0].focus({'preventScroll': true});
			}
		});
		$('#eq-faders').on('pointermove', '.eq-fader', function(e) {
			if (!eqDrag) {
				return;
			}
			var dx = e.clientX - eqDrag.x, dy = eqDrag.y - e.clientY;
			if (!eqDrag.mode) {
				if (Math.max(Math.abs(dx), Math.abs(dy)) < 6) {
					return;
				}
				eqDrag.mode = Math.abs(dx) > Math.abs(dy) ? 'scroll' : 'gain';
				eqLastTap.band = null;
				eqDrag.y = e.clientY;
				dy = 0;
				this.setPointerCapture(e.pointerId);
			}
			if (eqDrag.mode == 'scroll') {
				$('#eq-faders').scrollLeft(eqDrag.scroll - dx);
				return;
			}
			// The full range takes twice the track on a touch screen, Shift is ten times finer
			var lim = eqLimits(eqDrag.fader.data('band'));
			eqSetGain(eqDrag.fader, eqDrag.start + dy / eqDrag.px * (lim[1] - lim[0]) / (e.pointerType == 'mouse' ? 1 : 2) / (e.shiftKey ? 10 : 1));
		});
		$('#eq-faders').on('pointerup pointercancel', '.eq-fader', function() {
			eqDrag = null;
		});
		$('#eq-faders').on('focus', '.eq-fader-track', function() {
			eqSelect($(this).closest('.eq-fader'));
		});
		$('#eq-faders').on('keydown', '.eq-fader-track', function(e) {
			var steps = {'ArrowUp': 0.1, 'ArrowRight': 0.1, 'ArrowDown': -0.1, 'ArrowLeft': -0.1, 'PageUp': 1, 'PageDown': -1};
			if (steps[e.key] !== undefined) {
				var fader = $(this).closest('.eq-fader');
				eqSetGain(fader, eqGain(fader) + steps[e.key] * (e.shiftKey ? 10 : 1));
				e.preventDefault();
			}
		});
		// Vertical mouse wheel over a fader: 0.1 dB a notch; sideways scrolling (Shift + wheel, touchpad) still scrolls the row
		$('#eq-faders').on('wheel', '.eq-fader', function(e) {
			var ev = e.originalEvent;
			if (!e.shiftKey && Math.abs(ev.deltaY) > Math.abs(ev.deltaX)) {
				var fader = $(this);
				eqSelect(fader);
				eqSetGain(fader, eqGain(fader) + (ev.deltaY < 0 ? 0.1 : -0.1));
				e.preventDefault();
			}
		});

		$('#eq-band-type, #eq-band-freq, #eq-band-q, #eq-band-gain').on('change', function() {
			var band = eqDraft.bands[eqSel];
			band.type = $('#eq-band-type').val();
			band.freq = eqNum($('#eq-band-freq').val(), 10, 20000);
			band.q = eqNum($('#eq-band-q').val(), 0.1, 10);
			band.gain = eqNum($('#eq-band-gain').val(), -24, 24);
			eqChanged(true);
		});
		// Enter applies the field instead of submitting the form (its first button is Save)
		$('#eq-band-editor input').on('keydown', function(e) {
			if (e.key == 'Enter') {
				e.preventDefault();
				$(this).trigger('change');
			}
		});
		$('#btn-eq-add-band').click(function() {
			eqDraft.bands.splice(eqSel + 1, 0, {'type': 'Peaking', 'freq': 1000, 'q': 1, 'gain': 0});
			eqOrigin.splice(eqSel + 1, 0, -1);
			eqSel = Math.min(eqSel + 1, eqDraft.bands.length - 1);
			eqChanged(true);
		});
		$('#btn-eq-remove-band').click(function() {
			eqDraft.bands.splice(eqSel, 1);
			eqOrigin.splice(eqSel, 1);
			eqSel = Math.max(0, Math.min(eqSel, eqDraft.bands.length - 1));
			eqChanged(true);
		});
		$('.eq-band-step .btn').click(function() {
			var fader = $('.eq-fader[data-band="' + eqSel + '"]');
			if (fader.length) {
				eqSetGain(fader, eqGain(fader) + parseFloat($(this).data('step')));
			}
		});
		$('#btn-eq-reset-band').click(function() {
			eqDraft.bands[eqSel] = JSON.parse(JSON.stringify(eqSaved.bands[eqOrigin[eqSel]]));
			eqChanged(true);
		});
		$('#eq-out-gain').on('change', function() {
			eqSetGain($('.eq-fader[data-band="output"]'), $(this).val());
		});
		// May clip in the plot: go to the output gain
		$('#eq-plot').on('click', '.eq-clip', function() {
			eqSelect($('.eq-fader[data-band="output"]'));
		});
		$('#btn-eq-use-gain').click(function() {
			eqDraft.gain = parseFloat($(this).data('gain'));
			eqChanged(true);
		});
		$('#btn-eq-revert').click(function() {
			eqDraft = JSON.parse(JSON.stringify(eqSaved));
			eqOrigin = eqSaved.bands.map(function(band, i) { return i; });
			if (eqSel !== 'output') {
				eqSel = Math.min(eqSel, Math.max(0, eqDraft.bands.length - 1));
			}
			eqChanged(true);
		});
		// Unsaved changes heard: back to the saved curve
		var eqHearSaved = function() {
			if (eqLive && eqDirty) {
				var data = new FormData();
				data.append('curve_id', eqCurveId);
				data.append('settings', JSON.stringify(eqSaved));
				navigator.sendBeacon('command/camilla.php?cmd=eq_preview', data);
			}
		};
		// Unsaved changes: confirm before what would drop them
		var eqPending = null;
		var eqConfirm = function(action) {
			if (!eqDirty) {
				action();
				return;
			}
			eqPending = action;
			$('#eq-leave').modal('show');
		};
		// The modal hides synchronously (no fade): take the action before hiding it
		$('#btn-eq-leave').click(function() {
			var action = eqPending;
			eqPending = null;
			eqHearSaved();
			eqDirty = false;
			$('#eq-leave').modal('hide');
			if (action) {
				action();
			}
		});
		// Cancel: back to the curve in the list
		$('#eq-leave').on('hidden', function() {
			if (eqPending) {
				$('#eq-curve-id').val(eqListValue);
				if ($.fn.selectpicker) {
					$('#eq-curve-id').selectpicker('render');
				}
				eqPending = null;
			}
		});
		// Links leaving the page, caught before links.js
		document.addEventListener('click', function(e) {
			var link = $(e.target).closest('a');
			var href = link.attr('href') || link.parent().attr('href');
			if (!eqDirty || !link.length || !href || href.charAt(0) == '#' || link.attr('data-toggle') || link.attr('target') == '_blank') {
				return;
			}
			e.preventDefault();
			e.stopPropagation();
			eqConfirm(function() { location.href = href; });
		}, true);
		// Same list as Audio Config: turns the Equalizer on with a curve, or off
		var eqListValue = $('#eq-curve-id').val();
		$('#eq-curve-id').change(function() {
			var list = $(this);
			eqConfirm(function() {
				$('#btn-eq-switch').click();
			});
		});
		// Leaving with unsaved changes: back to the saved curve
		$('form').on('submit', function() {
			eqDirty = false;
		});
		$(window).on('pagehide', eqHearSaved);
		var eqResizeTimer = null;
		$(window).on('resize', function() {
			clearTimeout(eqResizeTimer);
			eqResizeTimer = setTimeout(eqPlot, 100);
		});

		eqFaders();
		eqEditor();
		eqPlot();
	}
});
