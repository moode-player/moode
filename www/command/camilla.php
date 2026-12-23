<?php
/*
 * SPDX-License-Identifier: GPL-3.0-or-later
 * Copyright 2014 The moOde audio player project / Tim Curtis
*/

require_once __DIR__ . '/../inc/common.php';
require_once __DIR__ . '/../inc/session.php';
require_once __DIR__ . '/../inc/cdsp.php';
require_once __DIR__ . '/../inc/eq.php';
require_once __DIR__ . '/../inc/mpd.php';

chkVariables($_GET);
chkVariables($_POST);

switch ($_GET['cmd']) {
	case 'cdsp_set_config':
		if (isset($_POST['cdspconfig']) && !empty($_POST['cdspconfig'])) {
			phpSession('open');
			$cdsp = new CamillaDsp($_SESSION['camilladsp'], $_SESSION['cardnum'], $_SESSION['camilladsp_quickconv']);
			$currentMode = $_SESSION['camilladsp'];
			$newMode = $_POST['cdspconfig'];
			phpSession('write', 'camilladsp', $newMode);
			phpSession('close');

			$cdsp->activateConfig($newMode, $currentMode);
			unset($cdsp);
		} else {
			sendFECmd('cdsp_config_update_failed');
			workerLog('camilla.php: Error: $_POST[cdspconfig] missing or empty');
		}
		break;
	case 'eq_preview':
		// Hear the curve being edited without saving it
		if (isset($_POST['curve_id']) && isset($_POST['settings'])) {
			phpSession('open_ro');
			$eq = new Eq(sqlConnect());
			if (Eq::isActive() && intval($_POST['curve_id']) == $eq->getActiveId()) {
				$curve = $eq->sanitize(json_decode($_POST['settings'], true));
				$curve['name'] = $eq->getCurves()[$eq->getActiveId()];
				$cdsp = new CamillaDsp($_SESSION['camilladsp'], $_SESSION['cardnum'], $_SESSION['camilladsp_quickconv']);
				$eq->previewConfig($cdsp, $curve);
				unset($cdsp);
			}
		}
		break;
	case 'cdsp_get_config_desc':
		phpSession('open_ro');
		$cdsp = new CamillaDsp($_SESSION['camilladsp'], $_SESSION['cardnum'], $_SESSION['camilladsp_quickconv']);
		echo json_encode($cdsp->getConfigDescription($_GET['selected_config']));
		unset($cdsp);
		break;
	default:
		echo 'Unknown command';
		break;
}
