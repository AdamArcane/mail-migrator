<?php

namespace App\Support;

final class RecipientStatus
{
    public static function for(object $job): array
    {
        if (! empty($job->archived_at)) {
            return ['label' => 'Migration archived', 'detail' => 'This migration is archived. Its status and history are available to the operator, but no further changes can be made until it is restored.',
                'tone' => 'action', 'needs_connection' => false, 'connected' => false];
        }
        $provider = SourceConnection::label($job);
        $connected = SourceConnection::usable($job);
        $canConnect = in_array($job->status, ['awaiting_authorization', 'awaiting_start', 'test_requested',
            'preflight_requested', 'preflight_ready', 'preflight_failed', 'test_failed'], true);
        $needsConnection = $canConnect && ! $connected;
        if ($needsConnection) {
            $reconnect = $job->status !== 'awaiting_authorization' || (is_string($job->expected_source_email ?? null) && $job->expected_source_email !== '');
            return ['label' => $job->status === 'test_failed' ? 'Migration needs review' : ($reconnect ? 'Reconnect your '.$provider.' mailbox' : 'Connect your mailbox'),
                'detail' => $reconnect ? 'Your '.$provider.' connection is no longer available. Connect again so we can continue. Copying still requires operator approval.'
                    : 'Choose your source provider and connect the mailbox you want to migrate. Arcane Tech will review it before copying any messages.',
                'tone' => 'action', 'needs_connection' => true, 'connected' => false];
        }
        [$label, $detail, $tone] = match ($job->status) {
            'awaiting_start' => ['Waiting for operator approval', $provider.' mailbox connected. You’re all set. Arcane Tech will check and approve your migration before copying.', 'success'],
            'preflight_requested', 'preflight_running' => ['Checking your migration', 'We’re checking the mailbox connections and selected folders. No action needed; no messages are being copied yet.', 'progress'],
            'preflight_ready' => ['Waiting for operator review', 'The checks are complete. Arcane Tech will review the results before starting. No action needed.', 'success'],
            'preflight_failed', 'test_failed' => ['Migration needs review', 'Arcane Tech is reviewing the migration. No action needed unless we ask you to reconnect.', 'action'],
            'test_requested' => ['Migration queued', 'The operator has approved your migration. Copying will start shortly. No action needed.', 'progress'],
            'verify_requested', 'verify_running' => ['Verifying your migration', 'We’re checking the selected folders for messages still missing from the destination.', 'progress'],
            'test_running' => ['Migration in progress', 'Your messages are being copied and checked. This page updates automatically.', 'progress'],
            'pause_requested' => ['Pausing migration', 'The operator has requested a pause. Please wait while the active transfer stops.', 'progress'],
            'paused' => ['Migration paused', 'Your messages are safe. The operator can resume this migration after reviewing the connection and checks.', 'action'],
            'cancel_requested' => ['Stopping migration', 'The operator has requested a stop. Please wait while the worker finishes stopping.', 'progress'],
            'cancelled' => ['Migration cancelled', 'The migration has stopped. Messages already copied remain on the destination. Arcane Tech can arrange a retry.', 'action'],
            'test_succeeded' => ['Migration complete', 'Your messages have been copied and checked. No further action is needed.', 'success'],
            default => ['Request received', 'Arcane Tech will review your request.', 'progress'],
        };
        return ['label' => $label, 'detail' => $detail, 'tone' => $tone, 'needs_connection' => false, 'connected' => $connected];
    }
}
