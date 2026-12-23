<?php
/*
 * SPDX-License-Identifier: GPL-3.0-or-later
 * Copyright 2014 The moOde audio player project / Tim Curtis
 * Copyright 2021 @bitlab (@bitkeeper Git)
*/

require_once __DIR__ . '/inc/common.php';
require_once __DIR__ . '/inc/audio.php';
require_once __DIR__ . '/inc/cdsp.php';
require_once __DIR__ . '/inc/eq.php';
require_once __DIR__ . '/inc/session.php';
require_once __DIR__ . '/inc/sql.php';

phpSession('open');

// CSRF token
$_csrf_token = htmlspecialchars($_SESSION['csrf_token'], ENT_QUOTES);
if (!empty($_POST)) {
	chkCsrfToken($_POST['csrf_token']);
}

chkVariables($_POST);

$cdsp = new CamillaDsp($_SESSION['camilladsp'], $_SESSION['cardnum'], $_SESSION['camilladsp_quickconv']);
$selectedConfig = isset($_POST['cdsp_config']) ? $_POST['cdsp_config'] : null;
$selectedCoeff = isset($_POST['cdsp_coeffs']) ? $_POST['cdsp_coeffs'] : null;

// CONFIGURATION

if (isset($_POST['save']) && $_POST['save'] == '1') {
	$currentMode = $_SESSION['camilladsp'];
	$newMode = isset($_POST['cdsp_mode']) ? $_POST['cdsp_mode'] : $currentMode;
	// Audio device
	if (isset($_POST['cdsp_use_default_device'])) {
		$useDefaultDevice = $_POST['cdsp_use_default_device'];
		phpSession('write', 'cdsp_fix_playback', $useDefaultDevice == "1" ? "Yes" : "No");
	}
	// Log level
	if ($_POST['log_level'] != $cdsp->getLogLevel()) {
		$cdsp->setLogLevel($_POST['log_level']);
	}
	// Quick convolution filter
	if (isset($_POST['cdsp_qc_gain']) && isset($_POST['cdsp_qc_ir_left']) && isset($_POST['cdsp_qc_ir_right'])) {
		$gain = $_POST['cdsp_qc_gain'];
		$convL = $_POST['cdsp_qc_ir_left'];
		$convR = $_POST['cdsp_qc_ir_right'];
		$convT = $_POST['cdsp_qc_ir_type'];
		$cfg = $gain . ',' . $convL . ',' . $convR . ',' . $convT;
		$cdsp->setQuickConvolutionConfig($cdsp->stringToQuickConvolutionConfig($cfg));
		phpSession('write', 'camilladsp_quickconv', $cfg);
	}

	// Signal processing
	phpSession('write', 'camilladsp', $newMode);
	$cdsp->activateConfig($newMode, $currentMode);

// PIPELINE EDITOR

} else if (isset($_POST['camillaguistatus']) && isset($_POST['update_camillagui']) && $_POST['update_camillagui'] == '1') {
	// Pipeline editor status toggle
 	$cdsp->changeCamillaStatus($_POST['camillaguistatus']);
} else if (isset($_POST['camillaguiexpertstatus']) && isset($_POST['update_camillagui_expert']) && $_POST['update_camillagui_expert'] == '1') {
	// Pipeline editor expert mode toggle
	$cdsp->setGuiExpertMode($_POST['camillaguiexpertstatus'] == '1');

// HEADBOX USB OTG

} else if (isset($_POST['update_usb_otg_mode']) && $_POST['update_usb_otg_mode'] == '1') {
	$_SESSION['usb_otg_mode'] = $_POST['usb_otg_mode'];
	submitJob('usb_otg_mode', $_POST['usb_otg_mode'], NOTIFY_TITLE_INFO, NOTIFY_MSG_SYSTEM_RESTART_REQD);

// FILE MANAGEMENT

// CONFIGURATION
} else if ($selectedConfig && isset($_POST['remove']) && $_POST['remove'] == '1') {
	// Remove
	if ($_SESSION['camilladsp'] != $selectedConfig . '.yml') { // Can't remove active config
		$configFileName = $cdsp->getConfigsLocationsFileName() . $selectedConfig . '.yml';
		unlink($configFileName);
		$_SESSION['notify']['title'] = NOTIFY_TITLE_INFO;
		$_SESSION['notify']['msg'] = 'Configuration removed.';
		$selectedConfig = null;
	} else {
		$_SESSION['notify']['title'] = NOTIFY_TITLE_ALERT;
		$_SESSION['notify']['msg'] = 'Cannot remove active configuration.';
	}
} else if ($selectedConfig && isset($_POST['copy_pipeline']) && $_POST['copy_pipeline'] == '1') {
	// Copy
	$cdsp->copyConfig($selectedConfig . '.yml', $_POST['copyto_pipeline_name'] . '.yml');
	$selectedConfig = $_POST['copyto_pipeline_name'] . '.yml';
	$_SESSION['notify']['title'] = NOTIFY_TITLE_INFO;
	$_SESSION['notify']['msg'] = 'Configuration copied.';
} else if (isset($_POST['create_new_pipeline']) && $_POST['create_new_pipeline'] == '1') {
	// New
	$cdsp->newConfig($_POST['new_pipeline_name'] . '.yml');
	$selectedConfig = $_POST['new_pipeline_name'] . '.yml';
	$_SESSION['notify']['title'] = NOTIFY_TITLE_INFO;
	$_SESSION['notify']['msg'] = 'Configuration created.';
} else if ($selectedConfig && isset($_POST['export']) && $_POST['export'] == '1') {
	// Download
	$configFileName = $cdsp->getConfigsLocationsFileName() . $selectedConfig;
	header("Content-Description: File Transfer");
	header("Content-Type: application/yaml");
	header("Content-Disposition: attachment; filename=\"". $selectedConfig ."\"");
	readfile ($configFileName);
 	exit();
} else if (isset($_FILES['pipeline_config']) && isset($_POST['import']) && $_POST['import'] == '1') {
	// Upload
	chkValue("pipeline_config", $_FILES["pipeline_config"]["name"]);
	$configFileBaseName = $_FILES["pipeline_config"]["name"];
	$configFileName = $cdsp->getConfigsLocationsFileName() . $configFileBaseName;
	move_uploaded_file($_FILES["pipeline_config"]["tmp_name"], $configFileName);
	if ($_SESSION['camilladsp'] == $configFileBaseName) { // if upload active config, fix it
		if ($_SESSION['cdsp_fix_playback'] == 'Yes') {
			$cdsp->setPlaybackDevice($_SESSION['cardnum'], $_SESSION['alsa_output_mode']);
		}
		$cdsp->reloadConfig();
	} else {
		$cdsp->patchRelConvPath($configFileBaseName);
	}
	$selectedConfig = $configFileBaseName;
	$_SESSION['notify']['title'] = NOTIFY_TITLE_INFO;
	$_SESSION['notify']['msg'] = 'Upload completed.';

// CONVOLUTION
} else if ($selectedCoeff && isset($_POST['remove']) && $_POST['remove'] == '1') {
	// Remove
	$configFileName = $cdsp->getCoeffsLocation() . $selectedCoeff;
	unlink($configFileName);
	$_SESSION['notify']['title'] = NOTIFY_TITLE_INFO;
	$_SESSION['notify']['msg'] = 'Convolution file removed.';
	$selectedCoeff = null;
} else if ($selectedCoeff && isset($_POST['export']) && $_POST['export'] == '1') {
	// Download
	$configFileName = $cdsp->getCoeffsLocation() . $selectedCoeff;
	header("Content-Description: File Transfer");
	header("Content-Type: application/binary");
	header("Content-Disposition: attachment; filename=\"". $selectedCoeff ."\"");
	readfile ($configFileName);
 	exit();
} else if (isset($_FILES['coeffs_file']) && isset($_POST['import']) && $_POST['import'] == '1') {
	// Upload
	chkValue("coeffs_file", $_FILES["coeffs_file"]["name"]);
	$configFileName = $cdsp->getCoeffsLocation() . $_FILES["coeffs_file"]["name"];
	move_uploaded_file($_FILES["coeffs_file"]["tmp_name"], $configFileName);
	$_SESSION['notify']['title'] = NOTIFY_TITLE_INFO;
	$_SESSION['notify']['msg'] = 'Upload complete.';
	$selectedCoeff = $_FILES["coeffs_file"]["name"];
} else if ($selectedCoeff && isset($_POST['info']) && $_POST['info'] == '1') {
	// Info: shown under the file's row
	$showCoeffInfo = $selectedCoeff;
}

