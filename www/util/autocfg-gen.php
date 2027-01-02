#!/usr/bin/php
<?php
/*
 * SPDX-License-Identifier: GPL-3.0-or-later
 * Copyright 2014 The moOde audio player project / Tim Curtis
 * Copyright 2020 @bitlab (@bitkeeper Git)
*/

/*
  * autocfg-gen exports the supported autoconfig settings to the screen.
  * Don't use this file directly but instead use the command "sudo moodeutl -e" otherwise the
  * session_id() function will not be able to access the PHP session
*/

require_once __DIR__ . '/../inc/common.php';
require_once __DIR__ . '/../inc/sql.php';
require_once __DIR__ . '/../inc/autocfg.php';

$dbh = sqlConnect();

// Open the session for read
$sessionID = sqlRead('cfg_system', $dbh, 'sessionid')[0]['value'];
session_id($sessionID);
if (session_start() === false) {
	workerLog('autocfg-gen.php: Session start failed, script exited');
	exit(1);
} else {
	session_write_close();
}

// Load sql/session params
$result = sqlRead('cfg_system', $dbh);
$currentSettings = array();
foreach ($result as $row) {
	$currentSettings[$row['param']] = $row['value'];
}

// Add session-only params so they are available to autoConfigExtract()
// System
$currentSettings['updater_auto_check'] = $_SESSION['updater_auto_check'];
$currentSettings['pci_express'] = $_SESSION['pci_express'];
$currentSettings['fan_temp0'] = $_SESSION['fan_temp0'];
$currentSettings['log2ram'] = $_SESSION['log2ram'];
$currentSettings['tmp2ram'] = $_SESSION['tmp2ram'];
$currentSettings['usb_volknob'] = $_SESSION['usb_volknob'];
$currentSettings['led_state'] = $_SESSION['led_state'];
$currentSettings['eth0chk'] = $_SESSION['eth0chk'];
$currentSettings['avahi_options'] = $_SESSION['avahi_options'];
$currentSettings['external_antenna'] = $_SESSION['external_antenna'];
$currentSettings['ready_script'] = $_SESSION['ready_script'];
$currentSettings['ready_script_wait'] = $_SESSION['ready_script_wait'];
$currentSettings['keyboard'] = $_SESSION['keyboard'];
$currentSettings['timezone'] = $_SESSION['timezone'];
$currentSettings['reduce_notifications'] = $_SESSION['reduce_notifications'];
$currentSettings['shellinabox'] = $_SESSION['shellinabox'];
// Network
$currentSettings['approto'] = $_SESSION['approto'];
$currentSettings['dashmon_svc'] = $_SESSION['dashmon_svc'];
// Audio: MPD options
$currentSettings['ashuffle_mode'] = $_SESSION['ashuffle_mode'];
$currentSettings['ashuffle_window'] = $_SESSION['ashuffle_window'];
$currentSettings['ashuffle_filter'] = $_SESSION['ashuffle_filter'];
$currentSettings['ashuffle_exclude'] = $_SESSION['ashuffle_exclude'];
$currentSettings['invert_polarity'] = $_SESSION['invert_polarity'];
// Audio: Bluetooth
$currentSettings['bluez_sbc_quality'] = $_SESSION['bluez_sbc_quality'];
$currentSettings['bluez_controller_mode'] = $_SESSION['bluez_controller_mode'];
$currentSettings['alsavolume_max_bt'] = $_SESSION['alsavolume_max_bt'];
$currentSettings['cdspvolume_max_bt'] = $_SESSION['cdspvolume_max_bt'];
$currentSettings['bt_auto_disconnect'] = $_SESSION['bt_auto_disconnect'];
// Audio: Plexamp
$currentSettings['alsavolume_max_pa'] = $_SESSION['alsavolume_max_pa'];
// Audio: Headbox/CamillaDSP
$currentSettings['usb_otg_mode'] = $_SESSION['usb_otg_mode'];
// Audio: ALSA
$currentSettings['alsa_empty_retry'] = $_SESSION['alsa_empty_retry'];
$currentSettings['usb_audio_hotplug'] = $_SESSION['usb_audio_hotplug'];
// Library
$currentSettings['lib_scope'] = $_SESSION['lib_scope'];
$currentSettings['lib_active_search'] = $_SESSION['lib_active_search'];
// Radio monitor
$currentSettings['mpd_monitor_svc'] = $_SESSION['mpd_monitor_svc'];
$currentSettings['mpd_monitor_opt'] = $_SESSION['mpd_monitor_opt'];
// Mount monitor
$currentSettings['fs_mountmon'] = $_SESSION['fs_mountmon'];
// Local display
$currentSettings['scn_cursor'] = $_SESSION['scn_cursor'];
$currentSettings['on_screen_kbd'] = $_SESSION['on_screen_kbd'];
$currentSettings['scn_blank'] = $_SESSION['scn_blank'];
$currentSettings['local_display_scale'] = $_SESSION['local_display_scale'];
$currentSettings['disable_gpu_chromium'] = $_SESSION['disable_gpu_chromium'];
$currentSettings['hdmi_cec_ver'] = $_SESSION['hdmi_cec_ver'];
$currentSettings['hdmi_enable_4kp60'] = $_SESSION['hdmi_enable_4kp60'];
$currentSettings['scn_cursor'] = $_SESSION['scn_cursor'];
$currentSettings['scn_blank'] = $_SESSION['scn_blank'];
$currentSettings['dsi_scn_brightness'] = $_SESSION['dsi_scn_brightness'];
$currentSettings['enable_peppyalsa'] = $_SESSION['enable_peppyalsa'];
// LCD updater
$currentSettings['lcdup'] = $_SESSION['lcdup'];
// Miscellaneous
$currentSettings['auto_coverview'] = $_SESSION['auto_coverview'];
$currentSettings['rotaryenc'] = $_SESSION['rotaryenc'];
$currentSettings['crossfeed'] = $_SESSION['crossfeed'];
$currentSettings['eqfa12p'] = $_SESSION['eqfa12p'];
$currentSettings['xss_detect'] = $_SESSION['xss_detect'];
$currentSettings['gpio_svc'] = $_SESSION['gpio_svc'];
$currentSettings['extmeta'] = $_SESSION['extmeta'];

// Extract to ini file
print(autoConfigExtract($currentSettings));
