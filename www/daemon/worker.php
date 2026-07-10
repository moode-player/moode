#!/usr/bin/php
<?php
/*
 * SPDX-License-Identifier: GPL-3.0-or-later
 * Copyright 2014 The moOde audio player project / Tim Curtis
 * Copyright 2013 The tsunamp player ui / Andrea Coiutti & Simone De Gregori
*/

require_once __DIR__ . '/../inc/common.php';
require_once __DIR__ . '/../inc/alsa.php';
require_once __DIR__ . '/../inc/audio.php';
require_once __DIR__ . '/../inc/autocfg.php';
require_once __DIR__ . '/../inc/cdsp.php';
require_once __DIR__ . '/../inc/eqp.php';
require_once __DIR__ . '/../inc/mpd.php';
require_once __DIR__ . '/../inc/mqtt.php';
require_once __DIR__ . '/../inc/multiroom.php';
require_once __DIR__ . '/../inc/music-library.php';
require_once __DIR__ . '/../inc/music-source.php';
require_once __DIR__ . '/../inc/network.php';
require_once __DIR__ . '/../inc/peripheral.php';
require_once __DIR__ . '/../inc/radio-browser.php';
require_once __DIR__ . '/../inc/renderer.php';
require_once __DIR__ . '/../inc/session.php';
require_once __DIR__ . '/../inc/sql.php';

//----------------------------------------------------------------------------//
// STARTUP SEQUENCE
//----------------------------------------------------------------------------//

sysCmd('truncate ' . MOODE_LOG . ' --size 0');
$dbh = sqlConnect();
$result = sqlQuery("UPDATE cfg_system SET value='0' WHERE param='wrkready'", $dbh);

//----------------------------------------------------------------------------//
workerLog('worker: --');
workerLog('worker: -- Start moOde ' . getMoodeSeries() .  ' series');
workerLog('worker: --');
//----------------------------------------------------------------------------//

// CRITICAL: Daemonize ourselves, Exit on fail
$lock = fopen('/run/worker.pid', 'c+');
if (!flock($lock, LOCK_EX | LOCK_NB)) {
	$logMsg = 'worker: CRITICAL ERROR: Already running';
	workerLog($logMsg);
	exit($logMsg . "\n");
}
switch ($pid = pcntl_fork()) {
	case -1:
		$logMsg = 'worker:  CRITICAL ERROR: Unable to fork';
		workerLog($logMsg);
		exit($logMsg . "\n");
	case 0: // Child process
		break;
	default: // Parent process
		fseek($lock, 0);
		ftruncate($lock, 0);
		fwrite($lock, $pid);
		fflush($lock);
		exit;
}
if (posix_setsid() === -1) {
	$logMsg = 'worker:  CRITICAL ERROR: Could not setsid()';
	workerLog($logMsg);
	exit($logMsg . "\n");
}
fclose(STDIN);
fclose(STDOUT);
fclose(STDERR);
$stdIn = fopen('/dev/null', 'r'); // Set fd/0
$stdOut = fopen('/dev/null', 'w'); // Set fd/1
$stdErr = fopen('php://stdout', 'w'); // A hack to duplicate fd/1 to 2
pcntl_signal(SIGTSTP, SIG_IGN);
pcntl_signal(SIGTTOU, SIG_IGN);
pcntl_signal(SIGTTIN, SIG_IGN);
pcntl_signal(SIGHUP, SIG_IGN);
workerLog('worker: Daemonize:     complete');

// CRITICAL: Check for userid
$userId = getUserID();
if ($userId == NO_USERID_DEFINED) {
	workerLog('worker: CRITICAL ERROR: Userid does not exist, moOde will not function');
} else {
	// NOTE: Latest (2026-04) PiOS Trixie updates result in this file being removed during Linux startup.
	// - It causes prompt for password at first use of sudo at console.
	// - It also causes breakage in certain touchmon.php actions which require sudo.
	// - Touchmon.php is launched by .xinitrc which runs as user
	$nopasswdFile = '/etc/sudoers.d/010_' . $userId . '-nopasswd';
	if (!file_exists($nopasswdFile)) {
		sysCmd('echo "' . $userId . ' ALL=(ALL) NOPASSWD: ALL" | sudo tee ' . $nopasswdFile . ' > /dev/null');
		sysCmd('chmod 0440 ' . $nopasswdFile);
		sysCmd('rm -f ' . $nopasswdFile . '-nopasswd');
		workerLog('worker: Sudoers file:  created');
	}
}

// CRITICAL: Check for Linux startup complete
if ($userId != NO_USERID_DEFINED) {
	$maxLoops = 30;
	$sleepTime = 6;
	$linuxStartupComplete = false;
	for ($i = 0; $i < $maxLoops; $i++) {
		$result = sysCmd('systemctl is-system-running');
		if ($result[0] == 'running' || $result[0] == 'degraded') {
			$linuxStartupComplete = true;
			break;
		} else {
			debugLog('Wait ' . ($i + 1) . ' for Linux startup');
			sleep($sleepTime);
		}
	}
	if ($linuxStartupComplete === true) {
		workerLog('worker: Linux startup: complete');
	} else {
		$logMsg = 'worker: CRITICAL ERROR: Linux startup failed to complete after waiting ' . ($maxLoops * $sleepTime) . ' seconds';
		workerLog($logMsg);
	}

	// CRITICAL: Check boot config.txt
	$status = chkBootConfigTxt();
	if ($status == 'Required headers present') {
		workerLog('worker: Boot config:   ok');
	} else if ($status == 'Required header missing') {
		sysCmd('cp /usr/share/moode-player/boot/firmware/config.txt /boot/firmware/');
		workerLog('worker: CRITICAL ERROR: Boot config is missing required headers');
		workerLog('worker: WARNING: Default boot config restored');
		workerLog('worker: WARNING: Restart required');
	} else if ($status == 'Main header missing') {
		// First boot import
		sysCmd('cp -f /usr/share/moode-player/boot/firmware/config.txt /boot/firmware/');
		// Patch cmdline.txt for headphone jack enable
		if (!str_contains(file_get_contents(BOOT_CMDLINE_TXT), CFG_PI_HEADPHONE_JACK_ENABLE)) {
			sysCmd('sed -i "s/$/ ' . CFG_PI_HEADPHONE_JACK_ENABLE . '/" ' . BOOT_CMDLINE_TXT);
		}
		// Reboot
		sysCmd('reboot');
	}
}

// Patch initramfs.conf
// This allows apt upgrade kernel installs to succeed when the parameter
// auto_initramfs=1 is not in /boot/firmware/config.txt
sysCmd("sed -i 's/^MODULES.*/MODULES=most/' /etc/initramfs-tools/initramfs.conf");

// Cleanup:
// - Delete hidden MacOS dot files from boot partition
if (file_exists(BOOT_DIR . '/.fseventsd')) {
	sysCmd('rm -rf ' . BOOT_DIR . '/.fseventsd');
	sysCmd('rm -rf ' . BOOT_DIR . '/.Spotlight-V100');
	workerLog('worker: Boot folder:   cleaned');
} else {
	workerLog('worker: Boot folder:   ok');
}
// - Delete session vars that have been removed or renamed
$sessionVars = array(
	'mpd_db_stats',
	'mpd_dbupdate_status',
	'trackcover_url_cache',
	'radio_track_covers',
	'worker_responsiveness',
	'pi_audio_driver'
);
foreach ($sessionVars as $var) {
	sysCmd('moodeutl -D ' . $var);
}
// - Delete orphaned session files
purgeSessionFiles();
workerLog('worker: PHP session:   cleaned');

// Open session and load cfg_system and cfg_radio
phpSession('load_system');
phpSession('load_radio');
workerLog('worker: PHP session:   loaded');

// Ensure package holds are in effect
sysCmd('moode-apt-mark hold > /dev/null 2>&1');
workerLog('worker: Package locks: applied');

// Ensure certain files exist and with the correct permissions
if (!file_exists(PLAY_HISTORY_LOG)) {
	sysCmd('touch ' . PLAY_HISTORY_LOG);
	// This sets the "Log initialized" header
	sysCmd('/var/www/util/sysutil.sh clear-playhistory');
}
sysCmd('touch ' . LIBCACHE_BASE . '_all.json');
sysCmd('touch ' . LIBCACHE_BASE . '_folder.json');
sysCmd('touch ' . LIBCACHE_BASE . '_format.json');
sysCmd('touch ' . LIBCACHE_BASE . '_hires.json');
sysCmd('touch ' . LIBCACHE_BASE . '_lossless.json');
sysCmd('touch ' . LIBCACHE_BASE . '_lossy.json');
sysCmd('touch ' . LIBCACHE_BASE . '_tag.json');
sysCmd("echo -n '" . json_encode(['filter_type' => 'full_lib', 'filter_str' => '']) . "'" .
	' | tee "' . LIBSEARCH_BASE . LIB_FULL_LIBRARY . '.json" > /dev/null');
sysCmd('touch /var/local/www/sysinfo.txt');
sysCmd('touch /var/local/www/currentsong.txt');
sysCmd('touch ' . DASHBOARD_CACHE_FILE);
sysCmd('touch ' . SHAIRPORT_SYNC_LOG);
sysCmd('touch ' . SPSEVENT_LOG);
sysCmd('touch ' . LIBRESPOT_LOG);
sysCmd('touch ' . SPOTEVENT_LOG);
sysCmd('touch ' . PIBUZ_LOG);
sysCmd('touch ' . QBZEVENT_LOG);
sysCmd('touch ' . SOLOIST_LOG);
sysCmd('touch ' . SOLEVENT_LOG);
sysCmd('touch ' . SLPOWER_LOG);
sysCmd('truncate ' . MOUNTMON_LOG . ' --size 0');
sysCmd('mkdir ' . THMCACHE_DIR . ' > /dev/null 2>&1');
// Radio Browser caches are written synchronously by www-data (php-fpm), so unlike moOde's
sysCmd('/var/www/util/radio-browser.sh --fix-permissions > /dev/null 2>&1');
// Delete any tmp files left over from New/Edit station or playlist
sysCmd('rm /var/local/www/imagesw/radio-logos/' . TMP_IMAGE_PREFIX . '* > /dev/null 2>&1');
sysCmd('rm /var/local/www/imagesw/radio-logos/thumbs/' . TMP_IMAGE_PREFIX . '* > /dev/null 2>&1');
sysCmd('rm /var/local/www/imagesw/playlist-covers/' . TMP_IMAGE_PREFIX . '* > /dev/null 2>&1');
// Set permissions
sysCmd('chmod 0777 ' . SQLDB_PATH);
sysCmd('chmod 0777 ' . MPD_PLAYLIST_ROOT);
sysCmd('chmod 0777 ' . MPD_PLAYLIST_ROOT . '*.*');
sysCmd('chmod 0777 ' . MPD_MUSICROOT . 'RADIO/*.*');
sysCmd('chmod 0777 ' . LIBCACHE_BASE . '_*');
sysCmd('chmod 0666 /var/log/moode_playhistory.log');
sysCmd('chmod 0666 /var/local/www/currentsong.txt');
sysCmd('chmod 0666 ' . DASHBOARD_CACHE_FILE);
sysCmd('chmod 0666 /var/local/www/sysinfo.txt');
sysCmd('chmod 0666 ' . SHAIRPORT_SYNC_LOG);
sysCmd('chmod 0666 ' . SPSEVENT_LOG);
sysCmd('chmod 0666 ' . LIBRESPOT_LOG);
sysCmd('chmod 0666 ' . SPOTEVENT_LOG);
sysCmd('chmod 0666 ' . PIBUZ_LOG);
sysCmd('chmod 0666 ' . QBZEVENT_LOG);
sysCmd('chmod 0666 ' . SOLOIST_LOG);
sysCmd('chmod 0666 ' . SOLEVENT_LOG);
sysCmd('chmod 0666 ' . SLPOWER_LOG);
sysCmd('chmod 0666 ' . MOODE_LOG);
sysCmd('chmod 0666 ' . MOUNTMON_LOG);
if (!file_exists(ETC_MACHINE_INFO)) {
	sysCmd('cp /usr/share/moode-player' . ETC_MACHINE_INFO . ' /etc/');
	workerLog('worker: File check:    created default /etc/machine-info');
}
// PeppyALSA standalone driver
if (!isset($_SESSION['enable_peppyalsa'])) {
	$_SESSION['enable_peppyalsa'] = '0';
}
// Peppy display /etc/alsa/config.d check
if (file_exists(ALSA_PLUGIN_PATH . '/peppy.conf') && file_exists(ALSA_PLUGIN_PATH . '/peppy.conf.hide')) {
	workerLog('worker: File check:    found both peppy.conf and peppy.conf.hide');
	if ($_SESSION['peppy_display'] == '1'  || $_SESSION['enable_peppyalsa'] == '1') {
		sysCmd('rm ' . ALSA_PLUGIN_PATH . '/peppy.conf.hide');
		workerLog('worker: File check:    peppy is on, removed peppy.conf.hide');
	} else {
		sysCmd('rm ' . ALSA_PLUGIN_PATH . '/peppy.conf');
		workerLog('worker: File check:    peppy is off, removed peppy.conf');
	}
}

// CamillaDSP volume state file
if (!file_exists(CDSP_VOLUME_STATE_FILE)) {
	file_put_contents(CDSP_VOLUME_STATE_FILE, CDSP_VOLUME_STATE_DATA);
	sysCmd('chown mpd:audio ' . CDSP_VOLUME_STATE_FILE);
}

// Moode-player package should set these but "file not found" errors occur so lets set them here
sysCmd('chmod 0644 ' . ETC_MACHINE_INFO);
sysCmd('chmod 0644 ' . '/etc/systemd/system/bluealsa.service');
workerLog('worker: File check:    complete');

// Log to RAM
if (!isset($_SESSION['log2ram'])) {
	$_SESSION['log2ram'] = 'on';
}
workerLog('worker: Log to RAM:    ' . $_SESSION['log2ram']);

// /tmp to RAM
if (!isset($_SESSION['tmp2ram'])) {
	$_SESSION['tmp2ram'] = 'on';
}
workerLog('worker: Tmp to RAM:    ' . $_SESSION['tmp2ram']);

// Debug logging
if (!isset($_SESSION['debuglog'])) {
	phpSession('write', 'debuglog', '0');
}
workerLog('worker: Debug logging: ' . ($_SESSION['debuglog'] == '1' ? 'on' : 'off'));

//----------------------------------------------------------------------------//
workerLog('worker: --');
workerLog('worker: -- System');
workerLog('worker: --');
//----------------------------------------------------------------------------//

// Pi Imager: Import hostname
$importedHostName = sysCmd('cat /etc/hostname')[0];
if ($importedHostName != $_SESSION['hostname']) { // != 'moode'
	/* Defaults
	hostname		moode
	browsertitle 	Moode Player
	btname			Moode Bluetooth
	airplayname		Moode AirPlay
	spotifyname		Moode Spotify
	qobuzname		Moode Qobuz
	soloistname		Moode Soloist
	upnpname		Moode UPNP
	dlnaname		Moode DLNA
	squeezelite		Moode		In cfg_sl PLAYERNAME and squeezelite.conf, no session var
	mpdzeroconf 	Moode MPD	In mpd.conf, no session var
	*/
	// Host
	phpSession('write', 'hostname', $importedHostName);
	// Browser title
	phpSession('write', 'browsertitle', ucfirst($importedHostName) . ' Player');
	// Bluetooth
	$newName = ucfirst($importedHostName) . ' Bluetooth';
	sysCmd('/var/www/util/sysutil.sh chg-name bluetooth "' . 'Moode Bluetooth" "' . $newName . '"');
	phpSession('write', 'btname', $newName);
	// Airplay
	phpSession('write', 'airplayname', ucfirst($importedHostName) . ' AirPlay');
	// Spotify Connect
	phpSession('write', 'spotifyname', ucfirst($importedHostName) . ' Spotify');
	// Qobuz Connect
	phpSession('write', 'qobuzname', ucfirst($importedHostName) . ' Qobuz');
	// Spotify Soloist
	phpSession('write', 'soloistname', ucfirst($importedHostName) . ' Soloist');
	// Squeezelite
	$newName = ucfirst($importedHostName);
	$result = sqlQuery("UPDATE cfg_sl SET value='" . $newName . "' WHERE param='PLAYERNAME'", $dbh);
	sysCmd('/var/www/util/sysutil.sh chg-name squeezelite "' . 'Moode" "' . $newName . '"');
	// UPnP
	$newName = ucfirst($importedHostName) . ' UPNP';
	sysCmd('/var/www/util/sysutil.sh chg-name upnp "' . 'Moode UPNP" "' . $newName . '"');
	phpSession('write', 'upnpname', $newName);
	// DLNA
	$newName = ucfirst($importedHostName) . ' DLNA';
	sysCmd('/var/www/util/sysutil.sh chg-name dlna "' . 'Moode DLNA" "' . $newName . '"');
	phpSession('write', 'dlnaname', $newName);
	// MPD Zeroconf
	$newName = ucfirst($importedHostName) . ' MPD';
	$result = sqlQuery("UPDATE cfg_mpd SET value='" . $newName . "' WHERE param='zeroconf_name'", $dbh);
	sysCmd('/var/www/util/sysutil.sh chg-name mpdzeroconf "' . 'Moode MPD" "' . $newName . '"');

	workerLog('worker: Hostname imported');
}

// Pi Imager: Import time zone and keyboard layout
$timeZone = sysCmd("timedatectl show | awk -F\"=\" '/Timezone/{print $2;exit;}'");
$keyboard = sysCmd("cat /etc/default/keyboard | awk -F\"=\" '/XKBLAYOUT/{print $2;exit;}'");
$_SESSION['timezone'] = $timeZone[0];
$_SESSION['keyboard'] = trim($keyboard[0], "\"");

// Store platform data
$_SESSION['hdwrrev'] = getHdwrRevShort();
$_SESSION['pi_type'] = getPiRev('--type');
$_SESSION['pi_modelnum'] = getPiRev('--num');
$_SESSION['pi_dsiports'] = getPiRev('--dsi');
$_SESSION['moode_release'] = getMoodeRel(); // rSSNN format
// get-osinfo: 'RPiOS: 11.8 (Bullseye 64-bit) | Linux: 6.1.21 (64-bit)'
$osInfo = explode(' | ', sysCmd('/var/www/util/sysutil.sh "get-osinfo"')[0]);
$_SESSION['raspbianver'] = explode(': ', $osInfo[0])[1];
$_SESSION['kernelver'] = explode(': ', $osInfo[1])[1];
$_SESSION['mpdver'] = sysCmd("mpd -V | grep 'Music Player Daemon' | awk '{print $4}'")[0];
$_SESSION['user_id'] = getUserID();
$_SESSION['home_dir'] = '/home/' . $_SESSION['user_id'];

// Log platform data
workerLog('worker: Host name:     ' . $_SESSION['hostname']);
workerLog('worker: RPi model:     ' . $_SESSION['hdwrrev']);
workerLog('worker: moOde release: ' . getMoodeRel('verbose')); // major.minor.patch yyyy-mm-dd
workerLog('worker: RaspiOS:       ' . $_SESSION['raspbianver']);
workerLog('worker: Linux Kernel:  ' . $_SESSION['kernelver']);
workerLog('worker: MPD version:   ' . $_SESSION['mpdver']);
workerLog('worker: User id:       ' . $_SESSION['user_id']);
workerLog('worker: Home folder:   ' . $_SESSION['home_dir']);
workerLog('worker: Time zone:     ' . $_SESSION['timezone']);
workerLog('worker: Kbd layout:    ' . $_SESSION['keyboard']);
workerLog('worker: Locale:        ' . sysCmd('cat /etc/default/locale | grep LANG= | cut -d"=" -f2')[0]);

// NGINX version header (X-Moode-Server-Ver)
$nginxVerConf = '/etc/nginx/moode-version.conf';
$nginxVerHeader = 'add_header X-Moode-Server-Ver "' . explode(' ', getMoodeRel('verbose'))[0] . '" always;';
if (!file_exists($nginxVerConf) || trim(file_get_contents($nginxVerConf)) != $nginxVerHeader) {
	sysCmd("echo '" . $nginxVerHeader . "' | sudo tee " . $nginxVerConf . ' > /dev/null');
	sysCmd('systemctl reload nginx');
	workerLog('worker: NGINX version header: updated');
}

// HDMI port(s)
// They are always on in Bookworm
workerLog('worker: HDMI ports(s): on');

// LED states
if (!isset($_SESSION['led_state'])) {
	$_SESSION['led_state'] = '1,1';
}
if ($_SESSION['pi_modelnum'] <= 1 || $_SESSION['hdwrrev'] == 'Allo USBridge SIG [CM3+ Lite 1GB v1.0]') {
	// Pi boards w/o a sysclass entry for LED1
	$led0Trigger = explode(',', $_SESSION['led_state'])[0] == '0' ? 'none' : 'actpwr';
	sysCmd('echo ' . $led0Trigger . ' | sudo tee /sys/class/leds/ACT/trigger > /dev/null');
	workerLog('worker: Sys LED0:      ' . ($led0Trigger == 'none' ? 'off' : 'on'));
	workerLog('worker: Sys LED1:      sysclass does not exist');
} else if ($_SESSION['pi_modelnum'] >= 5) {
	// Pi-5 dual-color (red/green) power/activity LED
	$led0Trigger = explode(',', $_SESSION['led_state'])[0] == '0' ? 'none' : 'mmc0';
	sysCmd('echo ' . $led0Trigger . ' | sudo tee /sys/class/leds/ACT/trigger > /dev/null');
	workerLog('worker: Sys LED0:      ' . ($led0Trigger == 'none' ? 'off' : 'on'));
	workerLog('worker: Sys LED1:      on');
} else {
	// All other Pi boards have 2 LED's (power and activity)
	$led0Trigger = explode(',', $_SESSION['led_state'])[0] == '0' ? 'none' : 'mmc0';
	$led1Brightness = explode(',', $_SESSION['led_state'])[1] == '0' ? '0' : '255';
	sysCmd('echo ' . $led0Trigger . ' | sudo tee /sys/class/leds/ACT/trigger > /dev/null');
	sysCmd('echo ' . $led1Brightness . ' | sudo tee /sys/class/leds/PWR/brightness > /dev/null');
	workerLog('worker: Sys LED0:      ' . ($led0Trigger == 'none' ? 'off' : 'on'));
	workerLog('worker: Sys LED1:      ' . ($led1Brightness == '0' ? 'off' : 'on'));
}

// Pi-5 POWER_OFF_ON_HALT (shutdown wattage)
if (!isset($_SESSION['reduce_power'])) {
	$_SESSION['reduce_power'] = 'n/a';
}
if ($_SESSION['pi_modelnum'] >= 5) {
	$result = sysCmd('rpi-eeprom-config | grep "POWER_OFF_ON_HALT" | cut -d "=" -f 2')[0] == '1' ? 'on' : 'off';
	$_SESSION['reduce_power'] = $result;
} else {
	$_SESSION['reduce_power'] = 'n/a';
}
workerLog('worker: Reduce power:  ' . $_SESSION['reduce_power']);
// Pi-5 fan control for fan_temp0 dtparam
if (!isset($_SESSION['fan_temp0'])) {
	$_SESSION['fan_temp0'] = '50,45,75'; // threshold,target,speed
}
if ($_SESSION['pi_modelnum'] >= 5) {
	updBootConfigTxt('upd_fan_temp0', formatFanTemp0Params($_SESSION['fan_temp0']));
	$parts = explode(',', $_SESSION['fan_temp0']);
	$fanControlMsg = $parts[0] . 'C, ' . $parts[1] . 'C, ' . $parts[2];
} else {
	updBootConfigTxt('upd_fan_temp0', '#');
	$fanControlMsg = 'n/a';
}
workerLog('worker: Fan control:   ' . $fanControlMsg);

// CPU governor
workerLog('worker: CPU governor:  ' . $_SESSION['cpugov']);

// External antenna
if (!isset($_SESSION['external_antenna'])) {
	$_SESSION['external_antenna'] = '0';
}

//----------------------------------------------------------------------------//
workerLog('worker: --');
workerLog('worker: -- Network');
workerLog('worker: --');
//----------------------------------------------------------------------------//

