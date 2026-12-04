<?php
/*
 * SPDX-License-Identifier: GPL-3.0-or-later
 * Copyright 2014 The moOde audio player project / Tim Curtis
 * Copyright 2013 The tsunamp player ui / Andrea Coiutti & Simone De Gregori
*/

set_include_path('/var/www/inc');
error_reporting(E_ERROR);

// Time zone
$timeZone = (string)readlink('/etc/localtime');
$timeZone = strpos($timeZone, 'zoneinfo/') !== false ? substr($timeZone, strpos($timeZone, 'zoneinfo/') + 9) :
	sysCmd("timedatectl | awk -F' ' '/Time zone/{print $3}'")[0];
date_default_timezone_set($timeZone);

// Constants
require_once __DIR__ . '/constants.php';

// Daemon loop sleep intervals
require_once __DIR__ .  '/sleep-interval.php';

// Cross-site POST check
chkPostOrigin();

//----------------------------------------------------------------------------//
// LOGGING
//----------------------------------------------------------------------------//

// Worker message logger
function workerLog($msg, $mode = 'a') {
	$fh = fopen(MOODE_LOG, $mode);
	fwrite($fh, date('Ymd His ') . $msg . "\n");
	fclose($fh);
}

// Debug message logger
function debugLog($msg, $mode = 'a') {
	if (isset($_SESSION['debuglog'])) {
		if ($_SESSION['debuglog'] == '0') {
			return;
		}
	} else {
		if (sqlQuery("SELECT value FROM cfg_system WHERE param='debuglog'", sqlConnect())[0]['value'] == '0') {
			return;
		}
	}

	$fh = fopen(MOODE_LOG, $mode);
	fwrite($fh, date('Ymd His ') . 'DEBUG: ' . $msg . "\n");
	fclose($fh);
}

// Mountmon message logger
function mountmonLog($msg, $mode = 'a') {
	if (!isset($_SESSION['debuglog']) || $_SESSION['debuglog'] == '0') {
		return;
	}
	$fh = fopen(MOUNTMON_LOG, $mode);
	fwrite($fh, date('Ymd His ') . $msg . "\n");
	fclose($fh);
}

// Auto-config message logger
function autoCfgLog($msg, $mode = 'a') {
	$fh = fopen(AUTOCFG_LOG, $mode);
	fwrite($fh, date('Ymd His ') . $msg . "\n");
	fclose($fh);
}

//----------------------------------------------------------------------------//
// SECURITY
//----------------------------------------------------------------------------//

// Validate get/post variables and other args
// Post data can be 3 arrays levels deep for example $_POST['path']['items'][0]...[N]
function chkVariables($variables, $excludedKeys = array()) {
	// DEBUG:
	//workerLog("DBG: chkVariables(): EXCLUDED\n" . print_r($excludedKeys, true));
	//workerLog("DBG: chkVariables(): VARIABLE\n" . print_r($variables, true));
	foreach($variables as $key => $value) {
		// DEBUG
		//workerLog("DBG: ARRAYKEY\n" . print_r($key, true));
		//workerLog("DBG: EXCLUDED\n" . print_r($excludedKeys, true));
		if (!in_array($key, $excludedKeys)) {
			if (is_array($value)) {
				foreach($value as $key2 => $value2) {
					if (is_array($value2)) {
						foreach($value2 as $key3 => $value3) {
							if (!in_array($key3, $excludedKeys)) {
								chkValue($key3, $value3);
							} else {
								debugLog('chkVariables(): Excluded key: ' . $key3);
							}
						}
					} else {
						if (!in_array($key2, $excludedKeys)) {
							chkValue($key2, $value2);
						} else {
							debugLog('chkVariables(): Excluded key: ' . $key2);
						}
					}
				}
			} else {
				chkValue($key, $value);
			}
		} else {
			debugLog('chkVariables(): Excluded key: ' . $key);
		}
	}
}

// Check for bogus $_POST($key) injection
function chkKey($key, $validKeys) {
	$valid = true;
	$msg = '';

	if (!in_array($key, $validKeys, true)) {
		$valid = false;
		$msg = 'Invalid key detected, request denied';
	}

	if ($valid === false) {
		// Write log entry
		workerLog('SECCHK: ' . $msg);
		workerLog('SECCHK: ' . $key);
		// Redirect to '400 Bad request' page and then exit
		http_response_code(400);
		header('Location: /response400.html');
		exit(1);
	} else {
		//debugLog('chkKey(): ' . $key . '| Is valid);
	}
}

