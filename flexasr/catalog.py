"""The routing catalog: which model does what, for which language (dev/RESHAPE-2026-10.md §3.2).

flexasr hosts no models (§3.5b): an entry records only where a model comes from (source, pinned
revision, checksums), its licence and restrictions, and what it can do. Entries come from, in order
(later ones override earlier ones by id): flexasr's own built-in providers (``catalog/builtins.json``),
the shared models repository (models_repo.py; when unreachable: the cached copy, else the bundled
``catalog/registry-snapshot.json``), then ``~/.flexasr/catalog/*.json``.

Routing (:func:`choose`) picks, per stage, the best entry whose provider is usable on this machine:
verbatim entries first when verbatim is asked, entries marked ``preferred`` for the language, language-specific
entries before "*", restricted (e.g. non-commercial) entries only when allowed, then by ``priority``; the user's own
preference (``flexasr config --set-prefer``) wins when it can run. The machinery (layers, candidates with their
reasons, the choice, preferences) is flexitools-core's; the ASR fields, the devices and the ranking are flexasr's.
"""

from __future__ import annotations

import json
from dataclasses import dataclass, field
from pathlib import Path
from typing import Any, Optional

from flexitools_core import catalog as core
from flexitools_core import prefs
from flexitools_core.catalog import NoChoice  # noqa: F401

from . import langs, models_repo
from .hardware import Hardware, detect
from .home import _home, user_dir  # noqa: F401  (re-exported)
from .providers.base import Availability, availability
from .registry import Registered, all_providers

BUNDLED = Path(__file__).parent / "catalog"


@dataclass
class Entry(core.Entry):
    """flexitools-core's entry (id, task, provider, source, revision, licence, restricted, languages, priority, preferred, options, note, warning ...)
    with what ASR adds."""
    sha256: dict[str, str] = field(default_factory=dict)
    licence_note: str = ""                    # shown before the first download (e.g. training-data terms)
    gated: bool = False
    modes: list[str] = field(default_factory=lambda: ["clean"])
    timestamps: Optional[str] = None
    devices: Optional[list[str]] = None       # narrows the provider's devices (e.g. VRAM needs)
    size_mb: Optional[int] = None             # download size (the router skips models that cannot fit)
    scores: list[dict[str, Any]] = field(default_factory=list)


def _read(f: Path) -> list[dict[str, Any]]:
    return core.read_layer(f)


def _shared(use_remote: bool) -> list[dict[str, Any]]:
    """Entries from the shared models repository, or the bundled snapshot of it."""
    got = models_repo.asr_entries() if use_remote else None
    return got if got is not None else _read(BUNDLED / "registry-snapshot.json")


def _prepare(e: dict[str, Any]) -> dict[str, Any]:
    e["languages"] = [x if x == "*" else langs.norm(x) for x in e.get("languages", ["*"])]
    return e


def load(extra_dirs: Optional[list[Path]] = None, use_remote: bool = True) -> dict[str, Entry]:
    return core.load(Entry, BUNDLED / "builtins.json", user_dir() / "catalog", extra_dirs, shared=[_shared(use_remote)], prepare=_prepare)


@dataclass
class Choice(core.Choice):
    task: str = ""
    device: str = "cpu"


def _device(e: Entry, reg: Optional[Registered], hw: Hardware) -> Optional[str]:
    if reg is None or reg.error:
        return None
    devs = tuple(d for d in reg.spec.devices if not e.devices or d in e.devices)
    return hw.best(devs)


def _rank(e: Entry, task: str, lang: Optional[str], mode: str) -> tuple:
    return (1 if (task != "transcribe" or mode in e.modes) else 0,   # wanted mode first (transcription only)
            1 if e.preferred_for(lang) else 0,
            1 if lang and lang in e.languages else 0,                 # language-specific before "*"
            e.priority)


def _extra_why(e: Entry, lang: Optional[str], hw: Hardware, providers: dict, word_times: bool) -> list[str]:
    why = []
    reg = providers.get(e.provider)
    if reg is not None and not reg.error and availability(reg.spec, hw).usable and _device(e, reg, hw) is None:
        why.append("needs " + "/".join(e.devices or reg.spec.devices))
    elif reg is not None and not reg.error and availability(reg.spec, hw).usable and e.covers(lang):
        from .space import shortfall

        lack = shortfall(e)
        if lack:
            why.append(lack)
    if word_times and e.timestamps != "word":
        why.append("gives no word times (needed to time a transcript)")
    return why