// Pi Imager: Import SSID/PSK/Country, rename to SSID.nmconnection
if (file_exists('/etc/NetworkManager/system-connections/preconfigured.nmconnection')) {
	$ssid = sysCmd("cat /etc/NetworkManager/system-connections/preconfigured.nmconnection 2>&1 | awk -F\"=\" '/ssid=/ {print $2;exit;}'");
	$uuid = sysCmd("cat /etc/NetworkManager/system-connections/preconfigured.nmconnection 2>&1 | awk -F\"=\" '/uuid=/ {print $2;exit;}'");
	$psk = sysCmd("cat /etc/NetworkManager/system-connections/preconfigured.nmconnection 2>&1 | awk -F\"=\" '/psk=/ {print $2;exit;}'");
	$country = sysCmd("iw reg get 2>&1 | awk -F\" \" '/country/ {print $2;exit;}' | cut -d \":\" -f 1");

	if (empty($ssid) || empty($psk)) {
		workerLog('worker: WARNING: WiFi SSID/PSK import failed');
	} else {
		// Update wlan0 SSID, UUID, PSK and Country
		sqlQuery('UPDATE cfg_network SET ' .
			"wlanssid='" . SQLite3::escapeString($ssid[0]) . "', " .
			"wlanuuid='" . $uuid[0] . "', " .
			"wlanpwd='" . $psk[0] . "', " .
			"wlanpsk='" . $psk[0] . "', " .
			"wlancc='" . $country[0] . "' " .
			"WHERE id='2'", $dbh);
		// Update apd0 SSID and UUID
		// NOTE: PSK set to blank because plaintext WiFi password needed for generating a PSK is not available from Pi Imager
		sqlQuery('UPDATE cfg_network SET ' .
			"wlanssid='" . ucfirst($_SESSION['hostname']) . "', " .
			"wlanuuid='" . genUUID() . "', " .
			"wlanpwd='', " .
			"wlanpsk='' " .
			"WHERE id='3'", $dbh);
		// Generate conf files
		cfgNetworks();
		workerLog('worker: WiFi SSID/PSK imported');
	}
}

// Default AP protocol
if (!isset($_SESSION['approto'])) {
	$_SESSION['approto'] = 'rsn';
}
// NOTE: Workaround for Pi-3B Hotspot fail (use WPA instead of RSN protocol)
$_SESSION['approto'] = $_SESSION['pi_type'] == '3B' ? 'wpa' : 'rsn';
sysCmd("sed -i 's/proto=.*/proto=" . $_SESSION['approto'] . "/' /etc/NetworkManager/system-connections/Hotspot.nmconnection");
sysCmd('nmcli connection load /etc/NetworkManager/system-connections/Hotspot.nmconnection');

// Ethernet
workerLog('worker: Eth0');
if (!isset($_SESSION['eth0chk'])) {
	$_SESSION['eth0chk'] = '0';
}
$eth0 = sysCmd('ip addr list | grep eth0');
if (empty($eth0)) {
	workerLog('worker: Ethernet: adapter does not exist');
	$eth0Ip = '';
} else {
	workerLog('worker: Ethernet: adapter exists');

	if ($_SESSION['eth0chk'] == '1') {
		workerLog('worker: Ethernet: timeout up to ' . $_SESSION['ipaddr_timeout'] . ' secs');
		$eth0Ip = checkForIpAddr('eth0', $_SESSION['ipaddr_timeout']);
	} else {
		workerLog('worker: Ethernet: timeout off');
		$eth0Ip = sysCmd("ip addr list eth0 | grep \"inet \" | cut -d' ' -f6 | cut -d/ -f1")[0];
	}

	if (empty($eth0Ip)) {
		workerLog('worker: Ethernet: address not assigned');
	} else {
		logNetworkInfo('eth0');
	}
}

// Wireless (wlan0)
workerLog('worker: Wlan0');
$wlan0 = sysCmd('ip addr list | grep wlan0');
if (empty($wlan0)) {
	workerLog('worker: Wireless: adapter does not exist');
} else {
	$cfgNetwork = sqlQuery('SELECT * FROM cfg_network', $dbh);
	$cfgSSID = sysCmd("moodeutl -q \"SELECT ssid FROM cfg_ssid WHERE ssid NOT IN ('" .
		SQLite3::escapeString($cfgNetwork[1]['wlanssid']) . "', 'Activate Hotspot')\"");
	$altSSIDList = empty($cfgSSID) ? 'none' : implode(',', $cfgSSID);
	workerLog('worker: Wireless: adapter exists');
	workerLog('worker: Wireless: country ' . $cfgNetwork[1]['wlancc']);
	workerLog('worker: Wireless: SSID    ' . $cfgNetwork[1]['wlanssid']);
	workerLog('worker: Wireless: Alt     ' . $altSSIDList);
	workerLog('worker: Wireless: AP SSID ' . $cfgNetwork[2]['wlanssid']);
	workerLog('worker: Wireless: AP pwd  ' . (empty($cfgNetwork[2]['wlanpwd']) ? 'WARNING: not set' : 'ok'));

	if ($cfgNetwork[1]['wlanssid'] == 'None') {
		// No SSID
		$wlan0Ip = '';
	} else {
		// Hotspot or SSID
		if ($cfgNetwork[1]['wlanssid'] == 'Activate Hotspot') {
			$wlan0Ip = '';
		} else {
			workerLog('worker: Wireless: timeout up to ' . $_SESSION['ipaddr_timeout'] . ' secs');
			$wlan0Ip = checkForIpAddr('wlan0', $_SESSION['ipaddr_timeout']);
		}

		// If SSID connect fails then auto-activate Hotspot
		if (empty($wlan0Ip)) {
			// Hotspot activation
			workerLog('worker: Wireless: address not assigned');
			workerLog('worker: Wireless: Hotspot activating');
			activateHotspot();
			workerLog('worker: Wireless: timeout up to ' . $_SESSION['ipaddr_timeout'] . ' secs');
			$wlan0Ip = checkForIpAddr('wlan0', $_SESSION['ipaddr_timeout']);
			if (empty($wlan0Ip)) {
				$_SESSION['apactivated'] = false;
				workerLog('worker: Wireless: address not assigned');
			} else {
				$_SESSION['apactivated'] = true;
				$stats = getConnectionStats();
				workerLog('worker: Wireless: Hotspot activated using SSID ' .
					$cfgNetwork[2]['wlanssid'] . ': ' .
					$stats['security'] . ' ' .
					$stats['frequency'] . ' Channel ' .
					$stats['channel']
				);
			}
		} else {
			// SSID connected and IP address assigned
			$_SESSION['apactivated'] = false;
			$stats = getConnectionStats();
			workerLog('worker: Wireless: connect to ' .
				$stats['ssid'] . ': ' .
				$stats['security'] . ' ' .
				$stats['frequency'] . ' Channel ' .
				$stats['channel']
			);
		}

		// Final check for IP address
		if (!empty($wlan0Ip)) {
			logNetworkInfo('wlan0');
		}
	}
}

// Store IP address (prefer wlan0 address)
if (!empty($wlan0Ip)) {
	$_SESSION['ipaddress'] = $wlan0Ip;
	$_SESSION['wlanssid'] = $cfgNetwork[1]['wlanssid'];
} else if (!empty($eth0Ip)) {
	$_SESSION['ipaddress'] = $eth0Ip;
	$_SESSION['wlanssid'] = '';
} else {
	$_SESSION['ipaddress'] = '0.0.0.0';
	$_SESSION['wlanssid'] = '';
	workerLog('worker: No active network interface');
}

// mDNS options
if (!isset($_SESSION['avahi_options'])) {
	$_SESSION['avahi_options'] = 'ipv4ipv6';
}
workerLog('worker: Other');
workerLog('worker: mDNS discover: ' . ($_SESSION['avahi_options'] == 'ipv4ipv6' ? 'IPv4 and IPv6' : 'IPv4-only'));
workerLog('worker: Hotspot proto: ' . strtoupper($_SESSION['approto']));
workerLog('worker: Ext antenna:   ' . ($_SESSION['external_antenna'] == '1' ? 'on' : 'off'));

//
// Do source mounts here instead of after MPD startup section
//

//----------------------------------------------------------------------------//
workerLog('worker: --');
workerLog('worker: -- Music sources');
workerLog('worker: --');
//----------------------------------------------------------------------------//

// USB drives
$mounts = sysCmd('ls -1 /media');
if (empty($mounts)) {
	workerLog('worker: USB drives:     none');
} else {
	foreach ($mounts as $mp) {
		$device = sysCmd('mount | grep "/media/' . $mp . '" | cut -d " " -f 1')[0];
		$format = getDriveFormat($device);
		workerLog('worker: USB drive:      ' . $mp . ' (' . $format . ')');
	}
}
// NVMe drives
$mounts = sqlQuery("SELECT * FROM cfg_source WHERE type = '" . LIB_MOUNT_TYPE_NVME . "'", $dbh);
if ($mounts === true) { // Empty result
	workerLog('worker: NVMe drives:    none');
} else {
	foreach ($mounts as $mp) {
		$device = explode(',', $mp['address'])[0];
		$format = getDriveFormat($device);
		workerLog('worker: NVMe drive:     ' . $mp['name'] . ' (' . $format . ')');
	}
	$result = nvmeSourceMount('mountall');
}
// SATA drives
$mounts = sqlQuery("SELECT * FROM cfg_source WHERE type = '" . LIB_MOUNT_TYPE_SATA . "'", $dbh);
if ($mounts === true) { // Empty result
	workerLog('worker: SATA drives:    none');
} else {
	foreach ($mounts as $mp) {
		$device = explode(',', $mp['address'])[0];
		$format = getDriveFormat($device);
		workerLog('worker: SATA drive:     ' . $mp['name'] . ' (' . $format . ')');
	}
	$result = sataSourceMount('mountall');
}
// NAS sources
$mounts = sqlQuery("SELECT * FROM cfg_source WHERE type in ('" . LIB_MOUNT_TYPE_NFS . "', '" . LIB_MOUNT_TYPE_SMB . "')", $dbh);
if ($mounts === true) { // Empty result
	workerLog('worker: NAS sources:    none');
} else {
	foreach ($mounts as $mp) {
		workerLog('worker: NAS source:     ' . $mp['name'] .
			' (' . ($mp['type'] == LIB_MOUNT_TYPE_SMB ? 'smb' : $mp['type']) . ')');
	}
	$result = nasSourceMount('mountall');
}
// Check NAS mounts
$mounts = sqlQuery("SELECT * FROM cfg_source WHERE type in ('" . LIB_MOUNT_TYPE_NFS . "', '" . LIB_MOUNT_TYPE_SMB . "')", $dbh);
if ($mounts !== true) { // Mounts exist
	foreach ($mounts as $mp) {
		$mountPoint = '/mnt/NAS/' . $mp['name'];
		$maxLoops = 5;
		for ($i = 0; $i < $maxLoops; $i++) {
			//workerLog('worker: Check:          ' . $mountPoint);
			$result = sysCmd('mountpoint ' . $mountPoint)[0];
			if (str_contains($result, 'is a mountpoint')) {
				$msg = 'Status:         ' . $mp['name'] . ' mounted';
				break;
			} else {
				$msg = 'Status:         ' . $mp['name'] . ' mount failed';
			}
			sleep(3);
		}
		workerLog('worker: ' . $msg);
	}
}

//----------------------------------------------------------------------------//
workerLog('worker: --');
workerLog('worker: -- File sharing');
workerLog('worker: --');
//----------------------------------------------------------------------------//

// SMB
// Service file check
$result = sysCmd('systemctl is-enabled wsdd2 smbd nmbd');
if (in_array('enabled', $result)) {
	workerLog('worker: SMB WARNING:       Units wsdd2, smbd, or nmbd have status=enabled');
	workerLog('worker: SMB unit status:   Reset to disabled');
	sysCmd('systemctl disable wsdd2 smbd nmbd');
}
if (!isset($_SESSION['fs_smb_pwd'])) {
	$_SESSION['fs_smb_pwd'] = '';
}
if ($_SESSION['fs_smb'] == 'On') {
	// NOTE: wsdd2 starts smbd
	sysCmd('systemctl start wsdd2 nmbd');
}
// NFS
if ($_SESSION['fs_nfs'] == 'On') {
	sysCmd('systemctl start nfs-server');
}
// DLNA
if ($_SESSION['feat_bitmask'] & FEAT_MINIDLNA) {
	if (isset($_SESSION['dlnasvc']) && $_SESSION['dlnasvc'] == 1) {
		$status = 'on';
		startMiniDlna();
	} else {
		$status = 'off';
	}
} else {
	$status = 'n/a';
}
workerLog('worker: SMB file sharing:  ' . lcfirst($_SESSION['fs_smb']));
workerLog('worker: SMB password:      ' . (empty($_SESSION['fs_smb_pwd']) ? "none" : 'set'));
workerLog('worker: NFS file sharing:  ' . lcfirst($_SESSION['fs_nfs']));
workerLog('worker: DLNA file sharing: ' . $status);

//----------------------------------------------------------------------------//
workerLog('worker: --');
workerLog('worker: -- Audio: detected devices');
workerLog('worker: --');
//----------------------------------------------------------------------------//

// Loopback device
if ($_SESSION['alsa_loopback'] == 'On') {
	sysCmd('modprobe snd-aloop');
} else {
	sysCmd('modprobe -r snd-aloop');
}
// Dummy PCM device
if ($_SESSION['feat_bitmask'] & FEAT_MULTIROOM) {
	if ($_SESSION['multiroom_tx'] == 'On') {
		loadSndDummy();
	}
}
// LADSPA DSP plugins
// Invert polarity
if (!isset($_SESSION['invert_polarity'])) {
	$_SESSION['invert_polarity'] = '0';
}
// Crossfeed
if (!isset($_SESSION['crossfeed'])) {
	$_SESSION['crossfeed'] = 'Off';
}
// Parametric EQ
if (!isset($_SESSION['eqfa12p'])) {
	$_SESSION['eqfa12p'] = 'Off';
}
// USB audio hotplug auto-configure
if (!isset($_SESSION['usb_audio_hotplug'])) {
	$_SESSION['usb_audio_hotplug'] = '0';
}

// Cards
$padLength = 16;
$cards = getAlsaCardIDs();
foreach ($cards as &$card) {
	$card = str_pad($card, $padLength);
}
workerLog('worker: Cards:  0:' . $cards[0] . '1:' . $cards[1]. '2:' . $cards[2]. '3:' . $cards[3]);
workerLog('worker:         4:' . $cards[4] . '5:' . $cards[5]. '6:' . $cards[6]. '7:' . $cards[7]);

// Mixers
$mixers = array();
foreach ($cards as $card) {
	$result = sysCmd('amixer -c ' . $card . ' | awk \'BEGIN{FS="\n"; RS="Simple mixer control"} $0 ~ "pvolume" {print $1}\' | awk -F"\'" \'{print "(" $2 ")";}\'');
	if (in_array('(' . ALSA_DEFAULT_MIXER_NAME_I2S . ')', $result)) {
		$mixerName = '(' . ALSA_DEFAULT_MIXER_NAME_I2S . ')';
	} else {
		$mixerName = (empty($result) || str_contains($result[0], 'Invalid card number')) ? 'none' : $result[0];
	}

	array_push($mixers, str_pad($mixerName, $padLength));
}
workerLog('worker: Mixers: 0:' . $mixers[0] . '1:' . $mixers[1] . '2:' . $mixers[2] . '3:' . $mixers[3]);
workerLog('worker:         4:' . $mixers[4] . '5:' . $mixers[5] . '6:' . $mixers[6] . '7:' . $mixers[7]);

//----------------------------------------------------------------------------//
workerLog('worker: --');
workerLog('worker: -- Audio: configured device');
workerLog('worker: --');
//----------------------------------------------------------------------------//

// Audio device
workerLog('worker: Audio device:  ' . $_SESSION['cardnum'] . ':' . $_SESSION['adevname']);

// Retry if empty card assignment
if (!isset($_SESSION['alsa_empty_retry'])) {
	$_SESSION['alsa_empty_retry'] = 12; // Default = 1 minute (12 x 5 sec sleep)
}
$maxLoops = $_SESSION['alsa_empty_retry'];
$sleepTime = 5;
for ($i = 0; $i < $maxLoops; $i++) {
	$actualCardNum = getAlsaCardNumForDevice($_SESSION['adevname']);
	if ($actualCardNum == ALSA_EMPTY_CARD) {
		workerLog('worker: ALSA card:     is empty, retry ' . ($i + 1));
		sleep($sleepTime);
	} else {
		break;
	}
}

// Configure audio device
if ($actualCardNum == ALSA_EMPTY_CARD) {
	workerLog('worker: ALSA card:     is empty, reconfigure to HDMI 1');
	$hdmi1CardNum = getAlsaCardNumForDevice(PI_HDMI1);
	$devCache = checkOutputDeviceCache(PI_HDMI1, $hdmi1CardNum);
	// Update configuration
	phpSession('write', 'adevname', PI_HDMI1);
	phpSession('write', 'cardnum', $hdmi1CardNum);
	sqlUpdate('cfg_mpd', $dbh, 'device', $hdmi1CardNum);
	phpSession('write', 'alsa_output_mode', 'iec958');
	phpSession('write', 'alsavolume_max', $devCache['alsa_max_volume']);
	sqlUpdate('cfg_mpd', $dbh, 'mixer_type', $devCache['mpd_volume_type']);
	updMpdConf();
	workerLog('worker: MPD config:    updated');
} else if ($actualCardNum == $_SESSION['cardnum']) {
	workerLog('worker: ALSA card:     has not been reassigned');
	if (isHDMIDevice($_SESSION['adevname'])) {
		phpSession('write', 'alsa_output_mode', 'iec958');
		workerLog('worker: MPD config:    updated (iec958 device)');
	}
	if ($_SESSION['adevname'] != TRX_SENDER_NAME) {
		updMpdConf();
	}
} else {
	workerLog('worker: ALSA card:     has been reassigned to ' . $actualCardNum . ' from ' . $_SESSION['cardnum']);
	phpSession('write', 'cardnum', $actualCardNum);
	sqlUpdate('cfg_mpd', $dbh, 'device', $actualCardNum);
	if ($_SESSION['multiroom_tx'] == 'On') {
		workerLog('worker: MPD config:    update not needed (trx sender on)');
	} else {
		updMpdConf();
		workerLog('worker: MPD config:    updated');
	}
}

// Audio output interface
$audioOutput = getAudioOutputIface($_SESSION['cardnum']);
workerLog('worker: ALSA output:   ' . strtoupper($audioOutput));

// ALSA output mode
workerLog('worker: ALSA mode:     ' . ALSA_OUTPUT_MODE_NAME[$_SESSION['alsa_output_mode']] . ' (' . $_SESSION['alsa_output_mode'] . ')');
// ALSA mixer
phpSession('write', 'amixname', getAlsaMixerName($_SESSION['adevname']));
workerLog('worker: ALSA mixer:    ' . ($_SESSION['amixname'] == 'none' ? 'none exists' : $_SESSION['amixname']));
// Drop a stray softvol control left under the simple mixer name by an earlier release.
// ALSA restores it at boot, where it shadows the hardware control. Only application
// created controls are removed, so a hardware element is never touched.
if ($_SESSION['amixname'] != 'none') {
	sysCmd('alsactl clean ' . $_SESSION['cardnum'] . ' "name=\'' . $_SESSION['amixname'] . '\'"');
	sysCmd('alsactl store ' . $_SESSION['cardnum']);
}
// HDMI mixer initialize (after first boot a test signal needs to be sent to "register" the mixer with ALSA)
if ($_SESSION['alsa_output_mode'] == 'iec958') {
	$result = getAlsaVolume($_SESSION['amixname']);
	if ($result == 'none') {
		sysCmd('speaker-test -c 2 -s 2 -r 48000 -F S16_LE -X -f 24000 -t sine -l 1');
		sysCmd('/var/www/util/vol.sh 0');
		$result = getAlsaVolume($_SESSION['amixname']);
		if ($result == 'none') {
			workerLog('worker: ALSA init:     no audio device was detected');
		} else {
			workerLog('worker: ALSA init:     mixer initialized');
		}
	}
}
// ALSA volume
$result = getAlsaVolume($_SESSION['amixname']);
if ($result == 'none') {
	phpSession('write', 'alsavolume', 'none');
} else {
	sysCmd('amixer sset ' . '"' . $_SESSION['amixname'] . '"' . ' on' );
	phpSession('write', 'alsavolume', $result);
}
if ($_SESSION['alsavolume'] != 'none') {
	if ($_SESSION['mpdmixer'] != 'hardware') {
		setALSAVolTo0dB($_SESSION['alsavolume_max']);
	}
	$result = getAlsaVolume($_SESSION['amixname']);
	$alsaVolStr = $result . '%';
	$result = getAlsaVolumeDb($_SESSION['amixname']);
	$alsaVolStr .= ' (' . $result . ')';
} else {
	$alsaVolStr = 'controller not detected';
}
workerLog('worker: ALSA volume:   ' . $alsaVolStr);
// ALSA max volume
workerLog('worker: ALSA maxvol:   ' . $_SESSION['alsavolume_max'] . '%');
// ALSA loopback
workerLog('worker: ALSA loopback: ' . lcfirst($_SESSION['alsa_loopback']));
// DAC quiet start: keep the udev prime rule in sync with the DB setting
applyDacPrime($_SESSION['dac_prime'] ?? '0');
workerLog('worker: DAC prime: ' . (($_SESSION['dac_prime'] ?? '0') == '1' ? 'on' : 'off'));
// ALSA dummy PCM
workerLog('worker: ALSA dummyPCM: ' . lcfirst($_SESSION['multiroom_tx']));
// MPD mixer
$mixerType = ucfirst($_SESSION['mpdmixer']);
$mixerType = CamillaDSP::isMPD2CamillaDSPVolSyncEnabled() ? 'CamillaDSP' : $mixerType;
$mixerType = $mixerType == 'None' ? 'Fixed (0dB)' : $mixerType;
workerLog('worker: MPD mixer      ' . $mixerType);
// Ensure mpdmixer_local = mpdmixer
if ($_SESSION['audioout'] == 'Local') {
	phpSession('write', 'mpdmixer_local', $_SESSION['mpdmixer']);
}
// Audio formats
if ($cards[$_SESSION['cardnum']] == ALSA_EMPTY_CARD) {
	workerLog('worker: Audio formats: WARNING: card ' . $_SESSION['cardnum'] . ' is empty');
} else {
	$_SESSION['audio_formats'] = sysCmd('moodeutl -f')[0];
	workerLog('worker: Audio formats: ' . $_SESSION['audio_formats']);
}
// CamillaDSP
if (!isset($_SESSION['camilladsp_volume_range'])) {
	$_SESSION['camilladsp_volume_range'] = '60';
}
if (!isset($_SESSION['usb_otg_mode'])) {
	$_SESSION['usb_otg_mode'] = '0';
}
$cdsp = new CamillaDsp($_SESSION['camilladsp'], $_SESSION['cardnum'], $_SESSION['camilladsp_quickconv']);
$cdsp->selectConfig($_SESSION['camilladsp']);
if ($_SESSION['cdsp_fix_playback'] == 'Yes' ) {
	$cdsp->setPlaybackDevice($_SESSION['cardnum'], $_SESSION['alsa_output_mode']);
}
$cdspCaptureFormat = $cdsp->getCamillaDspFormat('capture');
$cdspPlaybackFormat = $cdsp->getCamillaDspFormat('playback');
unset($cdsp);
workerLog('worker: CamillaDSP:    ' . rtrim($_SESSION['camilladsp'], '.yml'));
workerLog('worker: CDSP formats:  ' . 'C:' . $cdspCaptureFormat . ', P:' . $cdspPlaybackFormat);
workerLog('worker: CDSP volume:   ' . CamillaDSP::getCDSPVol() . 'dB');
workerLog('worker: CDSP volrange: ' . $_SESSION['camilladsp_volume_range'] . 'dB');
workerLog('worker: CDSP usb otg:  ' . ($_SESSION['usb_otg_mode'] == '1' ? 'on' : 'off'));

//----------------------------------------------------------------------------//
workerLog('worker: --');
workerLog('worker: -- Audio: custom configs');
workerLog('worker: --');
//----------------------------------------------------------------------------//

// Allo Piano 2.1 config
if ($_SESSION['i2sdevice'] == 'Allo Piano 2.1 Hi-Fi DAC') {
	$dualMode = sysCmd('/var/www/util/sysutil.sh get-piano-dualmode');
	$subMode = sysCmd('/var/www/util/sysutil.sh get-piano-submode');
	// Determine output mode
	if ($dualMode[0] != 'None') {
		$outputMode = $dualMode[0];
	} else {
		$outputMode = $subMode[0];
	}
	workerLog('worker: Allo Piano2.1: mode set to ' . $outputMode);
	// Workaround: Send brief inaudible signal to initialize volume
	sysCmd('amixer -M -c ' . $_SESSION['cardnum'] . ' sset "Master" 0');
	sysCmd('speaker-test -Ddefault:PianoDACPlus -c 2 -s 2 -r 48000 -F S16_LE -X -f 24000 -t sine -l 1');
	$msg = 'detected, volume initialized';
} else {
	$msg = 'not detected, skipped';
}
workerLog('worker: Allo Piano 2.1: ' . $msg);

