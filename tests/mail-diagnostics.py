"""Run only on a fresh, disposable loopback shop. See mail-diagnostics.md."""
import email
import email.policy
import json
import re
import socketserver
import subprocess
import sys
import tempfile
import threading
from pathlib import Path


class Sink(socketserver.StreamRequestHandler):
    def handle(self):
        def send(line):
            self.wfile.write((line + '\r\n').encode('ascii'))

        self.connection.settimeout(10)
        send('220 localhost')
        while line := self.rfile.readline():
            verb = line.split()[0].upper()
            if verb == b'DATA':
                send('354 continue')
                data = bytearray()
                while True:
                    line = self.rfile.readline()
                    if not line or len(data) > 262144:
                        return
                    if line == b'.\r\n':
                        break
                    data.extend(line)
                msg = email.message_from_bytes(data, policy=email.policy.default)
                body = msg.get_body(('plain',)).get_content()
                number = re.search(r'(?:Quick order #|Быстрый заказ №)(\d+)', body)
                event = {
                    'order': int(number[1]) if number else 0,
                    'template': 'custom' if 'QA / ' in body else 'default',
                    'status': 550 if 'QA-REJECT' in body else 250,
                }
                with self.server.capture.open('a', encoding='utf8') as out:
                    print(json.dumps(event), file=out)
                send('550 test rejection' if event['status'] == 550 else '250 accepted')
            elif verb == b'QUIT':
                send('221 bye')
                return
            elif verb == b'AUTH':
                send('334 user')
                self.rfile.readline()
                send('334 pass')
                self.rfile.readline()
                send('235 ok')
            else:
                send('250 ok')


if __name__ == '__main__':
    if len(sys.argv) != 3 or sys.argv[1] != '--disposable':
        sys.exit('python mail-diagnostics.py --disposable <upload>')
    with tempfile.TemporaryDirectory() as tmp, socketserver.TCPServer(('127.0.0.1', 0), Sink) as server:
        server.capture = Path(tmp) / 'events'
        server.capture.touch()
        threading.Thread(target=server.serve_forever, daemon=True).start()
        try:
            sys.exit(subprocess.call(['php', str(Path(__file__).with_suffix('.php')), *sys.argv[1:],
                                      str(server.server_address[1]), str(server.capture)]))
        finally:
            server.shutdown()