// Check for unwanted characters and shell commands
function chkValue($key = 'nokey', $value) {
	$valid = true;
	$msg = '';

	// Check for these shell characters: $ ` | ; < >
	if (!empty($value) && preg_match('/(\$|`|\||\;|<|>)/', $value)) {
		$valid = false;
		$msg = 'Invalid shell characters detected, request denied';
	} else {
		// Check for directory traversal: ../
		if (substr_count($value, '..') > 0) {
			$valid = false;
			$msg = 'Directory traversal detected, request denied';
		} else {
			// Check for embedded shell commands
			foreach (SHL_CMDS as $cmd) {
				if (false !== stripos($value, $cmd)) {
					$valid = false;
					$msg = 'Embedded shell command detected, request denied';
				}
			}
		}
	}

	if ($valid === false) {
		// Write log entry
		workerLog('SECCHK: ' . $msg);
		workerLog('SECCHK: ' . $key . '|' . $value);
		// Redirect to '400 Bad request' page and then exit
		http_response_code(400);
		header('Location: /response400.html');
		exit(1);
	} else {
		//debugLog('chkValue(): ' . $key . '|' . (empty($value) ? 'Value is blank' : $value));
	}
}
// Same as chkValue() except pipe | is excluded
// For: library_flatlist_filter_str, ashuffle_filter
function chkValueEx($key = 'nokey', $value) {
	$valid = true;
	$msg = '';

	// Check for these shell characters: $ ` ; < >
	if (!empty($value) && preg_match('/(\$|`|\;|<|>)/', $value)) {
		$valid = false;
		$msg = 'Invalid shell characters detected, request denied';
	} else {
		// Check for directory traversal: ../
		if (substr_count($value, '..') > 0) {
			$valid = false;
			$msg = 'Directory traversal detected, request denied';
		} else {
			// Check for embedded shell commands
			foreach (SHL_CMDS as $cmd) {
				if (false !== stripos($value, $cmd)) {
					$valid = false;
					$msg = 'Embedded shell command detected, request denied';
				}
			}
		}
	}

	if ($valid === false) {
		// Write log entry
		workerLog('SECCHK: ' . $msg);
		workerLog('SECCHK: ' . $key . '|' . $value);
		// Redirect to '400 Bad request' page and then exit
		http_response_code(400);
		header('Location: /response400.html');
		exit(1);
	} else {
		//debugLog('chkValueEx(): ' . $key . '|' .  (empty($value) ? 'Value is blank' : $value));
	}
}

// Check for directory traversal (a .. path component) in values that carry
// file paths or URLs and are therefore excluded from chkVariables()
function chkPath($key, $value) {
	if (is_array($value)) {
		foreach ($value as $key2 => $value2) {
			chkPath($key2, $value2);
		}
	} else if (in_array('..', explode('/', (string)$value))) {
		workerLog('SECCHK: Directory traversal detected, request denied');
		workerLog('SECCHK: ' . $key . '|' . $value);
		// Redirect to '400 Bad request' page and then exit
		http_response_code(400);
		header('Location: /response400.html');
		exit(1);
	}
}

// Check a playlist or station name used as a file name: no path separator or control character
function chkName($key, $value) {
	if (preg_match('/[\/\x00-\x1f\x7f]/', (string)$value)) {
		workerLog('SECCHK: Invalid name, request denied');
		workerLog('SECCHK: ' . $key . '|' . $value);
		// Redirect to '400 Bad request' page and then exit
		http_response_code(400);
		header('Location: /response400.html');
		exit(1);
	}
}

// Check for SQL injection in the WHERE clause
function chkSQL($sql) {
	// DEBUG:
	//workerLog('DBG: chkSQL(): ' . (empty($sql) ? 'SQL is blank' : $sql));
	$valid = true;
	$msg = '';

	// Check for characters used in SQL injection: " --
	if (!empty($sql) && preg_match('/(\"|\--)/', $sql)) {
		$valid = false;
		$msg = 'Invalid SQL characters detected, request denied';
	} else {
		// Check for embedded SQL commands and and issue warning
		foreach (SQL_CMDS as $cmd) {
			if (false !== stripos($sql, $cmd)) {
				$valid = true;
				$msg = 'Embedded SQL command [' . $cmd . '] . detected, warning only';
				workerLog('SECCHK: ' . $msg);
				workerLog('SECCHK: ' . $sql);
			}
		}
	}

	if ($valid === false) {
		// Write log entry
		workerLog('SECCHK: ' . $msg);
		workerLog('SECCHK: ' . $sql);
		// Redirect to '400 Bad request' page and then exit
		http_response_code(400);
		header('Location: /response400.html');
		exit(1);
	} else {
		//debugLog('chkSQL(): ' . (empty($sql) ? 'SQL is blank' : $sql));
	}
}

