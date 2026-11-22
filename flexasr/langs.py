"""Language codes: ISO 639-3 inside, ISO 639-1 and names at the edges (flexitools-core's langs).

Codes and names come from ``resources/languages.json`` in the shared models repository (the table flexipipe uses), so "nl", "nld", "dut", "Dutch" and
"Nederlands" all resolve to ``nld``; when it cannot be reached (nor is cached), core's built-in table of ISO 639-1 codes is used.
"""

from __future__ import annotations

from functools import lru_cache
from typing import Optional

from flexitools_core import langs as _core


@lru_cache(maxsize=1)
def table() -> _core.Table:
    try:
        from .models_repo import languages

        rows = languages()
    except Exception:
        rows = None
    _core.use_rows(rows or [])
    return _core.table()


def norm(code: Optional[str]) -> Optional[str]:
    table()
    return _core.norm(code)


def iso1(code: Optional[str]) -> Optional[str]:
    table()
    return _core.iso1(code)


def name(code: Optional[str]) -> Optional[str]:
    table()
    return _core.name(code)
