<?php
/*
 * SPDX-License-Identifier: GPL-3.0-or-later
 * Copyright 2014 The moOde audio player project / Tim Curtis
 * Copyright 2021 @bitlab (@bitkeeper Git)
*/

/*
 * Wrapper for functionality related to the use of CamillaDSP with moOde
*/

require_once __DIR__ . '/common.php';
require_once __DIR__ . '/audio.php';
require_once __DIR__ . '/eq.php';

const CDSP_CHECK_VALID = 1;
const CDSP_CHECK_INVALID = 0;
const CDSP_CHECK_NOTFOUND = -1;

const CGUI_CHECK_ACTIVE = 0;
const CGUI_CHECK_INACTIVE = 3;
const CGUI_CHECK_ERROR = -2;
const CGUI_CHECK_NOTFOUND = -1;

class CamillaDsp {

    private $ALSA_CDSP_CONFIG = '/etc/alsa/conf.d/camilladsp.conf';
    private $CAMILLA_CONFIG_DIR = '/usr/share/camilladsp';
    private $CAMILLA_EXE = '/usr/local/bin/camilladsp';
    private $CAMILLAGUI_WORKING_CONGIG = '/usr/share/camilladsp/working_config.yml';
    private $DEFAULT_OPTIONS = array(
    	'off' => 'Signal processing is off',
    	'custom' => 'Manually create a CamillaDSP setup for example when using multiple output devices',
        'quick convolution filter' => 'Use the selection in "Quick convolution filter" below to provide basic convolution with gain.',
    	'__quick_convolution__.yml' => 'Use the selection in "Quick convolution filter" below to provide basic convolution with gain.'
    );
    private $cardNum = null;
    private $device = null;
    private $configFile = null;
    private $quickConvolutionConfig = ',,,';

    function __construct ($configFile, $cardNum = null, $quickConvFg) {
        $this->configFile = $configFile;
        $this->device = $cardNum;
        $this->quickConvolutionConfig = $this->stringToQuickConvolutionConfig($quickConvFg);

        // Little bit dirty trick:
        // nginx, camillagui and cdsp not all run as the same user but required
        // write rights to the same files.
        // print('chmod -R 666 '. $this->CAMILLA_CONFIG_DIR.'/configs; chmod 666 '. $this->$CAMILLA_CONFIG_DIR.'/coefss/*');
        $this->fixFileRights();
    }

    /**
     * Set in camilladsp config file the playback device to use
     */
    function setPlaybackDevice($cardNum, $outputMode = 'plughw') {
        if($this->configFile != null && $this->configFile != 'off' && $this->configFile != 'custom') {
			$this->device = $cardNum;
			if ($_SESSION['peppy_display'] == '1' || $_SESSION['enable_peppyalsa'] == '1') {
				$alsaDevice = 'peppy';
			} else if ($_SESSION['audioout'] == 'Bluetooth') {
				$alsaDevice = 'btstream';
			} else {
				$alsaDevice = $outputMode == 'iec958' ? getAlsaIEC958Device() : $outputMode . ':' . $cardNum . ',0';
			}

			// Set playback and capture formats
			$ymlCfg = yaml_parse_file($this->getCurrentConfigFileName());
			$captureFormat = $this->getCamillaDspFormat('capture');
            $ymlCfg['devices']['capture'] = Array(
                'type' => 'Stdin',
                'channels' => 2,
                'format' => $captureFormat);
			$playbackFormat = $this->getCamillaDspFormat('playback');
            $ymlCfg['devices']['playback'] = Array(
                'type' => 'Alsa',
                'channels' => 2,
                'device' => $alsaDevice,
                'format' => $playbackFormat);

            // Patch issue where yaml parser to an empty [], which would break the cdsp config
            if (empty($ymlCfg['filters']) || (key_exists('filters', $ymlCfg) && count(array_keys($ymlCfg['filters']))) == 0) {
                unset($ymlCfg['filters']);
            }
            if (empty($ymlCfg['mixers']) || (key_exists('mixers', $ymlCfg) && count(array_keys($ymlCfg['mixers']))) == 0) {
                unset($ymlCfg['mixers']);
            }
            if (empty($ymlCfg['pipeline']) || (key_exists('pipeline', $ymlCfg) && count($ymlCfg['pipeline'])) == 0) {
                unset($ymlCfg['mixers']);
            }

            $yaml = yaml_emit($ymlCfg);
            $yaml = preg_replace('/(: )~(\r?\n)/', '$1null$2', $yaml);
            $yaml = preg_replace('/^---\s*\R/', '', $yaml);
            $yaml = preg_replace('/\R\.\.\.\s*$/', "\n", $yaml);
            file_put_contents($this->getCurrentConfigFileName(), $yaml);
        }
    }

