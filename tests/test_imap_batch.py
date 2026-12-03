"""Run the pinned copy engine against independent synthetic IMAP servers."""

import contextlib
import pathlib
import re
import socketserver
import subprocess
import sys
import tempfile
import threading
import unittest


ROOT = pathlib.Path(__file__).resolve().parents[1]
MESSAGES = [
    f'From: source@example.test\r\nTo: target@example.test\r\n'
    f'Date: Tue, 1 Dec 2026 10:0{i}:00 +0000\r\nMessage-ID: <mail-{i}@example.test>\r\n'
    f'Subject: Synthetic {i}\r\n\r\nMessage body number {i}.\r\n'.encode()
    for i in range(1, 4)
]
DATE = b'"01-Dec-2026 10:00:00 +0000"'
FLAGS = rb'(\Seen)'


class Mailbox(socketserver.ThreadingTCPServer):
    daemon_threads = True

    def __init__(self, messages=(), *, multiappend=False, outcome='ok'):
        super().__init__(('127.0.0.1', 0), Handler)
        self.messages = list(messages)
        self.multiappend = multiappend
        self.outcome = outcome
        self.appends = []
        self.metadata = []
        self.fetches = []
        self.errors = []

    def handle_error(self, request, address):
        self.errors.append(sys.exc_info()[1])


