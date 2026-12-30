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

class SaasRossangelaRoadmapSeeder extends Seeder
{
    /**
     * Precargar de forma idempotente la Hoja de Ruta de enero 2027 para Rossangela.
     */
    public function run(): void
    {
        $title = 'Hoja de Ruta Enero 2027 — Rossangela (Mérida / El Vigía / Panamericana)';

        if (SaasRoadmap::query()->where('title', $title)->exists()) {
            $this->command?->info('La hoja de ruta de Rossangela ya existe; no se duplicó.');
            return;
        }

        // Resolver usuarios desde el Tenant Maestro (donde vive role_id y username)
        [$rossangela, $adminUser, $fallbackSeller] = $this->resolveUsers();

        $ownerUser = $rossangela ?? $fallbackSeller ?? $adminUser;

        $centralConn = (string) config('tenancy.database.central_connection', config('database.default'));

        DB::connection($centralConn)->transaction(function () use ($title, $ownerUser, $adminUser): void {
            $roadmap = SaasRoadmap::query()->create([
                'title' => $title,
                'description' => 'Etapa Inicial: 4 días de ruta en el mes ($60 USD en viáticos, 1 día/semana idealmente martes o miércoles) para lograr 20 visitas presenciales con evidencia (nombre, hora y foto) + 20 contactos por WhatsApp. Comisiones: $30 por cierre (mes 1 pagado), 15%/20% recurrente y bono de $50 al llegar a 10 activas.',
                'start_date' => '2027-01-04',
                'end_date' => '2027-01-29',
                'global_goal' => '4 días de ruta validados (≥20 visitas) y 4–8 farmacias cerradas',
                'status' => SaasRoadmapStatusEnum::ACTIVE->value,
                'owner_user_id' => $ownerUser?->id,
                'created_by' => $adminUser?->id,
            ]);

            $assignPayload = [];
            if ($ownerUser !== null) {
                $assignPayload[$ownerUser->id] = [
                    'can_edit_tasks' => true,
                    'assigned_by' => $adminUser?->id,
                ];
            }
            if ($adminUser !== null) {
                $assignPayload[$adminUser->id] = [
                    'can_edit_tasks' => true,
                    'assigned_by' => $adminUser->id,
                ];
            }
            if (!empty($assignPayload)) {
                $roadmap->assignedUsers()->sync($assignPayload);
            }

            foreach ($this->getPhasesDefinition() as $phaseIndex => $phaseData) {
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
                    SaasRoadmapTask::query()->create([
                        'phase_id' => $phase->id,
                        'title' => $taskData['title'],
                        'details' => $taskData['details'] ?? null,
                        'day_label' => $taskData['day_label'] ?? null,
                        'scheduled_date' => $taskData['scheduled_date'] ?? null,
                        'status' => SaasRoadmapTaskStatusEnum::PENDING->value,
                        'sort_order' => $taskIndex + 1,
                    ]);
                }
            }
        });

