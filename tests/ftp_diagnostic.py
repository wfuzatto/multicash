"""Inspeção FTP somente leitura em loopback."""

import os
import subprocess
import sys
import threading
from pathlib import Path

from ftp_transport import FtpHandler, FtpServer


def main():
    root = Path(__file__).resolve().parent.parent
    with FtpServer(("127.0.0.1", 0), FtpHandler) as server:
        server.home = "/home/test"
        server.dirs = {"/", "/home", "/home/test", "/home/test/public_html",
                       "/home/test/public_html/cashplus", "/public_html", "/home/test/cashplus"}
        server.files = {"/home/test/public_html/cashplus/index.php": (root / "index.php").read_bytes()}
        server.commands = []
        thread = threading.Thread(target=server.serve_forever, daemon=True)
        thread.start()
        env = dict(os.environ, FTP_SERVER="127.0.0.1", FTP_PORT=str(server.server_address[1]),
                   FTP_USERNAME="test", FTP_PASSWORD="test", FTP_PATH="public_html/cashplus")
        try:
            result = subprocess.run([sys.argv[1] if len(sys.argv) > 1 else "php",
                                     str(root / ".github/scripts/diagnose-ftp.php")],
                                    env=env, capture_output=True, text=True, encoding="utf-8", timeout=60, check=True)
            assert "index.php idêntico ao GitHub sim" in result.stdout, result.stdout
            assert "cashplus na pasta pública do login | destino configurado sim" in result.stdout
            assert not set(server.commands) & {"STOR", "MKD", "RNFR", "RNTO", "DELE", "RMD"}
        finally:
            server.shutdown()
            thread.join()
    print("Diagnóstico FTP somente leitura validado em loopback.")


if __name__ == "__main__":
    main()
