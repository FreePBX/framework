<?php
if (!defined('FREEPBX_IS_AUTH')) { die('No direct script access allowed'); }

if (version_compare(PHP_VERSION, '7.4', '<')) {
	out(sprintf(_("FreePBX Requires PHP Version 7.4 or Higher, you have: %s"),PHP_VERSION));
	return false;
}
if(\FreePBX::Modules()->checkStatus("sysadmin")) {
	touch("/var/spool/asterisk/incron/framework.logrotate");
}
$output = exec("node --version"); //v0.10.29
$output = str_replace("v","",trim($output ?? ' '));
if(empty($output)) {
	out("NodeJS 8 or higher is not installed. This is now a requirement");
	return false;
}
if(version_compare($output,'8.0.0',"<")) {
	out(sprintf(_("NodeJS version is: %s requirement is %s or higher"),$output,'8.0.0'));
	return false;
}

$engine_info = engine_getinfo();
$astversion = $engine_info['version'];
if (version_compare($astversion, "18", "lt") || version_compare($astversion, "25", "ge")) {
	out(sprintf(_("<error>Error!</error>")));
	out(sprintf(_("<error>Unsupported Version of %s </error>"), $astversion));
	out(sprintf(_("<error>Supported Asterisk versions: 18, 19, 20, 21, 22, 23, 24</error>")));
	exit(1);
}
out(sprintf(_("Determined Asterisk version to be: %s"), $astversion));


// HELPER FUNCTIONS:

function framework_print_errors($src, $dst, $errors) {
	out("error copying files:");
	out(sprintf(_("'cp -rf' from src: '%s' to dst: '%s'...details follow"), $src, $dst));
	freepbx_log(FPBX_LOG_ERROR, sprintf(_("framework couldn't copy file to %s"),$dst));
	foreach ($errors as $error) {
		out("$error");
		freepbx_log(FPBX_LOG_ERROR, _("cp error output: $error"));
	}
}

function framework_repo_key_gpg_binary() {
	$locations = array("/usr/bin/gpg", "/usr/bin/gpg2", "/usr/local/bin/gpg", "/usr/local/bin/gpg2");
	foreach ($locations as $loc) {
		if (!file_exists($loc) || filetype($loc) !== "file") {
			continue;
		}
		return $loc;
	}

	throw new \Exception(_("Could not find gpg command!"));
}

function framework_repo_key_expiry_from_file($gpgBinary, $path) {
	$result = [
		'valid' => false,
		'expires_in_days' => 0,
		'expiry_date' => '',
		'key_id' => '',
	];

	$output = [];
	$returnVar = 0;
	// For details of the --with-colons format : https://github.com/gpg/gnupg/blob/master/doc/DETAILS
	// In our case, we need field 7 (timestamp of the expiration date) and 5 (keyid) of the first line
	exec($gpgBinary . ' --with-colons --show-keys ' . escapeshellarg($path) . ' 2>/dev/null', $output, $returnVar);
	if ($returnVar !== 0 || empty($output)) {
		return $result;
	}

	$expiryTs = null;
	$gpg_fields = explode( ':', $output[0] );
	if ( count($gpg_fields) < 17 ) {
		return $result;
	}
	$expiryTs = (int) $gpg_fields[6];
	$result['key_id'] = $gpg_fields[4];

	if ( $expiryTs === 0 ) {
		return $result;
	} else {
		// To keep the same behavior as before
		$result['key_id'] = '';
	}

	$expiryDate = date( 'Y-m-d', $expiryTs );
	$result['valid'] = true;
	$result['expiry_date'] = $expiryDate;
	$result['expires_in_days'] = (int) floor(($expiryTs - time()) / 86400);
	return $result;
}

