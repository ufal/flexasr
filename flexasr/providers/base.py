"""Stage contracts and provider capabilities (dev/RESHAPE-2026-10.md §3.0).

A *provider* fulfils one or more stage contracts. The pipeline only knows the contracts below; it never
names a model. A provider declares what it can do in a :class:`ProviderSpec`; the router (catalog.py)
chooses among the providers that are usable on this machine.

Providers are found in ``flexasr.providers.*`` (modules with a ``PROVIDER`` attribute) and in the entry
point group ``flexasr.providers`` — so a provider can be a separate package.
"""

from __future__ import annotations

from dataclasses import dataclass, field
from typing import TYPE_CHECKING, Any, Optional

from flexitools_core import backends as _core
from flexitools_core.backends import Provider as _CoreProvider, installed  # noqa: F401

if TYPE_CHECKING:  # pragma: no cover
    import numpy as np

    from ..catalog import Entry
    from ..doc import Doc, Turn, Utterance

STAGES = ("diarize", "transcribe", "align")


@dataclass(frozen=True)
class ProviderSpec(_core.ProviderSpec):
    """flexitools-core's spec (name, tasks, requires, programs, probe, install fields ...) with what ASR adds: the model family, languages, modes,
    timestamps and the devices it can run on."""
    kind: str = "asr"
    family: str = ""                            # model family it can run, e.g. "whisper-ct2"
    languages: tuple[str, ...] = ("*",)         # ISO 639-3, "*" = any (the model may narrow it)
    modes: tuple[str, ...] = ("clean",)         # clean | verbatim (what the provider itself can do)
    timestamps: str = "none"                    # transcribe: word | segment | none
    devices: tuple[str, ...] = ("cpu",)         # where it can run
    needs_token: bool = False                   # e.g. gated Hugging Face models


@dataclass
class Availability(_core.Availability):
    device: Optional[str] = None


def availability(spec: ProviderSpec, hardware) -> Availability:
    """Can this provider run here (flexitools-core's checks: modules, programs, probe), and on which device? (``reason`` says why not.)"""
    base = _core.availability(spec)
    if not base.usable:
        return Availability(False, base.reason)
    device = hardware.best(getattr(spec, "devices", ("cpu",)))
    if device is None:
        return Availability(False, "needs " + " or ".join(d.upper() for d in spec.devices))
    return Availability(True, "", device)


@dataclass
class Context(_core.Context):
    """What a provider gets (flexitools-core's Context: entry, options, language, workdir) plus the device, the mode and a Hub token."""

    device: str = "cpu"
    mode: str = "clean"
    token: Optional[str] = None


class Provider(_CoreProvider):
    spec: ProviderSpec


class Diarizer(Provider):
    def diarize(self, audio: "np.ndarray", sr: int, doc: "Doc",
                num_speakers: Optional[int] = None,
                min_speakers: Optional[int] = None,
                max_speakers: Optional[int] = None) -> tuple[list["Turn"], list["Turn"]]:
        """Return (full turns, which may overlap; exclusive turns, one speaker at a time)."""
        raise NotImplementedError


class Transcriber(Provider):
    def transcribe(self, audio: "np.ndarray", sr: int, doc: "Doc") -> list["Utterance"]:
        """Utterances with words. Word times may be None when ``spec.timestamps`` is not "word";
        the align stage then fills them in."""
        raise NotImplementedError


class Aligner(Provider):
    def align(self, audio: "np.ndarray", sr: int, doc: "Doc") -> None:
        """Set (or improve) word start/end times in ``doc`` in place, keeping the words."""
        raise NotImplementedError


CONTRACTS = {"diarize": Diarizer, "transcribe": Transcriber, "align": Aligner}
