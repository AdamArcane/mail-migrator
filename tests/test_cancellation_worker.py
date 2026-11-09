import importlib.util
import os
import pathlib
import subprocess
import sys
import tempfile
import time
import unittest

ROOT = pathlib.Path(__file__).resolve().parents[1]
spec = importlib.util.spec_from_file_location('cleanup_relays', ROOT / 'worker/cleanup-relays.py')
relays = importlib.util.module_from_spec(spec)
spec.loader.exec_module(relays)
spec = importlib.util.spec_from_file_location('cancel_phase', ROOT / 'worker/run-phase.py')
phase = importlib.util.module_from_spec(spec)
spec.loader.exec_module(phase)


class CancellationWorkerTest(unittest.TestCase):
    def test_lost_attempt_control_stops_active_child(self):
        observations = []
        def observe():
            observations.append(True)
            if len(observations) >= 2:
                raise phase.PhaseFailure('interrupted')
        with self.assertRaises(phase.PhaseFailure):
            phase.supervise([sys.executable, '-c', 'import time; time.sleep(10)'],
                            lambda: None, 5, interval=.03, observe=observe)
        self.assertGreaterEqual(len(observations), 2)

    def test_orphan_relay_cleanup_matches_exact_directory_and_escalates_if_needed(self):
        with tempfile.TemporaryDirectory() as directory:
            run = pathlib.Path(directory)
            target = 'UNIX-LISTEN:' + str(run / 'imap0.sock') + ',mode=0600'
            other = 'UNIX-LISTEN:' + str(run / 'another/imap0.sock') + ',mode=0600'
            code = 'import signal,time; signal.signal(signal.SIGTERM, signal.SIG_IGN); time.sleep(10)'
            matching = subprocess.Popen(['socat', '-c', code, target], executable=sys.executable)
            unrelated = subprocess.Popen(['socat', '-c', code, other], executable=sys.executable)
            try:
                time.sleep(.1)
                self.assertIn(matching.pid, relays.relay_pids(run))
                self.assertNotIn(unrelated.pid, relays.relay_pids(run))
                self.assertTrue(relays.stop_relays(run, timeout=.1))
                matching.wait(timeout=2)
                self.assertIsNone(unrelated.poll())
            finally:
                for process in (matching, unrelated):
                    if process.poll() is None:
                        process.kill()
                    process.wait()

    def cleanup(self, *, docker_ok=True, relay_ok=True, cancelling=True, pausing=False):
        with tempfile.TemporaryDirectory() as directory:
            run = pathlib.Path(directory) / 'run'
            run.mkdir()
            (run / 'credentials').mkdir()
            (run / 'credentials/destination').write_text('fixture-only-secret')
            script = '''set -euo pipefail
run=$1
name=fixture-worker
s=''
d="$run/credentials"
pids=()
claimed=true
failure=interrupted
python3() {
    if [[ "$1" == worker/runtime.py ]]; then [[ "$DOCKER_OK" == true ]];
    else [[ "$RELAY_OK" == true ]]; fi
}
artisan() {
    if [[ "$1" == cancel-check ]]; then [[ "$CANCELLING" == true ]]; return; fi
    if [[ "$1" == pause-check ]]; then [[ "$PAUSING" == true ]]; return; fi
    if [[ "$1" == cancel-ack ]]; then
        [[ "$CANCELLING" == true ]] || return 1
        [[ ! -e "$run" ]] || return 1
        printf 'ack-after-cleanup\\n'
        return 0
    fi
    if [[ "$1" == pause-ack ]]; then
        [[ "$PAUSING" == true ]] || return 1
        [[ ! -e "$run" ]] || return 1
        printf 'ack-after-cleanup\\n'
        return 0
    fi
    printf 'failure-reported\\n'
}
source worker/cleanup-run
cleanup
if [[ "${cancellation_confirmed:-false}" == true ]]; then printf 'intentional-cancellation\\n'; fi
[[ -e "$run" ]] && printf 'run-remains\\n' || printf 'run-removed\\n'
'''
            env = dict(os.environ, DOCKER_OK=str(docker_ok).lower(), RELAY_OK=str(relay_ok).lower(),
                       CANCELLING=str(cancelling).lower(), PAUSING=str(pausing).lower())
            return subprocess.run(['bash', '-c', script, 'test', str(run)], cwd=ROOT,
                                  env=env, capture_output=True, text=True, timeout=5)

    def test_acknowledgement_happens_only_after_secret_cleanup(self):
        result = self.cleanup()
        self.assertEqual(result.returncode, 0, result.stderr)
        self.assertIn('run-removed', result.stdout)
        self.assertIn('Cancellation confirmed', result.stdout)
        self.assertIn('intentional-cancellation', result.stdout)
        # The acknowledgement's stdout is intentionally suppressed in production;
        # failed cleanup is observable by the preserved private directory instead.
        self.assertNotIn('cleanup is incomplete', result.stderr)

    def test_docker_or_relay_cleanup_failure_keeps_cancellation_pending(self):
        for options in ({'docker_ok': False}, {'relay_ok': False}):
            with self.subTest(options=options):
                result = self.cleanup(**options)
                self.assertEqual(result.returncode, 0, result.stderr)
                self.assertIn('run-remains', result.stdout)
                self.assertNotIn('Cancellation confirmed', result.stdout)
                self.assertIn('cleanup is incomplete', result.stderr)

    def test_pause_acknowledgement_requires_confirmed_cleanup(self):
        result = self.cleanup(cancelling=False, pausing=True)
        self.assertEqual(result.returncode, 0, result.stderr)
        self.assertIn('run-removed', result.stdout)
        self.assertIn('Pause confirmed', result.stdout)
        for options in ({'docker_ok': False}, {'relay_ok': False}):
            with self.subTest(options=options):
                result = self.cleanup(cancelling=False, pausing=True, **options)
                self.assertIn('run-remains', result.stdout)
                self.assertNotIn('Pause confirmed', result.stdout)
