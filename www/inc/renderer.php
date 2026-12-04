<?php
/*
 * SPDX-License-Identifier: GPL-3.0-or-later
 * Copyright 2014 The moOde audio player project / Tim Curtis
*/

require_once __DIR__ . '/common.php';
require_once __DIR__ . '/cdsp.php';
require_once __DIR__ . '/multiroom.php';
require_once __DIR__ . '/session.php';
require_once __DIR__ . '/sql.php';

// Bluetooth
// Write the pairing agent's capability file. On ('1') -> DisplayYesNo (the agent asks
// the user to confirm the pairing code); off -> NoInputNoOutput (Just Works). Read by
// bt-agent.service via EnvironmentFile; the caller restarts bt-agent to apply it.
function applyBtPairingConfirm($confirm) {
	$capability = $confirm == '1' ? 'DisplayYesNo' : 'NoInputNoOutput';
	file_put_contents(BT_AGENT_ENV, 'BT_AGENT_CAPABILITY=' . $capability . "\n");
}
function startBluetooth() {
	sysCmd('systemctl start hciuart');
	sysCmd('systemctl start bluetooth');

	// Check for first run (no MAC addr yet) fail
	$result = sysCmd('systemctl status bluetooth | grep -i failed');
	//DEBUG:workerLog(print_r($result, true));
	if (!empty($result)) {
		// Stop/start
		stopBluetooth();
		sysCmd('systemctl start bluetooth');
	}

	// Check for successful daemon startup
	$result = sysCmd('pgrep bluetoothd');
	if (empty($result)) {
		$status = 'ERROR: Bluetooth startup failed';
	} else {
		// Check for controller MAC address
		$result = sysCmd('ls /var/lib/bluetooth');
		if (empty($result)) {
			$status = 'ERROR: Bluetooth MAC address not found';
		} else {
			// All good
			sysCmd('systemctl start bt-agent');
			sysCmd('systemctl start bluealsa');
			sysCmd('/var/www/util/blu-control.sh -i');
			$status = 'started';
		}
	}

	return $status;
}
function stopBluetooth() {
	stopBtMeta();
	sysCmd('systemctl stop bt-agent');
	sysCmd('systemctl stop bluealsa');
	sysCmd('systemctl stop bluetooth');
	sysCmd('killall -s 9 bluealsa-aplay');
}
function startBtMeta() {
	stopBtMeta();
	sysCmd('/var/www/daemon/btmeta.py > /dev/null 2>&1 &');
}
function stopBtMeta() {
	sysCmd("pkill -f '[b]tmeta.py'");
	sysCmd('truncate ' . BTMETA_CACHE_FILE . ' --size 0');
}

