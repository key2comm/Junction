<?php

namespace App\Services;

use App\Services\Freeswitch\MediaNodeFiles;
use App\Support\Settings;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use OpenSSLAsymmetricKey;
use RuntimeException;
use Throwable;

/**
 * STIR/SHAKEN (Settings → STIR/SHAKEN). Optional and off by default: the switch
 * works the same without it.
 *
 * mod_sofia does the work when FreeSWITCH was built with libstirshaken
 * (installer step 50; config softswitch.stir_shaken says whether it was):
 * - signing: our certificate's private key and its public URL (x5u). Customers
 *   set to an attestation (accounts.stir_attest) have their calls to vendors
 *   signed (route.lua → stir.lua → lcr.lua).
 * - verifying: the STI-PA trusted root certificates. Customers set to verify
 *   (accounts.stir_verify) have their Identity headers checked; the result
 *   goes in the CDR, and "reject" refuses bad signatures with 438.
 *
 * The routing engine asks softswitch_stir(), which only answers while
 * stir.enabled is on, so turning it on and off takes effect on the next call.
 * The key, URL and roots are files mod_sofia reads when FreeSWITCH starts
 * (sofia.conf.xml includes stir_shaken/*.xml): sync() writes them from the
 * queue worker, and a change needs a FreeSWITCH restart (status() says so).
 */
class StirShaken
{
    public const ATTESTATIONS = ['A', 'B', 'C'];

    public const VERIFY = ['off', 'record', 'reject'];

    private const SETTINGS_FILE = 'settings.xml';

    private const KEY_FILE = 'signing.key';

    private const CA_DIR = 'ca';

    public function __construct(private ?string $directory = null)
    {
        $this->directory ??= (string) config('softswitch.freeswitch.stir_dir');
    }

    /** FreeSWITCH was built with libstirshaken. */
    public static function available(): bool
    {
        return (bool) config('softswitch.stir_shaken');
    }

    public static function enabled(): bool
    {
        return self::available() && (bool) Settings::get('stir.enabled', false);
    }

    /** A certificate and key are set up, so customers' calls can be signed. */
    public static function canSign(): bool
    {
        return (bool) Settings::get('stir.signing', false);
    }

    /** Trusted roots are set up, so customers' calls can be verified. */
    public static function canVerify(): bool
    {
        return (bool) Settings::get('stir.verifying', false);
    }

    // --- certificates ---

    /** @return list<string> the PEM certificates in a bundle, in order */
    public static function pemBlocks(string $pem): array
    {
        preg_match_all('/-----BEGIN CERTIFICATE-----[A-Za-z0-9+\/=\s]+-----END CERTIFICATE-----/', $pem, $m);

        return array_map(fn ($b) => preg_replace('/\r\n?/', "\n", trim($b))."\n", $m[0]);
    }

    /** @return array{subject: string, issuer: string, valid_from: string|null, valid_to: string|null, expired: bool, hash: string}|null */
    public static function describe(string $pem): ?array
    {
        $info = @openssl_x509_parse($pem);
        if (! is_array($info)) {
            return null;
        }
        $name = fn (array $n) => (string) ($n['CN'] ?? $n['O'] ?? collect($n)->map(fn ($v, $k) => $k.'='.(is_array($v) ? implode(',', $v) : $v))->implode(', '));
        $from = isset($info['validFrom_time_t']) ? Carbon::createFromTimestamp($info['validFrom_time_t']) : null;
        $to = isset($info['validTo_time_t']) ? Carbon::createFromTimestamp($info['validTo_time_t']) : null;

        return [
            'subject' => $name($info['subject'] ?? []),
            'issuer' => $name($info['issuer'] ?? []),
            'valid_from' => $from?->toIso8601String(),
            'valid_to' => $to?->toIso8601String(),
            'expired' => $to !== null && $to->isPast(),
            'hash' => (string) ($info['hash'] ?? ''),
        ];
    }

    /**
     * Checks a signing certificate (PEM, our certificate first, then its
     * chain) and its private key. Returns an error message, or null when they
     * belong together and the key is an unencrypted P-256 (ES256) key.
     */
    public static function checkSigning(string $certificate, string $key): ?string
    {
        $certs = self::pemBlocks($certificate);
        if ($certs === [] || self::describe($certs[0]) === null) {
            return 'certificate: paste the certificate in PEM format (-----BEGIN CERTIFICATE-----).';
        }
        if (self::describe($certs[0])['expired']) {
            return 'certificate: this certificate has expired.';
        }
        $pkey = self::privateKey($key);
        if ($pkey === null) {
            return 'private_key: paste the private key in PEM format, without a passphrase.';
        }
        $details = openssl_pkey_get_details($pkey);
        if (($details['type'] ?? null) !== OPENSSL_KEYTYPE_EC || ($details['ec']['curve_name'] ?? '') !== 'prime256v1') {
            return 'private_key: STIR/SHAKEN keys are EC P-256 (prime256v1) keys.';
        }
        if (! openssl_x509_check_private_key($certs[0], $pkey)) {
            return 'private_key: this key does not belong to the certificate.';
        }

        return null;
    }