phpSession('close');

// HTML TEMPLATE

$_select['version'] = str_replace('CamillaDSP', '', $cdsp->version());
$_ip_address = $_SESSION['ipaddress'];

if (
 	$_SESSION['crossfeed'] != 'Off' ||
 	$_SESSION['eqfa12p'] != 'Off' ||
 	$_SESSION['alsaequal'] != 'Off' ||
	$_SESSION['multiroom_tx'] == 'On' ||
	$_SESSION['multiroom_rx'] == 'On' ||
	Eq::isActive())
{
	$_save_disabled = 'disabled';
	$_camilladsp_set_disabled_message = '';
} else {
	$_save_disabled = '';
	$_camilladsp_set_disabled_message = 'hide';
}

// CONFIGURATION

// Signal processing
$configs = $cdsp->getAvailableConfigs();
foreach ($configs as $configFile => $configName) {
	$selected = ($_SESSION['camilladsp'] == $configFile) ? 'selected' : '';
	$_select['cdsp_mode'] .= sprintf("<option value='%s' %s>%s</option>\n", $configFile, $selected, ucfirst($configName));
}
if (Eq::isActive()) {
	$_select['cdsp_mode'] .= "<option value='" . Eq::CONFIG_FILE . "' selected>Equalizer</option>\n";
}
$_config_description = $cdsp->getConfigDescription($_SESSION['camilladsp']);
$_quickconv_hide = $cdsp->isQuickConvolutionActive() ? '' : 'hide';

