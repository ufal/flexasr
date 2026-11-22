"""Command line: run, stage, write, info (backends, models, languages), models, config, install, setup."""

from __future__ import annotations

import argparse
import json
import logging
import sys
from pathlib import Path

from . import __version__, catalog, langs
from .doc import Doc
from .hardware import detect
from .home import user_dir
from .pipeline import ALL_STAGES, Settings, load_config, run
from .registry import status
from .writers import teitok


def _kv(items, what):
    out = {}
    for it in items or []:
        if "=" not in it:
            raise SystemExit(f"--{what} expects stage=value, got {it!r}")
        k, v = it.split("=", 1)
        out[k.strip()] = v.strip()
    return out


def _opts(items):
    out: dict[str, dict] = {}
    for it in items or []:
        k, _, v = it.partition("=")
        stage, _, key = k.partition(".")
        if not key:
            raise SystemExit(f"--opt expects stage.key=value, got {it!r}")
        try:
            val = json.loads(v)
        except json.JSONDecodeError:
            val = v
        out.setdefault(stage, {})[key] = val
    return out


def _routes(a, providers: dict, models: dict, options: dict) -> None:
    """--task-backend TASK=BACKEND[:MODEL] (flexipipe's spelling; --route the same) into the stage overrides."""
    from flexitools_core import prefs

    try:
        routes = prefs.parse_routes(getattr(a, "task_backend", None))
    except ValueError as e:
        raise SystemExit(str(e))
    if not routes:
        return
    entries = catalog.load()
    for task, (backend, model) in routes.items():
        if task not in ("diarize", "transcribe", "align"):
            raise SystemExit(f"--task-backend {task}=...: only diarize, transcribe and align choose a backend")
        try:
            prov, mid, opts = catalog.route(backend + (f":{model}" if model else ""), entries, task)
        except ValueError as e:
            raise SystemExit(f"--task-backend: {e}")
        if mid:
            models[task] = mid
        if prov:
            providers[task] = prov
        for k, v in opts.items():
            options.setdefault(task, {}).setdefault(k, v)


def _settings(a) -> Settings:
    cfg = load_config()
    providers, models, options = _kv(a.provider, "provider"), _kv(a.model, "model"), _opts(a.opt)
    _routes(a, providers, models, options)
    smap = json.loads(Path(a.speaker_map).read_text(encoding="utf-8")) if getattr(a, "speaker_map", None) else {}
    mn = mx = None
    if a.speakers and "-" in a.speakers:
        lo, hi = a.speakers.split("-", 1)
        mn, mx = int(lo), int(hi)
    num = int(a.speakers) if a.speakers and "-" not in a.speakers else None
    return Settings(
        language=a.lang, mode=a.mode,
        allow_restricted=a.allow_restricted or bool(cfg.get("allow_restricted")),
        providers=providers, models=models, options=options,
        num_speakers=num, min_speakers=mn, max_speakers=mx, speaker_map=smap,
        untokenized_roles=tuple(r for r in (a.untokenized_roles or "").split(",") if r),
        split_gap=a.split_gap, snap_boundaries=not a.no_snap, snap_shift=a.snap_shift, interviewer=a.interviewer,
        keep_dir=Path(a.keep) if a.keep else None,
    )


