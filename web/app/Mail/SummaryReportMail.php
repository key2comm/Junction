<?php

namespace App\Mail;

use App\Models\ReportFile;
use App\Models\ReportSchedule;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Support\Facades\Storage;

/** Settings → Reports → a summary: the report itself is the email (HTML). */
class SummaryReportMail extends Mailable
{
    public function __construct(public ReportSchedule $schedule, public ReportFile $file) {}

    public function envelope(): Envelope
    {
        $tz = $this->schedule->timezone ?: 'UTC';
        $from = $this->file->period_start->setTimezone($tz);
        $to = $this->file->period_end->setTimezone($tz)->subSecond();

        return new Envelope(subject: "{$this->schedule->name}: ".($from->isSameDay($to) ? $from->format('D j M Y') : $from->format('j M').' to '.$to->format('j M Y')));
    }

    public function content(): Content
    {
        return new Content(htmlString: (string) Storage::disk('local')->get($this->file->path));
    }
}
