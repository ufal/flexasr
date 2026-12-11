<?php
	// spoken-edit: reading a spoken TEITOK document. The document is a DOMDocument that ttxmlcore made from the file (TTXMLCore::dom()); what the
	// operations change is stored by TTXMLCore::storeDom(), which rewrites only the bytes of what changed. Nothing here reads or writes the file.
	// What is spoken-edit's own is below: utterances, punctuation, the times of an element.

	# The document as a DOM tree from text (for the tests): whitespace kept, as ttxmlcore keeps it
	function se_dom_from_text ( $raw ) {
		$dom = new DOMDocument();
		$dom->preserveWhiteSpace = true;
		libxml_use_internal_errors(true);
		if ( !$dom->loadXML($raw, LIBXML_NONET) ) return null;
		return $dom;
	};

	# The top-level utterances (not inside another one), in document order
	function se_utterances ( $dom ) {
		$out = array();
		foreach ( $dom->getElementsByTagName("u") as $n ) {
			for ( $p = $n->parentNode; $p instanceof DOMElement; $p = $p->parentNode ) if ( $p->nodeName === "u" ) continue 2;
			$out[] = $n;
		};
		return $out;
	};

	function se_find_u ( $dom, $id ) {
		foreach ( se_utterances($dom) as $k => $n ) if ( $n->getAttribute("id") === $id && $n->hasAttribute("id") ) return array($k, $n);
		throw new Exception("no utterance $id");
	};

	function se_attr ( $n, $name ) { return $n instanceof DOMElement && $n->hasAttribute($name) ? $n->getAttribute($name) : null; };

	function se_is_punct ( $t ) { return $t !== "" && preg_match('/^[\p{P}\p{S}]+$/u', $t) === 1; };

	# whitespace-only plain text (not CDATA)
	function se_is_ws ( $n ) { return $n instanceof DOMText && !($n instanceof DOMCdataSection) && trim($n->data, " \t\r\n") === ""; };

	# The earliest start and latest end among an element and everything in it: array(start, end) or null
	function se_node_times ( $n ) {
		$s = null; $e = null;
		$all = array($n);
		if ( $n instanceof DOMElement ) foreach ( $n->getElementsByTagName("*") as $d ) $all[] = $d;
		foreach ( $all as $d ) {
			if ( !($d instanceof DOMElement) ) continue;
			$a = $d->getAttribute("start"); $b = $d->getAttribute("end");
			if ( $d->hasAttribute("start") && is_numeric($a) ) $s = $s === null ? (float)$a : min($s, (float)$a);
			if ( $d->hasAttribute("end") && is_numeric($b) ) $e = $e === null ? (float)$b : max($e, (float)$b);
		};
		return $s === null && $e === null ? null : array($s, $e);
	};

	# The next number for ids made here: array(prefix, next), above every id of that kind already in the document
	function se_id_counter ( $dom, $elm, $prefix ) {
		$max = 0;
		foreach ( $dom->getElementsByTagName($elm) as $n ) if ( preg_match('/^' . preg_quote($prefix, "/") . '(\d+)$/', $n->getAttribute("id"), $m) ) $max = max($max, (int)$m[1]);
		return array($prefix, $max + 1);
	};

	# An element, with the whitespace in front of it
	# The words of a verified utterance are verified without a mark of their own. Before words move to another utterance the mark goes
	# onto the words themselves, so that they stay verified there and the utterance they leave or join does not claim more than it has.
	function se_unfold ( $u ) {
		if ( !$u->hasAttribute("reviewed") ) return;
		foreach ( $u->getElementsByTagName("tok") as $t ) $t->setAttribute("reviewed", "1");
		$u->removeAttribute("reviewed");
	};

	function se_remove_with_ws ( $n ) {
		$p = $n->previousSibling;
		if ( $p instanceof DOMText && !($p instanceof DOMCdataSection) ) {
			$d = preg_replace('/[ \t\r\n]+$/', "", $p->data);
			if ( $d === "" ) $p->parentNode->removeChild($p); else $p->data = $d;
		};
		$n->parentNode->removeChild($n);
	};

	# The whitespace before an element on its own line (what indents it)
	function se_indent ( $n ) {
		$p = $n->previousSibling;
		return $p instanceof DOMText && preg_match('/[ \t]*$/', $p->data, $m) ? $m[0] : "";
	};

	# The whitespace in front of an element, all of it (to put the same in front of a new neighbour)
	function se_ws_before ( $n ) {
		$p = $n->previousSibling;
		return $p instanceof DOMText && !($p instanceof DOMCdataSection) && preg_match('/[ \t\r\n]*$/', $p->data, $m) ? $m[0] : "";
	};

	# An element's attributes set from an array; null removes
	function se_set_attrs ( $el, $set ) {
		foreach ( $set as $k => $v ) {
			if ( $v === null ) $el->removeAttribute($k); else $el->setAttribute($k, (string)$v);
		};
	};
?>
