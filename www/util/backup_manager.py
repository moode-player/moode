#!/usr/bin/python3
#
# SPDX-License-Identifier: GPL-3.0-or-later
# Copyright 2014 The moOde audio player project / Tim Curtis
# Copyright 2021 @bitlab (@bitkeeper Git)
#
# Script for moOde backups
# Features:
# - Cmd help with --help
# - Backup with selection what to backup
# - Restore with selection what to backup
# - Info of a backup
# - Contains
#		moodecfg.ini
#		camillaDSP configs and IR files
#		playlists
#		saved searches
#		radio cover URL cache
#		radio stations
#		station logos
#

import argparse
import logging
import datetime
import fnmatch
import glob
import os
import shutil
import sqlite3
import subprocess
from zipfile import ZipFile
from station_manager import StationManager

class BackupManager(StationManager):
	VERSION = "2.5"

	CDSPCFG_BASE = '/usr/share/camilladsp/'
	MOODECFGINI_TMP = '/tmp/moodecfg.ini'

	OPT_CFG = 'config'
	OPT_CDSP = 'cdsp'
	OPT_PL ='playlists'
	OPT_SEARCHES ='searches'
	OPT_RADIOCOVERS = 'radiocovers'
	OPT_RS_MOODE ='r_moode'
	OPT_RS_OTHER = 'r_other'
	OPT_PLUGINS = 'plugins'

	MOODECFGINI_RESTORE_PATH = '/boot'
	CDSPCFG_RESTORE_BASE = '/usr/share'
	PLAYLIST_PATH = '/var/lib/mpd'
	PLAYLIST_COVERS_PATH = '/var/local/www/imagesw'
	SEARCHES_PATH = '/var/local/www'
	SEARCHES_PATTERN = 'libsearch_*.json'
	SEARCHES_RESTORE_BASE = '/var/local'
	PLUGINS_PATTERN = '*.deb'
	HEADBOX_BASE = '/usr/share/headbox'
	HEADBOX_FILES = {'headbox/peq.yml': '/var/lib/headbox/peq.yml',
		'headbox/state.yml': '/var/lib/headbox/state.yml',
		'headbox/sources.yml': '/etc/headbox/sources.yml'}

	result = subprocess.run(["sudo", "moodeutl", "-d", "-gv", "home_dir"], capture_output=True, text=True)
	HOME_DIR = result.stdout.strip()

	def __init__(self, db_file, backup_file):
		super().__init__(db_file, backup_file)

	# Archive entries in the layout do_backup writes: <prefix><file name>, or <prefix><sub dirs>/<file name> with subdirs
	def archive_names(self, backup, prefix, pattern = '*', subdirs = False):
		names = []
		for name in backup.namelist():
			file = name[len(prefix):]
			parts = file.split('/')
			if (name.startswith(prefix) and '' not in parts and '..' not in parts and (subdirs or len(parts) == 1) and
				fnmatch.fnmatch(parts[-1], pattern)):
				names.append(name)
		return names

	def cdsp_names(self, backup):
		return (self.archive_names(backup, 'camilladsp/configs/', subdirs = True) +
			self.archive_names(backup, 'camilladsp/coeffs/', subdirs = True))

	def do_backup(self, what, script_file, wlanpwd):

		scope = None
		if BackupManager.OPT_RS_OTHER in what and BackupManager.OPT_RS_MOODE in what:
			scope = 'all'
		elif BackupManager.OPT_RS_OTHER in what:
			scope = 'other'
		elif BackupManager.OPT_RS_MOODE in what:
			scope = 'moode'

		zipmode = 'w'
		if scope:
			# The stationmanager already creates a zipfile, so make the zipmode append
			self.do_export(scope, None)
			zipmode = 'a'

		if BackupManager.OPT_CFG in what:
			os.system('moodeutl -e ' + BackupManager.MOODECFGINI_TMP)

			if script_file and os.path.exists(script_file):
				with open(BackupManager.MOODECFGINI_TMP, 'a') as fp:
					fp.write('[Users]\n')
					fp.write('script = "' + os.path.join('/boot','script') + '"\n')
			if wlanpwd:
				os.system ('sed -i "s/wlanpwd = .*/wlanpwd = \\"{}\\"/g" {}'.format(wlanpwd, BackupManager.MOODECFGINI_TMP))

		with ZipFile(self.backup_file, zipmode) as backup:
			# Backup moodecfg.ini
			if BackupManager.OPT_CFG in what:
				if os.path.exists(BackupManager.MOODECFGINI_TMP):
					backup.write(BackupManager.MOODECFGINI_TMP, 'moodecfg.ini')
					os.remove(BackupManager.MOODECFGINI_TMP)
				if script_file and os.path.exists(script_file):
					print('Add script to backup')
					backup.write(script_file, 'script')
				if os.path.exists('/var/local/www/imagesw/bgimage.jpg'):
					backup.write('/var/local/www/imagesw/bgimage.jpg', 'bgimage.jpg')

			# Backup camilladsp configurations
			if BackupManager.OPT_CDSP in what:
				for folder in ['configs', 'coeffs']:
					if os.path.exists(os.path.join(BackupManager.CDSPCFG_BASE, folder)):
						print('Backup camilladsp ' + folder)
						for fpath, subdirs, files in os.walk(os.path.join(BackupManager.CDSPCFG_BASE, folder)):
							for name in files:
								file = os.path.join(fpath, name)
								backup.write(file, os.path.join('camilladsp', os.path.relpath(file, BackupManager.CDSPCFG_BASE)))
				for name, file in BackupManager.HEADBOX_FILES.items():
					if os.path.exists(file):
						print('Backup ' + file)
						backup.write(file, name)

			# Backup playlists
			if BackupManager.OPT_PL in what:
				if os.path.exists(BackupManager.PLAYLIST_PATH):
					print('Backup playlists')
					for fpath, subdirs, files in os.walk(os.path.join(BackupManager.PLAYLIST_PATH, 'playlists')):
						for name in files:
							backup.write(os.path.join(fpath, name), os.path.join('playlists', name))
					print('Backup playlist covers')
					for fpath, subdirs, files in os.walk(os.path.join(BackupManager.PLAYLIST_COVERS_PATH, 'playlist-covers')):
						for name in files:
							backup.write(os.path.join(fpath, name), os.path.join('playlist-covers', name))

			# Backup saved searches
			if BackupManager.OPT_SEARCHES in what:
				if os.path.exists(BackupManager.SEARCHES_PATH):
					print('Backup saved searches')
					for file in glob.glob(os.path.join(BackupManager.SEARCHES_PATH, BackupManager.SEARCHES_PATTERN)):
						backup.write(file, os.path.join('www', os.path.basename(file)))

			# Backup radio cover URL cache
			if BackupManager.OPT_RADIOCOVERS in what:
				print('Backup radio cover URL cache')
				os.system('moodeutl -q ".dump cfg_rcucache" > /tmp/cfg_rcucache.sql')
				backup.write('/tmp/cfg_rcucache.sql', 'cfg_rcucache.sql')
				os.system('rm /tmp/cfg_rcucache.sql')

			# Backup renderer plugins
			if BackupManager.OPT_PLUGINS in what:
				print('Backup renderer plugins')
				for file in glob.glob(os.path.join(BackupManager.HOME_DIR, BackupManager.PLUGINS_PATTERN)):
					backup.write(file, os.path.join('plugins', os.path.basename(file)))

	def do_restore(self, what):
		# Restore radio stations
		scope = None
		if BackupManager.OPT_RS_OTHER in what and BackupManager.OPT_RS_MOODE in what:
			scope = 'all'
		elif BackupManager.OPT_RS_OTHER in what:
			scope = 'other'
		elif BackupManager.OPT_RS_MOODE in what:
			scope = 'moode'

		if scope:
			self.do_import(scope, 'clear')

		with ZipFile(self.backup_file, 'r') as backup:
			# Restore moodecfg.ini
			if BackupManager.OPT_CFG in what:
				try:
					print('Restore config and prefs (moodecfg.ini). Requires a reboot afterwards.')
					backup.extract('moodecfg.ini', BackupManager.MOODECFGINI_RESTORE_PATH)
					if 'script' in backup.namelist():
						backup.extract('script', BackupManager.MOODECFGINI_RESTORE_PATH)
				except KeyError:
					print('Backup does not contain a moodecfg.ini file')

				if 'bgimage.jpg' in backup.namelist():
					print('Restore background image file (bgimage.jpg)')
					backup.extract('bgimage.jpg', '/var/local/www/imagesw')
					os.system('chmod a+r /var/local/www/imagesw/bgimage.jpg')

			# Restore CamillaDSP configs and IR files
			if BackupManager.OPT_CDSP in what:
				names = self.cdsp_names(backup)
				if len(names) > 0:
					print('Restore CamillaDSP configurations and IR files')
					backup.extractall (BackupManager.CDSPCFG_RESTORE_BASE, names)
				# Headbox settings, owned like the directory they are in (the Headbox service user for its state)
				names = [name for name in BackupManager.HEADBOX_FILES if name in backup.namelist()]
				if len(names) > 0 and os.path.exists(BackupManager.HEADBOX_BASE):
					print('Restore Headbox settings')
					for name in names:
						file = BackupManager.HEADBOX_FILES[name]
						os.makedirs(os.path.dirname(file), exist_ok = True)
						with backup.open(name) as src, open(file, 'wb') as dst:
							shutil.copyfileobj(src, dst)
						dirStat = os.stat(os.path.dirname(file))
						os.chown(file, dirStat.st_uid, dirStat.st_gid)
					os.system('systemctl try-restart headbox')

			# Restore playlists and covers
			if BackupManager.OPT_PL in what:
				#names = [ name  for name in backup.namelist() if 'playlists/' in name  and not 'Default Playlist.m3u' in name ]
				plNames = self.archive_names(backup, 'playlists/')
				if len(plNames) > 0:
					print('Restore playlists')
					backup.extractall (BackupManager.PLAYLIST_PATH, plNames)
				plCoverNames = self.archive_names(backup, 'playlist-covers/')
				if len(plCoverNames) > 0:
					print('Restore playlist covers')
					backup.extractall (BackupManager.PLAYLIST_COVERS_PATH, plCoverNames)

			# Restore saved searches
			if BackupManager.OPT_SEARCHES in what:
				searchNames = self.archive_names(backup, 'www/', BackupManager.SEARCHES_PATTERN)
				if len(searchNames) > 0:
					print('Restore saved searches')
					backup.extractall (BackupManager.SEARCHES_RESTORE_BASE, searchNames)

			# Restore radio cover URL cache
			if BackupManager.OPT_RADIOCOVERS in what:
				print('Restore radio cover URL cache')
				try:
					dump = backup.read('cfg_rcucache.sql').decode('utf-8', 'replace')
				except KeyError:
					dump = None
					print('Backup does not contain a cfg_rcucache.sql file')
				if dump is not None:
					cursor = self.conn.cursor()
					cursor.execute('DELETE FROM cfg_rcucache')
					for line in dump.splitlines():
						if line.startswith('INSERT INTO cfg_rcucache VALUES('):
							try:
								cursor.execute(line)
							except sqlite3.Error as e:
								print('Error on radio cover URL cache entry: {}'.format(e))
					self.conn.commit()

			# Restore renderer plugins
			if BackupManager.OPT_PLUGINS in what:
				searchNames = self.archive_names(backup, 'plugins/', BackupManager.PLUGINS_PATTERN)
				if len(searchNames) > 0:
					print('Restore renderer plugins')
					backup.extractall ('/tmp', searchNames)
					os.system('mv /tmp/plugins/*.deb "' +  BackupManager.HOME_DIR + '"')
					os.system('rmdir /tmp/plugins')
					for file in glob.glob(os.path.join(BackupManager.HOME_DIR, BackupManager.PLUGINS_PATTERN)):
						os.chmod(file, 0o755)

	def do_info(self):
		configPresent = False
		cdspPresent = False
		playlistsPresent = False
		searchesPresent = False
		radiocoversPresent = False
		rs_moode_present = False
		rs_other_present = False
		pluginsPresent = False

		if os.path.exists(self.backup_file):
			# Fake target db version
			self.db_ver = 7
			rsPresent = self.check_backup(0, False) == 0 # normal db or oldformat

			with ZipFile(self.backup_file, 'r') as backup:
				if rsPresent:
					data = self.get_stations_from_backup(backup)
					rs_moode_present = len(self.filter_stations(data['stations'], 'moode')) >= 1
					rs_other_present = len(self.filter_stations(data['stations'], 'other')) >= 1
				try:
					info=backup.getinfo('moodecfg.ini')
					configPresent = True
				except KeyError:
					pass

				names = self.cdsp_names(backup)
				cdspPresent = len( names) >= 1

				names = self.archive_names(backup, 'playlists/')
				playlistsPresent = len( names) >= 1

				names = self.archive_names(backup, 'www/', BackupManager.SEARCHES_PATTERN)
				searchesPresent = len( names) >= 1

				try:
					info=backup.getinfo('cfg_rcucache.sql')
					radiocoversPresent = True
				except KeyError:
					pass

				names = self.archive_names(backup, 'plugins/', BackupManager.PLUGINS_PATTERN)
				pluginsPresent = len( names) >= 1

		content = []
		if configPresent:
			print('config')
			content.append('config')
		if cdspPresent:
			print('cdsp')
			content.append('cdsp')
		if playlistsPresent:
			print('playlists')
			content.append('playlists')
		if searchesPresent:
			print('searches')
			content.append('searches')
		if radiocoversPresent:
			print('radiocovers')
			content.append('radiocovers')
		if rs_moode_present:
			print('r_moode')
			content.append('r_moode')
		if rs_other_present:
			print('r_other')
			content.append('r_other')
		if pluginsPresent:
			print('plugins')
			content.append('plugins')

		return content