// Allo Boss 2
// OLED
if (!empty(sysCmd('grep "boss2" /etc/rc.local')[0])) {
	// Allow rc.local script time to exit after starting worker.php
	sleep(1);
	// Remove Allo installer lines from rc.local because we use systemd
	sysCmd('sed -i /boss2/d /etc/rc.local');
	workerLog('worker: Allo Boss 2:    3rd party OLED script removed from rc.local');
}
// DAC
if ($_SESSION['i2sdevice'] == 'Allo Boss 2 DAC') {
	if (file_exists($_SESSION['home_dir'] . '/boss2oled_no_load')) {
		$msg = 'detected, OLED script not started (boss2oled_no_load)';
	} else {
		sysCmd('systemctl start boss2oled');
		$msg = 'detected, OLED script started';
	}
} else {
	$msg = 'not detected, skipped';
}
workerLog('worker: Allo Boss 2:    ' . $msg);

// IQaudIO Amp+/DigiAmp+
if ($_SESSION['i2sdevice'] == 'IQaudIO Pi-AMP+') {
	sysCmd('/var/www/util/sysutil.sh unmute-pi-ampplus');
	$msg = 'IQaudIO AMP+:   unmuted';
} else if ($_SESSION['i2sdevice'] == 'IQaudIO Pi-DigiAMP+') {
	sysCmd('/var/www/util/sysutil.sh unmute-pi-digiampplus');
	$msg = 'IQaudIO DAMP+:  unmuted';
} else {
	$msg = 'IQaudIO *AMP+:  not detected, skipped';
}
workerLog('worker: ' . $msg);
// Raspberry Pi DigiAmp+
if ($_SESSION['i2sdevice'] == 'Raspberry Pi DigiAMP+') {
	sysCmd('/var/www/util/sysutil.sh unmute-pi-digiampplus');
	$msg = 'RPi DigiAMP+:   unmuted';
} else {
	$msg = 'RPi DigiAMP+:   not detected, skipped';
}
workerLog('worker: ' . $msg);

//----------------------------------------------------------------------------//
workerLog('worker: --');
workerLog('worker: -- MPD startup');
workerLog('worker: --');
//----------------------------------------------------------------------------//

// MPD conf checks
if (!file_exists('/etc/mpd.conf')) {
	// Missing mpd.conf (rare)
	workerLog('worker: MPD config:         WARNING: mpd.conf missing, creating it');
	updMpdConf();
} else {
	// First boot or mangled file
	$lines = file(MPD_CONF);
	if (!str_contains($lines[1], 'This file is managed by moOde')) {
		workerLog('worker: MPD config:         Creating managed mpd.conf');
		updMpdConf();
	}
}

// Database update file count
if (!isset($_SESSION['mpd_dbupdate_count'])) {
	$_SESSION['mpd_dbupdate_count'] = 0;
}
// Database regen file count
if (!isset($_SESSION['mpd_dbregen_count'])) {
	$_SESSION['mpd_dbregen_count'] = 0;
}
// Database analyze file count
if (!isset($_SESSION['mpd_dbanalyze_count'])) {
	$_SESSION['mpd_dbanalyze_count'] = 0;
}
// MPD HTTP local audio out option
if (!isset($_SESSION['mpd_httpd_local_audio'])) {
	$_SESSION['mpd_httpd_local_audio'] = '1'; // Default is on
}

// Start MPD
sysCmd("systemctl start mpd");
workerLog('worker: MPD service:        started');
$sock = openMpdSock('localhost', 6600);
workerLog($sock === false ?
	'worker: MPD port 6600:      CRITICAL ERROR: Connection to MPD failed' :
	'worker: MPD port 6600:      accepting connections');
// Ensure valid MPD output config
$mpdOutput = configMpdOutput();
sysCmd('mpc enable only "' . $mpdOutput .'"');
setMpdHttpd();
// Report MPD outputs
$mpdOutputs = getMpdOutputs($sock);
foreach ($mpdOutputs as $mpdOutput) {
	workerLog('worker: MPD ' . $mpdOutput);
}
// MPD volumes
// Input select (Analog or S/PDIF) or MPD volume
if (in_array($_SESSION['i2sdevice'], INP_SELECT_DEVICES)) {
 	if ($_SESSION['audioin'] == 'Local') {
		$volKnob = $_SESSION['volknob_mpd'] != '-1' ? $_SESSION['volknob_mpd'] : $_SESSION['volknob'];
	} else {
		$volKnob = $_SESSION['volknob_preamp'];
	}
} else {
	$volKnob = $_SESSION['volknob_mpd'] != '-1' ? $_SESSION['volknob_mpd'] : $_SESSION['volknob'];
	phpSession('write', 'volknob_mpd', '-1');
	phpSession('write', 'volknob_preamp', '0');
}
sysCmd('/var/www/util/vol.sh ' . $volKnob);
workerLog('worker: MPD volume:         ' . $volKnob);
workerLog('worker: Saved MPD vol:      ' . $_SESSION['volknob_mpd']);
workerLog('worker: Saved SRC vol:      ' . $_SESSION['volknob_preamp']);
// MPD crossfade
if (!isset($_SESSION['mpdcrossfade'])) {
	$_SESSION['mpdcrossfade'] = '0';
}
workerLog('worker: MPD crossfade:      ' . ($_SESSION['mpdcrossfade'] == '0' ? 'off' : $_SESSION['mpdcrossfade'] . ' secs'));
sendMpdCmd($sock, 'crossfade ' . $_SESSION['mpdcrossfade']);
$resp = readMpdResp($sock);
// Ignore CUE files
setMpdIgnore($_SESSION['cuefiles_ignore'], 'cue');
workerLog('worker: MPD ignore CUE:     ' . ($_SESSION['cuefiles_ignore'] == '1' ? 'yes' : 'no'));
// Ignore Moode files
setMpdIgnore($_SESSION['moodefiles_ignore'], 'moode');
workerLog('worker: MPD ignore Moode:   ' . ($_SESSION['moodefiles_ignore'] == '1' ? 'yes' : 'no'));
// On first boot update /mnt/OSDISK dir to pick up Stereo Test file and then clear/load Default Playlist
if ($_SESSION['first_use_help'] == 'y,y,y') {
	sendMpdCmd($sock, 'update OSDISK');
	$resp = readMpdResp($sock);
	workerLog('worker: MPD first boot:     OSDISK scanned');
	sleep(1);
	sendMpdCmd($sock, 'clear');
	$resp = readMpdResp($sock);
	sendMpdCmd($sock, 'load "Default Playlist"');
	$resp = readMpdResp($sock);
	workerLog('worker: MPD first boot:     default playlist loaded');
}
// MPD/CamillaDSP volume sync
workerLog('worker: MPD CDSP volsync:   ' . lcfirst($_SESSION['camilladsp_volume_sync']));
$serviceCmd = CamillaDSP::isMPD2CamillaDSPVolSyncEnabled() ? 'start' : 'stop';
sysCmd('systemctl ' . $serviceCmd .' mpd2cdspvolume');
workerLog('worker: Database stats:     ' .
	(str_contains($_SESSION['mpd_dbanalyze_count'], 'Artists') ?
	$_SESSION['mpd_dbanalyze_count'] : 'Use ANALYZE for counts')
);

//
// Source mount section was here
//

//----------------------------------------------------------------------------//
workerLog('worker: --');
workerLog('worker: -- Feature availability');
workerLog('worker: --');
//----------------------------------------------------------------------------//

// Configure input select
if ($_SESSION['feat_bitmask'] & FEAT_INPSOURCE) {
	$status = 'available';
	$source = $_SESSION['audioin'] == 'Local' ? 'MPD' : $_SESSION['audioin'];
	$output = $_SESSION['adevname'];
	$status .= ', Source: ' . $source . ', Output: ' . $output;
	if (in_array($_SESSION['i2sdevice'], INP_SELECT_DEVICES)) {
		setAudioIn($_SESSION['audioin']);
	}
} else {
	$status = 'n/a';
}
workerLog('worker: Input select:    ' . $status);

// Bluetooth session vars
$status = 'session vars ok';
if (!isset($_SESSION['bt_pairing_confirm'])) {
	$status = 'session vars created';
	$_SESSION['bt_pairing_confirm'] = '1';
}
// Keep the agent's capability file in step with the setting before it is started.
applyBtPairingConfirm($_SESSION['bt_pairing_confirm']);
// ALSA/CDSP max volumes
if (!isset($_SESSION['alsavolume_max_bt'])) {
	$_SESSION['alsavolume_max_bt'] = $_SESSION['alsavolume_max'];
}
if (!isset($_SESSION['cdspvolume_max_bt'])) {
	$_SESSION['cdspvolume_max_bt'] = '0';
}
// SBC quality
if (!isset($_SESSION['bluez_sbc_quality'])) {
	$_SESSION['bluez_sbc_quality'] = 'xq+';
}
// Controller mode
if (!isset($_SESSION['bluez_controller_mode'])) {
	$_SESSION['bluez_controller_mode'] = 'dual';
}
workerLog('worker: Bluetooth:       ' . $status);
// Start bluetooth controller (and pairing agent)
if ($_SESSION['feat_bitmask'] & FEAT_BLUETOOTH) {
	if (isset($_SESSION['btsvc']) && $_SESSION['btsvc'] == 1) {
		$status = startBluetooth();
	} else {
		$status = 'available';
	}
} else {
	$status = 'n/a';
}
$status .= ', Pair confirm: ' . ($_SESSION['bt_pairing_confirm'] == '1' ? 'On' : 'Off');
$status .= ', ALSA/CDSP max: ' . $_SESSION['alsavolume_max_bt'] . '%/' . $_SESSION['cdspvolume_max_bt'] . 'dB';
$status .= ', Transport: ' . $_SESSION['bluez_controller_mode'];
workerLog('worker: Bluetooth:       ' . $status);

// Start airplay renderer
if ($_SESSION['feat_bitmask'] & FEAT_AIRPLAY) {
	if (!isset($_SESSION['airplaysvc_type'])) {
		$_SESSION['airplaysvc_type'] = '2';
	}
	if (isset($_SESSION['airplaysvc']) && $_SESSION['airplaysvc'] == 1) {
		$status = 'started';
		startAirPlay();
	} else {
		$status = 'available';
	}
	$status = $status . ', protocol: ' . $_SESSION['airplaysvc_type'];
} else {
	$status = 'n/a';
}
workerLog('worker: AirPlay:         ' . $status);

// Start Spotify Connect renderer
if ($_SESSION['feat_bitmask'] & FEAT_SPOTIFY) {
	if (isset($_SESSION['spotifysvc']) && $_SESSION['spotifysvc'] == 1) {
		$status = 'started';
		startSpotify();
	} else {
		$status = 'available';
	}
} else {
	$status = 'n/a';
}
workerLog('worker: Spotify Connect: ' . $status);

// Start Qobuz Connect renderer
if ($_SESSION['feat_bitmask'] & FEAT_QOBUZ) {
	// Set track cache based on physical memory
	$memMb = sysCmd('/var/www/util/pirev.py --mem_mb')[0];
	$cacheToDisk = $memMb < 2048 ? 'true' : 'false';
	sqlQuery("UPDATE cfg_qobuz SET value='" . $cacheToDisk . "' WHERE param='cache_to_disk'", $dbh);
	if (isset($_SESSION['qobuzsvc']) && $_SESSION['qobuzsvc'] == 1) {
		$status = 'started';
		startQobuz();
	} else {
		$status = 'available';
	}
} else {
	$status = 'n/a';
}
workerLog('worker: Qobuz Connect:   ' . $status);

// Start Spotify Soloist renderer
if ($_SESSION['feat_bitmask'] & FEAT_SOLOIST) {
	sysCmd('touch ' . SOLOIST_KEY_FILE);
	sysCmd('chown www-data:www-data ' . SOLOIST_KEY_FILE);
	sysCmd('chmod 0600 ' . SOLOIST_KEY_FILE);
	if (isset($_SESSION['soloistsvc']) && $_SESSION['soloistsvc'] == 1) {
		$status = 'started';
		startSoloist();
	} else {
		$status = 'available';
	}
} else {
	$status = 'n/a';
}
workerLog('worker: Spotify Soloist: ' . $status);

// Start Squeezelite renderer
if ($_SESSION['feat_bitmask'] & FEAT_SQUEEZELITE) {
	if (isset($_SESSION['slsvc']) && $_SESSION['slsvc'] == 1) {
		$status = 'started';
		cfgSqueezelite();
		startSqueezeLite();
	} else {
		$status = 'available';
	}
} else {
	$status = 'n/a';
}
workerLog('worker: Squeezelite:     ' . $status);

// Start UPnP renderer
if ($_SESSION['feat_bitmask'] & FEAT_UPMPDCLI) {
	if (isset($_SESSION['upnpsvc']) && $_SESSION['upnpsvc'] == 1) {
		$status = 'started';
		startUPnP();
	} else {
		$status = 'available';
	}
} else {
	$status = 'n/a';
}
workerLog('worker: UPnP client:     ' . $status);

// Plexamp install check
if (file_exists('/home/' . $_SESSION['user_id'] . '/plexamp/js/index.js') === true) {
	$_SESSION['plexamp_installed'] = 'yes';
} else {
	$_SESSION['plexamp_installed'] = 'no';
}
// Start Plexamp renderer
if ($_SESSION['feat_bitmask'] & FEAT_PLEXAMP) {
	if ($_SESSION['plexamp_installed'] == 'yes') {
		sysCmd("sed -i '/User=/c \User=" . $_SESSION['user_id'] . "' /etc/systemd/system/plexamp.service");
		sysCmd("sed -i '/WorkingDirectory=/c \WorkingDirectory=/home/" . $_SESSION['user_id'] . "/plexamp' /etc/systemd/system/plexamp.service");
		sysCmd("sed -i '/ExecStart=/c \ExecStart=/usr/bin/node /home/" . $_SESSION['user_id'] . "/plexamp/js/index.js' /etc/systemd/system/plexamp.service");
		if (isset($_SESSION['pasvc']) && $_SESSION['pasvc'] == 1) {
			$status = 'started';
			startPlexamp();
		} else {
			$status = 'available';
		}
	} else {
		$status = 'not installed';
	}
} else {
	$status = 'n/a';
}
if (!isset($_SESSION['alsavolume_max_pa'])) {
	$_SESSION['alsavolume_max_pa'] = $_SESSION['alsavolume_max'];
}
$status .= ', ALSA maxvol: ' . $_SESSION['alsavolume_max_pa'] . '%';
workerLog('worker: Plexamp:         ' . $status);

// RoonBridge install/systemd check
if (file_exists('/opt/RoonBridge/start.sh') === true) {
	$_SESSION['roonbridge_installed'] = 'yes';
	if (sysCmd('systemctl is-enabled roonbridge')[0] == 'enabled') {
		sysCmd('systemctl disable roonbridge');
		sysCmd('systemctl stop roonbridge');
	}
} else {
	$_SESSION['roonbridge_installed'] = 'no';
}
// Start RoonBridge renderer
if ($_SESSION['feat_bitmask'] & FEAT_ROONBRIDGE) {
	if ($_SESSION['roonbridge_installed'] == 'yes') {
		if (isset($_SESSION['rbsvc']) && $_SESSION['rbsvc'] == 1) {
			$status = 'started';
			startRoonBridge();
		} else {
			$status = 'available';
		}
	} else {
		$status = 'not installed';
	}
} else {
	$status = 'n/a';
}
workerLog('worker: RoonBridge:      ' . $status);

// Start Multiroom audio
if ($_SESSION['feat_bitmask'] & FEAT_MULTIROOM) {
	// Sender
	if (isset($_SESSION['multiroom_tx']) && $_SESSION['multiroom_tx'] == 'On') {
		$statusTx = 'started';
		startMultiroomSender();
		// No need for db display since each individual Receiver has its own volume
		phpSession('write', 'volume_db_display', '0');
	} else {
		$statusTx = 'available';
	}
	// Receiver
	if (isset($_SESSION['multiroom_rx']) && $_SESSION['multiroom_rx'] == 'On') {
		$statusRx = 'started';
		startMultiroomReceiver();
	} else {
		$statusRx = 'available';
	}
	// Status
	if ($statusTx == 'available' && $statusRx == 'available') {
		$status = 'available';
	} else if ($statusTx == 'started' && $statusRx == 'started') {
		// NOTE: Having both Tx and Rx running on the same host is not supported but may be in the future
		$status = 'started sender and receiver';
	} else if ($statusTx == 'started') {
		$status = 'started sender';
	} else {
		$status = 'started receiver';
	}
} else {
	$status = 'n/a';
}
workerLog('worker: Multiroom:       ' . $status);
if ($statusTx == 'started') {
	if ($_SESSION['rx_hostnames'] != '-1') {
		if (empty(trim($_SESSION['rx_hostnames']))) {
			workerLog('worker: Receivers:       no receivers found');
		} else {
			workerLog('worker: Receivers:       ' .
				$_SESSION['rx_hostnames'] . '|' . str_replace(' ', ', ', $_SESSION['rx_addresses']));
		}
	} else {
		workerLog('worker: Receivers:       discovery has not been run');
	}
}

// Start GPIO button handler
if ($_SESSION['feat_bitmask'] & FEAT_GPIO) {
	if (!isset($_SESSION['gpio_svc'])) {
		$_SESSION['gpio_svc'] = '0';
	}
	if ($_SESSION['gpio_svc'] == '1') {
		$status = 'started';
		startGpioBtnHandler();
	} else {
		$status = 'available';
	}
} else {
	$status = 'n/a';
}
workerLog('worker: GPIO buttons:    ' . $status);

// Start stream recorder
if ($_SESSION['feat_bitmask'] & FEAT_RECORDER) {
	if ($_SESSION['recorder_status'] == 'Not installed') {
		$status = 'not installed';
	} else if ($_SESSION['recorder_status'] == 'On') {
		$status = 'started';
		sysCmd('mpc enable "' . STREAM_RECORDER . '"');
	} else {
		$status = 'available';
	}
} else {
	$status = 'n/a';
}
workerLog('worker: Stream recorder: ' . $status);

//----------------------------------------------------------------------------//
workerLog('worker: --');
workerLog('worker: -- Security');
workerLog('worker: --');
//----------------------------------------------------------------------------//

// Start Web SSH server
if (!isset($_SESSION['shellinabox'])) {
	$_SESSION['shellinabox'] = '0';
} else if ($_SESSION['shellinabox'] == '1') {
	sysCmd('systemctl start shellinabox');
}
workerLog('worker: Web SSH server:    ' . ($_SESSION['shellinabox'] == '1' ? 'on' : 'off'));

// XSS detection
if (!isset($_SESSION['xss_detect'])) {
	$_SESSION['xss_detect'] = 'off';
}
workerLog('worker: XSS detection:     ' . $_SESSION['xss_detect']);

// HTTPS mode
if ($_SESSION['feat_bitmask'] & FEAT_HTTPS) {
	if (!isset($_SESSION['nginx_https_only'])) {
		$_SESSION['nginx_https_only'] = '0';
		$_SESSION['nginx_cert_type'] = 'automatic';
		$_SESSION['nginx_hsts_policy'] = '0';
	}
	if ($_SESSION['nginx_https_only'] == '1') {
		$status = 'started';
		if (!file_exists('/etc/ssl/certs/moode.crt')) {
			$status .= ', CRITICAL ERROR: No certificate file found';
		} else {
			$cmd = 'openssl x509 -text -noout -in /etc/ssl/certs/moode.crt | grep "Subject: CN" | cut -d "=" -f 2';
			$CN = trim(sysCmd($cmd)[0]);
			// Check for host name change
			if ($CN != $_SESSION['hostname'] . '.local') {
				if ($_SESSION['nginx_cert_type'] == 'automatic') {
					sysCmd('/var/www/util/gen-cert.sh');
					sysCmd('systemctl restart nginx');
					$status .= ', Self-signed cert created for host: ' . $_SESSION['hostname'];
				} else {
					$status .= ', WARNING: Manually created cert exists but CN does not match host: ' . $_SESSION['hostname'];
				}
			} else {
				$status .= ', Using ' . ucfirst($_SESSION['nginx_cert_type']) . ' cert for host: ' . $_SESSION['hostname'];
			}
		}
	} else {
		$status = 'available';
	}
} else {
	$status = 'n/a';
}
workerLog('worker: HTTPS mode:        ' . $status);

//----------------------------------------------------------------------------//
workerLog('worker: --');
workerLog('worker: -- Peripherals');
workerLog('worker: --');
//----------------------------------------------------------------------------//

// Attached display
// Set symlink chromium -> chromium-browser v126
sysCmd('ln -s /usr/bin/chromium-browser /usr/local/bin/chromium');
// Reapply service file and xinitrc user settings
// - UserID
sysCmd("sed -i '/User=/c \User=" . $_SESSION['user_id'] . "' /lib/systemd/system/localdisplay.service");
// - Cursor
if (!isset($_SESSION['scn_cursor'])) {
	$_SESSION['scn_cursor'] = '0'; // Off
}
$param = $_SESSION['scn_cursor'] == '0' ? ' -- -nocursor' : '';
sysCmd('sed -i "/ExecStart=/c\ExecStart=/usr/bin/xinit' . $param . '" /lib/systemd/system/localdisplay.service');
// - Host address
if (0 === preg_match('/^((?!:\d+).)*$/', $_SESSION['local_display_url'])) {
	phpSession('write', 'local_display_url', DEFAULT_WEBUI_DISPLAY_URL);
	workerLog('worker: WARNING:          Invalid Target URL: Reset to default');
}
$kioskUrl = $_SESSION['local_display_url'];
$kioskUrl .= (strpos($kioskUrl, '?') === false ? '?' : '&') . 'kiosk=1';
sysCmdSed('s|--app.*|--app="' . addcslashes(addcslashes($kioskUrl, '"\\$`'), "\\&|\n") . '" \\\\|', $_SESSION['home_dir'] . '/.xinitrc');
// - Screen blank interval
if (!isset($_SESSION['scn_blank'])) {
	$_SESSION['scn_blank'] = '600'; // 10 mins
}
setScreenBlankTimeout($_SESSION['scn_blank']);
// - Disable GPU
if (!isset($_SESSION['disable_gpu_chromium'])) {
	$_SESSION['disable_gpu_chromium'] = 'off';
}
$value = $_SESSION['disable_gpu_chromium'] == 'on' ? ' --disable-gpu' : '';
sysCmd("sed -i 's/--kiosk.*/--kiosk" . $value . "/' ". $_SESSION['home_dir'] . '/.xinitrc');
// - DSI screen type (Pi Touch/Touch2)
if (!isset($_SESSION['dsi_scn_type'])) {
	$_SESSION['dsi_scn_type'] = 'none';
}
// - DSI screen brightness
if (!isset($_SESSION['dsi_scn_brightness'])) {
	$_SESSION['dsi_scn_brightness'] = '255';
}
updDSIScnBrightness($_SESSION['dsi_scn_type'], $_SESSION['dsi_scn_brightness']);
sysCmd('systemctl daemon-reload');

// Create Peppy FIFO pipes
createPeppyFifoPipes();

// Start local display
$cfgDir = $_SESSION['home_dir'] . '/.config';
if (file_exists($cfgDir)) {
	$chownUser = $_SESSION['user_id'] . ':' . $_SESSION['user_id'];
	$result = sysCmd('stat -c %G":"%U ' . $cfgDir . ' | grep "' . $chownUser .'"');
	if (empty($result)) {
		sysCmd('chown '  . $chownUser . ' ' . $cfgDir);
		$cfgStatus = 'ownership changed to ' . $chownUser;
	} else {
		$cfgStatus = 'directory ok';
	}
} else {
	$cfgStatus = 'directory ' . $cfgDir . ' does not exist';
}
if ($_SESSION['local_display'] == '1' || $_SESSION['peppy_display'] == '1') {
	if ($_SESSION['peppy_display'] == '1') {
		$_SESSION['enable_peppyalsa'] = '1';
	}
	startLocalDisplay();
}
// Not gated on peppy_display: that only says which screen touchmon is showing right now
// (it swaps to the WebUI whenever playback stops), while the meter can come back at the
// next track. Follow the ALSA chain instead, like updAudioOutAndBtOutConfs() does.
if ($_SESSION['peppy_display'] == '1' || $_SESSION['enable_peppyalsa'] == '1') {
	startPeppyGainMon();
}

// WebUI display
workerLog('worker: WebUI display:    ' . ($_SESSION['local_display'] == '1' ? 'on' : 'off'));
workerLog('worker: Target url:       ' . $_SESSION['local_display_url']);
workerLog('worker: Chromium ver:     ' . sysCmd('moodeutl --chromiumrel')[0]);
workerLog('worker: Chromium cfg:     ' . $cfgStatus);
workerLog('worker: Disable GPU:      ' . $_SESSION['disable_gpu_chromium']);
workerLog('worker: --');
// Peppy display
workerLog('worker: Peppy display:    ' . ($_SESSION['peppy_display'] == '1' ? 'on' : 'off'));
workerLog('worker: Peppy disp type:  ' . $_SESSION['peppy_display_type']);
$result = sysCmd('cat /etc/peppymeter/config.txt | grep "meter = \|meter.folder = " | cut -d"=" -f2');
workerLog('worker: Meter(s):         ' . (empty(trim($result[0])) ? 'Not set' : trim($result[0])));
workerLog('worker: Meter folder:     ' . trim($result[1]));
$result = sysCmd('cat /etc/peppyspectrum/config.txt | grep "spectrum = \|spectrum.folder = " | cut -d"=" -f2');
workerLog('worker: Spectrum(s):      ' . (empty(trim($result[0])) ? 'Not set' : trim($result[0])));
workerLog('worker: Spectrum folder:  ' . trim($result[1]));
workerLog('worker: PeppyALSA driver: ' . ($_SESSION['enable_peppyalsa'] == '1' ? 'on' : 'off'));

