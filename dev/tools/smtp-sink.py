#!/usr/bin/env python3
"""Receptor SMTP mínimo para DESENVOLVIMENTO (substitui o Mailpit quando ele não pode ser baixado).

Aceita qualquer mensagem e a grava como arquivo .eml em MAIL_DIR (padrão /opt/bimcde-dev/mail).
Não entrega nada a ninguém. Uso: smtp-sink.py [--host 127.0.0.1] [--port 1025] [--dir DIR]

Os testes leem as mensagens com `dev/tools/mail.py` (listar, buscar por destinatário, limpar).
"""
import argparse
import os
import socketserver
import time
import uuid


class SMTPHandler(socketserver.StreamRequestHandler):
    def send(self, line: str) -> None:
        self.wfile.write((line + "\r\n").encode())

    def handle(self) -> None:
        self.send("220 bimcde-dev smtp-sink")
        mail_from, rcpts = "", []
        while True:
            raw = self.rfile.readline()
            if not raw:
                return
            cmd = raw.decode(errors="replace").strip()
            verb = cmd[:4].upper()
            if verb in ("HELO", "EHLO"):
                self.send("250 bimcde-dev")
            elif verb == "MAIL":
                mail_from, rcpts = cmd[10:].strip(), []
                self.send("250 OK")
            elif verb == "RCPT":
                rcpts.append(cmd[8:].strip())
                self.send("250 OK")
            elif verb == "DATA":
                self.send("354 End data with <CR><LF>.<CR><LF>")
                lines = []
                while True:
                    line = self.rfile.readline()
                    if not line or line in (b".\r\n", b".\n"):
                        break
                    if line.startswith(b".."):
                        line = line[1:]
                    lines.append(line)
                name = f"{time.strftime('%Y%m%dT%H%M%S')}-{uuid.uuid4().hex[:8]}.eml"
                header = f"X-Sink-From: {mail_from}\r\nX-Sink-To: {', '.join(rcpts)}\r\n".encode()
                with open(os.path.join(self.server.mail_dir, name), "wb") as fh:
                    fh.write(header + b"".join(lines))
                self.send("250 OK: queued as " + name)
            elif verb == "RSET":
                mail_from, rcpts = "", []
                self.send("250 OK")
            elif verb == "NOOP":
                self.send("250 OK")
            elif verb == "QUIT":
                self.send("221 Bye")
                return
            else:
                self.send("250 OK")


class Server(socketserver.ThreadingTCPServer):
    allow_reuse_address = True
    daemon_threads = True


def main() -> None:
    ap = argparse.ArgumentParser(description=__doc__)
    ap.add_argument("--host", default="127.0.0.1")
    ap.add_argument("--port", type=int, default=1025)
    ap.add_argument("--dir", default=os.environ.get("MAIL_DIR", "/opt/bimcde-dev/mail"))
    args = ap.parse_args()
    os.makedirs(args.dir, exist_ok=True)
    with Server((args.host, args.port), SMTPHandler) as srv:
        srv.mail_dir = args.dir
        srv.serve_forever()


if __name__ == "__main__":
    main()
