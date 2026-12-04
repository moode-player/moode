#!/usr/bin/env python3
#
# SPDX-License-Identifier: GPL-3.0-or-later
# Copyright 2014 The moOde audio player project / Tim Curtis
# Copyright 2026 @Gjuju
#
# Volume and transport control of the active renderer, called by the REST API
# (command/index.php). Prints the renderer's volume state as JSON.
#
# Usage: source_ctl.py <renderer> <command> [N]
#   renderer: qobuz | bluetooth | airplay | squeezelite | soloist
#   command:  get | set N | up N | dn N | mute | toggle | play | pause | stop | previous | next
#             watch: keep RENDVOL_FILE up to date until stopped (started by the worker),
#             and run the commands sent to SOCKET ('<renderer> <command> [N]', one JSON line back)
#   mpd get | watch: MPD and Input sources, the knob follows the volume MPD clients set
#

import json
import os
import re
import select
import signal
import socket
import subprocess
import sys
import time

DBUS_PROPS = 'org.freedesktop.DBus.Properties'
DBUS_OBJMGR = 'org.freedesktop.DBus.ObjectManager'
RENDVOL_FILE = '/var/local/www/rendvol.json'
SOCKET = '/run/source_ctl.sock'
SQLDB = '/var/local/www/db/moode-sqlite3.db'
MPD_ADDR = ('127.0.0.1', 6600)
RENDERER_FLAGS = ('btactive', 'aplactive', 'spotactive', 'qbzactive', 'solactive', 'slactive', 'paactive', 'rbactive')
SEND_FECMD = '/var/www/util/send-fecmd.php'
# watch: re-read at least this often, in case an event is missed or the renderer has none for a change
WATCH_FALLBACK = 5

def dbus_props_all(service, path, interface):
	import dbus
	try:
		obj = dbus.SystemBus().get_object(service, path, introspect=False)
		return dbus.Interface(obj, DBUS_PROPS).GetAll(interface)
	except Exception:
		return {}

def dbus_set_prop(service, path, interface, name, value):
	import dbus
	# Introspected: Set needs the variant signature
	try:
		obj = dbus.SystemBus().get_object(service, path)
		dbus.Interface(obj, DBUS_PROPS).Set(interface, name, value)
		return True
	except Exception:
		return False

def dbus_call(service, path, interface, method, *args):
	import dbus
	try:
		obj = dbus.SystemBus().get_object(service, path)
		getattr(dbus.Interface(obj, interface), method)(*args)
		return True
	except Exception:
		return False

def dbus_find(service, interface, root='/'):
	import dbus
	try:
		obj = dbus.SystemBus().get_object(service, root, introspect=False)
		managed = dbus.Interface(obj, DBUS_OBJMGR).GetManagedObjects()
	except Exception:
		return None
	for path, interfaces in managed.items():
		if interface in interfaces:
			return str(path)
	return None

def http_request(url, body=None, method='POST', timeout=5):
	import urllib.request
	req = urllib.request.Request(url, data=json.dumps(body).encode() if body is not None else (b'' if method == 'POST' else None), method=method)
	if body is not None:
		req.add_header('Content-Type', 'application/json')
	try:
		with urllib.request.urlopen(req, timeout=timeout) as resp:
			raw = resp.read().decode('utf-8', 'replace').strip()
		return json.loads(raw) if raw else {}
	except Exception:
		return None

def clamp(level):
	return max(0, min(100, level))

def follow(cmd, on_line, publish, on_start=None, fallback=WATCH_FALLBACK):
	# Run an event stream command, call on_line per line, publish() at start and when it stays quiet (fallback seconds,
	# None = events only). Restarted when it ends
	signal.signal(signal.SIGTERM, lambda signum, frame: sys.exit(0))
	while True:
		if on_start is not None:
			on_start()
		publish()
		proc = subprocess.Popen(cmd, stdout=subprocess.PIPE, stderr=subprocess.DEVNULL, bufsize=0)
		# Raw reads: a buffered readline() would hold the rest of a multi-line event out of select()'s sight
		fd = proc.stdout.fileno()
		pending = b''
		try:
			while True:
				if not select.select([fd], [], [], fallback)[0]:
					publish()
					continue
				chunk = os.read(fd, 65536)
				if not chunk:
					break
				*lines, pending = (pending + chunk).split(b'\n')
				for line in lines:
					on_line(line.decode(errors='replace'))
		finally:
			proc.terminate()
			proc.wait()
		time.sleep(1)

