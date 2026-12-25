<?php
/*
 * SPDX-License-Identifier: GPL-3.0-or-later
 * Copyright 2026 The moOde audio player project / Tim Curtis
 * Copyright 2026 @Gjuju
*/

require_once __DIR__ . '/cdsp.php';
require_once __DIR__ . '/common.php';
require_once __DIR__ . '/peripheral.php';
require_once __DIR__ . '/sql.php';

// Equalizer curves run by CamillaDSP, stored in cfg_eq as JSON:
// {"gain": dB, "bands": [{"type": "Peaking", "freq": Hz, "q": Q, "gain": dB}, ...]}
class Eq {
	const CONFIG_FILE = '__equalizer__.yml';
	const BAND_TYPES = array('Peaking', 'Lowshelf', 'Highshelf', 'LowshelfFO', 'HighshelfFO', 'Tilt');
	const MAX_BANDS = 32;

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
			$_SESSION['crossfeed'] != 'Off' || $_SESSION['eqfa12p'] != 'Off' || $_SESSION['alsaequal'] != 'Off';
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
			$this->writeConfig();
		}
		phpSession('write', 'camilladsp', $newMode);
		$cdsp->activateConfig($newMode, $currentMode);
	}

	// Generate the CamillaDSP config of a curve (the active one by default), with the moOde devices
	function writeConfig($curve = null) {
		$cdsp = new CamillaDsp(self::CONFIG_FILE, $_SESSION['cardnum'], $_SESSION['camilladsp_quickconv']);
		$cdsp->newConfig(self::CONFIG_FILE);
		$this->writeFilters($cdsp->getCurrentConfigFileName(), $curve ?? $this->getCurve($this->getActiveId()));
		$cdsp->setPlaybackDevice($_SESSION['cardnum'], $_SESSION['alsa_output_mode']);
	}

	// Apply a curve being edited: keep the devices of the config, then reload it
	function previewConfig($cdsp, $curve) {
		$this->writeFilters($cdsp->getConfigsLocationsFileName() . self::CONFIG_FILE, $curve);
		$cdsp->reloadConfig();
	}

	private function writeFilters($configFileName, $curve) {
		$ymlCfg = yaml_parse_file($configFileName);
		$ymlCfg['title'] = 'Equalizer';
		$ymlCfg['description'] = 'Equalizer curve: ' . ($curve['name'] ?? 'none');
		$ymlCfg['filters'] = array('mastergain' => array('type' => 'Gain', 'parameters' => array('gain' => $curve['gain'] ?? 0)));
		$names = array('mastergain');
		foreach ($curve['bands'] ?? array() as $i => $band) {
			$name = 'band_' . ($i + 1);
			$ymlCfg['filters'][$name] = self::filterConfig($band);
			$names[] = $name;
		}
		$ymlCfg['pipeline'] = array(
			array('type' => 'Filter', 'channels' => array(0), 'names' => $names),
			array('type' => 'Filter', 'channels' => array(1), 'names' => $names));
		$yaml = preg_replace('/^---\s*\R/', '', yaml_emit($ymlCfg));
		file_put_contents($configFileName, preg_replace('/\R\.\.\.\s*$/', "\n", $yaml));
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

	// Backup (autocfg): a curve as text without quotes, "gain;type,freq,q,gain;..."
	function export() {
		$format = "eq_%s[%d] = \"%s\"\n";
		$str = '';
		$i = 0;
		foreach ($this->getCurves() as $id => $name) {
			$curve = $this->getCurve($id);
			$text = $curve['gain'];
			foreach ($curve['bands'] as $band) {
				$text .= ';' . implode(',', array($band['type'], $band['freq'], $band['q'], $band['gain']));
			}
			$str .= sprintf($format, 'curve_name', $i, $name);
			$str .= sprintf($format, 'curve_settings', $i, $text);
			$str .= sprintf($format, 'curve_active', $i, $id == $this->getActiveId() ? '1' : '0');
			$i++;
		}
		return $str;
	}

	// Restore (autocfg): replaces all the curves
	function import($values) {
		if (!is_array($values['eq_curve_name'] ?? null) || !is_array($values['eq_curve_settings'] ?? null)) {
			return;
		}
		sqlQuery('DELETE FROM cfg_eq', $this->dbh);
		foreach ($values['eq_curve_name'] as $i => $name) {
			$parts = explode(';', $values['eq_curve_settings'][$i]);
			$settings = array('gain' => array_shift($parts), 'bands' => array());
			foreach ($parts as $part) {
				$band = explode(',', $part);
				$settings['bands'][] = array('type' => $band[0], 'freq' => $band[1] ?? 1000, 'q' => $band[2] ?? 1, 'gain' => $band[3] ?? 0);
			}
			$id = $this->newCurve($name, $settings);
			if (($values['eq_curve_active'][$i] ?? '0') == '1') {
				$this->setActive($id);
			}
		}
	}

	// Keep only known band types and values within the page limits
	function sanitize($settings) {
		$clean = array('gain' => self::limit($settings['gain'] ?? 0, -48, 24, 0), 'bands' => array());
		$bands = is_array($settings['bands'] ?? null) ? array_slice($settings['bands'], 0, self::MAX_BANDS) : array();
		foreach ($bands as $band) {
			$type = in_array($band['type'] ?? '', self::BAND_TYPES) ? $band['type'] : 'Peaking';
			$clean['bands'][] = array('type' => $type, 'freq' => self::limit($band['freq'] ?? 1000, 10, 20000, 1000),
				'q' => self::limit($band['q'] ?? 1, 0.1, 10, 1), 'gain' => self::limit($band['gain'] ?? 0, -24, 24, 0));
		}
		return $clean;
	}

	private static function limit($value, $min, $max, $default) {
		$value = is_numeric($value) ? floatval($value) : $default;
		return is_finite($value) ? max($min, min($max, $value)) : $default;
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
