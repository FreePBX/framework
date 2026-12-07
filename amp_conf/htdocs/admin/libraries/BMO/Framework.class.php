<?php
/**
 * This is the FreePBX Big Module Object.
 *
 * Framework built-in BMO Class.
 *
 * License for all code of this FreePBX module can be found in the license file inside the module directory
 * Copyright 2006-2014 Schmooze Com Inc.
 */
namespace FreePBX;

#[\AllowDynamicProperties]
class Framework extends FreePBX_Helpers implements BMO {

	private static $sysUpdate = false;
	private static $monitoringObj = false;

	public function __construct($freepbx = null) {
		$this->freepbx = $freepbx;
	}
	/** BMO Required Interfaces */
	public function install() {
		$this->hardenDefaultOoh323();
	}

	/**
	 * FREEI-3153: default chan_ooh323 listens on 0.0.0.0:1720.
	 * Disable it and bind localhost when ooh323.conf is still the packaged sample.
	 * Customized H.323 configs are left alone.
	 */
	public function hardenDefaultOoh323() {
		$etc = $this->freepbx->Config->get('ASTETCDIR') ?: '/etc/asterisk';
		$ooh = rtrim($etc, '/') . '/ooh323.conf';
		$defaultHashes = array(
			'759af29fad58da2d1ab6030551defa674426f34c29641e749eede75cd3ff7ea1',
		);

		$isDefault = !file_exists($ooh);
		if (!$isDefault) {
			$isDefault = in_array(hash_file('sha256', $ooh), $defaultHashes, true);
		}
		if (!$isDefault) {
			return false;
		}

		if (file_exists($ooh)) {
			$contents = file_get_contents($ooh);
			$updated = preg_replace('/^bindaddr\s*=\s*0\.0\.0\.0\s*$/m', 'bindaddr=127.0.0.1', $contents, 1);
			if ($updated !== null && $updated !== $contents) {
				$stat = stat($ooh);
				file_put_contents($ooh, $updated);
				if ($stat && function_exists('posix_geteuid') && posix_geteuid() === 0) {
					@chown($ooh, $stat['uid']);
					@chgrp($ooh, $stat['gid']);
				}
			}
		}

		$this->freepbx->ModulesConf()->noload('chan_ooh323.so');
		if (function_exists('out')) {
			out(_("Restricted default H.323 (chan_ooh323) to localhost / noload"));
		}
		return true;
	}

	/**
	 * FREEI-3153: framework 17.0.35 and core 17.0.19 apply on the next Asterisk start.
	 * Keep a dashboard warning until this Asterisk process is newer than both installs.
	 */
	public function syncAsteriskRestartWarning() {
		$nt = $this->freepbx->Notifications;
		$id = 'AST_RESTART';
		$modules = $this->freepbx->Modules;
		$framework = $modules->getInfo('framework');
		$core = $modules->getInfo('core');
		$frameworkVersion = $framework['framework']['version'] ?? '';
		$coreVersion = $core['core']['version'] ?? '';
		$needsRestart = ($frameworkVersion !== '' && $coreVersion !== '' && version_compare($frameworkVersion, '17.0.35', '>=') && version_compare($coreVersion, '17.0.19', '>='));

		if ($needsRestart) {
			$webroot = rtrim((string) $this->freepbx->Config->get('AMPWEBROOT'), '/');
			$installedAt = 0;
			foreach ([$webroot.'/admin/modules/framework/module.xml', $webroot.'/admin/modules/core/module.xml'] as $moduleFile) {
				if (is_file($moduleFile)) {
					$installedAt = max($installedAt, (int) filemtime($moduleFile));
				}
			}
			$startedAt = $this->asteriskStartedAt();
			if ($startedAt !== null && $installedAt > 0 && $startedAt >= $installedAt) {
				$needsRestart = false;
			}
		}

		if (!$needsRestart) {
			if ($nt->exists('framework', $id)) {
				$nt->delete('framework', $id);
			}
			return;
		}
		$displayText = _('Security release (CVSS 9.8), restart required');
		$extendedText = _('Framework 17.0.35 and Core 17.0.19 are a security release (CVSS 9.8). Restart Asterisk for this release to take effect. From the Linux CLI, run fwconsole restart.');
		$sth = $this->freepbx->Database->prepare('SELECT level, display_text, extended_text FROM notifications WHERE module = :module AND id = :id');
		$sth->execute([':module' => 'framework', ':id' => $id]);
		$existing = $sth->fetch(\PDO::FETCH_ASSOC);
		if ($existing && (int) $existing['level'] === \FreePBX\Notifications::TYPE_SECURITY && $existing['display_text'] === $displayText && $existing['extended_text'] === $extendedText) {
			return;
		}
		$nt->add_security('framework', $id, $displayText, $extendedText, '', false, false);
	}