    /**
     * Set in the alsa_cdsp config the camilladsp config file to use
     */
    // CamillaDSP can only be used on 64-bit capable ARM7
    static function isSupported() {
        return $_SESSION['pi_modelnum'] > 2 ||
            $_SESSION['pi_type'] == 'Zero 2 W' ||
            $_SESSION['hdwrrev'] == 'Allo USBridge SIG [CM3+ Lite 1GB v1.0]' ||
            $_SESSION['hdwrrev'] == 'Pi-2B 1.2 1GB';
    }

    function selectConfig($configName) {
        if ($configName != 'custom' && $configName != 'off' && $configName != '') {
            if ($configName == '__quick_convolution__.yml') {
                $this->writeQuickConvolutionConfig();
            } else if ($configName == Eq::CONFIG_FILE) {
                $this->writeEqualizerConfig();
            }

            $configFileName = $this->CAMILLA_CONFIG_DIR . '/configs/' . $configName;
            $configFileNameEscaped = str_replace ('/', '\/', $configFileName);
            $this->patchRelConvPath($configName);
            if (is_file($configFileName)) {
                sysCmd("ln -s -f \"" . $configFileName . "\" " . $this->CAMILLAGUI_WORKING_CONGIG);
            }
        }

        $this->configFile = $configName;
    }

    // Link the config, set its devices when Default device is on, then reload it or change the volume type
    function activateConfig($newMode, $currentMode) {
        $this->selectConfig($newMode);
        if ($_SESSION['cdsp_fix_playback'] == 'Yes') {
            $this->setPlaybackDevice($_SESSION['cardnum'], $_SESSION['alsa_output_mode']);
        }
        $this->updCDSPConfig($newMode, $currentMode, $this);
    }

    function reloadConfig() {
        if ($this->configFile != 'off') {
            sysCmd('killall -s SIGHUP camilladsp');
        }
    }

    function getConfig() {
        return $this->configFile;
    }

    function stringToQuickConvolutionConfig($quickConvConfig) {
        $config= ',,,';
        if ($quickConvConfig) {
            $parts = explode(',', $quickConvConfig);
            if (count($parts) == 4) {
                // IR format names stored before CamillaDSP 3
                $legacyIRTypes = array('S16LE' => 'S16_LE', 'S24LE' => 'S24_4_RJ_LE', 'S24LE3' => 'S24_3_LE',
                    'S32LE' => 'S32_LE', 'FLOAT32LE' => 'F32_LE', 'FLOAT64LE' => 'F64_LE');
                $config = array(
                    'gain' => $parts[0],
                    'irl' => $parts[1],
                    'irr' => $parts[2],
                    'irtype' => $legacyIRTypes[$parts[3]] ?? $parts[3]);
            }
        }
        return $config;
    }

    function setQuickConvolutionConfig($quickConvConfig) {
         $this->quickConvolutionConfig = $quickConvConfig;
    }

    function getQuickConvolutionConfig() {
        return $this->configFile = $this->quickConvolutionConfig;
    }

    function isQuickConvolutionActive() {
        return $this->configFile == '__quick_convolution__.yml';
    }

    // Generate the Equalizer config from a curve (the active one by default), with the moOde devices
    function writeEqualizerConfig($curve = null) {
        if ($curve == null) {
            $eq = new Eq(sqlConnect());
            $curve = $eq->getCurve($eq->getActiveId());
        }
        $ymlCfg = yaml_parse_file($this->CAMILLA_CONFIG_DIR . '/__config_template__.yml');
        $this->setEqualizerFilters($ymlCfg, $curve);
        file_put_contents($this->CAMILLA_CONFIG_DIR . '/configs/' . Eq::CONFIG_FILE, yaml_emit($ymlCfg));

        $configFile = $this->configFile;
        $this->configFile = Eq::CONFIG_FILE;
        $this->setPlaybackDevice($_SESSION['cardnum'], $_SESSION['alsa_output_mode']);
        $this->configFile = $configFile;
    }

    // Apply a curve being edited: keep the devices of the Equalizer config, then reload it
    function previewEqualizer($curve) {
        $configFileName = $this->CAMILLA_CONFIG_DIR . '/configs/' . Eq::CONFIG_FILE;
        $ymlCfg = yaml_parse_file($configFileName);
        $this->setEqualizerFilters($ymlCfg, $curve);
        $yaml = preg_replace('/^---\s*\R/', '', yaml_emit($ymlCfg));
        file_put_contents($configFileName, preg_replace('/\R\.\.\.\s*$/', "\n", $yaml));
        $this->reloadConfig();
    }

