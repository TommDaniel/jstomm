<?php

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Attachment;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

/** Relatório semanal ou mensal, com anexos já gerados em memória. */
class RentalReport extends Mailable
{
    use Queueable, SerializesModels;

    /**
     * @param  array<string, mixed>  $data
     * @param  array<int, array{name: string, mime: string, content: string}>  $files
     */
    public function __construct(
        public string $subjectLine,
        public string $template,
        public array $data,
        public array $files = [],
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: $this->subjectLine);
    }

    public function content(): Content
    {
        return new Content(view: $this->template, with: $this->data);
    }

    /** @return array<int, Attachment> */
    public function attachments(): array
    {
        return array_map(function (array $f) {
            $content = $f['content'];

            return Attachment::fromData(fn () => $content, $f['name'])->withMime($f['mime']);
        }, $this->files);
    }
}
