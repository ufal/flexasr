"""Byte-preserving edits of XML start tags: flexitools-core's xmlpatch (one copy for every tool)."""

from flexitools_core.xmlpatch import *  # noqa: F401,F403
from flexitools_core.xmlpatch import Attr, PatchError, Tag, apply, attrs_edit, check, escape_attr, escape_text, insert_before_close, insert_edit, scan, set_attrs  # noqa: F401