def dbus_follow(services, keys, publish):
	# Publish on a PropertiesChanged signal carrying one of keys, and every WATCH_FALLBACK seconds
	import dbus
	from gi.repository import GLib
	def changed(interface, props, invalidated):
		if any(key in props for key in keys):
			publish()
	for service in services:
		dbus.SystemBus().add_signal_receiver(changed, signal_name='PropertiesChanged', dbus_interface=DBUS_PROPS, bus_name=service)
	GLib.timeout_add_seconds(WATCH_FALLBACK, lambda: publish() or True)
	publish()
	GLib.MainLoop().run()

def sql(query, args=()):
	import sqlite3
	try:
		db = sqlite3.connect(SQLDB, timeout=5)
		try:
			with db:
				return db.execute(query, args).fetchall()
		finally:
			db.close()
	except sqlite3.Error:
		return None

def mpd_volume():
	try:
		with socket.create_connection(MPD_ADDR, timeout=2) as sock, sock.makefile('rwb') as fh:
			fh.readline()
			fh.write(b'status\n')
			fh.flush()
			for line in fh:
				if line.startswith(b'volume: '):
					level = int(line[8:])
					return level if level >= 0 else None
				if line.startswith(b'OK') or line.startswith(b'ACK'):
					return None
	except (OSError, ValueError):
		return None

def alsa_volume(card, mixer):
	# Mapped volume, the scale vol.sh sets
	try:
		out = subprocess.run(['amixer', '-M', '-c', str(card), 'sget', str(mixer)], capture_output=True, text=True, timeout=5).stdout
	except Exception:
		return None
	match = re.search(r'\[(\d+)%\]', out)
	return int(match.group(1)) if match else None

def write_json(path, data):
	# Replaced in one step: a reader never sees a partial file
	tmp = path + '.tmp'
	with open(tmp, 'w') as fh:
		fh.write(json.dumps(data))
	os.chmod(tmp, 0o644)
	os.replace(tmp, path)

class Renderer:
	"""volume_state() returns (level 0-100, muted) or None"""
	can_mute = True
	meta_file = None

	def volume_state(self):
		return None

	def can_transport(self):
		return False

	def play_state(self):
		"""play | pause | stop, or None"""
		return None

	def metadata(self):
		return None

	def watch(self, publish):
		# Renderers without events are re-read
		while True:
			publish()
			time.sleep(WATCH_FALLBACK)

	def state(self, level=None, muted=None):
		vol = self.volume_state()
		if vol is not None and level is not None:
			vol = (level, vol[1])
		if vol is not None and muted is not None:
			vol = (vol[0], muted)
		return {
			'volume': None if vol is None else str(vol[0]),
			'muted': 'yes' if vol is not None and vol[1] else 'no',
			'can_volume': vol is not None,
			'can_mute': vol is not None and self.can_mute,
			'can_transport': self.can_transport(),
			'state': self.play_state()
		}

# Qobuz Connect (pibuz HTTP API, 0.0-1.0)
class Qobuz(Renderer):
	API = 'http://127.0.0.1:8182'

	def request(self, path, body=None, method='POST'):
		return http_request(self.API + path, body, method)

	def volume_state(self):
		# now-playing reports the pre-mute level while muted, as vol.sh does
		self.status = self.request('/api/now-playing', method='GET')
		playback = (self.status or {}).get('playback') or {}
		if playback.get('volume') is None:
			return None
		return int(round(playback['volume'] * 100)), bool(playback.get('muted'))

	def can_transport(self):
		# Read by volume_state(), called first in state()
		return self.status is not None

	def play_state(self):
		if self.status is None:
			return None
		return 'play' if ((self.status.get('playback') or {}).get('is_playing')) else 'pause'

	def watch(self, publish):
		# pibuz event stream: read now-playing again on a volume or play state change
		def on_line(line):
			if line.startswith('data:') and ('"VolumeChanged"' in line or '"PlaybackStateChanged"' in line):
				publish()
		follow(['curl', '-sN', self.API + '/api/events'], on_line, publish)

	def set(self, level):
		self.request('/api/playback/volume', {'volume': clamp(level) / 100.0})

	def step(self, amount):
		self.request('/api/playback/volume', {'delta': amount / 100.0})

	def mute(self):
		self.request('/api/playback/volume', {'mute': 'toggle'})

	def transport(self, verb):
		# pibuz stop ends the Qobuz Connect session, pause instead
		if verb == 'stop':
			verb = 'pause'
		result = self.request('/api/playback/' + verb) or {}
		if verb == 'toggle':
			return {'paused': 'pause', 'playing': 'play', 'loading': 'play'}.get(result.get('state'))

