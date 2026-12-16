#!/usr/bin/env python3
"""Metadaten aus fremden Office-Vorlagen entfernen, bevor sie eingecheckt bzw. ausgeliefert werden (#65).

    python3 .github/blueprint/vorlagen_bereinigen.py vorlage.docx [weitere …]   bereinigen (Datei wird ersetzt)
    python3 .github/blueprint/vorlagen_bereinigen.py --pruefen resources/**/*.docx
                                                                             nur melden; Exit 1, wenn Metadaten da sind

Bereinigt Word, Excel und PowerPoint (docx, xlsx, pptx, auch dotx/xltx/potx): Autor, zuletzt bearbeitet von,
Firma, Vorgesetzte:r, Titel/Betreff/Stichwörter, Revision und Vorlagenname in docProps/core.xml und app.xml.
Kommentare und Änderungsverfolgung bleiben inhaltlich bestehen und werden nur gemeldet (von Hand annehmen bzw.
löschen). PDF wird nur gemeldet (Metadaten mit einem PDF-Werkzeug entfernen). Regel: fremde Vorlagen nie unter
public/ bzw. im ausgelieferten Web-Ordner, Auslieferung nur über eine Allowlist hinter der Anmeldung.
Nur Standardbibliothek.
"""
from __future__ import annotations

import re
import shutil
import sys
import tempfile
import zipfile
from pathlib import Path

OOXML = {".docx", ".dotx", ".docm", ".xlsx", ".xltx", ".xlsm", ".pptx", ".potx", ".pptm"}
CORE_FELDER = ("dc:creator", "cp:lastModifiedBy", "dc:title", "dc:subject", "dc:description", "cp:keywords",
               "cp:category", "cp:revision", "cp:contentStatus", "cp:lastPrinted")
APP_FELDER = ("Company", "Manager", "Template", "HyperlinkBase")
HINWEIS_TEILE = (("comments", "Kommentare"), ("people.xml", "Personenliste (Kommentare)"), ("customXml/", "eigene XML-Daten"))


def _leeren(xml: str, felder: tuple[str, ...]) -> tuple[str, list[str]]:
    gefunden = []
    for f in felder:
        muster = re.compile(rf"<{re.escape(f)}(\s[^>]*)?>([^<]*)</{re.escape(f)}>")
        for m in muster.finditer(xml):
            if m.group(2).strip():
                gefunden.append(f"{f.split(':')[-1]}={m.group(2).strip()[:40]}")
        xml = muster.sub(lambda m: f"<{f}{m.group(1) or ''}></{f}>", xml)
    return xml, gefunden


def pruefen_ooxml(path: Path, schreiben: bool) -> list[str]:
    funde: list[str] = []
    with zipfile.ZipFile(path) as z:
        teile = {n: z.read(n) for n in z.namelist()}
        infos = {i.filename: i for i in z.infolist()}
    neu = dict(teile)
    for name, felder in (("docProps/core.xml", CORE_FELDER), ("docProps/app.xml", APP_FELDER)):
        if name in teile:
            text, gefunden = _leeren(teile[name].decode("utf-8"), felder)
            funde += gefunden
            neu[name] = text.encode("utf-8")
    if "word/document.xml" in teile and re.search(rb"<w:(ins|del) ", teile["word/document.xml"]):
        funde.append("Änderungsverfolgung (von Hand annehmen bzw. ablehnen)")
    for teil, label in HINWEIS_TEILE:
        if any(teil in n for n in teile):
            funde.append(f"{label} (von Hand prüfen)")
    if schreiben and neu != teile:
        with tempfile.NamedTemporaryFile(delete=False, suffix=path.suffix, dir=path.parent) as tmp:
            with zipfile.ZipFile(tmp, "w") as out:
                for n, data in neu.items():
                    out.writestr(infos[n], data)
        shutil.move(tmp.name, path)
    return funde


def pruefen_pdf(path: Path) -> list[str]:
    data = path.read_bytes()
    return [f"{k} gesetzt (mit einem PDF-Werkzeug entfernen)" for k in (b"/Author", b"/Creator", b"/Producer")
            if re.search(re.escape(k) + rb"\s*\((?!\))", data)]


def main(argv: list[str]) -> int:
    nur_pruefen = "--pruefen" in argv
    dateien = [Path(a) for a in argv if not a.startswith("--")]
    if not dateien:
        print(__doc__)
        return 2
    rest = 0
    for p in dateien:
        if p.suffix.lower() in OOXML:
            funde = pruefen_ooxml(p, not nur_pruefen)
            bleibt = [f for f in funde if "von Hand" in f] if not nur_pruefen else funde
        elif p.suffix.lower() == ".pdf":
            funde = bleibt = pruefen_pdf(p)
        else:
            print(f"– {p}: nicht unterstützt")
            continue
        if not funde:
            print(f"✓ {p}: keine Metadaten")
            continue
        aktion = "gefunden" if nur_pruefen else "entfernt bzw. gemeldet"
        print(f"{'✗' if bleibt else '✓'} {p}: {aktion}: " + "; ".join(funde))
        rest += bool(bleibt)
    return 1 if rest else 0


if __name__ == "__main__":
    raise SystemExit(main(sys.argv[1:]))
