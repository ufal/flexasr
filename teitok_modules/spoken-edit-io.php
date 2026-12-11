<?php
	// spoken-edit: finding the document, reading it and writing it back, all through ttxmlcore (TEITOK's XML access for large files; see
	// concepts/ttxmlcore/dev/XML-NAMES.md). Nothing here reads or writes XML text itself. The editor works on a DOMDocument (the operations are in
	// spoken-edit-ops.php): ttxmlcore gives the document as a DOM, and takes the old and the new tree back (storeDom), turning what changed into changes
	// of the bytes of the file, so that everything the editor did not touch stays exactly as it was (quotes, empty-element style, comments, xmlns).
	// What the module adds is the refusal of a save of a document that changed since the editor loaded it (the hash is the one of the file as loaded).

	// the shared files of flexitools: beside these pages when installed, or in the sibling checkout in development
	if ( !function_exists("se_core") ) {
		function se_core ( $name ) {
			foreach ( array(__DIR__ . "/$name", __DIR__ . "/../../flexitools-core/teitok_modules/$name") as $f ) if ( is_file($f) ) return require_once($f);
			http_response_code(500);
			die("spoken-edit needs the TEITOK modules of flexitools ($name is missing): install them first (install-flexitools.pl)");
		};
	};
	require_once(__DIR__ . "/spoken-edit-model.php");

	# ttxmlcore, from the layers (see flexasr-ttxmlcore.php)
	require_once(__DIR__ . "/flexasr-ttxmlcore.php");
	function se_ttxmlcore () {
		if ( !fa_ttxmlcore() ) throw new Exception("this needs ttxmlcore (TEITOK's XML access): install it in the TEITOK modules layer (TT_MODULES)");
		return true;
	};

	# The document of a file id (cid, with or without .xml, as TEITOK finds it), or null. A transcript is read whole into a DOM: up to 30 MB.
	function se_doc ( $cid ) {
		se_ttxmlcore();
		$tt = new TTXMLCore($cid, 0, array("limit" => 30000000));
		return $tt->ok ? $tt : null;
	};

	# The DOM of the document as it is now, with the hash of the file it was made from
	function se_load ( $tt ) {
		$sha = sha1_file($tt->fullfile);
		return array($tt->dom(), $sha, $tt->version);
	};

	# The model of a file as it is
	function se_open ( $tt ) { list($dom, $sha) = se_load($tt); return se_model($dom, $sha); };

	# The old tree and the new one, the operations applied (nothing is written): array(old DOM, new DOM, hash of the file as loaded, its version, whether anything changed)
	function se_run ( $tt, $ops, $hash ) {
		list($new, $sha, $ver) = se_load($tt);
		if ( $hash !== "" && $sha !== $hash ) throw new Exception("the document changed since it was loaded: reload the page");
		$old = $tt->dom();
		se_apply($new, $ops);
		return array($old, $new, $sha, $ver, $new->saveXML() !== $old->saveXML());
	};

	function se_apply_model ( $tt, $ops, $hash ) {
		list($old, $new, $sha) = se_run($tt, $ops, $hash);
		return se_model($new, $sha);
	};

	# Apply and store the difference; the answer is the model of the document as it is saved. Nothing is written when nothing changed.
	function se_save ( $tt, $ops, $hash ) {
		list($old, $new, $sha, $ver, $changed) = se_run($tt, $ops, $hash);
		if ( !$changed ) return se_model($new, $sha);
		try { $tt->storeDom($old, $new, array("base" => $ver)); }
		catch ( TTXMLCoreError $e ) { throw new Exception($e->getMessage()); };
		return se_model($new, sha1_file($tt->fullfile));
	};
?>