class Handler(socketserver.StreamRequestHandler):
    def send(self, line):
        self.wfile.write(line + b'\r\n')

    def handle(self):
        self.connection.settimeout(10)
        mailbox = self.server
        self.send(b'* OK fixture IMAP server ready')
        while raw := self.rfile.readline():
            line = raw.rstrip(b'\r\n')
            tag, command, *rest = line.split(b' ', 2)
            arg = rest[0] if rest else b''
            command = command.upper()
            if command == b'CAPABILITY':
                caps = b'IMAP4rev1 UIDPLUS NAMESPACE'
                if mailbox.multiappend:
                    caps += b' MULTIAPPEND LITERAL+'
                self.send(b'* CAPABILITY ' + caps)
            elif command in (b'LOGIN', b'CHECK', b'NOOP', b'CLOSE', b'CREATE', b'SUBSCRIBE'):
                pass
            elif command == b'LOGOUT':
                self.send(b'* BYE goodbye')
                self.send(tag + b' OK LOGOUT')
                return
            elif command == b'ID':
                self.send(b'* ID NIL')
            elif command == b'NAMESPACE':
                self.send(b'* NAMESPACE (("" "/")) NIL NIL')
            elif command in (b'LIST', b'LSUB'):
                self.send(b'* ' + command + b' (\\HasNoChildren) "/" "INBOX"')
            elif command == b'STATUS':
                self.send(b'* STATUS "INBOX" (MESSAGES %d UIDNEXT %d UIDVALIDITY 1 UNSEEN 0)'
                          % (len(mailbox.messages), 1 + len(mailbox.messages)))
            elif command in (b'SELECT', b'EXAMINE'):
                self.send(b'* FLAGS (\\Seen \\Answered \\Flagged \\Deleted \\Draft)')
                self.send(b'* %d EXISTS' % len(mailbox.messages))
                self.send(b'* 0 RECENT')
                self.send(b'* OK [UIDVALIDITY 1] stable')
                self.send(b'* OK [UIDNEXT %d] next UID' % (1 + len(mailbox.messages)))
                self.send(b'* OK [PERMANENTFLAGS (\\Seen \\Answered \\Flagged \\Deleted \\Draft \\*)] flags')
            elif command in (b'UID', b'FETCH', b'SEARCH'):
                if command == b'UID':
                    command, _, arg = arg.partition(b' ')
                    command = command.upper()
                if command == b'SEARCH':
                    self.send(b'* SEARCH ' + b' '.join(str(i).encode() for i in range(1, len(mailbox.messages) + 1)))
                elif command == b'FETCH':
                    self.fetch(arg)
                else:
                    raise ValueError(f'Unexpected UID command: {command!r}')
            elif command == b'APPEND':
                entries = self.append(arg)
                if mailbox.outcome == 'reject' and len(entries) > 1:
                    self.send(tag + b' NO batch rejected atomically')
                    continue
                first = len(mailbox.messages) + 1
                mailbox.messages.extend(body for _, body in entries)
                mailbox.metadata.extend(fields for fields, _ in entries)
                if mailbox.outcome == 'lost' and len(entries) > 1:
                    return
                appended = str(first).encode()
                if len(entries) > 1:
                    appended += b':' + str(len(mailbox.messages)).encode()
                self.send(tag + b' OK [APPENDUID 1 ' + appended + b'] appended')
                continue
            else:
                raise ValueError(f'Unexpected IMAP command: {command!r}')
            self.send(tag + b' OK ' + command)

    def fetch(self, arg):
        seq, _, items = arg.partition(b' ')
        selected = []
        for part in seq.split(b','):
            if b':' in part:
                first, last = part.split(b':', 1)
                selected.extend(range(int(first), (len(self.server.messages) if last == b'*' else int(last)) + 1))
            else:
                selected.append(len(self.server.messages) if part == b'*' else int(part))
        upper = items.upper()
        body_request = b'BODY.PEEK[]' in upper or b'RFC822.PEEK' in upper
        if body_request:
            self.server.fetches.append(selected)
        for uid in selected:
            if uid < 1 or uid > len(self.server.messages):
                continue
            body = self.server.messages[uid - 1]
            fields = [b'UID %d' % uid]
            for token, value in ((b'RFC822.SIZE', str(len(body)).encode()), (b'FLAGS', FLAGS), (b'INTERNALDATE', DATE)):
                if token in upper:
                    fields.append(token + b' ' + value)
            partial = re.search(rb'BODY\.PEEK\[\]<0\.(\d+)>', upper)
            literal = None
            if body_request:
                literal = body[:int(partial[1])] if partial else body
                field = b'BODY[]<0>' if partial else (b'RFC822' if b'RFC822.PEEK' in upper else b'BODY[]')
            elif header := re.search(rb'BODY(?:\.PEEK)?\[(HEADER(?:\.FIELDS \([^]]*\))?)\]', upper):
                field = b'BODY[' + header[1] + b']'
                literal = body.partition(b'\r\n\r\n')[0] + b'\r\n\r\n'
            elif b'RFC822.HEADER' in upper:
                field = b'RFC822.HEADER'
                literal = body.partition(b'\r\n\r\n')[0] + b'\r\n\r\n'
            elif b'BODYSTRUCTURE' in upper:
                fields.append(b'BODYSTRUCTURE ("TEXT" "PLAIN" NIL NIL NIL "7BIT" %d 1)' % len(body))
            prefix = b'* %d FETCH (' % uid + b' '.join(fields)
            if literal is None:
                self.send(prefix + b')')
            else:
                self.send(prefix + b' ' + field + b' {%d}' % len(literal))
                self.wfile.write(literal)
                self.send(b')')

    def append(self, arg):
        entries = []
        while literal := re.search(rb'\{(\d+)(\+?)\}$', arg):
            if not literal[2]:
                self.send(b'+ send the literal')
            body = self.rfile.read(int(literal[1]))
            entries.append((arg[:literal.start()], body))
            arg = self.rfile.readline().rstrip(b'\r\n')
        self.server.appends.append(len(entries))
        return entries


@contextlib.contextmanager
def mailboxes(*, multiappend=False, outcome='ok'):
    with Mailbox(MESSAGES) as source, Mailbox(multiappend=multiappend, outcome=outcome) as destination:
        threads = []
        for mailbox in (source, destination):
            thread = threading.Thread(target=mailbox.serve_forever, daemon=True)
            thread.start()
            threads.append(thread)
        try:
            yield source, destination
        finally:
            for mailbox, thread in zip((source, destination), threads):
                mailbox.shutdown()
                thread.join(timeout=5)
                if mailbox.errors:
                    raise mailbox.errors[0]