# Bluetooth: BlueALSA mixer (uint16, one byte per channel, bit 7 = mute, level 0-127), BlueZ AVRCP transport
class Bluetooth(Renderer):
	BLUEZ = 'org.bluez'
	BLUEZ_PLAYER = 'org.bluez.MediaPlayer1'
	BLUEALSA = 'org.bluealsa'
	BLUEALSA_PCM = 'org.bluealsa.PCM1'
	MUTE_BIT = 0x80
	LEVEL_MAX = 0x7F
	VERBS = {'play': 'Play', 'pause': 'Pause', 'stop': 'Stop', 'next': 'Next', 'previous': 'Previous'}

	def __init__(self):
		self.pcm = dbus_find(self.BLUEALSA, self.BLUEALSA_PCM, '/org/bluealsa')
		self.player = dbus_find(self.BLUEZ, self.BLUEZ_PLAYER)

	def raw_volume(self):
		raw = dbus_props_all(self.BLUEALSA, self.pcm, self.BLUEALSA_PCM).get('Volume') if self.pcm else None
		if raw is None:
			return None
		left = (int(raw) >> 8) & 0xFF
		return left & self.LEVEL_MAX, bool(left & self.MUTE_BIT)

	def write_volume(self, level, muted):
		import dbus
		byte = (self.MUTE_BIT if muted else 0) | max(0, min(self.LEVEL_MAX, level))
		dbus_set_prop(self.BLUEALSA, self.pcm, self.BLUEALSA_PCM, 'Volume', dbus.UInt16((byte << 8) | byte))

	def volume_state(self):
		raw = self.raw_volume()
		if raw is None:
			return None
		return int(round(raw[0] * 100.0 / self.LEVEL_MAX)), raw[1]

	def can_transport(self):
		return self.player is not None

	def play_state(self):
		if self.player is None:
			return None
		status = str(dbus_props_all(self.BLUEZ, self.player, self.BLUEZ_PLAYER).get('Status') or '')
		return {'paused': 'pause', 'stopped': 'stop'}.get(status, 'play' if status else None)

	def watch(self, publish):
		def read():
			# The PCM appears once the A2DP stream is set up
			if self.pcm is None:
				self.pcm = dbus_find(self.BLUEALSA, self.BLUEALSA_PCM, '/org/bluealsa')
			if self.player is None:
				self.player = dbus_find(self.BLUEZ, self.BLUEZ_PLAYER)
			publish()
		dbus_follow((self.BLUEALSA, self.BLUEZ), ('Volume', 'Status'), read)

	def set(self, level):
		raw = self.raw_volume()
		if raw is not None:
			self.write_volume(int(round(clamp(level) * self.LEVEL_MAX / 100.0)), raw[1])

	def step(self, amount):
		raw = self.raw_volume()
		if raw is not None:
			self.write_volume(raw[0] + int(round(amount * self.LEVEL_MAX / 100.0)), raw[1])

	def mute(self):
		raw = self.raw_volume()
		if raw is not None:
			self.write_volume(raw[0], not raw[1])

	def transport(self, verb):
		if self.player is None:
			return
		if verb == 'toggle':
			# AVRCP has no toggle
			status = str(dbus_props_all(self.BLUEZ, self.player, self.BLUEZ_PLAYER).get('Status') or '')
			verb = 'pause' if status == 'playing' else 'play'
			return verb if dbus_call(self.BLUEZ, self.player, self.BLUEZ_PLAYER, self.VERBS[verb]) else None
		dbus_call(self.BLUEZ, self.player, self.BLUEZ_PLAYER, self.VERBS[verb])