def get_cmdline_arguments():
	epilog = 'Root privileges required for restore'
	parser = argparse.ArgumentParser(description = 'Manages system backup and restore', epilog = epilog)
	parser.add_argument('backupfile',  default = None,
		help = 'Path to the backup zip file')

	parser.add_argument('--version', action='version', version='%(prog)s {}'.format(BackupManager.VERSION))

	parser.add_argument('--what', dest = 'what', nargs="+",
		choices = ['config', 'cdsp', 'playlists', 'searches', 'radiocovers', 'r_moode', 'r_other', 'plugins'],
		default = None,
		help = 'Default for backup: config cdsp playlists searches radiocovers r_other plugins. Default for restore: Auto detect options.')

	group = parser.add_mutually_exclusive_group( required = True)
	group.add_argument('--backup', dest = 'do_backup', action = 'store_const',
		const = sum,
		help = 'Create backup zip file')
	group.add_argument('--restore', dest = 'do_restore', action = 'store_const',
		const = sum,
		help = 'Restore system from backup zip file')
	group.add_argument('--info', dest='do_info',  action = 'store_const',
		const=sum,
		help = "Show which options were used to create the backup")

	parser.add_argument('--db', default = '/var/local/www/db/moode-sqlite3.db',
		help = 'File name of the SQL database. Default: /var/local/www/db/moode-sqlite3.db')

	parser.add_argument('--script', dest = 'script', default = None,
		help = 'Add a script file to the backup which is executed during the restore of configs/prefs')

	parser.add_argument('--wlanpwd', dest = 'wlanpwd', default = None,
		help = 'When creating a backup, supply a password for WiFi access which is applied during the restore')

	args = parser.parse_args()
	return args

if __name__ == "__main__":
	#logging.basicConfig(filename='/tmp/py.log', level=logging.DEBUG)
	#logging.debug('Start')

	args = get_cmdline_arguments()

	mgnr = BackupManager (args.db, args.backupfile)

	if args.do_restore:
		if os.geteuid() != 0:
			print("Error: Root privileges are required for restore, run with sudo.")
			exit(10)
	if args.backupfile == None and (args.do_backup or args.do_restore):
		print("Error: No backup file specified. Required for backup or restore.")
		exit(11)

	what =  ['config', 'cdsp', 'playlists', 'searches', 'radiocovers', 'r_other']
	if args.what:
		what = args.what

	if args.do_restore and args.what == None:
		print('Backup content:')
		what = mgnr.do_info()
		print()

	check_result = 0
	if args.do_restore or args.do_backup:
		check_radio_backup = ('r_other' in what or 'r_moode' in what ) and args.do_restore
		check_result = mgnr.check_env(check_radio_backup, None, True)

	if check_result == 0:
		if args.do_backup:
			 mgnr.do_backup(what, args.script, args.wlanpwd)
		elif args.do_restore:
			 mgnr.do_restore(what)
		elif args.do_info:
			 mgnr.do_info()

	exit(check_result)
