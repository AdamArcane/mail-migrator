<?php

use App\Http\ClientMigrationController;
use App\Http\GoogleConsentController;
use App\Http\ImapSourceController;
use App\Http\EmbeddedInvitationController;
use App\Http\OperatorController;
use App\Http\OperatorPreferencesController;
use App\Http\AdminSettingsController;
use App\Http\HostedBillingController;
use App\Http\HostedRegistrationController;
use Illuminate\Support\Facades\Route;

Route::get('/invite/{token}', [ClientMigrationController::class, 'invite'])
    ->where('token', '[a-f0-9]{64}')
    ->name('invite');

Route::get('/oauth/google/callback', [GoogleConsentController::class, 'callback'])->name('google.callback')->block(60, 10);

Route::get('/oauth/microsoft/callback', [App\Http\MicrosoftConsentController::class, 'callback'])->name('microsoft.callback')->block(60, 10);

Route::get('/oauth/custom/{provider}/callback', function (\Illuminate\Http\Request $request, string $provider) {
    $profile = \App\Support\CustomOAuthSource::find('oauth-'.$provider);
    abort_if($profile === null, 404);
    return (new \App\Http\CustomOAuthConsentController($profile))->callback($request);
})->whereUuid('provider')->name('custom-oauth.callback')->block(60, 10);

Route::prefix('migration/{id}')->where(['id' => '[0-9a-f-]{36}'])->group(function (): void {
    Route::get('/', [ClientMigrationController::class, 'status'])->name('migration.status');
    Route::post('/note', [ClientMigrationController::class, 'saveNote'])->middleware(App\Http\RejectArchivedMigration::class)->name('migration.note.save');
    Route::get('/imap', [ImapSourceController::class, 'form'])->name('imap.form');
    Route::post('/imap', [ImapSourceController::class, 'save'])->middleware(App\Http\RejectArchivedMigration::class)->name('imap.save');
    Route::post('/google', [GoogleConsentController::class, 'start'])->middleware(App\Http\RejectArchivedMigration::class)->name('google.start');
    Route::get('/oauth/continue', fn (\Illuminate\Http\Request $request, string $id) => \App\Http\CustomOAuthConsentController::continuation($request, $id))->name('custom-oauth.continue');
    Route::post('/authorize', [ClientMigrationController::class, 'authorizeProvider'])->middleware(App\Http\RejectArchivedMigration::class)->name('migration.provider.authorize');
    Route::get('/mock/{provider}', [ClientMigrationController::class, 'consent'])
        ->whereIn('provider', array_keys(ClientMigrationController::PROVIDERS))
        ->name('migration.consent');
    Route::post('/mock/{provider}', [ClientMigrationController::class, 'authorizeMock'])->middleware(App\Http\RejectArchivedMigration::class)
        ->whereIn('provider', array_keys(ClientMigrationController::PROVIDERS))
        ->name('migration.authorize');
});

Route::get('/embed/{token}', EmbeddedInvitationController::class)
    ->where('token', '[a-f0-9]{64}')->name('invite.embed');

Route::get('/operator/login', [App\Http\OperatorAuthController::class, 'form'])->name('login');
Route::post('/operator/login', [App\Http\OperatorAuthController::class, 'login'])->middleware('throttle:20,1')->name('login.submit');
Route::post('/operator/logout', [App\Http\OperatorAuthController::class, 'logout'])->name('logout');
Route::get('/operator/register', [HostedRegistrationController::class, 'form'])->name('hosted.register');
Route::post('/operator/register', [HostedRegistrationController::class, 'register'])
    ->middleware('throttle:8,1')->name('hosted.register.submit');
Route::post('/billing/stripe/webhook', [HostedBillingController::class, 'webhook'])
    ->withoutMiddleware(\Illuminate\Foundation\Http\Middleware\PreventRequestForgery::class);