def _common(p):
    p.add_argument("-l", "--lang", help="language (ISO 639-3 or 639-1); default: detected")
    p.add_argument("--mode", choices=("clean", "verbatim"), default="clean",
                   help="verbatim keeps disfluencies (TEITOK spoken encoding)")
    p.add_argument("--speakers", help="number of speakers, or a range like 2-4")
    p.add_argument("--speaker-map", help="JSON: diarization label → {id, name, role}")
    p.add_argument("--untokenized-roles", help="roles transcribed without <tok>s, e.g. interviewer")
    p.add_argument("--interviewer", choices=("first", "second", "least", "most"),
                   help="which speaker is the interviewer (transcribed without <tok>s): the first or second to speak, or "
                        "the one who speaks least / most")
    p.add_argument("--split-gap", type=float, default=2.0, metavar="SECONDS",
                   help="start a new utterance after a pause longer than this (default 2.0)")
    p.add_argument("--no-snap", action="store_true",
                   help="keep the diarizer's speaker changes as they are (default: move each to the nearest pause or sentence end)")
    p.add_argument("--snap-shift", type=float, default=1.5, metavar="SECONDS",
                   help="how far a speaker change may be moved (default 1.5)")
    p.add_argument("--task-backend", "--route", dest="task_backend", action="append", metavar="TASK=BACKEND[:MODEL]",
                   help="the provider (and model) of a stage, as flexipipe's --task-backend: transcribe=faster-whisper:faster-whisper-small, "
                        "diarize=pyannote (repeatable; wins over your preferences and the router)")
    p.add_argument("--provider", action="append", help="stage=provider (override the router)")
    p.add_argument("--model", action="append", help="stage=catalog-id (override the router)")
    p.add_argument("--opt", action="append", help="stage.key=value provider option (JSON values)")
    p.add_argument("--allow-restricted", action="store_true",
                   help="allow models with restricted licences (e.g. non-commercial); see `flexasr models`")
    p.add_argument("--keep", help="directory to save the intermediate document after every stage")


