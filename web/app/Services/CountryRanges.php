<?php

namespace App\Services;

use App\Support\Settings;
use Illuminate\Support\Facades\Http;
use Locale;
use RuntimeException;

/**
 * Which country each IP network is registered to, for Settings → Firewall →
 * Countries. The data is the five regional internet registries' public
 * "delegated-extended" statistics (no account or licence key needed),
 * downloaded weekly by the queue/scheduler (php-fpm can't reach the network)
 * and kept as one "CC<TAB>network" file. It's where an address block is
 * registered, which is nearly always where it's used, but not always
 * (international companies, VPNs).
 */
class CountryRanges
{
    public const SOURCES = [
        'ARIN' => 'https://ftp.arin.net/pub/stats/arin/delegated-arin-extended-latest',
        'RIPE NCC' => 'https://ftp.ripe.net/pub/stats/ripencc/delegated-ripencc-extended-latest',
        'APNIC' => 'https://ftp.apnic.net/stats/apnic/delegated-apnic-extended-latest',
        'LACNIC' => 'https://ftp.lacnic.net/pub/stats/lacnic/delegated-lacnic-extended-latest',
        'AFRINIC' => 'https://ftp.afrinic.net/pub/stats/afrinic/delegated-afrinic-extended-latest',
    ];

    /** Settings key: {updated_at, ranges, countries} of the data in use, plus the last error and whether a download is running. */
    public const META = 'firewall.country_data';

    /** A registry file with fewer networks than this is taken as a failed download. */
    private const MIN_RANGES = 1000;

    public function path(): string
    {
        return storage_path('app/geoip/countries.tsv');
    }

    public function available(): bool
    {
        return is_file($this->path()) && filesize($this->path()) > 0;
    }

    /** Download all five registries and replace the data (only if every one of them came through). */
    public function refresh(): array
    {
        $dir = dirname($this->path());
        if (! is_dir($dir) && ! mkdir($dir, 0750, true) && ! is_dir($dir)) {
            throw new RuntimeException("Can't create {$dir}.");
        }
        $tmp = "{$this->path()}.new";
        $out = fopen($tmp, 'w');
        $ranges = 0;
        $countries = [];
        try {
            foreach (self::SOURCES as $registry => $url) {
                $file = "{$dir}/download.tmp";
                $response = Http::timeout(300)->connectTimeout(20)->sink($file)->get($url);
                if (! $response->successful()) {
                    throw new RuntimeException("{$registry}: HTTP {$response->status()}.");
                }
                $n = 0;
                foreach ($this->parse($file) as [$cc, $net]) {
                    fwrite($out, "{$cc}\t{$net}\n");
                    $countries[$cc] = true;
                    $n++;
                }
                @unlink($file);
                if ($n < self::MIN_RANGES) {
                    throw new RuntimeException("{$registry}: only {$n} networks in its file; it may be incomplete.");
                }
                $ranges += $n;
            }
            fclose($out);
            rename($tmp, $this->path());
        } catch (\Throwable $e) {
            is_resource($out) && fclose($out);
            @unlink($tmp);
            @unlink("{$dir}/download.tmp");
            throw $e;
        }

        return ['updated_at' => now()->toIso8601String(), 'ranges' => $ranges, 'countries' => count($countries)];
    }

    /**
     * Networks in a registry file: lines "registry|CC|ipv4|start|count|date|status|…"
     * (IPv4: an address count, not always a power of two) or "…|ipv6|start|prefix|…".
     *
     * @return \Generator<array{string, string}>
     */
    public function parse(string $file): \Generator
    {
        $fh = fopen($file, 'r');
        if (! $fh) {
            throw new RuntimeException("Can't read {$file}.");
        }
        try {
            while (($line = fgets($fh)) !== false) {
                $f = explode('|', trim($line));
                if (count($f) < 7 || ! in_array($f[6], ['allocated', 'assigned'], true) || ! preg_match('/^[A-Z]{2}$/', $f[1]) || $f[1] === 'ZZ') {
                    continue;
                }
                if ($f[2] === 'ipv4' && filter_var($f[3], FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) && ctype_digit($f[4])) {
                    foreach (self::rangeToCidrs(ip2long($f[3]), (int) $f[4]) as $net) {
                        yield [$f[1], $net];
                    }
                } elseif ($f[2] === 'ipv6' && filter_var($f[3], FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) && ctype_digit($f[4]) && (int) $f[4] <= 128) {
                    yield [$f[1], strtolower($f[3]).'/'.(int) $f[4]];
                }
            }
        } finally {
            fclose($fh);
        }
    }

