#!/usr/bin/php
<?php
/*
 * SPDX-License-Identifier: GPL-3.0-or-later
 * Copyright 2026 The moOde audio player project / Tim Curtis
 * Copyright 2026 @Gjuju
*/

/*
 * Moves the CAPS Graphic and Parametric EQ curves (cfg_eqalsa, cfg_eqp12) to the
 * Equalizer curves (cfg_eq) and drops the old tables. A CAPS EQ in use goes on as the
 * Equalizer with the same curve. Run once by the package postinstall; does nothing
 * when the old tables are gone.
*/

require_once __DIR__ . '/../inc/common.php';
require_once __DIR__ . '/../inc/eq.php';
require_once __DIR__ . '/../inc/sql.php';

$dbh = sqlConnect();
$tables = array_column(sqlQuery("SELECT name FROM sqlite_master WHERE type='table'", $dbh), 'name');
if (!in_array('cfg_eq', $tables) || (!in_array('cfg_eqalsa', $tables) && !in_array('cfg_eqp12', $tables))) {
	exit(0);
}

$eq = new Eq($dbh);
$names = $eq->getCurves();
// Name not used yet: the factory curves already are in cfg_eq
$addCurve = function($name, $settings) use ($eq, &$names) {
	$newName = $name;
	for ($i = 2; in_array($newName, $names); $i++) {
		$newName = substr($name, 0, 28) . ' ' . $i;
	}
	$id = $eq->newCurve($newName, $settings);
	$names[$id] = $newName;
	return $id;
};

// The CAPS EQ head in the ALSA chain tells which EQ is in use
$audioOut = file_get_contents(ALSA_PLUGIN_PATH . '/_audioout.conf');
$inUse = preg_match('/^slave.pcm "(alsaequal|eqfa12p)"/m', $audioOut, $match) ? $match[1] : '';
$activeId = 0;

// Graphic EQ: slider 0-100 is -48 to +24 dB, the 60 neutral position (-4.8 dB) is the output gain
if (in_array('cfg_eqalsa', $tables)) {
	$result = sqlQuery("SELECT value FROM cfg_system WHERE param='alsaequal'", $dbh);
	$activeName = is_array($result) ? $result[0]['value'] : 'Off';
	$freqs = array(31, 63, 125, 250, 500, 1000, 2000, 4000, 8000, 16000);
	foreach (sqlQuery('SELECT curve_name, curve_values FROM cfg_eqalsa ORDER BY id', $dbh) as $row) {
		$id = array_search($row['curve_name'], $names);
		if ($id === false) {
			$settings = array('gain' => -4.8, 'bands' => array());
			foreach (explode(',', $row['curve_values']) as $i => $value) {
				$settings['bands'][] = array('type' => 'Peaking', 'freq' => $freqs[$i], 'q' => 1.41,
					'gain' => round((intval($value) - 60) * 0.72, 2));
			}
			$id = $addCurve($row['curve_name'], $settings);
		}
		if ($inUse == 'alsaequal' && $row['curve_name'] == $activeName) {
			$activeId = $id;
		}
	}
	sqlQuery('DROP TABLE cfg_eqalsa', $dbh);
}

// Parametric EQ: 12 bands "enabled freq Q gain", then the master gain; enabled bands become Peaking bands
if (in_array('cfg_eqp12', $tables)) {
	foreach (sqlQuery('SELECT curve_name, settings, active FROM cfg_eqp12 ORDER BY id', $dbh) as $row) {
		$parts = explode('  ', trim($row['settings']));
		$settings = array('gain' => floatval(array_pop($parts)), 'bands' => array());
		foreach ($parts as $part) {
			$band = explode(' ', trim($part));
			if (count($band) == 4 && $band[0] == '1') {
				$settings['bands'][] = array('type' => 'Peaking', 'freq' => floatval($band[1]),
					'q' => floatval($band[2]), 'gain' => floatval($band[3]));
			}
		}
		if (empty($settings['bands']) && $settings['gain'] == 0 && !($inUse == 'eqfa12p' && $row['active'] == '1')) {
			continue;
		}
		$id = $addCurve($row['curve_name'], $settings);
		if ($inUse == 'eqfa12p' && $row['active'] == '1') {
			$activeId = $id;
		}
	}
	sqlQuery('DROP TABLE cfg_eqp12', $dbh);
}

// The CAPS EQ in use goes on as the Equalizer
if ($activeId) {
	$eq->setActive($activeId);
	sqlQuery("UPDATE cfg_system SET value='" . Eq::CONFIG_FILE . "' WHERE param='camilladsp' AND value='off'", $dbh);
	foreach (array('_audioout.conf' => 'slave.pcm', '_sndaloop.conf' => 'a { channels 2 pcm') as $file => $key) {
		$path = ALSA_PLUGIN_PATH . '/' . $file;
		file_put_contents($path, str_replace($key . ' "' . $inUse . '"', $key . ' "camilladsp"', file_get_contents($path)));
	}
	$path = '/etc/bluealsaaplay.conf';
	if (file_exists($path)) {
		file_put_contents($path, str_replace('AUDIODEV=' . $inUse, 'AUDIODEV=plug:_audioout', file_get_contents($path)));
	}
}

sqlQuery("UPDATE cfg_system SET param='RESERVED_73', value='' WHERE id=73 AND param='alsaequal'", $dbh);