def main(argv=None):
    ap = argparse.ArgumentParser(prog="flexasr", description="Modular ASR pipeline for TEITOK corpora")
    ap.add_argument("--version", action="version", version=f"flexasr {__version__}")
    ap.add_argument("-v", "--verbose", action="store_true")
    sub = ap.add_subparsers(dest="cmd", required=True)

    p = sub.add_parser("run", help="audio → TEITOK XML (or the intermediate JSON); a TEITOK transcript → the same file with word times")
    p.add_argument("audio", help="the audio, or an existing TEITOK transcript (.xml) to add word times to")
    p.add_argument("--audio", dest="audio_file", metavar="FILE",
                   help="with a transcript: its audio (default: the media file named in its header)")
    p.add_argument("-o", "--output", help="output file (.xml: TEITOK, .json: intermediate document); with a transcript "
                                          "as input, the transcript with times (the input itself needs --force)")
    p.add_argument("--media-url", help="media url in the TEI header (default: Audio/<file name>)")
    p.add_argument("--force", action="store_true", help="replace the output file if it exists (never done by default: it may hold corrections)")
    _common(p)

    p = sub.add_parser("stage", help="run stages on a saved intermediate document")
    p.add_argument("doc", help="intermediate JSON (flexasr-doc/1)")
    p.add_argument("stages", help=f"comma-separated, from: {','.join(ALL_STAGES)}")
    p.add_argument("-o", "--output", required=True)
    p.add_argument("--force", action="store_true", help="replace the output file if it exists")
    _common(p)

    p = sub.add_parser("write", help="intermediate JSON → TEITOK XML")
    p.add_argument("doc")
    p.add_argument("-o", "--output", required=True)
    p.add_argument("--media-url", help="media url in the TEI header (default: Audio/<file name>)")
    p.add_argument("--force", action="store_true", help="replace the output file if it exists")

    p = sub.add_parser("info", help="`info` / `info backends`: hardware, and which providers can run here (and why not); `info models`: every model for a "
                                    "language (installed? downloaded? how big?); `info languages`: the languages with models of their own")
    p.add_argument("what", nargs="?", choices=("backends", "models", "languages"), default="backends")
    p.add_argument("-l", "--lang", "--language", dest="lang", help="with models: the language (code or name)")
    p.add_argument("--mode", choices=("clean", "verbatim"), default="clean", help="with models: which mode the router chooses for")
    p.add_argument("--backend", help="with models: only this provider's models")
    p.add_argument("--task", choices=("diarize", "transcribe", "align"), help="with models: only this task")
    p.add_argument("--sort", choices=("state", "backend", "model", "task"), default="state", help="with models: the order (default: ready first)")
    p.add_argument("--installed", action="store_true", help="with models: only what can run here now, without a download")
    p.add_argument("--output-format", choices=("table", "json"), default="table")
    p.add_argument("--json", action="store_true", help="the same as --output-format json")
    p.add_argument("--allow-restricted", action="store_true")

    p = sub.add_parser("config", help="your own settings: which provider and model to use per task, language and mode (`--set-prefer`); without options: show them")
    p.add_argument("--set-prefer", action="append", default=[], metavar="TASK[:LANG[:MODE]]=BACKEND[:MODEL]",
                   help="e.g. transcribe:ces=onnx-asr:parakeet-tdt-0.6b-v3, transcribe:*:verbatim=crisperwhisper2-turbo, diarize=pyannote "
                        "(LANG * = any language); used instead of the router's choice when it can run, `--task-backend` on a run still wins")
    p.add_argument("--unset-prefer", action="append", default=[], metavar="KEY", help="remove a preference (its key as `flexasr config` shows it)")
    p.add_argument("--output-format", choices=("table", "json"), default="table")

    p = sub.add_parser("install", help="`install wrapper`: the `flexasr` command (a launcher that works whichever Python is active); `install NAME ...` "
                                       "(or `install backend NAME`): a provider from `info backends` that is not installed (as `flexipipe install spacy`); "
                                       "`install model ID`: a catalog model downloaded now (gated ones say what access they need), as `flexasr setup ID`")
    p.add_argument("what", nargs="+", metavar="wrapper|NAME|model")
    p.add_argument("--dry-run", action="store_true", help="show what would be done, do nothing")
    p.add_argument("--path", help="the folder for the command (default: /usr/local/bin if writable, else ~/.local/bin)")
    p.add_argument("--venv", help="the virtual environment it runs (default: the one this is run from)")
    p.add_argument("--force", action="store_true", help="replace a file or link of that name that was not made by this command")

    p = sub.add_parser("setup", help="guided access to a gated model (account, token, conditions), then download")
    p.add_argument("model", help="catalog id, e.g. pyannote-community-1")
    p.add_argument("--check", action="store_true", help="only report what is missing (no questions)")
    p.add_argument("--no-download", action="store_true")

    p = sub.add_parser("models", help="catalog entries, and what the router would choose")
    p.add_argument("--task")
    p.add_argument("-l", "--lang")
    p.add_argument("--mode", choices=("clean", "verbatim"), default="clean")
    p.add_argument("--json", action="store_true", help="machine-readable (entries, usability, choices)")
    p.add_argument("--allow-restricted", action="store_true")

    for name in ("run", "stage", "info", "models", "setup", "install"):          # the commands that read the models registry
        sub.choices[name].add_argument("--refresh-cache", action="store_true",
                                       help="ignore the cached copy of the models registry (it is kept for a day)")

    a = ap.parse_args(argv)
    if a.cmd == "install" and a.what == ["wrapper"]:
        from .launcher import install

        return install(a.path, a.venv, a.force)
    if a.cmd == "install" and a.what[0] != "model":
        return _install_backends([w for w in a.what if w != "backend"], a.dry_run)
    if a.cmd == "config":
        return _config(a)
    if getattr(a, "refresh_cache", False):
        from . import remote

        remote.REFRESH = True
    logging.basicConfig(level=logging.DEBUG if a.verbose else logging.INFO, format="%(message)s")
    from .cache import setup as setup_cache

    mdir = setup_cache(load_config())        # downloads go to models_dir (before model libraries load)

    if a.cmd == "install":
        return _install_models(a.what[1:], a.dry_run)
    if a.cmd == "info" and a.what == "models":
        return _models_info(a)
    if a.cmd == "info" and a.what == "languages":
        return _languages(a)
    if a.cmd == "info" and (a.json or a.output_format == "json"):
        from flexitools_core import install as ins

        hw = detect()
        print(json.dumps({"version": __version__, "devices": list(hw.devices), "models_dir": str(mdir) if mdir else None,
                          "backends": [{"name": r.spec.name, "kind": r.spec.kind, "tasks": list(r.spec.tasks), "usable": av.usable, "reason": av.reason,
                                        "device": getattr(av, "device", None), "description": r.spec.description,
                                        "installable": bool(ins.plan(r.spec, user_dir())), "instructions": r.spec.install_instructions}
                                       for r, av in status(hw)]}, ensure_ascii=False, indent=1))
        return 0
    if a.cmd == "info":
        from flexitools_core import install as ins

        hw = detect()
        print(f"flexasr {__version__}; devices: {', '.join(hw.devices)}"
              + (f" (CUDA {hw.cuda_vram_gb} GB)" if hw.cuda_vram_gb else "")
              + f"; models: {mdir or 'library defaults (set models_dir)'}")
        from . import models_repo

        reached = models_repo.asr_entries() is not None
        print(f"model registry: {models_repo.base_url()}"
              + ("" if reached else " (not reachable: using the bundled snapshot)"))
        for r, av in status(hw):
            mark = "ok " if av.usable else "-- "
            where = f"on {av.device}" if av.usable else av.reason
            hint = f"  -> flexasr install {r.spec.name}" if not av.usable and not r.error and ins.plan(r.spec, user_dir()) else ""
            print(f"  {mark}{r.spec.name:16} {','.join(r.spec.tasks):12} {where}{hint}")
        print("models keep their own licences; some are restricted (non-commercial): `flexasr models`")
        return 0

    if a.cmd == "models" and a.json:
        from .models_report import report

        print(json.dumps(report(a.lang, a.mode, a.allow_restricted, a.task), ensure_ascii=False, indent=1))
        return 0

    if a.cmd == "models":
        entries = catalog.load()
        lang = langs.norm(a.lang)
        for e in sorted(entries.values(), key=lambda e: (e.task, -e.priority)):
            if a.task and e.task != a.task:
                continue
            flags = [f for f in (("restricted: " + ",".join(e.restricted)) if e.restricted else "",
                                 "gated" if e.gated else "",
                                 ("warning: " + e.warning) if e.warning else "",
                                 "" if e.licence_verified else "licence unverified") if f]
            print(f"{e.task:10} {e.id:26} {e.licence or '?':18} {','.join(e.languages):12} "
                  f"{','.join(e.modes):15} {'; '.join(flags)}")
        print()
        for task in ("diarize", "transcribe", "align"):
            if a.task and task != a.task:
                continue
            try:
                ch = catalog.choose(task, lang, a.mode, allow_restricted=a.allow_restricted, entries=entries)
                print(f"{task}: {ch.entry.id if ch.entry else ch.provider.spec.name} on {ch.device}"
                      + (f"  ({'; '.join(ch.notes)})" if ch.notes else ""))
            except catalog.NoChoice as e:
                print(f"{task}: none usable — {e}")
        return 0

    if a.cmd == "setup":
        from . import access

        entries = catalog.load()
        if a.model not in entries:
            raise SystemExit(f"unknown catalog id {a.model!r}; see `flexasr models`")
        ok = access.setup(entries[a.model], interactive=not a.check, download=not (a.no_download or a.check))
        return 0 if ok else 1

    out_path = getattr(a, "output", None)
    if out_path and Path(out_path).exists() and not getattr(a, "force", False):
        raise SystemExit(f"{out_path} exists and is not replaced (it may hold corrections); use --force, or another name")

    if a.cmd == "write":
        doc = Doc.from_json(Path(a.doc).read_text(encoding="utf-8"))
        _write(doc, a.output, a.media_url)
        return 0

    s = _settings(a)
    if a.cmd == "run" and a.audio.lower().endswith(".xml"):
        from .readers import teitok as transcript

        doc = transcript.read(a.audio, a.audio_file)
        doc = run(doc.audio.path, s, doc=doc)
    elif a.cmd == "run":
        doc = run(a.audio, s)
    else:
        doc = Doc.from_json(Path(a.doc).read_text(encoding="utf-8"))
        doc = run(doc.audio.path, s, stages=tuple(x for x in a.stages.split(",") if x), doc=doc)
    out = a.output
    if not out:
        print(doc.to_json())
    elif out.endswith(".json"):
        Path(out).write_text(doc.to_json(), encoding="utf-8")
    else:
        _write(doc, out, getattr(a, "media_url", None))
    return 0