# AirPlay: shairport-sync, volume set and read with MPRIS (0.0-1.0), no mute
class AirPlay(Renderer):
	MPRIS_NAME = 'org.mpris.MediaPlayer2.ShairportSync'
	MPRIS_PATH = '/org/mpris/MediaPlayer2'
	MPRIS_PLAYER = 'org.mpris.MediaPlayer2.Player'
	SPS_NAME = 'org.gnome.ShairportSync'
	SPS_PATH = '/org/gnome/ShairportSync'
	# MPRIS Stop ends the AirPlay session, pause instead
	VERBS = {'toggle': 'PlayPause', 'play': 'Play', 'pause': 'Pause', 'stop': 'Pause', 'next': 'Next', 'previous': 'Previous'}
	can_mute = False

	def active(self):
		return bool(dbus_props_all(self.SPS_NAME, self.SPS_PATH, self.SPS_NAME).get('Active'))

	def volume_state(self):
		vol = dbus_props_all(self.MPRIS_NAME, self.MPRIS_PATH, self.MPRIS_PLAYER).get('Volume') if self.active() else None
		if vol is None:
			return None
		return clamp(round(float(vol) * 100)), False

	def can_transport(self):
		return self.active()

	def play_state(self):
		# Playing is also reported while a sender pauses (measured with OwnTone): only trust the other two
		status = str(dbus_props_all(self.MPRIS_NAME, self.MPRIS_PATH, self.MPRIS_PLAYER).get('PlaybackStatus') or '')
		return {'Paused': 'pause', 'Stopped': 'stop'}.get(status)

	def watch(self, publish):
		dbus_follow((self.SPS_NAME, self.MPRIS_NAME), ('Volume', 'Active', 'PlaybackStatus'), publish)

	def set(self, level):
		import dbus
		dbus_call(self.MPRIS_NAME, self.MPRIS_PATH, self.MPRIS_PLAYER, 'SetVolume', dbus.Double(clamp(level) / 100.0))
		# The sender confirms the new level about 1 s later
		return clamp(level)

	def step(self, amount):
		vol = self.volume_state()
		if vol is not None:
			return self.set(vol[0] + amount)

	def transport(self, verb):
		dbus_call(self.MPRIS_NAME, self.MPRIS_PATH, self.MPRIS_PLAYER, self.VERBS[verb])