	/**
	 * Unix time when the running Asterisk process started, or null if it is not running.
	 */
	private function asteriskStartedAt() {
		$pidList = trim((string) @shell_exec('/usr/bin/pidof asterisk'));
		if ($pidList === '') {
			return null;
		}
		$pid = (int) explode(' ', $pidList)[0];
		$stat = @file_get_contents('/proc/'.$pid.'/stat');
		$uptime = @file_get_contents('/proc/uptime');
		if ($stat === false || $uptime === false || !preg_match('/\)\s+(.*)$/', $stat, $match)) {
			return null;
		}
		$fields = preg_split('/\s+/', trim($match[1]));
		if (!isset($fields[19])) {
			return null;
		}
		$uptimeSeconds = (float) $uptime;
		$startedAgo = $uptimeSeconds - ((int) $fields[19] / 100);
		return time() - (int) $startedAgo;
	}
	public function uninstall() {
	}
	public function backup() {
	}
	public function restore($backup) {
	}
	public function runTests($db) {
		return true;
	}
	public function doConfigPageInit() {
	}

	public function ajaxRequest($req, &$setting) {
		switch ($req) {
			case 'authping':
			case 'scheduler':
			case 'sysupdate':
			case 'reload':
			case 'navbarToogle':
			case 'check-and-set-language':
			return true;
		}
		return false;
	}
	
	/**
	 * setSystemObj
	 *
	 * @param  mixed $obj
	 * @return void
	 */
	public function setSystemObj($obj){
		self::$sysUpdate = $obj;
	}
	
	/**
	 * getSystemObj
	 *
	 * @return void
	 */
	public function getSystemObj() {
		if(!self::$sysUpdate){
			 self::$sysUpdate = new \FreePBX\Builtin\SystemUpdates(true);
		}
		return self::$sysUpdate;
	}
	
	public function ajaxHandler() {
		switch ($_REQUEST['command']) {
		case 'authping':
			return 'authpong';
		case 'scheduler':
			$s = new Builtin\UpdateManager();
			return $s->ajax($_REQUEST);
		case 'sysupdate':
			$s = new Builtin\SystemUpdates();
			return $s->ajax($_REQUEST);
		case 'reload':
			return $this->doReload();
		case 'check-and-set-language':
			$lang = $_REQUEST['lang'] ?? '';
			return $this->setCheckLanguage($lang);
		case 'navbarToogle':
			$current = $this->getConfig("navbarToogle");
			if($current == false || $current == 'false' ){
				$this->setConfig("navbarToogle", "no");
			}
			if(empty($current)){
				$this->setConfig("navbarToogle", "no");
				$current = $this->getConfig("navbarToogle");
			}
			if(!empty($_REQUEST["click"]) && $_REQUEST["click"] == true){
				switch($current){
					case "yes":
						$this->setConfig("navbarToogle", "no");
						$current = "no";
						break;
					case "no":
						$this->setConfig("navbarToogle", "yes");
						$current = "yes";
						break;
				}
			}			
			return $current;

		}
		return false;
	}

	public function setCheckLanguage($lang) {
		$output = [];
		exec('locale -a', $output);
		$baseLocales = array_map(fn($locale) => explode('.', $locale)[0], $output);
		$languageExist= in_array($lang, $baseLocales);
		if(!$languageExist) {
			if (!preg_match('/^[a-z]{2}_[A-Z]{2}$/', $lang)) {
				return [
					'success' => false,
					'languageExist' => false
				];
			} 
			if (is_dir("/var/spool/asterisk/incron")) {
				if (file_exists("/var/spool/asterisk/incron/framework.update-language")) {
					unlink("/var/spool/asterisk/incron/framework.update-language");
				}
				$params='.'.$lang;
				touch("/var/spool/asterisk/incron/framework.update-language{$params}");
				sleep(5);
			} else {
				dbug('Incron not configured, unable to manage system updates');
			}
		}
		return [
			'success' => true,
			'languageExist' => $languageExist
		];
	}