    /** @return list<string> the fewest CIDR blocks covering $count IPv4 addresses from $start */
    public static function rangeToCidrs(int $start, int $count): array
    {
        $nets = [];
        $end = min($start + $count, 1 << 32);
        while ($start < $end) {
            $size = $start === 0 ? 1 << 32 : $start & -$start; // the largest block aligned at $start
            while ($size > $end - $start) {
                $size >>= 1;
            }
            $nets[] = long2ip($start).'/'.(32 - (int) log($size, 2));
            $start += $size;
        }

        return $nets;
    }

    /**
     * @param  list<string>  $codes
     * @return list<string> the networks registered to these countries
     */
    public function networks(array $codes): array
    {
        if (! $this->available()) {
            throw new RuntimeException('The country data has not been downloaded yet.');
        }
        $want = array_flip($codes);
        $nets = [];
        $fh = fopen($this->path(), 'r');
        while (($line = fgets($fh)) !== false) {
            [$cc, $net] = explode("\t", rtrim($line, "\n")) + [1 => ''];
            if (isset($want[$cc])) {
                $nets[] = $net;
            }
        }
        fclose($fh);

        return $nets;
    }

    /** The country an address is registered to, or null (private, unknown or no data). */
    public function lookup(?string $ip): ?string
    {
        if ($ip === null || ! $this->available() || ! filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
            return null;
        }
        $v4 = filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false;
        $addr = $v4 ? ip2long($ip) : inet_pton($ip);
        $fh = fopen($this->path(), 'r');
        try {
            while (($line = fgets($fh)) !== false) {
                [$cc, $net] = explode("\t", rtrim($line, "\n")) + [1 => ''];
                [$base, $prefix] = explode('/', $net) + [1 => ''];
                if ($v4 !== ! str_contains($base, ':')) {
                    continue;
                }
                if ($v4) {
                    $mask = $prefix === '0' ? 0 : (-1 << (32 - (int) $prefix)) & 0xFFFFFFFF;
                    if (($addr & $mask) === (ip2long($base) & $mask)) {
                        return $cc;
                    }
                } elseif (self::inV6($addr, (string) inet_pton($base), (int) $prefix)) {
                    return $cc;
                }
            }
        } finally {
            fclose($fh);
        }

        return null;
    }

    /** @return array<string, string> code => English name, for every country in the data (or every known code, without it) */
    public function countries(): array
    {
        $codes = [];
        if ($this->available()) {
            $fh = fopen($this->path(), 'r');
            while (($line = fgets($fh)) !== false) {
                $codes[substr($line, 0, 2)] = true;
            }
            fclose($fh);
        }
        $names = [];
        foreach (array_keys($codes) as $cc) {
            $names[$cc] = self::name($cc);
        }
        asort($names, SORT_NATURAL | SORT_FLAG_CASE);

        return $names;
    }

    public static function name(string $code): string
    {
        $name = class_exists(Locale::class) ? Locale::getDisplayRegion('-'.$code, 'en') : '';

        return $name !== '' && $name !== $code ? $name : $code;
    }

    /** @return array{updated_at?: string, ranges?: int, countries?: int, error?: string, downloading?: bool} */
    public static function meta(): array
    {
        $meta = Settings::get(self::META);

        return is_array($meta) ? $meta : [];
    }

    private static function inV6(string $addr, string $base, int $prefix): bool
    {
        if (strlen($addr) !== 16 || strlen($base) !== 16) {
            return false;
        }
        $bytes = intdiv($prefix, 8);
        if (substr($addr, 0, $bytes) !== substr($base, 0, $bytes)) {
            return false;
        }
        $bits = $prefix % 8;
        if ($bits === 0) {
            return true;
        }
        $mask = (0xFF << (8 - $bits)) & 0xFF;

        return (ord($addr[$bytes]) & $mask) === (ord($base[$bytes]) & $mask);
    }
}
