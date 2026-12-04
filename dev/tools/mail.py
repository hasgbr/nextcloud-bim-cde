#!/usr/bin/env python3
"""Lê os e-mails capturados pelo smtp-sink (DESENVOLVIMENTO).

Uso:
  mail.py list                 lista: data, destinatário, assunto
  mail.py find <destinatário>  imprime o JSON das mensagens para esse destinatário
  mail.py clear                apaga todas as mensagens capturadas
"""
import email
import email.policy
import glob
import json
import os
import sys

MAIL_DIR = os.environ.get("MAIL_DIR", "/opt/bimcde-dev/mail")


def load():
    out = []
    for path in sorted(glob.glob(os.path.join(MAIL_DIR, "*.eml"))):
        with open(path, "rb") as fh:
            msg = email.message_from_binary_file(fh, policy=email.policy.default)
        body = msg.get_body(preferencelist=("plain", "html"))
        out.append({
            "file": os.path.basename(path),
            "to": msg.get("X-Sink-To", msg.get("To", "")),
            "subject": str(msg.get("Subject", "")),
            "lang": msg.get("Content-Language", ""),
            "body": body.get_content() if body else "",
        })
    return out


def main() -> int:
    cmd = sys.argv[1] if len(sys.argv) > 1 else "list"
    if cmd == "list":
        for m in load():
            print(f"{m['file']}\t{m['to']}\t{m['subject']}")
    elif cmd == "find" and len(sys.argv) > 2:
        print(json.dumps([m for m in load() if sys.argv[2] in m["to"]], ensure_ascii=False, indent=2))
    elif cmd == "clear":
        for p in glob.glob(os.path.join(MAIL_DIR, "*.eml")):
            os.remove(p)
    else:
        print(__doc__)
        return 1
    return 0


if __name__ == "__main__":
    sys.exit(main())
