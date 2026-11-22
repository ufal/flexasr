<?php
	// spoken-edit: reading a spoken TEITOK document. The byte positions of its elements, start-tag edits and splices are flexitools's
	// (flexitools-xml.php: ft_parse, ft_tag_set, ft_splice ... and the node class FtNode; no regular expressions on markup, every edit a splice
	// of the original text). What is spoken-edit's own is below: utterances, punctuation, the times of an element.

	// the shared files of flexitools: beside these pages when installed, or in the sibling checkout in development
	if ( !function_exists("se_core") ) {
		function se_core ( $name ) {
			foreach ( array(__DIR__ . "/$name", __DIR__ . "/../../flexitools/teitok_modules/$name") as $f ) if ( is_file($f) ) return require_once($f);
			http_response_code(500);
			die("spoken-edit needs the TEITOK modules of flexitools ($name is missing): install them first (install-flexitools.pl)");
		};
	};
	se_core("flexitools-xml.php");

	# The top-level utterances (not inside another one), in document order
	function se_utterances ( $doc ) {
		$out = array();
		foreach ( $doc['all'] as $n ) {
			if ( $n->name !== "u" ) continue;
			for ( $p = $n->parent; $p; $p = $p->parent ) if ( $p->name === "u" ) continue 2;
			$out[] = $n;
		};
		return $out;
	};

	function se_find_u ( $doc, $id ) {
		foreach ( se_utterances($doc) as $k => $n ) if ( ($n->attrs['id'] ?? null) === $id ) return array($k, $n);
		throw new Exception("no utterance $id");
	};

	function se_is_punct ( $t ) { return $t !== "" && preg_match('/^[\p{P}\p{S}]+$/u', $t) === 1; };

	# The earliest start and latest end among an element and everything in it: array(start, end) or null
	function se_node_times ( $n ) {
		$s = null; $e = null;
		foreach ( array_merge(array($n), ft_descendants($n)) as $d ) {
			if ( isset($d->attrs['start']) && is_numeric($d->attrs['start']) ) $s = $s === null ? (float)$d->attrs['start'] : min($s, (float)$d->attrs['start']);
			if ( isset($d->attrs['end']) && is_numeric($d->attrs['end']) ) $e = $e === null ? (float)$d->attrs['end'] : max($e, (float)$d->attrs['end']);
		};
		return $s === null && $e === null ? null : array($s, $e);
	};

?>
