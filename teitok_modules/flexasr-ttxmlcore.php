<?php
	// Finding ttxmlcore, TEITOK's XML access for large files: in the layers, like any other TEITOK file (project, group, site, modules, common: tt_find),
	// or, outside TEITOK (the tests, a script), in the same folders by their environment variables (TT_GROUP, TT_SHARED, TT_MODULES, TT_ROOT's common).
	if ( !function_exists("fa_ttxmlcore") ) {
		function fa_ttxmlcore () {
			global $ttroot;
			if ( class_exists("TTXMLCore") ) return true;
			$f = function_exists("tt_find") ? tt_find("Sources", "ttxmlcore.php") : "";
			if ( !$f ) foreach ( array(getenv("TT_GROUP"), getenv("TT_SHARED"), getenv("TT_MODULES"), ( $ttroot ?? getenv("TT_ROOT") ) ? rtrim($ttroot ?? getenv("TT_ROOT"), "/") . "/common" : "") as $d ) {
				if ( $d && is_file(rtrim($d, "/") . "/Sources/ttxmlcore.php") ) { $f = rtrim($d, "/") . "/Sources/ttxmlcore.php"; break; };
			};
			if ( !$f ) return false;
			require_once($f);
			return true;
		};
	};
?>