    private function setEqualizerFilters(&$ymlCfg, $curve) {
        $ymlCfg['title'] = 'Equalizer';
        $ymlCfg['description'] = 'Equalizer curve: ' . ($curve['name'] ?? 'none');
        $ymlCfg['filters'] = array('mastergain' => array('type' => 'Gain', 'parameters' => array('gain' => $curve['gain'] ?? 0)));
        $names = array('mastergain');
        foreach ($curve['bands'] ?? array() as $i => $band) {
            $name = 'band_' . ($i + 1);
            $ymlCfg['filters'][$name] = Eq::filterConfig($band);
            $names[] = $name;
        }
        $ymlCfg['pipeline'] = array(
            array('type' => 'Filter', 'channels' => array(0), 'names' => $names),
            array('type' => 'Filter', 'channels' => array(1), 'names' => $names));
    }

    function writeQuickConvolutionConfig() {
        $templateFile = $this->CAMILLA_CONFIG_DIR . '/__quick_convolution__.yml';
        $configFile = $this->CAMILLA_CONFIG_DIR . '/configs/__quick_convolution__.yml';
        $lines = file_get_contents($templateFile);

        $search = array(
            '__IR_GAIN__',
            '__IR_TYPE__',
            '__IR_LEFT__',
            '__IR_RIGHT__',
            '__IR_PARAMS_L__',
            '__IR_PARAMS_R__');

        $parameters_left = '';
        $parameters_right = '';
        $ir_type = 'Raw';
        if ($this->quickConvolutionConfig['irtype'] == 'WAVE') {
            $info =$this->coeffInfo($this->quickConvolutionConfig['irr'], true);
            $ir_type = 'Wav';
            $parameters_left = 'channel: 0';
            $parameters_right = $parameters_left;
            // if stereo file and lfeft uses the same as right assume to use the second channel to right
            if ($info['channels'] == 2 && $this->quickConvolutionConfig['irl'] == $this->quickConvolutionConfig['irr']) {
                $parameters_right = 'channel: 1';
            }
        } else {
            $parameters_left = 'format: ' . $this->quickConvolutionConfig['irtype'];
            $parameters_right = $parameters_left;
        }

        $replaceWith = array(
            $this->quickConvolutionConfig['gain'],
            $ir_type,
            '../coeffs/' . $this->quickConvolutionConfig['irl'],
            '../coeffs/' . $this->quickConvolutionConfig['irr'],
            $parameters_left,
            $parameters_right);

        $newLines = str_replace($search, $replaceWith, $lines);

        file_put_contents ($configFile .'.tmp', $newLines) ;
        sysCmd('mv "' . $configFile . '.tmp" "' . $configFile . '"');
        sysCmd('chmod a+rw "' . $configFile . '"');
    }

    function copyConfig($source, $destination) {
        copy($this->CAMILLA_CONFIG_DIR . '/configs/' . $source , $this->CAMILLA_CONFIG_DIR . '/configs/' . $destination);
    }

    function newConfig($configName) {
        copy($this->CAMILLA_CONFIG_DIR . '/__config_template__.yml' , $this->CAMILLA_CONFIG_DIR . '/configs/' . $configName);
    }

    function getConfigsLocationsFileName() {
        return  $this->CAMILLA_CONFIG_DIR . '/configs/';
    }

    function getCoeffsLocation() {
        return  $this->CAMILLA_CONFIG_DIR . '/coeffs/';
    }

    /**
     * Get the filename of the camilladsp config file to use
     */
    function getCurrentConfigFileName() {
        return $this->CAMILLA_CONFIG_DIR . '/configs/' . $this->configFile;
    }

    /**
     * Check the provided configfile
     * Return null when config is correct else an array with error messages.
     */
    function checkConfigFile($configName) {
        $configFullPath = $this->CAMILLA_CONFIG_DIR . '/configs/' . $configName;

        $output = array();
        $exitcode = -1;
        if (file_exists($configFullPath)) {
            $cmd = $this->CAMILLA_EXE . " -c \"" . $configFullPath . "\"";
            exec($cmd, $output, $exitcode);
            $exitcode = $exitcode == 0 ? 1 : 0;

        } else {
            $output[] = 'Configuration file "' . $configFullPath. '" not found';
        }
        $result = [];
        $result['valid'] = $exitcode;
        $result['msg'] = str_replace('Config is', 'Configuration is', $output);

        return $result;
    }