// Check for stored Cross-Site Scripting
function chkXSS($file, $element, $value) {
	// DEBUG:
	//workerLog('DBG: chkXSS(): ' . (empty($value) ? 'Data is blank' : $value));
	$valid = true;
	$msg = '';

	// Check for characters used in XSS code
	if (!empty($value) && preg_match('/(\<|\>|\=)/', $value)) {
		$valid = false;
		$msg = 'XSS character detected: tag|value: ' . $element . '|' . $value;
	}

	if ($valid === false) {
		// Write log entry
		workerLog('SECCHK: ' . $msg);
		workerLog('SECCHK: File: ' . $file);
		// DEBUG:
		//workerLog('SECCHK: tag|value: ' . $element . '|' . htmlspecialchars($value, ENT_NOQUOTES));
	} else {
		//debugLog('chkXSS(): ' . (empty($value) ? 'Value is blank' : $value));
	}
}

// Escape a metadata value for the WebUI (HTML content and quoted attributes)
// Same output as encodeHTMLEntities() in js/html-entities.js
function htmlEsc($value) {
	return htmlspecialchars((string)$value, ENT_QUOTES | ENT_SUBSTITUTE);
}

// Check CSRF Token (Cross-Site Request Forgery)
function chkCsrfToken($token) {
	$valid = true;
	$msg = '';
	if (empty($token)) {
		$valid = false;
		$msg = 'Missing post CSRF token, request denied';
	} else if (empty($_SESSION['csrf_token'])) {
		$valid = false;
		$msg = 'Missing session CSRF token, request denied';
	} else if (!hash_equals($_SESSION['csrf_token'], $token)) {
		$valid = false;
		$msg = 'CSRF token hash check failed, request denied';
	}

	if ($valid === false) {
		workerLog('SECCHK: ' . $msg);
		// Redirect to '400 Bad request' page and then exit
		http_response_code(400);
		header('Location: /response400.html');
		exit(1);
	}
	// Optional: Regenerate token after successful submission for single-use protection
	//unset($_SESSION['csrf_token']);
}

// Check the Origin header of a POST (Cross-Site Request Forgery)
// Browsers send it on every POST, other clients (curl, scripts, other players) don't
function chkPostOrigin() {
	if (PHP_SAPI == 'cli' || $_SERVER['REQUEST_METHOD'] != 'POST' || !isset($_SERVER['HTTP_ORIGIN'])) {
		return;
	}

	$originHost = strtolower((string)parse_url($_SERVER['HTTP_ORIGIN'], PHP_URL_HOST));
	$hosts = array($_SERVER['HTTP_HOST'] ?? '');
	if (isset($_SERVER['HTTP_X_FORWARDED_HOST'])) {
		$hosts[] = trim(explode(',', $_SERVER['HTTP_X_FORWARDED_HOST'])[0]);
	}
	foreach ($hosts as $host) {
		if ($originHost != '' && $originHost == strtolower((string)parse_url('http://' . $host, PHP_URL_HOST))) {
			return;
		}
	}

	workerLog('SECCHK: Post origin does not match the host, request denied');
	// Redirect to '400 Bad request' page and then exit
	http_response_code(400);
	header('Location: /response400.html');
	exit(1);
}

// Secret form fields (passwords, API keys): the saved value is never sent to the page
// Return the value to save, '' when Clear is clicked, null to keep the saved value
function secretFieldPost($key, $value) {
	if (isset($_POST['clear'][$key])) {
		return '';
	}
	return $value == '' ? null : $value;
}
// Return the field placeholder and the Clear button class
function secretFieldView($isSet, $emptyPlaceholder = '') {
	return $isSet ? array('••••••••••••••••', '') : array($emptyPlaceholder, 'hide');
}

//----------------------------------------------------------------------------//
// SYSTEM
//----------------------------------------------------------------------------//

// Specify LC_ALL=C to ensure English command output for parsing (@Allsky, @Nutul)
// Execute shell command: Return output as array with newlines "/n" trimmed.
function sysCmd($cmd) {
	exec('sudo LC_ALL=C ' . $cmd . ' 2>&1', $output);
	return $output;
}
// Execute shell command: Return output as string with newlines "\n" included.
function sysCmdStr($cmd) {
	return shell_exec('sudo LC_ALL=C ' . $cmd);
}
// Run an in-place sed edit. Both the expression and the file name are passed as
// single shell-escaped arguments, so config values embedded in the expression
// can't end the quoting and have the rest of the string run as commands.
function sysCmdSed($expr, $file) {
	return sysCmd('sed -i ' . escapeshellarg($expr) . ' ' . escapeshellarg($file));
}
// Escape a value for a sed text or /regex/ so it is matched or written literally
function sedEscape($value) {
	return addcslashes($value, "\\/.*[]^$\n");
}
// Same match as 'pgrep <name>' (process name contains $name) without starting a process
function isProcRunning($name) {
	foreach (glob('/proc/[0-9]*/comm') as $file) {
		if (str_contains((string)@file_get_contents($file), $name)) {
			return true;
		}
	}
	return false;
}

// Get major version (series) SS in 'rSSNN'
function getMoodeSeries() {
	return substr(getMoodeRel(), 1, 2);
}