// AirPlay
function startAirPlay() {
	if ($_SESSION['airplaysvc_type'] == '2') {
		sysCmd('systemctl start nqptp');
	}

	// Verbose logging
	if ($_SESSION['debuglog'] == '1') {
		$logging = '-v';
		$logFile = SHAIRPORT_SYNC_LOG;
	} else {
		$logging = '';
		$logFile = '/dev/null';
	}

	// Output device
	// TODO: Still necessary with AirPlay 5
	// NOTE: Specifying Loopback instead of _audioout when Multiroom TX is On greatly reduces audio glitches
	$device = $_SESSION['audioout'] == 'Local' ? ($_SESSION['multiroom_tx'] == 'On' ? 'plughw:Loopback,0' : '_audioout') : 'btstream';

	// NOTE: All other params are in /etc/shairport-sync.conf
	$cmd = '/usr/bin/shairport-sync ' . $logging .
		' -a ' . escapeshellarg($_SESSION['airplayname']) . ' ' .
		'-- -d ' . $device . ' > ' . $logFile . ' 2>&1 &';

	// Start AirPlay receiver
	debugLog('startAirPlay(): (' . $cmd . ')');
	sysCmd($cmd);

	// Wait until metadata pipe is ready
	$maxRetries = 3;
	for ($i = 0; $i < $maxRetries; $i++) {
		$result = sysCmd('ls -1 /tmp/shairport-sync-metadata | wc -l')[0];
		//debugLog('result=' . $result);

		if ($result != 0) {
			break;
		}
		debugLog('startAirPlay(): Retry ' . ($i + 1) . ' waiting for metadata pipe');
		sleep(1);
	}

	// Start AirPlay metadata reader
	$cmd = '/var/www/daemon/aplmeta-reader.sh > /dev/null 2>&1 &';
	debugLog('startAirPlay(): (' . $cmd . ')');
	sysCmd($cmd);

	// Truncate metadata file
	sysCmd('truncate ' . APLMETA_CACHE_FILE . ' --size 0');
}
function stopAirPlay($handover = false) {
	$maxRetries = 3;
	// Stop metadata reader components
	for ($i = 0; $i < $maxRetries; $i++) {
		sysCmd('pkill -f -9  aplmeta-reader.sh');
		sysCmd('pkill -f -9  shairport-sync-metadata-reader');
		sysCmd('pkill -f -9  aplmeta.py');
		sysCmd('pkill -9 -fx "cat /tmp/shairport-sync-metadata"');
		// Use the 15 char names from PS -A for some of these
		$result1 = sysCmd('pgrep -cx "aplmeta-reader."')[0]; // aplmeta.sh
		$result2 = sysCmd('pgrep -cx "shairport-sync-"')[0]; // shairport-sync-metadata-reader
		$result3 = sysCmd('pgrep -cx "aplmeta.py"')[0];
		$result4 = sysCmd('pgrep -cfax "cat /tmp/shairport-sync-metadata"')[0];

		// DEBUG
		/*workerLog('result1=' . $result1);
		workerLog('result2=' . $result2);
		workerLog('result3=' . $result3);
		workerLog('result4=' . $result4);
		}*/

		if ($result1 == 0 && $result2 == 0 && $result3 == 0 && $result4 == 0) {
			break;
		}
		workerLog('worker: Retry ' . ($i + 1) . ' stopping AirPlay metadata reader components');
		sleep(1);
	}
	// Stop shairport-sync
	for ($i = 0; $i < $maxRetries; $i++) {
		$result = sysCmd('pkill -c -f -9 "[s]hairport-sync"');
		//workerLog(print_r($result, true));

		$result = sysCmd('pgrep -c -f "[L]C_ALL=C /usr/bin/shairport-sync"')[0];
		//workerLog(print_r($result, true));
		if ($result == 0) {
			break;
		}
		workerLog('worker: Retry ' . ($i + 1) . ' stopping AirPlay (shairport-sync)');
		sleep(1);
	}
	// Stop nqptp
	sysCmd('systemctl stop nqptp');
	stopOrphanedCamillaDSP();

	if (!$handover) {
		// Local
		sysCmd('/var/www/util/vol.sh -restore');
		if (CamillaDSP::isMPD2CamillaDSPVolSyncEnabled()) {
			sysCmd('systemctl restart mpd2cdspvolume');
		}
		// Multiroom receivers
		if ($_SESSION['multiroom_tx'] == "On" ) {
			updReceiverVol('-restore');
		}
	}

	phpSession('write', 'aplactive', '0');
	$GLOBALS['aplactive'] = '0';
	sendFECmd('aplactive0');
}
function getAirPlayVersion($type = 'full') {
	$version = sysCmd('shairport-sync -V | cut -f 1 -d "-"')[0];
	// $type: 'full' or 'major'
	return ($type == 'full' ? $version : substr($version, 0, 1));
}
function isAirPlayInstalled() {
	$installedVersion = sysCmd('dpkg-query --showformat=\'${Version}\n\' --show shairport-sync | grep moode')[0];
	return (empty($installedVersion) ? false : true);
}
function isAirPlayUpgradable() {
	// Ex: 5.0.2-1moode1
	$installedVersion = sysCmd('dpkg-query --showformat=\'${Version}\n\' --show shairport-sync | grep moode')[0];
	$availableVersion = sqlQuery("SELECT version FROM cfg_plugin WHERE component='renderer' AND type='airplay'", sqlConnect())[0]['version'];
	return ($installedVersion == $availableVersion ? false : true);
}

// Spotify Connect
function startSpotify() {
	$result = sqlRead('cfg_spotify', sqlConnect());
	$cfgSpotify = array();
	foreach ($result as $row) {
		$cfgSpotify[$row['param']] = $row['value'];
	}

	// Output device
	$device = $_SESSION['audioout'] == 'Local' ? '_audioout' : 'btstream';

	// Options
	$dither = empty($cfgSpotify['dither']) ? '' : ' --dither ' . escapeshellarg($cfgSpotify['dither']);
	$normalization = $cfgSpotify['volume_normalization'] == 'Yes' ?
		' --enable-volume-normalisation ' .
		' --normalisation-method ' . escapeshellarg($cfgSpotify['normalization_method']) .
		' --normalisation-gain-type ' . escapeshellarg($cfgSpotify['normalization_gain_type']) .
		' --normalisation-pregain ' .  escapeshellarg($cfgSpotify['normalization_pregain']) .
		' --normalisation-threshold ' . escapeshellarg($cfgSpotify['normalization_threshold']) .
		' --normalisation-attack ' . escapeshellarg($cfgSpotify['normalization_attack']) .
		' --normalisation-release ' . escapeshellarg($cfgSpotify['normalization_release']) .
		' --normalisation-knee ' . escapeshellarg($cfgSpotify['normalization_knee'])
		: '';

	$autoplay = $cfgSpotify['autoplay'] == 'Yes' ? ' --autoplay on' : '';
	$zeroconf = $cfgSpotify['zeroconf'] == 'manual' ? ' --zeroconf-port ' . escapeshellarg($cfgSpotify['zeroconf_port']) : '';

	// Logging
	$logging = $_SESSION['debuglog'] == '1' ? ' -v > ' . LIBRESPOT_LOG : ' > /dev/null';

 	// NOTE: We use --disable-audio-cache because the audio file cache eats disk space.
	$cmd = 'librespot' .
		' --name ' . escapeshellarg($_SESSION['spotifyname']) .
		' --bitrate ' . escapeshellarg($cfgSpotify['bitrate']) .
		' --format ' . escapeshellarg($cfgSpotify['format']) .
		$dither .
		' --mixer softvol' .
		' --initial-volume ' . escapeshellarg($cfgSpotify['initial_volume']) .
		' --volume-ctrl ' . escapeshellarg($cfgSpotify['volume_curve']) .
		' --volume-range ' . escapeshellarg($cfgSpotify['volume_range']) .
		$normalization .
		$autoplay .
		$zeroconf .
		' --cache /var/local/www/spotify_cache --disable-audio-cache --backend alsa --device "' . $device . '"' .
		' --onevent /var/local/www/commandw/spotevent.sh' .
		$logging . ' 2>&1 &';

	debugLog('startSpotify(): (' . $cmd . ')');
	sysCmd($cmd);

	// Truncate metadata file
	sysCmd('truncate ' . SPOTMETA_CACHE_FILE . ' --size 0');
}
function stopSpotify($handover = false) {
	sysCmd('killall -s9 librespot');
	stopOrphanedCamillaDSP();

	if (!$handover) {
		// Local
		sysCmd('/var/www/util/vol.sh -restore');
		if (CamillaDSP::isMPD2CamillaDSPVolSyncEnabled()) {
			sysCmd('systemctl restart mpd2cdspvolume');
		}
		// Multiroom receivers
		if ($_SESSION['multiroom_tx'] == "On" ) {
			updReceiverVol('-restore');
		}
	}

	phpSession('write', 'spotactive', '0');
	$GLOBALS['spotactive'] = '0';
	sendFECmd('spotactive0');
}
function isSpotifyInstalled() {
	$installedVersion = sysCmd('dpkg-query --showformat=\'${Version}\n\' --show librespot | grep moode')[0];
	return (empty($installedVersion) ? false : true);
}
function isSpotifyUpgradable() {
	// Ex: 0.8.0-1moode1
	$installedVersion = sysCmd('dpkg-query --showformat=\'${Version}\n\' --show librespot | grep moode')[0];
	$availableVersion = sqlQuery("SELECT version FROM cfg_plugin WHERE component='renderer' AND type='spotify-connect'", sqlConnect())[0]['version'];
	return ($installedVersion == $availableVersion ? false : true);
}

