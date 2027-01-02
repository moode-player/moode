<!--
/*
 * SPDX-License-Identifier: GPL-3.0-or-later
 * Copyright 2014 The moOde audio player project / Tim Curtis
 * Copyright 2013 The tsunamp player ui / Andrea Coiutti & Simone De Gregori
*/
-->
<!-- ABOUT -->
<div id="about-modal" class="modal hide" tabindex="-1" role="dialog" aria-labelledby="about-modal-label" aria-hidden="true">
	<div class="modal-header"><button aria-label="Close" type="button" class="close" data-dismiss="modal">&times;</button>
		<p id="moode-logotype"><img src="images/moode-logotype.png"></p>
	</div>
	<div class="modal-body">
		<h5>Overview</h5>
		<p>
			Moode Audio Player is a derivative of the wonderful WebUI audio player for MPD originally designed and coded by Andrea Coiutti and Simone De Gregori and subsequently enhanced by early efforts from RaspyFi/Volumio projects.
			Refer to the Contributors link below more information.
		</p>

		<h5>Your Privacy</h5>
		<p>
			We want you to know that our audio player does not serve Ads, nag for subscriptions, use cookies, analytics/tracking or any other such technology. Player preference, configuration and operational data is stored on the local boot media and is under your complete control.
		</p>
		<h5>Release Information</h5>
		<ul>
			<li>Release: 10.4.0 2027-MM-DD</li> <!-- NOTE: getMoodeRel() parses this  -->
			<li>Maintainer: Tim Curtis &copy; 2014</li>
			<li>Documentation: <a class="moode-about-link target-blank-link" href="./relnotes.txt" target="_blank">View</a> release notes,&nbsp<a class="moode-about-link target-blank-link" href="https://github.com/moode-player/docs/blob/main/setup_guide.md#setup-guide-" target="_blank">View</a> setup guide</li>
			<li>Contributors:  <a class="moode-about-link target-blank-link" href="./CONTRIBS.html" target="_blank">View</a> contributors</li>
			<li>License:       <a class="moode-about-link target-blank-link" href="./COPYING.html" target="_blank">View</a> GPLv3</li>
		</ul>
		<h5>Platform Information</h5>
		<ul>
			<li>RaspiOS: <span id="sys-raspbian-ver"></span></li>
			<li>Linux kernel: <span id="sys-kernel-ver"></span></li>
			<li>Pi model: <span id="sys-hardware-rev"></span></li>
			<li>MPD version: <span id="sys-mpd-ver"></span></li>
		</ul>
	</div>
	<div class="modal-footer">
		<button aria-label="Close" class="btn singleton" data-dismiss="modal">Close</button>
	</div>
</div>

<!-- CONFIGURE -->
<div id="configure-modal" class="modal hide" tabindex="-1" role="dialog" aria-labelledby="configure-modal-label" aria-hidden="true">
	<div class="modal-header"><button aria-label="Close" type="button" class="close" data-dismiss="modal">&times;</button>
		<h3 id="configure-modal-label">Configuration settings</h3>
	</div>
	<div class="modal-body">
		<div id="configure">
			<ul>
				<li><a href="lib-config.php" class="btn btn-large"><i class="fa-solid fa-sharp fa-database"></i><br>Library</a></li>
				<li><a href="snd-config.php" class="btn btn-large"><i class="fa-solid fa-sharp fa-volume-up"></i><br>Audio</a></li>
				<li><a href="net-config.php" class="btn btn-large"><i class="fa-solid fa-sharp fa-sitemap"></i><br>Network</a></li>
				<li><a href="sys-config.php" class="btn btn-large"><i class="fa-solid fa-sharp fa-gears"></i><br>System</a></li>
				<li><a href="ren-config.php" class="btn btn-large"><i class="fa-solid fa-sharp fa-play-circle"></i><br>Renderers</a></li>
				<li><a href="per-config.php" class="btn btn-large"><i class="fa-solid fa-sharp fa-display"></i><br>Peripherals</a></li>
				<li><a href="mpd-config.php" class="btn btn-large"><i class="fa-solid fa-sharp fa-play"></i><br>MPD</a></li>
				<li><a href="cdsp-config.php" class="btn btn-large"><i class="fa-solid fa-sharp fa-square-sliders-vertical"></i><br>CamillaDSP</a></li>
				<?php if ($_SESSION['feat_bitmask'] & FEAT_MULTIROOM) { ?>
					<li><a href="trx-config.php" class="btn btn-large"><i class="fa-solid fa-sharp fa-speakers"></i><br>Multiroom</a></li>
				<?php } ?>
				<?php if ($section == 'index') { ?>
					<li class="context-menu"><a href="#notarget" class="btn btn-large" data-cmd="setforclockradio-m"><i class="fa-solid fa-sharp fa-alarm-clock"></i><br>Clock radio</a></li>
				<?php } else { ?>
					<li class="context-menu"><a href="#notarget" class="btn btn-large" data-cmd="setforclockradio-m" disabled onclick="return false;"><i class="fa-solid fa-sharp fa-alarm-clock"></i><br>Clock radio</a></li>
				<?php } ?>
				<?php if ($_SESSION['feat_bitmask'] & FEAT_INPSOURCE) { ?>
					<li><a href="inp-config.php" class="btn btn-large"><i class="fa-solid fa-sharp fa-dial"></i><br>Input select</a></li>
				<?php } ?>
				<li><a href="rcp-config.php" class="btn btn-large"><i class="fa-solid fa-sharp fa-album-collection"></i><br>Radio Cover+</a></li>
			</ul>
		</div>
	</div>
	<div class="modal-footer">
		<button aria-label="Close" class="btn singleton" data-dismiss="modal">Close</button>
	</div>