def candidates(task: str, lang: Optional[str], mode: str, hw: Hardware, allow_restricted: bool,
               entries: dict[str, Entry], providers: dict[str, Registered], word_times: bool = False):
    """All entries for ``task`` with whether they can be used here, best first: (rank, entry, provider, availability with its device, reasons)."""
    out = []
    for r, e, reg, why in core.candidates(task, lang, allow_restricted, entries, providers, rank=lambda e: _rank(e, task, lang, mode),
                                          extra_why=lambda e: _extra_why(e, lang, hw, providers, word_times)):
        dev = _device(e, reg, hw) if not why else None
        out.append((r, e, reg, Availability(not why, "; ".join(why), dev) if reg is not None and not reg.error else None, why))
    return out


def model_option(provider: Optional[str]) -> Optional[str]:
    reg = all_providers().get(provider or "")
    return (reg.spec.model_option or None) if reg else None


def route(value: str, entries: dict[str, Entry], task: Optional[str] = None) -> tuple[Optional[str], Optional[str], dict]:
    """A `TASK=BACKEND[:MODEL]` value or a preference -> (provider, catalog id, options); with ``task``, only that task's entries count as ids."""
    if task:
        entries = {k: v for k, v in entries.items() if v.task == task}
    backend, model_id, model_val = prefs.resolve(value, entries)
    opts = {}
    if model_val:
        opt = model_option(backend)
        if not opt:
            raise ValueError(f"{value}: {model_val!r} is not a catalog id of this task, and provider {backend!r} takes no model option (see `flexasr info models`)")
        opts[opt] = model_val
    return (None if model_id else backend), model_id, opts


def preference(task: str, lang: Optional[str], mode: str, entries: dict[str, Entry]):
    """The user's own preference for the task, language and mode (config.json `prefer`): (key, provider, catalog id, options), or None."""
    hit = prefs.lookup(prefs.get_all(_home), task, lang, mode)
    if not hit:
        return None
    try:
        return (hit[0], *route(hit[1], entries, task))
    except ValueError:
        return None


def _gated(e: Entry) -> str:
    if not e.gated:
        return ""
    from .access import check

    acc = check(e)
    return "" if acc.ok else acc.reason


def choose(task: str, lang: Optional[str], mode: str = "clean", *, hw: Optional[Hardware] = None,
           allow_restricted: bool = False, provider: Optional[str] = None, model: Optional[str] = None,
           entries: Optional[dict[str, Entry]] = None, word_times: bool = False, use_prefs: bool = True) -> Choice:
    """The entry (and provider, device) to use for one stage. ``provider`` / ``model`` override; otherwise the user's preference wins when it can run.
    ``word_times``: only entries that give word times (to time an existing transcript)."""
    hw = hw or detect()
    entries = entries if entries is not None else load()
    providers = all_providers()
    pref = preference(task, lang, mode, entries) if use_prefs and not (provider or model) else None

    def notes(e: Entry) -> list[str]:
        if task == "transcribe" and mode == "verbatim" and "verbatim" not in e.modes:
            return [f"no usable verbatim {task} model for {lang or 'this language'}: {e.id} produces normalized text (fillers may be dropped)"]
        return []

    try:
        ch = core.choose(task, lang, entries, providers, allow_restricted=allow_restricted, given=pref[3] if pref else None,
                         provider=provider, model=model, rank=lambda e: _rank(e, task, lang, mode),
                         extra_why=lambda e: _extra_why(e, lang, hw, providers, word_times), notes=notes,
                         prefer_model=pref[2] if pref else None, prefer_provider=pref[1] if pref and not pref[2] else None,
                         prefer_label=f"{pref[0]}={prefs.get_all(_home).get(pref[0])}" if pref else None,
                         late_check=_gated, say_skipped=True)
    except NoChoice as e:
        msg = str(e)
        msg = msg.replace(f"no catalog entry {model!r} for {task}", f"no catalog entry {model!r} for task {task}")
        msg = msg.replace(f"no catalog entry for engine {provider!r}", f"no catalog entry for provider {provider!r} and task {task}")
        raise NoChoice(msg.replace(f"no usable {task} engine for language {lang}:", f"no usable {task} model for language {lang}, mode {mode}:", 1)) from None
    opts = dict(pref[3]) if pref and ch.notes and ch.notes[0].startswith("your preference:") else {}
    return Choice(ch.provider, ch.entry, ch.notes, opts, task=task, device=_device(ch.entry, ch.provider, hw) or "cpu")