# Squeezelite: no local interface, driven through the LMS server it is connected to (JSON-RPC, mute = negative volume)
class Squeezelite(Renderer):
	SLIMPROTO_PORT = 3483
	HTTP_PORT = 9000
	CLI_PORT = 9090
	VERBS = {'toggle': ['pause'], 'play': ['pause', '0'], 'pause': ['pause', '1'], 'stop': ['stop'], 'next': ['playlist', 'index', '+1'], 'previous': ['playlist', 'index', '-1']}
	# Track tags for the metadata, read with the volume in the same request
	STATUS_TAGS = 'tags:algdKroTI'
	CODECS = {'flc': 'FLAC', 'alc': 'ALAC', 'ops': 'Opus', 'aif': 'AIFF', 'mp3': 'MP3', 'aac': 'AAC',
		'ogg': 'Ogg', 'wav': 'WAV', 'wma': 'WMA', 'pcm': 'PCM', 'dsf': 'DSD', 'dff': 'DSD'}
	PLACEHOLDERS = ('No Artist', 'No Album', 'No Genre')
	meta_file = '/var/local/www/slmeta.json'

	def __init__(self):
		self.status = {}
		self.resolve()

	def resolve(self):
		self.host = None
		self.player = None
		found = self.endpoint()
		if found is not None:
			self.host, local_ip = found
			result = self.request(['players', 0, 99]) or {}
			for row in result.get('players_loop') or []:
				if str(row.get('ip', '')).split(':')[0] == local_ip:
					self.player = str(row.get('playerid'))
					break

	@staticmethod
	def hex_ipv4(text):
		packed = int(text, 16)
		return '%d.%d.%d.%d' % (packed & 0xFF, (packed >> 8) & 0xFF, (packed >> 16) & 0xFF, (packed >> 24) & 0xFF)

	def endpoint(self):
		# (server, local) addresses of squeezelite's established slimproto connection
		try:
			with open('/proc/net/tcp') as fh:
				rows = fh.readlines()[1:]
		except OSError:
			return None
		for row in rows:
			fields = row.split()
			if len(fields) < 4 or fields[3] != '01':
				continue
			try:
				remote_ip, remote_port = fields[2].split(':')
				if int(remote_port, 16) == self.SLIMPROTO_PORT:
					return self.hex_ipv4(remote_ip), self.hex_ipv4(fields[1].split(':')[0])
			except ValueError:
				continue
		return None

	def request(self, command, player='-'):
		if self.host is None:
			return None
		result = http_request('http://%s:%d/jsonrpc.js' % (self.host, self.HTTP_PORT),
			{'id': 1, 'method': 'slim.request', 'params': [player, command]}, timeout=2)
		return None if result is None else result.get('result')

	def volume_state(self):
		status = (self.request(['status', '-', 1, self.STATUS_TAGS], self.player) if self.player else None) or {}
		self.status = status
		if 'mixer volume' not in status:
			return None
		try:
			level = int(status['mixer volume'])
		except (TypeError, ValueError):
			return None
		return min(100, abs(level)), level < 0

	def can_transport(self):
		return self.player is not None

	def play_state(self):
		# Read by volume_state(), called first in state()
		return self.status.get('mode') if self.status.get('mode') in ('play', 'pause', 'stop') else None

	def metadata(self):
		# Read by volume_state(), called first in state(). A stream carries its tags in remoteMeta
		entry = (self.status.get('playlist_loop') or [{}])[0]
		track = dict(entry, **{k: v for k, v in (self.status.get('remoteMeta') or {}).items() if v})
		if not track:
			return None
		def text(key):
			value = str(track.get(key, '')).strip()
			return '' if value in self.PLACEHOLDERS else value
		raw_type = text('type')
		codec = self.CODECS.get(raw_type.lower(), raw_type)
		try:
			sformat = '%s %d/%g kHz' % (codec, int(track['samplesize']), int(track['samplerate']) / 1000.0)
		except (KeyError, TypeError, ValueError):
			sformat = codec
		cover = text('artwork_url')
		if cover and not cover.startswith(('http://', 'https://')):
			cover = 'http://%s:%d/%s' % (self.host, self.HTTP_PORT, cover.lstrip('/'))
		try:
			duration = str(round(float(track.get('duration') or 0)))
		except (TypeError, ValueError):
			duration = '0'
		return {'title': text('title'), 'artist': text('artist'), 'album': text('album'), 'genre': text('genre'),
			'duration': duration, 'cover_url': cover, 'sformat': sformat, 'oformat': ''}

	def watch(self, publish):
		# LMS CLI notifications for this player, re-read when quiet or after a reconnect
		while True:
			if self.player is None:
				# Squeezelite reconnects to its server on its own, possibly another one
				self.resolve()
			publish()
			if self.player is None:
				time.sleep(WATCH_FALLBACK)
				continue
			try:
				with socket.create_connection((self.host, self.CLI_PORT), timeout=5) as sock:
					sock.sendall(b'subscribe mixer,play,pause,stop,playlist,client\n')
					while True:
						if not select.select([sock], [], [], WATCH_FALLBACK)[0]:
							publish()
							continue
						if not sock.recv(4096):
							break
						publish()
			except OSError:
				pass
			self.player = None
			time.sleep(1)

	def mixer(self, *args):
		if self.player:
			self.request(['mixer'] + list(args), self.player)

	def set(self, level):
		self.mixer('volume', clamp(level))

	def step(self, amount):
		self.mixer('volume', '%+d' % amount)

	def mute(self):
		# LMS applies muting after it answers, so report the toggled state
		vol = self.volume_state()
		self.mixer('muting', 'toggle')
		return None if vol is None else not vol[1]

	def transport(self, verb):
		if self.player:
			self.request(self.VERBS[verb], self.player)