// Qobuz Connect
// Copyright 2026 @PhilipVinc qbz fork of moode / https://github.com/PhilipVinc/moode
function cfgQobuz() {
	// Settings
	$result = sqlRead('cfg_qobuz', sqlConnect());
	$cfgQobuz = array();
	foreach ($result as $row) {
		$cfgQobuz[$row['param']] = $row['value'];
	}

	$device = $_SESSION['audioout'] == 'Local' ? '_audioout' : 'btstream';
	$volMode = $_SESSION['mpdmixer'] == 'none' ? 'locked' : 'software';

	// QConnect
	sysCmd('pibuz settings set qconnect.startup_mode on');
	sysCmd('pibuz settings set qconnect.device_name ' . escapeshellarg($_SESSION['qobuzname']));
	sysCmd('pibuz settings set qconnect.pairing on');
	sysCmd('pibuz settings set qconnect.volume_mode ' . $volMode);
	sysCmd('pibuz settings set qconnect.initial_volume ' . escapeshellarg($cfgQobuz['initial_volume']));
	// Playback
	sysCmd('pibuz settings set playback.quality ' . escapeshellarg($cfgQobuz['quality']));
	// Audio output
	sysCmd('pibuz settings set audio.device "' . $device . '"');
	sysCmd('pibuz settings set audio.backend alsa');
	sysCmd('pibuz settings set audio.alsa_plugin hw');
	sysCmd('pibuz settings set audio.alsa_hardware_volume false');	// Moode does support hardware volume for renderers
	sysCmd('pibuz settings set audio.alsa_mixer_device auto');
	// Audio other
	sysCmd('pibuz settings set audio.stream_buffer_seconds ' . escapeshellarg($cfgQobuz['stream_buffer_seconds']));
	sysCmd('pibuz settings set audio.stream_window_seconds ' . escapeshellarg($cfgQobuz['stream_window_seconds']));
	sysCmd('pibuz settings set audio.normalization_enabled ' . escapeshellarg($cfgQobuz['normalization_enabled']));
	sysCmd('pibuz settings set audio.gapless_enabled ' . escapeshellarg($cfgQobuz['gapless_enabled']));
	sysCmd('pibuz settings set audio.streaming_only ' . escapeshellarg($cfgQobuz['streaming_only']));
	sysCmd('pibuz settings set audio.stream_first_track ' . escapeshellarg($cfgQobuz['stream_first_track']));
	sysCmd('pibuz settings set audio.cache_to_disk ' . escapeshellarg($cfgQobuz['cache_to_disk']));
	sysCmd('pibuz settings set audio.memory_cache_mb ' . escapeshellarg($cfgQobuz['memory_cache_mb']));
	sysCmd('pibuz settings set audio.alsa_buffer_ms ' . escapeshellarg($cfgQobuz['alsa_buffer_ms']));
	sysCmd('pibuz settings set audio.dac_keepalive_ms ' . escapeshellarg($cfgQobuz['dac_keepalive_ms']));
	sysCmd('pibuz settings set audio.pcm_ring_ms ' . escapeshellarg($cfgQobuz['pcm_ring_ms']));
	sysCmd('pibuz settings set audio.writer_rt_priority ' . escapeshellarg($cfgQobuz['writer_rt_priority']));
	// Event script
	sysCmd('pibuz settings set hooks.script /var/local/www/commandw/qbzevent.sh');
}
function startQobuz() {
	// Logging
	$logging = $_SESSION['debuglog'] == '1' ? ' > ' . PIBUZ_LOG : ' > /dev/null';

	cfgQobuz();

	// Start the daemon
	$cmd = 'pibuz run' . $logging . ' 2>&1 &';
	debugLog('startQobuz(): (' . $cmd . ')');
	sysCmd($cmd);

	// Wait for the control API to come up (up to 5 secs)
	for ($i = 0; $i < 10; $i++) {
		usleep(500000);
		$result = sysCmd('curl -s -o /dev/null -w "%{http_code}" --max-time 2 http://127.0.0.1:8182/api/status');
		if (!empty($result) && $result[0] == '200') {
			break;
		}
	}
}
function stopQobuz($handover = false) {
	sysCmd('killall pibuz 2> /dev/null');
	for ($i = 0; $i < 15; $i++) {
		if (empty(sysCmd('pgrep -x pibuz'))) {
			break;
		}
		usleep(200000);
	}
	sysCmd('killall -s9 pibuz 2> /dev/null');
	stopOrphanedCamillaDSP();

	if (!$handover) {
		// Local
		sysCmd('/var/www/util/vol.sh -restore');
		if (CamillaDSP::isMPD2CamillaDSPVolSyncEnabled()) {
			sysCmd('systemctl restart mpd2cdspvolume');
		}
		// Multiroom receivers
		if ($_SESSION['multiroom_tx'] == "On" ) {
			updReceiverVol('-restore');
		}
	}

	phpSession('write', 'qbzactive', '0');
	$GLOBALS['qbzactive'] = '0';
	sendFECmd('qbzactive0');
}
function isQobuzInstalled() {
	$installedVersion = sysCmd('dpkg-query --showformat=\'${Version}\n\' --show pibuz | grep moode')[0];
	return (empty($installedVersion) ? false : true);
}
function isQobuzUpgradable() {
	$installedVersion = sysCmd('dpkg-query --showformat=\'${Version}\n\' --show pibuz | grep moode')[0];
	$availableVersion = sqlQuery("SELECT version FROM cfg_plugin WHERE component='renderer' AND type='qobuz-connect'", sqlConnect())[0]['version'];
	return ($installedVersion == $availableVersion ? false : true);
}
function isPibuzInstalled() {
	$result = sysCmd('which pibuz');
	return empty($result) ? false : true;
}
function pibuzVersion() {
	return sysCmd('pibuz --version | awk \'{print $2}\'')[0];
}
function downloadQbzLogs($dbh) {
	$bundleName = 'qobuz-connect-' . $_SESSION['hostname'] . '-' . date('Ymd-His');
	$workDir = '/tmp/' . $bundleName;
	$archive = $workDir . '.tar.gz';

	// The report carries what is NOT already a file: the daemon's own view, the
	// settings moOde pushed, and the audio chain those settings landed in.
	$report = array();
	$report[] = 'QOBUZ CONNECT DIAGNOSTICS';
	$report[] = 'Debug logging    ' . ($_SESSION['debuglog'] == '1' ? 'On' : 'Off: ALERT, Captured log data is not valid');
	$report[] = 'Collected        ' . date('Y-m-d H:i:s T');
	$report[] = 'Pi model         ' . $_SESSION['hdwrrev'];
	$report[] = 'Moode release    ' . getMoodeRel('verbose');
	$report[] = 'Pibuz version     ' . pibuzVersion();
	$report[] = 'Renderer         ' . ($_SESSION['qobuzsvc'] == '1' ? 'On' : 'Off');
	$report[] = 'Audio output     ' . $_SESSION['audioout'];
	$report[] = 'ALSA device      ' . $_SESSION['alsa_output_mode'];
	$report[] = 'DSP              CamillaDSP=' . $_SESSION['camilladsp'] .
		' GraphicEQ=' . $_SESSION['alsaequal'] .
		' ParametricEQ=' . $_SESSION['eqfa12p'] .
		' PolarityInv=' . $_SESSION['invert_polarity'] .
		' Crossfeed=' . $_SESSION['crossfeed'];
	$report[] = 'Other            PeppyALSA=' . ($_SESSION['enable_peppyalsa'] == '1' ? 'On' : 'Off');

	$report[] = '';
	$report[] = '--- Moode settings (cfg_qobuz) ---';
	foreach (sqlRead('cfg_qobuz', $dbh) as $row) {
		$report[] = sprintf('%-26s %s', $row['param'], $row['value']);
	}

	foreach (array(
		'--- Pibuz status ---' => 'pibuz status',
		'--- Pibuz settings ---' => 'pibuz settings show',
		'--- Audio devices ---' => 'aplay -l',
		'--- Memory ---' => 'free -m',
		'--- Pibuz process ---' => 'ps -eo pid,rss,etime,comm | grep -E "pibuz|RSS"',
	) as $heading => $cmd) {
		$report[] = '';
		$report[] = $heading;
		$report = array_merge($report, sysCmd($cmd));
	}

	// $workDir is made by the web user so PHP can write the report into it; the
	// logs are root-owned, so they come across through sysCmd.
	sysCmd('rm -rf ' . $workDir . ' ' . $archive);
	@mkdir($workDir, 0755, true);
	file_put_contents($workDir . '/report.txt', implode("\n", $report) . "\n");
	foreach (array(PIBUZ_LOG, QBZEVENT_LOG, MOODE_LOG) as $log) {
		sysCmd('cp -f ' . $log . ' ' . $workDir . '/');
	}
	sysCmd('chmod -R a+r ' . $workDir);
	sysCmd('tar -czf ' . $archive . ' -C /tmp ' . $bundleName);
	sysCmd('rm -rf ' . $workDir);

	if (!file_exists($archive)) {
		// Notify while the session is still open, or the message is lost.
		$_SESSION['notify']['title'] = NOTIFY_TITLE_ALERT;
		$_SESSION['notify']['msg'] = 'Could not collect the diagnostics. Download cancelled.';
		phpSession('close');
	} else {
		phpSession('close');

		header('Content-Description: File Transfer');
		header('Content-Type: application/gzip');
		header('Content-Transfer-Encoding: binary');
		header('Content-Disposition: attachment; filename="' . $bundleName . '.tar.gz"');
		header('Content-Length: ' . filesize($archive));
		header('Pragma: no-cache');
		header('Expires: 0');
		readfile($archive);
		sysCmd('rm -f ' . $archive);
		exit();
	}
}