// Get the userid set in the Pi Imager. It will always be uid:gid 1000:1000
function getUserID() {
	// 1. Cleanup from in-place update (if any)
	// - The moode-player pkg creates /home/pi containing .dircolors, piano.sh amd .xinitrc
	// - Delete '/home/pi' if no corresponding userid exists
	if (file_exists('/home/pi/') && empty(sysCmd('grep ":/home/pi:" /etc/passwd'))) {
		sysCmd('cp /home/pi/.xinitrc /tmp/xinitrc');
		sysCmd('rm -rf /home/pi/');
	}
	// 2. Check for no userid set in Pi Imager
	// - A locked password for userid pi is from the pi-gen image build
	// - It stays locked unless a userid is set in the Pi Imager
	if (sysCmd('cat /etc/shadow | grep "pi:" | cut -d ":" -f 2')[0] == '!') {
		$userId = NO_USERID_DEFINED;
	} else {
		// 3. Get userid and install xinitrc script to homedir
		$userId = sysCmd('grep 1000:1000 /etc/passwd | cut -d: -f1')[0];
		if (file_exists('/tmp/xinitrc')) {
			sysCmd('cp -f /tmp/xinitrc /home/' . $userId . '/.xinitrc');
		}
	}

	return $userId;
}

// hostname -I = 192.168.1.121 fd87:f129:9943:4934:1192:907d:d9b6:e98d
// hostname -I | cut -d " " -f 1 = 192.168.1.121
function getThisIpAddr() {
	return sysCmd('hostname -I | cut -d " " -f 1')[0];
}

// Get release
function getMoodeRel($options = '') {
	// Same parse as moodeutl --mooderel
	$file = file_get_contents('/var/www/footer.min.php');
	$release = str_replace("\n", '', substr($file, strpos($file, 'Release: ') + 9, 17));
	if ($options === 'verbose') {
		// Verbose: 'major.minor.patch yyyy-mm-dd'
		return $release;
	} else {
		// Compact: 'rNNN'
		$str = 'r' . str_replace('.', '', explode(' ', $release)[0]);
		return $str;
	}
}

// Generic delimited file parser
function parseDelimFile($data, $delim) {
	$array = array();
	$line = strtok($data, "\n");

	while ($line) {
		list($param, $value) = explode($delim, $line, 2);
		$array[$param] = $value;
		$line = strtok("\n");
	}

	return $array;
}

// Determine if a renderer is active
function chkRendererActive() {
	$result = sqlQuery("SELECT value from cfg_system WHERE param in (
		'btactive', 'aplactive', 'spotactive', 'qbzactive', 'solactive', 'slactive', 'paactive',
		'rbactive', 'inpactive')", sqlConnect());

	$active = false;
	foreach ($result as $row) {
		if ($row['value'] == '1') {
			$active = true;
		}
	}

	return $active;
}

// Return the active renderer flag, empty string if none
// If several flags are set the first one in this order wins, slactive stays set while no LMS answers
function getActiveRenderer() {
	$result = sqlQuery("SELECT param, value from cfg_system WHERE param in (
		'btactive', 'aplactive', 'spotactive', 'qbzactive', 'solactive', 'slactive', 'paactive',
		'rbactive', 'inpactive')", sqlConnect());

	$flags = array();
	foreach ($result as $row) {
		$flags[$row['param']] = $row['value'];
	}
	foreach (array('inpactive', 'btactive', 'aplactive', 'spotactive', 'solactive', 'qbzactive', 'rbactive', 'paactive', 'slactive') as $flag) {
		if (isset($flags[$flag]) && $flags[$flag] == '1') {
			return $flag;
		}
	}

	return '';
}

// Get Pi revision code information
function getPiRev($option = '--all') {
	// Returns a tab delimited string for --all
	return sysCmd('/var/www/util/pirev.py ' . $option)[0];
/*
/var/www/util/pirev.py --all
0xb04180	CM5	1.0	2GB	Sony UK	BCM2712	5	2

rcode		type	rev	mem	man		proc	num	dsi
---------------------------------------------------
0xb04180	CM5		1.0	2GB	Sony UK	BCM2712	5	2

/var/www/util/pirev.py --help
options:
  -h, --help   show this help message and exit
  -t, --type   Print model type
  -n, --num    Print model number
  -d, --dsi    Print number dsi ports
  -r, --rev    Print model revision
  -m, --mem    Print memory
  -b, --man    Print manufacturer
  -p, --proc   Print processor
  -c, --rcode  Print revision code
  -a, --all    Print all
*/
}

// Return hardware revision
function getHdwrRevShort() {
	$parts = explode("\t", getPiRev('--all'));
	$type = $parts[1];
	$rev = $parts[2];
	$mem = $parts[3];

	if ($type == 'CM3+') {
		$str = 'Allo USBridge SIG [CM3+ Lite 1GB v1.0]';
	} else {
		$str = 'Pi-' . $type . ' ' . $rev . ' ' . $mem;
	}

	return $str;
}