Route::middleware(App\Http\OperatorSession::class)->group(function (): void {
Route::get('/operator/settings/billing', [HostedBillingController::class, 'index'])->name('admin.billing');
Route::post('/operator/settings/billing/checkout', [HostedBillingController::class, 'checkout'])
    ->middleware('throttle:6,1')->name('admin.billing.checkout');
Route::get('/operator/overview', [OperatorController::class, 'overview'])->name('operator.overview');
Route::get('/operator/preferences', [OperatorPreferencesController::class, 'edit'])->name('operator.preferences');
Route::post('/operator/preferences', [OperatorPreferencesController::class, 'update'])->name('operator.preferences.save');
Route::get('/operator', [OperatorController::class, 'index'])->name('operator.index');
Route::get('/operator/archived', [OperatorController::class, 'index'])->name('operator.archived');
Route::get('/operator/settings/users', [App\Http\OperatorUsersController::class, 'index'])->name('admin.users');
Route::get('/operator/settings/users/new', [App\Http\OperatorUsersController::class, 'create'])->name('admin.users.new');
Route::get('/operator/settings/users/{id}/edit', [App\Http\OperatorUsersController::class, 'edit'])->whereNumber('id')->name('admin.users.edit');
Route::post('/operator/settings/users', [App\Http\OperatorUsersController::class, 'store'])->name('admin.users.store');
Route::post('/operator/settings/users/{id}', [App\Http\OperatorUsersController::class, 'update'])->whereNumber('id')->name('admin.users.update');
Route::post('/operator/settings/users/{id}/password', [App\Http\OperatorUsersController::class, 'resetPassword'])->whereNumber('id')->name('admin.users.password');
Route::get('/operator/settings/source-providers', [App\Http\OAuthSettingsController::class, 'index'])->name('admin.sources');
Route::get('/operator/settings/source-providers/oauth/{provider}/edit', [App\Http\OAuthSettingsController::class, 'edit'])->whereIn('provider', ['google', 'microsoft'])->name('admin.sources.oauth.edit');
Route::get('/operator/settings/source-providers/imap/new', [App\Http\ImapSourceProfilesController::class, 'form'])->name('admin.sources.imap.new');
Route::get('/operator/settings/source-providers/imap/instructions', [App\Http\SourceProviderInstructionsController::class, 'fallback'])->name('admin.sources.imap.fallback');
Route::get('/operator/settings/source-providers/imap/{id}/edit', [App\Http\ImapSourceProfilesController::class, 'form'])->whereUuid('id')->name('admin.sources.imap.edit');
Route::post('/operator/settings/source-providers/imap/{id?}', [App\Http\ImapSourceProfilesController::class, 'save'])->whereUuid('id')->name('admin.sources.imap.save');
Route::get('/operator/settings/source-providers/custom-oauth/new', [App\Http\CustomOAuthProfilesController::class, 'form'])->name('admin.sources.custom-oauth.new');
Route::get('/operator/settings/source-providers/custom-oauth/{id}/edit', [App\Http\CustomOAuthProfilesController::class, 'form'])->whereUuid('id')->name('admin.sources.custom-oauth.edit');
Route::post('/operator/settings/source-providers/custom-oauth/{id?}', [App\Http\CustomOAuthProfilesController::class, 'save'])->whereUuid('id')->name('admin.sources.custom-oauth.save');
Route::post('/operator/settings/source-providers/instructions/preview', [App\Http\SourceProviderInstructionsController::class, 'preview'])->name('admin.sources.instructions.preview');
Route::post('/operator/settings/source-providers/instructions/{provider}', [App\Http\SourceProviderInstructionsController::class, 'save'])
    ->where('provider', '(?:google|microsoft|imap|imap-[0-9a-f-]{36}|oauth-[0-9a-f-]{36})')->name('admin.sources.instructions.save');
Route::get('/operator/settings/oauth', [App\Http\OAuthSettingsController::class, 'index'])->name('admin.oauth');
Route::post('/operator/settings/oauth/{provider}', [App\Http\OAuthSettingsController::class, 'save'])->whereIn('provider', ['google', 'microsoft'])->name('admin.oauth.save');
Route::get('/operator/settings', [AdminSettingsController::class, 'index'])->name('admin.settings');
Route::get('/operator/settings/migration-follow-up', [AdminSettingsController::class, 'migrationFollowUp'])->name('admin.migration-follow-up');
Route::post('/operator/settings/migration-follow-up', [AdminSettingsController::class, 'saveMigrationFollowUp'])->name('admin.migration-follow-up.save');
Route::get('/operator/settings/notifications', [AdminSettingsController::class, 'notifications'])->name('admin.notifications');
Route::post('/operator/settings/notifications', [AdminSettingsController::class, 'saveNotifications'])->name('admin.notifications.save');
Route::post('/operator/settings/notifications/test', [AdminSettingsController::class, 'testNotification'])->name('admin.notifications.test');
Route::get('/operator/destinations', [OperatorController::class, 'destinations'])->name('operator.destinations');
Route::post('/operator/destinations', [OperatorController::class, 'saveDestination'])->name('operator.destinations.save');
Route::get('/operator/mailboxes/connect/{id?}', [App\Http\OperatorMailboxController::class, 'saved'])
    ->whereNumber('id')->name('operator.mailbox.saved');
Route::get('/operator/mailboxes/{id}/delete', [App\Http\OperatorMailboxController::class, 'confirmDelete'])
    ->whereNumber('id')->name('operator.destinations.delete.form');
Route::post('/operator/mailboxes/{id}/delete', [App\Http\OperatorMailboxController::class, 'delete'])
    ->whereNumber('id')->name('operator.destinations.delete');
Route::get('/operator/mailboxes/connection/{flow}', [App\Http\OperatorMailboxController::class, 'form'])
    ->whereUuid('flow')->name('operator.mailbox.form');
Route::post('/operator/mailboxes/connection/{flow}', [App\Http\OperatorMailboxController::class, 'connect'])
    ->whereUuid('flow')->name('operator.mailbox.connect')->middleware('throttle:12,1')->block(60, 10);
Route::post('/operator/mailboxes/connection/{flow}/confirm', [App\Http\OperatorMailboxController::class, 'confirm'])
    ->whereUuid('flow')->name('operator.mailbox.confirm')->middleware('throttle:12,1')->block(60, 10);
Route::get('/operator/requests/{id}/destination', [App\Http\OperatorMailboxController::class, 'destination'])
    ->whereUuid('id')->name('operator.mailbox.destination');
Route::get('/operator/requests/{id}/source', [App\Http\OperatorMailboxController::class, 'reconnectSource'])
    ->whereUuid('id')->name('operator.mailbox.source');
Route::get('/operator/invitations/new', [OperatorController::class, 'newInvitation'])->name('operator.new');
Route::post('/operator/invites', [OperatorController::class, 'create'])->name('operator.create');
Route::get('/operator/requests/{id}', [OperatorController::class, 'setup'])
    ->whereUuid('id')->name('operator.setup');
Route::get('/operator/requests/{id}/links', [OperatorController::class, 'links'])
    ->whereUuid('id')->name('operator.links');
Route::post('/operator/requests/{id}/archive', [OperatorController::class, 'archive'])->whereUuid('id')->name('operator.archive');
Route::post('/operator/requests/{id}/restore', [OperatorController::class, 'restore'])->whereUuid('id')->name('operator.restore');
Route::get('/operator/requests/{id}/delete', [OperatorController::class, 'confirmDelete'])->whereUuid('id')->name('operator.delete.confirm');
Route::post('/operator/requests/{id}/delete', [OperatorController::class, 'delete'])->whereUuid('id')->name('operator.delete');
Route::post('/operator/requests/{id}/preflight/auto-start', [OperatorController::class, 'updatePreflightAutoStart'])->middleware(App\Http\RejectArchivedMigration::class)->whereUuid('id')->name('operator.preflight.auto-start');
Route::post('/operator/requests/{id}/preflight/approve', [OperatorController::class, 'approvePreflight'])->middleware(App\Http\RejectArchivedMigration::class)->whereUuid('id')->name('operator.preflight.approve');
Route::post('/operator/requests/{id}/preflight/reset', [OperatorController::class, 'resetPreflight'])->middleware(App\Http\RejectArchivedMigration::class)->whereUuid('id')->name('operator.preflight.reset');
Route::post('/operator/requests/{id}/start', [OperatorController::class, 'start'])
    ->middleware(App\Http\RejectArchivedMigration::class)->whereUuid('id')->name('operator.start');
Route::post('/operator/requests/{id}/verify', [OperatorController::class, 'verifyOnly'])
    ->middleware(App\Http\RejectArchivedMigration::class)->whereUuid('id')->name('operator.verify');
Route::post('/operator/requests/{id}/retry', [OperatorController::class, 'retryWithConnection'])->middleware(App\Http\RejectArchivedMigration::class)->whereUuid('id')->name('operator.retry');
Route::post('/operator/requests/{id}/cancel', [OperatorController::class, 'cancel'])->middleware(App\Http\RejectArchivedMigration::class)->whereUuid('id')->name('operator.cancel');
Route::get('/operator/requests/{id}/monitoring/start', [OperatorController::class, 'monitoringForm'])->whereUuid('id')->name('operator.monitoring.form');
Route::post('/operator/requests/{id}/follow-up', [OperatorController::class, 'startFollowUp'])->middleware(App\Http\RejectArchivedMigration::class)->whereUuid('id')->name('operator.follow-up.start');
Route::post('/operator/requests/{id}/follow-up/recover', [OperatorController::class, 'recoverFollowUp'])->middleware(App\Http\RejectArchivedMigration::class)->whereUuid('id')->name('operator.follow-up.recover');
Route::post('/operator/requests/{id}/monitoring/stop', [OperatorController::class, 'stopMonitoring'])->middleware(App\Http\RejectArchivedMigration::class)->whereUuid('id')->name('operator.monitoring.stop');
Route::post('/operator/requests/{id}/pause', [OperatorController::class, 'pause'])->middleware(App\Http\RejectArchivedMigration::class)->whereUuid('id')->name('operator.pause');
Route::post('/operator/requests/{id}/resume', [OperatorController::class, 'resume'])->middleware(App\Http\RejectArchivedMigration::class)->whereUuid('id')->name('operator.resume');
Route::post('/operator/requests/{id}/reauthorize', [OperatorController::class, 'requestFreshAuthorization'])
    ->middleware(App\Http\RejectArchivedMigration::class)->whereUuid('id')->name('operator.reauthorize');

});