// Spotify Soloist
function cfgSoloist() {
	// Settings
	$result = sqlRead('cfg_soloist', sqlConnect());
	$cfgSoloist = array();
	foreach ($result as $row) {
		$cfgSoloist[$row['param']] = $row['value'];
	}

	$device = $_SESSION['audioout'] == 'Local' ? '_audioout' : 'btstream';
	// PipeWire stream volume is cubic: 0-100 -> (n/100)^3
	$volume = sprintf('%.6f', pow($cfgSoloist['initial_volume'] / 100, 3));

	// Private PipeWire/WirePlumber config and state, recreated at each start
	sysCmd('rm -rf ' . SOLOIST_RUNTIME_DIR);
	sysCmd('mkdir -p -m 0700 ' . SOLOIST_RUNTIME_DIR . '/config/pipewire/pipewire.conf.d ' .
		SOLOIST_RUNTIME_DIR . '/config/wireplumber/wireplumber.conf.d ' . SOLOIST_RUNTIME_DIR . '/state');
	$pwConf = SOLOIST_RUNTIME_DIR . '/config/pipewire/pipewire.conf.d/moode.conf';
	$wpConf = SOLOIST_RUNTIME_DIR . '/config/wireplumber/wireplumber.conf.d/moode.conf';
	sysCmd('cp /etc/soloist/pipewire.conf ' . $pwConf);
	sysCmd('cp /etc/soloist/wireplumber.conf ' . $wpConf);
	sysCmdSed('s/^\(\s*api\.alsa\.path\s*=\).*/\1 "' . $device . '"/', $pwConf);
	sysCmdSed('s/^\(\s*node\.stream\.default-playback-volume\s*=\).*/\1 ' . $volume . '/', $wpConf);

	// Volume normalization, read at start from each account's prefs
	$normalize = $cfgSoloist['normalization'] == 'true' ? 'true' : 'false';
	foreach (glob(SOLOIST_DATA_DIR . '/settings/Users/*/prefs') as $prefs) {
		sysCmdSed("\$a audio.normalize_v2=" . $normalize . "\n/^audio\\.normalize_v2=/d", $prefs);
	}
}
function startSoloist() {
	if (isSoloistExpired() === true) {
		workerLog('startSoloist(): Soloist build expired' . (soloistExpiryDate() != '' ? ' on ' . soloistExpiryDate() : '') . ', reinstall it in Renderers config');
		phpSession('write', 'soloistsvc', '0');
		return;
	}
	$apiKey = getSoloistApiKey();
	if ($apiKey === false) {
		workerLog('startSoloist(): No API key, enter it in Spotify Soloist settings');
		return;
	}

	$result = sqlRead('cfg_soloist', sqlConnect());
	$cfgSoloist = array();
	foreach ($result as $row) {
		$cfgSoloist[$row['param']] = $row['value'];
	}

	// Logging
	$logging = $_SESSION['debuglog'] == '1' ? ' -v > ' . SOLOIST_LOG : ' > /dev/null';
	$env = 'env XDG_RUNTIME_DIR=' . SOLOIST_RUNTIME_DIR .
		' XDG_CONFIG_HOME=' . SOLOIST_RUNTIME_DIR . '/config' .
		' XDG_STATE_HOME=' . SOLOIST_RUNTIME_DIR . '/state ';

	// Start PipeWire, then WirePlumber once PipeWire listens (up to 2 secs)
	// NOTE: Both are kept running across a handover, see stopSoloist(). Their config is only recreated when they start
	// since it shares the runtime dir with PipeWire's sockets
	if (empty(sysCmd('pgrep -u root -x pipewire'))) {
		cfgSoloist();
		sysCmd($env . 'pipewire > /dev/null 2>&1 &');
		$pwUp = false;
		for ($i = 0; $i < 20; $i++) {
			usleep(100000);
			if (!empty(sysCmd('ls ' . SOLOIST_RUNTIME_DIR . '/pipewire-0-manager 2> /dev/null'))) {
				$pwUp = true;
				break;
			}
		}
		if ($pwUp === false) {
			workerLog('startSoloist(): PipeWire not listening, WirePlumber may fail to start');
		}
	}
	if (empty(sysCmd('pgrep -u root -x wireplumber'))) {
		sysCmd($env . 'wireplumber > /dev/null 2>&1 &');
	}

	// Start the daemon
	sysCmd('rm -f ' . SOLOIST_DATA_DIR . '/ws.addr ' . SOLOIST_DATA_DIR . '/ws.port');
	$cmd = $env . SOLOIST_BIN .
		' --device-name ' . escapeshellarg($_SESSION['soloistname']) .
		' --api-key ' . escapeshellarg($apiKey) .
		' --data-dir ' . SOLOIST_DATA_DIR .
		' --cache-dir ' . SOLOIST_CACHE_DIR .
		' --cache-size 200' .
		' --initial-volume ' . escapeshellarg($cfgSoloist['initial_volume']) .
		' --pipewire-device moode_audioout' .
		' --ws ' . SOLOIST_WS .
		$logging . ' 2>&1 &';
	debugLog('startSoloist(): (' . str_replace(escapeshellarg($apiKey), '***', $cmd) . ')');
	sysCmd($cmd);

	// Wait for the WebSocket API to come up (up to 5 secs)
	$wsUp = false;
	for ($i = 0; $i < 10; $i++) {
		usleep(500000);
		$result = sysCmd(SOLOIST_BIN . ' ctl -D ' . SOLOIST_DATA_DIR . ' status | grep -c "ws: listening"');
		if (!empty($result) && $result[0] != '0') {
			$wsUp = true;
			break;
		}
	}
	if ($wsUp === false) {
		workerLog('startSoloist(): WebSocket API not reachable, no metadata or volume handling');
	}

	// Event reader
	sysCmd('/var/local/www/commandw/solevent.sh ' . SOLOIST_DATA_DIR . ' > /dev/null 2>&1 &');

	// Truncate metadata file
	sysCmd('truncate ' . SOLMETA_CACHE_FILE . ' --size 0');
}
function stopSoloist($handover = false) {
	sysCmd('pkill -f "commandw/[s]olevent.sh"');
	sysCmd('killall soloist 2> /dev/null');
	for ($i = 0; $i < 15; $i++) {
		if (empty(sysCmd('pgrep -x soloist'))) {
			break;
		}
		usleep(200000);
	}
	sysCmd('killall -s9 soloist 2> /dev/null');
	if ($handover) {
		// NOTE: PipeWire opens the device when it starts: restarted while the new renderer holds it, it would exit.
		// Kept running instead, it releases the device once the stream is gone (up to 3 secs)
		for ($i = 0; $i < 30 && isPlaybackDeviceOpen($_SESSION['cardnum']); $i++) {
			usleep(100000);
		}
	} else {
		sysCmd('pkill -u root -x wireplumber');
		sysCmd('pkill -u root -x pipewire');
	}
	stopOrphanedCamillaDSP();

	if (!$handover) {
		// Local
		sysCmd('/var/www/util/vol.sh -restore');
		if (CamillaDSP::isMPD2CamillaDSPVolSyncEnabled()) {
			sysCmd('systemctl restart mpd2cdspvolume');
		}
		// Multiroom receivers
		if ($_SESSION['multiroom_tx'] == "On" ) {
			updReceiverVol('-restore');
		}
	}

	phpSession('write', 'solactive', '0');
	$GLOBALS['solactive'] = '0';
	sendFECmd('solactive0');
}
function isSoloistInstalled() {
	return file_exists(SOLOIST_BIN);
}
// Version string: soloist 1.3.10.31 build 1793361706 (20261030) (g19412df6ea) (linux/x86_64)
// An expired build exits with code 10
function soloistVersionInfo() {
	static $info = null;
	if ($info === null) {
		$result = sysCmd(SOLOIST_BIN . ' --version; echo "rc=$?"');
		$info = array('version' => '', 'build_date' => '', 'expired' => false);
		foreach ($result as $line) {
			if (preg_match('/^soloist (\S+) .*\((\d{8})\)/', $line, $match)) {
				$info['version'] = $match[1];
				$info['build_date'] = $match[2];
			} else if ($line == 'rc=10') {
				$info['expired'] = true;
			}
		}
	}
	return $info;
}
function soloistVersion() {
	return soloistVersionInfo()['version'];
}
function soloistExpiryDate() {
	$buildDate = soloistVersionInfo()['build_date'];
	if ($buildDate == '') {
		return '';
	}
	return DateTime::createFromFormat('Ymd', $buildDate)->modify('+' . SOLOIST_BUILD_LIFETIME . ' days')->format('Y-m-d');
}
function isSoloistExpired() {
	$expiryDate = soloistExpiryDate();
	return soloistVersionInfo()['expired'] || ($expiryDate != '' && date('Y-m-d') >= $expiryDate);
}
// The key is kept out of the database in a file only www-data can read
function getSoloistApiKey() {
	$apiKey = file_exists(SOLOIST_KEY_FILE) ? trim(file_get_contents(SOLOIST_KEY_FILE)) : '';
	return isValidSoloistApiKey($apiKey) ? $apiKey : false;
}
function clearSoloistApiKey() {
	if (file_exists(SOLOIST_KEY_FILE)) {
		unlink(SOLOIST_KEY_FILE);
	}
}
function setSoloistApiKey($apiKey) {
	if (!isValidSoloistApiKey($apiKey)) {
		return false;
	}
	if (false === (file_put_contents(SOLOIST_KEY_FILE, $apiKey . "\n"))) {
		workerLog('setSoloistApiKey(): file_put_contents failed');
		return false;
	} else {
		return true;
	}
}
function isValidSoloistApiKey($apiKey) {
	return preg_match('/^[A-Za-z0-9_-]{16,128}$/', $apiKey) === 1;
}

