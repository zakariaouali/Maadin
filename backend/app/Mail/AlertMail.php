<?php

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

/** One plain layout for the short "something happened" emails (see App\Support\Alerts). */
class AlertMail extends Mailable implements ShouldQueue
{
    use Queueable, SerializesModels;

    public function __construct(
        public string $title,
        public array $details,
        public string $path,
        public string $lang = 'ar',
    ) {}

    public function envelope(): Envelope
    {
        $first = $this->details[0] ?? '';

        return new Envelope(subject: $this->title . ($first !== '' ? ' — ' . $first : ''));
    }

    public function content(): Content
    {
        $site = rtrim((string) config('app.frontend_url', env('FRONTEND_URL', 'http://localhost:3000')), '/');

        return new Content(
            view: 'emails.alert',
            with: [
                'title'   => $this->title,
                'details' => $this->details,
                'url'     => $site . '/' . $this->lang . $this->path,
                'lang'    => $this->lang,
                'button'  => ['en' => 'Open', 'fr' => 'Ouvrir', 'ar' => 'فتح'][$this->lang] ?? 'Open',
            ],
        );
    }
}
