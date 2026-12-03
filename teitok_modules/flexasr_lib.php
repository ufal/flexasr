<?php
// flexasr TEITOK module: helpers (settings, audio files, jobs, command line, results).
// Used by flexasr.php; defines functions only.

function fa_who($job) {
	// The person who started a task, by name (older tasks only have the login).
	return $job['name'] ?? ($job['user'] ?? '');
}

function fa_lower($s) { return function_exists('mb_strtolower') ? mb_strtolower($s, 'UTF-8') : strtolower($s); }
function fa_contains($hay, $needle) {
	return function_exists('mb_strpos') ? mb_strpos($hay, $needle, 0, 'UTF-8') !== false : strpos($hay, $needle) !== false;
}

function fa_h($s) { return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); }

// --- settings (settings.xml: <flexasr bin=".." home=".." models_dir=".." hf_home=".." admin="1" .../>) ---

function fa_bin() { return getset('flexasr/bin', 'flexasr'); }

function fa_env() {
	// Environment for the flexasr process (the web server user usually has no ~/.flexasr of its own).
	$env = array();
	foreach ( array('home' => 'FLEXASR_HOME', 'models_dir' => 'FLEXASR_MODELS', 'hf_home' => 'HF_HOME',
			'models_repo' => 'FLEXASR_MODELS_REPO') as $key => $var ) {
		$val = getset("flexasr/$key", '');
		if ( $val ) $env[] = $var.'='.escapeshellarg($val);
	};
	return $env ? implode(' ', $env).' ' : '';
}

function fa_cmd($args) {
	// One shell command from a binary and its arguments; every part is escaped.
	return fa_env().implode(' ', array_map('escapeshellarg', $args));
}

// --- audio ---

function fa_audio_folder() { return rtrim(getset('files/audio/folder', 'Audio'), '/'); }

function fa_audio_files() {
	$root = fa_audio_folder();
	$out = array();
	if ( !is_dir($root) ) return $out;
	$it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS));
	foreach ( $it as $f ) {
		if ( preg_match('/\.(wav|mp3|m4a|flac|ogg|opus|mp4|webm)$/i', $f->getFilename()) )
			$out[] = str_replace('\\', '/', $f->getPathname());
	};
	sort($out);
	return $out;
}

// --- which audio files already have a TEITOK file, and which are being processed ---

function fa_media_key($url) {
	// A media url as a path relative to the audio folder: "Audio/x.mp3", "./Audio/x.mp3", "x.mp3" and the
	// url-encoded form all give "x.mp3" (and sub/x.mp3 stays sub/x.mp3). Unicode-normalized, since files
	// uploaded from a Mac often have decomposed accents.
	$u = urldecode(trim((string)$url));
	$u = preg_replace('#^(\./)+#', '', $u);
	$folder = fa_audio_folder();
	if ( strpos($u, "$folder/") === 0 ) $u = substr($u, strlen($folder) + 1);
	if ( class_exists('Normalizer') ) $u = Normalizer::normalize($u, Normalizer::FORM_C) ?: $u;
	return $u;
}

function fa_media_keys($path) {
	// The media keys of one xmlfile: its <media url="..."> elements, read from the first 64 KB.
	$fh = @fopen($path, 'r');
	$head = $fh ? fread($fh, 65536) : '';
	if ( $fh ) fclose($fh);
	$keys = array();
	if ( preg_match_all('/<media\b[^>]*?\burl\s*=\s*(?:"([^"]*)"|\'([^\']*)\')/i', $head, $m, PREG_SET_ORDER) ) {
		foreach ( $m as $hit ) $keys[] = fa_media_key($hit[1] !== '' ? $hit[1] : ($hit[2] ?? ''));
	};
	return $keys;
}

// The scan of xmlfiles/ runs in steps (api=media), so a large corpus never blocks a page: the list of files and
// the position are kept in tmp/flexasr-jobs/media-scan.json, and the keys of each file (by modification time and
// size) in media-index.json, so a later scan only reads the files that are new or changed.
function fa_json_read($f) { return file_exists($f) ? (json_decode(file_get_contents($f), true) ?: array()) : array(); }
function fa_json_write($f, $data) {
	file_put_contents($f, json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), LOCK_EX);
}