workerLog('worker: --');
// General display settings
workerLog('worker: Screen blank      ' . $_SESSION['scn_blank'] . ' secs');
workerLog('worker: Wake on play      ' . ($_SESSION['wake_display'] == '1' ? 'on' : 'off'));
workerLog('worker: Screen cursor     ' . ($_SESSION['scn_cursor'] == '1' ? 'on' : 'off'));
// On-screen keyboard ('Enable' is the text on the button)
if (!isset($_SESSION['on_screen_kbd'])) {
	$_SESSION['on_screen_kbd'] = 'Enable';
}
workerLog('worker: On-screen kbd:    ' . ($_SESSION['on_screen_kbd'] == 'Enable' ? 'off' : 'on'));
workerLog('worker: HDMI port:        ' . 'HDMI-1');
workerLog('worker: HDMI orientation: ' . $_SESSION['hdmi_scn_orient']);
// HDMI CEC control
workerLog('worker: HDMI CEC control: ' . $_SESSION['hdmi_cec']);
if (!isset($_SESSION['hdmi_cec_ver'])) {
	$_SESSION['hdmi_cec_ver'] = '2.0';
}
workerLog('worker: HDMI CEC version: ' . $_SESSION['hdmi_cec_ver']);
// HDMI enable 4k 60Hz (Pi-4 only)
if (!isset($_SESSION['hdmi_enable_4kp60'])) {
	$_SESSION['hdmi_enable_4kp60'] = 'off';
}
workerLog('worker: HDMI 4K 60Hz:     ' . $_SESSION['hdmi_enable_4kp60']);
// DSI settings
workerLog('worker: DSI scn type:     ' . $_SESSION['dsi_scn_type']);
workerLog('worker: DSI port:         ' . $_SESSION['dsi_port']);
workerLog('worker: DSI brightness:   ' . $_SESSION['dsi_scn_brightness']);
workerLog('worker: DSI rotate:       ' . $_SESSION['dsi_scn_rotate']);
workerLog('worker: --');
// Start Triggerhappy / USB volume knob
if (!isset($_SESSION['usb_volknob'])) {
	$_SESSION['usb_volknob'] = '0';
}
if ($_SESSION['usb_volknob'] == '1') {
	sysCmd('systemctl enable triggerhappy');
	sysCmd('systemctl start triggerhappy');
} else {
	sysCmd('systemctl stop triggerhappy');
	sysCmd('systemctl disable triggerhappy');
}
workerLog('worker: Triggerhappy:     ' . ($_SESSION['usb_volknob'] == '1' ? 'on' : 'off'));
// Start rotary encoder
if (!isset($_SESSION['rotaryenc'])) {
	$_SESSION['rotaryenc'] = '0';
}
sysCmd('sed -i "/ExecStart/c\ExecStart=' . '/var/www/daemon/rotenc.py ' . $_SESSION['rotenc_params'] . '"' . ' /lib/systemd/system/rotenc.service');
if ($_SESSION['rotaryenc'] == '1') {
	sysCmd('systemctl start rotenc');
}
workerLog('worker: Rotary encoder:   ' . ($_SESSION['rotaryenc'] == '1' ? 'on' : 'off'));
workerLog('worker: Encoder params:   ' . $_SESSION['rotenc_params']);
// GPIO buttons
workerLog('worker: GPIO buttons:     ' . ($_SESSION['gpio_svc'] == '1' ? 'on' : 'off'));
// Start LCD updater engine
if (!isset($_SESSION['lcdup'])) {
	$_SESSION['lcdup'] = '0';
}
if ($_SESSION['lcdup'] == '1') {
	startLcdUpdater();
}
workerLog('worker: LCD updater:      ' . ($_SESSION['lcdup'] == '1' ? 'on' : 'off'));

// CoverView toggle state
if (!isset($_SESSION['toggle_coverview'])) {
	$_SESSION['toggle_coverview'] = '-off';
} else {
	$_SESSION['toggle_coverview'] = $_SESSION['auto_coverview'];
}
workerLog('worker: CoverView toggle: ' . ($_SESSION['toggle_coverview'] == '-on' ? 'on' : 'off'));

//----------------------------------------------------------------------------//
workerLog('worker: --');
workerLog('worker: -- Miscellaneous');
workerLog('worker: --');
//----------------------------------------------------------------------------//

// Renderer volume watch
stopRendererWatch();

// MQTT bridge
if (!isset($_SESSION['mqttsvc'])) {
	$_SESSION['mqttsvc'] = '0';
}
if ($_SESSION['mqttsvc'] == '1') {
	startMqtt();
}
workerLog('worker: MQTT:                 ' . ($_SESSION['mqttsvc'] == '1' ? 'started' : 'off'));

// Software update auto-check
if (!isset($_SESSION['updater_auto_check'])) {
	$_SESSION['updater_auto_check'] = 'Off';
}
$validIPAddress = ($_SESSION['ipaddress'] != '0.0.0.0' && $wlan0Ip != explode('/', $_SESSION['ap_network_addr'])[0]);
// NOTE: updaterAutoCheck() logs status
$_SESSION['updater_available_update'] = updaterAutoCheck($validIPAddress);

// Radio covers
workerLog('worker: Radio covers:         ' . $_SESSION['radio_covers']);

// Automatic CoverView (Preferences)
workerLog('worker: Auto-CoverView:       ' . ($_SESSION['auto_coverview'] == '-on' ? 'on' : 'off'));

// CoverView screen saver timeout
workerLog('worker: CoverView timeout:    ' . $_SESSION['scnsaver_timeout']);

// Play history
if (!isset($_SESSION['phistsong'])) {
	$_SESSION['phistsong'] = '';
}

// Auto-shuffle
if (!isset($_SESSION['ashuffle_mode'])) {
	$_SESSION['ashuffle_mode'] = 'Track';
}
if (!isset($_SESSION['ashuffle_window'])) {
	$_SESSION['ashuffle_window'] = '7';
}
if (!isset($_SESSION['ashuffle_filter'])) {
	$_SESSION['ashuffle_filter'] = 'None';
}
if (!isset($_SESSION['ashuffle_exclude'])) {
	$_SESSION['ashuffle_exclude'] = 'None';
}
workerLog('worker: Auto-shuffle:         ' . ($_SESSION['ashufflesvc'] == '1' ? 'on' : 'off'));

// Maintenance task
workerLog('worker: Maintenance task:     ' . ($_SESSION['maint_interval'] / 60) . ' mins');

// Reset view to Playback (assumes the WebUI is up and connected)
$view = explode(',', $_SESSION['current_view'])[0] != 'playback' ? 'playback,' . $_SESSION['current_view'] : $_SESSION['current_view'];
sendFECmd('reset_view');
workerLog('worker: Current view:         reset to Playback');

// Reset in-place update flag
phpSession('write', 'inplace_upd_applied', '0');

// Reset renderer flags
// If any flags are 1 then a reboot/poweroff may have occured while the renderer was active
// In this case ALSA or CamillaDSP volume may be at 100% so let's reset volume to 0.
if (chkRendererActive() === true) {
	// Set Knob volume to 0
	phpSession('write', 'volknob', '0');
	sysCmd('/var/www/util/vol.sh 0');
	$result = sqlQuery("UPDATE cfg_system SET value='0' WHERE param IN ('" .
		implode("', '", array_keys(SOURCE_FLAGS)) . "')", $dbh);
	workerLog('worker: Active flags:         at least one true');
	workerLog('worker: Reset flags:          all reset to false');
	workerLog('worker: MPD volume:           set to 0');
} else {
	workerLog('worker: Active flags:         all false');
	workerLog('worker: Reset flags:          skipped');
}

// Engine-mpd socket timeout: Default is 600000 secs (7 days)
$sockTimeout = $_SESSION['empd_socket_timeout'] == 'default' ? MPD_DEFAULT_SOCKET_TIMEOUT : $_SESSION['empd_socket_timeout'];
workerLog('worker: Engine-mpd:           socket timeout (' . $sockTimeout . ' secs)');

//----------------------------------------------------------------------------//
// Initialize some session vars
//----------------------------------------------------------------------------//

// TRX Config adv options toggle
$_SESSION['rx_adv_toggle'] = 'Show';
$_SESSION['tx_adv_toggle'] = 'Show';

// Library list positions
phpSession('write', 'lib_pos', '-1,-1,-1');
phpSession('write', 'radio_pos', '-1');
phpSession('write', 'playlist_pos', '-1');

// Library scope
if (!isset($_SESSION['lib_scope'])) {
	$_SESSION['lib_scope'] = 'all';
}
// Library active search
if (!isset($_SESSION['lib_active_search'])) {
	$_SESSION['lib_active_search'] = 'None';
}
// Library most recent playlist added to Queue
if (!isset($_SESSION['lib_recent_playlist'])) {
	$_SESSION['lib_recent_playlist'] = 'Default Playlist';
}
// Reduce notifications
if (!isset($_SESSION['reduce_notifications'])) {
	$_SESSION['reduce_notifications'] = '0';
}
// PCI express
if (!isset($_SESSION['pci_express'])) {
	$_SESSION['pci_express'] = 'auto';
} else {
	// Convert old default value
	$_SESSION['pci_express'] = ($_SESSION['pci_express'] == 'off' ? 'auto' : $_SESSION['pci_express']);
}
// Mount monitor
if (!isset($_SESSION['fs_mountmon'])) {
	$_SESSION['fs_mountmon'] = 'On';
}
// MPD radio stream monitor
if (!isset($_SESSION['mpd_monitor_svc'])) {
	$_SESSION['mpd_monitor_svc'] = 'Off';
	$_SESSION['mpd_monitor_opt'] = '6,Yes,3'; // sleep_interval,resume_play,msg_threshold
}
// Dashboard monitor
if (!isset($_SESSION['dashmon_svc'])) {
	$_SESSION['dashmon_svc'] = '0';
}
// Bluetooth timeout
if (!isset($_SESSION['bt_auto_disconnect'])) {
	$_SESSION['bt_auto_disconnect'] = 'never';
}
// Ready script
if (!isset($_SESSION['ready_script'])) {
	$_SESSION['ready_script'] = 'off';
	$_SESSION['ready_script_wait'] = '3';
}
// Folder view only
if (!isset($_SESSION['lib_fv_only'])) {
	$_SESSION['lib_fv_only'] = 'off';
}

// Metadata file
if (!isset($_SESSION['extmeta'])) {
	$_SESSION['extmeta'] = '0';
}

// Local display On/Off state (default is on)
if (!isset($_SESSION['local_display_onoff'])) {
	$_SESSION['local_display_onoff'] = 'on';
}

//----------------------------------------------------------------------------//
// Globals section
// NOTE: These globals are used in the worker polling loop functions
//----------------------------------------------------------------------------//

// Clock radio
$clkradio_start_time = substr($_SESSION['clkradio_start'], 0, 8); // Parse out the time (HH,MM,AP)
$clkradio_stop_time = substr($_SESSION['clkradio_stop'], 0, 8);
$clkradio_start_days = explode(',', substr($_SESSION['clkradio_start'], 9)); // Parse out the days (M,T,W,T,F,S,S)
$clkradio_stop_days = explode(',', substr($_SESSION['clkradio_stop'], 9));
$clkradio_last_check = time();

// Renderer active
$aplactive = '0';
$spotactive = '0';
$qbzactive = '0';
$solactive = '0';
$slactive = '0';
$paactive = '0';
$rbactive = '0';
$inpactive = '0';

// Library update, MPD database regen
$check_library_update = '0';
$check_library_regen = 0;

// Maintenance task
$maint_interval = $_SESSION['maint_interval'];

// Screen saver
$scnactive = '0';
$scnsaver_timeout = $_SESSION['scnsaver_timeout'];

// Peppy screen blank
$scn_blank_timeout = $_SESSION['scn_blank'];
sqlQuery("UPDATE cfg_system SET value='0' WHERE param='peppy_scn_blank_active'", $dbh);

// Bluetooth
$bt_auto_disconnect = $_SESSION['bt_auto_disconnect'];

// Inizialize job queue
$_SESSION['w_queue'] = '';
$_SESSION['w_queueargs'] = '';
$_SESSION['w_lock'] = 0;
$_SESSION['w_active'] = 0;

//----------------------------------------------------------------------------//
// Finish regular startup
//----------------------------------------------------------------------------//

// Close MPD socket
closeMpdSock($sock);

// Close session
phpSession('close');

// Check and report permissions on the session file
phpSessionCheck();

//----------------------------------------------------------------------------//
// Auto-config section
//----------------------------------------------------------------------------//

// Auto restore from backup.zip if present
// Do it just before autocfg so an autocfg always overrules backup settings
$restoreFromBackupZip = false;
if (file_exists(BOOT_MOODEBACKUP_ZIP)) {
	sysCmd('/var/www/util/backup_manager.py --restore ' . BOOT_MOODEBACKUP_ZIP . ' > ' . AUTORESTORE_LOG);
	sysCmd('rm ' . BOOT_MOODEBACKUP_ZIP);
	sysCmd('sync');
	$restoreFromBackupZip = true; // Don't reboot here in case autocfg is also present
}
// Auto-configure if indicated
// NOTE: This is done near the end of startup because autoConfig() uses the wpa_passphrase utility which requires
// sufficient kernel entropy in order to generate the PSK. If there is not enough entropy, wpa_passphrase returns
// the input password instead of a PSK.
if (file_exists(BOOT_MOODECFG_INI)) {
	sysCmd('truncate ' . AUTOCFG_LOG . ' --size 0');

	phpSession('open');
	autoConfig(BOOT_MOODECFG_INI);
	phpSession('close');

	sysCmd('sync');
	autoCfgLog('autocfg: System restarted');
	sysCmd('reboot');
} else if ($restoreFromBackupZip) {
	sysCmd('reboot');
}

//----------------------------------------------------------------------------//
workerLog('worker: --');
workerLog('worker: -- Startup complete');
workerLog('worker: --');
//----------------------------------------------------------------------------//

// Turn display on
if ($_SESSION['hdmi_cec'] == 'on' && ($_SESSION['local_display'] == '1' || $_SESSION['peppy_display'] == '1')) {
	if (file_exists('/sys/class/drm/card0-HDMI-A-1/edid')) {
		$drmCardID = 'card0-HDMI-A-1';
	} else if (file_exists('/sys/class/drm/card1-HDMI-A-1/edid')) {
		$drmCardID = 'card1-HDMI-A-1';
	} else {
		$drmCardID = 'undefined';
	}

	if ($drmCardID != 'undefined') {
		sysCmd('cec-ctl --device=0 --playback "--phys-addr-from-edid=/sys/class/drm/' . $drmCardID . '/edid"');
		cecControl('--image-view-on');
		$cecPhysicalAddress = trim(sysCmd('cec-ctl --skip-info --physical-address')[0]);
		workerLog('worker: HDMI display:     drm-card=' . $drmCardID . ', cec-source-addr=' . $cecPhysicalAddress);
	} else {
		workerLog('worker: HDMI display:     drm-card=' . $drmCardID);
	}
}

// Start mount monitor
sysCmd('killall -s 9 mountmon.php');
if ($_SESSION['fs_mountmon'] == 'On') {
	sysCmd('/var/www/daemon/mountmon.php > /dev/null 2>&1 &');
}
workerLog('worker: Mount monitor:     ' . ($_SESSION['fs_mountmon'] == 'On' ? 'started' : 'off'));

// Start MPD radio stream monitor
sysCmd('killall -s 9 mpdmon.php');
if ($_SESSION['mpd_monitor_svc'] == 'On') {
	sysCmd('truncate ' . MPD_LOG . ' --size 0');
	sysCmd('/var/www/daemon/mpdmon.php "' . $_SESSION['mpd_monitor_opt'] . '" > /dev/null 2>&1 &');
}
workerLog('worker: Radio monitor:     ' . ($_SESSION['mpd_monitor_svc'] == 'On' ? 'started' : 'off'));

// Start Dashboard monitor
sysCmd('killall -s 9 dashmon.php');
if ($_SESSION['dashmon_svc'] == '1') {
	sysCmd('/var/www/daemon/dashmon.php > /dev/null 2>&1 &');
}
workerLog('worker: Dashboard monitor: ' . ($_SESSION['dashmon_svc'] == '1' ? 'started' : 'off'));

// Start watchdog monitor
sysCmd('killall -s 9 watchdog.sh');
sysCmd('/var/www/daemon/watchdog.sh ' . WATCHDOG_SLEEP . ' > /dev/null 2>&1 &');
workerLog('worker: Watchdog monitor:  started');

// Sleep intervals
debugLog('Sleep intervals:  ' .
	'worker=' . WORKER_SLEEP / 1000000 . ', ' .
	'waitworker=' . WAITWORKER_SLEEP / 1000000 . ', ' .
	'watchdog=' . WATCHDOG_SLEEP . ', ' .
	'mountmon=' . MOUNTMON_SLEEP . ', ' .
	'dashmon=' . DASHMON_SLEEP . ', ' .
	'mpdmon=' . explode(',', $_SESSION['mpd_monitor_opt'])[0] . ', ' .
	'gpiobuttons=' . GPIOBUTTONS_SLEEP
);

//----------------------------------------------------------------------------//
workerLog('worker: --');
workerLog('worker: -- Post-startup actions');
workerLog('worker: --');
//----------------------------------------------------------------------------//

// Get ID of last played item for Auto-play
if (false === ($sock = openMpdSock('localhost', 6600))) {
	workerLog('worker: CRITICAL ERROR: Post-startup actions: Connection to MPD failed');
}

$status = getMpdStatus($sock);
$lastPlayedItemId = $status['songid'];

// Ready script (default is to add/play ReadyChime.flac)
if ($_SESSION['ready_script'] == 'on') {
	workerLog('worker: Ready-script: on');
	if (file_exists(READY_SCRIPT)) {
		$contents = file_get_contents(READY_SCRIPT);
		if (empty($contents)) {
			workerLog('worker: Ready-script: CRITICAL ERROR: Empty file');
		} else if (substr($contents, 0, 11) != '#!/bin/bash') {
			workerLog('worker: Ready-script: CRITICAL ERROR: Missing BASH shebang');
		} else if (!is_executable(READY_SCRIPT)) {
			workerLog('worker: Ready-script: CRITICAL ERROR: Not marked executable');
		} else if (!file_exists('/mnt/' . READY_CHIME_URI)) {
			workerLog('worker: Ready-script: CRITICAL ERROR: File /mnt/' . READY_CHIME_URI . ' missing');
		} else {
			// NOTE: for non-blocking use '2>&1 &' but this will conflict with autoplay
			sysCmd(READY_SCRIPT . ' "' . READY_CHIME_URI . '" "' . READY_CHIME_TITLE . '" ' . (int)$_SESSION['ready_script_wait'] . ' 2>&1');
			workerLog('worker: Ready-script: finished');
		}
	} else {
		workerLog('worker: Ready-script: CRITICAL ERROR: File ready-script.sh not found');
	}
} else {
	workerLog('worker: Ready-script: off');
}

// Auto-play: start auto-shuffle random play or auto-play last played item
if ($_SESSION['autoplay'] == '1') {
	if ($_SESSION['ashuffle'] == '1') {
		workerLog('worker: Auto-play:    on');
		workerLog('worker: Auto-play:    using auto-shuffle');
		startAutoShuffle();
	} else {
		sendMpdCmd($sock, 'playid ' . $lastPlayedItemId);
		$resp = readMpdResp($sock);
		workerLog('worker: Auto-play:    on');
		workerLog('worker: Auto-play:    using songid ' . $lastPlayedItemId);
	}
} else {
	// Turn off Auto-shuffle based random play if it's on
	if ($_SESSION['ashuffle'] == '1') {
		sendMpdCmd($sock, 'stop');
		$resp = readMpdResp($sock);

		phpSession('open');
		phpSession('write', 'ashuffle', '0');
		phpSession('close');

		sendMpdCmd($sock, 'consume 0');
		$resp = readMpdResp($sock);
		workerLog('worker: Auto-play:    off');
		workerLog('worker: Auto-play:    random toggle reset to off');
	} else {
		workerLog('worker: Auto-play:    off');
	}
}

closeMpdSock($sock);

//----------------------------------------------------------------------------//
workerLog('worker: --');
workerLog('worker: -- Event and job processing');
workerLog('worker: --');
//----------------------------------------------------------------------------//

workerLog('worker: Polling loop: started');
workerLog('worker: Poll every:   ' . (WORKER_SLEEP / 1000000) . ' seconds');
// Worker ready
$result = sqlQuery("UPDATE cfg_system SET value='1' WHERE param='wrkready'", $dbh);
workerLog('worker: Ready');

while (true) {
	usleep(WORKER_SLEEP);
	//debugLog('Start loop');

	phpSession('open');

	// Renderers
	if ($_SESSION['btsvc'] == '1' && $_SESSION['audioout'] == 'Local') {
		//debugLog('** chkBtActive');
		chkBtActive();
	}
	if ($_SESSION['airplaysvc'] == '1') {
		//debugLog('** chkAplActive');
		chkAplActive();
	}
	if ($_SESSION['spotifysvc'] == '1') {
		//debugLog('** chkSpotActive');
		chkSpotActive();
	}
	if ($_SESSION['qobuzsvc'] == '1') {
		//debugLog('** chkQbzActive');
		chkQbzActive();
	}
	if ($_SESSION['soloistsvc'] == '1') {
		//debugLog('** chkSolActive');
		chkSolActive();
	}
	if ($_SESSION['slsvc'] == '1') {
		//debugLog('** chkSlActive');
		chkSlActive();
	}
	if ($_SESSION['pasvc'] == '1') {
		//debugLog('** chkPaActive');
		chkPaActive();
	}
	if ($_SESSION['rbsvc'] == '1') {
		//debugLog('** chkRbActive');
		chkRbActive();
	}
	// Multiroom receiver
	if ($_SESSION['multiroom_rx'] == 'On') {
		//debugLog('** chkRxActive');
		chkRxActive();
	}
	// Input select (Analog, S/PDIF)
	if (in_array($_SESSION['i2sdevice'], INP_SELECT_DEVICES)) {
		//debugLog('** chkInpActive');
		chkInpActive();
	}
	// Renderer volume watch
	//debugLog('** chkRendererWatch');
	chkRendererWatch();

	// Displays
	if ($_SESSION['local_display'] == '1' || $_SESSION['peppy_display'] == '1') {
		//debugLog('** chkAttachedDisplayOnOff');
		chkAttachedDisplayOnOff();
	}
	if ($_SESSION['peppy_display'] == '1' && $_SESSION['scn_blank'] != 'off') {
		//debugLog('** chkPeppyScnBlank');
		chkPeppyScnBlank();
	}
	if ($_SESSION['peppy_display'] == '1' || $_SESSION['enable_peppyalsa'] == '1') {
		//debugLog('** chkPeppyGainMon');
		chkPeppyGainMon();
	}
	// CoverView (as screen saver)
	if ($_SESSION['scnsaver_timeout'] != 'Never') {
		//debugLog('** chkScnSaver');
		chkScnSaver();
	}

	// Library update/regen
	if ($GLOBALS['check_library_update'] == '1') {
		//debugLog('** chkLibraryUpdate');
		chkLibraryUpdate();
	}
	if ($GLOBALS['check_library_regen'] == '1') {
		//debugLog('** chkLibraryRegen');
		chkLibraryRegen();
	}

	// Clock radio
	$clkradio_now = time();
 	if ($_SESSION['clkradio_mode'] == 'Clock Radio') {
		//debugLog('** chkClockRadio');
		chkClockRadio($clkradio_last_check, $clkradio_now);
	}
 	if ($_SESSION['clkradio_mode'] == 'Sleep Timer') {
		//debugLog('** chkSleepTimer');
		chkSleepTimer($clkradio_last_check, $clkradio_now);
	}
	$clkradio_last_check = $clkradio_now;

	// Metadata file (now playing)
	// NOTE: This function calls enhanceMetadata() and will reopen the session if it detects
	// its been closed by engine-mpd.php call to enhanceMetadata().
	if ($_SESSION['extmeta'] == '1') {
		//debugLog('** updExtMetaFile');
		updExtMetaFile();
	}
	// Play history log
	if ($_SESSION['playhist'] == 'Yes') {
		//debugLog('** updPlayHistory');
		updPlayHistory();
	}
	// Special device handling
	if ($_SESSION['i2sdevice'] == 'Allo Boss 2 DAC') {
		//debugLog('** updBoss2DopVolume');
		updBoss2DopVolume();
	}

	// Maintenance
	if ($_SESSION['maint_interval'] != 0) {
		//debugLog('** chkMaintenance');
		chkMaintenance();
	}

	// Run queued job (Config screens etc)
	if ($_SESSION['w_active'] == 1 && $_SESSION['w_lock'] == 0) {
		//debugLog('** runQueuedJob: ' . $_SESSION['w_queue']);
		runQueuedJob();
	}

	phpSession('close', '', '', ', caller: worker.php end of job loop');
	//debugLog('End loop');
}