	public function doReload($passthru=false) {
		$AMPSBIN = $this->freepbx->Config->get('AMPSBIN');
		if(!file_exists($AMPSBIN.'/fwconsole')) {
			$out = fpbx_which('fwconsole');
			if(empty($out)) {
				return [
					'status' => false,
					'message' => sprintf(_("Unable to find fwconsole at %s, Consider updating 'sbin Dir' to the location of fwconsole"),$AMPSBIN),
					'code' => 127,
					'raw' => []
				];
			}
			$this->freepbx->Config->update('AMPSBIN',dirname($out));
			$AMPSBIN = dirname($out);

		}
		if(!is_executable($AMPSBIN.'/fwconsole')) {
			return [
				'status' => false,
				'message' => sprintf(_("fwconsole is not executable at %s"),$AMPSBIN),
				'code' => 127,
				'raw' => []
			];
		}
		$process = \freepbx_get_process_obj($AMPSBIN . '/fwconsole reload --json');
		$process->setTimeout(1800);
		$process->run();
		$output = $process->getOutput();
		$code = $process->getExitCode();

		preg_match_all("/^({.*})$/m", $output, $array);
		$output = !empty($array[1][0]) ? json_decode($array[1][0],true) : array("error" => _('Unknown Error. Please Run: fwconsole reload --verbose '));

		if($code !== 0 || isset($output['error'])) {
			return [
				'status' => false,
				'message' => isset($output['error']) ? $output['error'] : _('Unknown Error. Please Run: fwconsole reload --verbose '),
				'code' => $code,
				'raw' => $output
			];
		}

		return [
			'status' => true,
			'message' => _('Successfully reloaded'),
			'code' => $code,
			'raw' => $output
		];
	}