function framework_check_repo_key_expiry($gpgBinary) {
	$result = [
		'applicable' => false,
		'needs_update' => false,
		'expires_in_days' => 0,
		'expiry_date' => '',
		'key_id' => '',
	];

	$aptDir = dirname(FRAMEWORK_REPO_GPG_KEY_PATH);
	if (!is_dir($aptDir)) {
		return $result;
	}

	$result['applicable'] = true;
	if (!file_exists(FRAMEWORK_REPO_GPG_KEY_PATH)) {
		$result['needs_update'] = true;
		return $result;
	}

	$direct = framework_repo_key_expiry_from_file($gpgBinary, FRAMEWORK_REPO_GPG_KEY_PATH);
	if ($direct['valid']) {
		$result['expiry_date'] = $direct['expiry_date'];
		$result['expires_in_days'] = $direct['expires_in_days'];
		$result['key_id'] = $direct['key_id'];
		$result['needs_update'] = ($result['expires_in_days'] < FRAMEWORK_REPO_GPG_KEY_EXPIRY_UPDATE_DAYS);
		return $result;
	}

	$result['needs_update'] = true;
	return $result;
}

function framework_update_repo_key($gpgBinary) {
	if (!file_exists('/etc/apt/trusted.gpg.d')) {
		return [
			'success' => false,
			'message' => _('APT trusted key directory does not exist. This system may not use APT.'),
		];
	}

	$response = \FreePBX::Curl()->get(FRAMEWORK_REPO_GPG_KEY_URL);
	if (empty($response) || $response->status_code !== 200 || empty($response->body)) {
		return [
			'success' => false,
			'message' => _('Failed to download GPG key.'),
		];
	}

	$tmpKey = tempnam(sys_get_temp_dir(), 'fpbx-gpg-');
	$tmpGpg = tempnam(sys_get_temp_dir(), 'fpbx-gpg-');
	if ($tmpKey === false || $tmpGpg === false) {
		return [
			'success' => false,
			'message' => _('Unable to create temporary files for GPG update.'),
		];
	}

	$success = false;
	$message = '';
	try {
		if (file_put_contents($tmpKey, $response->body) === false || !filesize($tmpKey)) {
			$message = _('Failed to write downloaded GPG key.');
		} else {
			$output = [];
			$exitCode = 0;
			exec($gpgBinary . ' --dearmor --yes -o ' . escapeshellarg($tmpGpg) . ' ' . escapeshellarg($tmpKey) . ' 2>/dev/null', $output, $exitCode);
			if ($exitCode !== 0 || !filesize($tmpGpg)) {
				$message = sprintf(_('Failed to dearmor GPG key. Exit code: %s'), $exitCode);
			} elseif (!@rename($tmpGpg, FRAMEWORK_REPO_GPG_KEY_PATH)) {
				if (@copy($tmpGpg, FRAMEWORK_REPO_GPG_KEY_PATH)) {
					@unlink($tmpGpg);
				} else {
					$message = _('Failed to install GPG key.');
				}
			}

			if (empty($message)) {
				@chmod(FRAMEWORK_REPO_GPG_KEY_PATH, 0644);
				$success = true;
				$message = _('GPG key updated successfully.');
			}
		}
	} finally {
		if (is_file($tmpKey)) {
			@unlink($tmpKey);
		}
		if (is_file($tmpGpg)) {
			@unlink($tmpGpg);
		}
	}

	return [
		'success' => $success,
		'message' => $message,
	];
}

function framework_check_and_update_repo_key($autoUpdate = false, $outputCallback = null) {
	$result = [
		'checked' => true,
		'applicable' => false,
		'needed_update' => false,
		'updated' => false,
		'success' => false,
		'message' => '',
	];

	$gpgBinary = framework_repo_key_gpg_binary();
	$gpgStatus = framework_check_repo_key_expiry($gpgBinary);
	$result['applicable'] = $gpgStatus['applicable'];

	if (!$gpgStatus['applicable']) {
		return $result;
	}

	if (!$gpgStatus['needs_update']) {
		$result['success'] = true;
		return $result;
	}

	$result['needed_update'] = true;
	if ($autoUpdate) {
		$result['updated'] = true;
		$updateResult = framework_update_repo_key($gpgBinary);
		$result['success'] = $updateResult['success'];
		$result['message'] = $updateResult['message'];
	}

	return $result;
}

global $amp_conf;

// default php will check local path, or should we add that in?
//include "libfreepbx.install.php";

$debug = false;
$dryrun = false;

/** verison_compare that works with freePBX version numbers
 *  included here because there are some older versions of functions.inc.php that do not have
 *  it included as it was added during 2.3.0beta1
 */
