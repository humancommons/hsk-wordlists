# hsklist.com — site source

This directory holds the generator and tooling behind **www.hsklist.com** (open, verified HSK 3.0 word-list dataset site).
The dataset itself lives in the sibling directories of this repository; the site is a static build:

- `code/build_free_lists.php` — single-entry generator (all output bytes come from here).
- `code/pages-src/` — hand-written pages copied into the build.
- `code/qc/` — build gate, live checkers, viewport spot-shot tooling.
- `code/tools/` — deck builder, md twin builder, archival-outline seed/audit helpers.

See [BUILD.md](BUILD.md) for configuration (environment variables only; no credentials in this tree) and how to reproduce.
Licenses: code MIT, glosses CC BY-SA 4.0 (CC-CEDICT), examples CC BY 2.0 (Tatoeba) — see the repository root files.