function fa_media_scan($step, $budget = 1.5) {
	$statefile = fa_jobdir().'/media-scan.json';
	$cachefile = fa_jobdir().'/media-index.json';
	if ( $step == 'start' ) {
		$files = array();
		if ( is_dir('xmlfiles') ) {
			$it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator('xmlfiles', FilesystemIterator::SKIP_DOTS));
			foreach ( $it as $f ) {
				if ( strtolower($f->getExtension()) != 'xml' ) continue;
				$files[] = array(str_replace('\\', '/', $f->getPathname()), $f->getMTime().':'.$f->getSize());
			};
		};
		$state = array('files' => $files, 'pos' => 0);
		fa_json_write($statefile, $state);
		return array('done' => !$files, 'pos' => 0, 'total' => count($files));
	};
	$state = fa_json_read($statefile);
	if ( !$state ) return array('done' => true, 'pos' => 0, 'total' => 0);
	$cache = fa_json_read($cachefile);
	$t0 = microtime(true);
	$total = count($state['files']);
	$dirty = false;
	while ( $state['pos'] < $total && microtime(true) - $t0 < $budget ) {
		list($path, $sig) = $state['files'][$state['pos']++];
		if ( !isset($cache[$path]) || $cache[$path]['sig'] != $sig ) {
			$cache[$path] = array('sig' => $sig, 'keys' => fa_media_keys($path));
			$dirty = true;
		};
	};
	if ( $dirty ) fa_json_write($cachefile, $cache);
	fa_json_write($statefile, $state);
	$done = $state['pos'] >= $total;
	if ( $done ) fa_json_write(fa_jobdir().'/media-usage.json', fa_media_usage_build());     // what the pages read
	return array('done' => $done, 'pos' => $state['pos'], 'total' => $total);
}

function fa_media_usage_build() {
	// media key => ids of the xmlfiles that point at it (from the files of the last scan).
	$state = fa_json_read(fa_jobdir().'/media-scan.json');
	$cache = fa_json_read(fa_jobdir().'/media-index.json');
	$usage = array();
	foreach ( (array)$state['files'] as $f ) {
		$path = $f[0];
		if ( !isset($cache[$path]) ) continue;
		$id = preg_replace('#^xmlfiles/|\.xml$#i', '', $path);
		foreach ( $cache[$path]['keys'] as $k ) $usage[$k][] = $id;
	};
	return $usage;
}

function fa_audio_files_cached() {
	// The audio files of the corpus; the directory walk is remembered for a minute (a large folder is slow to walk).
	$f = fa_jobdir().'/audio-list.json';
	$c = fa_json_read($f);
	if ( $c && time() - $c['time'] < 60 ) return $c['files'];
	$files = fa_audio_files();
	fa_json_write($f, array('time' => time(), 'files' => $files));
	return $files;
}

function fa_audio_page($status, $q, $offset, $limit) {
	// One page of the audio files with a given status (todo | running | done | all), optionally matching a search
	// text, with the counts per status. Status: locked = running; found in the media of a TEITOK file = done; else
	// todo. Before the first scan of xmlfiles/ has finished ("checking") nothing counts as done.
	$usagefile = fa_jobdir().'/media-usage.json';
	$checking = !file_exists($usagefile);
	$usage = $checking ? array() : fa_json_read($usagefile);
	$bybase = array();
	foreach ( $usage as $key => $ids ) $bybase[basename($key)] = array_merge($bybase[basename($key)] ?? array(), $ids);
	$locked = fa_locked_audio();
	$jobs = array();
	foreach ( array_reverse(fa_jobs(500)) as $job ) $jobs[fa_media_key($job['audio'])] = fa_job_state($job);   // newest wins
	$q = fa_lower(trim((string)$q));
	$counts = array('todo' => 0, 'running' => 0, 'done' => 0);
	$items = array();
	$skipped = 0;
	$limit = max(1, min(500, (int)$limit));
	$offset = max(0, (int)$offset);
	$prefix = strlen(fa_audio_folder()) + 1;
	foreach ( fa_audio_files_cached() as $f ) {
		if ( $q !== '' && !fa_contains(fa_lower(substr($f, $prefix)), $q) ) continue;
		$key = fa_media_key($f);
		if ( isset($locked[$key]) ) { $st = 'running'; $j = $locked[$key]['status']; $x = array(); }
		else {
			$j = $jobs[$key] ?? '';
			if ( $j == 'queued' || $j == 'running' ) $j = 'stalled';      // not locked any more
			$x = $usage[$key] ?? ($bybase[basename($key)] ?? array());
			$st = $x ? 'done' : 'todo';
		};
		$counts[$st]++;
		if ( $status != 'all' && $st != $status ) continue;
		if ( $skipped++ < $offset || count($items) >= $limit ) continue;
		$items[] = array('p' => $f, 'j' => $j, 'x' => array_slice(array_values(array_unique($x)), 0, 5), 'xn' => count($x));
	};
	return array('folder' => fa_audio_folder(), 'checking' => $checking, 'counts' => $counts,
		'offset' => $offset, 'items' => $items);
}