</div>

<!-- DASHBOARD -->
<div id="dashboard-modal" class="modal hide" tabindex="-1" role="dialog" aria-labelledby="dashboard-modal-label" aria-hidden="true">
	<div class="modal-header"><button aria-label="Close" type="button" class="close" data-dismiss="modal">&times;</button>
		<h3 id="dashboard-modal-label">Dashboard</h3>
	</div>
	<div id="dashboard-modal-body" class="modal-body">
	</div>
	<div class="modal-footer">
		<button aria-label="Cancel" class="btn singleton" data-dismiss="modal">Cancel</button>
	</div>
</div>

<!-- BLUETOOTH PAIRING -->
<div id="btpair-modal" class="modal hide" tabindex="-1" role="dialog" aria-labelledby="btpair-modal-label" data-backdrop="static" data-keyboard="false" aria-hidden="true">
	<div class="modal-header">
		<h3 id="btpair-modal-label">Bluetooth pairing</h3>
	</div>
	<div class="modal-body">
		<p id="btpair-modal-text" class="btpair-text"></p>
		<p id="btpair-modal-name" class="btpair-name"></p>
		<div id="btpair-modal-code" class="btpair-code"></div>
	</div>
	<div class="modal-footer">
		<button id="btpair-cancel-btn" aria-label="Reject" class="btn" onclick="btPairRespond('0')">Reject</button>
		<button id="btpair-confirm-btn" aria-label="Confirm" class="btn btn-primary" onclick="btPairRespond('1')">Confirm</button>
	</div>
</div>

<!-- AUDIO INFO -->
<div id="audioinfo-modal" class="modal hide" tabindex="-1" role="dialog" aria-labelledby="audioinfo-modal-label" aria-hidden="true">
	<div class="modal-header"><button aria-label="Close" type="button" class="close" data-dismiss="modal">&times;</button>
		<h3 id="audioinfo-modal-label">Audio information</h3>
	</div>
	<div class="modal-body">
	</div>
	<div class="modal-footer">
		<button aria-label="Close" class="btn singleton" data-dismiss="modal">Close</button>
	</div>
</div>

<!-- SYSTEM INFO -->
<div id="sysinfo-modal" class="modal hide" tabindex="-1" role="dialog" aria-labelledby="sysinfo-modal-label" aria-hidden="true">
	<div class="modal-header"><button aria-label="Close" type="button" class="close" data-dismiss="modal">&times;</button>
		<h3 id="sysinfo-modal-label">System information</h3>
	</div>
	<div class="modal-body">
	</div>
	<div class="modal-footer">
		<button aria-label="Close" class="btn singleton" data-dismiss="modal">Close</button>
	</div>
</div>

<!-- QUICK HELP -->
<div id="quickhelp-modal" class="modal hide" tabindex="-1" role="dialog" aria-labelledby="help-modal-label" aria-hidden="true">
	<div class="modal-header"><button aria-label="Close" type="button" class="close" data-dismiss="modal">&times;</button>
		<h3 id="help-modal-label">Quick Help</h3>
	</div>
	<div class="modal-body">
		<div id="quickhelp"></div>
	</div>
	<div class="modal-footer">
		<button aria-label="Close" class="btn singleton" data-dismiss="modal">Close</button>
	</div>
