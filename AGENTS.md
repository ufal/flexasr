# Guidance for AI assistants working on flexasr

flexasr turns audio into TEITOK XML (speakers, utterances, timed words) through a pipeline of stages
(diarize → transcribe → align → assign → write), each done by a provider chosen from a model catalog; it can also
add word times to an existing transcript, and ships TEITOK pages (a task page and the spoken-edit transcript
editor). This file is for changes made in a copy, a fork or an installation of flexasr for local needs. The
maintainers' own development follows the project's conventions instead.

## The one rule

Do not change flexasr's own files for a local need. They are replaced on every update, and your change is lost
or conflicts. Put the change in an extension point (below); it keeps working across updates.

## Where your change goes

| You want to… | Do this | Lives in | Start from |
|---|---|---|---|
| Use another speech recogniser, diarizer or word aligner | A **provider plugin**: your own small package with a `Transcriber`, `Diarizer` or `Aligner` class, registered under the entry-point group `flexasr.providers`, plus a catalog entry | Your own package (`pip install` it beside flexasr) | The recipe below; `flexasr/providers/single.py` (smallest), `faster_whisper.py` (a model) |
| Use another model of a provider flexasr has (another Whisper fine-tune, …) | A **catalog entry**, no code | `~/.flexasr/catalog/*.json` (or `$FLEXASR_HOME/catalog/`) | `flexasr/catalog/builtins.json` for the fields |
| Choose provider and model per task, language and mode | Configuration: `flexasr config --set-prefer transcribe:ces=MODEL`, or `--task-backend TASK=BACKEND[:MODEL]` on a run | Your settings | `flexasr config --help`; README "Which provider and model" |
| Keep models on another disk | `{"models_dir": "/path"}` in `~/.flexasr/config.json` | Your settings | README "Quick start" |
| Name speakers, mark roles | `--speaker-map speakers.json`, `--untokenized-roles` | Your files | README "Quick start" |
| Run it from TEITOK | Install the pages and set `<flexasr bin="…" home="…" language="…"/>` in the project's settings | The project's `Resources/settings.xml` | README "In TEITOK" |

## Recipe: a provider plugin

```toml
# pyproject.toml of your package
[project.entry-points."flexasr.providers"]
echo = "flexasr_echo:Echo"
```

```python
# flexasr_echo/__init__.py
from flexasr.doc import Utterance, Word
from flexasr.providers.base import ProviderSpec, Transcriber


class Echo(Transcriber):
    """A stand-in recogniser: one utterance with fixed words, spread over the recording."""
    spec = ProviderSpec(name="echo", tasks=("transcribe",), family="none", needs_model=False,
                        timestamps="word", description="Fixed text, for testing the pipeline")

    def transcribe(self, audio, sr, doc):
        # audio: numpy array at sample rate sr; doc.language is ISO 639-3. Return utterances with words;
        # word times may be None when spec.timestamps is not "word" (the align stage fills them in).
        dur = len(audio) / sr
        texts = ["hello", "world"]
        step = dur / len(texts)
        words = [Word(t, start=round(i * step, 3), end=round((i + 1) * step, 3)) for i, t in enumerate(texts)]
        return [Utterance(id="u1", start=0.0, end=round(dur, 3), words=words)]
```

The router only runs a provider that has a catalog entry, for instance `~/.flexasr/catalog/echo.json`:

```json
{"models": [{"id": "echo", "task": "transcribe", "provider": "echo", "licence": "n/a", "languages": ["*"], "priority": 0}]}
```

After `pip install -e .` of your package, `flexasr info backends` lists it and
`flexasr run talk.wav -l eng --task-backend transcribe=echo -o talk.xml` writes TEITOK XML with your words.
A provider module must import without its heavy dependencies: import `torch` and the like inside the method
that runs. The other `ProviderSpec` fields (languages, modes, devices, required modules, install instructions)
are in `flexasr/providers/base.py` and the flexitools-core wiki page *Writing-a-backend*.

## Belongs in another repository

| You want to… | Repository |
|---|---|
| Tag, lemmatise or parse the transcript | flexipipe |
| Convert ELAN, Praat, EXMARaLDA, Transcriber or CHAT files into TEITOK | flexiconv |
| OCR of page images | flexocr |
| Search the spoken corpus | flexicorp (interface), pando (engine) |

## Use these, do not re-implement them

- `flexasr/doc.py`: `Doc`, `Utterance`, `Word`, `Turn`: the one intermediate document. Do not invent your own.
- `flexasr/writers/teitok.py`: TEITOK XML from a `Doc`, in the encoding of the existing spoken corpora.
- `flexasr/xmlpatch.py` (flexitools-core): changes to existing XML that keep every other byte.
- `flexasr stage` / `flexasr write`: re-run stages on, or write, a saved intermediate JSON; do not script
  around the pipeline's internals.
- The catalog and router (`flexasr/catalog.py`): choose models by entry, never hard-code a model name.

## Do not edit

- `flexasr/pipeline.py`, `flexasr/stages.py`, `flexasr/cli.py`: the pipeline only knows the stage contracts;
  a new model goes in a provider and a catalog entry.
- `flexasr/writers/*`, `flexasr/readers/*`, `flexasr/xmlpatch.py`: they write and change TEITOK files that may
  hold hand corrections.
- `flexasr/providers/*`: the built-in providers; copy one into your own package under a new name if you need a
  variant.
- `teitok_modules/*`: the TEITOK pages and the spoken-edit editor, replaced on every install.

## House rules

- **Never write TEITOK XML yourself.** Go through the writers, and through `xmlpatch` for existing files.
- **Never overwrite an existing transcript** unless the user explicitly asked for it: it may hold hand
  corrections.
- **Licences travel with the model.** A catalog entry names its licence and restrictions; restricted models are
  used only when allowed.
- **No silent downloads.** Models are installed by an explicit command (`flexasr install model ID`); say how
  large they are. Gated models go through `flexasr setup`.
- **One job per module, small functions.** A plugin is a small package, not one large file.

## Checking your change

- `flexasr info backends`: your provider is listed with `ok`, or with the reason it cannot run.
- `flexasr info models -l LANG`: your catalog entry shows up, with what the router would choose.
- Run one `flexasr run … --task-backend TASK=YOURS -o out.xml` on a short recording and open the XML.

## If nothing fits

Build it as a plugin anyway, as small as possible, and do not patch flexasr's files to make it fit. Then open an
issue at https://github.com/ufal/flexasr/issues that names the hook you were missing ("I needed X to be able
to Y"). We add hooks for what people actually need.