// UPnP
function startUPnP() {
	sysCmd('systemctl start upmpdcli');
}
function stopUPnP() {
	sysCmd('systemctl stop upmpdcli');
}

// Squeezelite
function startSqueezeLite() {
	sysCmd('mpc stop');

	if ($_SESSION['alsavolume'] != 'none') {
		sysCmd('/var/www/util/sysutil.sh set-alsavol ' . '"' . $_SESSION['amixname']  . '" ' . $_SESSION['alsavolume_max']);
	}

	sysCmd('systemctl start squeezelite');
}
function stopSqueezeLite() {
	sysCmd('systemctl stop squeezelite');

	sysCmd('/var/www/util/vol.sh -restore');
	if (CamillaDSP::isMPD2CamillaDSPVolSyncEnabled()) {
		sysCmd('systemctl restart mpd2cdspvolume');
	}

	phpSession('write', 'slactive', '0');
	$GLOBALS['slactive'] = '0';
	sendFECmd('slactive0');
}
function cfgSqueezelite() {
	$result = sqlRead('cfg_sl', sqlConnect());

	foreach ($result as $row) {
		$data .= $row['param'] . '=' . $row['value'] . "\n";
	}

	$fh = fopen('/etc/squeezelite.conf', 'w');
	fwrite($fh, $data);
	fclose($fh);
}

