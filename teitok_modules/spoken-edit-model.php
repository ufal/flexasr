<?php
	// spoken-edit: the document as JSON for the editor: utterances with their items, the speakers, the media

	require_once(__DIR__ . "/spoken-edit-ops.php");

	function se_num ( $v ) { return is_numeric($v) ? (float)$v : null; };

	function se_item_json ( $it ) {
		$o = array("k" => $it['k'], "t" => $it['text'], "g" => $it['lead'] === "" ? 1 : 0);
		if ( !($it['node'] instanceof DOMElement) ) return $o;
		$n = $it['node'];
		if ( $it['id'] !== "" ) $o['id'] = $it['id'];
		if ( $it['ts'] ) { $o['s'] = $it['ts'][0]; $o['e'] = $it['ts'][1]; };
		$c = se_attr($n, "conf");
		if ( $c !== null && is_numeric($c) ) $o['c'] = (float)$c;
		if ( $n->hasAttribute("reviewed") ) $o['rv'] = 1;
		if ( $n->hasAttribute("who") ) $o['w'] = ltrim($n->getAttribute("who"), "#");           # a sound or event with a speaker of its own
		foreach ( array("reason", "type", "dur", "orig") as $x ) if ( $n->hasAttribute($x) ) $o['x'][$x] = $n->getAttribute($x);
		if ( $it['k'] === "vocal" || $it['k'] === "incident" ) {
			foreach ( $n->childNodes as $kid ) if ( $kid instanceof DOMElement && $kid->nodeName === "desc" ) $o['t'] = trim($kid->textContent);
		};
		return $o;
	};

	# The model of a document ($hash: what the editor sends back to show which version it started from)
	function se_model ( $dom, $hash ) {
		$us = array(); $need = 0;     # an utterance marked reviewed has all its words verified: the words carry no mark then
		foreach ( se_utterances($dom) as $u ) {
			list($items, $trail) = se_items($u);
			if ( !$u->hasAttribute("id") ) $need++;
			$us[] = array("id" => se_attr($u, "id") ?? "", "who" => ltrim(se_attr($u, "who") ?? "", "#"),
				"s" => se_num(se_attr($u, "start")), "e" => se_num(se_attr($u, "end")),
				"plain" => !se_tokenized($items) && count(array_filter($items, 'se_is_word')) > 0,
				"items" => array_map('se_item_json', $items), "rv" => $u->hasAttribute("reviewed") ? 1 : 0);
		};
		$people = array(); $count = array();
		foreach ( $us as $u ) $count[$u['who']] = ($count[$u['who']] ?? 0) + 1;
		foreach ( se_persons($dom) as $p ) {
			list($pn, $name) = se_person_name($p); $id = se_person_id($p);
			$people[] = array("id" => $id, "role" => se_attr($p, "role") ?? "", "n" => se_attr($p, "n") ?? "", "name" => $name, "count" => $count[$id] ?? 0);
			unset($count[$id]);
		};
		foreach ( $count as $id => $c ) if ( $id !== "" ) $people[] = array("id" => $id, "role" => "", "n" => "", "name" => "", "count" => $c, "unlisted" => 1);
		$media = null; $title = "";
		foreach ( $dom->getElementsByTagName("media") as $m ) if ( $media === null && $m->hasAttribute("url") ) $media = $m->getAttribute("url");
		foreach ( $dom->getElementsByTagName("title") as $t ) if ( $title === "" ) $title = trim($t->textContent);
		return array("hash" => $hash, "title" => $title, "media" => $media, "speakers" => $people, "us" => $us, "unnumbered" => $need,
			"hasconf" => (bool)array_filter($us, function ( $u ) { foreach ( $u['items'] as $i ) if ( isset($i['c']) ) return true; return false; }));
	};
?>