//----------------------------------------------------------------------------//
// FUNCTIONS CALLED IN THE WORKER POLLING LOOP
//----------------------------------------------------------------------------//

// RENDERERS

// The renderer that connects takes over: end the other sessions without restoring the volume it has set
function stopOtherRenderers($newFlag) {
	$renderers = array(
		'aplactive' => array('airplaysvc', 'stopAirPlay', 'startAirPlay'),
		'spotactive' => array('spotifysvc', 'stopSpotify', 'startSpotify'),
		'qbzactive' => array('qobuzsvc', 'stopQobuz', 'startQobuz'),
		'solactive' => array('soloistsvc', 'stopSoloist', 'startSoloist')
	);
	foreach ($renderers as $flag => $fn) {
		if ($flag != $newFlag && $GLOBALS[$flag] == '1') {
			workerLog('worker: ' . $newFlag . ' takes over, stopping ' . $flag);
			// NOTE: Cleared first so the disconnect event of the stopped renderer neither restores the volume nor resumes MPD
			phpSession('write', $flag, '0');
			$fn[1](true);
			if ($_SESSION[$fn[0]] == '1') {
				$fn[2]();
			}
		}
	}

	// The newcomer may have opened the audio device while the previous source (MPD or a stopped renderer) still held it:
	// its output then failed and is not retried. Restart its stream when it plays but the device is not open
	$sourceCtl = array('aplactive' => 'airplay', 'qbzactive' => 'qobuz', 'solactive' => 'soloist', 'btactive' => 'bluetooth');
	if (isset($sourceCtl[$newFlag]) && !isPlaybackDeviceOpen($_SESSION['cardnum'])) {
		$state = json_decode(sourceCtl($sourceCtl[$newFlag] . ' get'), true);
		if (isset($state['state']) && $state['state'] == 'play') {
			workerLog('worker: ' . $newFlag . ' output not open, restarting its stream');
			sourceCtl($sourceCtl[$newFlag] . ' pause');
			// NOTE: Soloist's PipeWire output only reopens the device from its suspended state: it stays in error after
			// the failed open, or running on a CamillaDSP that exited. Wait for it to suspend once paused (up to 3 secs)
			if ($newFlag == 'solactive') {
				for ($i = 0; $i < 30 && getSoloistOutputState() != 'suspended'; $i++) {
					usleep(100000);
				}
			}
			sourceCtl($sourceCtl[$newFlag] . ' play');
		}
	}
}

// Bluetooth
function chkBtActive() {
	if (in_array($_SESSION['i2sdevice'], INP_SELECT_DEVICES)) {
		$result = sqlQuery("SELECT value FROM cfg_system WHERE param='inpactive'", $GLOBALS['dbh']);
		if ($result[0]['value'] == '1') {
			return; // Exit if Input is active
		}
	}

	if (isProcRunning('bluealsa-aplay')) {
		// Do this section only once
		if ($_SESSION['btactive'] == '0') {
			phpSession('write', 'btactive', '1');
			$GLOBALS['scnsaver_timeout'] = $_SESSION['scnsaver_timeout'];
			stopOtherRenderers('btactive');
			sysCmd('mpc stop'); // For added robustness
			sendFECmd('btactive1');
			startBtMeta();

			// Local volume (set to max)
			if ($_SESSION['alsavolume'] != 'none') {
		        setALSAVolTo0dB($_SESSION['alsavolume_max_bt']);
			}
	        if ($_SESSION['camilladsp'] != 'off') {
	            CamillaDSP::setCDSPVolTo0dB($_SESSION['cdspvolume_max_bt'] . '.0', true);
	        }

			// Multiroom receivers
			if ($_SESSION['multiroom_tx'] == 'On') {
				$rxHostNames = explode(', ', $_SESSION['rx_hostnames']);
				$rxAddresses = explode(' ', $_SESSION['rx_addresses']);
				for ($i = 0; $i < count($rxAddresses); $i++) {
					if (false === sendTrxControlCmd($rxAddresses[$i], '-set-alsavol')) {
						workerLog("worker: chkBtActive(): send 'set-alsavol' failed: " . $rxHostNames[$i]);
					}
				}
			}
		}

		// Disconnect Bluetooth clients after timeout period
		if ($GLOBALS['bt_auto_disconnect'] != 'never') {
			$GLOBALS['bt_auto_disconnect'] = $GLOBALS['bt_auto_disconnect'] - (WORKER_SLEEP / 1000000);
			if ($GLOBALS['bt_auto_disconnect'] <= 0) {
				$hwParams = getAlsaHwParams(getAlsaCardNumForDevice($_SESSION['adevname']));
				if ($hwParams['status'] != 'active') {
					// Disconnect all clients
					sysCmd('/var/www/util/blu-control.sh -D');
				}
				// Reset timeout
				$GLOBALS['bt_auto_disconnect'] = $_SESSION['bt_auto_disconnect'];
			}
		}
	} else {
		// Do this section only once
		if ($_SESSION['btactive'] == '1') {
			phpSession('write', 'btactive', '0');
			sendFECmd('btactive0');
			stopBtMeta();

			// Local volume
	        if ($_SESSION['camilladsp'] != 'off') {
				if ($_SESSION['alsavolume'] != 'none') {
			        setALSAVolTo0dB($_SESSION['alsavolume_max']);
				}
	        }
			sysCmd('/var/www/util/vol.sh -restore'); // Also restores CamillaDSP volume

			// Multiroom receivers
			if ($_SESSION['multiroom_tx'] == 'On') {
				$rxHostNames = explode(', ', $_SESSION['rx_hostnames']);
				$rxAddresses = explode(' ', $_SESSION['rx_addresses']);
				for ($i = 0; $i < count($rxAddresses); $i++) {
					if (false === sendTrxControlCmd($rxAddresses[$i], '-set-mpdvol -restore')) {
						workerLog("worker: chkBtActive(): send '-set-mpdvol -restore' failed: " . $rxHostNames[$i]);
					}
				}
			}

			if ($_SESSION['rsmafterbt'] == '1') {
				sysCmd('mpc play');
			}
		}
	}
}
// AirPlay
function chkAplActive() {
	// Get directly from SQL since spspre.sh and spspost.sh scripts can't update the session
	$result = sqlQuery("SELECT value FROM cfg_system WHERE param='aplactive'", $GLOBALS['dbh']);
	if ($result[0]['value'] == '1') {
		// Do this section only once
		if ($GLOBALS['aplactive'] == '0') {
			$GLOBALS['aplactive'] = '1';
			$GLOBALS['scnsaver_timeout'] = $_SESSION['scnsaver_timeout'];
			stopOtherRenderers('aplactive');
			// NOTE: This is now done by the spspost.sh script
			//sendFECmd('aplactive1');
		}
	} else {
		// Do this section only once
		if ($GLOBALS['aplactive'] == '1') {
			$GLOBALS['aplactive'] = '0';
			sendFECmd('aplactive0');
		}
	}
}
// Spotify Connect
function chkSpotActive() {
	// Get directly from SQL since spotevent.sh script can't update the session
	$result = sqlQuery("SELECT value FROM cfg_system WHERE param='spotactive'", $GLOBALS['dbh']);
	if ($result[0]['value'] == '1') {
		// Do this section only once
		if ($GLOBALS['spotactive'] == '0') {
			$GLOBALS['spotactive'] = '1';
			$GLOBALS['scnsaver_timeout'] = $_SESSION['scnsaver_timeout'];
			stopOtherRenderers('spotactive');
			// NOTE: This is now done by the spotevent.sh script
			//sendFECmd('spotactive1');
		}
	} else {
		// Do this section only once
		if ($GLOBALS['spotactive'] == '1') {
			$GLOBALS['spotactive'] = '0';
			sendFECmd('spotactive0');
		}
	}
}
// Qobuz Connect
function chkQbzActive() {
	// Get directly from SQL since qbzevent.sh script can't update the session
	$result = sqlQuery("SELECT value FROM cfg_system WHERE param='qbzactive'", $GLOBALS['dbh']);
	if ($result[0]['value'] == '1') {
		// Do this section only once
		if ($GLOBALS['qbzactive'] == '0') {
			$GLOBALS['qbzactive'] = '1';
			$GLOBALS['scnsaver_timeout'] = $_SESSION['scnsaver_timeout'];
			stopOtherRenderers('qbzactive');
			// NOTE: This is now done by the qbzevent.sh script
			//sendFECmd('qbzactive1');
		}
	} else {
		// Do this section only once
		if ($GLOBALS['qbzactive'] == '1') {
			$GLOBALS['qbzactive'] = '0';
			sendFECmd('qbzactive0');
			stopQobuz();
			startQobuz();
		}
	}
}
// Spotify Soloist
function chkSolActive() {
	// Get directly from SQL since solevent.sh script can't update the session
	$result = sqlQuery("SELECT value FROM cfg_system WHERE param='solactive'", $GLOBALS['dbh']);
	if ($result[0]['value'] == '1') {
		// Do this section only once
		if ($GLOBALS['solactive'] == '0') {
			$GLOBALS['solactive'] = '1';
			$GLOBALS['scnsaver_timeout'] = $_SESSION['scnsaver_timeout'];
			stopOtherRenderers('solactive');
			// NOTE: This is done by the solevent.sh script
			//sendFECmd('solactive1');
		}
	} else {
		// Do this section only once
		if ($GLOBALS['solactive'] == '1') {
			$GLOBALS['solactive'] = '0';
			sendFECmd('solactive0');
		}
	}
}
// Squeezelite
function chkSlActive() {
	// Get directly from sql since external slpower.sh script does not update the session
	$result = sqlQuery("SELECT value FROM cfg_system WHERE param='slactive'", $GLOBALS['dbh']);
	if ($result[0]['value'] == '1') {
		// Do this section only once
		if ($GLOBALS['slactive'] == '0') {
			$GLOBALS['slactive'] = '1';
			$GLOBALS['scnsaver_timeout'] = $_SESSION['scnsaver_timeout'];
			sendFECmd('slactive1');
		}
	} else {
		// Do this section only once
		if ($GLOBALS['slactive'] == '1') {
			$GLOBALS['slactive'] = '0';
			sendFECmd('slactive0');
		}
	}
}
// Plexamp
function chkPaActive() {
	$result = sysCmd('pgrep -a node | grep plexamp');
	if (!empty($result)) {
		// Do this section only once
		if ($GLOBALS['paactive'] == '0') {
			$GLOBALS['paactive'] = '1';
			phpSession('write', 'paactive', '1');
			$GLOBALS['scnsaver_timeout'] = $_SESSION['scnsaver_timeout'];
			sendFECmd('paactive1');
			if ($_SESSION['alsavolume'] != 'none') {
		        setALSAVolTo0dB($_SESSION['alsavolume_max_pa']);
			}
		}
	} else {
		// Do this section only once
		if ($GLOBALS['paactive'] == '1') {
			$GLOBALS['paactive'] = '0';
			phpSession('write', 'paactive', '0');
			sendFECmd('paactive0');
			sysCmd('/var/www/util/vol.sh -restore');
			if ($_SESSION['rsmafterpa'] == 'Yes') {
				sysCmd('mpc play');
			}
		}
	}
}
// Roonbridge
function chkRbActive() {
	$result = sysCmd('pgrep -c mono-sgen');
	if ($result[0] > 0) {
		$rendererNotActive = ($_SESSION['btactive'] == '0' && $GLOBALS['aplactive'] == '0' && $GLOBALS['spotactive'] == '0'
			&& $GLOBALS['qbzactive'] == '0' && $GLOBALS['solactive'] == '0' && $GLOBALS['slactive'] == '0' && $_SESSION['paactive']
			&& $_SESSION['rxactive'] == '0' && $GLOBALS['inpactive'] == '0');
		$mpdNotPlaying = empty(sysCmd('mpc status | grep playing')[0]) ? true : false;
		$alsaOutputActive = sysCmd('cat /proc/asound/card' . $_SESSION['cardnum'] . '/pcm0p/sub0/hw_params')[0] == 'closed' ? false : true;
		//workerLog('rnp:' . ($rendererNotActive ? 'T' : 'F') . '|' . 'mnp:' . ($mpdNotPlaying ? 'T' : 'F') . '|' . 'aoa:' . ($alsaOutputActive ? 'T' : 'F'));
		if ($rendererNotActive && $mpdNotPlaying && $alsaOutputActive) {
			// Do this section only once
			if ($GLOBALS['rbactive'] == '0') {
				$GLOBALS['rbactive'] = '1';
				phpSession('write', 'rbactive', '1');
				$GLOBALS['scnsaver_timeout'] = $_SESSION['scnsaver_timeout'];
				sendFECmd('rbactive1');
			}
		} else {
			// Do this section only once
			if ($GLOBALS['rbactive'] == '1') {
				$GLOBALS['rbactive'] = '0';
				phpSession('write', 'rbactive', '0');
				sendFECmd('rbactive0');
				sysCmd('/var/www/util/vol.sh -restore');
				if ($_SESSION['rsmafterrb'] == 'Yes') {
					sysCmd('mpc play');
				}
			}
		}
	}
}
// Multiroom receiver
function chkRxActive() {
	$result = sysCmd('pgrep -c rx');
	if ($result[0] > 0) {
		// Do this section only once
		if ($_SESSION['rxactive'] == '0') {
			phpSession('write', 'rxactive', '1');
			$GLOBALS['scnsaver_timeout'] = $_SESSION['scnsaver_timeout'];
			sendFECmd('rxactive1');
		}
	}
}
// Input select (Analog / S/PDIF)
function chkInpActive() {
	//$result = sysCmd('pgrep -l alsaloop');
	//if (strpos($result[0], 'alsaloop') !== false) {
	if ($_SESSION['audioin'] != 'Local') {
		// Do this section only once
		if ($GLOBALS['inpactive'] == '0') {
			phpSession('write', 'inpactive', '1');
			$GLOBALS['inpactive'] = '1';
			$GLOBALS['scnsaver_timeout'] = $_SESSION['scnsaver_timeout'];
			sendFECmd('inpactive1');
		}
	} else {
		// Do this section only once
		if ($GLOBALS['inpactive'] == '1') {
			phpSession('write', 'inpactive', '0');
			$GLOBALS['inpactive'] = '0';
			sendFECmd('inpactive0');
		}
	}
}

// DISPLAYS

// Attached display on/off status
function chkAttachedDisplayOnOff() {
	$result = exec('DISPLAY=:0 xset q | grep "Monitor" | awk \'{print $3}\'');
	$currentOnOff = $result == 'On' ? 'on' : 'off';
	if ($_SESSION['local_display_onoff'] != $currentOnOff) {
		$_SESSION['local_display_onoff'] = $currentOnOff;
		sendFECmd('local_display_onoff,' . $currentOnOff);
	}
}
// Tracks Hardware volume and updates peppy
function chkPeppyGainMon() {
	// The meter gain is only as good as the daemon that publishes it: if it dies the
	// needles keep displaying the last dB and silently stop following the volume.
	if (!isProcRunning('peppy-gain.php')) {
		workerLog('worker: Peppy gain monitor: not running, restarted');
		startPeppyGainMon();
	}
}
// Peppy screen blank
// - Timeout is set
// - Peppy is on
// - No renderer is active
// - MPD is not playing
function chkPeppyScnBlank() {
	if (false === ($sock = openMpdSock('localhost', 6600))) {
		workerLog('worker: CRITICAL ERROR: chkPeppyScnBlank(): Connection to MPD failed');
	} else {
		$mpdState = getMpdStatus($sock)['state'];
		closeMpdSock($sock);
		if ($mpdState == 'play') {
			$GLOBALS['scn_blank_timeout'] = $_SESSION['scn_blank']; // Reset timeout
		}

		if ($GLOBALS['scn_blank_timeout'] != 'off'
			&& chkRendererActive() === false
			&& $_SESSION['rxactive'] == '0'
			&& $mpdState != 'play') {
			// This SQL value is set to '1' here and '0' in watchdog.sh wake_display()
			$peppyScnBlankActive = sqlQuery("SELECT value FROM cfg_system WHERE param='peppy_scn_blank_active'", $GLOBALS['dbh'])[0]['value'];
			if ($peppyScnBlankActive == '0') {
				$GLOBALS['scn_blank_timeout'] = $GLOBALS['scn_blank_timeout'] - (WORKER_SLEEP / 1000000);
				if ($GLOBALS['scn_blank_timeout'] <= 0) {
					$GLOBALS['scn_blank_timeout'] = $_SESSION['scn_blank']; // Reset timeout
					// Turn screen off (HDMI or DSI port)
					$connectedPort = sysCmd('DISPLAY=:0 xrandr --query | grep " connected" | cut -d" " -f1')[0];
					sqlQuery("UPDATE cfg_system SET value='1' WHERE param='peppy_scn_blank_active'", $GLOBALS['dbh']);
					sysCmd('DISPLAY=:0 xrandr --output ' . $connectedPort . ' --off');
					sysCmd('DISPLAY=:0 xset dpms force off');
					// DEBUG:
					//workerLog('DISPLAY=:0 xrandr --output ' . $connectedPort . ' --off');
					//workerLog('DISPLAY=:0 xset dpms force off');
				}
			}
		}
	}
}
// WebUI CoverView screen saver
// - Timeout is set
// - No renderer is active
// - MPD is not playing
function chkScnSaver() {
	if (false === ($sock = openMpdSock('localhost', 6600))) {
		workerLog('worker: CRITICAL ERROR: chkScnSaver(): Connection to MPD failed');
	} else {
		$mpdState = getMpdStatus($sock)['state'];
		closeMpdSock($sock);
		if ($mpdState == 'play' && $_SESSION['scnsaver_whenplaying'] == 'No') {
			$GLOBALS['scnsaver_timeout'] = $_SESSION['scnsaver_timeout']; // Reset timeout
		}

		if ($GLOBALS['scnsaver_timeout'] != 'Never'
			&& chkRendererActive() === false
			&& $_SESSION['rxactive'] == '0'
			&& ($mpdState != 'play' || $_SESSION['scnsaver_whenplaying'] == 'Yes')) {
			if ($GLOBALS['scnactive'] == '0') {
				$GLOBALS['scnsaver_timeout'] = $GLOBALS['scnsaver_timeout'] - (WORKER_SLEEP / 1000000);
				if ($GLOBALS['scnsaver_timeout'] <= 0) {
					$GLOBALS['scnsaver_timeout'] = $_SESSION['scnsaver_timeout'];
					$GLOBALS['scnactive'] = '1';
					sendFECmd('scnactive1');
				}
			}
		}
		// DEBUG:
		//workerLog($mpdState . ' | ' . $_SESSION['scnsaver_whenplaying'] . ' | ' . $GLOBALS['scnsaver_timeout'] . ' | ' . $GLOBALS['scnactive']);
	}
}

// LIBRARY UPDATE / REGEN

// Check for library update complete
function chkLibraryUpdate() {
	//workerLog('chkLibraryUpdate');
	if (false === ($sock = openMpdSock('localhost', 6600))) {
		workerLog('worker: CRITICAL ERROR: chkLibraryUpdate(): Connection to MPD failed');
	} else {
		$status = getMpdStatus($sock);
		closeMpdSock($sock);

		$_SESSION['mpd_dbupdate_count'] = countMpdLogLines();
		if ($_SESSION['mpd_dbupdate_count'] != 0) {
			debugLog('mpdindex: File count ' . $_SESSION['mpd_dbupdate_count']);
		}

		if (!isset($status['updating_db'])) {
			sendFECmd('libupd_done');
			$GLOBALS['check_library_update'] = '0';
			workerLog('mpdindex: Done: updated ' . $_SESSION['mpd_dbupdate_count'] . ' files');
			workerLog('worker: Job update_library done');
		}
	}
}
// Check for library regen complete
function chkLibraryRegen() {
	//workerLog('chkLibraryRegen');
	if (false === ($sock = openMpdSock('localhost', 6600))) {
		workerLog('worker: CRITICAL ERROR: chkLibraryRegen(): Connection to MPD failed');
	} else {
		$status = getMpdStatus($sock);
		closeMpdSock($sock);

		$_SESSION['mpd_dbregen_count'] = countMpdLogLines();
		if ($_SESSION['mpd_dbregen_count'] != 0) {
			debugLog('mpdindex: File count ' . $_SESSION['mpd_dbregen_count']);
		}

		if (!isset($status['updating_db'])) {
			sendFECmd('libregen_done');
			$GLOBALS['check_library_regen'] = '0';
			workerLog('mpdindex: Done: processed ' . $_SESSION['mpd_dbregen_count'] . ' files');
			workerLog('worker: Job regen_library done');
		}
	}
}

// CLOCK RADIO / SLEEP TIMER

// Event time crossed since the last check (epoch based, so DST changes neither skip nor repeat it)
function clkRadioEventDue($eventTime, $eventDays, $lastCheck, $now) {
	if ($now <= $lastCheck || $now - $lastCheck > 300) {
		return false; // Clock stepped backward or far forward
	}
	$hhmmap = str_replace(',', ':', substr($eventTime, 0, 5)) . ' ' . substr($eventTime, 6, 2);
	foreach (array_unique(array(date('Y-m-d', $lastCheck), date('Y-m-d', $now))) as $day) {
		$eventTs = strtotime($day . ' ' . $hhmmap);
		if ($eventTs > $lastCheck && $eventTs <= $now && $eventDays[date('N', $eventTs) - 1] == '1') {
			return true;
		}
	}
	return false;
}

// Clock radio
function chkClockRadio($lastCheck, $now) {
	$retryStopCmd = 2;

	if (clkRadioEventDue($GLOBALS['clkradio_start_time'], $GLOBALS['clkradio_start_days'], $lastCheck, $now)) {
		if (false === ($sock = openMpdSock('localhost', 6600))) {
			workerLog('worker: CRITICAL ERROR: chkClockRadio(): Connection to MPD failed');
		} else {
			// Check the Queue
			sendMpdCmd($sock, 'playlistfind file ' . '"' . escapeDblQuotes($_SESSION['clkradio_item']) . '"');
			$resp = readMpdResp($sock);
			if (rtrim($resp) == 'OK') {
				// Not in the Queue so add it to the end
				sendMpdCmd($sock, 'addid ' . '"' . escapeDblQuotes($_SESSION['clkradio_item']) . '"');
				$resp = readMpdResp($sock);
				$mpdCmd = 'playid ' . parseMpdRespAsArray($resp)['Id'];
			} else {
				// Already in the Queue so get its position
				$mpdCmd = 'play ' . parseMpdRespAsArray($resp)['Pos'];
			}

			// Set volume
			sysCmd('/var/www/util/vol.sh ' . $_SESSION['clkradio_volume']);
			// Send play cmd
			sendMpdCmd($sock, $mpdCmd);
			$resp = readMpdResp($sock);
			closeMpdSock($sock);
		}
	} else if (clkRadioEventDue($GLOBALS['clkradio_stop_time'], $GLOBALS['clkradio_stop_days'], $lastCheck, $now)) {
		//workerLog('chkClockRadio(): stoptime=(' . $GLOBALS['clkradio_stop_time'] . ')');
		if (false === ($sock = openMpdSock('localhost', 6600))) {
			workerLog('worker: CRITICAL ERROR: chkClockRadio(): Connection to MPD failed');
		} else {
			// Send several stop commands for robustness
			while ($retryStopCmd > 0) {
				sendMpdCmd($sock, 'stop');
				$resp = readMpdResp($sock);
				usleep(250000);
				--$retryStopCmd;
			}
			closeMpdSock($sock);
			//workerLog('chkClockRadio(): $currentTime=(' . $currentTime . '), $currentDay=(' . $currentDay . ')');
			//workerLog('chkClockRadio(): stop command sent');

			// Action after stop
			if ($_SESSION['clkradio_action'] != "None") {
				if ($_SESSION['clkradio_action'] == 'Restart') {
					sleep(45); // To ensure that after reboot $currentTime != clkradio_stop_time
					stopAllRenderers();
					sysCmd('/var/local/www/commandw/restart.sh reboot');
				} else if ($_SESSION['clkradio_action'] == 'Shutdown') {
					stopAllRenderers();
					sysCmd('/var/local/www/commandw/restart.sh poweroff');
				} else if ($_SESSION['clkradio_action'] == 'Update Library') {
					workerLog('update library');
					submitJob('update_library');
				}
			}
		}
	}
}
// Sleep timer
function chkSleepTimer($lastCheck, $now) {
	$retryStopCmd = 2;

	if (clkRadioEventDue($GLOBALS['clkradio_stop_time'], $GLOBALS['clkradio_stop_days'], $lastCheck, $now)) {
		//workerLog('chkSleepTimer(): stoptime=(' . $GLOBALS['clkradio_stop_time'] . ')');
		if (false === ($sock = openMpdSock('localhost', 6600))) {
			workerLog('worker: CRITICAL ERROR: chkSleepTimer(): Connection to MPD failed');
		} else {
			// Send several stop commands for robustness
			while ($retryStopCmd > 0) {
				sendMpdCmd($sock, 'stop');
				$resp = readMpdResp($sock);
				usleep(250000);
				--$retryStopCmd;
			}

			sendMpdCmd($sock, 'stop');
			$resp = readMpdResp($sock);
			closeMpdSock($sock);
			//workerLog('chkSleepTimer(): $currentTime=(' . $currentTime . '), $currentDay=(' . $currentDay . ')');
			//workerLog('chkSleepTimer(): stop command sent');

			// Action after stop
			if ($_SESSION['clkradio_action'] != "None") {
				if ($_SESSION['clkradio_action'] == 'Restart') {
					sleep(45); // To ensure that after reboot $currentTime != clkradio_stop_time
					stopAllRenderers();
					sysCmd('/var/local/www/commandw/restart.sh reboot');
				} else if ($_SESSION['clkradio_action'] == 'Shutdown') {
					stopAllRenderers();
					sysCmd('/var/local/www/commandw/restart.sh poweroff');
				} else if ($_SESSION['clkradio_action'] == 'Update Library') {
					workerLog('update library');
					submitJob('update_library');
				}
			}
		}
	}
}

