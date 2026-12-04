#!/usr/bin/env python3
"""Pipeline de tradução do app (sem dependências externas). Ver docs/adr/ADR-002-pipeline-l10n.md.

Subcomandos:
  extract  varre lib/, templates/, src/ e appinfo/info.xml → translationfiles/templates/bimcde.pot
  merge    sincroniza translationfiles/<idioma>/bimcde.po com o .pot (novas entradas vazias, remove obsoletas)
  compile  .po → l10n/<idioma>.js e l10n/<idioma>.json (formato do Nextcloud)
  check    falha se: chamada t()/n() com argumento não literal; .pot desatualizado; msgid sem tradução
           em algum idioma; l10n/ compilado diferente do .po
  all      extract + merge + compile

Strings reconhecidas (o 1º argumento de t/n no JS precisa ser o literal 'bimcde'):
  JS/TS/Vue: t('bimcde', 'texto' …)  n('bimcde', 'singular', 'plural', count …)
  PHP:       ->t('texto' …)          ->n('singular', 'plural', count …)
  info.xml:  <navigation><name>
"""
from __future__ import annotations

import json
import os
import re
import sys
from dataclasses import dataclass, field

APP = "bimcde"
ROOT = os.path.abspath(os.path.join(os.path.dirname(__file__), "..", ".."))
POT = os.path.join(ROOT, "translationfiles", "templates", f"{APP}.pot")
LANGS_DIR = os.path.join(ROOT, "translationfiles")
L10N_DIR = os.path.join(ROOT, "l10n")
PLURAL_FORMS = {
    "pt_BR": "nplurals=3; plural=(n == 0 || n == 1) ? 0 : n != 0 && n % 1000000 == 0 ? 1 : 2;",
}
DEFAULT_PLURAL = "nplurals=2; plural=(n != 1);"

# Literal JS/PHP: '…', "…" ou `…` (template sem ${}).
STR = r"""('(?:[^'\\]|\\.)*'|"(?:[^"\\]|\\.)*"|`(?:[^`\\$]|\\.|\$(?!\{))*`)"""
JS_T = re.compile(r"\b(?:t|translate)\(\s*['\"]" + APP + r"['\"]\s*,\s*" + STR)
JS_N = re.compile(r"\b(?:n|translatePlural)\(\s*['\"]" + APP + r"['\"]\s*,\s*" + STR + r"\s*,\s*" + STR)
PHP_T = re.compile(r"->t\(\s*" + STR)
PHP_N = re.compile(r"->n\(\s*" + STR + r"\s*,\s*" + STR)
# Chamadas cujo texto NÃO é literal (proibido: quebra a extração).
JS_BAD = re.compile(r"\b(?:t|translate|n|translatePlural)\(\s*['\"]" + APP + r"['\"]\s*,\s*(?![\s'\"`])")
JS_BAD_TPL = re.compile(r"\b(?:t|translate|n|translatePlural)\(\s*['\"]" + APP + r"['\"]\s*,\s*`[^`]*\$\{")
PHP_BAD = re.compile(r"->[tn]\(\s*(?!['\"])(?=\S)(?!\))")
NAV_NAME = re.compile(r"<navigation>.*?<name>([^<]+)</name>", re.S)

SCAN = [("lib", (".php",)), ("templates", (".php",)), ("src", (".ts", ".js", ".vue", ".mts"))]
SKIP_FILES = re.compile(r"\.(spec|test)\.[jt]s$")


@dataclass
class Entry:
    msgid: str
    plural: str | None = None
    refs: list[str] = field(default_factory=list)
    msgstr: list[str] = field(default_factory=list)


def unquote(lit: str) -> str:
    """Remove as aspas de um literal JS/PHP e resolve os escapes simples (\\n, \\t, aspas, barra)."""
    body, out, i = lit[1:-1], [], 0
    while i < len(body):
        c = body[i]
        if c == "\\" and i + 1 < len(body):
            nxt = body[i + 1]
            out.append({"n": "\n", "t": "\t"}.get(nxt, nxt) if nxt in "nt'\"\\`" else c + nxt)
            i += 2
        else:
            out.append(c)
            i += 1
    return "".join(out)


def line_of(text: str, pos: int) -> int:
    return text.count("\n", 0, pos) + 1


def iter_files():
    for d, exts in SCAN:
        base = os.path.join(ROOT, d)
        for dirpath, _dirs, files in os.walk(base):
            for f in sorted(files):
                if f.endswith(exts) and not SKIP_FILES.search(f):
                    yield os.path.join(dirpath, f)


