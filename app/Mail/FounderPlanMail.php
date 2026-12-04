<?php

declare(strict_types=1);

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

class FounderPlanMail extends Mailable
{
    use Queueable, SerializesModels;

    /**
     * Datos de personalización del correo Plan Fundador.
     *
     * @var array<string, mixed>
     */
    public array $data;

    /**
     * Constructor del Mailable.
     *
     * @param array<string, mixed> $data
     */
    public function __construct(array $data)
    {
        $this->data = $data;
    }

    /**
     * Configuración del sobre del correo: asunto.
     */
    public function envelope(): Envelope
    {
        $companyLabel = $this->data['company_name'] ?? $this->data['site_name'] ?? 'TOVA';

        return new Envelope(
            subject: 'Plan Fundador Exclusivo (Plan Pro a $30 USD de por vida) — ' . $companyLabel,
        );
    }

    /**
     * Contenido del correo: vista Blade.
     */
    public function content(): Content
    {
        return new Content(
            view: 'emails.founder-plan',
        );
    }

    /**
     * Adjuntos del correo.
     *
     * @return array<int, \Illuminate\Mail\Mailables\Attachment>
     */
    public function attachments(): array
    {
        return [];
    }
}
