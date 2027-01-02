<?php
/*
 * SPDX-License-Identifier: GPL-3.0-or-later
 * Copyright 2014 The moOde audio player project / Tim Curtis
*/

// Web app manifest, makes moOde installable as an app on Android and desktop browsers
// NOTE: The link to it is added by initHomeScreen() in playerlib.js and is not added on IOS

require_once __DIR__ . '/inc/common.php';
require_once __DIR__ . '/inc/sql.php';

// Each player gets its own name under the icon
$name = sqlRead('cfg_system', sqlConnect(), 'browsertitle')[0]['value'];
if (empty($name)) {
	$name = 'moOde Player';
}

$icons = array();
foreach (array('192x192', '512x512') as $size) {
	foreach (array('any', 'maskable') as $purpose) {
		$icons[] = array('src' => '/v5-android-chrome-' . $size . '.png', 'sizes' => $size,
			'type' => 'image/png', 'purpose' => $purpose);
	}
}

header('Content-Type: application/manifest+json');
header('Cache-Control: no-cache');
echo json_encode(array(
	'id' => '/',
	'name' => $name,
	'short_name' => $name,
	'start_url' => '/',
	'scope' => '/',
	'display' => 'standalone',
	'background_color' => '#202020',
	'theme_color' => '#202020',
	'icons' => $icons
), JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