function fa_audio_path($rel) {
	// A relative audio path, only if it really is inside the audio folder (no ../ tricks).
	$root = realpath(fa_audio_folder());
	$full = realpath($rel);
	if ( !$root || !$full || strpos($full, $root.DIRECTORY_SEPARATOR) !== 0 || !is_file($full) ) return false;
	return fa_audio_folder().substr($full, strlen($root));
}

function fa_file_id($name) {
	// A safe file id (no folders, no extension): letters, digits, _ . -
	$name = preg_replace('/\.[^.\/]+$/', '', basename($name));
	return trim(preg_replace('/[^A-Za-z0-9_.-]+/', '_', $name), '._');
}

// --- models (flexasr models --json, cached briefly) ---

function fa_models($lang, $mode, $allow) {
	$key = md5("$lang|$mode|$allow");
	$cache = fa_jobdir()."/models-$key.json";
	if ( file_exists($cache) && time() - filemtime($cache) < 600 ) {
		$data = json_decode(file_get_contents($cache), true);
		if ( $data ) return $data;
	};
	$args = array(fa_bin(), 'models', '--json', '--mode', $mode);
	if ( $lang ) { $args[] = '-l'; $args[] = $lang; };
	if ( $allow ) $args[] = '--allow-restricted';
	@set_time_limit(180);            // loading the model libraries and fetching the registry can take a while the first time
	$json = shell_exec(fa_cmd($args).' 2>/dev/null');
	$data = json_decode((string)$json, true);
	if ( $data ) file_put_contents($cache, $json);
	return $data;
}

// --- jobs: tmp/flexasr-jobs/ID.json (+ .log, .pid, .done, .queued, .cancel, .xml until it is moved, .stages/), one at a time where flock exists,
// a lock per audio file while it is processed (flexitools-jobs.php: the same runner as the other tools' pages) ---

function fa_core($name) {
	foreach ( array(__DIR__."/$name", __DIR__."/../../flexitools/teitok_modules/$name") as $f ) if ( is_file($f) ) return require_once($f);
	http_response_code(500);
	die("flexasr needs the TEITOK modules of flexitools ($name is missing): install them first (install-flexitools.pl)");
}
fa_core('flexitools-jobs.php');

function fa_jobcfg() { return array('dir' => 'tmp/flexasr-jobs', 'cmd' => function ($args) { return fa_cmd(array_merge(array(fa_bin()), $args)); }); }
function fa_jobdir() { return ft_jobdir(fa_jobcfg()); }
function fa_job($id) { return ft_job(fa_jobcfg(), $id); }
function fa_jobs($limit = 30) { return ft_jobs(fa_jobcfg(), $limit); }
function fa_job_state($job) { return $job['status'] ?? ft_job_status(fa_jobcfg(), $job); }
function fa_stop_job($job) { return ft_stop_job(fa_jobcfg(), $job); }

// --- locks: one per audio file that is being processed (its media key), removed by the runner when the task ends; it can also be removed by
// hand, or with "release" on the page. A lock whose job is no longer queued or running is dropped.
function fa_lock_info($audio) { return ft_lock_info(fa_jobcfg(), fa_media_key($audio)); }
function fa_lock_release($audio) { ft_lock_release(fa_jobcfg(), fa_media_key($audio)); }
function fa_locked_audio() { return ft_locks(fa_jobcfg()); }       // media key => job of the audio files that are locked now

function fa_output_job($output) {
	// A queued or running job that writes this output file, or null.
	foreach ( fa_jobs(500) as $job ) {
		if ( ($job['output'] ?? '') == $output && in_array($job['status'], array('queued', 'running')) ) return $job;
	};
	return null;
}

function fa_log_clean($text, $full = false) {
	// The log is shown to every user of the module: keep the progress, drop the server's directory structure
	// (an absolute path becomes "…/last-part"; web addresses are left alone) and, unless $full, the model libraries'
	// own chatter: progress bars, the weight-loading report, repeated generation warnings.
	$text = preg_replace('/^\$ .*\R?/m', '', (string)$text);          // the command line that older tasks wrote as the first line
	if ( !$full ) {
		$noise = array('/^\[transformers\].*$/', '/(Fetching \d+ files|Loading weights:)/', '/LOAD REPORT/', '/^Key\s+\|/',
			'/^[-+]{3,}$/', '/^encoder_blank_head/', '/^Notes:/', '/^- UNEXPECTED/', '/^Detected CrisperWhisper/',
			'/torchcodec|libtorchcodec|warnings\.warn|\[end of libtorchcodec/');
		$keep = array();
		foreach ( preg_split('/\R/', $text) as $line ) {
			$skip = false;
			foreach ( $noise as $re ) if ( preg_match($re, $line) ) { $skip = true; break; }
			if ( !$skip && !($line === '' && end($keep) === '') ) $keep[] = $line;
		};
		$text = implode("\n", $keep);
	};
	return preg_replace('~(?<![:\w/.@+-])/(?:[\w.@+=,-]+/)+([\w.@+=,-]*)~u', '…/$1', $text);
}