def _install_backends(names: list[str], dry_run: bool) -> int:
    """`flexasr install NAME ...`: pip into this Python, as the provider's spec says (flexitools-core's install)."""
    from flexitools_core import install as ins

    from .registry import all_providers

    known, bad = all_providers(), 0
    if not names:
        print("install NAME: a provider from `flexasr info backends`, e.g. flexasr install faster-whisper")
        return 1
    for n in names:
        prov = known.get(n)
        if prov is None or prov.error:
            print(f"{n}: no such provider (see `flexasr info backends`)")
            bad += 1
            continue
        if not prov.spec.packages and not prov.spec.own_env:
            print(f"{n}: built in, nothing to install")
            continue
        ok, msg = ins.install(prov.spec, user_dir(), dry_run=dry_run)
        print(msg)
        bad += not ok
    return 1 if bad else 0


def _install_models(refs: list[str], dry_run: bool) -> int:
    """`flexasr install model ID ...` (or PROVIDER/ID): the catalog model downloaded now, through the same guided access as `flexasr setup`."""
    from flexitools_core import install as ins

    from . import access

    if not refs:
        print("install model ID: a catalog id from `flexasr info models -l LANG`, e.g. flexasr install model faster-whisper-small")
        return 1
    entries, bad = catalog.load(), 0
    for ref in refs:
        mid = ref
        if ref not in entries:
            try:
                mid = ins.split_model_ref(ref)[1]
            except ValueError:
                pass
        e = entries.get(mid)
        if e is None:
            print(f"{ref}: no such catalog model (see `flexasr info models -l LANG`)")
            bad += 1
            continue
        if not (e.source or "").startswith("hf:"):
            print(f"{e.id}: nothing to download (it comes with its provider, {e.provider})")
            continue
        if dry_run:
            print(f"{e.id}: would download {e.source[3:]}" + (f" (about {e.size_mb} MB)" if e.size_mb else "") + (" after checking access (gated)" if e.gated else ""))
            continue
        bad += not access.setup(e, interactive=sys.stdin.isatty(), download=True)
    return 1 if bad else 0