# Spotify Soloist: soloist ctl, volume 0-100, no mute
class Soloist(Renderer):
	CTL = ['/usr/local/bin/soloist', 'ctl', '-D', '/var/local/www/soloist_data']
	# No stop in soloist ctl, pause is the nearest
	VERBS = {'play': ('play', 'play'), 'pause': ('pause', 'pause'), 'stop': ('pause', 'pause'), 'next': ('next', 'skip_next'), 'previous': ('prev', 'skip_prev')}
	can_mute = False

	def __init__(self):
		self.trace = None

	def ctl(self, *args):
		try:
			result = subprocess.run(self.CTL + list(args), capture_output=True, text=True, timeout=5)
		except Exception:
			return None
		return result.stdout if result.returncode == 0 else None

	def read(self):
		# now reports the last session while inactive, is_active tells them apart
		if self.trace is not None:
			now = self.trace
		else:
			try:
				now = json.loads(self.ctl('now', '--json') or '{}')
			except ValueError:
				now = {}
		self.now = now if now.get('is_active') is True else None
		return self.now

	def watch(self, publish):
		# State read once, then kept from the event stream (volume_changed...) instead of a ctl call per read
		try:
			self.trace = json.loads(self.ctl('now', '--json') or '{}')
		except ValueError:
			self.trace = {}
		def on_line(line):
			# '<epoch_ms> <json>'
			try:
				event = json.loads(line.split(' ', 1)[1])
			except (IndexError, ValueError):
				return
			if event.get('type') == 'position_sync':
				return
			self.trace.update({k: event[k] for k in ('is_active', 'volume', 'status', 'available_actions') if k in event})
			publish()
		follow(self.CTL + ['trace'], on_line, publish)

	def volume_state(self):
		if self.read() is None or self.now.get('volume') is None:
			return None
		return int(self.now['volume']), False

	def can_transport(self):
		# Read by volume_state(), called first in state()
		return self.now is not None

	def play_state(self):
		if self.now is None:
			return None
		return {'playing': 'play', 'buffering': 'play', 'paused': 'pause', 'idle': 'stop'}.get(self.now.get('status'))

	def set(self, level):
		if self.read() is not None and self.ctl('volume', str(clamp(level))) is not None:
			return clamp(level)

	def step(self, amount):
		vol = self.volume_state()
		if vol is not None:
			return self.set(vol[0] + amount)

	def transport(self, verb):
		if self.read() is None:
			return
		if verb == 'toggle':
			verb = 'pause' if self.now.get('status') == 'playing' else 'play'
			return verb if self.ctl(verb) is not None else None
		command, action = self.VERBS[verb]
		if action in (self.now.get('available_actions') or {}):
			self.ctl(command)

# MPD and Input sources: the knob (cfg_system volknob) follows the volume where it lives,
# MPD for software and CamillaDSP volume, the DAC for hardware volume. The volume itself is set by vol.sh
class Mpd(Renderer):
	def __init__(self):
		self.last = None

	def can_transport(self):
		return True

	def restart(self):
		# The volume MPD restores when it starts is not a change
		self.last = None

	def volume_state(self):
		rows = sql("SELECT param, value FROM cfg_system WHERE param IN ('volknob', 'volmute', 'mpdmixer', 'cardnum', 'amixname', 'slsvc', '" +
			"', '".join(RENDERER_FLAGS) + "')")
		cfg = dict(rows or [])
		if 'volknob' not in cfg or cfg.get('mpdmixer') == 'none':
			return None
		knob, muted, mixer = int(cfg['volknob']), cfg.get('volmute') == '1', cfg.get('mpdmixer')
		level = alsa_volume(cfg.get('cardnum'), cfg.get('amixname')) if mixer == 'hardware' else mpd_volume()
		last, self.last = self.last, None if level is None else (level, knob, muted, mixer)
		# Only a change of the volume alone: not vol.sh (it updates the knob first), a volume type change, an MPD restart
		# or a renderer session. The Squeezelite service sets the DAC to its maximum when it starts, before any session
		if (last is None or level is None or level == last[0] or (knob, muted, mixer) != last[1:] or
			any(cfg.get(flag) == '1' for flag in RENDERER_FLAGS) or cfg.get('slsvc') == '1' or
			(level == knob and not muted) or (muted and level == 0)):
			return knob, muted
		sql("UPDATE cfg_system SET value=? WHERE param='volknob'", (str(level),))
		sql("UPDATE cfg_system SET value='0' WHERE param='volmute'")
		self.last = (level, level, False, mixer)
		return level, False

	def watch(self, publish):
		# MPD mixer events only: an MPD client can only change the volume through MPD
		def on_line(line):
			if line.strip() == 'mixer':
				publish()
		follow(['mpc', 'idleloop', 'mixer'], on_line, publish, self.restart, None)

