"""flexasr: a modular ASR pipeline for TEITOK corpora (see dev/RESHAPE-2026-10.md)."""

__version__ = "0.0.25"


def tool_info() -> dict:
    """What flexitools' directory shows about this tool (entry point group flexitools.tools)."""
    from .home import user_dir
    return {"name": "flexasr", "version": __version__, "command": "flexasr", "home": str(user_dir()), "docs": "https://github.com/ufal/flexasr"}