if (!function_exists('version_compare_freepbx')) {
	function version_compare_freepbx($version1, $version2, $op = null) {
		$version1 = str_replace("rc","RC", strtolower($version1));
		$version2 = str_replace("rc","RC", strtolower($version2));
		if (!is_null($op)) {
			return version_compare($version1, $version2, $op);
		} else {
			return version_compare($version1, $version2);
		}
	}
}

if (!defined('FRAMEWORK_REPO_GPG_KEY_URL')) {
	define('FRAMEWORK_REPO_GPG_KEY_URL', 'http://deb.freepbx.org/gpg/aptly-pubkey.asc');
}
if (!defined('FRAMEWORK_REPO_GPG_KEY_PATH')) {
	define('FRAMEWORK_REPO_GPG_KEY_PATH', '/etc/apt/trusted.gpg.d/freepbx.gpg');
}
if (!defined('FRAMEWORK_REPO_GPG_KEY_EXPIRY_UPDATE_DAYS')) {
	define('FRAMEWORK_REPO_GPG_KEY_EXPIRY_UPDATE_DAYS', 30);
}

/* This is here to catch some errors in an 11->12 upgrade, specifically
 * with dashboard changes. These used to be part of dashboard, but have
 * been moved to framework. As dashboard was never REMOVED, the symlinks
 * were never removed either. We'll just sneak them in now.
 */
$wr = $amp_conf['AMPWEBROOT'];
$files = glob($wr."/*");
foreach($files as $file) {
	$name = basename($file);
	if($name == "r1z") {
		unlink($file);
	}
	if(preg_match("/[0-9a-f]{32}\.php/i",$name)) {
		unlink($file);
	}
}


if (is_link("$wr/admin/images/notify_critical.png")) {
	unlink("$wr/admin/images/notify_critical.png");
}
if (is_link("$wr/admin/images/notify_security.png")) {
	unlink("$wr/admin/images/notify_security.png");
}

$cleanups = array("$wr/admin/xml.php", "$wr/.xml.php", "$wr/admin/libraries/pest/index.php",
	"$wr/restapps/.-", "$wr/restapps/.htaccess", "/var/lib/asterisk/images/...");

foreach ($cleanups as $f) {
	if (file_exists($f)) {
		// If we can't unlink the file, we want it to throw an error here
		$ret = @unlink($f);
		if (!$ret) {
			throw new \Exception("Known bad file '$f' found, unable to remove. Critical security error.");
		}
	}
}

// Known bad contents of extensions_custom.conf
$knownbad = array (
	"4fa57266a3fc2d63ae83ca793b53c5d686b67780b0b5c74ee25b498555a04320" => "thanku-outcall",
);

$ecc = @file_get_contents("/etc/asterisk/extensions_custom.conf");
$ecchash = hash("sha256", $ecc);
if (isset($knownbad[$ecchash])) {
	date_default_timezone_set("UTC");
	$ecc = "# Known bad file found (".$knownbad[$ecchash]." - $ecchash)\n# Removed automatically by framework ".date("Y-m-d H:i:s")." UTC\n";
	file_put_contents("/etc/asterisk/extensions_custom.conf", $ecc);
	out("WARNING: Known bad extensions_custom.conf automatically replaced (contained ".$knownbad[$ecchash].")");
}

// Prune any invalid files in assets or images
if (is_dir("$wr/admin/assets")) {
	$obj = new RecursiveIteratorIterator(
		new RecursiveDirectoryIterator("$wr/admin/assets", FilesystemIterator::SKIP_DOTS),
		RecursiveIteratorIterator::SELF_FIRST
	);
	foreach ($obj as $name => $o) {
		// There shouldn't be any php files in this diretory
		if (preg_match('/php$/', $name)) {
			unlink($name);
		}
	}
	unset($obj);
}

if (is_dir("$wr/admin/images")) {
	$obj = new RecursiveIteratorIterator(
		new RecursiveDirectoryIterator("$wr/admin/images", FilesystemIterator::SKIP_DOTS),
		RecursiveIteratorIterator::SELF_FIRST
	);
	foreach ($obj as $name => $o) {
		// There shouldn't be any php files in this diretory
		if (preg_match('/php$/', $name)) {
			unlink($name);
		}
	}
	unset($obj);
}