//----------------------------------------------------------------------------//
// PHP TEMPLATING
//----------------------------------------------------------------------------//

// Used in template scripts
// eval("echoTemplate(\"" . php ev("templates/$tpl") . "\");");
function getTemplate($template) {
	return str_replace("\"", "\\\"", implode("", file($template)));
}
function echoTemplate($template) {
	echo $template;
}

function uiNotify($notify) {
	$script .= "<script>\n";
	$script .= "function ui_notify() {\n";
	$script .= "$.pnotify.defaults.history = false;\n";
	$script .= "$.pnotify({";
	$script .= 'title: ' . json_encode((string)$notify['title'], JSON_HEX_TAG | JSON_INVALID_UTF8_SUBSTITUTE) . ',';
	$script .= 'text: ' . json_encode((string)$notify['msg'], JSON_HEX_TAG | JSON_INVALID_UTF8_SUBSTITUTE) . ',';
	$script .= "icon: '',";
	$script .= "delay: " . (isset($notify['duration']) ? strval($notify['duration'] * 1000) : strval(NOTIFY_DURATION_DEFAULT * 1000)) . ",";
	$script .= "opacity: 1.0});\n";
	$script .= "}\n";
	$script .= "</script>\n";
	echo $script;
}

// Store back link for configs
function storeBackLink($section, $tpl) {
	$refererLink = substr($_SERVER['HTTP_REFERER'], strrpos($_SERVER['HTTP_REFERER'], '/'));
	//workerLog('storeBackLink(): refererLink=' . substr($_SERVER['HTTP_REFERER'], strrpos($_SERVER['HTTP_REFERER'], '/')));

	$rootConfigs = array('lib-config', 'snd-config', 'net-config', 'sys-config', 'ren-config', 'per-config');
	$tplConfigs = array(
		'apl-config.html'	=> '/ren-config.php',
		'bkp-config.html'	=> '/sys-config.php',
		'cdsp-config.html' 	=> '/snd-config.php',
		'cdsp-configeditor.html' => '/cdsp-config.php',
		'eqg-config.html'	=> '/snd-config.php',
		'eqp-config.html'	=> '/snd-config.php',
		'gpio-config.html'	=> '/per-config.php',
		'mqtt-config.html'	=> '/sys-config.php',
		'spo-config.html' 	=> '/ren-config.php',
		'sol-config.html' 	=> '/ren-config.php',
		'sqe-config.html'	=> '/ren-config.php',
		'lib-nas-config.html' => '/lib-config.php',
		'lib-nvme-config.html' => '/lib-config.php',
		'lib-nvme-format.html' => '/lib-config.php',
		'lib-sata-config.html' => '/lib-config.php',
		'sys-status.html'	=> '/sys-config.php',
		'upp-config.html' 	=> '/ren-config.php'
	);

	phpSession('open');

	if (array_key_exists($tpl, $tplConfigs)) {
		$_SESSION['config_back_link'] = $tplConfigs[$tpl];
	} else if ($tpl == 'blu-config.html' && $refererLink == '/ren-config.php') {
		$_SESSION['config_back_link'] = '/ren-config.php#bluetooth';
	} else if ($tpl == 'mpd-config.html' && $refererLink == '/snd-config.php') {
		$_SESSION['config_back_link'] = '/snd-config.php#mpd-options';
	} else if ($tpl == 'trx-config.html' && $refererLink == '/snd-config.php') {
		$_SESSION['config_back_link'] = '/snd-config.php#alsa-options';
	} else if ($tpl == 'cdsp-config.html') {
		$_SESSION['config_back_link'] = $_SESSION['alt_back_link'];
	} else if (in_array($section, $rootConfigs)) {
		$_SESSION['config_back_link'] = '/index.php';
	} else if (stripos($_SERVER['HTTP_REFERER'], $section) === false) {
		$_SESSION['config_back_link'] = $refererLink;
	} else {
		//workerLog('storeBackLink(): else block');
	}

	phpSession('close');
}

// Used for 2 levels back: cdsp-configeditor -> cdsp-config -> /index.php
function setAltBackLink() {
	phpSession('open');

	$refererLink = substr($_SERVER['HTTP_REFERER'], strrpos($_SERVER['HTTP_REFERER'], '/'));

	// NOTE: $_SESSION['alt_back_link'] is reset to '' in /index.php
	if (empty($_SESSION['alt_back_link'])) {
		if ($refererLink == '/index.php' || $refererLink == '/') {
			$_SESSION['alt_back_link'] = '/index.php';
		} else {
			$_SESSION['alt_back_link'] = '/snd-config.php#equalizers';
		}
	}

	phpSession('close');
}