    /**
     * Returns the basename (filename without path) of the available configs
     */
    function getAvailableConfigsRaw() {
        return $this->getAvailableConfigs(False);
    }

    /**
     * Returns list  available options for the camilladsp setting, including the Off and Custom
     */
    function getAvailableConfigs($extended = True) {
        $configsFirst = [];
        $configsRest = [];
        // If extended moode is used, return also Off and custom as selectors
        if ($extended == True) {
            $configsFirst['off'] = 'Off'; // don't use camilla
            $configsFirst['custom'] = 'Custom'; // custom configuration setup used
            $configsFirst['__quick_convolution__.yml'] = 'Quick convolution filter'; // custom configuration setup used
        }
        foreach (glob($this->CAMILLA_CONFIG_DIR . '/configs/*.yml') as $fileName) {
            $fileParts = pathinfo($fileName);
            if ($fileParts['basename'] != '__quick_convolution__.yml' && $fileParts['basename'] != Eq::CONFIG_FILE) {
                $configsRest[$fileParts['basename']] = $fileParts['filename'];
            }
        }
        ksort($configsRest, SORT_NATURAL | SORT_FLAG_CASE);
        $configs = array_merge($configsFirst, $configsRest);
        return $configs;
    }

    /**
     * Get list available coeffs for convolution
     */
    function getAvailableCoeffs() {
        $configs = [];
        foreach (glob($this->CAMILLA_CONFIG_DIR . '/coeffs/*.*') as $filename) {
            $fileParts = pathinfo($filename);
            $configs[$fileParts['basename']] = $fileParts['filename'];
        }
        return $configs;
    }

    /**
     * Provide coeff info
     */
    function coeffInfo($coefffile, $raw = False) {
        $fileName = $this->CAMILLA_CONFIG_DIR . '/coeffs/'. $coefffile;
        $jsonString = sysCmd("mediainfo --Output=JSON " . escapeshellarg($fileName));
        $mediaDataObj = json_decode(implode($jsonString));

        $ext = $mediaDataObj->{'media'}->{'track'}[0]->{'FileExtension'};
        $siz = $mediaDataObj->{'media'}->{'track'}[0]->{'FileSize'};
        $rate =$mediaDataObj->{'media'}->{'track'}[1]->{'SamplingRate'};
        $bits =$mediaDataObj->{'media'}->{'track'}[1]->{'BitDepth'};
        $ch = $mediaDataObj->{'media'}->{'track'}[1]->{'Channels'};
        $format =$mediaDataObj->{'media'}->{'track'}[1]->{'Format'};
        $encodingP =$mediaDataObj->{'media'}->{'track'}[1]->{'Format_Profile'};
        $encodingS =$mediaDataObj->{'media'}->{'track'}[1]->{'Format_Settings_Sign'};

        $mediaInfo = Array();
        if ($ext) {
            $mediaInfo['extension'] = $ext;
        }
        if ($format) {
            $mediaInfo['format'] = $format;
        }
        if ($encodingP) {
            $mediaInfo['encoding'] = $encodingP;
        } else if ($encodingS) {
            $mediaInfo['encoding'] = $encodingS;
        }
        if ($rate) {
            $mediaInfo['samplerate'] = $raw ? intval($rate) : $rate/1000.0 . ' kHz';
        }
        if ($bits) {
            $mediaInfo['bitdepth'] = $raw ? intval($bits) : $bits . ' bits';
        }
        if ($ch) {
            $mediaInfo['channels'] = intval($ch);
        }
        if ($siz != null) {
            $mediaInfo['size'] = $raw ? intval($siz) : sprintf('%.1f kB', $siz / 1024.0);
        }

        return $mediaInfo;
    }

    function getConfigLabel($configName) {
        $selectedConfigLabel = ($configName != '__quick_convolution__.yml') ? $configName : 'Quick convolution filter';
        return $selectedConfigLabel;
    }

    /**
     * Returns the version of the used CamillaDSP
     */
    function version($majorOnly = false) {
        $result = sysCmd('camilladsp --version');

        if (count($result) == 1) {
            if (preg_match('/\b(\d+)\.(\d+)\.(\d+)\b/', $result[0], $matches)) {
                return $majorOnly
                    ? $matches[1]
                    : $matches[1] . '.' . $matches[2] . '.' . $matches[3];
            }
        }

        return 'Error: Unable to detect version of Camilla DSP.';
    }

    /**
     * ALSA sample formats with corresponding CamillaDSP sample formats
     */

