<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class EmailAlerts
{
    public const OPERATIONS = [
        'dispatcher_failed' => 'The migration dispatcher failed. Check the worker service before starting another migration.',
        'dispatcher_disabled' => 'The migration dispatcher timer is not active. Queued migrations will not start.',
        'backup_failed' => 'The encrypted backup service failed. Check backup operations and take a new verified backup.',
        'backup_disabled' => 'The encrypted backup timer is not active.',
        'backup_stale' => 'No completed encrypted backup was found within the last 36 hours.',
        'restore_failed' => 'The isolated backup restore check failed. Check the backup and recovery key.',
        'restore_disabled' => 'The isolated restore-check timer is not active.',
        'restore_stale' => 'No successful isolated restore check was recorded within the last eight days.',
    ];

    public function __construct(private NotificationMailer $mailer) {}

    public function enqueue(string $key, string $category, string $subject, string $body): string
    {
        $id = (string) Str::uuid();
        DB::table('notification_events')->insertOrIgnore([
            'id' => $id, 'event_key' => $key, 'category' => $category, 'subject' => $subject,
            'body' => $body, 'status' => 'pending', 'attempts' => 0,
            'next_attempt_at' => now(), 'created_at' => now(), 'updated_at' => now(),
        ]);

        return DB::table('notification_events')->where('event_key', $key)->value('id');
    }

    public function scan(array $operations = []): void
    {
        $settings = NotificationSettings::get();
        DB::table('notification_settings')->where('id', 1)->update(['last_checked_at' => now()]);
        if (! $settings['enabled'] || $settings['enabled_at'] === null) {
            return;
        }
        if ($settings['migration_failures']) {
            $attempts = DB::table('migration_attempts as attempt')
                ->join('migration_requests as request', 'request.id', '=', 'attempt.request_id')
                ->where('request.google_oauth', true)->whereColumn('request.active_attempt_id', 'attempt.id')
                ->where(function ($query) use ($settings): void {
                    $query->where(fn ($failed) => $failed->where('attempt.status', 'failed')->where('attempt.finished_at', '>=', $settings['enabled_at']))
                        ->orWhere(fn ($stalled) => $stalled->where('attempt.status', 'running')
                            ->where('attempt.deadline_at', '<=', now())->where('attempt.deadline_at', '>=', $settings['enabled_at']));
                })->get(['attempt.id', 'attempt.request_id', 'attempt.failure_reason', 'request.name']);
            foreach ($attempts as $attempt) {
                $guidance = (TestFailure::tryFrom($attempt->failure_reason ?? '') ?? TestFailure::Interrupted)->guidance();
                $this->enqueue('migration:'.$attempt->id, 'migration', 'Migration needs review',
                    ($attempt->name ?: 'Unnamed migration')." needs operator review.\n\n".$guidance."\n\n".
                    rtrim(config('app.url'), '/').'/operator/requests/'.$attempt->request_id);
            }
        }
        if ($settings['operational_failures']) {
            foreach ($operations as $key => $active) {
                if (! array_key_exists($key, self::OPERATIONS) || ! is_bool($active)) {
                    throw new \InvalidArgumentException('Invalid operational health report.');
                }
                DB::transaction(function () use ($key, $active): void {
                    $previous = DB::table('notification_incidents')->where('key', $key)->first();
                    $episode = ($previous->episode ?? 0) + ($active && ! ($previous->active ?? false) ? 1 : 0);
                    DB::table('notification_incidents')->updateOrInsert(['key' => $key], [
                        'active' => $active, 'episode' => $episode, 'updated_at' => now(),
                    ]);
                    if ($active && ! ($previous->active ?? false)) {
                        $this->enqueue('operation:'.$key.':'.$episode, 'operations', 'Mail migrator operations alert',
                            self::OPERATIONS[$key]."\n\n".rtrim(config('app.url'), '/').'/operator/settings/notifications');
                    }
                });
            }
        }
    }

    public function deliver(?string $onlyId = null): int
    {
        DB::table('notification_events')->where('status', 'sending')->where('attempts', '>=', 3)
            ->where('claimed_until', '<=', now())->update([
                'status' => 'failed', 'next_attempt_at' => null, 'claimed_until' => null, 'updated_at' => now(),
                'claim_id' => null,
            ]);
        $settings = NotificationSettings::get();
        if (! NotificationSettings::configured($settings) || ($onlyId === null && ! $settings['enabled'])) {
            return 0;
        }
        $query = DB::table('notification_events')->where('attempts', '<', 3)
            ->where(fn ($due) => $due->where(fn ($pending) => $pending->whereIn('status', ['pending', 'failed'])->where('next_attempt_at', '<=', now()))
                ->orWhere(fn ($abandoned) => $abandoned->where('status', 'sending')->where('claimed_until', '<=', now())));
        if ($onlyId !== null) {
            $query->where('id', $onlyId)->where('category', 'test');
        } else {
            $categories = array_filter([
                $settings['migration_failures'] ? 'migration' : null,
                $settings['operational_failures'] ? 'operations' : null,
            ]);
            $query->whereIn('category', $categories)->where('created_at', '>=', $settings['enabled_at']);
        }
        $sent = 0;
        foreach ($query->orderBy('created_at')->limit(5)->get() as $event) {
            $claimId = (string) Str::uuid();
            $claimed = DB::table('notification_events')->where('id', $event->id)->where('status', $event->status)
                ->where('attempts', $event->attempts)->where('claim_id', $event->claim_id)->update([
                    'status' => 'sending', 'claim_id' => $claimId, 'claimed_until' => now()->addMinutes(5),
                    'attempts' => $event->attempts + 1, 'last_attempt_at' => now(), 'updated_at' => now(),
                ]);
            if ($claimed !== 1) {
                continue;
            }
            try {
                $this->mailer->send($settings, $event->subject, $event->body, $event->id);
                $result = ['status' => 'sent', 'sent_at' => now(), 'next_attempt_at' => null];
            } catch (\Throwable) {
                // SMTP exceptions can contain credentials or server transcripts.
                $result = ['status' => 'failed', 'next_attempt_at' => $event->attempts >= 2 || $event->category === 'test'
                    ? null : now()->addMinutes($event->attempts === 0 ? 1 : 5)];
            }
            $recorded = DB::table('notification_events')->where('id', $event->id)->where('claim_id', $claimId)
                ->where('status', 'sending')->where('claimed_until', '>', now())->update(
                $result + ['claimed_until' => null, 'updated_at' => now()]
            );
            if ($recorded === 1 && $result['status'] === 'sent') {
                $sent++;
            }
        }

        return $sent;
    }
}