//----------------------------------------------------------------------------//
// FRONT-END MESSAGING
//----------------------------------------------------------------------------//

// Send command to front-end via engine-cmd.php
function sendFECmd ($cmd) {
	// DEBUG:
	//workerLog('sendFECmd(): ' . $cmd);
	if (false === ($ports = readPortFile())) {
		// This case is ok and occurs if UI has never been started
		debugLog('sendFECmd(): File open failed, UI has never been opened in Browser');
	} else {
		// Retry until UI connects or retry limit reached
		$retry_limit = 4;
		$retry_count = 0;
		while (count($ports) === 0) {
			++$retry_count;
			$ports = readPortFile() ?: array();
			sleep (1);
			if (--$retry_limit == 0) {
				break;
			}
		}

		foreach ($ports as $port) {
			if (false !== ($sock = socket_create(AF_INET, SOCK_STREAM, SOL_TCP))) {
				// NOTE: A port nothing listens on anymore is dropped by the next updPortFile()
				if (false !== ($result = @socket_connect($sock, '127.0.0.1', $port))) {
					sockWrite($sock, $cmd);
				}
				socket_close($sock);
			} else {
				workerLog('sendFECmd(): Socket create failed');
			}
		}
	}
}

// Ports of the waiting engine-cmd.php requests
function readPortFile() {
	if (false === ($fh = @fopen(PORT_FILE, 'r'))) {
		return false;
	}
	flock($fh, LOCK_SH);
	$ports = preg_split('/\s+/', stream_get_contents($fh), -1, PREG_SPLIT_NO_EMPTY);
	flock($fh, LOCK_UN);
	fclose($fh);
	return $ports;
}

// Add or remove the port of an engine-cmd.php request and drop the ports nothing listens on anymore
// NOTE: Only engine-cmd.php writes the file, it owns it
function updPortFile($port, $action) {
	if (false === ($fh = @fopen(PORT_FILE, 'c+'))) {
		return false;
	}
	flock($fh, LOCK_EX);
	$listening = getLocalListeningPorts();
	$ports = array();
	foreach (preg_split('/\s+/', stream_get_contents($fh), -1, PREG_SPLIT_NO_EMPTY) as $p) {
		// NOTE: Keep every port when the listening ports can't be read
		if ($p != $port && ($listening === false || in_array($p, $listening))) {
			$ports[] = $p;
		}
	}
	if ($action == 'add') {
		$ports[] = (string)$port;
	}
	ftruncate($fh, 0);
	rewind($fh);
	fwrite($fh, empty($ports) ? '' : implode("\n", $ports) . "\n");
	fflush($fh);
	flock($fh, LOCK_UN);
	fclose($fh);
	return true;
}

// TCP ports listening on 127.0.0.1, false if they can't be read
function getLocalListeningPorts() {
	if (false === ($lines = @file('/proc/net/tcp', FILE_IGNORE_NEW_LINES))) {
		return false;
	}
	$ports = array();
	foreach ($lines as $line) {
		$fields = preg_split('/\s+/', trim($line));
		if (isset($fields[3]) && $fields[3] == '0A' && strpos($fields[1], '0100007F:') === 0) {
			$ports[] = (string)hexdec(substr($fields[1], 9));
		}
	}
	return $ports;
}

// Send a pairing decision to the Bluetooth agent (bt_pairing_agent.py) over its
// local socket. $accepted is '1'/'0'; $code is only used for Passkey Entry input.
function sendBtAgentResponse($id, $accepted, $code = '') {
	if (preg_match('/^[0-9a-f]{8}$/', $id) !== 1) {
		return false;
	}
	$msg = 'pairresp,' . $id . ',' . ($accepted == '1' ? '1' : '0');
	if ($code !== '' && ctype_digit((string)$code)) {
		$msg .= ',' . $code;
	}
	if (false === ($sock = socket_create(AF_UNIX, SOCK_DGRAM, 0))) {
		workerLog('sendBtAgentResponse(): Socket create failed');
		return false;
	}
	$result = @socket_sendto($sock, $msg, strlen($msg), 0, BT_AGENT_SOCK);
	socket_close($sock);
	return $result !== false;
}

function sockWrite($sock, $msg) {
    $length = strlen($msg);
	$retryCount = 4;
	for ($i = 0; $i < $retryCount; $i++) {
        if (false === ($sent = socket_write($sock, $msg, $length))) {
			workerLog('sockWrite(): Socket write failed (' . $i . ')');
            return false;
        }

        if ($sent < $length) {
            $msg = substr($msg, $sent);
            $length -= $sent;
        } else {
            return true;
        }
    }
	// We only get here if $i = $retryCount
	workerLog('sockWrite(): Socket write failed after ' . $retryCount . ' tries');
    return false;
}

