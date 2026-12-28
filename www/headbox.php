<?php
/*
 * SPDX-License-Identifier: GPL-3.0-or-later
 * Copyright 2026 The moOde audio player project / Tim Curtis
*/

// Popout window of the Headbox overlay, see js/headbox.js
// NOTE: Only the bundles are used, the scripts of the WebUI are not needed here
$cssFile = 'css/styles.min.css';
$jsFile = 'js/headbox.min.js';
?>
<!DOCTYPE html>
<html lang="en">
<head>
	<title>Headbox</title>
	<meta charset="utf-8">
	<meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
	<link href="<?php echo $cssFile . '?t=' . @filemtime(__DIR__ . '/' . $cssFile); ?>" rel="stylesheet">
	<script src="<?php echo $jsFile . '?t=' . @filemtime(__DIR__ . '/' . $jsFile); ?>" defer></script>
	<link rel="icon" type="image/png" sizes="32x32" href="/v5-favicon-32x32.png">
</head>
<body class="headbox-page">
	<div id="headbox-window" class="headbox">
		<div class="headbox-header">
			<button type="button" class="headbox-close headbox-back" aria-label="Back to moOde"><i class="fa-solid fa-sharp fa-arrow-left"></i> Back to moOde</button>
			<span class="headbox-title"><img class="headbox-logo" alt="" style="display:none;">Headbox</span>
		</div>
		<div class="headbox-body">
			<div class="headbox-msg" style="display:none;"><span></span><button type="button" class="headbox-retry">Retry</button></div>
		</div>
	</div>
</body>
</html>
