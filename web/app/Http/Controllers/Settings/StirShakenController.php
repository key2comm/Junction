<?php

namespace App\Http\Controllers\Settings;

use App\Http\Controllers\Controller;
use App\Jobs\SyncSwitchConfig;
use App\Models\Account;
use App\Services\StirShaken;
use App\Support\Settings;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Settings → STIR/SHAKEN: turn it on or off, the signing certificate (its
 * private key is write-only, stored encrypted) and its public URL, and the
 * trusted root certificates for verifying. Which customers are signed or
 * verified is set on each customer. See App\Services\StirShaken.
 */
class StirShakenController extends Controller
{
    public function index(): Response
    {
        $certs = StirShaken::pemBlocks((string) Settings::get('stir.certificate', ''));
        $roots = StirShaken::pemBlocks((string) Settings::get('stir.roots', ''));

        return Inertia::render('settings/StirShaken', [
            'available' => StirShaken::available(),
            'settings' => [
                'enabled' => (bool) Settings::get('stir.enabled', false),
                'x5u' => (string) Settings::get('stir.x5u', ''),
                'certificate' => implode('', $certs),
                'has_key' => Settings::get('stir.private_key') !== null,
                'roots' => implode('', $roots),
            ],
            'certificate' => $certs !== [] ? StirShaken::describe($certs[0]) : null,
            'roots' => array_values(array_filter(array_map(fn ($pem) => StirShaken::describe($pem), $roots))),
            'signing' => StirShaken::canSign(),
            'verifying' => StirShaken::canVerify(),
            'restartNeeded' => StirShaken::restartNeeded(),
            'customers' => [
                'signed' => Account::query()->where('is_customer', true)->whereNotNull('stir_attest')->count(),
                'verified' => Account::query()->where('is_customer', true)->where('stir_verify', '!=', 'off')->count(),
            ],
        ]);
    }

    public function update(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'enabled' => ['required', 'boolean'],
            'x5u' => ['nullable', 'string', 'max:500', 'url:https', 'regex:/^https:\/\/[^\s"\'<>$]+$/'],
            'certificate' => ['nullable', 'string', 'max:65536'],
            'private_key' => ['nullable', 'string', 'max:16384'],
            'roots' => ['nullable', 'string', 'max:1048576'],
        ], [
            'x5u.url' => 'Enter the https:// address where your certificate is published.',
            'x5u.regex' => 'Enter the https:// address where your certificate is published.',
        ]);
        if ($data['enabled'] && ! StirShaken::available()) {
            throw ValidationException::withMessages(['enabled' => 'This server\'s FreeSWITCH was built without STIR/SHAKEN support (see the installer log).']);
        }

        // Signing: a certificate, its key (kept when left empty) and its URL, all or none.
        $x5u = trim((string) ($data['x5u'] ?? ''));
        $certificate = implode('', StirShaken::pemBlocks((string) ($data['certificate'] ?? '')));
        $newKey = trim((string) ($data['private_key'] ?? ''));
        $key = $newKey !== '' ? $newKey : (string) Settings::get('stir.private_key', '');
        if (trim((string) ($data['certificate'] ?? '')) !== '' && $certificate === '') {
            throw ValidationException::withMessages(['certificate' => 'Paste the certificate in PEM format (-----BEGIN CERTIFICATE-----).']);
        }
        $signing = $x5u !== '' || $certificate !== '' || $newKey !== '';
        if ($signing) {
            $missing = array_filter(['x5u' => $x5u === '' ? 'Enter the certificate\'s public https:// address.' : null,
                'certificate' => $certificate === '' ? 'Paste your STIR/SHAKEN certificate.' : null,
                'private_key' => $key === '' ? 'Paste the certificate\'s private key.' : null]);
            if ($missing !== []) {
                throw ValidationException::withMessages($missing);
            }
            if ($error = StirShaken::checkSigning($certificate, $key)) {
                [$field, $message] = explode(': ', $error, 2);
                throw ValidationException::withMessages([$field => ucfirst($message)]);
            }
        }

        // Verifying: the trusted roots (the STI-PA's list of certificate authorities).
        $rootsInput = (string) ($data['roots'] ?? '');
        $roots = StirShaken::pemBlocks($rootsInput);
        if (trim($rootsInput) !== '' && $roots === []) {
            throw ValidationException::withMessages(['roots' => 'Paste the root certificates in PEM format (-----BEGIN CERTIFICATE-----).']);
        }
        foreach ($roots as $i => $pem) {
            if (StirShaken::describe($pem) === null) {
                throw ValidationException::withMessages(['roots' => 'Certificate '.($i + 1).' could not be read.']);
            }
        }
        if (count($roots) > 200) {
            throw ValidationException::withMessages(['roots' => 'At most 200 root certificates.']);
        }

        Settings::put([
            'stir.enabled' => (bool) $data['enabled'],
            'stir.x5u' => $signing ? $x5u : null,
            'stir.certificate' => $signing ? $certificate : null,
            'stir.signing' => $signing,
            'stir.roots' => $roots !== [] ? implode('', $roots) : null,
            'stir.verifying' => $roots !== [],
        ]);
        if (! $signing) {
            Settings::put(['stir.private_key' => null]);
        } elseif ($newKey !== '') {
            Settings::put(['stir.private_key' => $newKey]);
        }
        SyncSwitchConfig::soon();

        Inertia::flash('toast', ['type' => 'success', 'message' => $data['enabled'] ? 'STIR/SHAKEN settings saved.' : 'STIR/SHAKEN is off.']);

        return to_route('stir-shaken.edit');
    }
}
