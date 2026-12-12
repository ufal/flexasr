<?php
	// spoken-edit: the edit operations. Each takes the document (a DOMDocument from ttxmlcore) and its arguments and changes the tree;
	// se_apply() applies a list of operations one after the other, and checks that the operations that only rearrange text left the
	// text itself alone. An operation that fails throws an Exception whose message is shown to the user (the tree is then to be thrown away).

	require_once(__DIR__ . "/spoken-edit-doc.php");
	require_once(__DIR__ . "/spoken-edit-items.php");
	require_once(__DIR__ . "/spoken-edit-estimate.php");

	# operation => whether it only rearranges the words (so that the text of the document must come out the same)
	function se_op_table () {
		return array("set_who" => true, "move_prev" => true, "move_next" => true, "split" => true, "merge" => true,
			"detok" => true, "detok_who" => true, "tok" => true, "tok_who" => true, "number" => true, "accept" => true, "mark" => true, "set_item_who" => true,
			"edit" => false, "delete" => false, "insert" => false, "merge_words" => true, "extract" => false,
			"rename_speaker" => true, "set_role" => true, "set_name" => true, "merge_speakers" => true, "add_speaker" => true);
	};

	# The text of the utterances without whitespace: what the rearranging operations must keep
	function se_squeeze ( $dom ) {
		$o = "";
		foreach ( se_utterances($dom) as $u ) $o .= $u->textContent;
		return preg_replace('/\s+/u', "", $o);
	};

	function se_apply ( $dom, $ops ) {
		$table = se_op_table();
		foreach ( $ops as $op ) {
			$name = $op['op'] ?? "";
			if ( !isset($table[$name]) ) throw new Exception("unknown operation $name");
			$before = $table[$name] ? se_squeeze($dom) : null;
			call_user_func("se_op_$name", $dom, $op);
			if ( $table[$name] && se_squeeze($dom) !== $before ) throw new Exception("the change would alter the text");
		};
		return $dom;
	};

	function se_item_index ( $items, $a ) {
		$i = (int)($a['i'] ?? -1);
		if ( $i < 0 || $i >= count($items) ) throw new Exception("no such item");
		return $i;
	};

	function se_u_neighbour ( $dom, $k, $d ) {
		$us = se_utterances($dom);
		if ( !isset($us[$k + $d]) ) throw new Exception($d < 0 ? "there is no utterance before this one" : "there is no utterance after this one");
		return $us[$k + $d];
	};

	# Replace an utterance's content by new items, or remove the utterance when nothing is left
	function se_u_replace ( $u, $items, $trail, $set = array() ) {
		if ( !$items ) { se_remove_with_ws($u); return; };
		$items[0]['lead'] = "";
		se_u_fill($u, $items, $trail, $set + se_u_times($u, $items));
	};

	# $new goes next to $u, with the whitespace $ind between (after it, or before it)
	function se_u_insert ( $u, $new, $ind, $before ) {
		$dom = $u->ownerDocument; $parent = $u->parentNode;
		if ( $before ) { $parent->insertBefore($new, $u); $parent->insertBefore($dom->createTextNode($ind), $u); return; };
		$next = $u->nextSibling;
		$ws = $dom->createTextNode($ind);
		if ( $next ) { $parent->insertBefore($ws, $next); $parent->insertBefore($new, $next); } else { $parent->appendChild($ws); $parent->appendChild($new); };
	};

	function se_op_set_who ( $dom, $a ) {
		list($k, $u) = se_find_u($dom, $a['u']);
		$who = trim($a['who'] ?? "");
		if ( $who === "" ) throw new Exception("no speaker given");
		$old = se_attr($u, "who") ?? "";
		if ( substr($old, 0, 1) === "#" && substr($who, 0, 1) !== "#" ) $who = "#$who";
		$u->setAttribute("who", $who);
	};

	function se_op_move_prev ( $dom, $a ) {
		list($k, $u) = se_find_u($dom, $a['u']);
		$p = se_u_neighbour($dom, $k, -1); se_unfold($u); se_unfold($p);
		list($items, $trail) = se_items($u); list($pitems, $ptrail) = se_items($p);
		$i = se_item_index($items, $a); $ctr = se_id_counter($dom, "tok", "w-");
		$new = se_join($pitems, se_adapt($dom, array_slice($items, 0, $i + 1), $pitems, $ctr));
		$pset = array(); $uset = array();
		if ( se_untimed_words($u, $items) && se_untimed_words($p, $pitems) && ($cut = se_estimate_cut($u, $items, $i + 1)) !== null ) {
			$pset = array("end" => sprintf("%.3f", $cut), "timing" => "estimated");       # the moved words end where the cut falls
			$uset = array("start" => sprintf("%.3f", $cut), "timing" => "estimated");
		};
		se_u_replace($p, $new, $ptrail, $pset); se_u_replace($u, array_slice($items, $i + 1), $trail, $uset);
	};

	function se_op_move_next ( $dom, $a ) {
		list($k, $u) = se_find_u($dom, $a['u']);
		$n = se_u_neighbour($dom, $k, 1); se_unfold($u); se_unfold($n);
		list($items, $trail) = se_items($u); list($nitems, $ntrail) = se_items($n);
		$i = se_item_index($items, $a); $ctr = se_id_counter($dom, "tok", "w-");
		$new = se_join(se_adapt($dom, array_slice($items, $i), $nitems, $ctr), $nitems);
		$nset = array(); $uset = array();
		if ( se_untimed_words($u, $items) && se_untimed_words($n, $nitems) && ($cut = se_estimate_cut($u, $items, $i)) !== null ) {
			$uset = array("end" => sprintf("%.3f", $cut), "timing" => "estimated");       # what stays ends where the cut falls
			$nset = array("start" => sprintf("%.3f", $cut), "timing" => "estimated");
		};
		se_u_replace($n, $new, $ntrail, $nset); se_u_replace($u, array_slice($items, 0, $i), $trail, $uset);
	};

	function se_op_split ( $dom, $a ) {
		list($k, $u) = se_find_u($dom, $a['u']);
		list($items, $trail) = se_items($u);
		$i = se_item_index($items, $a);
		if ( $i === 0 ) throw new Exception("the utterance starts here already");
		$head = array_slice($items, 0, $i); $tail = array_slice($items, $i); $tail[0]['lead'] = "";
		$uc = se_id_counter($dom, "u", "u-");
		$ind = se_ws_before($u);
		$hset = se_u_times($u, $head); $tset = se_u_times($u, $tail, true);
		if ( se_untimed_words($u, $items) && ($cut = se_estimate_cut($u, $items, $i)) !== null ) {     # no word times: estimate the cut
			$hset = array("end" => sprintf("%.3f", $cut), "timing" => "estimated");
			$tset = array("start" => sprintf("%.3f", $cut), "end" => se_attr($u, "end"), "timing" => "estimated");
		};
		$new = $u->cloneNode(false);
		se_u_fill($new, $tail, $trail, array("id" => se_new_id($uc)) + $tset);
		se_u_fill($u, $head, $trail, $hset);
		se_u_insert($u, $new, $ind, false);
	};

	# Words out of an utterance into a new one (simultaneous speech: another speaker's words inside an utterance whose
	# speaker goes on, also when the ASR has interwoven the words of the two). "idx" lists the items that move (any set,
	# they need not be next to each other); i (and to) name a run instead. "who" is the speaker of the new utterance
	# (default: the same). The new utterance keeps its words' times; where the words have none, it gets the stretch from
	# its first to its last word by vowel groups (marked timing="estimated"); the utterance they leave keeps its span.
	# Utterances are in order of start: the new one goes before the old one when it starts first (when the first word
	# moves), else after it. The order of the document changes, so this is not one of the operations whose text is
	# compared afterwards.
	function se_op_extract ( $dom, $a ) {
		list($k, $u) = se_find_u($dom, $a['u']); se_unfold($u);
		list($items, $trail) = se_items($u);
		if ( isset($a['idx']) && is_array($a['idx']) ) {
			$idx = array_values(array_unique(array_map('intval', $a['idx']))); sort($idx);
			foreach ( $idx as $x ) if ( $x < 0 || $x >= count($items) ) throw new Exception("no such item");
		} else {
			$i = se_item_index($items, $a); $j = isset($a['to']) ? (int)$a['to'] : $i;
			if ( $j < $i || $j >= count($items) ) throw new Exception("no such item");
			$idx = range($i, $j);
		};
		if ( !$idx ) throw new Exception("nothing is selected");
		$moved = array(); $rest = array();
		foreach ( $items as $n => $it ) { if ( in_array($n, $idx, true) ) $moved[] = $it; else $rest[] = $it; };
		if ( !count(array_filter($moved, 'se_is_word')) ) throw new Exception("there is no word in the selection");
		if ( !count(array_filter($rest, 'se_is_word')) ) throw new Exception("these are all the words of the utterance: change its speaker instead");
		$moved[0]['lead'] = "";
		if ( $idx[0] === 0 ) $rest[0]['lead'] = "";
		$hset = se_u_times($u, $rest); $tset = se_u_times($u, $moved, true);
		$first = $idx[0]; $last = $idx[count($idx) - 1];
		list($ms, $me) = se_items_span($moved);
		if ( $ms === null && $me === null && se_untimed_words($u, $items) && ($cs = se_estimate_cut($u, $items, $first)) !== null && ($ce = se_estimate_cut($u, $items, $last + 1)) !== null ) {
			$hset = array();        # the speaker who goes on keeps the whole span
			$tset = array("start" => sprintf("%.3f", $cs), "end" => sprintf("%.3f", $ce), "timing" => "estimated");
		};
		# which one starts first: the new one only when it has the earliest word (the first, or one earlier in time)
		$ns = isset($tset['start']) && is_numeric($tset['start']) ? (float)$tset['start'] : null;
		list($rs, $re) = se_items_span($rest);
		$ustart = se_attr($u, "start");
		$os = $hset ? ($rs !== null ? $rs : null) : (is_numeric($ustart) ? (float)$ustart : null);
		if ( $ns !== null && $os !== null && abs($ns - $os) > 0.0005 ) $newfirst = $ns < $os;
		else $newfirst = $idx[0] === 0;
		$who = trim($a['who'] ?? "");
		if ( $who !== "" ) {
			$old = se_attr($u, "who") ?? "";
			if ( substr($old, 0, 1) === "#" && substr($who, 0, 1) !== "#" ) $who = "#$who";
			$tset['who'] = $who;
		};
		$uc = se_id_counter($dom, "u", "u-");
		$ind = se_ws_before($u);
		$new = $u->cloneNode(false);
		se_u_fill($new, $moved, $trail, array("id" => se_new_id($uc)) + $tset);
		se_u_fill($u, $rest, $trail, $hset);
		se_u_insert($u, $new, $ind, $newfirst);
	};

	function se_op_merge ( $dom, $a ) {
		list($k, $u) = se_find_u($dom, $a['u']);
		$n = se_u_neighbour($dom, $k, 1);
		if ( empty($a['force']) && (se_attr($u, "who") ?? "") !== (se_attr($n, "who") ?? "") ) throw new Exception("the two utterances have different speakers");
		$s = $u->nextSibling;
		while ( $s && (se_is_ws($s)) ) $s = $s->nextSibling;
		if ( $s !== $n ) throw new Exception("there is other markup between the two utterances");
		se_unfold($u); se_unfold($n);
		list($items, $trail) = se_items($u); list($nitems, $ntrail) = se_items($n);
		$ctr = se_id_counter($dom, "tok", "w-");
		$all = se_join($items, se_adapt($dom, $nitems, $items, $ctr));
		$all[0]['lead'] = "";
		$set = se_u_times($u, $all);
		# where the words have no times (the utterances do), the merged utterance runs from the earlier start to the later end
		list($ws, $we) = se_items_span($all);
		foreach ( array("start" => array($ws, "min"), "end" => array($we, "max")) as $name => $how ) {
			if ( $how[0] !== null ) continue;
			$c = array();
			foreach ( array($u, $n) as $x ) { $v = se_attr($x, $name); if ( $v !== null && is_numeric($v) ) $c[] = (float)$v; };
			if ( !$c ) continue;
			$v = $how[1] === "min" ? min($c) : max($c); $old = se_attr($u, $name);
			if ( $old === null || !is_numeric($old) || abs((float)$old - $v) > 0.0005 ) $set[$name] = sprintf("%.3f", $v);
		};
		se_u_fill($u, $all, $ntrail, $set);
		# the second one goes, with the whitespace between the two
		while ( ($x = $n->previousSibling) && se_is_ws($x) ) $x->parentNode->removeChild($x);
		$n->parentNode->removeChild($n);
	};

	function se_op_number ( $dom, $a ) {
		$uc = se_id_counter($dom, "u", "u-");
		foreach ( se_utterances($dom) as $u ) if ( !$u->hasAttribute("id") ) $u->setAttribute("id", se_new_id($uc));
	};

	# One utterance with its words as plain text; false when it has no tokens
	function se_detok_u ( $u ) {
		list($items, $trail) = se_items($u); $any = false;
		foreach ( $items as $j => $it ) {
			if ( $it['node'] === null || !se_has_words($it) ) continue;
			$any = true;
			if ( $it['k'] === "tok" ) $items[$j] = se_make_word($it['text'], $it['lead']);
			else se_flatten($it['node']);
		};
		if ( $any ) se_u_fill($u, $items, $trail);
		return $any;
	};

	# One utterance of plain text as tokens; false when it has no plain words
	function se_tok_u ( $u, &$ctr ) {
		list($items, $trail) = se_items($u); $out = array(); $any = false;
		foreach ( $items as $it ) {
			if ( $it['k'] !== "word" ) { $out[] = $it; continue; };
			$any = true;
			foreach ( se_tokenize_text($u->ownerDocument, $it['text'], $ctr, $it['lead']) as $t ) $out[] = $t;
		};
		if ( $any ) se_u_fill($u, $out, $trail);
		return $any;
	};

	function se_who_is ( $u, $who ) { return ltrim(se_attr($u, "who") ?? "", "#") === ltrim($who, "#"); };

	function se_op_detok ( $dom, $a ) {
		list($k, $u) = se_find_u($dom, $a['u']);
		if ( !se_detok_u($u) ) throw new Exception("this utterance has no tokens");
	};

	function se_op_detok_who ( $dom, $a ) {
		$any = false;
		foreach ( se_utterances($dom) as $u ) if ( se_who_is($u, $a['who'] ?? "") && se_detok_u($u) ) $any = true;
		if ( !$any ) throw new Exception("this speaker has no tokenized utterances");
	};

	function se_op_tok ( $dom, $a ) {
		list($k, $u) = se_find_u($dom, $a['u']); $ctr = se_id_counter($dom, "tok", "w-");
		if ( !se_tok_u($u, $ctr) ) throw new Exception("this utterance is tokenized already");
	};

	function se_op_tok_who ( $dom, $a ) {
		$any = false; $ctr = se_id_counter($dom, "tok", "w-");
		foreach ( se_utterances($dom) as $u ) if ( se_who_is($u, $a['who'] ?? "") && se_tok_u($u, $ctr) ) $any = true;
		if ( !$any ) throw new Exception("this speaker has no plain-text utterances");
	};

	# Why an operation that needs a word cannot work on this item: a marked word says how to take the mark off
	function se_not_word ( $it ) {
		if ( $it['k'] === "del" ) return new Exception("this word is marked as " . ( $it['node']->getAttribute("reason") ?: "deleted" ) . ": take the mark off first (r for a repetition, e for a truncation)");
		return new Exception("this is not a word");
	};

	function se_op_accept ( $dom, $a ) {
		list($k, $u) = se_find_u($dom, $a['u']); list($items, $trail) = se_items($u);
		# one word (i), several (set: item numbers) or the whole utterance (all); only tokens can carry the mark
		if ( !empty($a['all']) ) {      # the mark goes on the utterance: its words are verified with it, none needs a mark of its own
			if ( !$u->getElementsByTagName("tok")->length ) throw new Exception("there are no words to verify here");
			foreach ( $u->getElementsByTagName("tok") as $t ) $t->removeAttribute("reviewed");
			$u->setAttribute("reviewed", "1"); return;
		};
		if ( isset($a['set']) && is_array($a['set']) ) $which = array_map('intval', $a['set']);
		else { $which = array(se_item_index($items, $a)); if ( !in_array($items[$which[0]]['k'], array("tok", "del"), true) ) throw se_not_word($items[$which[0]]); };
		$n = 0;
		foreach ( $which as $i ) {
			if ( !isset($items[$i]) ) continue;
			if ( $items[$i]['k'] === "tok" ) { $items[$i]['node']->setAttribute("reviewed", "1"); $n++; }
			else if ( $items[$i]['k'] === "del" ) foreach ( $items[$i]['node']->getElementsByTagName("tok") as $t ) { $t->setAttribute("reviewed", "1"); $n++; };       # a marked word: the words inside it
		};
		if ( !$n ) throw new Exception("there are no words to verify here");
	};

	function se_has_elements ( $n ) { foreach ( $n->childNodes as $c ) if ( $c instanceof DOMElement ) return true; return false; };
	function se_set_text ( $n, $text ) { while ( $n->firstChild ) $n->removeChild($n->firstChild); $n->appendChild($n->ownerDocument->createTextNode($text)); };

	# Edit the text of a word; with a space in it the word becomes several, sharing the time of the one
	# A sound or an event (<vocal>, <incident>) inside an utterance that is another speaker's own: an interviewer's "uhm" in the middle of the interviewee's turn.
	# The element gets its own @who (and the utterance stays whole); who "" (or the utterance's own speaker) takes it off again: the sound belongs to the utterance's speaker.
	function se_op_set_item_who ( $dom, $a ) {
		list($k, $u) = se_find_u($dom, $a['u']); list($items, $trail) = se_items($u);
		$it = $items[se_item_index($items, $a)];
		if ( !in_array($it['k'], array("vocal", "incident"), true) ) throw new Exception("only a sound or an event can have a speaker of its own: use extract (x) for words");
		$who = trim((string)($a['who'] ?? "")); $own = se_attr($u, "who") ?? "";
		if ( $who !== "" && substr($own, 0, 1) === "#" && substr($who, 0, 1) !== "#" ) $who = "#$who";
		if ( $who === "" || ltrim($who, "#") === ltrim($own, "#") ) { $it['node']->removeAttribute("who"); return; };
		$it['node']->setAttribute("who", $who);
	};

	# Mark words as a repetition or a truncation (reason "repetition" | "truncated" | "reformulation"), or take the mark off (reason ""): a word is wrapped in
	# <del reason="…"> and gets form="--" (it drops out of the normalized text), the way flexasr writes them; taking the mark off unwraps it and removes that form.
	# One word (i) or several (set: item numbers). Only tokens can be marked; a mark can be changed to another reason.
	function se_op_mark ( $dom, $a ) {
		list($k, $u) = se_find_u($dom, $a['u']); list($items, $trail) = se_items($u);
		$reason = (string)($a['reason'] ?? "");
		if ( $reason !== "" && !in_array($reason, array("repetition", "truncated", "reformulation"), true) ) throw new Exception("unknown mark: $reason");
		$which = isset($a['set']) && is_array($a['set']) ? array_map('intval', $a['set']) : array(se_item_index($items, $a));
		$n = 0;
		foreach ( $which as $i ) {
			if ( !isset($items[$i]) ) continue;
			$it = $items[$i]; $node = $it['node'];
			if ( $reason === "" ) { if ( $it['k'] === "del" ) { se_unwrap($node); $n++; }; continue; };
			if ( $it['k'] === "del" ) { $node->setAttribute("reason", $reason); $n++; }
			else if ( $it['k'] === "tok" ) {
				$del = $dom->createElement("del"); $del->setAttribute("reason", $reason);
				$node->parentNode->replaceChild($del, $node); $del->appendChild($node);
				if ( !$node->hasAttribute("form") ) $node->setAttribute("form", "--");
				$n++;
			};
		};
		if ( !$n ) throw new Exception($reason === "" ? "nothing here is marked" : "only words can be marked as a repetition or a truncation");
	};

	# An element taken out of the tree, its content left where it was; the form="--" that marking put on its words goes with it
	function se_unwrap ( $del ) {
		$parent = $del->parentNode;
		while ( $del->firstChild ) {
			$c = $del->firstChild;
			if ( $c instanceof DOMElement && $c->nodeName === "tok" && $c->getAttribute("form") === "--" ) $c->removeAttribute("form");
			$parent->insertBefore($c, $del);
		};
		$parent->removeChild($del);
	};

	function se_op_edit ( $dom, $a ) {
		list($k, $u) = se_find_u($dom, $a['u']); list($items, $trail) = se_items($u);
		$i = se_item_index($items, $a); $it = $items[$i];
		if ( $it['k'] === "del" ) {                     # a word marked as a repetition or a truncation: its text can be changed (it keeps the mark), not split
			$parts = preg_split('/\s+/u', trim($a['text'] ?? ""), -1, PREG_SPLIT_NO_EMPTY);
			if ( !$parts ) return se_op_delete($dom, $a);
			$toks = $it['node']->getElementsByTagName("tok");
			if ( $toks->length !== 1 ) throw new Exception("this marked passage has several words: take the mark off first");
			if ( count($parts) > 1 ) throw new Exception("a marked word cannot be split: take the mark off first (r or e)");
			$toks->item(0)->setAttribute("reviewed", "1"); se_set_text($toks->item(0), $parts[0]);
			return;
		};
		if ( !se_is_word($it) ) throw se_not_word($it);
		$parts = preg_split('/\s+/u', trim($a['text'] ?? ""), -1, PREG_SPLIT_NO_EMPTY);
		if ( !$parts ) return se_op_delete($dom, $a);
		$ctr = se_id_counter($dom, "tok", "w-"); $new = array();
		if ( $it['k'] === "word" ) {
			foreach ( $parts as $j => $t ) $new[] = se_make_word($t, $j ? " " : $it['lead']);
		} else {
			if ( se_has_elements($it['node']) ) throw new Exception("this word has markup inside it");
			$ts = $it['ts']; $total = max(1, array_sum(array_map('mb_strlen', $parts))); $cum = 0; $conf = se_item_attr($it, "conf");
			foreach ( $parts as $j => $t ) {
				$from = $cum; $cum += mb_strlen($t);
				$pts = $ts && $ts[0] !== null && $ts[1] !== null ? array($ts[0] + ($ts[1] - $ts[0]) * $from / $total, $ts[0] + ($ts[1] - $ts[0]) * $cum / $total) : $ts;
				if ( !$j ) {
					$node = $it['node'];
					if ( count($parts) > 1 && $pts ) $node->setAttribute("end", sprintf("%.3f", $pts[1]));
					$node->setAttribute("reviewed", "1");
					se_set_text($node, $t);
					$new[] = array("k" => "tok", "lead" => $it['lead'], "text" => $t, "id" => $it['id'], "ts" => $pts, "node" => $node);
				} else {
					$n = se_make_tok($dom, se_new_id($ctr), $t, $pts, $conf);
					$new[] = se_item_set_attr($n, "reviewed", "1");
				};
			};
		};
		array_splice($items, $i, 1, $new);
		se_u_fill($u, $items, $trail, se_u_times($u, $items));
	};

	function se_op_delete ( $dom, $a ) {
		list($k, $u) = se_find_u($dom, $a['u']); list($items, $trail) = se_items($u);
		$i = se_item_index($items, $a);
		array_splice($items, $i, 1);
		if ( $items && $i === 0 ) $items[0]['lead'] = "";
		se_u_replace($u, $items, $trail);
	};

	function se_op_insert ( $dom, $a ) {
		list($k, $u) = se_find_u($dom, $a['u']); list($items, $trail) = se_items($u);
		$i = (int)($a['i'] ?? 0);
		if ( $i < 0 || $i > count($items) ) throw new Exception("no such place");
		$parts = preg_split('/\s+/u', trim($a['text'] ?? ""), -1, PREG_SPLIT_NO_EMPTY);
		if ( !$parts ) throw new Exception("nothing to insert");
		$ctr = se_id_counter($dom, "tok", "w-"); $plain = $items && !se_tokenized($items); $new = array();
		foreach ( $parts as $j => $t ) $new[] = $plain ? se_make_word($t) : se_make_tok($dom, se_new_id($ctr), $t);
		$new[0]['lead'] = $i === 0 ? "" : " ";
		if ( $i === 0 && $items ) $items[0]['lead'] = " ";
		array_splice($items, $i, 0, $new);
		se_u_fill($u, $items, $trail, se_u_times($u, $items));
	};

	function se_op_merge_words ( $dom, $a ) {
		list($k, $u) = se_find_u($dom, $a['u']); list($items, $trail) = se_items($u);
		$i = se_item_index($items, $a);
		if ( !isset($items[$i + 1]) || !se_is_word($items[$i]) || $items[$i]['k'] !== $items[$i + 1]['k'] ) throw new Exception("there is no word to join this one with");
		$x = $items[$i]; $y = $items[$i + 1]; $text = $x['text'] . $y['text'];
		if ( $x['k'] === "word" ) $m = se_make_word($text, $x['lead']);
		else {
			if ( se_has_elements($x['node']) || se_has_elements($y['node']) ) throw new Exception("these words have markup inside them");
			$node = $x['node'];
			$ts = array($x['ts'][0] ?? null, $y['ts'][1] ?? ($x['ts'][1] ?? null));
			if ( $ts[1] !== null && $ts[1] !== ($x['ts'][1] ?? null) ) $node->setAttribute("end", sprintf("%.3f", $ts[1]));
			$cx = se_item_attr($x, "conf"); $cy = se_item_attr($y, "conf");
			if ( $cx !== null && $cy !== null && (float)$cy < (float)$cx ) $node->setAttribute("conf", $cy);
			$node->setAttribute("reviewed", "1");
			se_set_text($node, $text);
			$m = array("k" => "tok", "lead" => $x['lead'], "text" => $text, "id" => $x['id'], "ts" => $ts, "node" => $node);
		};
		array_splice($items, $i, 2, array($m));
		se_u_fill($u, $items, $trail, se_u_times($u, $items));
	};

	require_once(__DIR__ . "/spoken-edit-speakers.php");
?>
