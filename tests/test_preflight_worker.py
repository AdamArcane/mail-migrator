"""Exercise the actual runner phase sequence without Docker or mailbox access."""
import os
import pathlib
import subprocess
import tempfile
import unittest

ROOT = pathlib.Path(__file__).resolve().parents[1]


class PreflightWorkerTest(unittest.TestCase):
    def sequence(self, mode, *, failing_phase='', preview=True, finish_ok=True):
        with tempfile.TemporaryDirectory() as directory:
            run = pathlib.Path(directory)
            if preview:
                (run / 'preview.log').write_text('Messages transferred : 0 (could be 12 without --dry mode)\n')
            else:
                (run / 'preview.log').write_text('Messages transferred : 12\n')
            script = '''set -euo pipefail
run=$1
source worker/transfer-phases
run_phase() {
    printf 'phase:%s:%s\\n' "$1" "${2:-}"
    [[ "$1" != "$FAILING_PHASE" ]]
}
artisan() {
    printf 'artisan:%s\\n' "$1"
    [[ "$FINISH_OK" == true ]]
}
claimed=true
run_transfer_phases
printf 'claimed:%s\\n' "$claimed"
'''
            env = dict(os.environ, ARCANE_CLAIM_ACTION=mode, FAILING_PHASE=failing_phase,
                       FINISH_OK='true' if finish_ok else 'false')
            return subprocess.run(['bash', '-c', script, 'test', str(run)], cwd=ROOT,
                                  env=env, capture_output=True, text=True, timeout=5)

    def test_preflight_runs_only_login_and_read_only_preview_then_finishes(self):
        result = self.sequence('claim-preflight-google')
        self.assertEqual(result.returncode, 0, result.stderr)
        self.assertIn('phase:login:--justlogin', result.stdout)
        self.assertIn('phase:preview:--dry', result.stdout)
        self.assertIn('artisan:preflight-succeeded', result.stdout)
        self.assertIn('claimed:false', result.stdout)
        self.assertNotIn('phase:copy', result.stdout)
        self.assertNotIn('phase:rerun', result.stdout)

    def test_failed_checks_and_invalid_preview_cannot_publish_success_or_start_copy(self):
        for options in ({'failing_phase': 'login'}, {'failing_phase': 'preview'}, {'preview': False}):
            with self.subTest(options=options):
                result = self.sequence('claim-preflight-google', **options)
                self.assertNotEqual(result.returncode, 0)
                self.assertNotIn('artisan:preflight-succeeded', result.stdout)
                self.assertNotIn('phase:copy', result.stdout)

    def test_late_completion_rejection_cannot_start_copy(self):
        result = self.sequence('claim-preflight-google', finish_ok=False)
        self.assertNotEqual(result.returncode, 0)
        self.assertNotIn('phase:copy', result.stdout)
        self.assertNotIn('claimed:false', result.stdout)

    def test_approved_copy_retains_copy_and_verification_phases(self):
        result = self.sequence('claim-queued-google')
        self.assertEqual(result.returncode, 0, result.stderr)
        self.assertIn('phase:copy:', result.stdout)
        self.assertIn('phase:rerun:', result.stdout)
        self.assertNotIn('artisan:preflight-succeeded', result.stdout)

    def test_verify_only_runs_one_dry_comparison_and_validates_its_result(self):
        script = r'''set -euo pipefail
run=$1
use_folder_plan=true
claimed=true
printf '%s\n' '{"resolved_folder_plan":{"paths":[{"source":"INBOX","target":"Imported/INBOX"}]}}' > "$run/attempt.json"
source worker/transfer-phases
apply_folder_plan() {
    python3 -c 'import json, sys; assert json.load(sys.stdin)["paths"][0]["target"] == "Imported/INBOX"' < "$run/folder-plan.json"
}
run_phase() {
    printf 'phase:%s:%s\n' "$1" "$2"
    printf '%s\n' "$SUMMARY" > "$run/verify.log"
}
artisan() { printf 'artisan:%s\n' "$*"; }
run_verification
printf 'claimed:%s\n' "$claimed"
'''
        with tempfile.TemporaryDirectory() as directory:
            for summary, expected in (
                ('Messages transferred : 0 (could be 2 without --dry mode)', 'artisan:verify-finished --missing=2'),
                ('Messages transferred : 0 (could be 0 without --dry mode)', 'artisan:verify-finished --missing=0'),
                ('Messages transferred : 2', None),
            ):
                with self.subTest(summary=summary):
                    result = subprocess.run(['bash', '-c', script, 'test', directory], cwd=ROOT,
                                            env=dict(os.environ, SUMMARY=summary), capture_output=True, text=True, timeout=5)
                    if expected is None:
                        self.assertEqual(result.stdout.splitlines(), ['phase:verify:--dry'])
                        self.assertNotEqual(result.returncode, 0)
                    else:
                        self.assertEqual(result.returncode, 0, result.stderr)
                        self.assertEqual(result.stdout.splitlines(), ['phase:verify:--dry', expected, 'claimed:false'])