	// Get CamillaDSP format based on matching device (ALSA) format
	function getCamillaDspFormat($type) {
		$reportedDeviceFormats = explode (', ', $_SESSION['audio_formats']);
		// $type: capture, playback
		$formatLut = $type == 'capture' ?
			$this->alsaToCamillaDspCaptureFormatLut() :
			$this->alsaToCamillaDspPlaybackFormatLut();

		$camillaDspFormats = array();
		foreach ($formatLut as $alsaFormat => $cdspFormat) {
			if (in_array($alsaFormat, $reportedDeviceFormats)) {
				$camillaDspFormats[] = $cdspFormat;
			}
		}

		$camillaDspFormat = count($camillaDspFormats) >= 1 ? $camillaDspFormats[0] : 'S32_LE';

		// DEBUG:
		//workerLog($camillaDspFormat);
		//workerLog(print_r($camillaDspFormats, true));

		return $camillaDspFormat;
     }
     function alsaToCamillaDspCaptureFormatLut() {
         return array(
             'FLOAT64_LE' => 'F64_LE',
             'FLOAT_LE' => 'F32_LE',
             'S32_LE' => 'S32_LE',
             'S24_3LE' => 'S24_3_LE',
             'S24_LE' => 'S24_4_RJ_LE',
             'S16_LE' => 'S16_LE');
     }
    function alsaToCamillaDspPlaybackFormatLut() {
        return array(
            'FLOAT64_LE' => 'F64_LE',
            'FLOAT_LE' => 'F32_LE',
            'S32_LE' => 'S32_LE',
            'S24_3LE' => 'S24_3_LE',
            'S24_LE' => 'S24_4_LE',
            'S16_LE' => 'S16_LE');
    }

    function impulseResponseType() {
        return array(
           'WAVE',
           'TEXT',
           'F64_LE',
           'F32_LE',
           'S32_LE',
           'S24_3_LE',
           'S24_4_RJ_LE',
           'S16_LE'
        );
    }

    function getCamillaGuiStatus() {
        $output = array();
        $exitcode = CGUI_CHECK_NOTFOUND;
        if (file_exists('/etc/systemd/system/camillagui.service')) {
            $cmd = 'systemctl status camillagui';
            exec($cmd, $output, $exitcode);
        }

        return $exitcode;
    }

    function changeCamillaStatus($enable) {
        if ($enable) {
            sysCmd('systemctl enable camillagui');
            sysCmd('systemctl start camillagui');
        } else {
            sysCmd('systemctl stop camillagui');
            sysCmd('systemctl disable camillagui');
        }
    }

    function getGuiExpertMode() {
        $link = '/opt/camillagui/config/gui-config.yml';
        $expectedTarget = realpath('/opt/camillagui/config/gui-config.yml.basic');
        $resolvedLinkTarget = is_link($link) ? realpath($link) : null;
        if( !is_link($link) || ($resolvedLinkTarget !== $expectedTarget) ) {
            return true;
        }
        return false;
    }

    function setGuiExpertMode($mode) {
        $link = '/opt/camillagui/config/gui-config.yml';
        // If it's a real file → do nothing. Prob custom file
        if (file_exists($link) && !is_link($link)) {
            print("Custom file present, don't set link!");
            return;
        }

        $expectedTarget = $mode === true
                ? realpath('/opt/camillagui/config/gui-config.yml.expert')
                : realpath('/opt/camillagui/config/gui-config.yml.basic');

        $resolvedLinkTarget = is_link($link) ? realpath($link) : null;

        if (!is_link($link) || $resolvedLinkTarget !== $expectedTarget) {

            // Remove existing link (also handles broken symlink)
            if (is_link($link)) {
                sysCmd("rm -f \"".$link."\"");
            }
            sysCmd("ln -s \"" . $expectedTarget . "\" \"" . $link ."\"");
            clearstatcache(true, $link);
        }
    }

    function _waveConvertOptions($bitdeph, $encoding) {
        // Standard supported raw formats
        $conversion_table = [
            'f' => [64 => [64, 'floating-point'], 32 => [32, 'floating-point']],
            'i' => [32 => [32, 'signed-integer'], 24 => [24, 'signed-integer'], 16 => [16, 'signed-integer']]
            ];

        // Check if the src wav is a support dest raw format
        if (array_key_exists($encoding, $conversion_table) && array_key_exists($bitdeph, $conversion_table[$encoding])) {
            return $conversion_table[$encoding][$bitdeph];
        }
        // Else just convert it to 32b signed format
        return [32, 'signed-integer'];
    }

