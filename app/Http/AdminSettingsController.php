<?php

namespace App\Http;

use App\Support\EmailAlerts;
use App\Support\MigrationFollowUpSettings;
use App\Support\NotificationSettings;
use App\Support\OperatorAccess;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

final class AdminSettingsController
{
    private const HEADERS = [
        'Content-Security-Policy' => "default-src 'none'; style-src 'self'; script-src 'self'; base-uri 'none'; form-action 'self'; frame-ancestors 'none'",
        'Cache-Control' => 'no-store',
    ];

    public function index(Request $request): Response
    {
        OperatorAccess::authorize($request);

        return $this->notifications($request);
    }

    public function migrationFollowUp(Request $request): Response
    {
        OperatorAccess::authorize($request);

        return response()->view('migration-follow-up-settings', ['settings' => MigrationFollowUpSettings::get()], headers: self::HEADERS);
    }

    public function saveMigrationFollowUp(Request $request): RedirectResponse
    {
        OperatorAccess::authorize($request);
        $rules = array_map(fn (array $field) => ['required', 'integer', 'between:'.$field[2].','.$field[3]],
            MigrationFollowUpSettings::FIELDS);
        $rules['default_monitoring_hours'][] = 'lte:max_monitoring_hours';
        $input = $request->validate($rules);
        DB::table('migration_follow_up_settings')->upsert([['id' => 1] + array_map('intval', $input)], ['id'], array_keys($input));

        return redirect()->route('admin.migration-follow-up', [], 303)->with('operator_notice', 'Migration follow-up settings saved.');
    }

    public function notifications(Request $request): Response
    {
        OperatorAccess::authorize($request);
        $settings = NotificationSettings::get();
        $hasPassword = $settings['smtp_password'] !== null;
        unset($settings['smtp_password']);

        return response()->view('notification-settings', [
            'settings' => $settings, 'hasPassword' => $hasPassword,
            'configured' => NotificationSettings::configured($settings),
            'deliveries' => DB::table('notification_events')->latest('created_at')->limit(20)
                ->get(['category', 'subject', 'status', 'attempts', 'last_attempt_at', 'sent_at', 'next_attempt_at']),
        ], headers: self::HEADERS);
    }

