<?php
	// spoken-edit: the speakers, as TEI's teiHeader/profileDesc/particDesc/listPerson/person[@id @role @n], and the
	// utterances' @who that refers to them (as 'spk1' or '#spk1')

	define("SE_XMLNS", "http://www.w3.org/XML/1998/namespace");

	function se_persons ( $dom ) { return iterator_to_array($dom->getElementsByTagName("person")); };

	function se_person_idattr ( $p ) { return $p->hasAttribute("xml:id") && !$p->hasAttribute("id") ? "xml:id" : "id"; };
	function se_person_id ( $p ) { return se_attr($p, se_person_idattr($p)) ?? ""; };
	function se_person_set_id ( $p, $id ) { if ( se_person_idattr($p) === "xml:id" ) $p->setAttributeNS(SE_XMLNS, "xml:id", $id); else $p->setAttribute("id", $id); };

	function se_find_person ( $dom, $id ) {
		foreach ( se_persons($dom) as $p ) if ( se_person_id($p) === ltrim($id, "#") ) return $p;
		throw new Exception("no speaker $id");
	};

	function se_person_name ( $p ) {
		foreach ( $p->childNodes as $k ) if ( $k instanceof DOMElement && $k->nodeName === "persName" ) return array($k, trim($k->textContent));
		return array(null, "");
	};

	function se_who_rename ( $dom, $from, $to ) {
		foreach ( se_utterances($dom) as $u ) {
			$w = se_attr($u, "who") ?? "";
			if ( $w === "" || ltrim($w, "#") !== $from ) continue;
			$u->setAttribute("who", (substr($w, 0, 1) === "#" ? "#" : "") . $to);
		};
	};

	function se_op_rename_speaker ( $dom, $a ) {
		$p = se_find_person($dom, $a['id'] ?? ""); $new = trim($a['new'] ?? "");
		if ( $new === "" || preg_match('/[\s#"<>&]/', $new) ) throw new Exception("a speaker's id has no spaces or special characters");
		if ( $new === se_person_id($p) ) return;
		foreach ( se_persons($dom) as $q ) if ( se_person_id($q) === $new ) throw new Exception("there is a speaker $new already");
		se_who_rename($dom, se_person_id($p), $new);
		se_person_set_id($p, $new);
	};

	function se_op_set_role ( $dom, $a ) {
		$p = se_find_person($dom, $a['id'] ?? ""); $role = trim($a['role'] ?? "");
		if ( $role === "" ) $p->removeAttribute("role"); else $p->setAttribute("role", $role);
	};

	function se_op_set_name ( $dom, $a ) {
		$p = se_find_person($dom, $a['id'] ?? ""); $name = trim($a['name'] ?? "");
		list($pn, $old) = se_person_name($p);
		if ( $name === $old ) return;
		if ( $pn && $name === "" ) { se_remove_with_ws($pn); return; };
		if ( $pn ) { se_set_text($pn, $name); return; };
		if ( $name === "" ) return;
		$ind = se_indent($p); $d = $p->ownerDocument;
		$el = $d->createElement("persName"); $el->appendChild($d->createTextNode($name));
		$first = $p->firstChild;
		$ws = $d->createTextNode("\n$ind  ");
		if ( $first ) { $p->insertBefore($ws, $first); $p->insertBefore($el, $first); }
		else { $p->appendChild($ws); $p->appendChild($el); $p->appendChild($d->createTextNode("\n$ind")); };
	};

	function se_op_merge_speakers ( $dom, $a ) {
		$from = se_find_person($dom, $a['from'] ?? ""); $to = se_find_person($dom, $a['to'] ?? "");
		if ( $from === $to ) throw new Exception("these are the same speaker");
		se_who_rename($dom, se_person_id($from), se_person_id($to));
		se_remove_with_ws($from);
	};

	function se_op_add_speaker ( $dom, $a ) {
		$id = trim($a['id'] ?? ""); $role = trim($a['role'] ?? ""); $name = trim($a['name'] ?? "");
		if ( $id === "" || preg_match('/[\s#"<>&]/', $id) ) throw new Exception("a speaker's id has no spaces or special characters");
		$ps = se_persons($dom);
		foreach ( $ps as $q ) if ( se_person_id($q) === $id ) throw new Exception("there is a speaker $id already");
		if ( !$ps ) throw new Exception("the header has no list of speakers (listPerson) to add to");
		$last = $ps[count($ps) - 1]; $ind = se_indent($last); $d = $dom;
		$p = $d->createElement("person"); $p->setAttribute("id", $id);
		if ( $role !== "" ) $p->setAttribute("role", $role);
		if ( $name !== "" ) {
			$el = $d->createElement("persName"); $el->appendChild($d->createTextNode($name));
			$p->appendChild($d->createTextNode("\n$ind  ")); $p->appendChild($el); $p->appendChild($d->createTextNode("\n$ind"));
		};
		$next = $last->nextSibling; $parent = $last->parentNode; $ws = $d->createTextNode("\n$ind");
		if ( $next ) { $parent->insertBefore($ws, $next); $parent->insertBefore($p, $next); } else { $parent->appendChild($ws); $parent->appendChild($p); };
	};
?>
