@extends('admin-settings')
@section('title', 'Email notifications')
@section('body-class', 'operator-ui')
@section('settings-content')
<div class="operator-flow settings-flow">
    <div class="page-heading"><div><h2>Email notifications</h2><p>Set up email delivery and choose which problems need your attention.</p></div></div>
    @if (session('operator_notice'))<p class="notice notice-success" role="status">{{ session('operator_notice') }}</p>@endif
    @if ($errors->any())
        <div class="notice notice-action" role="alert"><p>Check the notification settings:</p><ul>
            @foreach ($errors->all() as $message)<li>{{ $message }}</li>@endforeach
        </ul></div>
    @endif
    <section class="operator-card form-card">
        <form method="post" action="{{ route('admin.notifications.save', absolute: false) }}">
            @csrf
            <h2>Email delivery</h2>
            <div class="form-field folder-options">
                <input type="hidden" name="enabled" value="0">
                <label><input type="checkbox" name="enabled" value="1" @checked(old('enabled', $settings['enabled']))> Enable email alerts</label>
                <p class="field-hint">New migration failures are monitored after alerts are enabled. Existing service problems are reported on the next check.</p>
            </div>
            <h2>Mail server</h2>
            <div class="settings-grid">
                <div class="form-field"><label for="host">SMTP host</label><input id="host" name="host" value="{{ old('host', $settings['host']) }}" maxlength="253" placeholder="smtp.example.com" autocomplete="off"></div>
                <div class="form-field"><label for="port">Port</label><input id="port" name="port" type="number" min="1" max="65535" value="{{ old('port', $settings['port']) }}" required></div>
            </div>
            <div class="form-field"><label for="encryption">Connection security</label><select id="encryption" name="encryption">
                <option value="starttls" @selected(old('encryption', $settings['encryption']) === 'starttls')>STARTTLS (usually port 587)</option>
                <option value="smtps" @selected(old('encryption', $settings['encryption']) === 'smtps')>TLS from connection (usually port 465)</option>
                <option value="none" @selected(old('encryption', $settings['encryption']) === 'none')>No encryption (trusted relay)</option>
            </select><p class="field-hint">TLS modes require a valid server certificate.</p></div>
            <div class="form-field"><label for="username">SMTP username</label><input id="username" name="username" value="{{ old('username', $settings['username']) }}" maxlength="255" autocomplete="off"><p class="field-hint">Leave blank for a relay that does not require authentication.</p></div>
            <div class="form-field"><label for="smtp-password">SMTP password</label><input id="smtp-password" name="smtp_password" type="password" maxlength="2048" autocomplete="new-password">
                <p class="field-hint">{{ $hasPassword ? 'A password is saved. Leave blank to keep it for the same connection.' : 'Enter the password or app password for this SMTP account.' }}</p>
            </div>
            @if ($hasPassword)
                <div class="form-field folder-options"><label><input type="checkbox" name="clear_password" value="1"> Remove the saved password</label></div>
            @endif
            <h2>Sender and recipients</h2>
            <div class="settings-grid">
                <div class="form-field"><label for="from-address">From email address</label><input id="from-address" name="from_address" type="email" value="{{ old('from_address', $settings['from_address']) }}" maxlength="254" autocomplete="off"></div>
                <div class="form-field"><label for="from-name">From name</label><input id="from-name" name="from_name" value="{{ old('from_name', $settings['from_name']) }}" maxlength="120"></div>
            </div>
            <div class="form-field"><label for="recipients">Notification recipients</label><textarea id="recipients" name="recipients" rows="4" autocomplete="off">{{ old('recipients', implode("\n", $settings['recipients'])) }}</textarea><p class="field-hint">Up to 10 email addresses, separated by commas or new lines.</p></div>
            <fieldset class="form-field folder-options"><legend>Send alerts for</legend>
                <input type="hidden" name="migration_failures" value="0">
                <label><input type="checkbox" name="migration_failures" value="1" @checked(old('migration_failures', $settings['migration_failures']))> Migration failures and interrupted runs</label>
                <input type="hidden" name="operational_failures" value="0">
                <label><input type="checkbox" name="operational_failures" value="1" @checked(old('operational_failures', $settings['operational_failures']))> Migration dispatcher problems</label>
            </fieldset>
            <div class="form-actions"><button type="submit">Save notification settings</button></div>
        </form>
    </section>
    <section class="operator-card form-card settings-section">
        <h2>Test delivery</h2><p>Send a test using the saved mail server and recipients. You can test while alerts are disabled.</p>
        <form method="post" action="{{ route('admin.notifications.test', absolute: false) }}">@csrf<button type="submit" @disabled(! $configured)>Send test email</button></form>
        <p class="field-hint">
            @if ($settings['last_checked_at'])
                Monitoring last checked <x-display-date :value="$settings['last_checked_at']" />.
            @else
                Monitoring has not checked this configuration yet.
            @endif
        </p>
    </section>
    <section class="operator-card settings-section">
        <div class="card-heading"><h2>Recent email delivery</h2></div>
        <div class="table-wrap"><table><thead><tr><th>Notification</th><th>Status</th><th>Last attempt</th></tr></thead><tbody>
            @forelse ($deliveries as $delivery)
                <tr><td>{{ $delivery->subject }}</td><td>{{ match ($delivery->status) {
                    'pending' => 'Waiting to send', 'sending' => 'Sending', 'sent' => 'Accepted by mail server',
                    'failed' => $delivery->next_attempt_at ? 'Delivery failed · retry scheduled' : 'Delivery failed · check email settings',
                    'cancelled' => 'Cancelled', default => 'Pending',
                } }}</td><td><x-display-date :value="$delivery->last_attempt_at" /></td></tr>
            @empty<tr><td colspan="3">No emails have been attempted yet.</td></tr>@endforelse
        </tbody></table></div>
    </section>
</div>
@endsection