// Plexamp
function startPlexamp() {
	sysCmd('mpc stop');
	sysCmd('systemctl start plexamp');
}
function stopPlexamp() {
	sysCmd('systemctl stop plexamp');
	sysCmd('/var/www/util/vol.sh -restore');
	phpSession('write', 'paactive', '0');
	$GLOBALS['paactive'] = '0';
	sendFECmd('paactive0');
}

// RoonBridge
function startRoonBridge() {
	sysCmd('mpc stop');
	sysCmd('systemctl start roonbridge');
}
function stopRoonBridge() {
	sysCmd('systemctl stop roonbridge');
	sysCmd('/var/www/util/vol.sh -restore');
	phpSession('write', 'rbactive', '0');
	$GLOBALS['rbactive'] = '0';
	sendFECmd('rbactive0');
}

// A renderer killed with its output open leaves its CamillaDSP running, holding the device
function stopOrphanedCamillaDSP() {
	sysCmd('pkill -P 1 -x camilladsp');
}

// State of Soloist's PipeWire output (running, idle, suspended, error), empty if it can't be read
function getSoloistOutputState() {
	$result = sysCmd('env XDG_RUNTIME_DIR=' . SOLOIST_RUNTIME_DIR . ' pw-cli info moode_audioout 2> /dev/null | grep -m1 "state:"');
	return preg_match('/state: "(\w+)"/', $result[0] ?? '', $match) ? $match[1] : '';
}