	/**
	 * Update AMI credentials in manager.conf
	 *
	 * @author Philippe Lindheimer
	 * @pram mixed $user false means don't change
	 * @pram mixed $pass password false means don't change
	 * @pram mixed $writetimeout false means don't change
	 * @returns boolean
	 *
	 * allows FreePBX to update the manager credentials primarily used by Advanced Settings and Backup and Restore.
	 */
	function amiUpdate($user=false, $pass=false, $writetimeout = false) {
		$ASTETCDIR = $this->freepbx->Config->get('ASTETCDIR');
		$conf_file = $ASTETCDIR . '/manager.conf';
		$ret = $ret2 = $ret3 = 0;
		$output = array();

		if(strpos($ASTETCDIR,"..") === false && !file_exists($conf_file)) {
			return;
		}

		if ($user === true) {
			$AMPMGRUSER = $this->freepbx->Config->get('AMPMGRUSER');
			$sed_arg = escapeshellarg('s/\s*\[general\].*$/TEMPCONTEXT/;s/\[.*\]/\[' . $AMPMGRUSER . '\]/;s/^TEMPCONTEXT$/\[general\]/');
			exec("sed -i.bak $sed_arg $conf_file", $output, $ret);
			if ($ret) {
				$this->freepbx->Logger->log(FPBX_LOG_ERROR,sprintf(_("Failed changing AMI user to [%s], internal failure details follow:"),$AMPMGRUSER));
				foreach ($output as $line) {
					$this->freepbx->Logger->log(FPBX_LOG_ERROR,sprintf(_("AMI failure details:"),$line));
				}
			}
		}

		unset($output);
		if ($pass === true) {
			$AMPMGRPASS = $this->freepbx->Config->get('AMPMGRPASS');
			$sed_arg = escapeshellarg('s/secret\s*=.*$/secret = ' . $AMPMGRPASS . '/');
			exec("sed -i.bak $sed_arg $conf_file", $output2, $ret2);
			if ($ret2) {
				$this->freepbx->Logger->log(FPBX_LOG_ERROR,sprintf(_("Failed changing AMI password to [%s], internal failure details follow:"), $AMPMGRPASS));
				foreach ($output2 as $line) {
					$this->freepbx->Logger->log(FPBX_LOG_ERROR,sprintf(_("AMI failure details:"),$line));
				}
			}

			// We've changed the password, let's update the notification
			//
			if ($AMPMGRPASS === 'amp111') {
				if (!$this->freepbx->Notifications->exists('core', 'AMPMGRPASS')) {
					$this->freepbx->Notifications->add_warning('core', 'AMPMGRPASS', _("Default Asterisk Manager Password Used"), _("You are using the default Asterisk Manager password that is widely known, you should set a secure password"));
				}
			} else {
				$this->freepbx->Notifications->delete('core', 'AMPMGRPASS');
			}
		}

		//attempt to set writetimeout
		unset($output);
		if ($writetimeout === true) {
			$ASTMGRWRITETIMEOUT = $this->freepbx->Config->get('ASTMGRWRITETIMEOUT');
			$sed_arg = escapeshellarg('s/writetimeout\s*=.*$/writetimeout = ' . $ASTMGRWRITETIMEOUT . '/');
			exec("sed -i.bak $sed_arg $conf_file", $output3, $ret3);
			if ($ret3) {
				$this->freepbx->Logger->log(FPBX_LOG_ERROR,sprintf(_("Failed changing AMI writetimout to [%s], internal failure details follow:"),$ASTMGRWRITETIMEOUT));
				foreach ($output3 as $line) {
					$this->freepbx->Logger->log(FPBX_LOG_ERROR,sprintf(_("AMI failure details:"),$line));
				}
			}
		}
		if ($ret || $ret2 || $ret3) {
			dbug("aborting early because previous errors");
			return false;
		}
		if ($this->freepbx->astman && $this->freepbx->astman->connected()) {
			$ast_ret = $this->freepbx->astman->Command('module reload manager');
		} else {
			unset($output);
			dbug("no astman connection so trying to force through linux command line");
			exec(fpbx_which('asterisk') . " -rx 'module reload manager'", $output, $ret2);
			if ($ret2) {
				$this->freepbx->Logger->log(FPBX_LOG_ERROR,_("Failed to reload AMI, manual reload will be necessary, try: [asterisk -rx 'module reload manager']"));
			}
		}
		if ($this->freepbx->astman && $this->freepbx->astman->connected()) {
			$this->freepbx->astman->disconnect();
		}
		global $bootstrap_settings;

		if (!$this->freepbx->astman || !$res = $this->freepbx->astman->connect($this->freepbx->Config->get('ASTMANAGERHOST') . ":" . $this->freepbx->Config->get('ASTMANAGERPORT'), $this->freepbx->Config->get('AMPMGRUSER') , $this->freepbx->Config->get('AMPMGRPASS'), $bootstrap_settings['astman_events'])) {
			// couldn't connect at all
			$this->freepbx->Logger->log(FPBX_LOG_CRITICAL,"Connection attmempt to AMI failed");
			return false;
		} else {
			global $astman;
			$astman = $this->freepbx->astman;
		}
		return true;
	}
	
	/**
	 * getMonitoringObj
	 *
	 * @return void
	 */
	public function getMonitoringObj() {
		if (!self::$monitoringObj) {
			self::$monitoringObj  = $this->freepbx->Monitoring();
		}
		return self::$monitoringObj;
	}
			
	/**
	 * setMonitoringObj
	 *
	 * @param  mixed $obj
	 * @return void
	 */
	public function setMonitoringObj($obj){
		return self::$monitoringObj = $obj; 
	}
	
	/**
	 * checkBackUpAndRestoreProgressStatus
	 *
	 * @return void
	 */
	public function checkBackUpAndRestoreProgressStatus() {
		
		$ret = exec("ps aux | grep backup", $outcome, $status);
		if(file_exists('/var/run/asterisk/restore_running.lock') || strpos(implode(",", $outcome), 'php /usr/sbin/fwconsole backup') !== false) {
			return false;
		}
		return true;
	}

	/**
	 * getInstalledModulesList
	 *
	 * @return array
	 */
	public function getInstalledModulesList()
	{
		$output=null;
		$result=null;
		exec('fwconsole ma list --format=json', $output, $result);
		return ['result' => $result, 'output' => $output];
	}
}