    public function saveNotifications(Request $request): RedirectResponse
    {
        OperatorAccess::authorize($request);
        $old = NotificationSettings::get();
        $request->validate(['recipients' => ['nullable', 'string', 'max:3000']]);
        $recipients = preg_split('/[,\r\n]+/', (string) $request->input('recipients', ''));
        $request->merge(['recipient_list' => array_values(array_unique(array_filter(array_map('trim', $recipients))))]);
        $input = $request->validate([
            'enabled' => ['required', 'boolean'],
            'host' => ['nullable', 'required_if:enabled,1', 'string', 'max:253', function ($attribute, $value, $fail): void {
                if (! filter_var($value, FILTER_VALIDATE_IP)
                    && ! preg_match('/^[a-z0-9](?:[a-z0-9.-]*[a-z0-9])?$/Di', $value)) {
                    $fail('Enter a mail server hostname or IP address, without a URL or port.');
                }
            }],
            'port' => ['required', 'integer', 'between:1,65535'],
            'encryption' => ['required', Rule::in(['starttls', 'smtps', 'none'])],
            'username' => ['nullable', 'string', 'max:255', 'not_regex:/[\r\n\x00]/'],
            'smtp_password' => ['nullable', 'string', 'max:2048', 'not_regex:/\x00/'],
            'clear_password' => ['sometimes', 'boolean'],
            'from_address' => ['nullable', 'required_if:enabled,1', 'email:rfc', 'max:254'],
            'from_name' => ['nullable', 'string', 'max:120', 'not_regex:/[\r\n]/'],
            'recipient_list' => ['array', 'max:10', 'required_if:enabled,1'],
            'recipient_list.*' => ['email:rfc', 'max:254'],
            'migration_failures' => ['required', 'boolean'],
            'operational_failures' => ['required', 'boolean'],
        ]);
        $newPassword = $input['smtp_password'] ?? null;
        $clearPassword = $request->boolean('clear_password');
        if ($newPassword !== null && $clearPassword) {
            throw ValidationException::withMessages(['smtp_password' => 'Enter a replacement password or remove the saved password, not both.']);
        }
        $changedConnection = strtolower($input['host'] ?? '') !== strtolower($old['host'] ?? '')
            || (int) $input['port'] !== (int) $old['port'] || $input['encryption'] !== $old['encryption']
            || ($input['username'] ?? '') !== ($old['username'] ?? '');
        if ($old['smtp_password'] !== null && $changedConnection && $newPassword === null && ! $clearPassword) {
            throw ValidationException::withMessages(['smtp_password' => 'Re-enter the password when changing the mail connection, or remove the saved password.']);
        }
        $password = $clearPassword ? null : ($newPassword === null ? $old['smtp_password'] : Crypt::encryptString($newPassword));
        if (! empty($input['username']) && $password === null) {
            throw ValidationException::withMessages(['smtp_password' => 'Enter the password for this SMTP username.']);
        }
        if ($request->boolean('enabled') && ! $request->boolean('migration_failures') && ! $request->boolean('operational_failures')) {
            throw ValidationException::withMessages(['enabled' => 'Select at least one alert type before enabling notifications.']);
        }
        $now = now();
        DB::transaction(function () use ($input, $password, $old, $now): void {
            DB::table('notification_settings')->updateOrInsert(['id' => 1], [
                'enabled' => (bool) $input['enabled'], 'host' => strtolower($input['host'] ?? ''),
                'port' => (int) $input['port'], 'encryption' => $input['encryption'],
                'username' => $input['username'] ?? null, 'smtp_password' => $password,
                'from_address' => $input['from_address'] ?? null, 'from_name' => $input['from_name'] ?? null,
                'recipients' => json_encode($input['recipient_list'], JSON_THROW_ON_ERROR),
                'migration_failures' => (bool) $input['migration_failures'],
                'operational_failures' => (bool) $input['operational_failures'],
                'enabled_at' => $input['enabled'] ? ($old['enabled'] ? $old['enabled_at'] : $now) : null,
                'created_at' => $old['created_at'] ?? $now, 'updated_at' => $now,
            ]);
            if (! $input['enabled']) {
                DB::table('notification_events')->whereIn('status', ['pending', 'failed'])->where('category', '!=', 'test')
                    ->update(['status' => 'cancelled', 'next_attempt_at' => null, 'updated_at' => $now]);
                DB::table('notification_incidents')->update(['active' => false, 'updated_at' => $now]);
            } else {
                // Saving corrected settings explicitly re-arms unsent alerts.
                DB::table('notification_events')->where('status', 'failed')->where('category', '!=', 'test')
                    ->where('created_at', '>=', $old['enabled_at'] ?? $now)->update([
                        'status' => 'pending', 'attempts' => 0, 'claim_id' => null,
                        'next_attempt_at' => $now, 'updated_at' => $now,
                    ]);
            }
        });

        return $this->redirect('Notification settings saved.');
    }

    public function testNotification(Request $request, EmailAlerts $alerts): RedirectResponse
    {
        OperatorAccess::authorize($request);
        $settings = NotificationSettings::get();
        if (! NotificationSettings::configured($settings)) {
            throw ValidationException::withMessages(['test' => 'Save the mail server, sender, and recipients before sending a test.']);
        }
        $claimed = DB::table('notification_settings')->where('id', 1)
            ->where(fn ($query) => $query->whereNull('last_test_attempt_at')->orWhere('last_test_attempt_at', '<=', now()->subMinute()))
            ->update(['last_test_attempt_at' => now()]);
        if ($claimed !== 1) {
            throw ValidationException::withMessages(['test' => 'Wait one minute before sending another test email.']);
        }
        $id = $alerts->enqueue('test:'.Str::uuid(), 'test', 'Mail migrator test notification',
            "This test confirms that the saved email notification settings can send to your notification recipients.\n\n".
            rtrim(config('app.url'), '/').'/operator/settings/notifications');
        if ($alerts->deliver($id) !== 1) {
            throw ValidationException::withMessages(['test' => 'The test email could not be sent. Check the saved server, port, TLS mode, credentials, and sender permissions.']);
        }

        return $this->redirect('The mail server accepted the test email for the saved recipients. Check their inboxes.');
    }

    private function redirect(string $message): RedirectResponse
    {
        return redirect()->route('admin.notifications', [], 303)->with('operator_notice', $message);
    }
}
