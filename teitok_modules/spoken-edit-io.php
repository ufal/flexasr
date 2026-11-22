<?php
	// spoken-edit: finding the document and writing it back. The engine (cache of results, backup, write in place, the refusal of a stale save) is
	// flexitools's (flexitools-edit.php); what is spoken-edit's own is the operations (spoken-edit-ops.php).

	require_once(__DIR__ . "/spoken-edit-model.php");
	se_core("flexitools-edit.php");

	function se_engine () { return array('apply' => 'se_apply', 'cache' => 'spoken-edit', 'code' => array(__DIR__, 'spoken-edit-*.php'), 'keep' => 6); };

	function se_path ( $cid ) { return ft_path($cid); };
	function se_run ( $path, $ops, $hash ) { return ft_run(se_engine(), $path, $ops, $hash); };
	function se_save ( $path, $ops, $hash ) { return ft_save(se_engine(), $path, $ops, $hash); };
?>
