<?php

namespace App\Services;

use App\Mail\ScheduledReportMail;
use App\Mail\SummaryReportMail;
use App\Models\ReportFile;
use App\Models\ReportSchedule;
use App\Services\Ai\AiClient;
use App\Services\Ai\AiException;
use App\Services\Ai\ReportAnalysis;
use App\Support\AiSettings;
use App\Support\CdrFilters;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use League\Flysystem\Filesystem;
use League\Flysystem\PhpseclibV3\SftpAdapter;
use League\Flysystem\PhpseclibV3\SftpConnectionProvider;
use RuntimeException;
use Throwable;

/**
 * Settings → Scheduled reports: makes a schedule's call records CSV for one
 * period, keeps it on the server (private local disk, reports/<schedule>/),
 * then emails and/or uploads it by SFTP. Delivery problems are recorded on the
 * file (it stays available to download); runDue() is called hourly.
 */
class ReportRunner
{
    /** Bigger files are not attached: the email says where to download them. */
    public const MAX_ATTACHMENT = 10 * 1024 * 1024;

    /** Make the file for each enabled schedule's last ended period, once. */
    public function runDue(?CarbonImmutable $now = null): int
    {
        $made = 0;
        foreach (ReportSchedule::query()->where('enabled', true)->get() as $schedule) {
            [$start] = $schedule->lastPeriod($now);
            if (! $schedule->files()->where('period_start', $start)->exists()) {
                $this->run($schedule, $now);
                $made++;
            }
        }

        return $made;
    }

    /** Make (or remake) the file for the last ended period, then deliver it. */
    public function run(ReportSchedule $schedule, ?CarbonImmutable $now = null): ReportFile
    {
        [$start, $end] = $schedule->lastPeriod($now);
        $local = $start->setTimezone($schedule->timezone ?: 'UTC');
        $label = match ($schedule->frequency) {
            'weekly' => 'week-'.$local->format('Y-m-d'),
            'monthly' => $local->format('Y-m'),
            default => $local->format('Y-m-d'),
        };
        $filename = sprintf('%s-%s.%s', Str::slug($schedule->name) ?: 'report', $label, $schedule->isSummary() ? 'html' : 'csv');
        $path = "reports/{$schedule->id}/{$filename}";

        $disk = Storage::disk('local');
        $disk->makeDirectory("reports/{$schedule->id}");
        if ($schedule->isSummary()) {
            [$html, $rows] = $this->summary($schedule, $start, $end);
            $disk->put($path, $html);
        } else {
            $out = fopen($disk->path($path), 'w');
            try {
                $rows = CdrCsv::write($out, new CdrFilters($start, $end, array_filter($schedule->filters ?? [], fn ($v) => $v !== null && $v !== '')));
            } finally {
                fclose($out);
            }
        }

        $file = ReportFile::query()->updateOrCreate(
            ['report_schedule_id' => $schedule->id, 'period_start' => $start],
            ['period_end' => $end, 'path' => $path, 'filename' => $filename, 'size' => $disk->size($path), 'rows' => $rows,
                'emailed_at' => null, 'uploaded_at' => null, 'error' => null],
        );
        $this->deliver($schedule, $file);
        $schedule->forceFill(['last_run_at' => now(), 'last_error' => $file->error])->save();

        return $file;
    }

    public function deliver(ReportSchedule $schedule, ReportFile $file): void
    {
        $errors = [];
        if ($schedule->emailAddresses() !== []) {
            try {
                if (! MailSettings::fresh()) {
                    throw new RuntimeException('email (SMTP) is not set up under Settings → Email.');
                }
                Mail::to($schedule->emailAddresses())->send($schedule->isSummary() ? new SummaryReportMail($schedule, $file) : new ScheduledReportMail($schedule, $file));
                $file->emailed_at = now();
            } catch (Throwable $e) {
                $errors[] = 'Email: '.$e->getMessage();
            }
        }
        if ($schedule->sftp_enabled) {
            try {
                $this->upload($schedule, $file);
                $file->uploaded_at = now();
            } catch (Throwable $e) {
                $errors[] = 'SFTP: '.$e->getMessage();
            }
        }
        $file->error = $errors === [] ? null : mb_substr(implode(' ', $errors), 0, 2000);
        $file->save();
    }