// Audio device
$_select['cdsp_use_default_device_on'] .= "<input type=\"radio\" name=\"cdsp_use_default_device\" id=\"toggle-cdsp-use-default-device-1\" value=\"1\" " . (($_SESSION['cdsp_fix_playback'] == 'Yes') ? "checked=\"checked\"" : "") . ">\n";
$_select['cdsp_use_default_device_off']  .= "<input type=\"radio\" name=\"cdsp_use_default_device\" id=\"toggle-cdsp-use-default-device-2\" value=\"0\" " . (($_SESSION['cdsp_fix_playback'] == 'No') ? "checked=\"checked\"" : "") . ">\n";
if ($_SESSION['cdsp_fix_playback'] == 'No') {
	$_alsa_output_mode = '(Defined in Pipeline editor)';
} else if ($_SESSION['pi_modelnum'] >= 3 && isHDMIDevice($_SESSION['adevname'])) {
	$_alsa_output_mode = $_SESSION['alsa_output_mode'];
} else {
	$_alsa_output_mode = $_SESSION['alsa_output_mode'] . ':' . $_SESSION['cardnum'] . ',0';
}
// Log level
$cdsp_log_level = $cdsp->getLogLevel();
$_cdsp_log_level .= "<option value=\"default\" " . (($cdsp_log_level == 'default') ? "selected" : "") . " >Default</option>\n";
$_cdsp_log_level .= "<option value=\"verbose\" " . (($cdsp_log_level == 'verbose') ? "selected" : "") . " >Verbose</option>\n";

// PIPELINE EDITOR

$camillaGuiStatus = $cdsp->getCamillaGuiStatus();
$camillaGuiClickHandler = " onchange=\"autoClick('#btn-update-camilla-gui');\"";
$camillaGuiExpertClickHandler = " onchange=\"autoClick('#btn-update-camilla-gui-expert');\"";
$_select['camillagui_on'] .= "<input type=\"radio\" name=\"camillaguistatus\" id=\"toggle-camillagui-1\" value=\"1\" " . (($camillaGuiStatus == CGUI_CHECK_ACTIVE) ? "checked=\"checked\"" : $camillaGuiClickHandler) . " >\n";
$_select['camillagui_off'] .= "<input type=\"radio\" name=\"camillaguistatus\" id=\"toggle-camillagui-2\" value=\"0\" " . (($camillaGuiStatus != CGUI_CHECK_ACTIVE) ? "checked=\"checked\"" : $camillaGuiClickHandler) . " >\n";
$_select['camillaguiexpert_on'] .= "<input type=\"radio\" name=\"camillaguiexpertstatus\" id=\"toggle-camillaguiexpert-1\" value=\"1\" " . (($cdsp->getGuiExpertMode() == true) ? "checked=\"checked\"" : $camillaGuiExpertClickHandler) . " >\n";
$_select['camillaguiexpert_off'] .= "<input type=\"radio\" name=\"camillaguiexpertstatus\" id=\"toggle-camillaguiexpert-2\" value=\"0\" " . (($cdsp->getGuiExpertMode() != true) ? "checked=\"checked\"" : $camillaGuiExpertClickHandler) . " >\n";