class IMAPBatchTest(unittest.TestCase):
    @classmethod
    def setUpClass(cls):
        directory = tempfile.TemporaryDirectory()
        cls.addClassCleanup(directory.cleanup)
        cls.engine = pathlib.Path(directory.name) / 'imapsync'
        subprocess.run([sys.executable, str(ROOT / 'worker/build-batched-imapsync.py'),
                        str(ROOT / 'third_party/imapsync/imapsync'), str(ROOT / 'worker/imap-batch.pl'),
                        str(cls.engine)], check=True)

    def sync(self, source, destination):
        return subprocess.run(['perl', str(self.engine),
                               '--host1', '127.0.0.1', '--port1', str(source.server_address[1]),
                               '--host2', '127.0.0.1', '--port2', str(destination.server_address[1]),
                               '--user1', 'fixture', '--password1', 'fixture',
                               '--user2', 'fixture', '--password2', 'fixture',
                               '--nossl1', '--nossl2', '--notls1', '--notls2',
                               '--folder=INBOX', '--noautomap', '--noresyncflags', '--noreleasecheck',
                               '--nolog', '--nosslcheck', '--nofoldersizes', '--nofoldersizesatend'],
                              cwd=self.engine.parent, capture_output=True, text=True, timeout=20)

    def test_batches_bodies_and_appends_and_skips_messages_on_a_second_run(self):
        with mailboxes(multiappend=True) as (source, destination):
            result = self.sync(source, destination)
            self.assertEqual(result.returncode, 0, result.stdout + result.stderr)
            self.assertIn('IMAP batch summary: 3 messages in 1 batches', result.stdout)
            self.assertEqual(destination.appends, [3])
            self.assertEqual(source.fetches, [[1, 2, 3]])
            self.assertEqual(destination.messages, MESSAGES)
            self.assertTrue(all(DATE in fields and FLAGS in fields for fields in destination.metadata))
            result = self.sync(source, destination)
            self.assertEqual(result.returncode, 0, result.stdout + result.stderr)
            self.assertEqual(destination.messages, MESSAGES)
            self.assertEqual(destination.appends, [3])

    def test_without_multiappend_uses_individual_transfers(self):
        with mailboxes() as (source, destination):
            result = self.sync(source, destination)
            self.assertEqual(result.returncode, 0, result.stdout + result.stderr)
            self.assertIn('IMAP batch summary: 0 messages in 0 batches', result.stdout)
            self.assertEqual(destination.appends, [1, 1, 1])
            self.assertEqual(source.fetches, [[1], [2], [3]])
            self.assertEqual(destination.messages, MESSAGES)

    def test_rejected_batch_falls_back_but_lost_ack_stops_before_replaying(self):
        with mailboxes(multiappend=True, outcome='reject') as (source, destination):
            result = self.sync(source, destination)
            self.assertEqual(result.returncode, 0, result.stdout + result.stderr)
            self.assertEqual(destination.appends, [3, 1, 1, 1])
            self.assertEqual(destination.messages, MESSAGES)

        with mailboxes(multiappend=True, outcome='lost') as (source, destination):
            result = self.sync(source, destination)
            self.assertNotEqual(result.returncode, 0)
            self.assertIn('batch write could not be confirmed', result.stdout + result.stderr)
            self.assertEqual(destination.appends, [3])
            self.assertEqual(destination.messages, MESSAGES)
            destination.outcome = 'ok'
            result = self.sync(source, destination)
            self.assertEqual(result.returncode, 0, result.stdout + result.stderr)
            self.assertEqual(destination.appends, [3])
            self.assertEqual(destination.messages, MESSAGES)


if __name__ == '__main__':
    unittest.main()