def extract() -> tuple[dict[tuple[str, str | None], Entry], list[str]]:
    entries: dict[tuple[str, str | None], Entry] = {}
    errors: list[str] = []

    def add(msgid: str, plural: str | None, ref: str) -> None:
        e = entries.setdefault((msgid, plural), Entry(msgid, plural))
        e.refs.append(ref)

    for path in sorted(iter_files()):
        rel = os.path.relpath(path, ROOT)
        text = open(path, encoding="utf-8").read()
        is_php = path.endswith(".php")
        t_re, n_re = (PHP_T, PHP_N) if is_php else (JS_T, JS_N)
        plural_spans = []
        for m in n_re.finditer(text):
            add(unquote(m.group(1)), unquote(m.group(2)), f"{rel}:{line_of(text, m.start())}")
            plural_spans.append(m.start())
        for m in t_re.finditer(text):
            add(unquote(m.group(1)), None, f"{rel}:{line_of(text, m.start())}")
        bad = [PHP_BAD] if is_php else [JS_BAD, JS_BAD_TPL]
        for rx in bad:
            for m in rx.finditer(text):
                errors.append(f"{rel}:{line_of(text, m.start())}: argumento de tradução não literal")
    info = os.path.join(ROOT, "appinfo", "info.xml")
    for m in NAV_NAME.finditer(open(info, encoding="utf-8").read()):
        add(m.group(1).strip(), None, "appinfo/info.xml")
    return entries, errors


def po_escape(s: str) -> str:
    return s.replace("\\", "\\\\").replace('"', '\\"').replace("\n", "\\n").replace("\t", "\\t")


def po_unescape(s: str) -> str:
    out, i = [], 0
    while i < len(s):
        c = s[i]
        if c == "\\" and i + 1 < len(s):
            nxt = s[i + 1]
            out.append({"n": "\n", "t": "\t", '"': '"', "\\": "\\"}.get(nxt, nxt))
            i += 2
        else:
            out.append(c)
            i += 1
    return "".join(out)


def write_po(path: str, entries: list[Entry], header: str, with_refs: bool) -> None:
    os.makedirs(os.path.dirname(path), exist_ok=True)
    lines = ['msgid ""', 'msgstr ""'] + [f'"{po_escape(h)}\\n"' for h in header.splitlines()] + [""]
    for e in entries:
        if with_refs:
            lines += [f"#: {r}" for r in e.refs]
        lines.append(f'msgid "{po_escape(e.msgid)}"')
        if e.plural is not None:
            lines.append(f'msgid_plural "{po_escape(e.plural)}"')
            strs = e.msgstr or ["", ""]
            lines += [f'msgstr[{i}] "{po_escape(s)}"' for i, s in enumerate(strs)]
        else:
            lines.append(f'msgstr "{po_escape(e.msgstr[0] if e.msgstr else "")}"')
        lines.append("")
    with open(path, "w", encoding="utf-8") as fh:
        fh.write("\n".join(lines))


def read_po(path: str) -> tuple[str, list[Entry]]:
    """Leitor mínimo de .po (msgid, msgid_plural, msgstr, msgstr[n], continuações)."""
    entries: list[Entry] = []
    header = ""
    cur: dict[str, object] = {}
    last_key = None

    def flush():
        nonlocal header
        if "msgid" not in cur:
            return
        msgid = cur["msgid"]
        if msgid == "":
            header = cur.get("msgstr", "")  # type: ignore[assignment]
        else:
            if "msgid_plural" in cur:
                strs = [cur.get(f"msgstr[{i}]", "") for i in range(10) if f"msgstr[{i}]" in cur]
                entries.append(Entry(msgid, cur["msgid_plural"], [], strs))  # type: ignore[arg-type]
            else:
                entries.append(Entry(msgid, None, [], [cur.get("msgstr", "")]))  # type: ignore[list-item]
        cur.clear()

    for raw in open(path, encoding="utf-8").read().splitlines() + [""]:
        line = raw.strip()
        if not line:
            flush()
            last_key = None
            continue
        if line.startswith("#"):
            continue
        m = re.match(r'^(msgid|msgid_plural|msgstr(?:\[\d+\])?)\s+"(.*)"$', line)
        if m:
            if m.group(1) == "msgid" and "msgid" in cur and ("msgstr" in cur or "msgstr[0]" in cur):
                flush()
            last_key = m.group(1)
            cur[last_key] = po_unescape(m.group(2))
        elif line.startswith('"') and last_key:
            cur[last_key] = str(cur[last_key]) + po_unescape(line[1:-1])
    flush()
    return header, entries


def pot_entries() -> list[Entry]:
    entries, _ = extract()
    return [entries[k] for k in sorted(entries, key=lambda k: (k[0].lower(), k[0], k[1] or ""))]


def pot_text_header() -> str:
    return (f"Project-Id-Version: {APP}\nContent-Type: text/plain; charset=UTF-8\n"
            "Content-Transfer-Encoding: 8bit\n")


def langs() -> list[str]:
    if not os.path.isdir(LANGS_DIR):
        return []
    return sorted(d for d in os.listdir(LANGS_DIR) if d != "templates" and os.path.isfile(os.path.join(LANGS_DIR, d, f"{APP}.po")))


def cmd_extract() -> int:
    entries, errors = extract()
    for e in errors:
        print(e, file=sys.stderr)
    write_po(POT, pot_entries(), pot_text_header(), with_refs=True)
    print(f"{os.path.relpath(POT, ROOT)}: {len(entries)} strings")
    return 1 if errors else 0