// Remove any bogus files in views, too
if (is_dir("$wr/admin/views")) {
	$obj = new RecursiveIteratorIterator(
		new RecursiveDirectoryIterator("$wr/admin/views", FilesystemIterator::SKIP_DOTS),
		RecursiveIteratorIterator::SELF_FIRST
	);
	foreach ($obj as $name => $o) {
		// There shouldn't be any php files in this diretory
		if (preg_match('/\/(index|config|ajax).php$/', $name)) {
			unlink($name);
		}
	}
	unset($obj);
}

if (function_exists("sql")) {
	$result = sql("SELECT * FROM freepbx_settings WHERE `keyword` = 'AUTHTYPE'",'getRow',DB_FETCHMODE_ASSOC);
	if (isset($result['hidden']) && $result['hidden'] == 0) {
		sql("UPDATE freepbx_settings SET `hidden` = 1 WHERE `keyword` = 'AUTHTYPE'");
	}
}

if ($amp_conf['AUTHTYPE'] == 'webserver' || $amp_conf['AUTHTYPE'] == 'none') {
	$kv = \FreePBX::Framework()->getConfig('AUTH_NOTIFICATION_HIDDEN');
	if (!\FreePBX::Notifications()->exists('framework', 'WEBSERVER_AUTH') && empty($kv)) {
		\FreePBX::Notifications()->add_error('framework', 'WEBSERVER_AUTH', _("Security Notice: Authentication Update Recommended"), _("Your system is using ".$amp_conf['AUTHTYPE']." authentication for the Authorization Type (Advanced Settings) option, which may offer reduced security compared to the default method.\n\nTo revert to the default authentication, run:\n\nfwconsole setting AUTHTYPE usermanager\n\nIf this configuration is intentional, you may continue using it.\n\nFor more details, see <a href=\"https://github.com/FreePBX/security-reporting/security/advisories?state=published\" target=\"_blank\">GHSA-9jvh-mv6x-w698</a>."), '', false, true);
		\FreePBX::Framework()->setConfig('AUTH_NOTIFICATION_HIDDEN', 1);
	}
}
/*
 * Framework install script
 */

$base_source = dirname(__FILE__) . "/amp_conf";
$htdocs_source = $base_source . "/htdocs/.";
$bin_source = $base_source . "/bin/*";
$agibin_source = $base_source . "/agi-bin/*";

if (!file_exists(dirname($htdocs_source))) {
	out(sprintf(_("No directory %s, install script not needed"),dirname($htdocs_source)));
	return true;
}

// These are required by libfreepbx.install.php library for upgrade routines
//
define("UPGRADE_DIR", dirname(__FILE__)."/upgrades/");
define("MODULE_DIR",  $amp_conf['AMPWEBROOT'].'/modules/');

$htdocs_dest = $amp_conf['AMPWEBROOT'];
$bin_dest    = isset($amp_conf['AMPBIN']) ? $amp_conf['AMPBIN'] : '/var/lib/asterisk/bin';
$agibin_dest = isset($amp_conf['ASTAGIDIR']) ? $amp_conf['ASTAGIDIR']:'/var/lib/asterisk/agi-bin';

$msg = _("installing files to %s..");

$out = array();
outn(sprintf($msg, $htdocs_dest));
exec("cp -rf $htdocs_source $htdocs_dest 2>&1",$out,$ret);
if ($ret != 0) {
	framework_print_errors($htdocs_source, $htdocs_dest, $out);
	out(_("done, see errors below"));
} else {
	out(_("done"));
}


unset($out);
outn(sprintf($msg, $bin_dest));
exec("cp -rf $bin_source $bin_dest 2>&1",$out,$ret);
if ($ret != 0) {
	framework_print_errors($bin_source, $bin_dest, $out);
	out(_("done, see errors below"));
} else {
	exec("chmod +x $bin_dest/*");
	if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
		$f = $bin_dest . '/fwconsole';
		if (file_exists($f) && !is_link($f)) {
			@chown($f, 'root');
			@chgrp($f, 'root');
			@chmod($f, 0755);
		}
	}
	out(_("done"));
}

