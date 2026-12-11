<?php
/*
 * SPDX-License-Identifier: GPL-3.0-or-later
 * Copyright 2026 The moOde audio player project / Tim Curtis
 * Copyright 2026 @Gjuju
*/

require_once __DIR__ . '/common.php';
require_once __DIR__ . '/peripheral.php';
require_once __DIR__ . '/sql.php';

// Equalizer curves run by CamillaDSP, stored in cfg_eq as JSON:
// {"gain": dB, "bands": [{"type": "Peaking", "freq": Hz, "q": Q, "gain": dB}, ...]}
class Eq {
	const CONFIG_FILE = '__equalizer__.yml';
	const BAND_TYPES = array('Peaking', 'Lowshelf', 'Highshelf', 'LowshelfFO', 'HighshelfFO', 'Tilt');

	private $dbh;

	function __construct($dbh) {
		$this->dbh = $dbh;
	}

	static function isActive() {
		return $_SESSION['camilladsp'] == self::CONFIG_FILE;
	}

	// The Equalizer is a CamillaDSP config: it needs CamillaDSP and excludes the other DSPs and configs
	static function ctlDisabled() {
		if ($_SESSION['multiroom_tx'] != 'Off' || $_SESSION['multiroom_rx'] == 'On') {
			return true;
		}
		if (self::isActive()) {
			return false;
		}
		return !CamillaDsp::isSupported() || allowDspInAlsaChain() == false || $_SESSION['camilladsp'] != 'off' ||
			$_SESSION['invert_polarity'] != '0' || $_SESSION['crossfeed'] != 'Off' ||
			$_SESSION['eqfa12p'] != 'Off' || $_SESSION['alsaequal'] != 'Off';
	}

	// Turn the Equalizer on with a curve, or off with 0 (session open)
	function selectCurve($newCurve, $cdsp) {
		if ($newCurve == (self::isActive() ? $this->getActiveId() : 0)) {
			return;
		}
		$currentMode = $_SESSION['camilladsp'];
		$newMode = $newCurve == 0 ? 'off' : self::CONFIG_FILE;
		if ($newCurve != 0) {
			$this->setActive($newCurve);
		}
		phpSession('write', 'camilladsp', $newMode);
		$cdsp->activateConfig($newMode, $currentMode);
	}

	// id => name
	function getCurves() {
		$curves = array();
		$result = sqlQuery('SELECT id, curve_name FROM cfg_eq ORDER BY id', $this->dbh);
		if (is_array($result)) {
			foreach ($result as $row) {
				$curves[$row['id']] = $row['curve_name'];
			}
		}
		return $curves;
	}

	function getCurve($id) {
		$result = sqlQuery('SELECT id, curve_name, settings FROM cfg_eq WHERE id=' . intval($id), $this->dbh);
		if (!is_array($result)) {
			return null;
		}
		$settings = $this->sanitize(json_decode($result[0]['settings'], true));
		return array('id' => $result[0]['id'], 'name' => $result[0]['curve_name'],
			'gain' => $settings['gain'], 'bands' => $settings['bands']);
	}

	function getActiveId() {
		$result = sqlQuery('SELECT id FROM cfg_eq WHERE active=1', $this->dbh);
		return is_array($result) ? intval($result[0]['id']) : 0;
	}

	function setActive($id) {
		sqlQuery('UPDATE cfg_eq SET active=0 WHERE active=1', $this->dbh);
		sqlQuery('UPDATE cfg_eq SET active=1 WHERE id=' . intval($id), $this->dbh);
	}

	function saveCurve($id, $settings) {
		$json = json_encode($this->sanitize($settings));
		sqlQuery("UPDATE cfg_eq SET settings='" . SQLite3::escapeString($json) . "' WHERE id=" . intval($id), $this->dbh);
	}

	function newCurve($name, $settings) {
		$json = json_encode($this->sanitize($settings));
		sqlQuery("INSERT INTO cfg_eq (curve_name, settings, active) VALUES ('" .
			SQLite3::escapeString($name) . "', '" . SQLite3::escapeString($json) . "', 0)", $this->dbh);
		$result = sqlQuery("SELECT max(id) AS id FROM cfg_eq", $this->dbh);
		return is_array($result) ? intval($result[0]['id']) : 0;
	}

	function removeCurve($id) {
		sqlQuery('DELETE FROM cfg_eq WHERE id=' . intval($id), $this->dbh);
	}

	// Keep only known band types and numeric values
	function sanitize($settings) {
		$clean = array('gain' => floatval($settings['gain'] ?? 0), 'bands' => array());
		foreach ($settings['bands'] ?? array() as $band) {
			$type = in_array($band['type'] ?? '', self::BAND_TYPES) ? $band['type'] : 'Peaking';
			$clean['bands'][] = array('type' => $type, 'freq' => floatval($band['freq'] ?? 1000),
				'q' => floatval($band['q'] ?? 1), 'gain' => floatval($band['gain'] ?? 0));
		}
		return $clean;
	}

	// CamillaDSP filter of a band (Tilt is a BiquadCombo)
	static function filterConfig($band) {
		switch ($band['type']) {
			case 'Tilt':
				return array('type' => 'BiquadCombo', 'parameters' => array('type' => 'Tilt', 'gain' => $band['gain']));
			case 'LowshelfFO':
			case 'HighshelfFO':
				return array('type' => 'Biquad', 'parameters' => array('type' => $band['type'],
					'freq' => $band['freq'], 'gain' => $band['gain']));
			default:
				return array('type' => 'Biquad', 'parameters' => array('type' => $band['type'],
					'freq' => $band['freq'], 'q' => $band['q'], 'gain' => $band['gain']));
		}
	}
}
