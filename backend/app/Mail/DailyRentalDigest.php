<?php

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Attachment;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

class DailyRentalDigest extends Mailable
{
    use Queueable, SerializesModels;

    /**
     * @param  array<string, mixed>  $data
     * @param  string|null  $spreadsheetPath  planilha do dia, anexada ao e-mail
     */
    public function __construct(public array $data, public ?string $spreadsheetPath = null)
    {
        // O arquivo temporário é apagado logo após o envio: lê agora.
        $this->spreadsheet = $spreadsheetPath && is_readable($spreadsheetPath)
            ? file_get_contents($spreadsheetPath)
            : null;
    }

    public ?string $spreadsheet;

    public function envelope(): Envelope
    {
        $today = now()->format('d/m/Y');
        $oc = count($this->data['ocupados'] ?? []);
        $va = count($this->data['vagos'] ?? []);

        return new Envelope(
            subject: "Aluguéis {$today}: {$oc} ocupados, {$va} vagos",
        );
    }

    public function content(): Content
    {
        return new Content(
            view: 'mail.daily-digest',
            with: $this->data,
        );
    }

    /** @return array<int, Attachment> */
    public function attachments(): array
    {
        if (! $this->spreadsheet) {
            return [];
        }

        $content = $this->spreadsheet;

        return [
            Attachment::fromData(fn () => $content, 'kitnets-'.now()->format('Y-m-d').'.xlsx')
                ->withMime('application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'),
        ];
    }
}