        $this->command?->info('Hoja de ruta de Rossangela (Enero 2027) creada correctamente.');
    }

    /**
     * Buscar a Rossangela, al administrador y a un asesor de respaldo en la BD del Tenant Maestro.
     *
     * @return array{0: ?object, 1: ?object, 2: ?object}
     */
    protected function resolveUsers(): array
    {
        $resolver = static function (): array {
            if (!Schema::hasTable('users')) {
                return [null, null, null];
            }

            $nameColumn = Schema::hasColumn('users', 'username') ? 'username' : (Schema::hasColumn('users', 'name') ? 'name' : null);

            $rossangela = User::query()
                ->where(static function ($q) use ($nameColumn): void {
                    if ($nameColumn !== null) {
                        $q->whereRaw("LOWER({$nameColumn}) LIKE ?", ['%rossangela%']);
                    }
                    $q->orWhereRaw('LOWER(email) LIKE ?', ['%rossangela%']);
                })
                ->orderBy('id')
                ->first();

            $admin = null;
            $seller = null;

            if (Schema::hasColumn('users', 'role_id')) {
                $admin = User::query()
                    ->whereIn('role_id', [RoleEnum::ADMIN->value, RoleEnum::ADMINISTRADOR->value])
                    ->orderBy('id')
                    ->first();

                $seller = User::query()
                    ->where('role_id', RoleEnum::ASESOR_COMERCIAL->value)
                    ->orderBy('id')
                    ->first();
            } else {
                $admin = User::query()->orderBy('id')->first();
            }

            return [$rossangela, $admin, $seller];
        };

        if (function_exists('tenancy') && !tenancy()->initialized) {
            $masterTenant = Tenant::query()->where('is_master', true)->first();
            if ($masterTenant !== null) {
                $result = [null, null, null];
                $masterTenant->run(function () use (&$result, $resolver): void {
                    $result = $resolver();
                });

                return $result;
            }
        }

        return $resolver();
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    protected function getPhasesDefinition(): array
    {
        return [
            [
                'title' => 'Semana 1: Arranque y prospección',
                'date_range_label' => '4–8 de enero 2027',
                'goal' => '15–20 farmacias registradas, 10 contactadas por WhatsApp, 1 día de ruta validado (≥5 visitas) y 3–5 demos agendadas.',
                'start_date' => '2027-01-04',
                'end_date' => '2027-01-08',
                'color' => 'primary',
                'tasks' => [
                    [
                        'day_label' => 'Lunes 4 Ene',
                        'scheduled_date' => '2027-01-04',
                        'title' => 'Armar lista de 15–20 farmacias de confianza personal en Potenciales Clientes.',
                        'details' => 'Registrar farmacia, dueño y teléfono. Usar el botón "Nuevo lead" en la cabecera.',
                    ],
                    [
                        'day_label' => 'Lunes 4 Ene',
                        'scheduled_date' => '2027-01-04',
                        'title' => 'Contactar por WhatsApp a las primeras 10 farmacias usando la plantilla y video del Comparador.',
                        'details' => 'Priorizar el video ganador que te indique el admin desde Meta Ads Táchira.',
                    ],
                    [
                        'day_label' => 'Mar/Mié (Ruta #1)',
                        'scheduled_date' => '2027-01-05',
                        'title' => 'Día de Ruta #1 (≥5 visitas): recorrer zona más cercana (ej. Mérida centro).',
                        'details' => 'Presentar Tova al dueño/encargado, mostrar video de 25 seg, sacar WhatsApp del decisor y subir nombre, hora y foto en Mi Cartera SaaS → Jornadas de Ruta.',
                    ],
                    [
                        'day_label' => 'Jueves 7 Ene',
                        'scheduled_date' => '2027-01-07',
                        'title' => 'Coordinar y agendar las primeras demos (3–5) con su Brief previo completo.',
                        'details' => 'Completar en cada lead: sistema actual, dolor principal y fecha/hora de la demo.',
                    ],
                    [
                        'day_label' => 'Viernes 8 Ene',
                        'scheduled_date' => '2027-01-08',
                        'title' => 'Reunión de sincronización (15 min): revisar visitas validadas, demos agendadas y objeción repetida.',
                    ],
                ],
            ],
            [
                'title' => 'Semana 2: Volumen de demos',
                'date_range_label' => '11–15 de enero 2027',
                'goal' => '5+ demos realizadas con dueños y 2 días de ruta acumulados (≥10 visitas presenciales).',
                'start_date' => '2027-01-11',
                'end_date' => '2027-01-15',
                'color' => 'info',
                'tasks' => [
                    [
                        'day_label' => 'Lunes 11 Ene',
                        'scheduled_date' => '2027-01-11',
                        'title' => 'Contactar al segundo bloque de 10 farmacias de su lista personal por WhatsApp.',
                    ],
                    [
                        'day_label' => 'Mar/Mié (Ruta #2)',
                        'scheduled_date' => '2027-01-12',
                        'title' => 'Día de Ruta #2 (≥5 visitas): segunda zona (ej. El Vigía o Ejido).',
                        'details' => 'Subir evidencia con nombre, hora y foto de cada visita en el sistema para validar el viático de $15.',
                    ],
                    [
                        'day_label' => 'Jueves 14 Ene',
                        'scheduled_date' => '2027-01-14',
                        'title' => 'Acompañar y presentar a los dueños al inicio de las primeras 5 demos (15 min) y hacer seguimiento al día siguiente.',
                        'details' => 'Abrir la llamada, presentar al equipo técnico en 30 seg y hacer seguimiento personal si el dueño duda.',
                    ],
                    [
                        'day_label' => 'Viernes 15 Ene',
                        'scheduled_date' => '2027-01-15',
                        'title' => 'Reunión de sincronización (15 min): validar ruta #2, demos realizadas y principales objeciones.',
                    ],
                ],
            ],
            [
                'title' => 'Semana 3: Cierres y activación',
                'date_range_label' => '18–22 de enero 2027',
                'goal' => 'Primeros 2–4 cierres activados y 3 días de ruta validados (≥15 visitas).',
                'start_date' => '2027-01-18',
                'end_date' => '2027-01-22',
                'color' => 'warning',
                'tasks' => [
                    [
                        'day_label' => 'Lunes 18 Ene',
                        'scheduled_date' => '2027-01-18',
                        'title' => 'Enviar el video de Vencimientos/Caja como segundo toque a quienes no respondieron en Semana 1.',
                    ],
                    [
                        'day_label' => 'Mar/Mié (Ruta #3)',
                        'scheduled_date' => '2027-01-19',
                        'title' => 'Día de Ruta #3 (≥5 visitas): eje Panamericana + re-visita rápida a interesados calientes.',
                        'details' => 'Registrar cada visita con foto y hora en Jornadas de Ruta.',
                    ],
                    [
                        'day_label' => 'Jueves 21 Ene',
                        'scheduled_date' => '2027-01-21',
                        'title' => 'Seguimiento intensivo a las demos de la Semana 2 para activar los primeros cierres.',
                        'details' => 'Coordinar con soporte la instalación/migración (cero carga técnica para Rossangela).',
                    ],
                    [
                        'day_label' => 'Viernes 22 Ene',
                        'scheduled_date' => '2027-01-22',
                        'title' => 'Reunión de sincronización (15 min): revisar cierres activados, visitas validadas y ajuste de mensajes.',
                    ],
                ],
            ],
            [
                'title' => 'Semana 4: Cierre de piloto y evaluación',
                'date_range_label' => '25–29 de enero 2027',
                'goal' => '4 días de ruta validados (≥20 visitas), meta piloto de 4–8 farmacias cerradas y revisión formal del acuerdo.',
                'start_date' => '2027-01-25',
                'end_date' => '2027-01-29',
                'color' => 'success',
                'tasks' => [
                    [
                        'day_label' => 'Mar/Mié (Ruta #4)',
                        'scheduled_date' => '2027-01-26',
                        'title' => 'Día de Ruta #4 (≥5 visitas): cierre de cuota de viáticos del mes y seguimiento final a prospectos calientes.',
                    ],
                    [
                        'day_label' => 'Jueves 28 Ene',
                        'scheduled_date' => '2027-01-28',
                        'title' => 'Verificar que cada farmacia cerrada esté usando el sistema y satisfecha con el arranque.',
                    ],
                    [
                        'day_label' => 'Viernes 29 Ene',
                        'scheduled_date' => '2027-01-29',
                        'title' => 'Reunión de cierre de piloto: revisar visitas vs. demos vs. cierres, liquidar viáticos ($60) + comisiones ($30 c/u pagada) y fijar meta de febrero hacia bono de 10 activas ($50).',
                    ],
                ],
            ],
            [
                'title' => 'Rutina semanal y protocolo (Referencia)',
                'date_range_label' => 'Cadencia fija mensual',
                'goal' => 'Mantener disciplina diaria sin diluir el seguimiento.',
                'start_date' => '2027-01-04',
                'end_date' => '2027-01-29',
                'color' => 'secondary',
                'tasks' => [
                    [
                        'day_label' => 'Lunes (2 h)',
                        'title' => 'Planificación y WhatsApp: revisar hoja, enviar 5–10 mensajes nuevos, seguimiento a demos y definir 5–7 farmacias para el día de ruta.',
                    ],
                    [
                        'day_label' => 'Mar / Mié (Jornada)',
                        'title' => 'Día de Ruta: mínimo 5 farmacias el mismo día con nombre, hora y foto de fachada/visita (obligatorio para viático de $15).',
                    ],
                    [
                        'day_label' => 'Jueves',
                        'title' => 'Demos y seguimiento: conectar dueños a demos de 15 min y hacer seguimiento por WhatsApp a quienes ya vieron la demo.',
                    ],
                    [
                        'day_label' => 'Viernes (15 min)',
                        'title' => 'Sincronización con Admin: 3 números rápidos (visitas validadas, demos próxima semana y objeción más repetida).',
                    ],
                ],
            ],
        ];
    }
}
