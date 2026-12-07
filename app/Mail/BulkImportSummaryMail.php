<?php

namespace App\Mail;

use App\Models\BulkImport;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Attachment;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

/**
 * Un solo correo por carga masiva con el listado de todos sus envíos,
 * en lugar de un "Envío confirmado" por cada fila del Excel.
 */
class BulkImportSummaryMail extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(public BulkImport $bulkImport)
    {
    }

    public function envelope(): Envelope
    {
        $n = $this->bulkImport->shipments()->count();

        return new Envelope(
            subject: "Carga masiva confirmada — {$n} envíos".($this->bulkImport->filename ? " ({$this->bulkImport->filename})" : ''),
        );
    }

    public function content(): Content
    {
        $import = $this->bulkImport->loadMissing(['user', 'company']);

        return new Content(
            view: 'emails.bulk-import-summary',
            with: [
                'import' => $import,
                'clientName' => $import->company?->name ?: $import->user?->name ?: 'cliente',
                'shipments' => $import->shipments()->orderBy('id')->get(),
            ],
        );
    }

    public function attachments(): array
    {
        $out = fopen('php://temp', 'r+');
        fwrite($out, "\xEF\xBB\xBF");
        fputcsv($out, ['Guía', 'Ref. cliente', 'Destinatario', 'Teléfono', 'Dirección', 'Ciudad', 'Destino', 'Rastreo']);
        foreach ($this->bulkImport->shipments()->orderBy('id')->get() as $s) {
            fputcsv($out, [
                $s->tracking_number, $s->notes, $s->recipient_name, $s->recipient_phone,
                $s->recipient_address, $s->recipient_city, $s->destination, $s->getTrackingUrl(),
            ]);
        }
        rewind($out);
        $csv = stream_get_contents($out);
        fclose($out);

        return [
            Attachment::fromData(fn () => $csv, "carga-masiva-{$this->bulkImport->id}-guias.csv")
                ->withMime('text/csv'),
        ];
    }
}
