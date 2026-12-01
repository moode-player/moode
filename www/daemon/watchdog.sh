#!/bin/bash
#
# SPDX-License-Identifier: GPL-3.0-or-later
# Copyright 2014 The moOde audio player project / Tim Curtis
# Copyright 2013 tsunamp player ui / Andrea Coiutti & Simone De Gregori
#

# $1: Loop sleep time (secs)
if [ -z $1 ]; then WATCHDOG_SLEEP=6; else WATCHDOG_SLEEP=$1; fi

PHP_VER="8.4"
SQLDB=/var/local/www/db/moode-sqlite3.db

# NOTE: The FPM limits are for moderating resource usage in the PHP-FPM pool to
# ensure the actual limit pm.max_children = 64 is never reached because the
# WebUI will hang if no more workers can be spawned.
FPM_MAX_LIMIT=60
FPM_MIN_LIMIT=30
FPM_RETRIES=0
FPM_RETRY_MAX=5

message_log () {
	TIME=$(date +'%Y%m%d %H%M%S')
	echo "$TIME watchdog: $1" >> /var/log/moode.log
}
debug_log () {
	# Comment out to suppress debug messages
	#echo "$(date +'%Y%m%d %H%M%S') watchdog: DEBUG: $1" >> /var/log/moode.log
	:
}

wake_display () {
	WAKE_DISPLAY=${CFG[wake_display]}
	LOCAL_DISPLAY=${CFG[local_display]}
	PEPPY_DISPLAY=${CFG[peppy_display]}
	PEPPY_SCN_BLANK_ACTIVE=${CFG[peppy_scn_blank_active]}
	CEC_CONTROL=${CFG[hdmi_cec]}
	if [[ $WAKE_DISPLAY = "1" ]]; then
		debug_log "wake display: on"
		if [[ $CEC_CONTROL = "on" ]]; then
			CEC_VERSION=$(moodeutl -d -gv hdmi_cec_ver)
			[[ "$CEC_VERSION" = "1.4" ]] && CEC_VER_STRING="--cec-version-1.4" || CEC_VER_STRING=""
			debug_log "wake display: send cec-ctl --skip-info --to 0 $CEC_VER_STRING --image-view-on"
			cec-ctl --skip-info --to 0 $CEC_VER_STRING --image-view-on
		fi
		export DISPLAY=:0
		if [[ $PEPPY_DISPLAY = "1" && $PEPPY_SCN_BLANK_ACTIVE = "1" ]]; then
			debug_log "wake display: set peppy_scn_blank_active 0, restart localdisplay"
			$(sqlite3 $SQLDB "UPDATE cfg_system SET value='0' WHERE param='peppy_scn_blank_active'")
			systemctl restart localdisplay
		elif [[ $LOCAL_DISPLAY = "1" ]]; then
			debug_log "wake display: send xset s reset"
			debug_log "wake display: send dpms force on"
			xset s reset > /dev/null 2>&1
			xset dpms force on > /dev/null 2>&1
		fi
	else
		debug_log "wake display: off"
	fi
}

# Same counts as pgrep -x <name> / pgrep -f <pattern>, from one process list
count_procs () {
	FPM_CNT=0; MPD_RUNNING=0; AIRPLAY_RUNNING=0; SPOTIFY_RUNNING=0; QOBUZ_RUNNING=0; SOLOIST_RUNNING=0; TRX_RX_RUNNING=0
	while read -r COMM ARGS; do
		case $COMM in
			mpd) ((MPD_RUNNING++)) ;;
			librespot) ((SPOTIFY_RUNNING++)) ;;
			pibuz) ((QOBUZ_RUNNING++)) ;;
			soloist) ((SOLOIST_RUNNING++)) ;;
			trx-rx) ((TRX_RX_RUNNING++)) ;;
		esac
		[[ $ARGS == *"php-fpm: pool www"* ]] && ((FPM_CNT++))
		[[ $ARGS == *"LC_ALL=C /usr/bin/shairport-sync"* ]] && ((AIRPLAY_RUNNING++))
	done < <(ps -e -o comm=,args=)
}