// EXTERNAL FILES / DEVICES

// Metadata file
function updExtMetaFile() {
	$fileData = parseDelimFile(file_get_contents(CURRENTSONG_TXT), '=');

	if ($GLOBALS['aplactive'] == '1') {
		$renderer = 'AirPlay Active';
	} else if ($GLOBALS['spotactive'] == '1') {
		$renderer = 'Spotify Active';
	} else if ($GLOBALS['qbzactive'] == '1') {
		$renderer = 'Qobuz Active';
	} else if ($GLOBALS['solactive'] == '1') {
		$renderer = 'Soloist Active';
	} else if ($GLOBALS['slactive'] == '1') {
		$renderer = 'Squeezelite Active';
	} else if ($GLOBALS['rbactive'] == '1') {
		$renderer = 'Roonbridge Active';
	} else if ($GLOBALS['inpactive'] == '1') {
		$renderer = $_SESSION['audioin'] . ' Input Active';
	} else if ($_SESSION['btactive'] == '1' && $_SESSION['audioout'] == 'Local') {
		$renderer = 'Bluetooth Active';
	} else {
		$renderer = '';
	}

	if (!empty($renderer)) {
		//workerLog('worker: Renderer active');
		$hwParams = getAlsaHwParams(getAlsaCardNumForDevice($_SESSION['adevname']));
		if ($hwParams['status'] == 'active') {
			$hwParamsFormat = 'PCM ' . $hwParams['format'] . '/' . $hwParams['rate'] . ' kHz, 2ch';
			if ($GLOBALS['aplactive'] == '1') {
				$rendererMeta = json_decode(file_get_contents(APLMETA_CACHE_FILE), true);
			} else if ($GLOBALS['spotactive'] == '1') {
				$rendererMeta = json_decode(file_get_contents(SPOTMETA_CACHE_FILE), true);
			} else if ($GLOBALS['solactive'] == '1') {
				$rendererMeta = json_decode(file_get_contents(SOLMETA_CACHE_FILE), true);
			} else {
				$rendererMeta = '';
			}
		} else if ($_SESSION['multiroom_tx'] == 'On') {
			$hwParamsFormat = 'PCM 16/48 kHz, 2ch (Multiroom sender)';
		} else {
			$hwParamsFormat = 'Not playing';
		}

		if (
			$fileData['file'] != $renderer ||
			$fileData['outrate'] != $hwParamsFormat ||
			(
				($GLOBALS['aplactive'] == '1' || $GLOBALS['spotactive'] == '1' || $GLOBALS['solactive'] == '1') &&
				($fileData['title'] != $rendererMeta['title'] || $fileData['album'] != $rendererMeta['album'])
			)
		) {
			//workerLog('worker: Update currentsong.txt file (Renderer)');
			$fh = fopen(CURRENTSONG_TXT_TMP, 'w');
			$data = 'file=' . $renderer . "\n";
			if (!empty($rendererMeta)) {
				//workerLog('worker: Add $rendererMeta');
				//workerLog(print_r($rendererMeta ,true));
				$data .= 'artist=' . $rendererMeta['artist'] . "\n";
				$data .= 'album=' . $rendererMeta['album'] . "\n";
				$data .= 'title=' . $rendererMeta['title'] . "\n";
				$data .= 'coverurl=' . $rendererMeta['cover_url'] . "\n";
				$sformat = explode(' ', $rendererMeta['sformat']);
				$data .= 'encoded=' . $sformat[0] . "\n";
				$data .= 'bitrate=' . $sformat[1] . "\n";
			} else {
				//workerLog('worker: $rendererMeta is empty');
			}
			$data .= 'outrate=' . $hwParamsFormat . "\n";
			fwrite($fh, $data);
			fclose($fh);
			rename(CURRENTSONG_TXT_TMP, CURRENTSONG_TXT);
            chmod(CURRENTSONG_TXT, 0666);
		}
	} else {
		//workerLog('worker: MPD active');
		if (false === ($sock = openMpdSock('localhost', 6600))) {
			workerLog('worker: CRITICAL ERROR: updExtMetaFile(): Connection to MPD failed');
		} else {
			$status = getMpdStatus($sock);
			$current = enhanceMetadata($status, $sock, 'worker_php');

			closeMpdSock($sock);

			$volknob = sqlQuery("SELECT value FROM cfg_system WHERE param='volknob'", $GLOBALS['dbh'])[0]['value'];
			$volmute = sqlQuery("SELECT value FROM cfg_system WHERE param='volmute'", $GLOBALS['dbh'])[0]['value'];

			if (
				$fileData['state'] != $current['state'] ||
				$fileData['title'] != $current['title'] ||
				$fileData['album'] != $current['album'] ||
				$fileData['volume'] != $volknob ||
				$fileData['mute'] != $_SESSION['volmute'] ||
				$fileData['outrate'] != $current['output'] ||
				$fileData['elapsed'] != $current['elapsed']
			) {
				//workerLog('worker: Update currentsong.txt file (MPD)');
				$fh = fopen(CURRENTSONG_TXT_TMP, 'w');
				// Default
				$data = 'file=' . $current['file'] . "\n";
				$data .= 'artist=' . $current['artist'] . "\n";
				$data .= 'album=' . $current['album'] . "\n";
				$data .= 'title=' . $current['title'] . "\n";
				$data .= 'coverurl=' . $current['coverurl'] . "\n";
				// Xtra tags
				$data .= 'track=' . $current['track'] . "\n";
				$data .= 'date=' . $current['date'] . "\n";
				$data .= 'composer=' . $current['composer'] . "\n";
				$data .= 'genre=' . $current['genre'] . "\n";
				$data .= 'performer=' . $current['performer'] . "\n";
				// Other
				$data .= 'encoded=' . $current['encoded'] . "\n";
				$data .= 'bitrate=' . $current['bitrate'] . "\n";
				//$data .= 'outrate=' . $current['output'] . $hwParamsCalcrate . "\n"; ;
				$data .= 'outrate=' . $current['output'] . "\n";
				$data .= 'volume=' . $volknob . "\n";
				$data .= 'mute=' . $volmute . "\n";
				$data .= 'state=' . $current['state'] . "\n";
				$data .= 'elapsed=' . $current['elapsed'] . "\n";
				$data .= 'duration=' . $current['time'] . "\n";
				fwrite($fh, $data);
				fclose($fh);
				rename(CURRENTSONG_TXT_TMP, CURRENTSONG_TXT);
	            chmod(CURRENTSONG_TXT, 0666);
			}
		}
	}
}
// Play history log
function updPlayHistory() {
	if (false === ($sock = openMpdSock('localhost', 6600))) {
		workerLog('worker: CRITICAL ERROR: updPlayHistory(): Connection to MPD failed');
	} else {
		$song = getCurrentSong($sock);
		closeMpdSock($sock);

		if (isset($song['Name']) && getSongFileExt($song['file']) == 'm4a') {
			// iTunes aac file
			$artist = isset($song['Artist']) ? $song['Artist'] : 'Unknown artist';
			$title = $song['Name'];
			$album = isset($song['Album']) ? $song['Album'] : 'Unknown album';

			// Search string
			if ($artist == 'Unknown artist' && $album == 'Unknown album') {
				$searchstr = $title;
			} else if ($artist == 'Unknown artist') {
				$searchstr = $album . '+' . $title;
			} else if ($album == 'Unknown album') {
				$searchstr = $artist . '+' . $title;
			} else {
				$searchstr = $artist . '+' . $album;
			}

		} else if (isset($song['Name']) || (substr($song['file'], 0, 4) == 'http' && !isset($song['Artist']))) {
			// Radio station
			$artist = DEFAULT_STATION_NAME;

			if (!isset($song['Title']) || trim($song['Title']) == '') {
				$title = $song['file'];
			} else {
				// Use custom name if indicated
				$title = $_SESSION[$song['file']]['name'] == 'Classic And Jazz' ? 'CLASSIC & JAZZ (Paris - France)' : $song['Title'];
			}

			if (isset($_SESSION[$song['file']])) {
				$album = $_SESSION[$song['file']]['name'];
			} else {
				$album = isset($song['Name']) ? $song['Name'] : 'Unknown station';
			}

			// Search string
			if (substr($title, 0, 4) == 'http') {
				$searchstr = $title;
			} else {
				$searchstr = str_replace('-', ' ', $title);
				$searchstr = str_replace('&', ' ', $searchstr);
				$searchstr = preg_replace('!\s+!', '+', $searchstr);
			}
		} else {
			// Song file or upnp url
			$artist = isset($song['Artist']) ? $song['Artist'] : 'Unknown artist';
			$title = isset($song['Title']) ? $song['Title'] : pathinfo(basename($song['file']), PATHINFO_FILENAME);
			$album = isset($song['Album']) ? $song['Album'] : 'Unknown album';

			// Search string
			if ($artist == 'Unknown artist' && $album == 'Unknown album') {
				$searchstr = $title;
			} else if ($artist == 'Unknown artist') {
				$searchstr = $album . '+' . $title;
			} else if ($album == 'Unknown album') {
				$searchstr = $artist . '+' . $title;
			} else {
				$searchstr = $artist . '+' . $album;
			}
		}

		// Search url
		$searcheng = 'http://www.google.com/search?q=';
		$searchurl = '<a href="' . htmlEsc($searcheng . $searchstr) . '" class="playhistory-link target-blank-link" target="_blank"><i class="fa-solid fa-sharp fa-external-link-square"></i></a>';

		// Update playback history log
		if ($title != '' && $title != $_SESSION['phistsong']) {
			$_SESSION['phistsong'] = $title; // Store title as-is
			$historyItem = '<li class="playhistory-item"><div>' . date('Y-m-d H:i') . $searchurl . htmlEsc($title) . '</div><span>' . htmlEsc($artist) . ' - ' . htmlEsc($album) . '</span></li>';
	        if (false === $fh = fopen(PLAY_HISTORY_LOG, 'a')) {
	            workerLog('worker: addPlayHistoryItem(): File open failed on ' . PLAY_HISTORY_LOG);
	        } else {
	            fwrite($fh, $historyItem . "\n");
	        	fclose($fh);
	        }
		}
	}
}
// Allo Boss 2 (Sync DSP volume to PCM volume)
function updBoss2DopVolume () {
	$masterVol = sysCmd('/var/www/util/sysutil.sh get-alsavol Master')[0];
	$digitalVol = sysCmd('/var/www/util/sysutil.sh get-alsavol Digital')[0];

	if ($digitalVol != $masterVol) {
		sysCmd('amixer -c 0 sset Digital ' . $masterVol);
		//workerLog('Boss 2 Digital volume sync');
	}
}

// MAINTENANCE TASK

// Miscellaneous cleanup
function chkMaintenance() {
	$GLOBALS['maint_interval'] = $GLOBALS['maint_interval'] - (WORKER_SLEEP / 1000000);

	if ($GLOBALS['maint_interval'] <= 0) {
		// Clear logs
		$result = sysCmd('/var/www/util/sysutil.sh "clear-syslogs"');
		if (!empty($result)) {
			workerLog('worker: Maintenance: WARNING: Problem clearing system logs');
			workerLog('worker: Maintenance: ' . $result[0]);
		}

		// Compact SQLite database
		$result = sysCmd('sqlite3 /var/local/www/db/moode-sqlite3.db "vacuum"');
		if (!empty($result)) {
			workerLog('worker: Maintenance: WARNING: Problem compacting SQLite database');
			workerLog('worker: Maintenance: ' . $result[0]);
		}

		// Purge temp or unwanted resources
		// - There shouldn't be any symlinks in the web root
		sysCmd('find /var/www/ -type l -delete');
		// - The only session file should be the one named sess_$_SESSION['sessionid']
		purgeSessionFiles();
		// - Reset maintenance interval
		$GLOBALS['maint_interval'] = $_SESSION['maint_interval'];

		debugLog('Maintenance completed');
	}
}

// RUN QUEUED JOBS SUBMITTED BY CONFIG SCREENS / WEBUI