RENDERERS = {'qobuz': Qobuz, 'bluetooth': Bluetooth, 'airplay': AirPlay, 'squeezelite': Squeezelite, 'soloist': Soloist, 'mpd': Mpd}
TRANSPORT = ('toggle', 'play', 'pause', 'stop', 'previous', 'next')

def serve(name, renderer, lock):
	# Commands from the REST API, run here instead of in a new process per call. The watched renderer's instance is
	# reused, another renderer (the source just changed) gets a new one
	import grp
	try:
		if os.path.exists(SOCKET):
			os.unlink(SOCKET)
		server = socket.socket(socket.AF_UNIX, socket.SOCK_STREAM)
		server.bind(SOCKET)
		os.chown(SOCKET, 0, grp.getgrnam('www-data').gr_gid)
		os.chmod(SOCKET, 0o660)
		server.listen(8)
	except (OSError, KeyError):
		return
	while True:
		conn, _ = server.accept()
		with conn:
			try:
				conn.settimeout(1)
				args = conn.makefile('rb').readline(256).decode(errors='replace').split()
				with lock:
					state = run(args, renderer if args[:1] == [name] else None)
			except Exception as e:
				state = {'error': str(e)}
			try:
				conn.sendall(json.dumps(state).encode() + b'\n')
			except OSError:
				pass

def watch(name):
	import threading
	if name != 'mpd':
		# Before the first bus connection, so D-Bus signals reach the GLib main loop
		import dbus.mainloop.glib
		dbus.mainloop.glib.DBusGMainLoop(set_as_default=True)
	renderer = RENDERERS[name]()
	# publish() and the commands share the renderer
	lock = threading.Lock()
	last = {'state': None, 'meta': None}
	def publish():
		with lock:
			state = renderer.state()
			state['source'] = name
			if state != last['state']:
				write_json(RENDVOL_FILE, state)
				last['state'] = state
				if name != 'mpd':
					subprocess.Popen([SEND_FECMD, 'update_rendvol'], stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL)
			meta = renderer.metadata()
			if renderer.meta_file and meta is not None and meta != last['meta']:
				write_json(renderer.meta_file, meta)
				last['meta'] = meta
	threading.Thread(target=serve, args=(name, renderer, lock), daemon=True).start()
	renderer.watch(publish)
	return 0

def run(args, renderer=None):
	# args: <renderer> <command> [N]. Returns the renderer's volume state, or {'error': ...}
	if len(args) < 2 or args[0] not in RENDERERS:
		return {'error': 'Usage: source_ctl.py <renderer> get|set N|up N|dn N|mute|toggle|play|pause|stop|previous|next|watch'}
	command = args[1]
	if args[0] == 'mpd' and command != 'get':
		return {'error': 'Usage: source_ctl.py mpd get|watch'}
	amount = None
	if command in ('set', 'up', 'dn'):
		if len(args) < 3 or not args[2].isdigit():
			return {'error': 'N must only contain digits 0-9'}
		amount = int(args[2])
	elif command != 'get' and command != 'mute' and command not in TRANSPORT:
		return {'error': 'Invalid command ' + command}

	if renderer is None:
		renderer = RENDERERS[args[0]]()
	level = None
	muted = None
	played = None
	if command == 'set':
		level = renderer.set(amount)
	elif command in ('up', 'dn'):
		level = renderer.step(amount if command == 'up' else -amount)
	elif command == 'mute' and renderer.can_mute:
		muted = renderer.mute()
	elif command in TRANSPORT:
		played = renderer.transport(command)

	state = renderer.state(level, muted)
	if command in TRANSPORT:
		# The command's result: play | pause where the renderer reports it on toggle, else the command
		state['state'] = played or command
	return state

def main(argv):
	if len(argv) == 3 and argv[1] in RENDERERS and argv[2] == 'watch':
		return watch(argv[1])
	state = run(argv[1:])
	print(json.dumps(state))
	return 1 if 'error' in state else 0

if __name__ == '__main__':
	sys.exit(main(sys.argv))
