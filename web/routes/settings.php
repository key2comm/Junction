<?php

use App\Http\Controllers\Settings\AdminUserController;
use App\Http\Controllers\Settings\AiKeyController;
use App\Http\Controllers\Settings\AlertChannelController;
use App\Http\Controllers\Settings\ApiTokenController;
use App\Http\Controllers\Settings\AuditLogController;
use App\Http\Controllers\Settings\BackupController;
use App\Http\Controllers\Settings\SystemHealthController;
use App\Http\Controllers\Settings\BillingController;
use App\Http\Controllers\Settings\BrandingController;
use App\Http\Controllers\Settings\CaptureController;
use App\Http\Controllers\Settings\CertificateController;
use App\Http\Controllers\Settings\ClientDefaultsController;
use App\Http\Controllers\Settings\ErrorMessagesController;
use App\Http\Controllers\Settings\EmailController;
use App\Http\Controllers\Settings\FirewallController;
use App\Http\Controllers\Settings\LogController;
use App\Http\Controllers\Settings\ProfileController;
use App\Http\Controllers\Settings\ReportController;
use App\Http\Controllers\Settings\SecurityController;
use App\Http\Controllers\Settings\StirShakenController;
use Illuminate\Auth\Middleware\RequirePassword;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth'])->group(function () {
    Route::redirect('settings', '/settings/profile');

    Route::get('settings/profile', [ProfileController::class, 'edit'])->name('profile.edit');
    Route::patch('settings/profile', [ProfileController::class, 'update'])->name('profile.update');
});

