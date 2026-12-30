<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Enums\RoleEnum;
use App\Enums\SaasRoadmapStatusEnum;
use App\Enums\SaasRoadmapTaskStatusEnum;
use App\Models\SaasRoadmap;
use App\Models\SaasRoadmapPhase;
use App\Models\SaasRoadmapTask;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class SaasAdminRoadmapSeeder extends Seeder
{
    /**
     * Precargar de forma idempotente la Hoja de Ruta comercial del administrador (28 Dic - 31 Ene).
     */
    public function run(): void
    {
        $title = 'Plan de Ruta Comercial (28 Dic – 31 Ene)';

        $existing = SaasRoadmap::query()->where('title', $title)->first();
        if ($existing !== null) {
            $this->command?->info('La hoja de ruta inicial del administrador ya existe; no se duplicó.');
            return;
        }

        // Buscar el primer usuario administrador en el Tenant Maestro (si existe) o de forma segura en la conexión actual
        $adminUser = $this->resolveAdminUser();

        $centralConn = (string) config('tenancy.database.central_connection', config('database.default'));

        DB::connection($centralConn)->transaction(function () use ($title, $adminUser): void {
            $roadmap = SaasRoadmap::query()->create([
                'title' => $title,
                'description' => 'Plan operativo de prospección, demos, visitas físicas y cierre de cupos de enero para Tova ERP. Avance previo: referidos enviados a 5 farmacias y control de leads montado en Tova ERP.',
                'start_date' => '2026-12-28',
                'end_date' => '2027-01-31',
                'global_goal' => '6 a 10 farmacias nuevas activas',
                'status' => SaasRoadmapStatusEnum::ACTIVE->value,
                'owner_user_id' => $adminUser?->id,
                'created_by' => $adminUser?->id,
            ]);

            if ($adminUser !== null) {
                $roadmap->assignedUsers()->syncWithoutDetaching([
                    $adminUser->id => [
                        'can_edit_tasks' => true,
                        'assigned_by' => $adminUser->id,
                    ],
                ]);
            }

            $phases = $this->getPhasesDefinition();
            $now = now();

            foreach ($phases as $phaseIndex => $phaseData) {
                $phase = SaasRoadmapPhase::query()->create([
                    'roadmap_id' => $roadmap->id,
                    'title' => $phaseData['title'],
                    'date_range_label' => $phaseData['date_range_label'],
                    'goal' => $phaseData['goal'],
                    'start_date' => $phaseData['start_date'],
                    'end_date' => $phaseData['end_date'],
                    'color' => $phaseData['color'],
                    'sort_order' => $phaseIndex + 1,
                ]);

                foreach ($phaseData['tasks'] as $taskIndex => $taskData) {
                    $isDone = ($taskData['status'] ?? SaasRoadmapTaskStatusEnum::PENDING->value) === SaasRoadmapTaskStatusEnum::DONE->value;

                    SaasRoadmapTask::query()->create([
                        'phase_id' => $phase->id,
                        'title' => $taskData['title'],
                        'details' => $taskData['details'] ?? null,
                        'day_label' => $taskData['day_label'] ?? null,
                        'scheduled_date' => $taskData['scheduled_date'] ?? null,
                        'status' => $taskData['status'] ?? SaasRoadmapTaskStatusEnum::PENDING->value,
                        'completed_at' => $isDone ? $now : null,
                        'completed_by' => $isDone ? $adminUser?->id : null,
                        'notes' => $taskData['notes'] ?? null,
                        'sort_order' => $taskIndex + 1,
                    ]);
                }
            }
        });

        $this->command?->info('Hoja de ruta inicial del administrador creada correctamente.');
    }

    /**
     * Resolver el usuario administrador desde la BD del Tenant Maestro sin asumir role_id en la BD central.
     */
    protected function resolveAdminUser(): ?object
    {
        $resolver = static function (): ?object {
            if (!Schema::hasTable('users')) {
                return null;
            }

            if (Schema::hasColumn('users', 'role_id')) {
                return User::query()
                    ->whereIn('role_id', [RoleEnum::ADMIN->value, RoleEnum::ADMINISTRADOR->value])
                    ->orderBy('id')
                    ->first();
            }

            return User::query()->orderBy('id')->first();
        };

        if (function_exists('tenancy') && !tenancy()->initialized) {
            $masterTenant = Tenant::query()->where('is_master', true)->first();
            if ($masterTenant !== null) {
                $found = null;
                $masterTenant->run(function () use (&$found, $resolver): void {
                    $found = $resolver();
                });
                if ($found !== null) {
                    return $found;
                }
            }
        }

        return $resolver();
    }

    /**
     * Definición completa de fases y tareas con su estado inicial.
     *
     * @return array<int, array<string, mixed>>
     */
    protected function getPhasesDefinition(): array
    {
        $done = SaasRoadmapTaskStatusEnum::DONE->value;
        $pending = SaasRoadmapTaskStatusEnum::PENDING->value;

        return [
            [
                'title' => 'Fase 0: Preparación Final',
                'date_range_label' => '28 al 31 de diciembre',
                'goal' => 'Referidos enviados a 5 farmacias y control de leads montado en Tova ERP.',
                'start_date' => '2026-12-28',
                'end_date' => '2026-12-31',
                'color' => 'primary',
                'tasks' => [
                    [
                        'day_label' => 'Lunes 28 Dic',
                        'scheduled_date' => '2026-12-28',
                        'title' => 'Terminar de cargar en tu módulo de control de Tova ERP todos los números de dueños de farmacia que tienes.',
                        'status' => $done,
                    ],
                    [
                        'day_label' => 'Lunes 28 Dic',
                        'scheduled_date' => '2026-12-28',
                        'title' => 'Crear tu nota/chat "PLANTILLAS TOVA" en el celular y PC con las 4 plantillas de arriba.',
                        'status' => $done,
                    ],
                    [
                        'day_label' => 'Lunes 28 Dic',
                        'scheduled_date' => '2026-12-28',
                        'title' => 'Enviar el mensaje de referidos a la 6ta farmacia (y a tus otros 3 clientes si aún no se los enviaste).',
                        'status' => $done,
                    ],
                    [
                        'day_label' => 'Martes 29 Dic',
                        'scheduled_date' => '2026-12-29',
                        'title' => 'Grabar los 3 videos de pantalla (30 seg cada uno).',
                        'details' => "- Importación de facturas de droguería.\n- Lotes, vencimientos y caja multi-moneda (sin tema fiscal).\n- Comparador de precios entre droguerías.",
                        'status' => $done,
                    ],
                    [
                        'day_label' => 'Martes 29 Dic',
                        'scheduled_date' => '2026-12-29',
                        'title' => 'Editar los 3 videos en CapCut con subtítulos grandes y claros (9:16 vertical o 1:1 cuadrado).',
                        'status' => $done,
                    ],
                    [
                        'day_label' => 'Martes 29 Dic',
                        'scheduled_date' => '2026-12-29',
                        'title' => 'Enviar la Plantilla 1 a los primeros 10–15 números de tu lista (9:30–11:30 AM o 2:30–4:30 PM) y marcarlos en tu ERP como Contactado.',
                        'status' => $done,
                    ],
                    [
                        'day_label' => 'Miércoles 30 Dic',
                        'scheduled_date' => '2026-12-30',
                        'title' => 'Montar y programar la campaña en Meta Ads para arrancar el 2 de enero a las 7:00 AM.',
                        'details' => "- 1 campaña · $1.50/día · 1 solo conjunto de anuncios (San Cristóbal + 25 km, 28–60 años, público abierto).\n- Subir los 3 videos compitiendo entre sí con el copy de los 10 cupos de enero.",
                        'status' => $done,
                    ],
                    [
                        'day_label' => 'Miércoles 30 Dic',
                        'scheduled_date' => '2026-12-30',
                        'title' => 'Enviar la Plantilla 1 a los siguientes 10–15 números de tu lista y registrar en Tova ERP.',
                        'status' => $done,
                    ],
                    [
                        'day_label' => 'Miércoles 30 Dic',
                        'scheduled_date' => '2026-12-30',
                        'title' => 'Listar en Google Maps las 40 farmacias físicas de San Cristóbal y alrededores que visitarás en enero (10 por zona/semana).',
                        'status' => $pending,
                    ],
                    [
                        'day_label' => 'Jueves 31 Dic',
                        'scheduled_date' => '2026-12-31',
                        'title' => 'Preparar tu entorno de demo limpio (productos cargados, lotes por vencer y 2 droguerías cargadas para que el comparador brille en vivo).',
                        'status' => $done,
                    ],
                    [
                        'day_label' => 'Jueves 31 Dic',
                        'scheduled_date' => '2026-12-31',
                        'title' => 'Revisar en tu ERP a quiénes les tocan los 3 días de seguimiento para mandarles la Plantilla 2 el 2 de enero.',
                        'status' => $pending,
                    ],
                ],
            ],
            [
                'title' => 'Fase 1: Lanzamiento y Tracción (Semana 1)',
                'date_range_label' => '2 al 8 de enero',
                'goal' => '10 visitas físicas, 4–6 demos, 2 farmacias instaladas.',
                'start_date' => '2027-01-02',
                'end_date' => '2027-01-08',
                'color' => 'info',
                'tasks' => [
                    [
                        'day_label' => 'Viernes 2 Ene',
                        'scheduled_date' => '2027-01-02',
                        'title' => 'Confirmar que Meta Ads arrancó sin rechazos y que los mensajes entran bien a tu WhatsApp.',
                        'status' => $pending,
                    ],
                    [
                        'day_label' => 'Lunes a Viernes',
                        'scheduled_date' => '2027-01-02',
                        'title' => 'Ejecutar bloque diario fijo (Lunes a Viernes).',
                        'details' => "- 8:00 AM – 12:00 PM: Instalaciones, migración de inventarios y soporte.\n- 2:00 PM – 5:00 PM: Responder WhatsApp, demos de 15 min, envíos en frío (10–15/día) y patrullaje físico.",
                        'status' => $pending,
                    ],
                    [
                        'day_label' => 'Semana 1',
                        'scheduled_date' => '2027-01-05',
                        'title' => 'Patrullaje Zona 1: Visitar 10 farmacias en horas valle (9:30–11:00 AM o 2:30–4:00 PM) con laptop/tablet lista para mostrar el comparador en 3 minutos.',
                        'status' => $pending,
                    ],
                    [
                        'day_label' => 'Semana 1',
                        'scheduled_date' => '2027-01-04',
                        'title' => 'Alianzas locales: Contactar a 5 técnicos de máquinas fiscales o vendedores de droguerías (bono de $15 USD por cada farmacia que cierre y pague su mes 1).',
                        'status' => $done,
                    ],
                    [
                        'day_label' => 'Jueves 8 Ene',
                        'scheduled_date' => '2027-01-08',
                        'title' => 'Recordatorio a tus clientes actuales sobre los referidos ("Ya nos quedan X cupos de los 10 de enero").',
                        'status' => $pending,
                    ],
                ],
            ],
            [
                'title' => 'Fase 2: Optimización y Prueba Social (Semana 2)',
                'date_range_label' => '9 al 15 de enero',
                'goal' => '10 visitas físicas, 5–7 demos, 2–3 farmacias instaladas.',
                'start_date' => '2027-01-09',
                'end_date' => '2027-01-15',
                'color' => 'warning',
                'tasks' => [
                    [
                        'day_label' => 'Viernes 9 Ene',
                        'scheduled_date' => '2027-01-09',
                        'title' => 'Auditoría Meta Ads: Revisar cuál de los 3 videos trae conversaciones más baratas. Apagar el peor y dejar corriendo los 2 ganadores.',
                        'status' => $pending,
                    ],
                    [
                        'day_label' => 'Semana 2',
                        'scheduled_date' => '2027-01-12',
                        'title' => 'Grabar 1 testimonio real (30 seg): Al visitar a una de tus farmacias actuales, grabar un video corto del dueño diciendo qué le ahorra más tiempo de Tova ERP.',
                        'status' => $pending,
                    ],
                    [
                        'day_label' => 'Semana 2',
                        'scheduled_date' => '2027-01-13',
                        'title' => 'Patrullaje Zona 2: Visitar 10 farmacias nuevas y cargar cada contacto en tu ERP.',
                        'status' => $pending,
                    ],
                    [
                        'day_label' => 'Semana 2',
                        'scheduled_date' => '2027-01-15',
                        'title' => 'Limpieza de pipeline en Tova ERP: Enviar seguimiento a todos los interesados de la Semana 1 que no agendaron demo.',
                        'status' => $pending,
                    ],
                ],
            ],
            [
                'title' => 'Fase 3: Empuje con Testimonio y Retención (Semana 3)',
                'date_range_label' => '16 al 22 de enero',
                'goal' => '10 visitas físicas, 2–3 farmacias instaladas.',
                'start_date' => '2027-01-16',
                'end_date' => '2027-01-22',
                'color' => 'secondary',
                'tasks' => [
                    [
                        'day_label' => 'Lunes 16 Ene',
                        'scheduled_date' => '2027-01-16',
                        'title' => 'Subir el video testimonio real a Meta Ads (reemplazando al segundo video menos rentable).',
                        'status' => $pending,
                    ],
                    [
                        'day_label' => 'Semana 3',
                        'scheduled_date' => '2027-01-19',
                        'title' => 'Patrullaje Zona 3: Visitar 10 farmacias nuevas.',
                        'status' => $pending,
                    ],
                    [
                        'day_label' => 'Semana 3',
                        'scheduled_date' => '2027-01-22',
                        'title' => 'Chequeo de uso real: Llamar o escribir a las farmacias instaladas en la Semana 1 para verificar que estén cargando facturas y usando el sistema a diario (asegura el pago del día 31).',
                        'status' => $pending,
                    ],
                ],
            ],
            [
                'title' => 'Fase 4: Cierre de Cupos de Enero (Semana 4)',
                'date_range_label' => '23 al 31 de enero',
                'goal' => 'Meta global del mes: 6 a 10 farmacias nuevas activas.',
                'start_date' => '2027-01-23',
                'end_date' => '2027-01-31',
                'color' => 'success',
                'tasks' => [
                    [
                        'day_label' => 'Semana 4',
                        'scheduled_date' => '2027-01-25',
                        'title' => 'Patrullaje Zona 4: Últimas 10 farmacias del mes.',
                        'status' => $pending,
                    ],
                    [
                        'day_label' => '26–29 Ene',
                        'scheduled_date' => '2027-01-26',
                        'title' => 'Empuje de cierre: Escribir a todos los leads en estado Demo o Interesado en tu ERP.',
                        'details' => '"Hola [Nombre], el sábado 31 cerramos los últimos X cupos con instalación gratis. ¿Te aparto uno antes de pasar a tarifa normal en febrero?"',
                        'status' => $pending,
                    ],
                    [
                        'day_label' => 'Sábado 31 Ene',
                        'scheduled_date' => '2027-01-31',
                        'title' => 'Revisar tus métricas en el ERP (leads totales, demos, instalaciones y gasto en Ads) para definir el plan y presupuesto de febrero.',
                        'status' => $pending,
                    ],
                ],
            ],
        ];
    }
}