function fa_log_tail($id, $bytes = 20000, $full = false) {
	return fa_log_clean(ft_log_tail(fa_jobcfg(), $id, $bytes), $full);
}

function fa_run_args($job, $out) {
	// The flexasr arguments for a job (an argument list, without the command itself).
	$a = array('run', $job['audio'], '-o', $out, '--media-url', $job['audio'],
		'--mode', $job['mode'], '--keep', '{dir}/{id}.stages');
	if ( $job['lang'] ) { $a[] = '-l'; $a[] = $job['lang']; };
	if ( $job['speakers'] ) { $a[] = '--speakers'; $a[] = $job['speakers']; };
	if ( $job['allow_restricted'] ) $a[] = '--allow-restricted';
	if ( $job['untokenized'] ) { $a[] = '--untokenized-roles'; $a[] = $job['untokenized']; };
	if ( !empty($job['interviewer']) ) { $a[] = '--interviewer'; $a[] = $job['interviewer']; };
	if ( isset($job['split_gap']) && abs($job['split_gap'] - 2.0) > 1e-9 ) { $a[] = '--split-gap'; $a[] = (string)$job['split_gap']; };
	if ( isset($job['snap']) && !$job['snap'] ) $a[] = '--no-snap';
	foreach ( $job['models'] as $stage => $model ) {
		if ( $model ) { $a[] = '--model'; $a[] = "$stage=$model"; };
	};
	return $a;
}

function fa_start(&$job) {
	// Start a transcription in the background; $job gets its id. One at a time where flock exists (Linux): the others wait as "queued".
	// The result is written to the job folder and moved to the output only when that name is still free: a transcription is never replaced.
	// False when the audio file is being processed already.
	$id = ft_start_task(fa_jobcfg(), fa_media_key($job['audio']), 'run', fa_run_args($job, '{dir}/{id}.xml'), $job['user'], $job['name'], $job,
		array('lock' => true, 'serial' => true, 'out' => '{dir}/{id}.xml', 'target' => $job['output']));
	if ( !$id ) return false;
	$job['id'] = $id;
	return true;
}

// --- results ---

function fa_result_info($xmlfile) {
	// From the TEI header: which model produced each layer, with licence and restrictions;
	// and how many tokens carry a confidence score.
	// Read through TEITOK's TTXML, as its own pages read the file; with the xmlindexer-backed TTXML from the index
	// (option readonly: also for the logged-in users this page is for), without parsing the whole transcription.
	global $ttroot;
	$info = array('layers' => array(), 'restricted' => array(), 'conf' => 0, 'toks' => 0, 'utts' => 0);
	if ( !file_exists($xmlfile) ) return $info;
	if ( !class_exists('TTXML') ) {
		if ( !$ttroot || !is_file("$ttroot/common/Sources/ttxml.php") ) return $info;
		require_once("$ttroot/common/Sources/ttxml.php");
	};
	ob_start();
	$tt = new TTXML(preg_replace('#^xmlfiles/#', '', $xmlfile), 0, 'readonly');
	ob_end_clean();
	if ( empty($tt->xh) && !is_object($tt->xml) ) return $info;   // not well-formed: nothing, as before
	$apps = is_object($tt->header) ? $tt->header->xpath('.//appInfo/application') : array();
	foreach ( $apps ?: array() as $app ) {
		$desc = (string)$app->desc;
		$info['layers'][] = array('type' => (string)$app['type'], 'provider' => (string)$app['ident'],
			'model' => (string)$app->label, 'source' => (string)$app->ptr['target'], 'desc' => $desc);
		if ( preg_match('/restricted: (.*)$/', $desc, $m) ) $info['restricted'][(string)$app->label] = $m[1];
	};
	if ( method_exists($tt, 'elmcount') ) {
		$info['toks'] = $tt->elmcount('tok');
		$info['conf'] = $tt->elmcount('tok', 'conf');
		$info['utts'] = $tt->elmcount('u');
	} else {
		$info['toks'] = count($tt->xpath('//tok') ?: array());
		$info['conf'] = count($tt->xpath('//tok[@conf]') ?: array());
		$info['utts'] = count($tt->xpath('//u') ?: array());
	};
	return $info;
}