    private static function privateKey(string $pem): ?OpenSSLAsymmetricKey
    {
        if (! str_contains($pem, 'PRIVATE KEY-----') || str_contains($pem, 'ENCRYPTED')) {
            return null;
        }

        return @openssl_pkey_get_private($pem) ?: null;
    }

    // --- FreeSWITCH files ---

    /** @return array<string, string> file (relative to the directory) => contents, for the saved settings */
    public function files(): array
    {
        if (! self::enabled()) {
            return [];
        }
        $dir = rtrim($this->directory, '/');
        $files = [];
        $params = [];

        $key = (string) Settings::get('stir.private_key', '');
        $url = (string) Settings::get('stir.x5u', '');
        if (self::canSign() && $key !== '' && $url !== '') {
            $files[self::KEY_FILE] = preg_replace('/\r\n?/', "\n", trim($key))."\n";
            $params['stir-shaken-as-key'] = $dir.'/'.self::KEY_FILE;
            $params['stir-shaken-as-url'] = $url;
        }

        $seen = [];
        foreach (self::pemBlocks((string) Settings::get('stir.roots', '')) as $pem) {
            $hash = self::describe($pem)['hash'] ?? '';
            if (! preg_match('/^[0-9a-f]{8}$/', $hash)) {
                continue;
            }
            // OpenSSL's hashed-directory names: <subject hash>.<n>
            $n = $seen[$hash] = ($seen[$hash] ?? -1) + 1;
            $files[self::CA_DIR."/{$hash}.{$n}"] = $pem;
        }
        if ($seen !== [] && self::canVerify()) {
            $params['stir-shaken-vs-ca-dir'] = $dir.'/'.self::CA_DIR;
            $params['stir-shaken-vs-cert-path-check'] = 'true';
        }

        $xml = "<include>\n  <!-- Written by Junction (Settings → STIR/SHAKEN). Do not edit. -->\n";
        foreach ($params as $name => $value) {
            $xml .= '  <param name="'.$name.'" value="'.htmlspecialchars($value, ENT_XML1 | ENT_QUOTES).'"/>'."\n";
        }
        $files[self::SETTINGS_FILE] = $xml."</include>\n";

        return $files;
    }

    /**
     * Writes the files FreeSWITCH needs (and removes the rest). Run by the
     * queue worker (SyncSwitchConfig): php-fpm can't write FreeSWITCH's config.
     *
     * @return array{written: int, removed: int}
     */
    public function sync(): array
    {
        $dir = rtrim($this->directory, '/');
        if (! is_dir($dir)) {
            if (! self::available()) {
                return ['written' => 0, 'removed' => 0];
            }
            throw new RuntimeException("STIR/SHAKEN directory {$dir} is missing (re-run the installer).");
        }
        $wanted = $this->files();
        $written = $removed = 0;
        // Media nodes sign calls too: they get the same files (MediaNodeFiles).
        MediaNodeFiles::publish('stir', $wanted);

        foreach ($wanted as $rel => $contents) {
            $path = "{$dir}/{$rel}";
            if (is_file($path) && hash_equals(hash_file('sha256', $path), hash('sha256', $contents))) {
                continue;
            }
            if (! is_dir(dirname($path))) {
                mkdir(dirname($path), 02770, true);
            }
            File::put("{$path}.tmp", $contents);
            chmod("{$path}.tmp", 0640);
            rename("{$path}.tmp", $path);
            $written++;
        }
        foreach ([...(glob("{$dir}/*") ?: []), ...(glob("{$dir}/".self::CA_DIR.'/*') ?: [])] as $path) {
            $rel = substr($path, strlen($dir) + 1);
            if (is_file($path) && ! isset($wanted[$rel])) {
                unlink($path);
                $removed++;
            }
        }

        if ($written + $removed > 0) {
            Settings::put(['stir.files_at' => now()->toIso8601String()]);
        }

        return ['written' => $written, 'removed' => $removed];
    }

    /**
     * Whether FreeSWITCH has loaded the current files: it reads them when it
     * starts, so files written since then need a restart. Null: unknown
     * (FreeSWITCH's start time comes from the scheduler's readings).
     */
    public static function restartNeeded(): ?bool
    {
        $files = Settings::get('stir.files_at');
        if (! self::enabled() || ! $files) {
            return false;
        }
        $sample = Cache::get(SystemHealth::FAST);
        $uptime = $sample['freeswitch']['uptime'] ?? null;
        if (! is_array($sample) || ! is_numeric($uptime)) {
            return null;
        }
        try {
            $started = Carbon::parse($sample['at'])->subSeconds((int) $uptime);

            return Carbon::parse($files)->greaterThan($started);
        } catch (Throwable) {
            return null;
        }
    }
}