</div>

<!-- ADD TO HOME SCREEN -->
<div id="homescreen-modal" class="modal hide" tabindex="-1" role="dialog" aria-labelledby="homescreen-modal-label" aria-hidden="true">
	<div class="modal-header"><button aria-label="Close" type="button" class="close" data-dismiss="modal">&times;</button>
		<h3 id="homescreen-modal-label">Add to Home screen</h3>
	</div>
	<div class="modal-body">
		<ol id="homescreen-ios" class="hide">
			<li>Tap the Share button. If it's not visible tap the &bull;&bull;&bull; button first.</li>
			<li>Scroll down and tap "Add to Home Screen".</li>
			<li>If "Open as Web App" is shown leave it turned on.</li>
			<li>Tap "Add" then open moOde from the new icon.</li>
		</ol>
		<ol id="homescreen-android" class="hide">
			<li>Open the Browser menu.</li>
			<li>Tap "Install app" or "Add to Home screen".</li>
			<li>Confirm then open moOde from the new icon.</li>
		</ol>
		<p id="homescreen-https" class="hide">
			This connection does not use HTTPS so the icon will open moOde in a normal Browser tab. To install moOde as a full screen app turn on HTTPS mode in System Config and install the certificate on this device.
			View the <a href="./setup_https.txt" class="target-blank-link" target="_blank">Configuration Guide</a>
		</p>
	</div>
	<div class="modal-footer">
		<button aria-label="Close" class="btn singleton" data-dismiss="modal">Close</button>
	</div>
</div>

<!-- POWER -->
<div id="power-modal" class="modal hide" tabindex="-1" role="dialog" aria-labelledby="power-modal-label" aria-hidden="true">
	<div class="modal-header"><button aria-label="Close" type="button" class="close" data-dismiss="modal">&times;</button>
		<h3 id="power-modal-label">Power Options</h3>
	</div>
	<div class="modal-body">
		<button aria-label="Shutdown" id="system-shutdown" data-dismiss="modal" class="btn btn-primary btn-large btn-block">Shutdown</button>
		<button aria-label="Restart" id="system-restart" data-dismiss="modal" class="btn btn-primary btn-large btn-block" style="margin-bottom:15px;">Restart</button>
	</div>
	<div class="modal-footer">
		<button aria-label="Cancel" class="btn singleton" data-dismiss="modal">Cancel</button>
	</div>
</div>

<!-- HEADBOX -->
<!-- NOTE: Must be before reconnect so that reconnect is shown on top of it -->
<div id="headbox-overlay" class="headbox" role="dialog" aria-label="Headbox" style="display:none;">
	<div class="headbox-header">
		<span class="headbox-title"><img class="headbox-logo" alt="" style="display:none;">Headbox</span>
		<button type="button" class="headbox-popout" aria-label="Open in own window" title="Open in own window"><i class="fa-solid fa-sharp fa-arrow-up-right-from-square"></i></button>
		<button type="button" class="headbox-close" aria-label="Close" title="Close"><i class="fa-solid fa-sharp fa-xmark"></i></button>
	</div>
	<div class="headbox-body">
		<div class="headbox-msg" style="display:none;"><span></span><button type="button" class="headbox-retry">Retry</button></div>
	</div>
</div>

<!-- RECONNECT/RESTART/SHUTDOWN -->
<div id="reconnect" class="hide">
	<div class="reconnect-bg"></div>
	<div class="reconnect-container">
		<a href="javascript:location.reload(true); void 0" class="btn reconnect-btn">Reconnect</a>
		<div class="reconnect-msg">Checking connection</div>
	</div>
</div>

<div id="restart" class="hide">
	<div class="reconnect-bg"></div>
	<div class="reconnect-container">
		<a href="javascript:location.reload(true); void 0" class="btn reconnect-btn">Reconnect</a>
		<div class="reconnect-msg">System was restarted</div>
	</div>
</div>

<div id="shutdown" class="hide">
	<div class="reconnect-bg"></div>
	<div class="reconnect-container">
		<a href="javascript:location.reload(true); void 0" class="btn reconnect-btn">Reconnect</a>
		<div class="reconnect-msg">System was shut down</div>
	</div>
</div>

<?php
	//workerLog('-- footer.php');
	$return_val = session_write_close();
	//workerLog('session_write_close=' . (($return_val) ? 'TRUE' : 'FALSE'));
	echo "</body></html>";
?>
