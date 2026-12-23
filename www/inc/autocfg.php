<?php
/*
 * SPDX-License-Identifier: GPL-3.0-or-later
 * Copyright 2014 The moOde audio player project / Tim Curtis
 * Copyright 2020 @bitlab (@bitkeeper Git)
*/

/**
 * Contains all functionality related the auto-configure settings implementation.
 *
 * NOTE: The Session must be opened by caller prior to calling
 * - autoConfigSettings()
 * - autoConfigExtract()
 * - autoConfig()
 */

require_once __DIR__ . '/common.php';
require_once __DIR__ . '/audio.php';
require_once __DIR__ . '/mpd.php';
require_once __DIR__ . '/music-source.php';
require_once __DIR__ . '/network.php';
require_once __DIR__ . '/peripheral.php';
require_once __DIR__ . '/renderer.php';
require_once __DIR__ . '/session.php';
require_once __DIR__ . '/sql.php';

// Returns an array of settings and handlers for reading/writing the autoConfig file
// - the settings that are supported
// - a read handler for import
// - a write handler for export
function autoConfigSettings() {
	$debug = true;

	// Set just the session var
	function setSessVarOnly($values) {
		$_SESSION[array_key_first($values)] = $values[array_key_first($values)];
	}
	// Set session session var and run a sysCmd call to sysutil.sh
	function setSessVarOnlySysCmd($values, $cmd) {
		$sanitized = escapeshellarg($values[array_key_first($values)]);
		sysCmd('/var/www/util/sysutil.sh '. sprintf($cmd, $sanitized));
		$_SESSION[array_key_first($values)] = $values[array_key_first($values)];
	}
	// Set session var and sql value
	function setSessVarSql($values) {
		phpSession('write', array_key_first($values), $values[array_key_first($values)]);
	}
	// Set session var, sql value and run a sysCmd call to sysutil.sh
	function setSessVarSqlSysCmd($values, $cmd) {
		$sanitized = escapeshellarg($values[array_key_first($values)]);
		sysCmd('/var/www/util/sysutil.sh '. sprintf($cmd, $sanitized));
		phpSession('write', array_key_first($values), $values[array_key_first($values)]);
	}
	// Set session var and sql value as an integer
	function setSessVarSqlInt($values) {
		phpSession('write', array_key_first($values), (string)(int)$values[array_key_first($values)]);
	}
	// True if the value is valid, else log it and the setting is skipped
	function autoCfgChk($key, $value, $valid) {
		if (!$valid) {
			autoCfgLog('autocfg: ERROR: Invalid value for ' . $key . ' (' . $value . ')');
		}
		return $valid;
	}
	// Set cfg_mpd params
	function setCfgMpdParams($values) {
		$dbh = sqlConnect();
		foreach ($values as $key => $value) {
			sqlUpdate('cfg_mpd', $dbh, $key, $value);
		}
	}
	// Get cfg_mpd params
	function getCfgMpdParams($values) {
		$dbh = sqlConnect();
		$str = '';
		foreach ($values as $key) {
			$query = "SELECT param, value FROM cfg_mpd WHERE param='" . $key . "'";
			$result = sqlQuery($query, $dbh);
			$str .= sprintf("%s = \"%s\"\n", $key, $result[0]['value']);
		}
		return $str;
	}
	// Set table params: Can not be directly called as handler, but as shorthand within a handler
	function setCfgTableParams($table, $values, $prefix = '') {
		$dbh = sqlConnect();
		foreach ($values as $key => $value) {
			$param = strlen($prefix) > 0 ? str_replace($prefix, '', $key) : $key;
			$result = sqlUpdate($table, $dbh, $param, $value);
		}
	}
	// Get table params: Can not be directly called as handler, but as shorthand within a handler
	function getCfgTableParams($table, $values, $prefix = '') {
		$dbh = sqlConnect();
		$str ='';
		foreach ($values as $key) {
			$param =  strlen($prefix) > 0 ? str_replace($prefix, '', $key) : $key;
			$query = 'SELECT param, value FROM ' . $table . " WHERE param='" . $param . "'";
			$result = sqlQuery($query, $dbh);
			if ($result) {
				$str .= sprintf("%s = \"%s\"\n", $key, $result[0]['value']);
			}
		}
		return $str;
	}

	// Settings array
	// 'requires' array of autoconfig items that should ALL be present before the handler is executed
	// 'handler'  function for setting the config item
	// 'cmd'      special arg for sysutil.sh when setSessVarSqlSysCmd handler is used
	//
	// NOTE: When adding new session-only vars also add them to util/autocfg-gen.php
	//
	$configHandlers = [
		//
		// Host and renderer names
		//
		'Names',
		['requires' => ['browsertitle'], 'handler' => 'setSessVarSql'],
		['requires' => ['hostname'], 'handler' => 'setSessVarSqlSysCmd', 'cmd' => 'chg-name host ' . escapeshellarg($_SESSION['hostname']) . ' %s'],
		['requires' => ['btname'], 'handler' => 'setSessVarSqlSysCmd', 'cmd' => 'chg-name bluetooth ' . escapeshellarg($_SESSION['btname']) . ' %s'],
		['requires' => ['airplayname'], 'handler' => 'setSessVarSql'],
		['requires' => ['spotifyname'], 'handler' => 'setSessVarSql'],
		['requires' => ['qobuzname'], 'handler' => 'setSessVarSql'],
		['requires' => ['soloistname'], 'handler' => 'setSessVarSql'],
		['requires' => ['squeezelitename'], 'handler' => function($values) {
			$dbh = sqlConnect();
			$currentName= sqlQuery("select value from cfg_sl where param='PLAYERNAME'", $dbh)[0]['value'];
			sqlUpdate('cfg_sl', $dbh, 'PLAYERNAME', $values['squeezelitename']);
			sysCmd('/var/www/util/sysutil.sh chg-name squeezelite ' . escapeshellarg($currentName) . ' ' . escapeshellarg($values['squeezelitename']));
		}, 'custom_write' => function($values) {
			$result = sqlQuery("select value from cfg_sl where param='PLAYERNAME'", sqlConnect());
			return "squeezelitename = \"" . $result[0]['value'] . "\"\n";
		}],
		['requires' => ['upnpname'], 'handler' => 'setSessVarSqlSysCmd', 'cmd' => 'chg-name upnp ' . escapeshellarg($_SESSION['upnpname']) . ' %s'],
		['requires' => ['dlnaname'], 'handler' => 'setSessVarSqlSysCmd', 'cmd' => 'chg-name dlna ' . escapeshellarg($_SESSION['dlnaname']) . ' %s'],
		//
		// System and Startup options
		//
		'System',
		['requires' => ['updater_auto_check'], 'handler' => 'setSessVarOnly'],
		['requires' => ['timezone'], 'handler' => function($values) {
			$validTimezones = explode("\n", trim(shell_exec('timedatectl list-timezones')));
			if (in_array($values['timezone'], $validTimezones)) {
				sysCmd('/var/www/util/sysutil.sh set-timezone ' . $values['timezone']);
				$_SESSION['timezone'] = $values['timezone'];
			} else {
				autoCfgLog('autocfg: ERROR: The timezone (' . $values['timezone'] . ') is not in timedatectl list-timezones');
			}
		}],
		['requires' => ['keyboard'], 'handler' => 'setSessVarOnlySysCmd', 'cmd' => 'set-keyboard %s'],
		['requires' => ['reduce_notifications'], 'handler' => 'setSessVarOnly'],
		['requires' => ['cpugov'], 'handler' => function($values) {
			$availGovs = trim(@file_get_contents('/sys/devices/system/cpu/cpu0/cpufreq/scaling_available_governors'));
			$govList = $availGovs !== '' ? preg_split('/\s+/', $availGovs) : array('performance');
			if (autoCfgChk('cpugov', $values['cpugov'], in_array($values['cpugov'], $govList, true))) {
				phpSession('write', 'cpugov', $values['cpugov']);
				sysCmd('sh -c ' . "'" . 'echo "' . $values['cpugov'] . '" | tee /sys/devices/system/cpu/cpu*/cpufreq/scaling_governor' . "'");
			}
		}],
		['requires' => ['pci_express'], 'handler' => function($values) {
			$_SESSION['pci_express'] = $values['pci_express'];
			$value = $values['pci_express'];
			updBootConfigTxt('upd_pci_express', $value);
		}],
		['requires' => ['tmp2ram'], 'handler' => function($values) {
			$_SESSION['tmp2ram'] = $values['tmp2ram'];
			$value = $values['tmp2ram'];
		}],
		['requires' => ['ready_script'], 'handler' => function($values) {
			$_SESSION['ready_script'] = $values['ready_script'];
			$value = $values['ready_script'];
		}],
		['requires' => ['ready_script_wait'], 'handler' => function($values) {
			$_SESSION['ready_script_wait'] = $values['ready_script_wait'];
			$value = $values['ready_script_wait'];
		}],

		// NOTE: $_SESSION['reduce_power'] is an eeprom config
		// The setting does not need to be restored

		['requires' => ['fan_temp0'], 'handler' => function($values) {
			$_SESSION['fan_temp0'] = $values['fan_temp0'];
			$value = formatFanTemp0Params($values['fan_temp0']);
			updBootConfigTxt('upd_fan_temp0', $value);
		}],
		['requires' => ['p3wifi'], 'handler' => function($values) {
			phpSession('write', 'p3wifi', $values['p3wifi']);
			$value = $values['p3wifi'] == '0' ? '' : '#';
			updBootConfigTxt('upd_disable_wifi', $value);
		}],
		['requires' => ['p3bt'], 'handler' => function($values) {
			phpSession('write', 'p3bt', $values['p3bt']);
			$value = $values['p3bt'] == '0' ? '' : '#';
			updBootConfigTxt('upd_disable_bt', $value);
		}],
		['requires' => ['led_state'], 'handler' => 'setSessVarOnly'],
		['requires' => ['ipaddr_timeout'], 'handler' => 'setSessVarSql'],
		['requires' => ['eth0chk'], 'handler' => 'setSessVarOnly'],
		['requires' => ['avahi_options'], 'handler' => function($values) {
			$_SESSION['avahi_options'] = $values['avahi_options'];
			updAvahiOptions($values['avahi_options']);
		}],
		['requires' => ['dashmon_svc'], 'handler' => 'setSessVarOnly'],
		['requires' => ['external_antenna'], 'handler' => function($values) {
			$_SESSION['external_antenna'] = $values['external_antenna'];
			$value = $values['external_antenna'] == '0' ? '#' : '';
			updBootConfigTxt('upd_external_antenna', $value);
		}],
		['requires' => ['mqttsvc'], 'handler' => 'setSessVarSql'],
		'MQTT',
		['requires' => ['mqtt_host', 'mqtt_port', 'mqtt_username', 'mqtt_password', 'mqtt_tls',
			'mqtt_tls_server_name', 'mqtt_instance', 'mqtt_friendly_name', 'mqtt_topic_prefix',
			'mqtt_discovery_prefix', 'mqtt_poll_interval', 'mqtt_audio_off_delay', 'mqtt_volume_step'],
			'handler' => function($values) {
				$dbh = sqlConnect();
				foreach ($values as $key => $value) {
					sqlUpdate('cfg_mqtt', $dbh, str_replace('mqtt_', '', $key), $value);
				}
			}, 'custom_write' => function($values) {
				return getCfgTableParams('cfg_mqtt', $values, 'mqtt_');
		}],
		//
		// File sharing
		//
		'File sharing',
		['requires' => ['fs_smb'], 'handler' => 'setSessVarSql'],
		['requires' => ['fs_nfs'], 'handler' => 'setSessVarSql'],
		['requires' => ['fs_nfs_access'], 'handler' => 'setSessVarSql'],
		['requires' => ['fs_nfs_options'], 'handler' => 'setSessVarSql'],
		//
		// Security
		//
		'Security',
		['requires' => ['shellinabox'], 'handler' => 'setSessVarOnly'],
		['requires' => ['xss_detect'], 'handler' => 'setSessVarOnly'],
		//
		// Logs
		//
		'Logs',
		['requires' => ['log2ram'], 'handler' => 'setSessVarOnly'],
		//
		// Networking
		//
		'Network (eth0)',
		['requires' => ['ethmethod', 'ethipaddr', 'ethnetmask', 'ethgateway', 'ethpridns', 'ethsecdns'], 'handler' => function($values) {
			$value = array('method' => $values['ethmethod'], 'ipaddr' => $values['ethipaddr'], 'netmask' => $values['ethnetmask'],
				'gateway' => $values['ethgateway'], 'pridns' => $values['ethpridns'], 'secdns' => $values['ethsecdns']);
			sqlUpdate('cfg_network', sqlConnect(), 'eth0', $value);
			cfgNetworks();
		}, 'custom_write' => function($values) {
			$result = sqlQuery("select * from cfg_network where iface='eth0'", sqlConnect());
			$str = '';
			$str .= "ethmethod = \"" . $result[0]['method'] . "\"\n";
			$str .= "ethipaddr = \"" . $result[0]['ipaddr'] . "\"\n";
			$str .= "ethnetmask = \"" . $result[0]['netmask'] . "\"\n";
			$str .= "ethgateway = \"" . $result[0]['gateway'] . "\"\n";
			$str .= "ethpridns = \"" . $result[0]['pridns'] . "\"\n";
			$str .= "ethsecdns = \"" . $result[0]['secdns'] . "\"\n";
			return $str;
		}],
		'Network (wlan0)',
		['requires' => ['wlanssid', 'wlansecurity', 'wlanpwd', 'wlanuuid'],
		'optionals' => ['wlanmethod', 'wlanipaddr', 'wlannetmask', 'wlangateway', 'wlanpridns', 'wlansecdns', 'wlancountry', 'wlanpsk'],
		'handler' => function($values, $optionals) {
			$dbh = sqlConnect();
			$psk = (key_exists('wlanpsk', $optionals) && !empty($optionals['wlanpsk'])) ? $optionals['wlanpsk'] :
				genWpaPSK($values['wlanssid'], $values['wlanpwd']);
			$cfgNetwork = sqlQuery('select * from cfg_network', $dbh);
			$value = array('method' => $cfgNetwork[1]['method'], 'ipaddr' => $cfgNetwork[1]['ipaddr'],
				'netmask' => $cfgNetwork[1]['netmask'],	'gateway' => $cfgNetwork[1]['gateway'],
				'pridns' => $cfgNetwork[1]['pridns'], 'secdns' => $cfgNetwork[1]['secdns'],
				'wlanssid' => $values['wlanssid'], 'wlanuuid' => $values['wlanuuid'], 'wlanpwd' => $psk,
				'wlanpsk' => $psk, 'wlancc' =>  $cfgNetwork[1]['wlancc'], 'wlansec' =>  $cfgNetwork[1]['wlansec']);
			if (key_exists('wlanmethod', $optionals)) {$value['method'] = $optionals['wlanmethod'];}
			if (key_exists('wlanipaddr', $optionals)) {$value['ipaddr'] = $optionals['wlanipaddr'];}
			if (key_exists('wlannetmask', $optionals)) {$value['netmask'] = $optionals['wlannetmask'];}
			if (key_exists('wlangateway', $optionals)) {$value['gateway'] = $optionals['wlangateway'];}
			if (key_exists('wlanpridns', $optionals)) {$value['pridns'] = $optionals['wlanpridns'];}
			if (key_exists('wlansecdns', $optionals)) {$value['secdns'] = $optionals['wlansecdns'];}
			if (key_exists('wlancountry', $optionals)) {$value['wlancc'] = $optionals['wlancountry'];}
			sqlUpdate('cfg_network', $dbh, 'wlan0', $value);
			cfgNetworks();
		},
		'custom_write' => function($values) {
			$result = sqlQuery("select * from cfg_network where iface='wlan0'", sqlConnect());
			$str = '';
			$str .= "wlanmethod = \"" . $result[0]['method'] . "\"\n";
			$str .= "wlanipaddr = \"" . $result[0]['ipaddr'] . "\"\n";
			$str .= "wlannetmask = \"" . $result[0]['netmask'] . "\"\n";
			$str .= "wlangateway = \"" . $result[0]['gateway'] . "\"\n";
			$str .= "wlanpridns = \"" . $result[0]['pridns'] . "\"\n";
			$str .= "wlansecdns = \"" . $result[0]['secdns'] . "\"\n";
			$str .= "wlanssid = \"" . $result[0]['wlanssid'] . "\"\n";
			$str .= "wlansecurity = \"" . $result[0]['wlansec'] . "\"\n";
			$str .= "wlanuuid = \"" . $result[0]['wlanuuid'] . "\"\n";
			$str .= "wlanpwd = \"" . $result[0]['wlanpwd'] . "\"\n";
			$str .= "wlanpsk = \"" . $result[0]['wlanpsk'] . "\"\n";
			$str .= "wlancountry = \"" . $result[0]['wlancc'] . "\"\n";
			return $str;
		}],
		['requires' => ['ssid_ssid', 'ssid_security', 'ssid_uuid', 'ssid_psk'],
		'handler' => function($values) {
			$dbh = sqlConnect();
			sqlDelete('cfg_ssid', $dbh);
			$count = count($values['ssid_ssid']);
			for ($i = 0; $i < $count; $i++) {
				if (empty($values['ssid_security'][$i])) {$values['ssid_security'][$i] = '';}
				if (empty($values['ssid_saepwd'][$i])) {$values['ssid_saepwd'][$i] = '';}
				$value = "\"" .
					$values['ssid_ssid'][$i] . "\", \"" .
					$values['ssid_uuid'][$i] . "\", \"" .
					$values['ssid_psk'][$i] . "\", " .
					// method, ipaddr, netmask, gateway, pridns, secdns
					"\"\", \"\", \"\", \"\", \"\", \"\", \"" .
					$values['ssid_security'][$i] . "\", \"" .
					$values['ssid_saepwd'][$i] . "\"";
				sqlInsert('cfg_ssid', $dbh, $value);
			}
			cfgNetworks();
		}, 'custom_write' => function($values) {
			$result = sqlRead('cfg_ssid', sqlConnect());
			$format = "ssid_%s[%d] = \"%s\"\n";
			$str = '';
			foreach ($result as $i => $row) {
				$str .= sprintf($format, 'ssid', $i, $row['ssid']);
				$str .= sprintf($format, 'security', $i, $row['security']);
				$str .= sprintf($format, 'uuid', $i, $row['uuid']);
				$str .= sprintf($format, 'psk', $i, $row['psk']);
				// TODO: Add method, ipaddr, netmask, gateway, pridns, secdns
				$str .= sprintf($format, 'saepwd', $i, $row['saepwd']);
			}
			return $str;
		}],
		'Network (apd0)',
		['requires' => ['apdssid', 'apdpwd', 'apduuid', 'apdaddr', 'approto'],
		'optionals' => ['apdpsk'],
		'handler' => function($values, $optionals) {
			$dbh = sqlConnect();
			$psk = (key_exists('apdpsk', $optionals) && !empty($optionals['apdpsk'])) ? $optionals['apdpsk'] :
				genWpaPSK($values['apdssid'], $values['apdpwd']);
			$value = array('method' => '', 'ipaddr' => '', 'netmask' => '', 'gateway' => '', 'pridns' => '', 'secdns' => '',
				'wlanssid' => $values['apdssid'], 'wlanuuid' => $values['apduuid'], 'wlanpwd' => $psk, 'wlanpsk' =>  $psk,
				'wlancc' => '', 'wlansec' => 'wpa-psk');
			sqlUpdate('cfg_network', $dbh, 'apd0', $value);
			sqlUpdate('cfg_system', $dbh, 'ap_network_addr', $values['apdaddr']);
			if (autoCfgChk('approto', $values['approto'], in_array($values['approto'], array('rsn', 'wpa'), true))) {
				$_SESSION['approto'] = $values['approto'];
			}
			cfgNetworks();
		}, 'custom_write' => function($values) {
			$result = sqlQuery("select * from cfg_network where iface='apd0'", sqlConnect());
			$str = '';
			$str .= "apdssid = \"" . $result[0]['wlanssid'] . "\"\n";
			$str .= "apdpwd = \"" . $psk . "\"\n";
			$str .= "apduuid = \"" . $result[0]['wlanuuid'] . "\"\n";
			$str .= "apdpsk = \"" . $result[0]['wlanpsk'] . "\"\n";
			$result = sqlQuery("SELECT value FROM cfg_system WHERE param='ap_network_addr'", sqlConnect());
			$str .= "apdaddr = \"" . $result[0]['value'] . "\"\n";
			$str .= "apdproto = \"" . $_SESSION['approto'] . "\"\n";
			return $str;
		}],
		//
		// Audio config
		//
		'Audio Device',
		['requires' => ['adevname'], 'handler' => 'setSessVarSql'],
		['requires' => ['mpdmixer'], 'handler' => 'setSessVarSql'],
		['requires' => ['i2soverlay'], 'handler' => 'setSessVarSql'],
		['requires' => ['i2sdevice'], 'handler' => function($values) {
			phpSession('write', 'i2sdevice', $values['i2sdevice']);
			// NOTE: Passing arg = 'autocfg' prevents reset to PI_HDMI1 in cfgI2SDevice()
			$arg = ($values['i2sdevice'] == 'None' && $_SESSION['i2soverlay'] == 'None') ? 'autocfg' : '';
			cfgI2SDevice($arg);
		}],
		['requires' => ['usb_audio_hotplug'], 'handler' => 'setSessVarOnly'],
		'ALSA',
		['requires' => ['cardnum'], 'handler' => 'setSessVarSqlInt'],
		['requires' => ['amixname'], 'handler' => function($values) {
			if (autoCfgChk('amixname', $values['amixname'], !preg_match('/["\'$`\\\\\x00-\x1f\x7f]/', $values['amixname']))) {
				phpSession('write', 'amixname', $values['amixname']);
			}
		}],
		['requires' => ['alsa_output_mode'], 'handler' => 'setSessVarSql'],
		['requires' => ['alsavolume_max'], 'handler' => 'setSessVarSqlInt'],
		['requires' => ['alsa_loopback'], 'handler' => function($values) {
			phpSession('write', 'alsa_loopback', $values['alsa_loopback']);
			$values['alsa_loopback'] == 'On' ? sysCmd("sed -i '0,/_audioout__ {/s//_audioout {/' /etc/alsa/conf.d/_sndaloop.conf") :
				sysCmd("sed -i '0,/_audioout {/s//_audioout__ {/' /etc/alsa/conf.d/_sndaloop.conf");
		}],
		['requires' => ['alsa_empty_retry'], 'handler' => 'setSessVarOnly'],
		'MPD',
		['requires' => ['device'], 'handler' => 'setCfgMpdParams', 'custom_write' => 'getCfgMpdParams'],
		['requires' => ['mixer_type'], 'handler' => 'setCfgMpdParams', 'custom_write' => 'getCfgMpdParams'],
		['requires' => ['audio_output_format'], 'handler' => 'setCfgMpdParams', 'custom_write' => 'getCfgMpdParams'],
		['requires' => ['selective_resample_mode'], 'handler' => 'setCfgMpdParams', 'custom_write' => 'getCfgMpdParams'],
		['requires' => ['sox_quality'], 'handler' => 'setCfgMpdParams', 'custom_write' => 'getCfgMpdParams'],
		['requires' => ['sox_multithreading'], 'handler' => 'setCfgMpdParams', 'custom_write' => 'getCfgMpdParams'],
		['requires' => ['sox_precision', 'sox_phase_response', 'sox_passband_end', 'sox_stopband_begin', 'sox_attenuation', 'sox_flags'],
			'handler' => 'setCfgMpdParams', 'custom_write' => 'getCfgMpdParams'],
		['requires' => ['dop'], 'handler' => 'setCfgMpdParams', 'custom_write' => 'getCfgMpdParams'],
		['requires' => ['replaygain'], 'handler' => 'setCfgMpdParams', 'custom_write' => 'getCfgMpdParams'],
		['requires' => ['replaygain_preamp'], 'handler' => 'setCfgMpdParams', 'custom_write' => 'getCfgMpdParams'],
		['requires' => ['volume_normalization'], 'handler' => 'setCfgMpdParams', 'custom_write' => 'getCfgMpdParams'],
		['requires' => ['audio_buffer_size'], 'handler' => 'setCfgMpdParams', 'custom_write' => 'getCfgMpdParams'],
		['requires' => ['max_output_buffer_size'], 'handler' => 'setCfgMpdParams', 'custom_write' => 'getCfgMpdParams'],
		['requires' => ['max_playlist_length'], 'handler' => 'setCfgMpdParams', 'custom_write' => 'getCfgMpdParams'],
		['requires' => ['input_cache'], 'handler' => 'setCfgMpdParams', 'custom_write' => 'getCfgMpdParams'],
		['requires' => ['close_on_pause'], 'handler' => 'setCfgMpdParams', 'custom_write' => 'getCfgMpdParams'],
		['requires' => ['log_level'], 'handler' => 'setCfgMpdParams', 'custom_write' => 'getCfgMpdParams'],
		['requires' => ['stop_dsd_silence'], 'handler' => 'setCfgMpdParams', 'custom_write' => 'getCfgMpdParams'],
		'MPD Options',
		['requires' => ['autoplay'], 'handler' => 'setSessVarSql'],
		['requires' => ['extmeta'], 'handler' => 'setSessVarOnly'],
		['requires' => ['mpdcrossfade'], 'handler' => 'setSessVarSql'],
		['requires' => ['crossfeed'], 'handler' => 'setSessVarOnly'],
		['requires' => ['invert_polarity'], 'handler' => 'setSessVarOnly'],
		['requires' => ['volume_step_limit'], 'handler' => 'setSessVarSql'],
		['requires' => ['volume_mpd_max'], 'handler' => 'setSessVarSql'],
		['requires' => ['volume_db_display'], 'handler' => 'setSessVarSql'],
		['requires' => ['ashufflesvc'], 'handler' => 'setSessVarSql'],
		['requires' => ['ashuffle_mode'], 'handler' => 'setSessVarOnly'],
		['requires' => ['ashuffle_window'], 'handler' => 'setSessVarOnly'],
		['requires' => ['ashuffle_filter'], 'handler' => 'setSessVarOnly'],
		['requires' => ['ashuffle_exclude'], 'handler' => 'setSessVarOnly'],
		['requires' => ['mpd_httpd'], 'handler' => function($values) {
			$cmd = $values['mpd_httpd'] == '1' ? 'mpc enable "' . HTTP_SERVER . '"' : 'mpc disable "' . HTTP_SERVER . '"';
			sysCmd($cmd);
			phpSession('write', 'mpd_httpd', $values['mpd_httpd']);
		}],
		['requires' => ['mpd_httpd_port'], 'handler' => 'setSessVarSql'],
		['requires' => ['mpd_httpd_encoder'], 'handler' => 'setSessVarSql'],
		//
		// Equalizers
		//
		'CamillaDSP',
		['requires' => ['camilladsp'], 'handler' => 'setSessVarSql'],
		['requires' => ['camilladsp_volume_sync'], 'handler' => 'setSessVarSql'],
		['requires' => ['camilladsp_quickconv'], 'handler' => function($values) {
			// Convert string to comma delimited and trim any leading or trailing single quotes
			$values['camilladsp_quickconv'] = trim(str_replace(';', ',', $values['camilladsp_quickconv']), "'");
			phpSession('write', 'camilladsp_quickconv', $values['camilladsp_quickconv']);
		}],
		['requires' => ['cdsp_fix_playback'], 'handler' => 'setSessVarSql'],
		['requires' => ['usb_otg_mode'], 'handler' => 'setSessVarOnly'],
		'Parametric EQ',
		['requires' => ['eqfa12p'], 'handler' => 'setSessVarOnly'],
		['requires' => ['eqp12_curve_name', 'eqp12_settings', 'eqp12_active'], 'handler' => function($values) {
			require_once __DIR__ . '/eqp.php';
			$eqp = Eqp12(sqlConnect());
			$eqp->import($values);
		}, 'custom_write' => function($values) {
			require_once __DIR__ . '/eqp.php';
			$eqp = Eqp12(sqlConnect());
			$str = $eqp->export();
			return $str;
		}],
		'Graphic EQ',
		['requires' => ['alsaequal'], 'handler' => 'setSessVarSql'],
		['requires' => ['eqg_curve_name', 'eqg_curve_values'], 'handler' => function($values) {
			$dbh = sqlConnect();
			$result = sqlQuery('delete from cfg_eqalsa', $dbh);
			$count = count($values['eqg_curve_name']);
			for ($i = 0; $i < $count; $i++) {
				$curveName = $values['eqg_curve_name'][$i];
				$curveValues = $values['eqg_curve_values'][$i];
				$query = "INSERT INTO cfg_eqalsa (curve_name, curve_values) VALUES ('" . SQLite3::escapeString($curveName) . "', '" . SQLite3::escapeString($curveValues) . "')";
				$result = sqlQuery($query, $dbh);
			}
		}, 'custom_write' => function($values) {
			$result = sqlRead('cfg_eqalsa', sqlConnect());
			$format = "eqg_%s[%d] = \"%s\"\n";
			$str = '';
			foreach ($result as $i => $row) {
				$str .= sprintf($format, 'curve_name', $i, $row['curve_name']);
				$str .= sprintf($format, 'curve_values', $i, $row['curve_values']);
			}
			return $str;
		}],
		'Equalizer',
		['requires' => ['eq_curve_name', 'eq_curve_settings', 'eq_curve_active'], 'handler' => function($values) {
			require_once __DIR__ . '/eq.php';
			$eq = new Eq(sqlConnect());
			$eq->import($values);
		}, 'custom_write' => function($values) {
			require_once __DIR__ . '/eq.php';
			$eq = new Eq(sqlConnect());
			return $eq->export();
		}],
		//
		// Audio renderers
		//
		'Renderers',
		['requires' => ['btsvc'], 'handler' => 'setSessVarSql'],
		['requires' => ['rsmafterbt'], 'handler' => 'setSessVarSql'],
		['requires' => ['airplaysvc'], 'handler' => function($values) {
			$value = isAirPlayInstalled() === true ? $values['airplaysvc'] : '0';
			phpSession('write', 'airplaysvc', $value);
		}],
		['requires' => ['rsmafterapl'], 'handler' => 'setSessVarSql'],
		['requires' => ['spotifysvc'], 'handler' => function($values) {
			$value = isSpotifyInstalled() === true ? $values['spotifysvc'] : '0';
			phpSession('write', 'spotifysvc', $value);
		}],
		['requires' => ['rsmafterspot'], 'handler' => 'setSessVarSql'],
		['requires' => ['qobuzsvc'], 'handler' => function($values) {
			$value = isQobuzInstalled() === true ? $values['qobuzsvc'] : '0';
			phpSession('write', 'qobuzsvc', $value);
		}],
		['requires' => ['rsmafterqbz'], 'handler' => 'setSessVarSql'],
		['requires' => ['soloistsvc'], 'handler' => function($values) {
			$value = (isSoloistInstalled() === true && getSoloistApiKey() !== false) ? $values['soloistsvc'] : '0';
			phpSession('write', 'soloistsvc', $value);
		}],
		['requires' => ['rsmaftersol'], 'handler' => 'setSessVarSql'],
		['requires' => ['slsvc'], 'handler' => 'setSessVarSql'],
		['requires' => ['rsmaftersl'], 'handler' => 'setSessVarSql'],
		['requires' => ['pasvc'], 'handler' => 'setSessVarSql'],
		['requires' => ['rsmafterpa'], 'handler' => 'setSessVarSql'],
		['requires' => ['rbsvc'], 'handler' => 'setSessVarSql'],
		['requires' => ['rsmafterrb'], 'handler' => 'setSessVarSql'],
		'Bluetooth',
		['requires' => ['bt_pairing_confirm'], 'handler' => 'setSessVarOnly'],
		['requires' => ['alsavolume_max_bt'], 'handler' => 'setSessVarOnly'],
		['requires' => ['cdspvolume_max_bt'], 'handler' => 'setSessVarOnly'],
		['requires' => ['audioout'], 'handler' => function($values) {
			phpSession('write', 'audioout', 'Local'); // Reset to Local
		}],
		['requires' => ['bluez_pcm_buffer'], 'handler' => function($values) {
			if (autoCfgChk('bluez_pcm_buffer', $values['bluez_pcm_buffer'], ctype_digit($values['bluez_pcm_buffer']))) {
				phpSession('write', 'bluez_pcm_buffer', $values['bluez_pcm_buffer']);
				sysCmd("sed -i '/BUFFERTIME/c\BUFFERTIME=" . $values['bluez_pcm_buffer'] . "' /etc/bluealsaaplay.conf");
			}
		}],
		['requires' => ['bluez_sbc_quality'], 'handler' => function($values) {
			if (autoCfgChk('bluez_sbc_quality', $values['bluez_sbc_quality'],
				in_array($values['bluez_sbc_quality'], array('low', 'medium', 'high', 'xq', 'xq+'), true))) {
				$_SESSION['bluez_sbc_quality'] = $values['bluez_sbc_quality'];
				sysCmd("sed -i 's/--sbc-quality.*/--sbc-quality=" . $values['bluez_sbc_quality'] . "/' /etc/systemd/system/bluealsa.service");
			}
		}],
		['requires' => ['bluez_controller_mode'], 'handler' => function($values) {
			if (autoCfgChk('bluez_controller_mode', $values['bluez_controller_mode'],
				in_array($values['bluez_controller_mode'], array('dual', 'bredr', 'le'), true))) {
				$_SESSION['bluez_controller_mode'] = $values['bluez_controller_mode'];
				sysCmd("sed -i 's/ControllerMode.*/ControllerMode = " . $_SESSION['bluez_controller_mode'] . "/' /etc/bluetooth/main.conf");
			}
		}],
		['requires' => ['bt_auto_disconnect'], 'handler' => 'setSessVarOnly'],
		'AirPlay',
		['requires' => ['airplay_interpolation',
			'airplay_eight_channel_mode',
			'airplay_six_channel_mode',
			'airplay_mixdown',
			'airplay_output_channel_mapping',
			'airplay_audio_backend_latency_offset_in_seconds',
			'airplay_audio_backend_buffer_desired_length_in_seconds',
			'airplay_run_this_before_entering_active_state',
			'airplay_run_this_after_exiting_active_state',
			'airplay_active_state_timeout',
			'airplay_wait_for_completion',
			'airplay_allow_session_interruption',
			'airplay_session_timeout',
			'airplay_output_rate',
			'airplay_output_format',
			'airplay_output_channels',
			'airplay_disable_synchronization',
			'airplay_disable_standby_mode',
			'airplay_cover_art_cache_directory'],
			'handler' => function($values) {
				if (isAirPlayInstalled() === true) {
					$dbh = sqlConnect();
					$prefix = 'airplay_';
					foreach ($values as $key => $value) {
						$key = str_replace($prefix, '', $key);
						sqlUpdate('cfg_airplay', $dbh, $key, $value);
						$value = is_numeric($value) ? $value : '"' . sedEscape($value) . '"';
						sysCmdSed('s/^' . $key . ' = .*;/' . $key . ' = ' . $value . ';/', '/etc/shairport-sync.conf');
					}
				}
			}, 'custom_write' => function($values) {
				return getCfgTableParams('cfg_airplay', $values, 'airplay_');
		}],
		'Spotify Connect',
		['requires' => ['spotify_bitrate', 'spotify_initial_volume', 'spotify_volume_curve', 'spotify_volume_normalization', 'spotify_normalization_pregain',
			'spotify_autoplay', 'spotify_zeroconf'],
			'optionals' => ['spotify_normalization_method', 'spotify_normalization_gain_type', 'spotify_normalization_threshold','spotify_normalization_attack',
			'spotify_normalization_release', 'spotify_normalization_knee', 'spotify_format', 'spotify_dither', 'spotify_volume_range', 'spotify_zeroconf_port'],
			'handler' => function($values, $optionals) {
				$mergedValues = array_merge($values, $optionals);
				setCfgTableParams('cfg_spotify', $mergedValues, 'spotify_');
			}, 'custom_write' => function($values) {
				return getCfgTableParams('cfg_spotify', $values, 'spotify_');
		}],
		'Qobuz Connect',
		['requires' => ['qobuz_quality', 'qobuz_stream_buffer_seconds', 'qobuz_volume_mode', 'qobuz_initial_volume', 'qobuz_normalization_enabled',
			'qobuz_stream_first_track', 'qobuz_streaming_only', 'qobuz_gapless_enabled', 'qobuz_cache_to_disk', 'qobuz_memory_cache_mb',
			'qobuz_alsa_buffer_ms', 'qobuz_stream_window_seconds', 'qobuz_dac_keepalive_ms', 'qobuz_pcm_ring_ms', 'qobuz_writer_rt_priority'],
			'handler' => function($values) {
				setCfgTableParams('cfg_qobuz', $values, 'qobuz_');
			}, 'custom_write' => function($values) {
				return getCfgTableParams('cfg_qobuz', $values, 'qobuz_');
		}],
		'Spotify Soloist',
		['requires' => ['soloist_initial_volume'],
			'optionals' => ['soloist_normalization'],
			'handler' => function($values, $optionals) {
				$mergedValues = array_merge($values, $optionals);
				setCfgTableParams('cfg_soloist', $mergedValues, 'soloist_');
			}, 'custom_write' => function($values) {
				return getCfgTableParams('cfg_soloist', $values, 'soloist_');
		}],
		'Squeezelite',
		['requires' => ['squeezelite_PLAYERNAME', 'squeezelite_AUDIODEVICE', 'squeezelite_ALSAPARAMS', 'squeezelite_OUTPUTBUFFERS',
			'squeezelite_TASKPRIORITY', 'squeezelite_CODECS', 'squeezelite_OTHEROPTIONS'],
			'handler' => function($values) {
				setCfgTableParams('cfg_sl', $values, 'squeezelite_');
			}, 'custom_write' => function($values) {
				return getCfgTableParams('cfg_sl', $values, 'squeezelite_');
		}],
		'Plexamp',
		['requires' => ['alsavolume_max_pa'], 'handler' => 'setSessVarOnly'],
		'UPnP/DLNA',
		['requires' => ['upnpsvc'], 'handler' => 'setSessVarSql'],
		['requires' => ['dlnasvc'], 'handler' => 'setSessVarSql'],
		['requires' => ['upnpav'], 'handler' => function($values) {
			setCfgTableParams('cfg_upnp', $values);
		}, 'custom_write' => function($values) {
			return getCfgTableParams('cfg_upnp', $values);
		}],
		['requires' => ['openhome'], 'handler' => function($values) {
			setCfgTableParams('cfg_upnp', $values);
		}, 'custom_write' => function($values) {
			return getCfgTableParams('cfg_upnp', $values);
		}],
		['requires' => ['checkcontentformat'], 'handler' => function($values) {
			setCfgTableParams('cfg_upnp', $values);
		}, 'custom_write' => function($values) {
			return getCfgTableParams('cfg_upnp', $values);
		}],
		['requires' => ['qobuzuser'], 'handler' => function($values) {
			setCfgTableParams('cfg_upnp', $values);
		}, 'custom_write' => function($values) {
			return getCfgTableParams('cfg_upnp', $values);
		}],
		['requires' => ['qobuzpass'], 'handler' => function($values) {
			setCfgTableParams('cfg_upnp', $values);
		}, 'custom_write' => function($values) {
			return getCfgTableParams('cfg_upnp', $values);
		}],
		['requires' => ['qobuzformatid'], 'handler' => function($values) {
			setCfgTableParams('cfg_upnp', $values);
		}, 'custom_write' => function($values) {
			return getCfgTableParams('cfg_upnp', $values);
		}],
		//
		// Preferences
		//
		'Appearance',
		['requires' => ['themename'], 'handler' => 'setSessVarSql'],
		['requires' => ['accent_color'], 'handler' => 'setSessVarSql'],
		['requires' => ['alphablend'], 'handler' => 'setSessVarSql'],
		['requires' => ['cover_backdrop'], 'handler' => 'setSessVarSql'],
		['requires' => ['cover_blur'], 'handler' => 'setSessVarSql'],
		['requires' => ['cover_scale'], 'handler' => 'setSessVarSql'],
		['requires' => ['font_size'], 'handler' => 'setSessVarSql'],
		['requires' => ['native_lazyload'], 'handler' => 'setSessVarSql'],
		'Playback',
		['requires' => ['show_npicon'], 'handler' => function($values) {
			if ($values['show_npicon'] == 'Yes') {
				$value = 'Waveform';
			} else if ($values['show_npicon'] == 'No') {
				$value = 'None';
			} else {
				$value = $values['show_npicon'];
			}
			phpSession('write', 'show_npicon', $value);
		}],
		['requires' => ['extra_tags'], 'handler' => 'setSessVarSql'],
		['requires' => ['search_site'], 'handler' => 'setSessVarSql'],
		['requires' => ['playhist'], 'handler' => 'setSessVarSql'],
		['requires' => ['renderer_controls'], 'handler' => 'setSessVarSql'],
		'Cover Art',
		['requires' => ['library_covsearchpri'], 'handler' => 'setSessVarSql'],
		['requires' => ['library_thmgen_scan'], 'handler' => 'setSessVarSql'],
		['requires' => ['library_hiresthm'], 'handler' => 'setSessVarSql'],
		['requires' => ['playlist_art'], 'handler' => 'setSessVarSql'],
		['requires' => ['library_tagview_covers'], 'handler' => 'setSessVarSql'],
		['requires' => ['radio_covers'], 'handler' => 'setSessVarSql'],
		'Library',
		['requires' => ['library_onetouch_album'], 'handler' => 'setSessVarSql'],
		['requires' => ['library_onetouch_ralbum'], 'handler' => 'setSessVarSql'],
		['requires' => ['library_onetouch_radio'], 'handler' => 'setSessVarSql'],
		['requires' => ['library_onetouch_pl'], 'handler' => 'setSessVarSql'],
		['requires' => ['library_albumview_sort'], 'handler' => 'setSessVarSql'],
		['requires' => ['library_tagview_sort'], 'handler' => 'setSessVarSql'],
		['requires' => ['library_show_genres'], 'handler' => 'setSessVarSql'],
		['requires' => ['library_tagview_genre'], 'handler' => function($values) {
			$value = $values['library_tagview_genre'] == 'Genres' ? 'Genre' :
				($values['library_tagview_genre'] == 'Composers' ? 'Composer' : $values['library_tagview_genre']);
			phpSession('write', 'library_tagview_genre', $value);
		}],
		['requires' => ['library_tagview_artist'], 'handler' => 'setSessVarSql'],
		['requires' => ['library_track_play'], 'handler' => 'setSessVarSql'],
		['requires' => ['library_recently_added'], 'handler' => 'setSessVarSql'],
		['requires' => ['library_encoded_at'], 'handler' => 'setSessVarSql'],
		['requires' => ['library_ellipsis_limited_text'], 'handler' => 'setSessVarSql'],
		['requires' => ['library_thumbnail_columns'], 'handler' => 'setSessVarSql'],
		['requires' => ['library_misc_options'], 'handler' => 'setSessVarSql'],
		['requires' => ['library_ignore_articles'], 'handler' => 'setSessVarSql'],
		['requires' => ['library_utf8rep'], 'handler' => 'setSessVarSql'],
		'CoverView',
		['requires' => ['scnsaver_timeout'], 'handler' => 'setSessVarSql'],
		['requires' => ['scnsaver_whenplaying'], 'handler' => 'setSessVarSql'],
		['requires' => ['auto_coverview'], 'handler' => 'setSessVarSql'],
		['requires' => ['scnsaver_style'], 'handler' => 'setSessVarSql'],
		['requires' => ['scnsaver_mode'], 'handler' => 'setSessVarSql'],
		['requires' => ['scnsaver_layout'], 'handler' => 'setSessVarSql'],
		['requires' => ['show_cvpb'], 'handler' => 'setSessVarSql'],
		['requires' => ['scnsaver_xmeta'], 'handler' => 'setSessVarSql'],
		//
		// Radio manager
		//
		'Radio monitor',
		['requires' => ['mpd_monitor_svc'], 'handler' => 'setSessVarOnly'],
		['requires' => ['mpd_monitor_opt'], 'handler' => function($values) {
			if (autoCfgChk('mpd_monitor_opt', $values['mpd_monitor_opt'], preg_match('/^[A-Za-z0-9,]*$/', $values['mpd_monitor_opt']) === 1)) {
				$_SESSION['mpd_monitor_opt'] = $values['mpd_monitor_opt'];
			}
		}],
		//
		// Multiroom
		//
		'Multiroom',
		['requires' => ['multiroom_tx'], 'handler' => 'setSessVarSql'],
		['requires' => ['multiroom_rx'], 'handler' => 'setSessVarSql'],
		['requires' => ['multiroom_tx_bfr', 'multiroom_tx_host', 'multiroom_tx_port', 'multiroom_tx_sample_rate', 'multiroom_tx_channels', 'multiroom_tx_frame_size', 'multiroom_tx_bitrate',
			'multiroom_rx_bfr', 'multiroom_rx_host', 'multiroom_rx_port',  'multiroom_rx_jitter_bfr', 'multiroom_rx_sample_rate', 'multiroom_rx_channels', 'multiroom_initial_volume'],
			'optionals' => ['multiroom_tx_rtprio', 'multiroom_tx_query_timeout', 'multiroom_rx_frame_size', 'multiroom_rx_rtprio', 'multiroom_rx_alsa_output_mode', 'multiroom_rx_mastervol_opt_in'],
			'handler' => function($values, $optionals) {
				$mergedValues = array_merge($values, $optionals);
				setCfgTableParams('cfg_multiroom', $mergedValues, 'multiroom_');
			}, 'custom_write' => function($values) {
				return getCfgTableParams('cfg_multiroom', $values, 'multiroom_');
		}],
		['requires' => ['rx_hostnames'], 'handler' => 'setSessVarSql'],
		['requires' => ['rx_addresses'], 'handler' => 'setSessVarSql'],
		//
		// Peripherals
		//
		'WebUI display',
		['requires' => ['local_display'], 'handler' => 'setSessVarSql'],
		['requires' => ['local_display_url'], 'handler' => 'setSessVarSql'],
		['requires' => ['disable_gpu_chromium'], 'handler' => 'setSessVarOnly'],
		'Peppy display',
		['requires' => ['peppy_display', 'peppy_display_type', 'enable_peppyalsa',
		'touchmon_svc', 'touchmon_timeout'], 'handler' => function($values) {
			/*
			// Peppy on/off and type
			phpSession('write', 'peppy_display', $values['peppy_display']);
			phpSession('write', 'peppy_display_type', $values['peppy_display_type']);
			//PeppyALSA on/off
			$_SESSION['enable_peppyalsa'] = $values['enable_peppyalsa'];
			// Touchmon on/off
			$value = $values['peppy_display'] == '0' ? '0' : $values['touchmon_svc'];
			phpSession('write', 'touchmon_svc', $value);
			phpSession('write', 'touchmon_timeout', $values['touchmon_timeout']);
			// Configure
			// This needs to be done in startup after audio config ?
			*/
		}],
		'Peppy meters',
		['requires' => ['screen_width', 'screen_height', 'random_interval', 'meter_folder', 'meter_name',
		'meter_normalization', 'frame_rate', 'polling_interval', 'smooth_buffer_size'],
		'optionals' => ['meter_curve'],
		'handler' => function($values, $optionals) {
			putPeppyConfig(array_merge($values, $optionals));
		}, 'custom_write' => function($values) {
			$configMeter = getPeppyConfig('meter');
			$str .= sprintf("%s = \"%s\"\n", 'screen_width', $configMeter['screen.width']);
			$str .= sprintf("%s = \"%s\"\n", 'screen_height', $configMeter['screen.height']);
			$str .= sprintf("%s = \"%s\"\n", 'random_interval', $configMeter['random.meter.interval']);
			$str .= sprintf("%s = \"%s\"\n", 'meter_folder', $configMeter['meter.folder']);
			$str .= sprintf("%s = \"%s\"\n", 'meter_name', $configMeter['meter']);
			$str .= sprintf("%s = \"%s\"\n", 'meter_normalization', $configMeter['volume.max.in.pipe']);
			$str .= sprintf("%s = \"%s\"\n", 'meter_curve', $configMeter['volume.curve']);
			$str .= sprintf("%s = \"%s\"\n", 'frame_rate', $configMeter['frame.rate']);
			$str .= sprintf("%s = \"%s\"\n", 'polling_interval', $configMeter['polling.interval']);
			$str .= sprintf("%s = \"%s\"\n", 'smooth_buffer_size', $configMeter['smooth.buffer.size']);
			return $str;
		}],
		'General display',
		['requires' => ['scn_blank'], 'handler' => function($values) {
			$_SESSION['scn_blank'] = $values['scn_blank'];
			setScreenBlankTimeout($values['scn_blank']);
		}],
		['requires' => ['wake_display'], 'handler' => 'setSessVarSql'],
		['requires' => ['scn_cursor'], 'handler' => function($values) {
			$_SESSION['scn_cursor'] = $values['scn_cursor'];
			$param = $values['scn_cursor'] == '0' ? ' -- -nocursor' : '';
			sysCmd('sed -i "/ExecStart=/c\ExecStart=/usr/bin/xinit' . $param . '" /lib/systemd/system/localdisplay.service');
		}],
		['requires' => ['on_screen_kbd'], 'handler' => 'setSessVarOnly'],
		'HDMI displays',
		['requires' => ['hdmi_scn_orient'], 'handler' => function($values) {
			phpSession('write', 'hdmi_scn_orient', $values['hdmi_scn_orient']);
			sysCmd('sed -i /CalibrationMatrix/d /usr/share/X11/xorg.conf.d/40-libinput.conf');
			if ($values['hdmi_scn_orient'] == 'portrait') {
				sysCmd("sed -i 's/touchscreen catchall\"/touchscreen catchall\""
					. '\n\tOption "CalibrationMatrix" '
					. "\"0 -1 1 1 0 0 0 0 1\"/' /usr/share/X11/xorg.conf.d/40-libinput.conf"
				);
			}
		}],
		['requires' => ['hdmi_cec'], 'handler' => 'setSessVarSql'],
		['requires' => ['hdmi_cec_ver'], 'handler' => 'setSessVarOnly'],
		['requires' => ['hdmi_enable_4kp60'], 'handler' => function($values) {
			$_SESSION['hdmi_enable_4kp60'] = $values['hdmi_enable_4kp60'];
			$value = $values['hdmi_enable_4kp60'] == 'on' ? '1' : '0';
			updBootConfigTxt('upd_hdmi_enable_4kp60', $value);
		}],
		'DSI displays',
		['requires' => ['dsi_scn_type'], 'handler' => 'setSessVarSql'],
		['requires' => ['dsi_port'], 'handler' => 'setSessVarSql'],
		['requires' => ['dsi_scn_brightness'], 'handler' => function($values) {
			$_SESSION['dsi_scn_brightness'] = $values['dsi_scn_brightness'];
			updDSIScnBrightness($values['dsi_scn_type'], $values['dsi_scn_brightness']);
		}],
		['requires' => ['dsi_scn_rotate'], 'handler' => function($values) {
			phpSession('write', 'dsi_scn_rotate', $values['dsi_scn_rotate']);
			// touch1 value: 0 landscape | 180 inverted
			// touch2 value  0 portrait  | 90 | 180 | 270 landscape
			$degree = $values['dsi_scn_rotate'];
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
			}
		}],
		'USB volume knob',
		['requires' => ['usb_volknob'], 'handler' => 'setSessVarOnly'],
		'Rotary encoder',
		['requires' => ['rotaryenc'], 'handler' => 'setSessVarOnly'],
		['requires' => ['rotenc_params'], 'handler' => function($values) {
			if (autoCfgChk('rotenc_params', $values['rotenc_params'], preg_match('/^[0-9 ]+$/', $values['rotenc_params']) === 1)) {
				phpSession('write', 'rotenc_params', $values['rotenc_params']);
				sysCmd('sed -i "/ExecStart/c\ExecStart=' . '/var/www/daemon/rotenc.py ' . $values['rotenc_params'] . '"' . ' /lib/systemd/system/rotenc.service');
			}
		}],
		'GPIO Buttons',
		['requires' => ['gpio_svc'], 'handler' => 'setSessVarOnly'],
		['requires' => ['gpio_button'], 'handler' => function($values) {
			$dbh = sqlConnect();
			// Buttons: id 1 - 8
			for ($i = 1; $i <= 8; $i++) {
				$val = explode('|', $values['gpio_button'][$i]);
				$query = "update cfg_gpio set " .
					"pin='" . SQLite3::escapeString($val[0]) . "'," .
					"enabled='" . SQLite3::escapeString($val[1]) . "'," .
					"command='" . SQLite3::escapeString($val[2]) . "'," .
					"param='" . SQLite3::escapeString($val[3]) . "'," .
					"value='" . SQLite3::escapeString($val[4]) . "' " .
					"where id='" . $i . "'";
				$result = sqlQuery($query, $dbh);
			}
			// Bounce time: id 99
			$val = explode('|', $values['gpio_button'][99]);
			$query = "update cfg_gpio set " .
				"param='" . SQLite3::escapeString($val[3]) . "'," .
				"value='" . SQLite3::escapeString($val[4]) . "' " .
				"where id='99'";
			$result = sqlQuery($query, $dbh);
		}, 'custom_write' => function($values) {
			$result = sqlRead('cfg_gpio', sqlConnect());
			$format = "gpio_button[%s] = \"%s|%s|%s|%s|%s\"\n";
			$str = '';
			foreach ($result as $row) {
				$str .= sprintf($format, $row['id'], $row['pin'], $row['enabled'], $row['command'], $row['param'], $row['value']);
			}
			return $str;
		}],
		'LCD updater',
		['requires' => ['lcdup'], 'handler' => 'setSessVarOnly'],
		//
		// NAS, NVME and SATA sources
		//
		'Music Sources',
		['requires' => ['fs_mountmon'], 'handler' => 'setSessVarOnly'],
		['requires' => ['cuefiles_ignore'], 'handler' => 'setSessVarSql'],
		['requires' => ['moodefiles_ignore'], 'handler' => 'setSessVarSql'],
		// Sources are using the array construction of the ini reader
		// source_name[0] = ...
		['requires' => ['source_name', 'source_type', 'source_address', 'source_remotedir', 'source_username', 'source_password',
			'source_charset', 'source_rsize', 'source_wsize', 'source_wsize', 'source_options'], 'handler' => function($values) {
			// Remove existing mounts
			sqlDelete('cfg_source', sqlConnect());
			// Add new ones from ini file
			$count = count($values['source_name']);
			$keys = array_keys($values);
			for ($i = 0; $i < $count; $i++) {
				$mount['mount']['id'] = '';
				foreach ($keys as $key) {
					$mount['mount'][substr($key, 7)] = $values[$key][$i];
					if (substr($key, 7) == 'type') {
						if ($values[$key][$i] == LIB_MOUNT_TYPE_NFS || $values[$key][$i] == LIB_MOUNT_TYPE_SMB) {
							$mount['mount']['action'] = 'add_nas_source';
						} else if ($values[$key][$i] == LIB_MOUNT_TYPE_NVME) {
							$mount['mount']['action'] = 'add_nvme_source';
						} else if ($values[$key][$i] == LIB_MOUNT_TYPE_SATA) {
							$mount['mount']['action'] = 'add_sata_source';
						}
					}
				}
				if ($mount['mount']['action'] == 'add_nas_source') {
					nasSourceCfg($mount);
				} else if ($mount['mount']['action'] == 'add_nvme_source'){
					nvmeSourceCfg($mount);
				} else if ($mount['mount']['action'] == 'add_sata_source'){
					sataSourceCfg($mount);
				}
			}
		}, 'custom_write' => function($values) {
			$result = sqlRead('cfg_source', sqlConnect());
			$format = "source_%s[%d] = \"%s\"\n";
			$str = '';
			foreach ($result as $i => $mp) {
				$str .= sprintf($format, 'name', $i, $mp['name']);
				$str .= sprintf($format, 'type', $i, $mp['type']);
				$str .= sprintf($format, 'address', $i, $mp['address']);
				$str .= sprintf($format, 'remotedir', $i, $mp['remotedir']);
				$str .= sprintf($format, 'username', $i, $mp['username']);
				$str .= sprintf($format, 'password', $i, $mp['password']);
				$str .= sprintf($format, 'charset', $i, $mp['charset']);
				$str .= sprintf($format, 'rsize', $i, $mp['rsize']);
				$str .= sprintf($format, 'wsize', $i, $mp['wsize']);
				$str .= sprintf($format, 'options', $i, $mp['options']);
			}
			return $str;
		}]
	];

	return $configHandlers;
}