//----------------------------------------------------------------------------//
// WORKER DAEMON
//----------------------------------------------------------------------------//

// Submit job to worker.php
function submitJob($jobName, $jobArgs = '', $title = '', $msg = '', $duration = NOTIFY_DURATION_DEFAULT) {
	if ($_SESSION['w_lock'] != 1 && $_SESSION['w_queue'] == '') {
		if (phpSession('get_status') != PHP_SESSION_ACTIVE) {
			phpSession('open');
		}
		// For worker.php
		$_SESSION['w_queue'] = $jobName;
		$_SESSION['w_active'] = 1;
		$_SESSION['w_queueargs'] = $jobArgs;

		// For footer.php
		$_SESSION['notify']['title'] = $title;
		$_SESSION['notify']['msg'] = $msg;
		$_SESSION['notify']['duration'] = $duration;

		// NOTE: Session will be closed by caller script

		return true;
	} else {
		//echo json_encode('worker busy');
		$_SESSION['notify']['title'] = NOTIFY_TITLE_INFO;
		$_SESSION['notify']['msg'] = 'System is busy, try again';
		return false;
	}
}

// Wait for worker to process job (Called from cfg scripts)
function waitWorker($caller) {
	// DEBUG:
	//debugLog('waitWorker(): Start ' . $caller . ', w_active=' . $_SESSION['w_active']);
	$loopCnt = 0;

	if ($_SESSION['w_active'] == 1) {
		do {
			usleep(WAITWORKER_SLEEP);
			debugLog('waitWorker(): Wait ' . ++$loopCnt . ' for ' . $caller);

			phpSession('open_ro');
		} while ($_SESSION['w_active'] != 0);
	}
	// DEBUG:
	//debugLog('waitWorker(): End   ' . $caller . ', w_active=' . $_SESSION['w_active']);
}

//----------------------------------------------------------------------------//
// SYSTEM UPDATER
//----------------------------------------------------------------------------//

// $path
// - Remote: cfg_system 'res_software_upd_url'
// - Local:  /var/local/www/
function checkForUpd($path) {
	if (false === ($contents = file_get_contents($path . 'update-' . getPkgId() . '.txt'))) {
		$result['Date'] = 'None';
	} else {
		$result = parseDelimFile($contents, ': ');
	}

	return $result;
}

// Return the update package id (default 'moode') plus an optional suffix for testing
function getPkgId () {
	$result = sqlQuery("SELECT value FROM cfg_system WHERE param='pkgid_suffix'", sqlConnect());
	return 'moode' . getMoodeSeries() . $result[0]['value'];
}

//----------------------------------------------------------------------------//
// BOOT CONFIG.TXT MANAGEMENT
//----------------------------------------------------------------------------//

function chkBootConfigTxt() {
	$lines = file(BOOT_CONFIG_TXT, FILE_IGNORE_NEW_LINES);
	$headerCount = 0;
	if (str_contains($lines[1], CFG_MAIN_FILE_HEADER)) {
		// Line 1 has the correct header
		$headerCount++;

		// Check for rest of headers
		foreach ($lines as $line) {
			//workerLog($line);
			if ($line == CFG_DEVICE_FILTERS_HEADER) {
				$headerCount++;
			}
			if ($line == CFG_GENERAL_SETTINGS_HEADER) {
				$headerCount++;
			}
			if ($line == CFG_DO_NOT_ALTER_HEADER) {
				$headerCount++;
			}
			if ($line == CFG_AUDIO_OVERLAYS_HEADER) {
				$headerCount++;
			}
		}

		// Restore default config if needed
		if ($headerCount == CFG_HEADERS_REQUIRED) {
			$status = 'Required headers present';
		} else {
			$status = 'Required header missing';
		}
	} else {
		$status = 'Main header missing';
	}

	return $status;
}

