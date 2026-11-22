"""The shared models repository (ufal/flexipipe-models, to become flexitools-models), as flexasr uses it (flexitools-core's ModelsRepo).

ASR model entries live in ``registries/asr/<provider>.json`` (listed in ``registries/asr/index.json``), in flexipipe's registry structure, and language names
and codes in ``resources/languages.json``. The base URL is ``models_repo`` in ``~/.flexasr/config.json`` or ``$FLEXASR_MODELS_REPO``.
"""

from __future__ import annotations

from typing import Any, Optional

from flexitools_core.modelsrepo import DEFAULT, SOURCES, ModelsRepo, from_entry, registry_entries, to_entry  # noqa: F401

from .home import _home

ASR_DIR = "registries/asr"
_repo = ModelsRepo(_home, "asr")
base_url = _repo.base_url


def asr_entries(base: Optional[str] = None) -> Optional[list[dict[str, Any]]]:
    """All ASR entries from the shared repository, or None when it cannot be reached (nor is cached)."""
    return _repo.entries(base)


def languages(base: Optional[str] = None) -> Optional[list[dict[str, Any]]]:
    return _repo.languages(base)
