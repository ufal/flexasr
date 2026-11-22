"""flexasr's per-user directory (``~/.flexasr``, or ``$FLEXASR_HOME``) and its config.json (flexitools-core's Home, for this tool)."""

from __future__ import annotations

from flexitools_core.home import Home

_home = Home("flexasr")
user_dir = _home.dir
load_config = _home.config