function updBootConfigTxt($action, $value) {
	switch ($action) {
		case 'upd_audio_overlay':
			// $value: #dtoverlay=none or dtoverlay=actual_overlay
			// Remove the line after CFG_AUDIO_OVERLAYS_HEADER which would be a dtoverlay=audio_overlay line
			sysCmd('sed -i "/' . CFG_AUDIO_OVERLAYS_HEADER . '/{n;d}" ' . BOOT_CONFIG_TXT);
			// Replace the section header and include the audio overlay below it
			sysCmd('sed -i s"/' .
				CFG_AUDIO_OVERLAYS_HEADER . '/' .
				CFG_AUDIO_OVERLAYS_HEADER . '\n' . $value . '/" ' . BOOT_CONFIG_TXT);
			break;
		case 'upd_force_eeprom_read':
			// $value: '#' or ''
			sysCmd('sed -i /' . CFG_FORCE_EEPROM_READ . "/c\\" . $value . CFG_FORCE_EEPROM_READ . ' ' . BOOT_CONFIG_TXT);
			break;
		case 'upd_hdmi_enable_4kp60':
			// $value: '0' or '1'
			sysCmd('sed -i s"/' .
				CFG_HDMI_ENABLE_4KP60 . '=.*/' .
				CFG_HDMI_ENABLE_4KP60 . '=' . $value . '/" ' . BOOT_CONFIG_TXT);
			break;
		case 'upd_dsi_scn_rotate': // touch1 only
			// $value: '0 or 180'
			if ($value == '0') {
				sysCmd('sed -i /' . CFG_PITOUCH_INVERTXY . "/c\\" . '#' . 'dtoverlay=' . CFG_PITOUCH_INVERTXY . ' ' . BOOT_CONFIG_TXT);
				sysCmd('sed -i /' . CFG_DISPLAY_AUTODETECT . "/c\\" . '' . CFG_DISPLAY_AUTODETECT . ' ' . BOOT_CONFIG_TXT);
				sysCmd('sed -i "s/ ' . CFG_PITOUCH_ROTATE_180 . '//"' . ' ' . BOOT_CMDLINE_TXT);
			} else {
				sysCmd('sed -i /' . CFG_PITOUCH_INVERTXY . "/c\\" . '' . 'dtoverlay=' . CFG_PITOUCH_INVERTXY . ' ' . BOOT_CONFIG_TXT);
				sysCmd('sed -i /' . CFG_DISPLAY_AUTODETECT . "/c\\" . '#' . CFG_DISPLAY_AUTODETECT . ' ' . BOOT_CONFIG_TXT);
				sysCmd('sed -i "s/$/ ' . CFG_PITOUCH_ROTATE_180 . '/"' . ' ' . BOOT_CMDLINE_TXT);
			}
			break;
		case 'upd_pci_express':
			// $value: 'auto' or 'gen2' or 'gen3'
			$prefix1 = $value == 'auto' ? '#' : '';
			$prefix2 = $value == 'auto' ? '#' : ($value == 'gen2' ? '#' : '');
			sysCmd('sed -i /' . CFG_PCI_EXPRESS . "$/c\\" . $prefix1 . 'dtparam=' . CFG_PCI_EXPRESS . ' ' . BOOT_CONFIG_TXT);
			sysCmd('sed -i /' . CFG_PCI_EXPRESS_GEN3 . "/c\\" . $prefix2 . 'dtparam=' . CFG_PCI_EXPRESS_GEN3 . ' ' . BOOT_CONFIG_TXT);
			break;
		case 'upd_fan_temp0':
			// $value: '#' or 'threshold,hysteresis,speed'
			if ($value == '#') {
				sysCmd('sed -i s/^dtparam=fan_temp0/#dtparam=fan_temp0/ ' . BOOT_CONFIG_TXT);
			} else {
				$result = sysCmd('cat ' . BOOT_CONFIG_TXT . ' | grep -c -e ^#dtparam=fan_temp0')[0];
				if ($result == '0') {
					sysCmd('sed -i s/^dtparam=fan_temp0.*/dtparam=' . $value . '/ ' . BOOT_CONFIG_TXT);
				} else {
					sysCmd('sed -i s/^#dtparam=fan_temp0.*/dtparam=' . $value . '/ ' . BOOT_CONFIG_TXT);
				}
			}
			break;
		case 'upd_disable_bt':
			// $value: '#' or ''
			sysCmd('sed -i /' . CFG_DISABLE_BT . "/c\\" . $value . 'dtoverlay=' . CFG_DISABLE_BT . ' ' . BOOT_CONFIG_TXT);
			break;
		case 'upd_disable_wifi':
			// $value: '#' or ''
			sysCmd('sed -i /' . CFG_DISABLE_WIFI . "/c\\" . $value . 'dtoverlay=' . CFG_DISABLE_WIFI . ' ' . BOOT_CONFIG_TXT);
			break;
		case 'upd_external_antenna':
			// $value: '#' or ''
			sysCmd('sed -i /' . CFG_EXTERNAL_ANTENNA . "/c\\" . $value . CFG_EXTERNAL_ANTENNA . ' ' . BOOT_CONFIG_TXT);
			break;
	}
}

function formatFanTemp0Params($params) {
	$params = explode(',', $params);
	$threshold = 'fan_temp0=' . ($params[0] * 1000) . ',';
	$hysteresis = 'fan_temp0_hyst=' . (($params[0] - $params[1]) * 1000) . ',';
	$speed =  'fan_temp0_speed=' . $params[2];

	return $threshold . $hysteresis . $speed;
}

//----------------------------------------------------------------------------//
// PERIPHERALS
//----------------------------------------------------------------------------//

function updDSIScnBrightness($screenType, $brightnessValue) {
	sysCmd('/bin/su -c "echo '. $brightnessValue . ' > /sys/class/backlight/*/brightness"');
}