function runQueuedJob() {
	$_SESSION['w_lock'] = 1;

	// No need to log screen saver resets
	if ($_SESSION['w_queue'] != 'reset_screen_saver') {
		workerLog('worker: Job ' . $_SESSION['w_queue']);
	}

	switch ($_SESSION['w_queue']) {
		// Screen saver reset
		case 'reset_screen_saver':
			$GLOBALS['scnsaver_timeout'] = $_SESSION['scnsaver_timeout'];
			$GLOBALS['scnactive'] = '0';
			break;

		// Menu Update library, Context menu, Update this folder
		case 'update_library':
			// Reset counts
			$_SESSION['mpd_dbupdate_count'] = 0;
			$_SESSION['mpd_dbanalyze_count'] = 0;
			// Truncate MPD log
			workerLog('worker: Truncate MPD log');
			truncateMpdLog();
			// Clear libcache then update MPD database or an individual folder
			workerLog('worker: Clear Library tag cache');
			clearLibCacheAll();
			workerLog('mpdindex: Start');
			$cmd = empty($_SESSION['w_queueargs']) ? 'update' : 'update "' . escapeDblQuotes(html_entity_decode($_SESSION['w_queueargs'])) . '"';
			workerLog('mpdindex: Cmd (' . $cmd . ')');
			workerLog('mpdindex: Scanning');
			if (false === ($sock = openMpdSock('localhost', 6600))) {
				workerLog('worker: CRITICAL ERROR: runQueuedJob() ' . $_SESSION['w_queue'] . ': Connection to MPD failed');
			} else {
				sendMpdCmd($sock, $cmd);
				$resp = readMpdResp($sock);
				closeMpdSock($sock);
				// Update thumbnails
				workerLog('worker: Update thumbnail cache');
				$result = sysCmd('pgrep -c thumb-gen.php');
				if ($result[0] == '0') {
					sysCmd('/var/www/util/thumb-gen.php > /dev/null 2>&1 &');
				}
				$GLOBALS['check_library_update'] = '1';
			}
			break;

		// lib-config jobs
		case 'regen_library':
			// Reset counts
			$_SESSION['mpd_dbupdate_count'] = 0;
			$_SESSION['mpd_dbregen_count'] = 0;
			$_SESSION['mpd_dbanalyze_count'] = 0;
			// Truncate MPD log
			workerLog('worker: Truncate MPD log');
			truncateMpdLog();
			// Clear libcache then regen MPD database
			workerLog('worker: Clear Library tag cache');
			clearLibCacheAll();
			workerLog('mpdindex: Start');
			workerLog('mpdindex: Cmd (rescan)');
			workerLog('mpdindex: Scanning');
			if (false === ($sock = openMpdSock('localhost', 6600))) {
				workerLog('worker: CRITICAL ERROR: runQueuedJob() ' . $_SESSION['w_queue'] . ': Connection to MPD failed');
			} else {
				sendMpdCmd($sock, 'rescan');
				$resp = readMpdResp($sock);
				closeMpdSock($sock);
				// Clear thmcache then regen thumbnails
				workerLog('worker: Clear thumbnail cache');
				sysCmd('rm -rf ' . THMCACHE_DIR);
				sysCmd('mkdir ' . THMCACHE_DIR);
				$result = sysCmd('pgrep -c thumb-gen.php');
				if ($result[0] == '0') {
					sysCmd('/var/www/util/thumb-gen.php > /dev/null 2>&1 &');
				}
				$GLOBALS['check_library_regen'] = '1';
			}
			break;
		case 'analyze_library':
			sysCmd('/var/www/util/libstats.php > /dev/null 2>&1 &');
			break;
		case 'regen_thmcache':
			sysCmd('rm -rf ' . THMCACHE_DIR);
			sysCmd('mkdir ' . THMCACHE_DIR);
			sysCmd('/var/www/util/thumb-gen.php > /dev/null 2>&1 &');
			break;
		case 'nas_source_cfg':
			clearLibCacheAll();
			nasSourceCfg($_SESSION['w_queueargs']);
			break;
		case 'nvme_source_cfg':
			clearLibCacheAll();
			nvmeSourceCfg($_SESSION['w_queueargs']);
			break;
		case 'nvme_format_drive':
			$parts = explode(',', $_SESSION['w_queueargs']);
			$device = $parts[0];
			$status = $parts[1]; // Could be existing label or status (Unformatted, Not ext4, Not labeled)
			$newLabel = $parts[2];
			sendFECmd('nvme_formatting_drive');
			workerLog('worker: Formatting: ' . $device . ', label: ' . $newLabel);
			nvmeFormatDrive($device, $newLabel);
			workerLog('worker: Format complete');
			break;
		case 'sata_source_cfg':
			clearLibCacheAll();
			sataSourceCfg($_SESSION['w_queueargs']);
			break;
		case 'fs_mountmon':
			sysCmd('killall -s 9 mountmon.php');
			if ($_SESSION['w_queueargs'] == 'On') {
				sysCmd('/var/www/daemon/mountmon.php > /dev/null 2>&1 &');
			}
			break;
		case 'mpd_ignore':
			// $queueArgs: ignore,type
			$queueArgs = explode(',', $_SESSION['w_queueargs']);
			setMpdIgnore($queueArgs[0], $queueArgs[1]);
			break;

		// Library saved searches
		case 'create_saved_search':
			$file = LIBSEARCH_BASE . $_SESSION['w_queueargs'] . '.json';
			$fh = fopen($file, 'w');
			$data = json_encode(['filter_type' => $_SESSION['library_flatlist_filter'], 'filter_str' => $_SESSION['library_flatlist_filter_str']]);
			fwrite($fh, $data);
			fclose($fh);
			sysCmd('chmod 0777 ' . escapeshellarg($file));
			break;

		// mpd-config jobs
		case 'mpdrestart':
			sysCmd('systemctl restart mpd');
			break;
		case 'usb_audio_hotplug':
			// Queue args: add|remove,cardnum
			$queueArgs = explode(',', $_SESSION['w_queueargs']);
			if (chkRendererActive() === true || $_SESSION['multiroom_tx'] == 'On' || $_SESSION['multiroom_rx'] == 'On') {
				break;
			}
			// Previous output devices, most recent last
			$prevDevices = is_array($_SESSION['usb_audio_prev'] ?? null) ? $_SESSION['usb_audio_prev'] : array();
			if ($queueArgs[0] == 'add') {
				$cardNum = $queueArgs[1];
				if ($cardNum == $_SESSION['cardnum'] || !isUSBDevice($cardNum)) {
					break;
				}
				$deviceName = getAlsaDeviceNames()[$cardNum];
				$prevDevices = array_values(array_diff($prevDevices, array($deviceName, $_SESSION['adevname'])));
				$prevDevices[] = $_SESSION['adevname'];
				$_SESSION['usb_audio_prev'] = array_slice($prevDevices, -8);
			} else {
				// Switch back to the most recent previous device still present if the current one was unplugged
				if ($queueArgs[1] != $_SESSION['cardnum']) {
					break;
				}
				$cardNum = ALSA_EMPTY_CARD;
				while (!empty($prevDevices) && $cardNum == ALSA_EMPTY_CARD) {
					$deviceName = array_pop($prevDevices);
					$cardNum = getAlsaCardNumForDevice($deviceName);
				}
				$_SESSION['usb_audio_prev'] = $prevDevices;
				if ($cardNum == ALSA_EMPTY_CARD) {
					break;
				}
			}
			workerLog('worker: USB audio hotplug: Output device ' . $cardNum . ':' . $deviceName);
			setOutputDevice($cardNum, $deviceName);
			// DAC quiet start: the udev prime ran before this re-selection
			if ($queueArgs[0] == 'add' && ($_SESSION['dac_prime'] ?? '0') == '1') {
				sysCmd('/usr/local/bin/moode-dac-prime controlC' . $cardNum);
			}
			$_SESSION['w_queueargs'] = '1,0'; // $deviceChange,$mixerChange
			// Fall through to mpdcfg
		case 'mpdcfg':
			$playing = sysCmd('mpc status | grep "\[playing\]"');
			sysCmd('mpc stop');

			// Update mpd.conf file
			updMpdConf();

			// Store audio formats
			$_SESSION['audio_formats'] = sysCmd('moodeutl -f')[0];

			// Set ALSA volume to 0dB (100%)
			if ($_SESSION['alsavolume'] != 'none' && $_SESSION['mpdmixer'] != 'hardware') {
				setALSAVolTo0dB($_SESSION['alsavolume_max']);
			}

			// Parse queue args:
			$queueArgs = explode(',', $_SESSION['w_queueargs']);
			$deviceChange = $queueArgs[0];
			$mixerChange = $queueArgs[1];
			if ($mixerChange == 'camilladsp' && $_SESSION['camilladsp'] != 'off') {
				CamillaDSP::setCDSPVolToKnob();
			}

			// Start Camilla volume sync if indicated
			$serviceCmd = CamillaDSP::isMPD2CamillaDSPVolSyncEnabled() ? 'start' : 'stop';
			sysCmd('systemctl ' . $serviceCmd .' mpd2cdspvolume');

			// Restart MPD
			sysCmd('systemctl restart mpd');
			// Ensure MPD ready to accept connections
			if (false === ($sock = openMpdSock('localhost', 6600))) {
				workerLog('worker: CRITICAL ERROR: runQueuedJob() ' . $_SESSION['w_queue'] . ': Connection to MPD failed');
			} else {
				closeMpdSock($sock);

				$startPlay = true;
				// Output device change: 0=no change | 1=changed
				if ($deviceChange == '1') {
					$startPlay = false;
					if ($_SESSION['camilladsp'] != 'off' && $_SESSION['mpdmixer'] != 'null') {
						CamillaDSP::setCDSPVolTo0dB();
					}
					sysCmd('/var/www/util/vol.sh 0');
				}
				// Volume type change: 0=no change | camilladsp | hardware | software | fixed
				if ($mixerChange != '0') {
					$startPlay = false;
					if ($mixerChange == 'camilladsp') {
						sysCmd('/var/www/util/vol.sh -restore');
					} else {
						// Hardware, software or fixed
						if ($_SESSION['camilladsp'] != 'off') {
							CamillaDSP::setCDSPVolTo0dB();
						}
						sysCmd('/var/www/util/vol.sh 0');
					}
				}
				// Start play if was playing
				if (!empty($playing) && $startPlay === true) {
					sysCmd('mpc play');
				}

				// Restart renderers (to catch cardnum change if any)
				if ($_SESSION['btsvc'] == 1) {
					stopBluetooth();
					startBluetooth();
				}
				if ($_SESSION['airplaysvc'] == 1) {
					stopAirPlay();
					startAirPlay();
				}
				if ($_SESSION['spotifysvc'] == 1) {
					stopSpotify();
					startSpotify();
				}
				if ($_SESSION['qobuzsvc'] == 1) {
					stopQobuz();
					startQobuz();
				}
				if ($_SESSION['soloistsvc'] == 1) {
					stopSoloist();
					startSoloist();
				}
				if ($_SESSION['slsvc'] == 1) {
					stopSqueezelite();
					cfgSqueezelite();
					startSqueezelite();
				}
				// Reenable HTTP server (if indicated)
				setMpdHttpd();
			}
			break;
		// snd-config jobs
		case 'i2sdevice':
			cfgI2SDevice();
			updMpdConf($_SESSION['i2sdevice']);
			break;
		case 'alsavolume_max':
			if ($_SESSION['alsavolume'] != 'none' && $_SESSION['mpdmixer'] != 'hardware') {
				setALSAVolTo0dB($_SESSION['w_queueargs']);
			}
			// Update output device cache
			updOutputDeviceCache($_SESSION['adevname']);
			break;
		case 'alsa_output_mode':
		case 'alsa_loopback':
			$playing = sysCmd('mpc status | grep "\[playing\]"');
			sysCmd('mpc stop');

			if ($_SESSION['w_queue'] == 'alsa_output_mode') {
				updMpdConf();
				updOutputDeviceCache($_SESSION['adevname']);
			} else {
				// ALSA loopback
				if ($_SESSION['w_queueargs'] == 'On') {
					sysCmd("sed -i '0,/_audioout__ {/s//_audioout {/' /etc/alsa/conf.d/_sndaloop.conf");
					sysCmd('modprobe snd-aloop');
				} else {
					sysCmd("sed -i '0,/_audioout {/s//_audioout__ {/' /etc/alsa/conf.d/_sndaloop.conf");
					sysCmd('modprobe -r snd-aloop');
				}
			}

			// Restart MPD
			sysCmd('systemctl restart mpd');
			if (false === ($sock = openMpdSock('localhost', 6600))) {
				workerLog('worker: CRITICAL ERROR: runQueuedJob() ' . $_SESSION['w_queue'] . ': Connection to MPD failed');
			} else {
				closeMpdSock($sock);
				if (!empty($playing)) {
					sysCmd('mpc play');
				}
				// Restart renderers
				if ($_SESSION['airplaysvc'] == 1) {
					stopAirPlay();
					startAirPlay();
				}
				if ($_SESSION['spotifysvc'] == 1) {
					stopSpotify();
					startSpotify();
				}
				if ($_SESSION['qobuzsvc'] == 1) {
					stopQobuz();
					startQobuz();
				}
				if ($_SESSION['soloistsvc'] == 1) {
					stopSoloist();
					startSoloist();
				}
				if ($_SESSION['slsvc'] == 1) {
					stopSqueezelite();
					cfgSqueezelite();
					startSqueezelite();
				}
				// Reenable HTTP server (if indicated)
				setMpdHttpd();
			}
			break;
		case 'mpd_httpd':
			if ($_SESSION['w_queueargs'] == '1') {
				sysCmd('mpc enable "' . HTTP_SERVER . '"');
			} else {
				sysCmd('mpc disable "' . HTTP_SERVER . '"');
				if ($_SESSION['audioout'] == 'Local') {
					sysCmd('mpc enable "' . ALSA_DEFAULT . '"');
				}
			}
			break;
		case 'mpd_httpd_port':
			updMpdConf();
			sysCmd('systemctl restart mpd');
			break;
		case 'mpd_httpd_encoder':
			updMpdConf();
			sysCmd('systemctl restart mpd');
			break;
		case 'mpd_httpd_local_audio':
			$cmd = $_SESSION['w_queueargs'] == '1' ? 'enable' : 'disable';
			sysCmd('mpc ' . $cmd . ' "' . ALSA_DEFAULT . '"');
			break;
		// CamillaDSP jobs
		case 'usb_otg_mode':
			updBootConfigTxt('upd_usb_otg_mode', $_SESSION['w_queueargs']);
			break;
		case 'dac_prime':
			// Install/remove the udev prime rule; it takes effect at the next
			// enumeration (reboot or DAC re-plug), so no immediate playback here.
			applyDacPrime($_SESSION['w_queueargs']);
			break;
		// Equalizers/DSP
		case 'alsaequal':
		case 'camilladsp':
		case 'crossfeed':
		case 'eqfa12p':
		case 'invpolarity':
			// Save play state
			$playing = sysCmd('mpc status | grep "\[playing\]"');
			sysCmd('mpc stop');
			// Switch to selected DSP
			switch ($_SESSION['w_queue']) {
				case 'alsaequal':
					$queueArgs = explode(',', $_SESSION['w_queueargs']); // Split out old,new curve names
					if ($_SESSION['alsaequal'] != 'Off') {
						$result = sqlQuery("SELECT curve_values FROM cfg_eqalsa WHERE curve_name='" . $queueArgs[1] . "'", $GLOBALS['dbh']);
						$curve = explode(',', $result[0]['curve_values']);
						foreach ($curve as $key => $value) {
							sysCmd('amixer -D alsaequal cset numid=' . ($key + 1) . ' ' . $value);
						}
					}
					updAudioOutAndBtOutConfs($_SESSION['cardnum'], $_SESSION['alsa_output_mode']);
					break;
				case 'camilladsp':
					$queueArgs = explode(',', $_SESSION['w_queueargs']);
					updAudioOutAndBtOutConfs($_SESSION['cardnum'], $_SESSION['alsa_output_mode']);
					if (!empty($queueArgs[1])) {
						// Reconfigure MPD mixer
						if ($queueArgs[1] == 'change_mixer_to_camilladsp') {
							$volSync = 'on';
							$serviceCmd = 'start';
							$mixerType = 'camilladsp';
						} else if ($queueArgs[1] == 'change_mixer_to_default') {
							$volSync = 'off';
							$serviceCmd = 'stop';
							$mixerType = $_SESSION['alsavolume'] != 'none' ? 'hardware' : 'software';
						}
						changeMPDMixer($mixerType);

						// CamillaDSP volume sync
						phpSession('write', 'camilladsp_volume_sync', $volSync);
						sysCmd('systemctl '. $serviceCmd .' mpd2cdspvolume');
						// Squeezelite (hogs the output so restart to pick up change in _audioout)
						if ($_SESSION['slsvc'] == '1') {
							sysCmd('systemctl restart squeezelite');
						}
						// MPD
						sysCmd('systemctl restart mpd');
						if (false === ($sock = openMpdSock('localhost', 6600))) {
							workerLog('worker: CRITICAL ERROR: runQueuedJob() ' . $_SESSION['w_queue'] . ': Connection to MPD failed');
						} else {
							closeMpdSock($sock);
							// Set volume level
							sysCmd('/var/www/util/vol.sh -restore' );
						}
					}
					break;
				case 'crossfeed':
					updAudioOutAndBtOutConfs($_SESSION['cardnum'], $_SESSION['alsa_output_mode']);
					if ($_SESSION['w_queueargs'] != 'Off') {
						sysCmd('sed -i "/controls/c\controls [ ' . $_SESSION['w_queueargs'] . ' ]" ' . ALSA_PLUGIN_PATH . '/crossfeed.conf');
					}
					break;
				case 'eqfa12p':
					$queueArgs = explode(',', $_SESSION['w_queueargs']); // Split out old,new curve names
					if ($_SESSION['eqfa12p'] != 'Off') {
						$curr = intval($queueArgs[1]);
						$eqfa12p = Eqp12(sqlConnect());
						$config = $eqfa12p->getpreset($curr);
						$eqfa12p->applyConfig($config);
						unset($eqfa12p);
					}
					updAudioOutAndBtOutConfs($_SESSION['cardnum'], $_SESSION['alsa_output_mode']);
					break;
				case 'invpolarity':
					updAudioOutAndBtOutConfs($_SESSION['cardnum'], $_SESSION['alsa_output_mode']);
					break;
			}

			// Regenerate the Bluetooth A2DP sink device (AUDIODEV) for the new DSP head
			updDspAndBtInConfs($_SESSION['cardnum'], $_SESSION['alsa_output_mode']);

			// Restart MPD
			// NOTE: Don't restart if already done in the camillaDSP section
			if ($_SESSION['w_queue'] != 'camilladsp' || ($_SESSION['w_queue'] == 'camilladsp' && empty($queueArgs[1]))) {
				sysCmd('systemctl restart mpd');
				if (false === ($sock = openMpdSock('localhost', 6600))) {
					workerLog('worker: CRITICAL ERROR: runQueuedJob() ' . $_SESSION['w_queue'] . ': Connection to MPD failed');
				} else {
					closeMpdSock($sock);
				}
			}
			// Resume playback
			if (!empty($playing)) {
				sysCmd('mpc play');
			}
			// Restart renderers
			if ($_SESSION['airplaysvc'] == 1) {
				stopAirPlay();
				startAirPlay();
			}
			if ($_SESSION['spotifysvc'] == 1) {
				stopSpotify();
				startSpotify();
			}
			if ($_SESSION['qobuzsvc'] == 1) {
				stopQobuz();
				startQobuz();
			}
			if ($_SESSION['soloistsvc'] == 1) {
				stopSoloist();
				startSoloist();
			}
			// Reenable HTTP server (if indicated)
			setMpdHttpd();

			debugLog('Job ' . $_SESSION['w_queue'] . ': ' .
				'CAMILLA:' . ($_SESSION['camilladsp'] != 'off' ? 'on' : 'off') . ', ' .
				'CFG_MPD:' . $cfgMPD['mixer_type'] . ', ' .
				'SESSION:' . $_SESSION['mpdmixer']
			);
			break;
		case 'mpdcrossfade':
			sysCmd('mpc crossfade ' . $_SESSION['w_queueargs']);
			break;
		// ren-config jobs
		case 'btsvc':
			sysCmd('/var/www/util/sysutil.sh chg-name bluetooth ' . $_SESSION['w_queueargs']);
			stopBluetooth();
			sysCmd('/var/www/util/vol.sh -restore');
			phpSession('write', 'btactive', '0');
			sendFECmd('btactive0');
			if ($_SESSION['btsvc'] == 1) {
				$status = startBluetooth();
				if ($status != 'started') {
					workerLog('worker: ' . $status);
				}
			}
			break;
		case 'bt_pairing_confirm':
			// On: the pairing agent asks the user to confirm the code (DisplayYesNo,
			// Numeric Comparison). Off: Just Works, no confirmation.
			applyBtPairingConfirm($_SESSION['bt_pairing_confirm']);
			sysCmd('systemctl restart bt-agent');
			break;
		case 'reset_bt_auto_disconnect':
			$GLOBALS['bt_auto_disconnect'] = $_SESSION['bt_auto_disconnect'];
			break;
		case 'airplaysvc':
			stopAirPlay();
			if ($_SESSION['airplaysvc'] == 1) {
				startAirPlay();
			}

			if ($_SESSION['w_queueargs'] == 'disconnect_renderer' && $_SESSION['rsmafterapl'] == 'Yes') {
				sysCmd('mpc play');
			}
			break;
		case 'spotifysvc':
			stopSpotify();
			if ($_SESSION['spotifysvc'] == 1) {
				startSpotify();
			}

			if ($_SESSION['w_queueargs'] == 'disconnect_renderer' && $_SESSION['rsmafterspot'] == 'Yes') {
				sysCmd('mpc play');
			}
			break;
		case 'spotify_clear_credentials':
			sysCmd('rm /var/local/www/spotify_cache/credentials.json');
			stopSpotify();
			if ($_SESSION['spotifysvc'] == 1) {
				startSpotify();
			}
			break;
		// Qobuz Connect
		case 'qobuzsvc':
			// A settings save does not need the daemon taken down: pibuz writes
			// its own stores and nudges a running daemon through
			// POST /api/settings/reload, which reloads in place. Restarting
			// ends the Qobuz Connect session instead, and the app has to be
			// pointed at the player again before anything plays. The service
			// toggle and the manual restart button still go the long way.
			if ($_SESSION['w_queueargs'] == 'apply_settings' && $_SESSION['qobuzsvc'] == 1 &&
				!empty(sysCmd('pgrep -x pibuz'))) {
				cfgQobuz();
			} else {
				stopQobuz();
				if ($_SESSION['qobuzsvc'] == 1) {
					startQobuz();
				}
			}
			if ($_SESSION['w_queueargs'] == 'disconnect_renderer' && $_SESSION['rsmafterqbz'] == 'Yes') {
				sysCmd('mpc play');
			}
			break;
		// Spotify Soloist
		case 'soloistsvc':
			stopSoloist();
			if ($_SESSION['soloistsvc'] == 1) {
				startSoloist();
			}
			if ($_SESSION['w_queueargs'] == 'disconnect_renderer' && $_SESSION['rsmaftersol'] == 'Yes') {
				sysCmd('mpc play');
			}
			break;
		case 'soloist_clear_credentials':
			stopSoloist();
			sysCmd('rm -rf ' . SOLOIST_DATA_DIR);
			if ($_SESSION['soloistsvc'] == 1) {
				startSoloist();
			}
			break;
		case 'soloist_clear_cache':
			stopSoloist();
			sysCmd('rm -rf ' . SOLOIST_CACHE_DIR . '/cache');
			if ($_SESSION['soloistsvc'] == 1) {
				startSoloist();
			}
			break;
		case 'install_airplay':
		case 'install_spotify':
		case 'install_qobuz':
		case 'install_soloist':
			// Log file and plugin type
			$fullLog = $_SESSION['home_dir'] . '/' . $_SESSION['w_queue'] . '.log';
			$types = array('install_airplay' => 'airplay', 'install_spotify' => 'spotify-connect', 'install_qobuz' => 'qobuz-connect',
				'install_soloist' => 'soloist');
			$type = $types[$_SESSION['w_queue']];
			// Install plugin
			$plugin = sqlQuery("SELECT plugin FROM cfg_plugin WHERE component='renderer' AND type='" . $type . "'", $GLOBALS['dbh'])[0]['plugin'];
			$suffix = sqlQuery("SELECT value FROM cfg_system WHERE param='pkgid_suffix'", $GLOBALS['dbh'])[0]['value'];
			sysCmd('/var/www/util/plugin-updater.sh "renderer" "' . $type . '" "' . $plugin . $plugin_suffix . '" > "' . $fullLog . '" 2>&1 &');
			break;
		case 'slsvc':
			if ($_SESSION['slsvc'] == '1') {
				cfgSqueezelite();
				startSqueezeLite();
			} else {
				stopSqueezeLite();
			}
			if ($_SESSION['w_queueargs'] == 'disconnect_renderer' && $_SESSION['rsmaftersl'] == 'Yes') {
				sysCmd('mpc play');
			}
			break;
		case 'slrestart':
			if ($_SESSION['slsvc'] == '1') {
				sysCmd('systemctl stop squeezelite');
				startSqueezeLite();
			}
			break;
		case 'slcfgupdate':
			cfgSqueezelite();
			if ($_SESSION['slsvc'] == '1') {
				sysCmd('systemctl stop squeezelite');
				startSqueezeLite();
			}
			break;
		case 'pasvc':
			if ($_SESSION['pasvc'] == '1') {
				startPlexamp();
			} else {
				stopPlexamp();
			}
			if ($_SESSION['w_queueargs'] == 'disconnect_renderer' && $_SESSION['rsmafterpa'] == 'Yes') {
				sysCmd('mpc play');
			}
			break;
		case 'parestart':
			if ($_SESSION['pasvc'] == '1') {
				stopPlexamp();
				startPlexamp();
			}
			break;
		case 'rbsvc':
			if ($_SESSION['rbsvc'] == '1') {
				startRoonBridge();
			} else {
				stopRoonBridge();
			}
			break;
		case 'rbrestart':
			sysCmd('mpc stop');
			stopRoonBridge();
			if ($_SESSION['rbsvc'] == '1') {
				startRoonBridge();
				if ($_SESSION['w_queueargs'] == 'disconnect_renderer' && $_SESSION['rsmafterrb'] == 'Yes') {
					sysCmd('mpc play');
				}
			}
			break;
		case 'bt_disconnect':
			sysCmd('/var/www/util/blu-control.sh -D');
			break;

		case 'multiroom_tx':
			if ($_SESSION['multiroom_tx'] == 'On') {
				// Reconfigure to Dummy sound driver
				$cardNum = loadSndDummy();
				phpSession('write', 'cardnum', $cardNum);
				phpSession('write', 'adevname', TRX_SENDER_NAME);
				phpSession('write', 'amixname', 'Master');
				sqlUpdate('cfg_mpd', sqlConnect(), 'device', $cardNum);
				changeMPDMixer('hardware');

				updAudioOutAndBtOutConfs($cardNum, 'hw');
				updDspAndBtInConfs($cardNum, 'hw');
				updPeppyConfs($cardNum, 'hw');
				sysCmd('systemctl restart mpd');

				startMultiroomSender();
			} else {
				stopMultiroomSender();
				// Reconfigure to Pi HDMI 1
				$cardNum = getAlsaCardNumForDevice(PI_HDMI1);
				phpSession('write', 'cardnum', $cardNum);
				phpSession('write', 'adevname', PI_HDMI1);
				phpSession('write', 'amixname', 'none');
				sqlUpdate('cfg_mpd', sqlConnect(), 'device', $cardNum);
				changeMPDMixer('software');

				updAudioOutAndBtOutConfs($_SESSION['cardnum'], $_SESSION['alsa_output_mode']);
				updDspAndBtInConfs($_SESSION['cardnum'], $_SESSION['alsa_output_mode']);
				updPeppyConfs($_SESSION['cardnum'], $_SESSION['alsa_output_mode']);
				sysCmd('systemctl restart mpd');
				unloadSndDummy();
			}

			// Restart renderers
			if ($_SESSION['airplaysvc'] == 1) {
				stopAirPlay();
				startAirPlay();
			}
			if ($_SESSION['spotifysvc'] == 1) {
				stopSpotify();
				startSpotify();
			}
			if ($_SESSION['qobuzsvc'] == 1) {
				stopQobuz();
				startQobuz();
			}
			if ($_SESSION['soloistsvc'] == 1) {
				stopSoloist();
				startSoloist();
			}
			break;
		case 'multiroom_tx_restart':
			stopMultiroomSender();
			if ($_SESSION['multiroom_tx'] == 'On') {
				startMultiroomSender();
			}
			break;
		case 'multiroom_rx':
			if ($_SESSION['multiroom_rx'] == 'On') {
				sysCmd('mpc stop');

				// TODO: Turn off session based renderers?
				//stopAirPlay();
				//stopSpotify();
				//phpSession('write', 'airplaysvc', '0');
				//phpSession('write', 'spotifysvc', '0');
				//phpSession('write', 'qobuzsvc', '0');

				startMultiroomReceiver();
			} else {
				stopMultiroomReceiver();
			}
			break;
		case 'multiroom_rx_restart':
			stopMultiroomReceiver();
			if ($_SESSION['multiroom_rx'] == 'On') {
				startMultiroomReceiver();
			}
			break;
		case 'multiroom_initvol':
			$level = $_SESSION['w_queueargs'];
			sysCmd('/var/www/util/vol.sh ' . $level); // Sender
			updReceiverVol($level); // Receivers
			break;

		case 'upnpsvc':
			sysCmd('/var/www/util/sysutil.sh chg-name upnp ' . $_SESSION['w_queueargs']);
			sysCmd('systemctl stop upmpdcli');
			if ($_SESSION['upnpsvc'] == 1) {
				startUPnP();
			}
			break;
		case 'minidlna':
			sysCmd('/var/www/util/sysutil.sh chg-name dlna ' . $_SESSION['w_queueargs']);
			sysCmd('systemctl stop minidlna');
			if ($_SESSION['dlnasvc'] == 1) {
				startMiniDlna();
			} else {
				sysCmd('rm -rf /var/cache/minidlna/* > /dev/null');
			}
			break;
		case 'dlnarebuild':
			sysCmd('systemctl stop minidlna');
			sysCmd('rm -rf /var/cache/minidlna/* > /dev/null');
			sleep(2);
			startMiniDlna();
			break;

		// net-config jobs
		case 'netcfg':
			cfgNetworks();
			break;

		// sys-config jobs
		case 'install_update':
			$result = sysCmd('/var/www/util/system-updater.sh ' . getPkgId() . ' > /dev/null 2>&1 &');
			break;
		case 'hostname':
			// Change host name
			sysCmd('/var/www/util/sysutil.sh chg-name host ' . $_SESSION['w_queueargs']);
			// Change MPD zeroconf name
			// NOTE: w_queueargs = "$_SESSION['hostname']" "$_POST['hostname']"
			$name = explode('"', $_SESSION['w_queueargs']); // [1]: $_SESSION['hostname'], [3]: $_POST['hostname']
			$result = sqlQuery("UPDATE cfg_mpd SET value='" . ucfirst($name[3]) . " MPD' WHERE param='zeroconf_name'", $GLOBALS['dbh']);
			sysCmd('/var/www/util/sysutil.sh chg-name mpdzeroconf "' . ucfirst($name[1]) . ' MPD" "' . ucfirst($name[3]) . ' MPD"');
			break;
		case 'timezone':
			sysCmd('/var/www/util/sysutil.sh set-timezone ' . $_SESSION['w_queueargs']);
			break;
		case 'keyboard':
			sysCmd('/var/www/util/sysutil.sh set-keyboard ' . $_SESSION['w_queueargs']);
			break;
		case 'updater_auto_check':
			$_SESSION['updater_auto_check'] = $_SESSION['w_queueargs'];
			$validIPAddress = ($_SESSION['ipaddress'] != '0.0.0.0' && $GLOBALS['wlan0Ip'][0] != explode('/', $_SESSION['ap_network_addr'])[0]);
			$_SESSION['updater_available_update'] = updaterAutoCheck($validIPAddress);
			break;
		case 'cpugov':
			sysCmd('sh -c ' . "'" . 'echo "' . $_SESSION['w_queueargs'] . '" | tee /sys/devices/system/cpu/cpu*/cpufreq/scaling_governor' . "'");
			break;
		case 'pci_express':
			$value = $_SESSION['w_queueargs'];
			updBootConfigTxt('upd_pci_express', $value);
			break;
		case 'reduce_power':
			$value = $_SESSION['w_queueargs'] == 'on' ? '1' : '0';
			sysCmd('rpi-eeprom-config --out /tmp/boot.conf > /dev/null 2>&1');
			sysCmd('sed -i s/^POWER_OFF_ON_HALT=.*/POWER_OFF_ON_HALT=' . $value . '/ /tmp/boot.conf > /dev/null 2>&1');
			sysCmd('rpi-eeprom-config --apply /tmp/boot.conf > /dev/null 2>&1');
			break;
		case 'fan_temp0':
			$value = $_SESSION['w_queueargs'];
			updBootConfigTxt('upd_fan_temp0', $value);
			break;
		case 'p3wifi':
			ctlWifi($_SESSION['w_queueargs']);
			break;
		case 'p3bt':
			ctlBt($_SESSION['w_queueargs']);
			break;
		case 'avahi_options':
			updAvahiOptions($_SESSION['w_queueargs']);
			break;
		case 'dashmon_svc':
			sysCmd('killall -s 9 dashmon.php');
			if ($_SESSION['w_queueargs'] == '1') {
				sysCmd('/var/www/daemon/dashmon.php > /dev/null 2>&1 &');
			}
			break;
		case 'external_antenna':
			$value = $_SESSION['w_queueargs'] == '0' ? '#' : '';
			updBootConfigTxt('upd_external_antenna', $value);
			break;
		case 'mqttsvc':
			stopMqtt();
			if ($_SESSION['mqttsvc'] == '1') {
				startMqtt();
			}
			break;
		case 'mqtt_remove':
			stopMqtt();
			foreach (removeMqtt() as $line) {
				workerLog('worker: MQTT ' . $line);
			}
			break;
		case 'actled': // LED0
			if ($_SESSION['pi_modelnum'] < 5) {
				$led0Trigger = $_SESSION['w_queueargs'] == '0' ? 'none' : 'actpwr';
				sysCmd('echo ' . $led0Trigger . ' | sudo tee /sys/class/leds/ACT/trigger > /dev/null');
			} else {
				$led0Trigger = $_SESSION['w_queueargs'] == '0' ? 'none' : 'mmc0';
				sysCmd('echo ' . $led0Trigger . ' | sudo tee /sys/class/leds/ACT/trigger > /dev/null');
			}
			break;
		case 'pwrled': // LED1
			$led1Brightness = $_SESSION['w_queueargs'] == '0' ? '0' : '255';
			sysCmd('echo ' . $led1Brightness . ' | sudo tee /sys/class/leds/PWR/brightness > /dev/null');
			break;
		case 'tmp2ram':
			sysCmd('systemctl ' . $_SESSION['w_queueargs'] . ' tmp.mount');
			break;
		// HTTPS mode
		case 'nginx_https_only':
			if ($_SESSION['w_queueargs'] == '1') {
				$cmd = 'openssl x509 -text -noout -in /etc/ssl/certs/moode.crt | grep "Subject: CN" | cut -d "=" -f 2';
				$CN = trim(sysCmd($cmd)[0]);
				// Check for host name change
				if ($CN != $_SESSION['hostname'] . '.local') {
					if ($_SESSION['nginx_cert_type'] == 'automatic') {
						sysCmd('/var/www/util/gen-cert.sh');
						//DELETE:sysCmd('systemctl restart nginx');
						$status = 'Self-signed cert created for host: ' . $_SESSION['hostname'];
					} else {
						$status = 'WARNING: Manually created cert exists but CN does not match host: ' . $_SESSION['hostname'];
					}
				} else {
					$status = 'Using ' . ucfirst($_SESSION['nginx_cert_type']) . ' cert for host: ' . $_SESSION['hostname'];
				}
				workerLog('worker: ' . $status);

				// Enable HTTPS
				sysCmd('rm -f /etc/nginx/sites-enabled/*');
				sysCmd('ln -s /etc/nginx/sites-available/moode-https.conf /etc/nginx/sites-enabled/moode-https.conf');
				workerLog('worker: HTTPS mode is on');
			} else {
				// Enable HTTP
				sysCmd('rm -f /etc/nginx/sites-enabled/*');
				sysCmd('ln -s /etc/nginx/sites-available/moode-http.conf /etc/nginx/sites-enabled/moode-http.conf');
				workerLog('worker: HTTPS mode is off');
			}
			break;
		case 'clearbrcache':
			sysCmd('/var/www/util/sysutil.sh clearbrcache');
			break;
		case 'fs_smb':
			if ($_SESSION['w_queueargs'] == 'On') {
				// NOTE: wsdd2 starts smbd
				sysCmd('systemctl start wsdd2 nmbd');
			} else {
				sysCmd('systemctl stop smbd nmbd wsdd2');
			}
			break;
		case 'fs_smb_pwd':
			if ($_SESSION['w_queueargs'] == '') {
				// Delete smb userid
				sysCmd('smbpasswd -x ' . $_SESSION['user_id']);
				// Update smb.conf
				sysCmd('sed -i "s/^#map to guest/map to guest/" ' . FS_SMB_CONF);
				sysCmd('sed -i "s/^#guest account/guest account/" ' . FS_SMB_CONF);
				sysCmd('sed -i "s/^admin users/#admin users/" ' . FS_SMB_CONF);
				sysCmd('sed -i "s/^#guest ok/guest ok/" ' . FS_SMB_CONF);
			} else {
				// Add smbuserid and password
				sysCmd('echo -ne "' .
					$_SESSION['fs_smb_pwd'] . "\n" .
					$_SESSION['fs_smb_pwd'] . "\n" .
					'" | smbpasswd -s -a ' . $_SESSION['user_id']);
				// Update smb.conf
				sysCmd('sed -i "s/^map to guest/#map to guest/" ' . FS_SMB_CONF);
				sysCmd('sed -i "s/^guest account/#guest account/" ' . FS_SMB_CONF);
				sysCmd('sed -i "s/^#admin users/admin users/" ' . FS_SMB_CONF);
				sysCmd('sed -i "s/^guest ok/#guest ok/" ' . FS_SMB_CONF);
			}
			break;
		case 'fs_nfs':
			$cmd = $_SESSION['w_queueargs'] == 'On' ? 'start' : 'stop';
			sysCmd('systemctl ' . $cmd . ' nfs-server');
			break;
		case 'fs_nfs_access':
		case 'fs_nfs_options':
			$file = '/etc/exports';
			if (false === ($contents = file_get_contents($file))) {
				workerLog('worker: CRITICAL ERROR: File read failed on ' . $file);
			} else if (empty($contents)) {
				workerLog('worker: CRITICAL ERROR: File ' . $file . ' is empty');
			} else {
				$output = '';
				$line = strtok($contents, "\n");
				while ($line) {
					if (substr($line, 0, 1) == '#') {
						$output .= $line . "\n";
					} else if (substr($line, 0, 9) == '/srv/nfs/') {
						$parts = explode("\t", $line);
						$output .= $parts[0] . "\t" . $_SESSION['fs_nfs_access'] . '(' . $_SESSION['fs_nfs_options'] . ')' . "\n";
					}

					$line = strtok("\n");
				}

				if (false === (file_put_contents($file, $output))) {
					workerLog('worker: CRITICAL ERROR: File write failed on ' . $file);
				}
			}

			// Restart
			if ($_SESSION['fs_nfs'] == 'On') {
				sysCmd('systemctl ' . $_SESSION['w_queueargs'] . ' nfs-server');
			}
			break;
		case 'shellinabox':
			sysCmd('systemctl stop shellinabox');
			if ($_SESSION['w_queueargs'] == '1') {
				sysCmd('systemctl start shellinabox');
			}
			break;
		case 'log2ram':
			sysCmd('systemctl ' . $_SESSION['w_queueargs'] . ' log2ram');
			sysCmd('systemctl ' . $_SESSION['w_queueargs'] . ' log2ram-daily.timer');
			break;
		case 'clearsyslogs':
			sysCmd('/var/www/util/sysutil.sh clear-syslogs');
			break;
		case 'clearplayhistory':
			sysCmd('/var/www/util/sysutil.sh clear-playhistory');
			break;
		case 'compactdb':
			sysCmd('sqlite3 /var/local/www/db/moode-sqlite3.db "vacuum"');
			break;

		// per-config jobs
		case 'local_display':
			if ($_SESSION['w_queueargs'] == '1') {
				startLocalDisplay();
			} else {
				stopLocalDisplay();
			}
			break;
		case 'local_display_url':
			$kioskUrl = $_SESSION['w_queueargs'];
			$kioskUrl .= (strpos($kioskUrl, '?') === false ? '?' : '&') . 'kiosk=1';
			sysCmdSed('s|--app.*|--app="' . addcslashes(addcslashes($kioskUrl, '"\\$`'), "\\&|\n") . '" \\\\|', $_SESSION['home_dir'] . '/.xinitrc');
			stopLocalDisplay();
			startLocalDisplay();
			break;
		case 'local_display_restart':
			stopLocalDisplay();
			startLocalDisplay();
			break;
		case 'disable_gpu_chromium':
			$value = $_SESSION['w_queueargs'] == 'on' ? ' --disable-gpu' : '';
			sysCmd("sed -i 's/--kiosk.*/--kiosk" . $value . "/' ". $_SESSION['home_dir'] . '/.xinitrc');
			if ($_SESSION['local_display'] == '1') {
				stopLocalDisplay();
				startLocalDisplay();
			}
			break;
		case 'enable_peppyalsa':
		case 'peppy_display':
			// Update ALSA configs
			updAudioOutAndBtOutConfs($_SESSION['cardnum'], $_SESSION['alsa_output_mode']);
			updDspAndBtInConfs($_SESSION['cardnum'], $_SESSION['alsa_output_mode']);
			updPeppyConfs($_SESSION['cardnum'], $_SESSION['alsa_output_mode']);
			// Start/stop local display
			if ($_SESSION['w_queueargs'] == '1') {
				unhidePeppyConf();
				startLocalDisplay();
				$resetAlsaCtl = false;
			} else {
				if ($_SESSION['local_display'] == '0') {
					stopLocalDisplay();
				}
				hidePeppyConf();
				$_SESSION['touchmon_svc'] = '0';
				$resetAlsaCtl = true;
			}
			// Restart MPD and Renderers
			restartMpdAndRenderers($resetAlsaCtl);
			break;
		case 'touchmon_svc':
		case 'touchmon_timeout':
			stopLocalDisplay();
			startLocalDisplay();
			break;
		case 'peppy_display_type':
			stopLocalDisplay();
			startLocalDisplay();
			$resetAlsaCtl = false;
			restartMpdAndRenderers($resetAlsaCtl);
			break;
		case 'peppy_display_restart':
			stopLocalDisplay();
			startLocalDisplay();
			$resetAlsaCtl = false;
			restartMpdAndRenderers($resetAlsaCtl);
			break;
		case 'install_moode_meters':
			$plugin = sqlQuery("SELECT plugin FROM cfg_plugin WHERE component='peppydisplay' AND type='moode-meters'", $GLOBALS['dbh'])[0]['plugin'];
			sysCmd('/var/www/util/plugin-updater.sh "peppydisplay" "moode-meters" "' . $plugin . '"');
			break;
		case 'scn_blank':
			setScreenBlankTimeout($_SESSION['w_queueargs']);
			$GLOBALS['scn_blank_timeout'] = $_SESSION['w_queueargs'];
			if ($_SESSION['w_queueargs'] == 'off') {
				sqlQuery("UPDATE cfg_system SET value='0' WHERE param='peppy_scn_blank_active'", $GLOBALS['dbh']);
			}
			stopLocalDisplay();
			startLocalDisplay();
			break;
		case 'scn_cursor':
			$param = $_SESSION['w_queueargs'] == '0' ? ' -- -nocursor' : '';
			sysCmd('sed -i "/ExecStart=/c\ExecStart=/usr/bin/xinit' . $param . '" /lib/systemd/system/localdisplay.service');
			sysCmd('systemctl daemon-reload');
			stopLocalDisplay();
			startLocalDisplay();
			break;
		case 'hdmi_scn_orient':
			if ($_SESSION['w_queueargs'] == 'portrait') {
				sysCmd("sed -i 's/touchscreen catchall\"/touchscreen catchall\""
					. '\n\tOption "CalibrationMatrix" '
					. "\"0 -1 1 1 0 0 0 0 1\"/' /usr/share/X11/xorg.conf.d/40-libinput.conf"
				);
			} else if ($_SESSION['w_queueargs'] == 'landscape') {
				sysCmd('sed -i /CalibrationMatrix/d /usr/share/X11/xorg.conf.d/40-libinput.conf');
			}
			stopLocalDisplay();
			startLocalDisplay();
			break;
		case 'hdmi_enable_4kp60':
			$value = $_SESSION['w_queueargs'] == 'on' ? '1' : '0';
			updBootConfigTxt('upd_hdmi_enable_4kp60', $value);
			break;
		case 'dsi_scn_type':
			// Reset rotation to 0
			updBootConfigTxt('upd_dsi_scn_rotate', '0'); // touch1
			// Remove touch2 touch angle setting
			sysCmd('sed -i /CalibrationMatrix/d /usr/share/X11/xorg.conf.d/40-libinput.conf');
			break;
		case 'dsi_port':
			stopLocalDisplay();
			startLocalDisplay();
			break;
		case 'dsi_scn_brightness':
			updDSIScnBrightness($_SESSION['dsi_scn_type'], $_SESSION['w_queueargs']);
			break;
		case 'dsi_scn_rotate':
		 	// touch1 value: 0 landscape | 180 inverted
			// touch2 value  0 portrait  | 90 | 180 | 270 landscape
			$degree = $_SESSION['w_queueargs'];
			if ($_SESSION['dsi_scn_type'] == '1') {
				// Remove touch2 touch angle setting
				sysCmd('sed -i /CalibrationMatrix/d /usr/share/X11/xorg.conf.d/40-libinput.conf');
				// Update touch1 rotation
				updBootConfigTxt('upd_dsi_scn_rotate', $degree);
			} else if ($_SESSION['dsi_scn_type'] == '2' || $_SESSION['dsi_scn_type'] == 'other') {
				// Only update the touch angle here, xinitrc handles rotation value
				if ($degree == '0') {
					// Remove touch2 touch angle setting
					sysCmd('sed -i /CalibrationMatrix/d /usr/share/X11/xorg.conf.d/40-libinput.conf');
				} else {
					$matrix = X11_TOUCH_ANGLE[$degree];
					// Add touch2 landscape touch angle setting
					sysCmd("sed -i 's/touchscreen catchall\"/touchscreen catchall\""
						. '\n\tOption "CalibrationMatrix" '
						. "\"" . $matrix . "\"/' /usr/share/X11/xorg.conf.d/40-libinput.conf"
					);
				}
				stopLocalDisplay();
				startLocalDisplay();
			}
			break;
		case 'gpio_svc':
			sysCmd('killall -s 9 gpio_buttons.py');
			if ($_SESSION['w_queueargs'] == 1) {
				startGpioBtnHandler();
			}
			break;
		case 'rotaryenc':
			sysCmd('systemctl stop rotenc');
			sysCmd('sed -i "/ExecStart/c\ExecStart=' . '/var/www/daemon/rotenc.py ' . $_SESSION['rotenc_params'] . '"' . ' /lib/systemd/system/rotenc.service');
			sysCmd('systemctl daemon-reload');

			if ($_SESSION['w_queueargs'] == '1') {
				sysCmd('systemctl start rotenc');
			}
			break;
		case 'usb_volknob':
			if ($_SESSION['w_queueargs'] == '1') {
				sysCmd('systemctl enable triggerhappy');
				sysCmd('systemctl start triggerhappy');
			} else {
				sysCmd('systemctl stop triggerhappy');
				sysCmd('systemctl disable triggerhappy');
			}
			break;
		case 'lcdup':
			if ($_SESSION['w_queueargs'] == 1) {
				startLcdUpdater();
			} else {
				sysCmd('killall lcd-updater.sh > /dev/null 2>&1');
 				sysCmd('killall inotifywait > /dev/null 2>&1');
			}
			break;

		// inp-config jobs
		case 'audioin':
			setAudioIn($_SESSION['w_queueargs']);
			break;
		case 'audioout':
			setAudioOut($_SESSION['w_queueargs']);
			break;

		// From Prefs > Appearance
		case 'set_bg_image':
			$imgdata = base64_decode($_SESSION['w_queueargs'], true);
			if ($imgdata === false) {
				workerLog('worker: set_bg_image: base64_decode failed');
			} else {
				$fh = fopen('/var/local/www/imagesw/bgimage.jpg', 'w');
				fwrite($fh, $imgdata);
				fclose($fh);
			}
			break;

		// Radio and Playlist view cover images
		case 'set_ralogo_image':
		case 'set_plcover_image':
			$job = $_SESSION['w_queue'];
			// Split at the last comma: the name may contain commas, the base64 data never does
			$sep = strrpos($_SESSION['w_queueargs'], ',');
			$imgName = substr($_SESSION['w_queueargs'], 0, $sep);
			$imgData = base64_decode(substr($_SESSION['w_queueargs'], $sep + 1), true);

			if ($job == 'set_ralogo_image') {
				$imgDir = RADIO_LOGOS_ROOT;
				$thmDir = 'thumbs/';
			} else {
 				$imgDir = PLAYLIST_COVERS_ROOT;
				$thmDir = '';
			}

			if ($imgData === false) {
				workerLog('worker: '. $job .': base64_decode failed');
			} else {
				// Imported image
				$file = $imgDir . TMP_IMAGE_PREFIX . $imgName . '.jpg';
				$fh = fopen($file, 'w');
				fwrite($fh, $imgData);
				fclose($fh);
				sysCmd('chmod 0777 ' . escapeshellarg($file));

				// Thumbnail
				$imgStr = file_get_contents($file);
				$image = imagecreatefromstring($imgStr);
				// Default to 600px
				$thmW = THM_DEFAULT_W;
				$thmQ = THM_DEFAULT_Q;

				// Image h/w
				$imgW = imagesx($image);
				$imgH = imagesy($image);
				// Thumbnail height
				$thmH = round(($imgH / $imgW) * $thmW);

				// Copy or resample
				if ($imgW * $imgH <= $thmW * $thmH) {
					$resample = false;
					$thmH = $imgH;
					$thmW = $imgW;
				} else {
					$resample = true;
				}

				// Standard thumbnail
				if (($thumb = imagecreatetruecolor($thmW, $thmH)) === false) {
					workerLog('worker: '. $job . ' ERROR: imagecreatetruecolor() ' . $file);
					break;
				}
				if ($resample === true) {
					if (imagecopyresampled($thumb, $image, 0, 0, 0, 0, $thmW, $thmH, $imgW, $imgH) === false) {
						workerLog('worker: '. $job .' ERROR: imagecopyresampled() ' . $file);
						break;
					}
				} else {
					if (imagecopy($thumb, $image, 0, 0, 0, 0, $imgW, $imgH) === false) {
						workerLog('worker: '. $job .' ERROR: imagecopy() ' . $file);
						break;
					}
				}
				if (imagejpeg($thumb, $imgDir . $thmDir . TMP_IMAGE_PREFIX . $imgName . '.jpg', $thmQ) === false) {
					workerLog('worker: '. $job .' ERROR: imagejpeg() ' . $file);
					break;
				}
				if (imagedestroy($thumb) === false) {
					workerLog('worker: '. $job .' ERROR: imagedestroy() ' . $file);
					break;
				}

				if ($job == 'set_ralogo_image') {
					// Small thumbnail
					if (($thumb = imagecreatetruecolor(THM_SM_W, THM_SM_H)) === false) {
						workerLog('worker: '. $job .' ERROR: imagecreatetruecolor() ' . $file);
						break;
					}
					if (imagecopyresampled($thumb, $image, 0, 0, 0, 0, THM_SM_W, THM_SM_H, $imgW, $imgH) === false) {
						workerLog('worker: '. $job .' ERROR: imagecopyresampled() ' . $file);
						break;
					}
					if (imagedestroy($image) === false) {
						workerLog('worker: '. $job .' ERROR: imagedestroy() ' . $file);
						break;
					}
					if (imagejpeg($thumb, $imgDir . $thmDir . TMP_IMAGE_PREFIX . $imgName . '_sm.jpg', THM_SM_Q) === false) {
						workerLog('worker: '. $job .' ERROR: imagejpeg() ' . $file);
						break;
					}
					if (imagedestroy($thumb) === false) {
						workerLog('worker: '. $job .' ERROR: imagedestroy() ' . $file);
						break;
					}
				}
			}

			sysCmd('chmod 0777 "' . $imgDir . $thmDir . TMP_IMAGE_PREFIX . '"*');
			break;

		// Radio Browser favorite to Radio view
		case 'set_rblogo_image':
			$queueArgs = explode('~~~', $_SESSION['w_queueargs'], 2);
			$name = $queueArgs[0];
			$imageData = $queueArgs[1];

			$image = @imagecreatefromstring($imageData);
			if (!$image) {
				workerLog('worker: '. $job .' ERROR: imagecreatefromstring() failed for ' . $name);
				break;
			}

			$w = imagesx($image);
			$h = imagesy($image);
			$ok1 = rbResizeAndSave($image, $w, $h, 400, RADIO_LOGOS_ROOT . $name . '.jpg');
			$ok2 = rbResizeAndSave($image, $w, $h, 200, RADIO_LOGOS_ROOT . 'thumbs/' . $name . '.jpg');
			$ok3 = rbResizeAndSave($image, $w, $h, 80, RADIO_LOGOS_ROOT . 'thumbs/' . $name . '_sm.jpg');

			if ($ok1 && $ok2 && $ok3) {
				if (imagedestroy($image) === false) {
					workerLog('worker: '. $job .' ERROR: imagedestroy() failed for ' . $name);
					break;
				}
			} else {
				workerLog('worker: '. $job .' ERROR: rbResizeAndSave() failed for ' . $name);
				break;
			}

			sysCmd('chmod 0777 "' . RADIO_LOGOS_ROOT . $name . '"*');
			sysCmd('chmod 0777 "' . RADIO_LOGOS_ROOT . 'thumbs/' . $name . '"*');
			break;

		// Other jobs
		case 'reboot':
		case 'poweroff':
			$dbh = sqlConnect();
			// Reset worker ready flag
			$result = sqlQuery("UPDATE cfg_system SET value='0' WHERE param='wrkready'", $dbh);
			workerLog('worker: Ready flag reset');
			// Unmount NAS sources
			$result = sqlQuery("SELECT count() FROM cfg_source", $dbh);
			if ($result[0]['count()'] != '0') {
				nasSourceMount('unmountall');
				workerLog('worker: NAS sources unmounted');
			}
			// Turn display off
			if ($_SESSION['w_queue'] == 'poweroff' && $_SESSION['local_display'] == '1') {
				cecControl('--standby');
				workerLog('worker: Display turned off');
			}
			// Stop all renderers
			workerLog('worker: Stopping renderers');
			stopAllRenderers();
			// Run shutdown script
			workerLog('worker: Running shutdown script');
			sysCmd('cp ' . MOODE_LOG . ' ' . MOODE_PREVLOG);
			sysCmd('/var/local/www/commandw/restart.sh ' . $_SESSION['w_queue']);
			break;
		case 'upd_clock_radio':
			$GLOBALS['clkradio_start_time'] = substr($_SESSION['clkradio_start'], 0, 8);
			$GLOBALS['clkradio_stop_time'] = substr($_SESSION['clkradio_stop'], 0, 8);
			$GLOBALS['clkradio_start_days'] = explode(',', substr($_SESSION['clkradio_start'], 9));
			$GLOBALS['clkradio_stop_days'] = explode(',', substr($_SESSION['clkradio_stop'], 9));
			break;
	}

	// Reset job queue
	$_SESSION['w_queue'] = '';
	$_SESSION['w_queueargs'] = '';
	$_SESSION['w_lock'] = 0;
	$_SESSION['w_active'] = 0;
}

