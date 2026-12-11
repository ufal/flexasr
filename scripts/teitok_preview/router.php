<?php
// Preview of the flexasr TEITOK module: TEITOK's own functions are loaded from a checkout (TT_ROOT, else ~/flexitools/git/TEITOK) and the editor reads
// and saves through ttxmlcore, as it does in TEITOK; settings and login are stand-ins (no login: everyone is an admin), so permissions and
// project settings are not tested here (use a real TEITOK project). Started by scripts/teitok_preview.py.
error_reporting(E_ALL & ~E_WARNING & ~E_NOTICE & ~E_DEPRECATED);
$proj = getenv('FA_PREVIEW_PROJ');
$reqpath = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
if ( $reqpath !== '/' && $reqpath !== '/index.php' && is_file($proj . $reqpath) ) return false;      // Audio/, Scripts/ as plain files
$settings = array('spokenedit' => array('lowconf' => '0.7'), 'flexasr' => array_filter(array(
	'bin' => getenv('FA_BIN'), 'models_dir' => getenv('FA_MODELS_DIR'),
	'language' => getenv('FA_LANGUAGE'), 'restricted' => getenv('FA_RESTRICTED'))));
// TEITOK's own functions, when a checkout is found (TT_ROOT, else ~/flexitools/git/TEITOK). Without one, stand-ins for the few things
// the flexasr page needs. The editor reads and saves through ttxmlcore (common/Sources of the checkout, else the development checkout).
$tt = getenv('TT_ROOT') ?: (getenv('HOME') . '/flexitools/git/TEITOK');
$xmlfolder = "xmlfiles"; $backupfolder = "backups";
$ttroot = $tt;
if ( is_file("$tt/common/Sources/functions.php") ) { require("$tt/common/Sources/functions.php"); }
else {
function getset($path, $default = '') {
		global $settings; $v = $settings;
		foreach ( explode('/', $path) as $k ) { if ( !is_array($v) || !isset($v[$k]) ) return $default; $v = $v[$k]; }
		return ($v === '' || $v === null) ? $default : $v;
	}
	function getjsurl($n) { return "Scripts/$n.js"; }
	function check_login($t = 'user') { }
	function fatal($m) { print "<p style='color: #b00;'>$m</p>"; exit(1); }
}
$action = $_GET['action'] ?? 'flexasr'; $act = $_GET['act'] ?? '';
$username = 'preview@example.org'; $user = array('permissions' => 'admin', 'fullname' => 'Preview User'); $maintext = '';
chdir(getenv('FA_PREVIEW_PROJ'));
include(__DIR__.'/../../teitok_modules/'.($action == 'spoken-edit' ? 'spoken-edit' : 'flexasr').'.php');
$maintext = preg_replace('/\{%([^}]*)\}/', '$1', $maintext);      // TEITOK translates {%text}; here: the English text
print "<!doctype html><meta charset=utf-8><title>flexasr preview</title>
<body style='font-family: sans-serif; margin: 1.5em;'><p style='color: #777; font-size: smaller;'>
preview without TEITOK (no login) &middot; project: ".htmlspecialchars(getenv('FA_PREVIEW_PROJ'))."</p>".$maintext;
