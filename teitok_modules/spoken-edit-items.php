<?php
	// spoken-edit: the content of an utterance as a list of items (words, pauses, vocal sounds …), each with the
	// whitespace in front of it ("lead"), so that items can be moved, cut and joined without touching anything else.
	// An item is array( k, lead, text, id, ts, node ):
	//   k    'tok' | 'word' (a word of plain text) | the element's name ('pause', 'vocal', 'del' …) | 'other' (a comment, CDATA or processing instruction)
	//   lead the whitespace in front of it; text what it says (words, and elements with words in them), id, ts: array(start, end) or null
	//   node the DOM node of an element or an 'other' item; null for a word of plain text (it is made into text when the utterance is put together)

	function se_items ( $u ) {
		$items = array(); $lead = "";
		foreach ( iterator_to_array($u->childNodes) as $k ) {
			if ( $k instanceof DOMElement ) {
				$words = array();
				foreach ( array_merge(array($k), iterator_to_array($k->getElementsByTagName("tok"))) as $d ) if ( $d->nodeName === "tok" ) $words[] = $d->textContent;
				$items[] = array("k" => $k->nodeName, "lead" => $lead, "text" => $k->nodeName === "tok" ? $words[0] ?? "" : implode(" ", $words),
					"id" => $k->getAttribute("id"), "ts" => se_node_times($k), "node" => $k);
				$lead = "";
			} else if ( $k instanceof DOMCdataSection || $k instanceof DOMComment || $k instanceof DOMProcessingInstruction ) {
				$items[] = array("k" => "other", "lead" => $lead, "text" => "", "id" => "", "ts" => null, "node" => $k);
				$lead = "";
			} else if ( $k instanceof DOMText ) se_gap_text($k->data, $items, $lead);
		};
		return array($items, $lead);
	};

	function se_gap_text ( $text, &$items, &$lead ) {
		if ( $text === "" ) return;
		preg_match_all('/[ \t\r\n]+|[^ \t\r\n]+/', $text, $m);
		foreach ( $m[0] as $piece ) {
			if ( trim($piece, " \t\r\n") === "" ) { $lead .= $piece; continue; };
			$items[] = array("k" => "word", "lead" => $lead, "text" => $piece, "id" => "", "ts" => null, "node" => null);
			$lead = "";
		};
	};

	function se_is_word ( $it ) { return $it['k'] === "tok" || $it['k'] === "word"; };
	function se_has_words ( $it ) { return $it['k'] === "tok" || $it['k'] === "word" || ($it['text'] !== "" && $it['node'] !== null && $it['k'] !== "vocal" && $it['k'] !== "incident"); };
	function se_tokenized ( $items ) { foreach ( $items as $it ) if ( $it['k'] === "tok" ) return true; return false; };

	# The utterance put together from its items (its children are replaced), the trailing whitespace, and attribute changes
	function se_u_fill ( $u, $items, $trail, $set = array() ) {
		$dom = $u->ownerDocument;
		while ( $u->firstChild ) $u->removeChild($u->firstChild);
		foreach ( $items as $it ) {
			if ( $it['lead'] !== "" ) $u->appendChild($dom->createTextNode($it['lead']));
			$u->appendChild($it['node'] !== null ? $it['node'] : $dom->createTextNode($it['text']));
		};
		if ( $trail !== "" ) $u->appendChild($dom->createTextNode($trail));
		se_set_attrs($u, $set);
	};

	# The earliest start and the latest end among the items' own times: array(start, end), null where there are none
	function se_items_span ( $items ) {
		$s = null; $e = null;
		foreach ( $items as $it ) {
			if ( !$it['ts'] ) continue;
			if ( $it['ts'][0] !== null ) $s = $s === null ? $it['ts'][0] : min($s, $it['ts'][0]);
			if ( $it['ts'][1] !== null ) $e = $e === null ? $it['ts'][1] : max($e, $it['ts'][1]);
		};
		return array($s, $e);
	};

	# The attribute changes that make the utterance's start and end those of its content (only when they differ)
	function se_u_times ( $u, $items, $abs = false ) {
		list($s, $e) = se_items_span($items);
		$set = array();
		foreach ( array("start" => $s, "end" => $e) as $k => $v ) {
			if ( $v === null ) { if ( $abs ) $set[$k] = null; continue; };
			$old = $abs ? null : se_attr($u, $k);
			if ( $old === null || !is_numeric($old) || abs((float)$old - $v) > 0.0005 ) $set[$k] = sprintf("%.3f", $v);
		};
		return $set;
	};

	function se_item_attr ( $it, $name ) { return se_attr($it['node'], $name); };
	function se_item_set_attr ( $it, $name, $value ) { if ( $it['node'] instanceof DOMElement ) $it['node']->setAttribute($name, $value); return $it; };

	function se_new_id ( &$ctr ) { return $ctr[0] . $ctr[1]++; };

	function se_make_tok ( $dom, $id, $text, $ts = null, $conf = null, $lead = " " ) {
		$n = $dom->createElement("tok"); $n->setAttribute("id", $id);
		if ( $ts && $ts[0] !== null ) $n->setAttribute("start", sprintf("%.3f", $ts[0]));
		if ( $ts && $ts[1] !== null ) $n->setAttribute("end", sprintf("%.3f", $ts[1]));
		if ( $conf !== null ) $n->setAttribute("conf", $conf);
		$n->appendChild($dom->createTextNode($text));
		return array("k" => "tok", "lead" => $lead, "text" => $text, "id" => $id, "ts" => $ts, "node" => $n);
	};

	function se_make_word ( $text, $lead = " " ) {
		return array("k" => "word", "lead" => $lead, "text" => $text, "id" => "", "ts" => null, "node" => null);
	};

	# Plain text -> tokens: punctuation at the edges of a word becomes its own token (written together with the word);
	# apostrophes and hyphens inside a word stay. The first item gets the lead given.
	function se_tokenize_text ( $dom, $text, &$ctr, $lead = " " ) {
		$parts = array();
		if ( preg_match('/^([\p{Ps}\p{Pi}"¿¡]*)(.*?)([\p{Pe}\p{Pf}"“”.,;:!?…]*)$/us', $text, $m) && $m[2] !== "" ) {
			if ( $m[1] !== "" ) $parts[] = $m[1];
			$parts[] = $m[2];
			if ( $m[3] !== "" ) $parts[] = $m[3];
		} else $parts[] = $text;
		$out = array();
		foreach ( $parts as $k => $t ) $out[] = se_make_tok($dom, se_new_id($ctr), $t, null, null, $k === 0 ? $lead : "");
		return $out;
	};

	# Items going to another utterance take its form: plain text where it has no tokens, tokens where it has them
	function se_adapt ( $dom, $moving, $dest, &$ctr ) {
		$mode = se_tokenized($dest) ? "tok" : (count(array_filter($dest, 'se_is_word')) ? "plain" : "keep");
		$out = array();
		foreach ( $moving as $it ) {
			if ( $mode === "plain" && $it['k'] === "tok" ) $out[] = se_make_word($it['text'], $it['lead']);
			else if ( $mode === "tok" && $it['k'] === "word" ) foreach ( se_tokenize_text($dom, $it['text'], $ctr, $it['lead']) as $t ) $out[] = $t;
			else $out[] = $it;
		};
		return $out;
	};

	# Item lists joined: the first item of B comes after a space (or directly after A when it is punctuation)
	function se_join ( $a, $b ) {
		if ( !$a || !$b ) return array_merge($a, $b);
		$b[0]['lead'] = se_is_word($b[0]) && se_is_punct($b[0]['text']) ? "" : " ";
		return array_merge($a, $b);
	};

	# An element's tokens written as plain text, in place (words inside an element too)
	function se_flatten ( $n ) {
		$dom = $n->ownerDocument;
		if ( $n->nodeName === "tok" ) return $dom->createTextNode($n->textContent);
		foreach ( iterator_to_array($n->childNodes) as $k ) if ( $k instanceof DOMElement ) $n->replaceChild(se_flatten($k), $k);
		return $n;
	};
?>
