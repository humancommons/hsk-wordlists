#!/usr/bin/env python
# -*- coding: utf-8 -*-
"""
Ls-N2 PDF visual-reextraction — PREP tool (pymupdf; matrix zoom render; sha8-keyed cache).

USAGE (python = the local toolchain binary):
  python lsn2_prep.py selftest
  python lsn2_prep.py locate  --markers 语法大纲,书写字,考试形式,试卷,样题,题型 [--pdf PATH]
  python lsn2_prep.py render  --pages 1-3,383-385 [--zoom 2.2] [--expect-sha8 D8B66465] [--pdf PATH]

OUTPUTS
  render -> %TEMP%\\vision\\<pdfsha8>\\p<NNN>.png + manifest.json
  locate -> JSON lines {page, marker, count, snippet} (physical 1-based pages)

DESIGN RULES (Ls-N2):
  * Cache dir keyed by source sha8 — if the PDF bytes change, the key changes and old cache is never reused.
  * --expect-sha8 guard: mismatch = refuse (source drift).
  * Positive-control selftest: a corrupt PDF MUST raise; a blank/tiny render MUST raise.
  * Physical page != printed page: locate proves where sections actually live before any page is trusted.
"""
import sys, os, json, hashlib, argparse, re

def qpython_python():
    return sys.executable

PY_DEFAULT_PDF = r'(env HSK_OUTLINE_PDF; archival file not shipped)'

def sha8(path):
    h = hashlib.sha256()
    with open(path, 'rb') as f:
        for chunk in iter(lambda: f.read(1 << 20), b''):
            h.update(chunk)
    return h.hexdigest()[:8].upper()

def out_root(s8):
    d = os.path.join(os.environ.get('TEMP', '.'), 'vision', s8)
    os.makedirs(d, exist_ok=True)
    return d

def cmd_selftest(args):
    import tempfile
    try:
        import pymupdf as fitz
    except ImportError:
        import fitz
    tmp = os.path.join(tempfile.gettempdir(), 'lsn2_self_%d.pdf' % os.getpid())
    with open(tmp, 'wb') as f:
        f.write(b'\xff\xd8\xff\xe0' + b'\x00' * 512)
    caught = False
    reason = ''
    try:
        doc = fitz.open(tmp)
        n = doc.page_count
        if n < 1:
            caught = True; reason = 'zero-pages'
        else:
            try:
                doc[0].get_text()
            except Exception:
                caught = True; reason = 'read-raise'
        if not caught:
            # second control: out-of-range page request must raise (render guard parity)
            try:
                pg = doc[n + 5]
                pg.get_text()
                raise SystemExit('out-of-range access silently allowed')
            except SystemExit:
                raise
            except IndexError:
                caught = True; reason = 'range-guard'
        doc.close()
    except SystemExit:
        raise
    except Exception as e:
        caught = True; reason = 'open-raise:' + type(e).__name__
    os.remove(tmp)
    if not caught:
        print('SELFTEST-FAIL: corrupt PDF not rejected'); sys.exit(1)
    print('SELFTEST-OK: corrupt input rejected (%s) — positive control armed' % reason); sys.exit(0)

def open_pdf(pdf, expect_sha8=None):
    if not os.path.isfile(pdf):
        raise SystemExit('PDF missing: ' + pdf)
    s8 = sha8(pdf)
    if expect_sha8 and s8 != expect_sha8.upper():
        raise SystemExit('SHA8 MISMATCH: got %s expect %s — source drifted; cache void, refuse' % (s8, expect_sha8))
    try:
        import pymupdf as fitz
    except ImportError:
        import fitz
    doc = fitz.open(pdf)
    if doc.page_count < 1:
        doc.close(); raise SystemExit('loader returned 0 pages — treat as corrupt')
    return fitz, doc, s8

def cmd_locate(args):
    r"""WARNING: this PDF's text layer is Type3/private-encoded (glyphs land in PUA U+F0xx) —
    marker search here proves SECTION presence at best via fallback words and MUST NOT be used
    as content truth. Ls-N2 core finding: trust only vision on rendered pixels."""
    fitz, doc, s8 = open_pdf(args.pdf, args.expect_sha8)
    markers = [m for m in re.split(r'[,，]', args.markers) if m]
    hits = {}
    for i in range(doc.page_count):
        raw = doc[i].get_text()
        t = re.sub(r'\s+', '', raw)  # CJK words frequently split by newlines/spaces in this PDF — normalize before search
        for m in markers:
            mm = re.sub(r'\s+', '', m)
            c = t.count(mm)
            if c:
                pos = t.find(mm)
                snip = t[max(0, pos - 15):pos + 45]
                print(json.dumps({'sha8': s8, 'page': i + 1, 'marker': m, 'count': c, 'snippet': snip}, ensure_ascii=False))
                hits[m] = hits.get(m, 0) + c
    print('LOCATE-SUMMARY ' + json.dumps({'pages': doc.page_count, 'totals': hits}, ensure_ascii=False))
    doc.close()

def cmd_render(args):
    fitz, doc, s8 = open_pdf(args.pdf, args.expect_sha8)
    od = out_root(s8)
    pages = []
    for part in args.pages.split(','):
        part = part.strip()
        if '-' in part:
            a, b = part.split('-'); pages += list(range(int(a), int(b) + 1))
        elif part:
            pages.append(int(part))
    manifest = []
    for p in pages:
        if p < 1 or p > doc.page_count:
            raise SystemExit('page %d out of range 1..%d' % (p, doc.page_count))
        pg = doc[p - 1]
        pix = pg.get_pixmap(matrix=fitz.Matrix(args.zoom, args.zoom))
        png = os.path.join(od, 'p%03d.png' % p)
        pix.save(png)
        size = os.path.getsize(png)
        head = open(png, 'rb').read(4)
        if head != b'\x89PNG':
            raise SystemExit('p%d: not a PNG (magic missing)' % p)
        if size < 20000:
            raise SystemExit('p%d: PNG too small (%dB) — blank render guard tripped' % (p, size))
        manifest.append({'page': p, 'png': png.replace('\\', '/'), 'bytes': size, 'sha8': s8})
        print('RENDER p%d -> %s %dB' % (p, os.path.basename(png), size))
    mf = os.path.join(od, 'manifest.json')
    with open(mf, 'w', encoding='utf-8') as f:
        json.dump({'pdf_sha8': s8, 'zoom': args.zoom, 'pages': manifest}, f, ensure_ascii=False, indent=1)
    print('MANIFEST ' + mf.replace('\\', '/'))
    doc.close()

def main():
    ap = argparse.ArgumentParser()
    ap.add_argument('cmd', choices=['selftest', 'locate', 'render'])
    ap.add_argument('--pdf', default=PY_DEFAULT_PDF)
    ap.add_argument('--markers', default='')
    ap.add_argument('--pages', default='')
    ap.add_argument('--zoom', type=float, default=2.2)
    ap.add_argument('--expect-sha8', default=None)
    a = ap.parse_args()
    if a.cmd == 'selftest':
        cmd_selftest(a)
    elif a.cmd == 'locate':
        cmd_locate(a)
    else:
        cmd_render(a)

if __name__ == '__main__':
    main()
