"""Finding providers: built-in modules and the ``flexasr.providers`` entry point group (flexitools-core's Registry, for this tool), with the device each can use."""

from __future__ import annotations

from typing import Optional

from flexitools_core.backends import Registered, Registry  # noqa: F401

from .hardware import Hardware, detect
from .providers.base import Availability, Provider, ProviderSpec, availability  # noqa: F401

_registry = Registry("flexasr", "flexasr.providers")

register = _registry.register
all_providers = _registry.all
get = _registry.get
_extra = _registry._extra          # the run-time registrations (the tests clear them)


def status(hw: Optional[Hardware] = None) -> list[tuple[Registered, Availability]]:
    """Every provider with whether it can run here (and why not), and on which device."""
    hw = hw or detect()
    out = []
    for r in sorted(all_providers().values(), key=lambda r: r.spec.name):
        out.append((r, Availability(False, r.error) if r.error else availability(r.spec, hw)))
    return out