    /**
     * A summary report's HTML: the period's figures (SummaryReport) and, when
     * the schedule names an AI with a key, its analysis of them. An AI
     * problem never stops the report: it says why there's no analysis.
     *
     * @return array{0: string, 1: int} the HTML, and the number of calls in the period
     */
    public function summary(ReportSchedule $schedule, CarbonImmutable $start, CarbonImmutable $end): array
    {
        $tz = $schedule->timezone ?: 'UTC';
        $sections = $schedule->options['sections'] ?? array_keys(SummaryReport::SECTIONS);
        $data = app(SummaryReport::class)->build($start, $end, $tz, $sections);
        $localFrom = $start->setTimezone($tz);
        $localTo = $end->setTimezone($tz)->subSecond();
        $periodLabel = $localFrom->isSameDay($localTo) ? $localFrom->format('l j F Y') : $localFrom->format('j M Y').' to '.$localTo->format('j M Y');

        $analysis = $aiNote = $aiLabel = null;
        if ($provider = $schedule->aiProvider()) {
            try {
                $figures = json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
                $reply = AiClient::for($provider)->reply(ReportAnalysis::SYSTEM,
                    [['role' => 'user', 'content' => "Report: {$schedule->name}\nPeriod: {$periodLabel} ({$tz})\n\n```json\n{$figures}\n```"]], 8000);
                $analysis = Str::markdown($reply->text, ['html_input' => 'escape', 'allow_unsafe_links' => false]);
                $aiLabel = (AiSettings::PROVIDERS[$provider]['label'] ?? $provider).', '.$reply->model;
            } catch (AiException $e) {
                $aiNote = 'No AI analysis this time: '.$e->getMessage();
            } catch (Throwable $e) {
                report($e);
                $aiNote = 'No AI analysis this time: something went wrong asking the AI.';
            }
        } elseif (! empty($schedule->options['ai'])) {
            $aiNote = 'No AI analysis: the API key for it was removed (Settings → API Keys).';
        }

        $html = view('reports.summary', [
            'schedule' => $schedule, 'data' => $data, 'sections' => SummaryReport::SECTIONS, 'periodLabel' => $periodLabel, 'timezone' => $tz,
            'host' => config('softswitch.hostname') ?: parse_url((string) config('app.url'), PHP_URL_HOST),
            'analysis' => $analysis, 'aiNote' => $aiNote, 'aiLabel' => $aiLabel,
        ])->render();

        return [$html, (int) ($data['traffic']['calls'] ?? 0)];
    }

    /** Upload to <sftp_path>/<filename> (the directory is made if needed). */
    public function upload(ReportSchedule $schedule, ReportFile $file): void
    {
        $sftp = new Filesystem(new SftpAdapter(self::connection($schedule), rtrim($schedule->sftp_path ?: '.', '/') ?: '/'));
        $stream = Storage::disk('local')->readStream($file->path);
        try {
            $sftp->writeStream($file->filename, $stream);
        } finally {
            if (is_resource($stream)) {
                fclose($stream);
            }
        }
    }

    /** Settings → Scheduled reports → Test SFTP: connect and list the directory. */
    public function testSftp(ReportSchedule $schedule): void
    {
        $sftp = new Filesystem(new SftpAdapter(self::connection($schedule), rtrim($schedule->sftp_path ?: '.', '/') ?: '/'));
        $sftp->listContents('')->toArray();
    }

    private static function connection(ReportSchedule $s): SftpConnectionProvider
    {
        // Never send the login or the report to a server we can't identify.
        $fingerprint = trim((string) $s->sftp_fingerprint);
        if ($fingerprint === '') {
            throw new \RuntimeException("the SFTP server's host key fingerprint is not set. Not connecting to a server that can't be identified.");
        }

        return new SftpConnectionProvider(
            host: (string) $s->sftp_host,
            username: (string) $s->sftp_username,
            password: $s->sftp_password ?: null,
            privateKey: $s->sftp_private_key ?: null,
            port: $s->sftp_port ?: 22,
            timeout: 15,
            maxTries: 2,
            hostFingerprint: $fingerprint,
        );
    }

    /** Delete files older than each schedule's retention. */
    public function prune(): int
    {
        $deleted = 0;
        foreach (ReportSchedule::query()->get(['id', 'retention_days']) as $schedule) {
            $old = $schedule->files()->where('created_at', '<', now()->subDays(max(1, $schedule->retention_days)))->get();
            foreach ($old as $file) {
                $file->delete(); // removes the CSV too
                $deleted++;
            }
        }

        return $deleted;
    }
}
