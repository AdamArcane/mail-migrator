import os
import pathlib
import subprocess
import unittest

ROOT = pathlib.Path(__file__).resolve().parents[1]


class ImapSourceWorkerTest(unittest.TestCase):
    def configure(self, provider, host, port, security, login):
        script = '''set -euo pipefail
source_provider=$1
source_host=$2
source_port=$3
source_security=$4
source_user=$5
source worker/source-connection
configure_source_connection
printf '%s\\n' "${source_auth_args[@]}" "${source_tls_args[@]}"
'''
        return subprocess.run(['bash', '-c', script, 'test', provider, host, str(port), security, login],
                              cwd=ROOT, capture_output=True, text=True, timeout=5)

    def test_imap_uses_private_password_file_and_never_oauth_arguments(self):
        result = self.configure('imap', 'imap.example.com', 993, 'tls', 'CaseUser')
        self.assertEqual(result.returncode, 0)
        self.assertEqual(result.stdout.splitlines(), ['--passfile1', '/source-credentials/password', '--ssl1'])
        self.assertNotIn('--oauthaccesstoken1', result.stdout)

    def test_starttls_requires_port_143_and_uses_starttls_flag(self):
        result = self.configure('imap', 'imap.example.com', 143, 'starttls', 'User@example.com')
        self.assertEqual(result.returncode, 0)
        self.assertIn('--tls1', result.stdout)
        self.assertNotIn('--ssl1', result.stdout)
        self.assertNotEqual(self.configure('imap', 'imap.example.com', 993, 'starttls', 'CaseUser').returncode, 0)
        self.assertNotEqual(self.configure('imap', 'imap.example.com', 143, 'plain', 'CaseUser').returncode, 0)

    def test_google_cannot_redirect_oauth_token_to_a_custom_host(self):
        result = self.configure('google', 'imap.gmail.com', 993, 'tls', 'user@example.com')
        self.assertEqual(result.returncode, 0)
        self.assertIn('--oauthaccesstoken1', result.stdout)
        self.assertNotEqual(self.configure('google', 'other.example.com', 993, 'tls', 'user@example.com').returncode, 0)
        self.assertNotEqual(self.configure('unknown', 'imap.example.com', 993, 'tls', 'CaseUser').returncode, 0)

    def test_exchange_oauth_is_restricted_to_the_exchange_tls_endpoint(self):
        result = self.configure('microsoft', 'outlook.office365.com', 993, 'tls', 'user@example.com')
        self.assertEqual(result.returncode, 0)
        self.assertEqual(result.stdout.splitlines(), ['--oauthaccesstoken1', '/source-credentials/access-token', '--ssl1'])
        self.assertNotEqual(self.configure('microsoft', 'imap.gmail.com', 993, 'tls', 'user@example.com').returncode, 0)
        self.assertNotEqual(self.configure('microsoft', 'outlook.office365.com', 143, 'starttls', 'user@example.com').returncode, 0)

    def test_custom_oauth_uses_private_token_file_and_tls(self):
        provider = 'oauth-12345678-1234-4234-8234-123456789abc'
        result = self.configure(provider, 'imap.example.com', 993, 'tls', 'user@example.com')
        self.assertEqual(result.returncode, 0)
        self.assertEqual(result.stdout.splitlines(), ['--oauthaccesstoken1', '/source-credentials/access-token', '--ssl1'])
        self.assertNotEqual(self.configure(provider, 'imap.example.com', 143, 'starttls', 'user@example.com').returncode, 0)
        self.assertNotEqual(self.configure('oauth-invalid', 'imap.example.com', 993, 'tls', 'user@example.com').returncode, 0)
