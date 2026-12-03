<?php

namespace App\Mail;

use App\Models\Cliente;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Support\Collection;

class AvisosLicitaciones extends Mailable
{
    use Queueable;

    public function __construct(public Cliente $cliente, public Collection $avisos) {}

    public function envelope(): Envelope
    {
        $n = $this->avisos->count();

        return new Envelope(subject: $n === 1 ? '1 licitación nueva o modificada' : "{$n} licitaciones nuevas o modificadas");
    }

    public function content(): Content
    {
        return new Content(view: 'mail.avisos');
    }
}
