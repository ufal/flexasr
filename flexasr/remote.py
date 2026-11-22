"""Fetch a JSON file from an http(s) or file URL, with a local cache in ~/.flexasr/cache (flexitools-core's remote, for this tool).

Used for the shared models repository (registries, languages.json): a fresh cached copy is used as is (a day); otherwise the URL is fetched and cached, and
when that fails a stale cached copy is used. None when there is nothing at all, so callers fall back to bundled data.
"""

from __future__ import annotations

from pathlib import Path
from typing import Any, Optional

from flexitools_core import remote as _core

from .home import _home

MAX_AGE = _core.MAX_AGE
REFRESH = False          # --refresh-cache: ignore the cached copies this time (also $FLEXASR_REFRESH_CACHE)


def cache_dir() -> Path:
    return _home.dir() / "cache"


def _cache_path(url: str) -> Path:
    return _core.cache_path(_home, url)


def fetch_json(url: str, max_age: float = MAX_AGE, timeout: float = 10.0) -> Optional[Any]:
    """The JSON at ``url`` (cached for ``max_age`` seconds; local files are always read directly)."""
    return _core.fetch_json(_home, url, max_age, timeout, refresh_now=REFRESH)