def merged_for(lang: str) -> tuple[list[Entry], list[str]]:
    path = os.path.join(LANGS_DIR, lang, f"{APP}.po")
    _, old = read_po(path) if os.path.exists(path) else ("", [])
    old_map = {(e.msgid, e.plural): e for e in old}
    nplurals = int(re.search(r"nplurals=(\d+)", PLURAL_FORMS.get(lang, DEFAULT_PLURAL)).group(1))  # type: ignore[union-attr]
    out = []
    for e in pot_entries():
        prev = old_map.pop((e.msgid, e.plural), None)
        if e.plural is not None:
            strs = (prev.msgstr if prev else []) + [""] * nplurals
            out.append(Entry(e.msgid, e.plural, e.refs, strs[:nplurals]))
        else:
            out.append(Entry(e.msgid, None, e.refs, [prev.msgstr[0] if prev and prev.msgstr else ""]))
    return out, [k[0] for k in old_map]


def cmd_merge() -> int:
    targets = langs() or ["pt_BR"]
    for lang in targets:
        entries, obsolete = merged_for(lang)
        header = pot_text_header() + f"Language: {lang}\nPlural-Forms: {PLURAL_FORMS.get(lang, DEFAULT_PLURAL)}\n"
        write_po(os.path.join(LANGS_DIR, lang, f"{APP}.po"), entries, header, with_refs=False)
        for o in obsolete:
            print(f"{lang}: removida (obsoleta): {o!r}")
        missing = sum(1 for e in entries if not all(e.msgstr))
        print(f"{lang}: {len(entries)} strings, {missing} sem tradução")
    return 0


def compiled(lang: str) -> tuple[str, str]:
    _, entries = read_po(os.path.join(LANGS_DIR, lang, f"{APP}.po"))
    tr: dict[str, object] = {}
    for e in entries:
        if e.plural is not None:
            if all(e.msgstr):
                tr[f"_{e.msgid}_::_{e.plural}_"] = e.msgstr
        elif e.msgstr and e.msgstr[0]:
            tr[e.msgid] = e.msgstr[0]
    pf = PLURAL_FORMS.get(lang, DEFAULT_PLURAL)
    js_body = json.dumps(tr, ensure_ascii=False, indent=4)
    js = f'OC.L10N.register(\n    "{APP}",\n    ' + js_body.replace("\n", "\n    ") + f',\n"{pf}");\n'
    js_json = json.dumps({"translations": tr, "pluralForm": pf}, ensure_ascii=False, indent=4) + "\n"
    return js, js_json


def cmd_compile() -> int:
    os.makedirs(L10N_DIR, exist_ok=True)
    for lang in langs():
        js, js_json = compiled(lang)
        open(os.path.join(L10N_DIR, f"{lang}.js"), "w", encoding="utf-8").write(js)
        open(os.path.join(L10N_DIR, f"{lang}.json"), "w", encoding="utf-8").write(js_json)
        print(f"l10n/{lang}.js|json")
    return 0


def cmd_check() -> int:
    problems: list[str] = []
    _, errors = extract()
    problems += errors
    want = {(e.msgid, e.plural) for e in pot_entries()}
    if not os.path.exists(POT):
        problems.append("translationfiles/templates/bimcde.pot ausente: rode `npm run l10n`")
    else:
        _, have = read_po(POT)
        if {(e.msgid, e.plural) for e in have} != want:
            problems.append(".pot desatualizado: rode `npm run l10n` e traduza")
    for lang in langs():
        _, entries = read_po(os.path.join(LANGS_DIR, lang, f"{APP}.po"))
        got = {(e.msgid, e.plural): e for e in entries}
        for key in sorted(want, key=lambda k: k[0]):
            e = got.get(key)
            if e is None or not e.msgstr or not all(e.msgstr):
                problems.append(f"{lang}: sem tradução: {key[0]!r}")
        js, js_json = compiled(lang)
        for ext, content in (("js", js), ("json", js_json)):
            p = os.path.join(L10N_DIR, f"{lang}.{ext}")
            if not os.path.exists(p) or open(p, encoding="utf-8").read() != content:
                problems.append(f"l10n/{lang}.{ext} desatualizado: rode `npm run l10n:compile`")
    if not langs():
        problems.append("nenhum idioma em translationfiles/<idioma>/bimcde.po")
    for p in problems:
        print(p, file=sys.stderr)
    print("l10n-check: " + ("FALHOU" if problems else "ok"))
    return 1 if problems else 0


def main() -> int:
    cmd = sys.argv[1] if len(sys.argv) > 1 else "check"
    if cmd == "all":
        return cmd_extract() or cmd_merge() or cmd_compile()
    fn = {"extract": cmd_extract, "merge": cmd_merge, "compile": cmd_compile, "check": cmd_check}.get(cmd)
    if fn is None:
        print(__doc__)
        return 2
    return fn()


if __name__ == "__main__":
    sys.exit(main())