count_procs
declare -A CFG
while true; do
	# Settings used in this loop, one query
	CFG=()
	while IFS='|' read -r PARAM VALUE; do CFG[$PARAM]=$VALUE; done < <(sqlite3 $SQLDB "SELECT param, value FROM cfg_system WHERE param IN ('airplaysvc', 'spotifysvc', 'qobuzsvc', 'soloistsvc', 'multiroom_rx', 'multiroom_tx', 'local_display', 'local_display_url', 'local_display', 'peppy_display', 'wake_display', 'peppy_scn_blank_active', 'hdmi_cec')")

	# PHP-FPM
	if (( FPM_CNT > FPM_MIN_LIMIT && FPM_RETRIES < FPM_RETRY_MAX)); then
		message_log "Reducing PHP-FPM worker pool to free up resources"
		/var/www/util/send-fecmd.php reduce_fpm_pool
		((FPM_RETRIES++))
	elif (( FPM_CNT <= FPM_MIN_LIMIT )); then
		FPM_RETRIES=0
	fi

	if (( FPM_CNT > FPM_MAX_LIMIT || FPM_RETRIES >= FPM_RETRY_MAX )); then
		message_log "PHP-FPM was reloaded to free up worker pool resources"
		systemctl reload php$PHP_VER-fpm
		FPM_RETRIES=0
	fi

	# MPD
	if [[ $MPD_RUNNING == "0" ]]; then
		counter=0
		while [ $counter -lt 3 ]; do
			sleep 1
			MPD_RUNNING=$(pgrep -c -x "mpd")
			if [[ $MPD_RUNNING != "0" ]]; then break; fi
			((counter++))
		done
		if [[ $MPD_RUNNING == "0" ]]; then
			message_log "CRITICAL ERROR: Restarted MPD after crash detected"
			systemctl start mpd
		fi
	fi

	# AirPlay
	AIRPLAY_SVC=${CFG[airplaysvc]}
	if [[ $AIRPLAY_SVC = "1" ]]; then
		if [[ $AIRPLAY_RUNNING == "0" ]]; then
			counter=0
			while [ $counter -lt 3 ]; do
				sleep 1
				AIRPLAY_RUNNING=$(pgrep -c -x "shairport-sync")
				if [[ $AIRPLAY_RUNNING != "0" ]]; then break; fi
				((counter++))
			done
			if [[ $AIRPLAY_RUNNING == "0" ]]; then
				message_log "CRITICAL ERROR: Restarted AirPlay after crash detected"
				moodeutl -R --airplay
			fi
		fi
	fi

	# Spotify Connect
	SPOTIFY_SVC=${CFG[spotifysvc]}
	if [[ $SPOTIFY_SVC = "1" ]]; then
		if [[ $SPOTIFY_RUNNING == "0" ]]; then
			counter=0
			while [ $counter -lt 3 ]; do
				sleep 1
				SPOTIFY_RUNNING=$(pgrep -c -x "librespot")
				if [[ $SPOTIFY_RUNNING != "0" ]]; then break; fi
				((counter++))
			done
			if [[ $SPOTIFY_RUNNING == "0" ]]; then
				message_log "CRITICAL ERROR: Restarted Spotify Connect after crash detected"
				moodeutl -R --spotify
			fi
		fi
	fi

	# Qobuz Connect
	QOBUZ_SVC=${CFG[qobuzsvc]}
	if [[ $QOBUZ_SVC = "1" ]]; then
		if [[ $QOBUZ_RUNNING == "0" ]]; then
			counter=0
			while [ $counter -lt 3 ]; do
				sleep 1
				QOBUZ_RUNNING=$(pgrep -c -x "pibuz")
				if [[ $QOBUZ_RUNNING != "0" ]]; then break; fi
				((counter++))
			done
			if [[ $QOBUZ_RUNNING == "0" ]]; then
				message_log "CRITICAL ERROR: Restarted Qobuz Connect after crash detected"
				moodeutl -R --qobuz
			fi
		fi
	fi

	# Spotify Soloist (not started without an API key)
	SOLOIST_SVC=${CFG[soloistsvc]}
	if [[ $SOLOIST_SVC = "1" && -s /var/local/www/soloist.key ]]; then
		if [[ $SOLOIST_RUNNING == "0" ]]; then
			counter=0
			while [ $counter -lt 3 ]; do
				sleep 1
				SOLOIST_RUNNING=$(pgrep -c -x "soloist")
				if [[ $SOLOIST_RUNNING != "0" ]]; then break; fi
				((counter++))
			done
			if [[ $SOLOIST_RUNNING == "0" ]]; then
				message_log "CRITICAL ERROR: Restarted Spotify Soloist after crash detected"
				moodeutl -R --soloist
			fi
		fi
	fi

	# Multiroom receiver
	MULTIROOM_RX=${CFG[multiroom_rx]}
	if [[ $MULTIROOM_RX = "On" ]]; then
		if [[ $TRX_RX_RUNNING == "0" ]]; then
			counter=0
			while [ $counter -lt 3 ]; do
				sleep 1
				TRX_RX_RUNNING=$(pgrep -c -x "trx-rx")
				if [[ $TRX_RX_RUNNING != "0" ]]; then break; fi
				((counter++))
			done
			if [[ $TRX_RX_RUNNING == "0" ]]; then
				message_log "CRITICAL ERROR: Restarted Multiroom receiver after crash detected"
				/var/www/util/trx-control.php -rx On
			fi
		fi
	fi

	# Wake local/remote display on play
	WEBUI_DISPLAY=${CFG[local_display]}
	PEPPY_DISPLAY=${CFG[peppy_display]}
	if [[ $WEBUI_DISPLAY == '1' || $PEPPY_DISPLAY == '1' ]]; then
		MULTIROOM_TX=${CFG[multiroom_tx]}
		if [[ $MULTIROOM_TX = "On" ]]; then
			# Card2 will be Loopback or Dummy depending on whether there are 1 or 2 HDMI ports
			TX_CARD_NUM="card2"
			HW_PARAMS=$(cat /proc/asound/$TX_CARD_NUM/pcm0p/sub0/hw_params)
			if [[ $HW_PARAMS = "closed" ]]; then
				debug_log "Multiroom sender is not transmitting"
			else
				debug_log "Multiroom sender is transmitting, wake display"
				wake_display
			fi
		else
			debug_log "check wake on play"
			WEBUI_DISPLAY_HOST=$(echo "${CFG[local_display_url]}" | awk -F"/" '{print $3}')
			if  [[ $WEBUI_DISPLAY_HOST = "localhost" ]]; then
				TYPE="local"
				CARD_NUM=$(sqlite3 $SQLDB "SELECT value FROM cfg_mpd WHERE param='device'")
				HW_PARAMS=$(cat /proc/asound/card$CARD_NUM/pcm0p/sub0/hw_params)
			else
				TYPE="remote"
				TMP=$(curl -G -S -s --data-urlencode "cmd=get_output_format" http://$WEBUI_DISPLAY_HOST/command/ | grep "Not playing")
				[ -z "$TMP" ] && HW_PARAMS="playing" || HW_PARAMS="closed"
			fi

			if [[ $HW_PARAMS = "closed" || $HW_PARAMS = "" ]]; then
				debug_log "$TYPE audio output is closed, don't wake display"
			else
				debug_log "$TYPE audio output is active, wake display"
				wake_display
			fi
		fi
	fi

	sleep $WATCHDOG_SLEEP
	count_procs

done > /dev/null 2>&1 &