//----------------------------------------------------------------------------//
// VARIOUS HELPER FUNCTIONS
//----------------------------------------------------------------------------//

// DAC quiet start: enable/disable the udev rule that plays a silence burst
// when the selected output card enumerates. The rule ships as a versioned file
// (89-moode-dac-prime.rules.disabled); this renames it .disabled <-> .rules so
// udev either sees it or not. It is a persistent file, so once active it fires at
// enumeration on every boot/hot-plug WITHOUT waiting for the worker; the worker is
// only the authority that decides whether the rule is active, from cfg_system
// dac_prime. The mv is idempotent (no-op when already in the target state),
// so a freshly toggled setting takes effect at the next reboot (or DAC re-plug),
// when the now-active rule triggers at enumeration.
function applyDacPrime($enabled) {
	$ruleActive = '/etc/udev/rules.d/89-moode-dac-prime.rules';
	$ruleDisabled = $ruleActive . '.disabled';
	if ($enabled == '1') {
		sysCmd('mv ' . $ruleDisabled . ' ' . $ruleActive . ' 2>/dev/null');
	} else {
		sysCmd('mv ' . $ruleActive . ' ' . $ruleDisabled . ' 2>/dev/null');
	}
	sysCmd('udevadm control --reload-rules');
}
// Clear MPD log
function truncateMpdLog() {
	sysCmd('truncate ' . MPD_LOG . ' --size 0');
}
// Count number of lines in MPD log for database update or regen
function countMpdLogLines() {
	// update: added
	// update: updating
	// update: removing
	$count = sysCmd('cat ' . MPD_LOG . ' | grep "update: added\|update: updating" | wc -l')[0];
	return $count;
}
// Log info for the active interface (eth0 or wlan0)
function logNetworkInfo($iFace) {
	$ifaceName = $iFace == 'eth0' ? 'Ethernet: ' : 'Wireless: ';
	$method = sqlQuery("SELECT method FROM cfg_network WHERE iface='" . $iFace . "'", $GLOBALS['dbh'])[0]['method'];
	$secondaryDns = sqlQuery("SELECT secdns FROM cfg_network WHERE iface='" . $iFace . "'", $GLOBALS['dbh'])[0]['secdns'];
	$domainName = sysCmd("cat /etc/resolv.conf | awk '/^search/ {print $2; exit}'")[0]; // First entry of possibly many
	$primaryDns = sysCmd("cat /etc/resolv.conf | awk '/^nameserver/ {print $2; exit}'")[0]; // First entry of possibly many
	$primaryDns = !empty($primaryDns) ? $primaryDns : 'none found';
	$secondaryDns = !empty($secondaryDns) ? $secondaryDns : 'not set';
	$domainName = !empty($domainName) ? $domainName : 'none found';

	if ($_SESSION['apactivated'] === false) {
		workerLog('worker: ' . $ifaceName . 'method  ' . $method);
	}
 	workerLog('worker: ' . $ifaceName . 'address ' . sysCmd("ifconfig " . $iFace . " | awk 'NR==2{print $2}'")[0]);
	workerLog('worker: ' . $ifaceName . 'netmask ' . sysCmd("ifconfig " . $iFace . " | awk 'NR==2{print $4}'")[0]);
	workerLog('worker: ' . $ifaceName . 'gateway ' . sysCmd("netstat -nr | awk 'NR==3 {print $2}'")[0]);
	workerLog('worker: ' . $ifaceName . 'pri DNS ' . $primaryDns);
	workerLog('worker: ' . $ifaceName . 'sec DNS ' . $secondaryDns);
	workerLog('worker: ' . $ifaceName . 'domain  ' . $domainName);
}
// Automatic check for system updates
function updaterAutoCheck($validIPAddress) {
	if ($_SESSION['updater_auto_check'] == 'On') {
		workerLog('worker: Software update:      Automatic check on');

		if ($validIPAddress === true) {
			workerLog('worker: Software update:      Checking for available update...');
			$available = checkForUpd($_SESSION['res_software_upd_url'] . '/');
			$thisReleaseDate = explode(" ", getMoodeRel('verbose'))[1];

			if (false === ($availableDate = strtotime($available['Date']))) {
				$msg = 'Invalid remote release date';
			} else if (false === ($thisDate = strtotime($thisReleaseDate))) {
				$msg = 'Invalid local release date ' . $thisReleaseDate;
			} else if ($availableDate <= $thisDate) {
				$msg = 'Software is up to date';
			} else {
				$msg = 'Release ' . $available['Release'] . ', ' . $available['Date'] . ' is available';
			}
			workerLog('worker: Software update:      ' . $msg);
		} else {
			$msg = 'No local IP address or Hotspot is on';
			workerLog('worker: Software update:      Unable to check, ' . $msg);
		}
	} else {
		$msg = 'Automatic check off';
		workerLog('worker: Software update:      ' . $msg);
	}

	return $msg;
}