    function convertWaveFile($coefffile) {
        $info = $this->coeffInfo($coefffile, TRUE);

        if (isset($info['extension']) && isset($info['channels']) && strtolower($info['extension']) == 'wav') {
            $sox_path = '/usr/bin/sox';
            if (file_exists($sox_path)) {
                $bitdepth = intval(explode(" ", $info['bitdepth'])[0]);
                $coding = strtolower($info['encoding'][0]) == 'f' ? 'f': 'i';
                $sox_options = $this->_waveConvertOptions($bitdepth, $coding);
                $sox_options_str =  sprintf(' -b %d -e %s ', $sox_options[0], $sox_options[1]);

                $path_parts = pathinfo($coefffile);
                $fileName = $this->CAMILLA_CONFIG_DIR . '/coeffs/'. $coefffile;

                $fileNameRawBase = sprintf('%s/coeffs/%s_%%s%dHz_%db%s.raw', $this->CAMILLA_CONFIG_DIR , $path_parts['filename'], $info['samplerate'], $bitdepth, $coding == 'f'? 'f': '') ;
                $cmds = [];
                if ($info['channels'] == 1) {
                    $fileNameRaw = sprintf($fileNameRawBase, '');
                    unlink($fileNameRaw);
                    $cmd = $sox_path .' "' . $fileName . '"' . $sox_options_str . '"' . $fileNameRaw. '"';

                    print($cmd);
                    exec($cmd . ' 2>&1', $output);
                    if (file_exists($fileNameRaw)) {
                        unlink($fileName);
                        $this->fixFileRights();
                        return null;
                    } else {
                        $output[] = 'Could not find generated files';
                        return $output;
                    }
                } else {
                    $fileNameRawL = sprintf($fileNameRawBase, 'L_');
                    $fileNameRawR = sprintf($fileNameRawBase, 'R_');

                    print($fileNameRawL);

                    unlink($fileNameRawL);
                    unlink($fileNameRawR);
                    $cmd = $sox_path .' "' . $fileName . '"' . $sox_options_str . '"' . $fileNameRawL . '" remix 1 ; '. $sox_path .' "' . $fileName . '"' . $sox_options_str . '"' . $fileNameRawR. '" remix 2';
                    print($cmd);
                    exec($cmd . ' 2>&1', $output);
                    if (file_exists($fileNameRawL) && file_exists($fileNameRawR)) {
                        unlink($fileName);
                        $this->fixFileRights();
                        return null;
                    } else {
                        $output[] = 'Could not find generated files';
                        return $output;
                    }
                }
            } else {
                return ['SoX not found, please install SoX'];
            }
        } else {
            return ['File is not a Stereo wave file'];
        }

    }


    /**
     * CamillaGUI requires absolute path names, convert rel coeff files to absolute
     */
    function patchRelConvPath($config) {
        if ($config != null && $config != 'off' && $config != 'custom') {
            $configFile =  $this->getConfigsLocationsFileName() . $config;
            if (file_exists($configFile)) {
                $coeffsdir  = str_replace ('/', '\/', $this->CAMILLA_CONFIG_DIR . '/coeffs');
                $cmd = "sed -i -s 's/[.][.]\/coeffs/" . $coeffsdir. "/g' " . $configFile;
                return $this->userCmd($cmd);
            } else {
                return 99;
            }
        }
        return 0;
    }

    function fixFileRights() {
        // Only the files, not the folders: chmod 666 on a folder removes its execute bit and then
        // nobody can open the files in it anymore (e.g. coeffs/rooms of headbox)
        sysCmd('find ' . $this->CAMILLA_CONFIG_DIR . '/coeffs ' . $this->CAMILLA_CONFIG_DIR . '/configs' .
            ' -maxdepth 1 -type f -exec chmod 666 {} +');
    }
    function userCmd($cmd) {
        exec($cmd, $output, $exitcode);
        return $exitcode;
    }

    function getLogLevel() {
        $res = sysCmd('cat ' . $this->ALSA_CDSP_CONFIG . "| grep -e '#[ ]*-v'");
        $level =  (count($res) == 0) ? 'verbose' : 'default';
        return $level;
    }

    function setLogLevel($level) {
        if ($level == 'verbose') {
            sysCmd('sed -i "s/#[ ]*-v/         -v/g" ' . $this->ALSA_CDSP_CONFIG);
        } else {
            sysCmd('sed -i "s/^[ ]*-v/#        -v/g" ' . $this->ALSA_CDSP_CONFIG);
        }
    }

    // Placeholders for autoconfig support, empty for now
    function backup() {
    }

    function restore($values) {
    }