Route::middleware(['auth', 'verified'])->group(function () {
    Route::delete('settings/profile', [ProfileController::class, 'destroy'])->name('profile.destroy');

    Route::get('settings/security', [SecurityController::class, 'edit'])
        ->middleware(RequirePassword::class)
        ->name('security.edit');

    Route::put('settings/password', [SecurityController::class, 'update'])
        ->middleware('throttle:6,1')
        ->name('user-password.update');

    Route::inertia('settings/appearance', 'settings/Appearance')->name('appearance.edit');

    // Server TLS certificate (Let's Encrypt). Changing it requires a recent password confirmation.
    Route::get('settings/certificate', [CertificateController::class, 'edit'])->middleware('admin')->name('certificate.edit');
    Route::post('settings/certificate', [CertificateController::class, 'store'])
        ->middleware([RequirePassword::class, 'throttle:6,1'])
        ->middleware('admin')->name('certificate.store');
    // REST API tokens. Creating and revoking require a recent password confirmation.
    Route::get('settings/api-tokens', [ApiTokenController::class, 'index'])->middleware('admin')->name('api-tokens.index');
    Route::post('settings/api-tokens', [ApiTokenController::class, 'store'])->middleware(RequirePassword::class)->middleware('admin')->name('api-tokens.store');
    Route::delete('settings/api-tokens/{api_token}', [ApiTokenController::class, 'destroy'])->middleware(RequirePassword::class)->middleware('admin')->name('api-tokens.destroy');

    // AI providers' API keys (ChatGPT, Claude). Changing them requires a recent password confirmation.
    Route::middleware('admin')->group(function () {
        Route::get('settings/api-keys', [AiKeyController::class, 'index'])->name('ai-keys.index');
        Route::put('settings/api-keys/{provider}', [AiKeyController::class, 'update'])->middleware(RequirePassword::class)->name('ai-keys.update');
        Route::post('settings/api-keys/{provider}/test', [AiKeyController::class, 'test'])->middleware('throttle:6,1')->name('ai-keys.test');
        Route::delete('settings/api-keys/{provider}', [AiKeyController::class, 'destroy'])->middleware(RequirePassword::class)->name('ai-keys.destroy');
    });
    // Alert channels (Slack, Teams, webhooks). Their addresses are secrets: changing them requires a recent password confirmation.
    Route::middleware('admin')->group(function () {
        Route::get('settings/alert-channels', [AlertChannelController::class, 'index'])->name('alert-channels.index');
        Route::post('settings/alert-channels', [AlertChannelController::class, 'store'])->middleware(RequirePassword::class)->name('alert-channels.store');
        Route::put('settings/alert-channels/{alertChannel}', [AlertChannelController::class, 'update'])->middleware(RequirePassword::class)->name('alert-channels.update');
        Route::post('settings/alert-channels/{alertChannel}/test', [AlertChannelController::class, 'sendTest'])->middleware('throttle:6,1')->name('alert-channels.test');
        Route::delete('settings/alert-channels/{alertChannel}', [AlertChannelController::class, 'destroy'])->middleware(RequirePassword::class)->name('alert-channels.destroy');
    });
    // STIR/SHAKEN: the signing key is a secret, so saving requires a recent password confirmation.
    Route::middleware('admin')->group(function () {
        Route::get('settings/stir-shaken', [StirShakenController::class, 'index'])->name('stir-shaken.edit');
        Route::put('settings/stir-shaken', [StirShakenController::class, 'update'])->middleware(RequirePassword::class)->name('stir-shaken.update');
    });
    // Logs: search the SIP capture and FreeSWITCH's log (on the queue: php-fpm doesn't read them).
    Route::get('settings/logs', [LogController::class, 'index'])->middleware('admin')->name('logs.index');
    Route::post('settings/logs/search', [LogController::class, 'search'])->middleware(['admin', 'throttle:30,1'])->name('logs.search');
    // Outgoing email (SMTP) for invoices and alerts. Changing it requires a recent password confirmation.
    Route::get('settings/email', [EmailController::class, 'edit'])->middleware('admin')->name('email.edit');
    Route::put('settings/email', [EmailController::class, 'update'])->middleware(RequirePassword::class)->middleware('admin')->name('email.update');
    Route::post('settings/email/test', [EmailController::class, 'test'])->middleware('throttle:6,1')->middleware('admin')->name('email.test');

    // Scheduled call record reports (saved on the server, emailed, SFTP). Saving SFTP credentials needs a recent password confirmation.
    Route::middleware('admin')->group(function () {
        Route::get('settings/reports', [ReportController::class, 'index'])->name('reports.index');
        Route::get('settings/reports/create', [ReportController::class, 'create'])->name('reports.create');
        Route::post('settings/reports', [ReportController::class, 'store'])->middleware(RequirePassword::class)->name('reports.store');
        Route::get('settings/reports/{report}/edit', [ReportController::class, 'edit'])->name('reports.edit');
        Route::put('settings/reports/{report}', [ReportController::class, 'update'])->middleware(RequirePassword::class)->name('reports.update');
        Route::delete('settings/reports/{report}', [ReportController::class, 'destroy'])->name('reports.destroy');
        Route::post('settings/reports/{report}/run', [ReportController::class, 'run'])->middleware('throttle:10,1')->name('reports.run');
        Route::get('settings/report-files/{file}', [ReportController::class, 'download'])->name('reports.files.download');
        Route::get('settings/report-files/{file}/view', [ReportController::class, 'view'])->name('reports.files.view');
        Route::delete('settings/report-files/{file}', [ReportController::class, 'destroyFile'])->name('reports.files.destroy');
    });

    // Per-call SIP captures (PCAP): on/off and retention.
    Route::get('settings/captures', [CaptureController::class, 'edit'])->middleware('admin')->name('captures.edit');
    Route::put('settings/captures', [CaptureController::class, 'update'])->middleware('admin')->name('captures.update');

    // Company logo, icon and footer name.
    Route::get('settings/branding', [BrandingController::class, 'edit'])->middleware('admin')->name('branding.edit');
    Route::post('settings/branding', [BrandingController::class, 'update'])->middleware('admin')->name('branding.update');

    // Built-in billing on/off and invoice options. Changing them requires a recent password confirmation.
    Route::get('settings/billing', [BillingController::class, 'edit'])->middleware('admin')->name('billing.edit');
    Route::put('settings/billing', [BillingController::class, 'update'])->middleware(RequirePassword::class)->middleware('admin')->name('billing.update');

    // Firewall: whitelist, blacklist, service lockdown, fail2ban bans. Changes need a
    // recent password confirmation; keeping a pending change does not (it is timed).
    Route::middleware('admin')->group(function () {
        Route::get('settings/firewall', [FirewallController::class, 'index'])->middleware(RequirePassword::class)->name('firewall.index');
        Route::post('settings/firewall/entries', [FirewallController::class, 'store'])->middleware(RequirePassword::class)->name('firewall.entries.store');
        Route::delete('settings/firewall/entries/{entry}', [FirewallController::class, 'destroy'])->middleware(RequirePassword::class)->name('firewall.entries.destroy');
        Route::put('settings/firewall/lockdown', [FirewallController::class, 'lockdown'])->middleware(RequirePassword::class)->name('firewall.lockdown');
        Route::put('settings/firewall/countries', [FirewallController::class, 'countries'])->middleware(RequirePassword::class)->name('firewall.countries');
        Route::post('settings/firewall/countries/data', [FirewallController::class, 'countryData'])->middleware('throttle:6,1')->name('firewall.countries.data');
        Route::post('settings/firewall/confirm', [FirewallController::class, 'confirm'])->name('firewall.confirm');
        Route::post('settings/firewall/undo', [FirewallController::class, 'undo'])->name('firewall.undo');
        Route::post('settings/firewall/refresh', [FirewallController::class, 'refresh'])->middleware('throttle:12,1')->name('firewall.refresh');
        Route::post('settings/firewall/unban', [FirewallController::class, 'unban'])->middleware(RequirePassword::class)->name('firewall.unban');
        Route::post('settings/firewall/bans/blacklist', [FirewallController::class, 'blacklistBan'])->middleware(RequirePassword::class)->name('firewall.bans.blacklist');
    });

    // Admin users and invitations (owners only, see AdminAreas). Changes need a recent password confirmation.
    Route::middleware('admin')->group(function () {
        Route::get('settings/admin-users', [AdminUserController::class, 'index'])->name('admin-users.index');
        Route::post('settings/admin-users/invite', [AdminUserController::class, 'invite'])->middleware([RequirePassword::class, 'throttle:20,1'])->name('admin-invitations.store');
        Route::post('settings/admin-invitations/{invitation}/resend', [AdminUserController::class, 'resend'])->middleware([RequirePassword::class, 'throttle:20,1'])->name('admin-invitations.resend');
        Route::delete('settings/admin-invitations/{invitation}', [AdminUserController::class, 'revoke'])->name('admin-invitations.destroy');
        Route::patch('settings/admin-users/{user}', [AdminUserController::class, 'update'])->middleware(RequirePassword::class)->name('admin-users.update');
        Route::delete('settings/admin-users/{user}', [AdminUserController::class, 'destroy'])->middleware(RequirePassword::class)->name('admin-users.destroy');
    });

    // Database backups: nightly, kept here and optionally emailed, SFTP and S3. Changing settings and
    // downloading a backup (the whole database) need a recent password confirmation.
    Route::middleware('admin')->group(function () {
        Route::get('settings/backups', [BackupController::class, 'edit'])->name('backups.edit');
        Route::put('settings/backups', [BackupController::class, 'update'])->middleware(RequirePassword::class)->name('backups.update');
        Route::post('settings/backups/run', [BackupController::class, 'run'])->middleware('throttle:6,1')->name('backups.run');
        Route::get('settings/backups/{backup}/download', [BackupController::class, 'download'])->middleware(RequirePassword::class)->name('backups.download');
        Route::delete('settings/backups/{backup}', [BackupController::class, 'destroy'])->middleware(RequirePassword::class)->name('backups.destroy');
    });

    // System health: the server's checks and figures, and the Grafana dashboard to import.
    Route::get('settings/system-health', [SystemHealthController::class, 'index'])->middleware('admin')->name('system-health.index');
    Route::get('settings/system-health/grafana-dashboard', [SystemHealthController::class, 'grafana'])->middleware('admin')->name('system-health.grafana');

    // Audit log: who changed what (owners and admins; owners set the retention).
    Route::get('settings/audit-log', [AuditLogController::class, 'index'])->middleware('admin')->name('audit.index');
    Route::put('settings/audit-log', [AuditLogController::class, 'update'])->middleware('admin')->name('audit.update');

    // What new customer accounts start with.
    Route::get('settings/client-defaults', [ClientDefaultsController::class, 'edit'])->middleware('admin')->name('client-defaults.edit');
    Route::put('settings/client-defaults', [ClientDefaultsController::class, 'update'])->middleware('admin')->name('client-defaults.update');

    // What callers hear when a call to one of our DIDs is refused.
    Route::get('settings/error-messages', [ErrorMessagesController::class, 'edit'])->middleware('admin')->name('error-messages.edit');
    Route::put('settings/error-messages', [ErrorMessagesController::class, 'playback'])->middleware('admin')->name('error-messages.playback');
    Route::post('settings/error-messages/{reason}', [ErrorMessagesController::class, 'update'])->middleware('admin')->name('error-messages.update'); // POST: carries a file upload
    Route::get('settings/error-messages/{reason}/audio', [ErrorMessagesController::class, 'audio'])->middleware('admin')->name('error-messages.audio');

    Route::delete('settings/certificate', [CertificateController::class, 'destroy'])
        ->middleware(RequirePassword::class)
        ->middleware('admin')->name('certificate.destroy');
});

Route::get('.well-known/passkey-endpoints', function () {
    return response()->json([
        'enroll' => route('security.edit'),
        'manage' => route('security.edit'),
    ]);
})->name('well-known.passkeys');