unset($out);
outn(sprintf($msg, $agibin_dest));
exec("cp -rf $agibin_source $agibin_dest 2>&1",$out,$ret);
if ($ret != 0) {
	framework_print_errors($agibin_source, $agibin_dest, $out);
	out(_("done, see errors below"));
} else {
	exec("chmod +x $agibin_dest/*");
	out(_("done"));
}

/*TODO: (Requirment for #4733)
	*
	* 1. Update publish.pl to grab a copy of amportal and put it somehwere.
	* 2. If we have access to do an md5sum on AMPSBIN/amportal do it and
	*    compare to the local copy.
	* 3. If the md5sum is different or we couldn't check, put amportal in AMPBIN
	* 4. If we decided they need a new one, then write out a message that they
	*    should run amportal to update it.
	*/

require_once(__DIR__.'/installlib/installer.class.php');
$installer = new \FreePBX\Install\Installer();
$installer->install_upgrades(getversion());
// We run this each time so that we can add settings if need be
// without requiring a major version bump
//
$installer->freepbx_settings_init(true);

// close default WAN-reachable H.323 on existing systems
if (method_exists(\FreePBX::Framework(), 'hardenDefaultOoh323')) {
	\FreePBX::Framework()->hardenDefaultOoh323();
}

// We now delete the files, this makes sure that if someone had an unprotected system where they have not enabled
// the .htaccess files or otherwise allowed direct access, that these files are not around to possibly cause problems
//
out(_("framework file install done, removing packages from module"));

$rem_files[] = $base_source;
$rem_files[] = dirname(__FILE__) . "/upgrades";
$rem_files[] = dirname(__FILE__) . "/start_asterisk";
$rem_files[] = dirname(__FILE__) . "/install";
$rem_files[] = dirname(__FILE__) . "/installlib";

foreach ($rem_files as $target) {
	unset($out);
	exec("rm -rf $target 2>&1",$out,$ret);
	if ($ret != 0) {
		out(sprintf(_("an error occured removing the packaged file/directory: %s"), $target));
	} else {
		out(sprintf(_("file/directory: %s removed successfully"), $target));
	}
}

//This seems like a really freaky race condition because we have previously called the out function
//But I digress, just reinclude the file
if (!$amp_conf['DISABLE_CSS_AUTOGEN'] && !function_exists('compress_framework_css')) {
	outn(_("Compressing Web Files"));
	if(!class_exists('compress')) {
		require_once($dirname . '/libraries/compress.class.php');
	}
	compress::web_files();
	out(_("Done"));
}

if (!$amp_conf['DISABLE_CSS_AUTOGEN'] && function_exists('compress_framework_css')) {
	outn(_("Compressing Framework CSS..."));
	compress_framework_css();
	out(_("Done"));
}

if(!file_exists(dirname(__FILE__).'/module.xml')) {
	out(_('Cant Find Framework XML'));
	return false;
}

//This is also run in moduleadmin class
//why? well because in developer mode this file doesnt exist, only the
//module.xml exists so we have to do it in multiple places. yaaaaay :-|
$fwxml = simplexml_load_file(dirname(__FILE__).'/module.xml');
//setversion to whatever is in framework.xml forever for here on out.
$fwver = (string)$fwxml->version;
if(!empty($fwver)) {
	outn(_("Setting Framework Version..."));
	$installer->set_version($fwver);
	if($installer->get_version() != $fwver) {
		out(_('Internal Error. Function install_getversion did not match the Framework version, even after it was suppose to be applied'));
		return false;
	} else {
		out(_("Done"));
	}
} else {
	out(_('Version from Framework was empty, cant continue'));
	return false;
}

//sbin is not set correctly starting in 2.9, this is a stop-gap till we fix the installer in 13
exec('export PATH=/usr/local/sbin:$PATH && which -a amportal',$output, $return_var);
$file = null;
foreach($output as $f) {
	if(!is_link($f)) {
		$file = $f;
		break;
	}
}
if(!empty($file)) {
	$sbin = dirname($file);
	if(is_dir($sbin) && ($amp_conf['AMPSBIN'] !== $sbin)) {
		$freepbx_conf =& freepbx_conf::create();
		out(sprintf(_("Setting sbin to the correct location of: %s"),$sbin));
		$freepbx_conf->set_conf_values(array("AMPSBIN" => $sbin), true,true);
	}
}