//
// Import and apply settings from auto-config file
//
function autoConfig($cfgFile) {
	autoCfgLog('autocfg: Auto-configure initiated');

	try {
		$autoCfgIni = parse_ini_file($cfgFile, false);
		$availableConfigs = array_keys($autoCfgIni);
		autoCfgLog('autocfg: Configuration file parsed');

		$configHandlers = autoConfigSettings();
		foreach ($configHandlers as $config) {
			$requires = array();
			$optionals = array();

			if (is_string($config)) {
				// Print new section header
				autoCfgLog('autocfg: - ' . $config);
			} else if (!array_diff_key(array_flip($config['requires']), $autoCfgIni)) {
				// Check if all required keys are present
				// Create dict key/value of required settings
				$requires = array_intersect_key($autoCfgIni, array_flip($config['requires']));
				// Create dict key/value of optionals that are present
				$optionals = array_key_exists('optionals', $config) ?
					array_intersect_key($autoCfgIni, array_flip($config['optionals'])) : [];
				$mergedKeys = array_merge($config['requires'], (array_key_exists('optionals', $config) ?
					array_keys($optionals) : []));
				// Copy all key/value sets
				foreach ($mergedKeys as $configName) {
					$value = $autoCfgIni[$configName];
					autoCfgLog('autocfg: ' . $configName . ': ' . $value);
					// Remove used autoconfig
					unset($availableConfigs[$configName]);
					unset($autoCfgIni[$configName]);
				}
				// Call handler
				if (array_key_exists('cmd', $config)) {
					$config['handler'] ($requires, $config['cmd']);
				} else {
					if (array_key_exists( 'optionals', $config)) {
						$config['handler'] ($requires, $optionals);
					} else {
						$config['handler'] ($requires);
					}
				}
			}
			// Detect requires with multiple keys which are not all present
			else if (count($config['requires']) >= 2 && count(array_diff_key(array_flip($config['requires']), $autoCfgIni)) >= 1) {
				$incompleteSet = " [ ";
				foreach ($config['requires'] as $configRequires) {
					$incompleteSet = $incompleteSet . " ". $configRequires;
				}
				$incompleteSet = $incompleteSet . " ]";
				autoCfgLog('autocfg: Warning incomplete set ' . $incompleteSet . ' detected.');
			}
		}

		// Check for unused but supplied autocfg settings
		if (empty($availableConfigs)) {
			foreach ($availableConfigs as $configName) {
				autoCfgLog('autocfg: Warning: ' . $configName . ': is unused, incomplete or wrong name.');
			}
		}
	}
	catch (Exception $e) {
		autoCfgLog('autocfg: Caught exception: ' . $e->getMessage());
	}

 	sysCmd('rm ' . $cfgFile);
	autoCfgLog('autocfg: Configuration file deleted');
	autoCfgLog('autocfg: Auto-configure complete');
}

