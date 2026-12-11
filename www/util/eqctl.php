#!/usr/bin/php
<?php
/*
 * SPDX-License-Identifier: GPL-3.0-or-later
 * Copyright 2026 The moOde audio player project / Tim Curtis
 * Copyright 2026 OliPi Project
 *
 * CLI helper for moOde EQ control
 * AI-assisted coding
 */

if (posix_getuid() != 0) {
    fwrite(STDERR, "This command requires sudo\n");
    exit(1);
}

require_once '/var/www/inc/common.php';
require_once '/var/www/inc/cdsp.php';
require_once '/var/www/inc/eq.php';
require_once '/var/www/inc/session.php';
require_once '/var/www/inc/sql.php';

error_reporting(E_ALL);
ini_set('display_errors', 1);

// --- Session ---
session_id(phpSession('get_sessionid'));
phpSession('open');
$dbh = sqlConnect();
$eq = new Eq($dbh);

function out($msg = '') {
    echo $msg . PHP_EOL;
}

function usage() {
    out('Usage:');
    out('  sudo eqctl.php status');
    out('  sudo eqctl.php graphic list|set <id|"name"|off>');
    out('  sudo eqctl.php parametric list|set <id|"name"|off>');
    out('  (graphic and parametric both use the Equalizer curves)');
    exit(1);
}

// Curve id from an id, a name or off (0); null when unknown
function resolve_target($eq, $arg) {
    $arg = trim((string)$arg);
    if ($arg === '' || strtolower($arg) === 'off' || $arg === '0') {
        return 0;
    }
    $curves = $eq->getCurves();
    if (ctype_digit($arg)) {
        return isset($curves[intval($arg)]) ? intval($arg) : null;
    }
    foreach ($curves as $id => $name) {
        if (strcasecmp($name, $arg) === 0) {
            return $id;
        }
    }
    return null;
}

function set_curve($eq, $mode, $target) {
    if ($target === null) {
        out('ERR: unknown Equalizer curve');
        exit(2);
    }
    if ($target != 0 && Eq::ctlDisabled()) {
        out('ERR: the Equalizer cannot be turned on while another DSP or CamillaDSP config is in use');
        exit(3);
    }
    $curves = $eq->getCurves();
    $cdsp = new CamillaDsp($_SESSION['camilladsp'], $_SESSION['cardnum'], $_SESSION['camilladsp_quickconv']);
    $eq->selectCurve($target, $cdsp);
    out($mode . '|' . $target . '|' . ($target == 0 ? 'Off' : $curves[$target]));
}

function list_curves($eq) {
    $active = Eq::isActive() ? $eq->getActiveId() : 0;
    out('0|Off|' . ($active == 0 ? '1' : '0'));
    foreach ($eq->getCurves() as $id => $name) {
        out($id . '|' . $name . '|' . ($active == $id ? '1' : '0'));
    }
}

function status_all($eq) {
    if (Eq::isActive()) {
        $id = $eq->getActiveId();
        out('graphic|' . $id . '|' . $eq->getCurves()[$id]);
    } else {
        out('none|0|Off');
    }
}

// --- CLI dispatch ---
$mode = $argv[1] ?? '';
$cmd  = $argv[2] ?? '';
$arg  = $argv[3] ?? '';

if ($mode === 'status' && $cmd === '') {
    status_all($eq);
} else if (($mode === 'graphic' || $mode === 'parametric') && $cmd === 'list') {
    list_curves($eq);
} else if (($mode === 'graphic' || $mode === 'parametric') && $cmd === 'set') {
    set_curve($eq, $mode, resolve_target($eq, $arg));
} else {
    usage();
}

phpSession('close');