//need to invalidate module_xml at this point
if(function_exists("sql")) {
	outn(_("Running SQL cleanup..."));
	sql("DELETE FROM module_xml WHERE id = 'modules'");
	// Remove potential bogus accounts - 2016-09-08
	sql("DELETE FROM `ampusers` where `username` regexp 'Alex\d*'");
	// Remove potential bogus accounts - 2016-09-16
	sql("DELETE FROM `ampusers` where `username` = 'adm'");
	// Remove any attacks from cronmanager
	sql("DELETE FROM `cronmanager` WHERE `command` LIKE '%php%'");
	out(_("Done"));
}

if(method_exists(\FreePBX::create()->View,'getScripts')) {
	outn(_("Building Packaged Scripts..."));
	\FreePBX::View()->getScripts();
	out(_("Done"));
}

// Warn on the dashboard when PHP is older than the 8.2.35 security release.
$nt = \FreePBX::Notifications();
$nt->delete('framework', 'PHP_VERSION');
if (version_compare(PHP_VERSION, '8.2.35', '<')) {
	out(sprintf(_("Security Warning: PHP version %s is older than 8.2.35. A dashboard notification has been added."), PHP_VERSION));
	$displayText = _("Important Security Update: PHP Version");
	$extendedText = sprintf(_("Your system is currently running a PHP version <strong>older than 8.2.35</strong> (detected: %s). Recent PHP security vulnerabilities have been addressed in PHP <strong>8.2.35</strong>."), PHP_VERSION)."\n\n"
		._("To protect your system, we strongly recommend updating PHP to the latest available PHP 8.2 security release.")."\n\n"
		._("Please run the following commands from the CLI as <code>root</code>:")."\n\n"
		."<code>apt update</code>\n"
		."<code>apt upgrade</code>\n"
		."<code>systemctl restart apache2</code>\n\n"
		._("After the upgrade, verify your PHP version:")."\n\n"
		."<code>php -v</code>\n\n"
		._("Ensure that the installed PHP version is <strong>8.2.35 or later</strong>.")."\n\n"
		."<strong>"._("Note:")."</strong> "._("The update should be performed during a suitable maintenance window, as package upgrades may restart services depending on the packages being updated.");
	$nt->add_security('framework', 'PHP_VERSION', $displayText, $extendedText, '', false, true);
}

// Make sure our GPG keys are up to date
outn(_("Refreshing GPG Keys..."));
try {
	\FreePBX::GPG()->refreshKeys();
	out(_("Done"));
} catch (\Exception $e) {
	out(sprintf(_("Error updating GPG Keys: %s"), $e->getMessage()));
}

outn(_("Checking and updating Sangoma Debian Repository GPG Key..."));
framework_check_and_update_repo_key(true);
out(_("Done."));

try {
	$gpgBinary = framework_repo_key_gpg_binary();
	$gpgStatus = framework_check_repo_key_expiry($gpgBinary);
	$nt = \FreePBX::create()->Notifications;
	$nt->delete('framework', 'GPG_KEY_EXPIRY');
	if ($gpgStatus['applicable'] && $gpgStatus['needs_update']) {
		out(_("Sangoma Debian Repository GPG Key Update Failed"));
		$days = (int) $gpgStatus['expires_in_days'];
		$displayText =  $days < 0 ? _("Sangoma Debian Repository GPG Key Expired") : _("Sangoma Debian Repository GPG Key Expiring Soon");
		$extendedText = $days < 0
			? sprintf(_("The GPG key used to verify packages from deb.freepbx.org repository expired %d days ago (on %s). Repository updates will fail until the key is updated. Please update the key by running the command : \"fwconsole util updategpgkey\" from CLI."), abs($days), $gpgStatus['expiry_date'] ?: _("unknown"))
			: sprintf(_("The GPG key used to verify packages from deb.freepbx.org will expire in %d days on %s .To prevent repository authentication issues, please update the key by running the command:  \"fwconsole util updategpgkey\" from CLI."), $days, $gpgStatus['expiry_date'] ?: _("unknown"));
		$nt->add_error('framework', 'GPG_KEY_EXPIRY', $displayText, $extendedText, false, false, true);
	}
} catch (\Exception $e) {
	// Ignore notification updates if GPG isn't available.
}