// HEADBOX
$_headbox_open_btn_disable = $_SESSION['camilladsp'] == 'headbox.yml' ? '' : 'disabled';
$usbOtgModeClickHandler = " onchange=\"autoClick('#btn-update-usb-otg-mode');\"";
$_select['usb_otg_mode_on']  .= "<input type=\"radio\" name=\"usb_otg_mode\" id=\"toggle-usb-otg-mode-1\" value=\"1\" " . (($_SESSION['usb_otg_mode'] == '1') ? "checked=\"checked\"" : "") . $usbOtgModeClickHandler . ">\n";
$_select['usb_otg_mode_off'] .= "<input type=\"radio\" name=\"usb_otg_mode\" id=\"toggle-usb-otg-mode-2\" value=\"0\" " . (($_SESSION['usb_otg_mode'] == '0') ? "checked=\"checked\"" : "") . $usbOtgModeClickHandler . ">\n";

// FILE MANAGEMENT

// Configuration files
$_pipeline_rows = '';
foreach ($cdsp->getAvailableConfigsRaw() as $configFile => $configName) {
	$active = $_SESSION['camilladsp'] == $configFile;
	$name = htmlspecialchars($configName, ENT_QUOTES);
	$checkResult = $cdsp->checkConfigFile($configFile);
	$valid = $checkResult['valid'] == CDSP_CHECK_VALID;
	$description = htmlspecialchars($cdsp->getConfigDescription($configFile), ENT_QUOTES);
	if (!$valid) {
		$description .= '<br><span class="cdsp-file-error">' . htmlspecialchars(implode(' ', $checkResult['msg']), ENT_QUOTES) . '</span>';
	}
	$_pipeline_rows .= '<tr' . ($active ? ' class="cdsp-file-active"' : '') . '>' .
		'<td>' . $name . ($active ? ' <span class="cdsp-file-tag">(active)</span>' : '') . '</td>' .
		'<td class="cdsp-file-desc">' . $description . '</td>' .
		'<td class="cdsp-file-narrow">' . ($valid ? "<span style='color: green'>&check;</span>" : "<span style='color: red'>&#10007;</span>") . '</td>' .
		'<td class="cdsp-file-actions"><form method="post" action="#pipelines">' .
			'<input type="hidden" name="csrf_token" value="' . $_csrf_token . '">' .
			'<input type="hidden" name="cdsp_config" value="' . htmlspecialchars($configFile, ENT_QUOTES) . '">' .
			'<button class="btn btn-small btn-primary" type="submit" name="export" value="1" title="Download" aria-label="Download"><i class="fa-solid fa-sharp fa-download"></i></button>' .
			'<a data-toggle="modal" href="#copy-pipeline" class="btn btn-small btn-primary cdsp-modal-btn" data-file="' . $name . '" title="Copy" aria-label="Copy"><i class="fa-solid fa-sharp fa-copy"></i></a>' .
			($active ? '' : '<a data-toggle="modal" href="#remove-pipeline" class="btn btn-small btn-primary cdsp-modal-btn" data-file="' . $name . '" title="Remove" aria-label="Remove"><i class="fa-solid fa-sharp fa-trash"></i></a>') .
		'</form></td></tr>' . "\n";
}
// Convolution files
$configs = $cdsp->getAvailableCoeffs();
$_coeff_rows = '';
foreach ($configs as $configFile => $configName) {
	$name = htmlspecialchars($configFile, ENT_QUOTES);
	$size = sprintf('%.1f kB', filesize($cdsp->getCoeffsLocation() . $configFile) / 1024.0);
	$coeffInfoHtml = '';
	if (isset($showCoeffInfo) && $showCoeffInfo == $configFile) {
		foreach ($cdsp->coeffInfo($configFile) as $param => $value) {
			$coeffInfoHtml .= '<tr><td>' . ucfirst($param) . '</td><td>' . htmlspecialchars($value, ENT_QUOTES) . '</td></tr>';
		}
		$coeffInfoHtml = '<table class="cdsp-help-table cdsp-file-info">' . $coeffInfoHtml . '</table>';
	}
	$_coeff_rows .= '<tr><td>' . $name . $coeffInfoHtml . '</td><td class="cdsp-file-narrow">' . $size . '</td>' .
		'<td class="cdsp-file-actions"><form method="post" action="#conv-file">' .
			'<input type="hidden" name="csrf_token" value="' . $_csrf_token . '">' .
			'<input type="hidden" name="cdsp_coeffs" value="' . $name . '">' .
			'<button class="btn btn-small btn-primary btn-submit" type="submit" name="info" value="1" title="Info" aria-label="Info"><i class="fa-solid fa-sharp fa-info"></i></button>' .
			'<button class="btn btn-small btn-primary" type="submit" name="export" value="1" title="Download" aria-label="Download"><i class="fa-solid fa-sharp fa-download"></i></button>' .
			'<a data-toggle="modal" href="#remove-coeff" class="btn btn-small btn-primary cdsp-modal-btn" data-file="' . $name . '" title="Remove" aria-label="Remove"><i class="fa-solid fa-sharp fa-trash"></i></a>' .
		'</form></td></tr>' . "\n";
}
if ($_SESSION['camilladsp_quickconv']) {
	$quickConvConfig =$cdsp->stringToQuickConvolutionConfig($_SESSION['camilladsp_quickconv']);
	$_cdsp_qc_gain = $quickConvConfig['gain'];
	$quickConvIRL = $quickConvConfig['irl'];
	$quickConvIRR = $quickConvConfig['irr'];
	$quickConvIRType = $quickConvConfig['irtype'];
}
foreach ($configs as $configFile => $configName) {
	$selected = ($quickConvIRL == $configFile) ? 'selected' : '';
	$_select['cdsp_qc_ir_left'] .= sprintf("<option value='%s' %s>%s</option>\n", $configFile, $selected, ucfirst($configFile));
}
foreach ($configs as $configFile => $configName) {
	$selected = ($quickConvIRR == $configFile) ? 'selected' : '';
	$_select['cdsp_qc_ir_right'] .= sprintf("<option value='%s' %s>%s</option>\n", $configFile, $selected, ucfirst($configFile));
}
foreach ($cdsp->impulseResponseType() as $irType) {
	$selected = ($quickConvIRType == $irType) ? 'selected' : '';
	$_select['cdsp_qc_ir_type'] .= sprintf("<option value='%s' %s>%s</option>\n", $irType, $selected, $irType);
}
// Check the quick convolution file
$_check_msg_quick_convolution = '';
if ($cdsp->isQuickConvolutionActive()) {
	$_check_msg_quick_convolution =
		'<span class="config-help-static">' .
			checkResultToHtml($cdsp->checkConfigFile($cdsp->getConfig())) .
		'</span>';
}