def _config(a) -> int:
    """`flexasr config`: show the preferences; --set-prefer / --unset-prefer change them (flexitools-core's prefs: the same keys in every tool)."""
    from flexitools_core import prefs

    from .home import _home

    try:
        for kv in a.set_prefer:
            k, sep, v = kv.partition("=")
            if not sep or not v.strip():
                raise SystemExit(f"--set-prefer {kv}: expected TASK[:LANG[:MODE]]=BACKEND[:MODEL]")
            parts = k.strip().split(":")
            if parts[0] not in ("diarize", "transcribe", "align"):
                raise SystemExit(f"--set-prefer {kv}: the task is diarize, transcribe or align")
            if len(parts) > 1 and parts[1] != "*":
                parts[1] = langs.norm(parts[1])
            if len(parts) > 2 and parts[2] not in ("clean", "verbatim"):
                raise SystemExit(f"--set-prefer {kv}: the mode is clean or verbatim")
            catalog.route(v.strip(), catalog.load(), parts[0])         # refuse what cannot be resolved now, rather than at the next run
            prefs.set_pref(_home, ":".join(parts), v.strip())
        for k in a.unset_prefer:
            if k not in prefs.get_all(_home):
                print(f"no preference {k!r}")
            prefs.set_pref(_home, k, None)
    except ValueError as e:
        raise SystemExit(str(e))
    p = prefs.get_all(_home)
    if a.output_format == "json":
        print(json.dumps({"config": str(_home.config_file()), "prefer": p}, ensure_ascii=False, indent=1))
        return 0
    print(f"flexasr config: {_home.config_file()}")
    if not p:
        print("  no preferences: the router chooses (flexasr info models -l LANG shows its choice); set one with --set-prefer TASK[:LANG[:MODE]]=BACKEND[:MODEL]")
    for k in sorted(p):
        print(f"  {k:32} {p[k]}")
    return 0