// True if a playback substream of the card is open
function isPlaybackDeviceOpen($cardNum) {
	foreach (glob('/proc/asound/card' . $cardNum . '/pcm*p/sub*/status') as $status) {
		if (trim(file_get_contents($status)) != 'closed') {
			return true;
		}
	}
	return false;
}

// Stop all renderers
function stopAllRenderers() {
	$renderers = array(
		'btsvc'		 => 'stopBluetooth',
		'airplaysvc' => 'stopAirPlay',
		'spotifysvc' => 'stopSpotify',
		'qobuzsvc'	 => 'stopQobuz',
		'soloistsvc' => 'stopSoloist',
		'upnpsvc'	 => 'stopUPnP',
		'slsvc'		 => 'stopSqueezeLite',
		'pasvc'		 => 'stopPlexamp',
		'rbsvc'		 => 'stopRoonBridge'
	);

	// Watchdog (so monitored renderers are not auto restarted)
	sysCmd('killall -s9 watchdog.sh');
	workerLog('stopAllRenderers(): watchdog stopped');

	// Renderers
	foreach ($renderers as $svc => $stopFunction) {
		if ($_SESSION[$svc] == '1') {
			$stopFunction();
			workerLog('stopAllRenderers(): ' . $svc . ' stopped');
		}
	}
}