// EXTENSIONS

// The extension mechanism is intended for dynamically adding function plugins for generating CamillaDSP configurations
$extensions_config = '/var/local/www/cdsp_extensions.json';
$extensions_html = '';
if (file_exists($extensions_config)) {
	$_cdsp_extensions_show = '';
	$extensions = json_decode(file_get_contents($extensions_config), true);
	$extension_template = '
	<label class="control-label">%s</label>
	<div class="controls">
		<a href="%s"><button class="btn btn-primary btn-medium" style="margin-top:0px;">Open</button></a>
		<div style="display: inline-block; vertical-align: top; margin-top: 2px;">
			<a aria-label="Help" class="info-toggle" data-cmd="info-%s" href="#notarget"><i class="fa-regular fa-sharp fa-info-circle"></i></a>
		</div>
		<span id="info-%s" class="help-block-configs help-block-margin legend-info-help hide">
			%s<br>
		</span>
	</div>
	<br/>';
	foreach ($extensions as $extension) {
		$extensions_html .= sprintf($extension_template ,  $extension['title'], $extension['url'], $extension['label'], $extension['label'],  'help help'); // $extension['help']);
		$extensions_html .= "\n";
	}
} else {
	$_cdsp_extensions_show = 'hide';
}

setAltBackLink();

waitWorker('cdsp-config');

$tpl = "cdsp-config.html";
$section = basename(__FILE__, '.php');
storeBackLink($section, $tpl);

include('header.php');
eval("echoTemplate(\"" . getTemplate("templates/$tpl") . "\");");
include('footer.php');

function checkResultToHtml($checkResult) {
	$message = '';
	$checkMsgRaw = implode('<br>', $checkResult['msg']);
	if ($checkResult['valid'] == CDSP_CHECK_NOTFOUND) {
		$message = "<span style='color: red'>&#10007;</span> ". $checkMsgRaw;
	} else if ($checkResult['valid'] == CDSP_CHECK_VALID) {
		$message = "<span style='color: green'>&check;</span> " . $checkMsgRaw;
	} else {
		$message = "<span style='color: red'>&#10007;</span> " . $checkMsgRaw;
	}
	return $message;
}
