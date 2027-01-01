# HSK 3.0 Word Lists (open dataset)

[![official build](badges/official-build.svg)](#provenance-and-verification)
[![licensing](badges/source-available.svg)](#license)

Machine-readable word lists for the **November 2025 HSK 3.0 exam syllabus** — the current official
Chinese proficiency standard published by the Center for Language Education and Cooperation (CLEC)
and China Tests International (see [chinesetest.cn](https://www.chinesetest.cn)).

Every entry carries: official band, headword, traditional form, tone-marked pinyin, numeric pinyin,
POS tag, and an English gloss. No example sentences, no frequency scores — just the list itself,
clean.

## What's in the band files

| File | Band | Words | Cumulative |
|---|---|---|---|
| `data/csv/hsk-1-2025.csv` | HSK 1 | 300 | 300 |
| `data/csv/hsk-2-2025.csv` | HSK 2 | 200 | 500 |
| `data/csv/hsk-3-2025.csv` | HSK 3 | 500 | 1,000 |
| `data/csv/hsk-4-2025.csv` | HSK 4 | 1,000 | 2,000 |
| `data/csv/hsk-5-2025.csv` | HSK 5 | 1,600 | 3,600 |
| `data/csv/hsk-6-2025.csv` | HSK 6 | 1,800 | 5,400 |
| `data/csv/hsk-7-9-2025.csv` | HSK 7–9 | 5,600 | 11,000 |

JSON twins live in `data/json/`, and the full 11,000-entry list (10,940 distinct headwords —
60 words appear once per band across the standard) is in `data/hsk-2025-all.csv` /
`data/hsk-2025-all.json`. `data/SHA256SUMS.txt` covers every file.

## Data shape (sample)

```csv
no,word,traditional,pinyin,pinyin_numeric,pos,band,meaning_en
1,爱,愛,ài,ai4,v,HSK1,"to love; to be fond of; to like; affection; to be inclined (to do sth); to tend to (happen)"
```

* `no` — the word's index inside its band in the official syllabus.
* `pinyin` — tone marks; `pinyin_numeric` — tone numbers (e.g. `ai4`).
* `pos` — compact part-of-speech tag from CC-CEDICT (`n`, `v`, `adj`, ...).
* UTF-8 CSV with BOM; all text fields quoted.

## Provenance and verification

Band assignments and headwords were reconciled **word by word** against the official November 2025
syllabus: all seven cumulative counts (300 / 500 / 1,000 / 2,000 / 3,600 / 5,400 / 11,000) match,
and no headword published here is absent from the official list. The band/level assignments
themselves are facts of the official standard; the gloss, traditional-form, pinyin and POS fields
derive from CC-CEDICT (see `ATTRIBUTION.md`).

The 2021-era level assignments are **not** part of this dataset by design — that comparison lives
on the website instead, where we can document its uncertainty honestly.

## License

* **Dataset** (everything under `data/`): [CC BY-SA 4.0](LICENSE-CC-BY-SA-4.0.txt) — attribution
  required, and **derived datasets must carry the same license** (see `ATTRIBUTION.md` for the
  attribution string we ask you to keep).
* **Code** (`tools/`): MIT (`LICENSE-MIT.txt`).

## Tools

```
php tools/verify_checksums.php   # recompute SHA-256 over data/ and diff vs SHA256SUMS.txt
php tools/slice_bands.php        # regenerate per-band CSV/JSON files from hsk-2025-all.csv
```

## Where this comes from

Built and maintained by the team behind **[www.hsklist.com](https://www.hsklist.com)** — the free site for
tracking exactly what the 2025 syllabus changed, level by level, word by word.

If you'd rather not process raw lists, we also sell curated study packs built on the same data:

* [Bamboo Sprout Pack (HSK 1–3 starter)](https://5128965869349.gumroad.com/l/mqgzsjn) — $4.90
* [Panda Scholar Pack (full dual-voice deck + workbook)](https://5128965869349.gumroad.com/l/bhlodq) — $14.90
* [HSK 2021 → 2025 Migration Pack (word-by-word change tracker)](https://5128965869349.gumroad.com/l/wquxwg) — $14.99

Commercial packs are, naturally, not part of this license grant.

## Corrections

Found a data error? Open an issue — every report gets cross-checked against the source before the
band files (and checksums) are regenerated.
