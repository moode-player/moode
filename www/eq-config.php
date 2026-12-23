<?php
/*
 * SPDX-License-Identifier: GPL-3.0-or-later
 * Copyright 2026 The moOde audio player project / Tim Curtis
 * Copyright 2026 @Gjuju
*/

require_once __DIR__ . '/inc/common.php';
require_once __DIR__ . '/inc/cdsp.php';
require_once __DIR__ . '/inc/eq.php';
require_once __DIR__ . '/inc/session.php';
require_once __DIR__ . '/inc/sql.php';

$dbh = sqlConnect();
phpSession('open');

// CSRF token
$_csrf_token = htmlspecialchars($_SESSION['csrf_token'], ENT_QUOTES);
if (!empty($_POST)) {
	chkCsrfToken($_POST['csrf_token']);
}

chkVariables($_POST);

$eq = new Eq($dbh);
$canSwitch = !Eq::ctlDisabled();
$cdsp = new CamillaDsp($_SESSION['camilladsp'], $_SESSION['cardnum'], $_SESSION['camilladsp_quickconv']);
if (isset($_POST['update_eq']) && $canSwitch) {
	$eq->selectCurve(intval($_POST['eq']), $cdsp);
}

// Curves are edited while they are heard: only the curve in use, when the Equalizer is on
$curves = $eq->getCurves();
$curveId = Eq::isActive() ? $eq->getActiveId() : 0;
$postedSettings = isset($_POST['curve_settings']) ? json_decode($_POST['curve_settings'], true) : null;

if (isset($_POST['save']) && $_POST['save'] == '1' && $curveId && is_array($postedSettings)) {
	$eq->saveCurve($curveId, $postedSettings);
	$eq->writeConfig();
	$cdsp->activateConfig(Eq::CONFIG_FILE, Eq::CONFIG_FILE);
	$_SESSION['notify']['title'] = NOTIFY_TITLE_INFO;
	$_SESSION['notify']['msg'] = 'Curve saved.';
} else if ((isset($_POST['new_curve']) || (isset($_POST['clone_curve']) && $curveId)) && $canSwitch) {
	$newName = trim($_POST['new_curve_name']);
	if (!preg_match('/^[A-Za-z0-9 .\-]{1,32}$/', $newName) || in_array($newName, $curves)) {
		$_SESSION['notify']['title'] = NOTIFY_TITLE_ALERT;
		$_SESSION['notify']['msg'] = 'This name is already used or not valid.';
	} else {
		if (isset($_POST['clone_curve']) && is_array($postedSettings)) {
			$settings = $postedSettings;
		} else {
			$settings = array('gain' => 0, 'bands' => array());
			foreach (array(31, 63, 125, 250, 500, 1000, 2000, 4000, 8000, 16000) as $freq) {
				$settings['bands'][] = array('type' => 'Peaking', 'freq' => $freq, 'q' => 1.41, 'gain' => 0);
			}
		}
		// The new curve is the one heard and edited
		$curveId = $eq->newCurve($newName, $settings);
		$eq->selectCurve($curveId, $cdsp);
		$_SESSION['notify']['title'] = NOTIFY_TITLE_INFO;
		$_SESSION['notify']['msg'] = 'Curve created.';
	}
} else if (isset($_POST['remove_curve']) && $_POST['remove_curve'] == '1' && $curveId && count($curves) > 1) {
	// The curve in use: the Equalizer stays on and goes to Flat (or the first other curve), a reload and not a restart
	$others = array_diff_key($curves, array($curveId => ''));
	$nextId = array_search('Flat', $others) ?: array_key_first($others);
	$eq->selectCurve($nextId, $cdsp);
	$eq->removeCurve($curveId);
	$curveId = $nextId;
	$_SESSION['notify']['title'] = NOTIFY_TITLE_INFO;
	$_SESSION['notify']['msg'] = 'Curve removed.';
}
unset($cdsp);

phpSession('close');

$curves = $eq->getCurves();
// Off: a flat curve at 0 dB and no faders
$curve = $curveId ? $eq->getCurve($curveId) : array('name' => '', 'gain' => 0, 'bands' => array());

// Same list as Audio Config: Off or a curve, disabled when the Equalizer cannot be turned on
$curveList = array(0 => 'Off') + ($canSwitch ? $curves : array());
foreach ($curveList as $id => $name) {
	$selected = ($id == $curveId) ? 'selected' : '';
	$_select['curve'] .= sprintf("<option value=\"%s\" %s>%s</option>\n", $id, $selected, htmlspecialchars($name, ENT_QUOTES));
}
$_curve_list_disabled = $canSwitch ? '' : 'disabled';
$_curve_id = $curveId;
$_curve_name = htmlspecialchars($curve['name'], ENT_QUOTES);
$_curve_settings = htmlspecialchars(json_encode(array('gain' => $curve['gain'], 'bands' => $curve['bands'])), ENT_QUOTES);
$_curve_live = $curveId ? '1' : '0';
$_on_hide = $curveId ? '' : 'hide';
$_new_hide = $canSwitch ? '' : 'hide';
if ($curveId) {
	$_live_msg = 'Changes are heard while playing. Boosted bands may clip at high volume: lower the output gain (Out) to avoid it.';
} else if ($canSwitch) {
	$_live_msg = 'Pick a curve to turn the Equalizer on, or New to create one.';
} else {
	$_live_msg = 'The Equalizer cannot be turned on while another DSP or CamillaDSP config is in use (see Audio Config).';
}
$_disable_remove = count($curves) < 2 ? 'disabled' : '';
foreach (Eq::BAND_TYPES as $type) {
	$_select['band_type'] .= sprintf("<option value=\"%s\">%s</option>\n", $type, $type);
}

waitWorker('eq-config');

$tpl = "eq-config.html";
$section = basename(__FILE__, '.php');
storeBackLink($section, $tpl);

include('header.php');
eval("echoTemplate(\"" . getTemplate("templates/$tpl") . "\");");
include('footer.php');
