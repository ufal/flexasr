<?php
// Part of flexasr core: replaced on every install. For local changes see https://github.com/ufal/flexasr/blob/main/AGENTS.md
	// spoken-edit: a keyboard-driven correction editor for spoken transcripts (utterances with @who, timed tokens)
	// index.php?action=spoken-edit&cid=FILE[&tid=TOKEN]     the viewer; &act=edit the editor (logged-in staff, or an annotator on a file of their own workspace)   (id= works as cid=; tid= opens at that word; jmp= and jump= are tid=, as
	//   in the waveform view)
	//   act=apply  POST {ops, hash}: the document as it would be with these operations, as JSON (nothing is written)
	//   act=save   POST {ops, hash}: apply the operations and write the document (logged-in staff only)
	//   act=ping   nothing: keeps the session alive while the editor is open
	// The editor keeps the list of operations (its undo stack); the server holds no state and re-applies the list to
	// the file each time, so a save writes exactly those operations, as splices of the original text.
	// Settings (optional), in settings.xml: <spokenedit lowconf="0.7" media="Audio"/>
	//   lowconf: the confidence under which a word is marked as uncertain; media: the folder of audio files (default: files/audio/folder of the project, else Audio)

	// Everybody, also without a login, gets the editor as a viewer: the same display, the keys for moving and playing, no
	// editing; &act=edit is the editor. <spokenedit public="0"/> in settings.xml
	// asks for a login for the viewer as well.
	# act=edit (and the editor's own calls, apply and save) is restricted: check_login, which for an annotator means a file of their
	# own workspace; everything else is the viewer, open to everybody unless <spokenedit public="0"/> asks for a staff login
	$act = $_GET['act'] ?? "";
	$editing = in_array($act, array("edit", "apply", "save"));
	if ( $editing ) check_login(getset('flexasr/admin') ? 'admin' : 'annotator');     # <flexasr admin="1"/>: only administrators, as for the flexasr page
	else if ( (string)getset('spokenedit/public') === "0" ) check_login(getset('flexasr/admin') ? 'admin' : 'user');
	require_once(__DIR__ . "/spoken-edit-io.php");
	require_once(__DIR__ . "/spoken-edit-scripts.php");
	se_core("flexitools-guard.php");             # memory for a large transcript, and a JSON answer even when PHP dies (ft_guard, ft_json)

	function se_json ( $data, $code = 200 ) { ft_json($data, $code); };

	$se = getset('spokenedit', array());
	# the file: cid (TEITOK's id of an XML file, from the Cartas PS days), or id, which means the same here
	$wsq = (!empty($_REQUEST['workspace']) ? "&workspace=" . rawurlencode($_REQUEST['workspace']) : "");   # a chosen workspace goes with every request
	$cid = $_GET['cid'] ?? ($_GET['id'] ?? "");
	$doc = se_doc($cid);

	if ( ($_GET['act'] ?? "") == "ping" ) se_json(array("user" => ($username || !empty($annotator)) ? 1 : 0));
	if ( !$doc ) fatal("No such XML file: " . htmlspecialchars($cid));

	if ( in_array($act, array("apply", "save")) ) {
		ft_guard($doc->fullfile);
		$in = json_decode(file_get_contents("php://input"), true);
		if ( !is_array($in) || !isset($in['ops']) || !is_array($in['ops']) ) se_json(array("error" => "bad request"), 400);
		try {
			se_json($_GET['act'] == "save" ? se_save($doc, $in['ops'], $in['hash'] ?? "") : se_apply_model($doc, $in['ops'], $in['hash'] ?? ""));
		} catch ( Exception $e ) {
			se_json(array("error" => $e->getMessage()), 409);
		};
	};

	$model = se_open($doc);
	$readonly = !($act == "edit") || isset($_GET['view']);
	// Where the recording is played from: ttxmlcore's mediaurl() (an http(s) url as it is, a file in the project's audio folder or next to the pages as a url, else the media
	// base of the project, else none). The setting <spokenedit media="..."/> still names another audio folder.
	$media = null;
	foreach ( $doc->media("audio", "", true) as $m ) { $media = $doc->mediaurl($m['url'], "audio", $se['media'] ?? null); break; };
	$cfg = array("cid" => $cid, "base" => "index.php?action=$action&cid=" . rawurlencode($cid) . $wsq, "audio" => $media,
		"tid" => preg_replace('/[^A-Za-z0-9_.:-]/', "", (string)($_GET['tid'] ?? ($_GET['jmp'] ?? ($_GET['jump'] ?? "")))),
		"lowconf" => (float)($se['lowconf'] ?? 0.7), "canwrite" => $readonly ? 0 : 1, "readonly" => $readonly ? 1 : 0, "wave" => "index.php?action=wavesurfer&cid=" . rawurlencode($cid) . $wsq,
		"editurl" => $readonly && ($username || !empty($annotator)) ? "index.php?action=$action&act=edit&cid=" . rawurlencode($cid) . $wsq : "",       # the viewer: the way to the editor, for someone who is logged in
		"waveedit" => !$readonly && empty($annotator) ? "index.php?action=wavesurfer&act=edit&cid=" . rawurlencode(preg_match('/\.xml$/i', $cid) ? $cid : "$cid.xml") . $wsq : "");   # not an annotator's editor
	$cfgjson = json_encode($cfg, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP);
	$modeljson = json_encode($model, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_INVALID_UTF8_SUBSTITUTE);

	$scripts = "";
	foreach ( array("model", "audio", "view", "keys", "palette", "main") as $part )
		$scripts .= "<script src=\"" . htmlspecialchars(se_asset("spoken-edit-$part.js"), ENT_QUOTES) . "\"></script>\n";
	$cssurl = se_asset("spoken-edit.css", "spoken-edit-main.js");

	$maintext .= "<link rel='stylesheet' href=\"" . htmlspecialchars($cssurl, ENT_QUOTES) . "\">
		<h1>" . htmlspecialchars($model['title'] ?: $cid) . "</h1>
		<div id='se-app' class='se-app' tabindex='0'></div>
		$scripts<script>SE.main.init($cfgjson, $modeljson);</script>";
?>