    // Config description
    function getConfigDescription($config) {
        $defOptions = $this->DEFAULT_OPTIONS;
        if (key_exists(lcfirst($config), $defOptions)) {
        	$description = $defOptions[lcfirst($config)];
        	if (lcfirst($config) == 'custom') {
        		$description .= '. ' . $this->getWorkingConfigInfo();
        	}
        } else {
            $ext = substr($config, -4) != '.yml' ? '.yml' : '';
			if (!file_exists($this->CAMILLA_CONFIG_DIR . '/configs/' . $config . $ext)) {
				$config = lcfirst($config); // UI does ucfirst()
			}
        	$parsedConfig = yaml_parse_file($this->CAMILLA_CONFIG_DIR . '/configs/' . $config . $ext);
			if (is_array($parsedConfig) && key_exists('description', $parsedConfig)) {
				$description = explode("\n", $parsedConfig['description'])[0]; // First line only
			} else {
				$description = 'No description available';
			}
        }
        return $description;
    }

    // What the Custom setting plays: working_config.yml is left as it is
    function getWorkingConfigInfo() {
        $workingConfig = $this->CAMILLAGUI_WORKING_CONGIG;
        if (is_link($workingConfig)) {
            return file_exists($workingConfig) ?
                'Currently uses: ' . basename(readlink($workingConfig), '.yml') :
                'working_config.yml points to a missing file';
        } else if (is_file($workingConfig)) {
            return 'Currently uses: its own working_config.yml';
        }
        return 'working_config.yml is missing, select a configuration first';
    }

    function updCDSPConfig($newMode, $currentMode, $cdsp) {
        if ($newMode != $currentMode && ($newMode == 'off' || $currentMode == 'off')) {
            // Switching to/from Off
            if ($newMode == 'off') {
                $mixerType = $_SESSION['alsavolume'] != 'none' ? 'hardware' : 'software';
                $notifyMsg = ucfirst($mixerType) . ' volume.';
                $queueArg1 = ',change_mixer_to_default';
            } else {
                $mixerType = 'null';
                $notifyMsg = 'CamillaDSP volume.';
                $queueArg1 = ',change_mixer_to_camilladsp';
            }

            // Update cfg_mpd here so "Volume type" gets refreshed when the page returns
            // after the config is changed in the Equalizers section of Audio Config
            sqlUpdate('cfg_mpd', sqlConnect(), 'mixer_type', $mixerType);

            sendFECmd('cdsp_update_config' . ',' . $notifyMsg);
            // So notification stays up for a bit.
            sleep(2);
            submitJob('camilladsp', $newMode . $queueArg1);
        } else {
            // Switching between configs
            $cdsp->reloadConfig();
            sendFECmd('cdsp_config_updated' . ',' . $newMode);
        }
    }

    static function isMPD2CamillaDSPVolSyncEnabled() {
    	return ($_SESSION['mpdmixer'] == 'null' && $_SESSION['camilladsp'] != 'off' && $_SESSION['camilladsp_volume_sync'] != 'off');
    }

    static function getCDSPVol() {
        if (file_exists('/var/lib/cdsp/statefile.yml')) {
            $result = sysCmd("cat /var/lib/cdsp/statefile.yml | grep 'volume' -A1 | grep -e '- ' | awk '/- /{print $2}'")[0];
        } else {
            $result = '0.00';
        }
        return (intval($result * 100) / 100);
    }

    static function setCDSPVolTo0dB ($vol = '0.0', $live = false) {
        sysCmd('/var/www/util/sysutil.sh set-cdspvol ' . $vol . ($live ? ' live' : ''));
    }

    // CamillaDSP volume set to the volume knob: CamillaDSP starts at it when it becomes the volume control
    static function setCDSPVolToKnob() {
        $volKnob = sqlRead('cfg_system', sqlConnect(), 'volknob')[0]['value'];
        self::setCDSPVolTo0dB(round(self::calcMappedDbVol($volKnob, $_SESSION['camilladsp_volume_range']), 1), true);
    }

    static function calcMappedDbVol($volume, $dynamic_range) {
        $x = $volume / 100.0;
        $y = pow(10, $dynamic_range / 20);
        $a = 1/$y;
        $b = log($y);
        $y= $a * exp($b * ($x));
        if ($x < .1) {
            $y = $x * 10 * $a * exp(0.1 * $b);
        }
        if ($y == 0) {
            $y = 0.000001; // NOTE: Must be same value in /usr/local/bin/mpd2cdspvolume function lin_vol_curve()
        }
        return 20 * log10($y);
    }
}

