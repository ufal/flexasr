"""Keep the model libraries' own chatter out of flexasr's log (flexitools-core's pipeline.quiet): progress bars, transformers' messages, repeated
generation warnings. ``flexasr -v`` (or FLEXASR_LIBS_VERBOSE=1) leaves them on, for debugging a model."""

from __future__ import annotations

from flexitools_core.pipeline import quiet as _quiet


def quiet(verbose: bool = False) -> None:
    _quiet(verbose, "flexasr")
