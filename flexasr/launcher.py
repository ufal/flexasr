"""``flexasr install wrapper``: a plain ``flexasr`` command that works whichever Python is active (flexitools_core.launcher, for this tool)."""

from __future__ import annotations

from pathlib import Path
from typing import Callable, Optional

from flexitools_core import launcher as _l

NAME = "flexasr"
MARK = _l.mark(NAME)


def script(venv: Path) -> str:
    return _l.script(NAME, venv)


def default_dir() -> Path:
    return _l.default_dir()


def install(path: Optional[str] = None, venv: Optional[str] = None, force: bool = False, out: Callable[[str], None] = print) -> int:
    return _l.install(NAME, path, venv, force, out)
