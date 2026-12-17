"""Verifica a rota pública e a limpeza do arquivo temporário em loopback."""

import subprocess
import sys
import threading
from http.server import BaseHTTPRequestHandler, ThreadingHTTPServer
from pathlib import Path
from urllib.parse import urlsplit

from ftp_transport import FtpHandler, FtpServer


def main():
    root = Path(__file__).resolve().parent.parent
    with FtpServer(("127.0.0.1", 0), FtpHandler) as ftp:
        ftp.home = "/home/test"
        ftp.dirs = {"/", "/home", "/home/test", "/home/test/public_html"}
        ftp.files, ftp.commands = {}, []

        class WebHandler(BaseHTTPRequestHandler):
            wrong = False

            def do_GET(self):
                name = urlsplit(self.path).path.lstrip("/")
                body = ftp.files.get("/home/test/public_html/" + name)
                self.send_response(404 if self.wrong or body is None else 200)
                self.end_headers()
                if body is not None:
                    self.wfile.write(body)

            def log_message(self, *args):
                pass

        with ThreadingHTTPServer(("127.0.0.1", 0), WebHandler) as web:
            threads = [threading.Thread(target=s.serve_forever, daemon=True) for s in (ftp, web)]
            for thread in threads:
                thread.start()
            php = r"""
            require $argv[1];
            $config = deploymentConfig(['FTP_SERVER'=>'127.0.0.1','FTP_PORT'=>$argv[2],
                'FTP_USERNAME'=>'test','FTP_PASSWORD'=>'test','FTP_PATH'=>'public_html']);
            try { verifyFtpWebRoute($config, $argv[3]); }
            catch (Throwable $e) { fwrite(STDERR, $e->getMessage()); exit(1); }
            """
            command = [sys.argv[1] if len(sys.argv) > 1 else "php", "-r", php,
                       str(root / ".github/scripts/deploy.php"), str(ftp.server_address[1]),
                       "http://127.0.0.1:" + str(web.server_address[1]) + "/"]
            try:
                subprocess.run(command, check=True, timeout=45)
                assert not ftp.files, ftp.files.keys()
                WebHandler.wrong = True
                failed = subprocess.run(command, capture_output=True, timeout=45)
                assert failed.returncode != 0
                assert not ftp.files, ftp.files.keys()
            finally:
                ftp.shutdown()
                web.shutdown()
                for thread in threads:
                    thread.join()
    print("Roteamento FTP/HTTP e limpeza validados em loopback.")


if __name__ == "__main__":
    main()
