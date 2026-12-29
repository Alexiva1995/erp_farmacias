<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Models\SaasSalesScript;
use Illuminate\Database\Seeder;

class SaasSalesScriptSeeder extends Seeder
{
    /**
     * Precargar de forma idempotente las plantillas comerciales de WhatsApp para Tova ERP.
     */
    public function run(): void
    {
        $scripts = [
            [
                'title' => 'Contacto inicial (Semana 1 - Comparador)',
                'stage' => 'first_contact',
                'body' => "Hola [Nombre], ¿cómo estás? Te escribo porque ahora estoy trabajando con Tova ERP, un sistema para farmacias súper práctico que te compara en segundos las listas de precios de las droguerías para comprar siempre más barato, además de controlar vencimientos y caja en Bs, dólares y pesos.\n\nLo mejor es que la instalación es $0 y solo cuesta $30 al mes todo incluido.\n\nTe paso este video cortico de 25 segundos para que lo veas. ¿Te parece si agendamos una demo rápida de 10 minutos esta semana con el equipo técnico para mostrártelo sin compromiso?",
                'media_url' => null,
                'is_active' => true,
                'sort_order' => 1,
            ],
            [
                'title' => 'Seguimiento (Vencimientos y Caja)',
                'stage' => 'follow_up',
                'body' => 'Hola [Nombre], te comparto este video cortico de cómo Tova ERP te alerta los lotes por vencer y te cuadra la caja en Bs, USD y COP sin descuadres en [Farmacia]. ¿Te queda mejor una demo de 10 min mañana en la mañana o en la tarde?',
                'media_url' => null,
                'is_active' => true,
                'sort_order' => 2,
            ],
            [
                'title' => 'Traspaso interno a Demo (3 líneas)',
                'stage' => 'demo_handoff',
                'body' => "Demo agendada:\n• Dueño: [Nombre]\n• Farmacia: [Farmacia]\n• Sistema actual y dolor principal: (completar antes de iniciar)",
                'media_url' => null,
                'is_active' => true,
                'sort_order' => 3,
            ],
            [
                'title' => 'Cierre de cupos de fin de mes',
                'stage' => 'closing',
                'body' => 'Hola [Nombre], el sábado 31 cerramos los últimos cupos con instalación gratis ($0). ¿Te aparto uno para [Farmacia] antes de pasar a tarifa normal el próximo mes?',
                'media_url' => null,
                'is_active' => true,
                'sort_order' => 4,
            ],
        ];

        foreach ($scripts as $script) {
            SaasSalesScript::query()->firstOrCreate(
                ['title' => $script['title']],
                $script
            );
        }

        $this->command?->info('Plantillas comerciales de WhatsApp verificadas/creadas.');
    }
}