// Volume state of the active source, kept by source_ctl.py watch for the REST API and the MQTT bridge
// MPD and Input: the knob follows the volume MPD clients set
function chkRendererWatch() {
	$renderers = array('btactive' => 'bluetooth', 'aplactive' => 'airplay', 'qbzactive' => 'qobuz',
		'slactive' => 'squeezelite', 'solactive' => 'soloist', '' => 'mpd', 'inpactive' => 'mpd');
	$flag = getActiveRenderer();
	$renderer = isset($renderers[$flag]) ? $renderers[$flag] : '';
	if ($renderer != $GLOBALS['renderer_watch']) {
		stopRendererWatch();
		if ($renderer != '') {
			sysCmd('/var/www/util/source_ctl.py ' . $renderer . ' watch > /dev/null 2>&1 &');
		}
		$GLOBALS['renderer_watch'] = $renderer;
	}
}
function stopRendererWatch() {
	sysCmd("pkill -f '[s]ource_ctl.py .* watch'");
	sysCmd('truncate ' . RENDVOL_CACHE_FILE . ' ' . SLMETA_CACHE_FILE . ' --size 0');
	$GLOBALS['renderer_watch'] = '';
}

// Active source, as named by the REST API
function getActiveSource() {
	$sources = array('' => 'mpd', 'inpactive' => 'input', 'btactive' => 'bluetooth',
		'aplactive' => 'airplay', 'spotactive' => 'spotify', 'solactive' => 'soloist', 'qbzactive' => 'qobuz',
		'slactive' => 'squeezelite', 'paactive' => 'plexamp', 'rbactive' => 'roonbridge');
	return $sources[getActiveRenderer()];
}
function isControllableRenderer($source) {
	return in_array($source, array('bluetooth', 'airplay', 'qobuz', 'squeezelite', 'soloist'));
}
function getSourceLabel($source) {
	$labels = array('airplay' => 'AirPlay', 'roonbridge' => 'RoonBridge');
	return isset($labels[$source]) ? $labels[$source] : ucfirst($source);
}

// source_ctl.py command '<renderer> <command> [N]': run by the watch when it is up, else by a new process
// Never both: a command already sent is not sent again
function sourceCtl($args) {
	$sock = @stream_socket_client('unix://' . SOURCE_CTL_SOCKET, $errno, $errstr, 0.2);
	if ($sock === false) {
		return sysCmd('/var/www/util/source_ctl.py ' . $args)[0];
	}
	stream_set_timeout($sock, 10);
	fwrite($sock, $args . "\n");
	$result = fgets($sock);
	fclose($sock);
	return $result === false ? '' : $result;
}

// Volume state of the current source: where the volume lives and what can be controlled
// $rendererCmd: source_ctl.py command run first when the source is a controllable renderer
function getVolumeState($dbh, $rendererCmd = 'get') {
	$source = getActiveSource();

	if (isControllableRenderer($source)) {
		$state = array('volume' => null, 'muted' => 'no', 'source' => $source, 'scope' => 'source',
			'can_volume' => false, 'can_mute' => false, 'can_transport' => false);
		$result = null;
		if ($rendererCmd == 'get') {
			// Kept up to date by source_ctl.py watch while the renderer is active
			$watched = json_decode((string)@file_get_contents(RENDVOL_CACHE_FILE), true);
			if (is_array($watched) && isset($watched['source']) && $watched['source'] == $source) {
				$result = $watched;
			}
		}
		if ($result === null) {
			$result = json_decode(sourceCtl($source . ' ' . $rendererCmd), true);
		}
		if (is_array($result) && !isset($result['error'])) {
			$state = array_merge($state, $result);
		}
		if ($state['can_volume'] === false) {
			$state['alert'] = 'Volume cannot be changed from moOde for ' . getSourceLabel($source);
		}
		return $state;
	}

	$volume = sqlQuery("SELECT value FROM cfg_system WHERE param='volknob'", $dbh)[0]['value'];
	$mute = sqlQuery("SELECT value FROM cfg_system WHERE param='volmute'", $dbh)[0]['value'];
	$state = array('volume' => $volume, 'muted' => ($mute == '0' ? 'no' : 'yes'), 'source' => $source);

	if ($source == 'mpd' || $source == 'input') {
		$mixer = sqlQuery("SELECT value FROM cfg_system WHERE param='mpdmixer'", $dbh)[0]['value'];
		$scopes = array('hardware' => 'dac', 'software' => 'mpd', 'null' => 'camilladsp', 'none' => 'fixed');
		$state['scope'] = $scopes[$mixer];
		$state['can_volume'] = $state['scope'] != 'fixed';
		$state['can_mute'] = $state['can_volume'];
		$state['can_transport'] = $source == 'mpd';
		if ($state['can_volume'] === false) {
			$state['alert'] = 'Volume cannot be changed when MPD volume type is Fixed (0dB)';
		}
	} else {
		// Spotify, RoonBridge, Plexamp (RoonBridge and Plexamp untested)
		$state['scope'] = 'source';
		$state['can_volume'] = false;
		$state['can_mute'] = false;
		$state['can_transport'] = false;
		$state['alert'] = 'Volume cannot be changed from moOde for ' . getSourceLabel($source);
	}

	return $state;
}

// Transport command (toggle | previous | next) sent to the active renderer
function rendererTransport($dbh, $rendererCmd) {
	$state = getVolumeState($dbh, $rendererCmd);
	return $state['can_transport'] === true ? array('state' => isset($state['state']) ? $state['state'] : $rendererCmd) :
		array('alert' => 'Playback cannot be controlled from moOde for ' . getSourceLabel($state['source']));
}