function test_cdsp() {
    $cdsp = New CamillaDsp('V5-Flat.yml', "0", "-9;test2.txt;test3.txt;S24_3LE");
    // print_r($cdsp->detectSupportedSoundFormats());

    // $cdsp = New CamillaDsp('config_foobar.yaml', "5", "-9;test2.txt;test3.txt;S24_3LE");
    // $cdsp = New CamillaDsp('flat.yml', "2", "-9;Cor1S44.wav;Cor1S44.wav;WAVE");
    // print($cdsp->getCurrentConfigFileName() . "\n");

    // $cdsp->setPlaybackDevice(4);
    // $cdsp->selectConfig("config_foobar.yml");
    // print("\n");
    // print_r($cdsp->checkConfigFile("config.good.yml"));
    // print("\n");
    // print_r($cdsp->checkConfigFile("config.bad.yml"));
    // print("\n");
    // print_r($cdsp->checkConfigFile("config.doesnt_exist.yml"));

    // print_r($cdsp->availableConfigs() );
    // print(count($cdsp->checkConfigFile("config.good.yml")));

    // print_r($cdsp->checkConfigFile("config.good.yml"));
    // print(gettype($cdsp->checkConfigFile("config.good.yml")['valid']));
    // if( $cdsp->checkConfigFile("config.good.yml")['valid'] == 1) {
    //     print("config ok \n");
    // }
    // else {
    //     print("config bad \n");
    // }
    // print($cdsp->version());
    // print_r($cdsp->detectSupportedSoundFormats());

    // $cdsp->setPlaybackDevice(7);

    // print_r($cdsp->coeffinfo('Sennheiser_HD800S.wav'));
    // $res = $cdsp->coeffInfo('Sennheiser_HD800S.wav');
    // print_r($res);
    // print_r($res->{'media'}->{'track'}[0]->{'Format'});

    // print($res['media']['track'][1]['BitDepth']);

    // $res = $cdsp->coeffInfo('test1.txt');
    // print_r($res);
    // $cdsp->changeCamillaStatus(0);
    // print_r( $cdsp->getCamillaGuiStatus() );
    // print("\n");
    // $cdsp->changeCamillaStatus(1);
    // print_r( $cdsp->getCamillaGuiStatus() );
    // print("\n");

    // $cdsp->copyConfig('config_hp.yml', 'fliepflap.yml');

    // $cdsp->setGuiExpertMode(true);
    // $cdsp->setGuiExpertMode(false);
    // $cdsp->convertWave2Raw('BRIR_R02_P1_E0_A30_L.wav');

    // print_r($cdsp->convertWaveFile('test_samplerate_44100Hz.wav'));
    // print_r($cdsp->convertWaveFile('Sennheiser_HD800S_L.wav'));
    // print_r($cdsp->convertWaveFile('BRIR_R02_P1_E0_A30C_44100Hz_24b.raw'));
    // $cdsp->setPlaybackDevice(2);

    // $fileIn = "/tmp/flat.in.yml";
    // $fileOut = "/tmp/flat.out.yml";
    // $ymlCfg = yaml_parse_file( $fileIn  );

    // if (key_exists('filters', $ymlCfg) && count(array_keys ($ymlCfg['filters'] ) )==0 ) {
    //     unset($ymlCfg['filters']);
    // }
    // if (key_exists('mixers', $ymlCfg) && count(array_keys ($ymlCfg['mixers'] ) )==0 ) {
    //     unset($ymlCfg['mixers']);
    // }
    // if (key_exists('pipeline', $ymlCfg) && count(array_keys ($ymlCfg['pipeline'] ) )==0 ) {
    //     unset($ymlCfg['mixers']);
    // }

    // yaml_emit_file($fileOut, $ymlCfg);
    // print($cdsp->getLogLevel() );
    // $cdsp->setLogLevel('verbose');
    // $cdsp->setLogLevel('default');

    // print($cdsp->getLogLevel() );

    // $cdsp->writeQuickConvolutionConfig();
    // print($cdsp->getGuiExpertMode());
    // $cdsp->setGuiExpertMode(true);
    // print($cdsp->getGuiExpertMode());
    // print($cdsp->getGuiExpertMode());
    // print("\n");
    // $cdsp->setGuiExpertMode(false);
    // print($cdsp->getGuiExpertMode());
    // print("\n");

    print($cdsp->version() );
    print("\n");
    print($cdsp->version(true) );
    print("\n");

    $cdsp->setPlaybackDevice(0);
}

if (basename(__FILE__) == basename($_SERVER["SCRIPT_FILENAME"])) {
    test_cdsp();
}

?>