//
// Generates an auto-config file containing the current settings
//
function autoConfigExtract($currentSettings) {
	$autoConfigString = <<<EOT
	; ###############################################
	; Copy this file to /boot/moodecfg.ini
	;
	; It will be applied during startup followed by
	; an automatic reboot to finalize the settings.
	;
	; Created: %s
	; Release: %s
	;
	; ###############################################

	EOT;

	$autoConfigString = sprintf($autoConfigString, date('Y-m-d H:i:s'), getMoodeRel('verbose'));

	$configHandlers = autoConfigSettings();
	foreach ($configHandlers as &$config) {
		// Print new section header
		if (is_string($config)) {
			$autoConfigString = $autoConfigString . "\n[" . $config. "]\n";
		} else {
			if (!array_key_exists('custom_write', $config)) {
				foreach ($config['requires'] as $configName) {
					$configKey = array_key_exists('session_var', $config) ? $config['session_var'] : $configName;
					if (array_key_exists($configKey, $currentSettings)) {
						if ($configKey == 'ashuffle_filter' || $configKey == 'ashuffle_exclude') {
							$currentSettings[$configKey] = str_replace('"', '\"', $currentSettings[$configKey]);
						}
						$autoConfigString = $autoConfigString . $configKey . " = \"" . $currentSettings[$configKey] . "\"\n";
					}
				}
			} else {
				$autoConfigString = $autoConfigString . $config['custom_write'] (
					array_merge($config['requires'], array_key_exists('optionals', $config) ? $config['optionals'] : [])
				);
			}
		}
	}

	return $autoConfigString . "\n";
}