def _probe(e, opts, lang):
    """Where a catalog model is on the disk: the Hugging Face cache (models_dir when it is set), with its size or the download size."""
    from flexitools_core.models import Status, hf_probe

    src = e.source or ""
    return hf_probe(src[3:], e.size_mb) if src.startswith("hf:") else Status()


def _models_info(a) -> int:
    """`flexasr info models`: the entries for a language with their state and size (flexitools-core's table, as flexipipe's `info models`)."""
    from flexitools_core import models as core_models

    from .registry import all_providers

    entries, provs, hw = catalog.load(), all_providers(), detect()
    lang = langs.norm(a.lang)
    tasks = [a.task] if a.task else ["transcribe", "diarize", "align"]
    chosen, mine, cands = {}, {}, []
    for task in tasks:
        try:
            ch = catalog.choose(task, lang, a.mode, allow_restricted=a.allow_restricted, entries=entries, use_prefs=False)
            chosen[task] = ch.entry.id if ch.entry else None
        except catalog.NoChoice:
            chosen[task] = None
        try:
            ch = catalog.choose(task, lang, a.mode, allow_restricted=a.allow_restricted, entries=entries)
            if ch.notes and ch.notes[0].startswith("your preference:") and ch.entry:
                mine[task] = ch.entry.id
        except catalog.NoChoice:
            pass
        cands += [(e, reg, why) for _, e, reg, _, why in catalog.candidates(task, lang, a.mode, hw, a.allow_restricted, entries, provs)]
    probes = {name: _probe for name in provs}
    rows = core_models.info_rows(cands, probes=probes, lang=lang, chosen=chosen, user_choice=mine)
    if a.backend:
        rows = [r for r in rows if r["backend"] == a.backend]
    if a.installed:
        rows = core_models.installed_only(rows)
    rows = core_models.sort_rows(rows, a.sort, main_task="transcribe")
    if a.json or a.output_format == "json":
        print(json.dumps({"language": lang, "mode": a.mode, "entries": rows, "disk_bytes": core_models.total_disk(rows)}, ensure_ascii=False, indent=1))
        return 0
    print(core_models.format_table(rows, lang, a.mode))
    return 0


def _languages(a) -> int:
    """`flexasr info languages`: the languages with models of their own; the models for any language are named once."""
    from flexitools_core import catalog as core_catalog

    entries = catalog.load()
    per = core_catalog.languages(entries, "transcribe")
    any_ = per.pop("*", [])
    if a.json or a.output_format == "json":
        print(json.dumps({"languages": [{"code": c, "name": langs.name(c), "models": ids} for c, ids in sorted(per.items())], "any_language": any_},
                         ensure_ascii=False, indent=1))
        return 0
    for c, ids in sorted(per.items()):
        nm = langs.name(c)
        print(f"  {c:5} {nm if nm and nm != c else '':20} {', '.join(ids)}")
    print(f"\nany language (multilingual models: the language is detected or given): {', '.join(any_)}")
    print("`flexasr info models -l LANG` shows for one language what is installed and what the router would choose.")
    return 0


def _write(doc: Doc, out: str, media_url=None) -> None:
    if doc.transcript:                   # an existing transcript: its times go back into a copy of it
        from .writers import timeback

        logging.getLogger("flexasr").info(timeback.summary(timeback.write(doc, out)))
    else:
        teitok.write(doc, out, teitok.Encoding(media_url=media_url))


def run_cli():
    try:
        sys.exit(main())
    except catalog.NoChoice as e:
        print(f"flexasr: {e}", file=sys.stderr)
        sys.exit(2)
    except (RuntimeError, OSError, ValueError) as e:
        if "-v" in sys.argv or "--verbose" in sys.argv:
            raise
        print(f"flexasr: {type(e).__name__}: {e}\n(run with -v for the full traceback)", file=sys.stderr)
        sys.exit(1)
