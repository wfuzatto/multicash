"""Valida o transporte FTP em loopback, sem credenciais ou servidor externos."""

import io
import os
import posixpath
import socket
import socketserver
import subprocess
import sys
import threading
from pathlib import Path


class FtpHandler(socketserver.StreamRequestHandler):
    def reply(self, line):
        self.wfile.write((line + "\r\n").encode("ascii"))
        self.wfile.flush()

    def handle(self):
        self.cwd = self.server.home
        self.passive = None
        self.rename_from = None
        self.reply("220 Local FTP test")
        try:
            while line := self.rfile.readline():
                command, _, argument = line.decode("utf-8").rstrip("\r\n").partition(" ")
                command = command.upper()
                self.server.commands.append(command)
                path = posixpath.normpath(posixpath.join(self.cwd, argument))
                if command == "USER":
                    self.reply("331 Password required")
                elif command == "PASS":
                    self.reply("230 Logged in")
                elif command == "PWD":
                    self.reply(f'257 "{self.cwd}"')
                elif command == "CWD":
                    if path in self.server.dirs:
                        self.cwd = path
                        self.reply("250 Directory changed")
                    else:
                        self.reply("550 Directory missing")
                elif command == "MKD":
                    self.server.dirs.add(path)
                    self.reply(f'257 "{path}" created')
                elif command in ("EPSV", "PASV"):
                    if self.passive:
                        self.passive.close()
                    self.passive = socket.socket()
                    self.passive.bind(("127.0.0.1", 0))
                    self.passive.listen(1)
                    self.passive.settimeout(10)
                    port = self.passive.getsockname()[1]
                    if command == "EPSV":
                        self.reply(f"229 Entering Extended Passive Mode (|||{port}|)")
                    else:
                        self.reply(f"227 Entering Passive Mode (127,0,0,1,{port // 256},{port % 256})")
                elif command in ("NLST", "LIST", "STOR", "RETR"):
                    if not self.passive or (command == "RETR" and path not in self.server.files):
                        self.reply("550 File unavailable")
                        continue
                    self.reply("150 Opening data connection")
                    data, _ = self.passive.accept()
                    with data:
                        if command == "STOR":
                            buffer = io.BytesIO()
                            while chunk := data.recv(65536):
                                buffer.write(chunk)
                            self.server.files[path] = buffer.getvalue()
                        elif command == "RETR":
                            data.sendall(self.server.files[path])
                        else:
                            entries = [posixpath.basename(p) for p in self.server.files
                                       if posixpath.dirname(p) == self.cwd]
                            data.sendall("".join(e + "\r\n" for e in entries).encode())
                    self.passive.close()
                    self.passive = None
                    self.reply("226 Transfer complete")
                elif command == "RNFR":
                    self.rename_from = path
                    self.reply("350 Rename destination required")
                elif command == "RNTO":
                    self.server.files[path] = self.server.files.pop(self.rename_from)
                    self.reply("250 Renamed")
                elif command == "DELE":
                    if path in self.server.files:
                        del self.server.files[path]
                        self.reply("250 Deleted")
                    else:
                        self.reply("550 Missing")
                elif command == "SIZE":
                    self.reply(f"213 {len(self.server.files[path])}" if path in self.server.files else "550 Missing")
                elif command == "QUIT":
                    self.reply("221 Goodbye")
                    break
                elif command == "AUTH":
                    self.reply("500 TLS unavailable")
                else:
                    self.reply("200 OK")
        finally:
            if self.passive:
                self.passive.close()


class FtpServer(socketserver.ThreadingTCPServer):
    allow_reuse_address = True
    daemon_threads = True


def main():
    root = Path(__file__).resolve().parent.parent
    with FtpServer(("127.0.0.1", 0), FtpHandler) as server:
        server.home = "/home/test"
        server.files, server.dirs, server.commands = {}, {"/", "/home", "/home/test", "/public_html",
            "/public_html/cashplus", "/public_html/cashplus/app", "/public_html/cashplus/storage"}, []
        thread = threading.Thread(target=server.serve_forever, daemon=True)
        thread.start()
        php = r'''
        require $argv[1];
        $c = deploymentConfig(['FTP_SERVER'=>'127.0.0.1', 'FTP_PORT'=>$argv[2],
            'FTP_USERNAME'=>'test', 'FTP_PASSWORD'=>'test', 'FTP_PATH'=>'/public_html/cashplus', 'FTP_PROTOCOL'=>'ftp']);
        verifyFtpTarget($c);
        $maintenance = beginSharedDeployment($c);
        if (!$maintenance || beginSharedDeployment($c) !== $maintenance) exit(2);
        try { endSharedDeployment($c, 'invalid'); exit(3); } catch (RuntimeException $e) {}
        endSharedDeployment($c, $maintenance);
        $s = fopen('php://temp', 'w+b'); fwrite($s, 'shared'); rewind($s);
        uploadFtp($c, 'app/mysql-shared.php', $s, 6); fclose($s);
        if (beginSharedDeployment($c) !== null) exit(4);
        foreach (['index.php'=>'Multicash app/admin.php app/tenancy.php', 'app/schema.sql'=>'CREATE TABLE test'] as $path=>$body) {
            $s = fopen('php://temp', 'w+b');
            fwrite($s, $body); rewind($s);
            uploadFtp($c, $path, $s, strlen($body)); fclose($s);
        }
        verifyFtpTarget($c);
        '''
        try:
            subprocess.run([sys.argv[1] if len(sys.argv) > 1 else "php", "-r", php,
                            str(root / ".github/scripts/deploy.php"), str(server.server_address[1])], check=True, timeout=45)
            assert server.files == {"/public_html/cashplus/index.php": b"Multicash app/admin.php app/tenancy.php",
                "/public_html/cashplus/app/schema.sql": b"CREATE TABLE test",
                "/public_html/cashplus/app/mysql-shared.php": b"shared"}
            assert "AUTH" not in server.commands
        finally:
            server.shutdown()
            thread.join()
    print("Transporte FTP simples validado em loopback.")


if __name__ == "__main__":
    main()
