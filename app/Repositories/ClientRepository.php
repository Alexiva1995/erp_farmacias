<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Models\Client;
use Illuminate\Contracts\Pagination\Paginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;

class ClientRepository implements \App\Contracts\Client
{
    public function create(array $data): Model
    {
        if (empty($data['user_id']) && Auth::check()) {
            $data['user_id'] = Auth::id();
        }

        if (array_key_exists('is_spe', $data) && $data['is_spe'] === null) {
            $data['is_spe'] = false;
        }

        $record = Client::create($data);
        return $record;
    }

    public function edit(array $data): Model
    {
        if (($data['name'] || empty($data['name'])) && ($data['last_name'] || empty($data['last_name'])) && strlen($data['phone'] ?? '') === 10) {
            $data['status'] = 2;
        }

        if (($data['phone'] ?? '') === '0') {
            $data['status'] = 1;
        }

        if (Auth::check()) {
            $data['updated_by'] = Auth::id();
        }

        if (array_key_exists('is_spe', $data) && $data['is_spe'] === null) {
            $data['is_spe'] = false;
        }

        Client::where("id", "=", $data["id"])->update($data);
        return Client::with(['company', 'user:id,username', 'updater:id,username'])->find($data["id"]);
    }

    public function consultById(string|int $id): ?Model
    {
        $client = Client::query()->with(["company", "user:id,username", "updater:id,username"])->where("id", "=", $id)->first();
        return $client;
    }

    public function consultByIdentification(string $identification): ?Model
    {
        $rawTrimmed = strtoupper(trim($identification));
        $clean = preg_replace('/[^0-9]/', '', $rawTrimmed);

        if (empty($clean)) {
            return null;
        }

        $query = Client::query()->with(["company", "user:id,username", "updater:id,username"]);

        // Si el documento incluye prefijo (V/E/J/G/P), exigir coincidencia exacta con ese tipo y número
        if (preg_match('/^([VEJGP])\s*-?\s*([0-9]+)$/i', $rawTrimmed, $matches)) {
            $prefix = strtoupper($matches[1]);
            $number = $matches[2];
            $candidates = array_values(array_unique([
                $rawTrimmed,
                "{$prefix}-{$number}",
                "{$prefix}{$number}",
            ]));

            return $query->where(function ($q) use ($candidates, $number, $prefix) {
                $q->whereIn('identification', $candidates)
                    ->orWhere(function ($sub) use ($number, $prefix) {
                        $sub->where('identification', '=', $number)
                            ->whereIn('identification_type', [$prefix, "{$prefix}-"]);
                    });
            })->first();
        }

        // Sin prefijo explícito: buscar solo coincidencias exactas del número completo (sin LIKE parcial)
        $exactCandidates = array_values(array_unique([
            $rawTrimmed,
            $clean,
            "V-{$clean}",
            "E-{$clean}",
            "J-{$clean}",
            "G-{$clean}",
            "P-{$clean}",
            "V{$clean}",
            "E{$clean}",
            "J{$clean}",
            "G{$clean}",
            "P{$clean}",
        ]));

        return $query->whereIn('identification', $exactCandidates)
            ->orderByRaw('CASE WHEN identification = ? THEN 0 ELSE 1 END', [$clean])
            ->first();
    }

    public function consultAll(): Collection
    {
        return Client::query()->with(["company", "user:id,username", "updater:id,username"])->get();
    }

    public function builerPaginate($filtros): Builder
    {
        $consulta = Client::query()
            ->select('clients.*')
            ->leftJoinSub(
                \DB::table('orders')
                    ->select('client_id', \DB::raw('DATEDIFF(NOW(), MAX(order_date)) as days_since_last_purchase'))
                    ->groupBy('client_id'),
                'last_orders',
                'last_orders.client_id',
                '=',
                'clients.id'
            )
            ->addSelect('last_orders.days_since_last_purchase')
            ->with([
                "company" => function ($query) {
                    $query->withTrashed();
                },
                "user:id,username",
                "updater:id,username"
            ]);

        if (array_key_exists("buscardor_filtro", $filtros)) {
            if ($filtros["buscardor_filtro"] != "") {
                $consulta->where(function ($query) use ($filtros) {
                    $query->whereRaw("CONCAT(name,' ',last_name) LIKE ?", ["%{$filtros["buscardor_filtro"]}%"])
                        ->orWhereRaw("CONCAT(last_name,' ',name) LIKE ?", ["%{$filtros["buscardor_filtro"]}%"])
                        ->orWhere("name", "like", "%" . $filtros["buscardor_filtro"] . "%")
                        ->orWhere("last_name", "like", "%" . $filtros["buscardor_filtro"] . "%")
                        ->orWhere("address", "like", "%" . $filtros["buscardor_filtro"] . "%")
                        ->orWhere("id", "like", "%" . $filtros["buscardor_filtro"] . "%")
                        ->orWhere("identification", "like", "%" . $filtros["buscardor_filtro"] . "%");
                });
            }
        }

        if (array_key_exists("fechaDesde_filtro", $filtros) && array_key_exists("fechaHasta_filtro", $filtros)) {
            if ($filtros["fechaDesde_filtro"] != "" && $filtros["fechaHasta_filtro"] != "") {
                $consulta->whereBetween("created_at", [$filtros["fechaDesde_filtro"], $filtros["fechaHasta_filtro"]]);
            }
        }

        if (!array_key_exists("tipo_identificacion_filtro", $filtros)) {
            if (array_key_exists("tipo", $filtros)) {
                $consulta->whereIn("identification_type", $filtros["tipo"]);
            }
        }

        if (array_key_exists("tipo_identificacion_filtro", $filtros)) {
            if ($filtros["tipo_identificacion_filtro"] != "") {
                $consulta->where("identification_type", $filtros["tipo_identificacion_filtro"]);
            } else {
                $consulta->whereIn("identification_type", $filtros["tipo"]);
            }
        }

        if (array_key_exists("company_id", $filtros)) {
            $consulta->where("company_id", "=", $filtros["company_id"]);
        }

        if (array_key_exists("client_type", $filtros) && $filtros["client_type"] != "") {
            $consulta->where("client_type", "=", $filtros["client_type"]);
        }

        if (array_key_exists("sortBy", $filtros) && array_key_exists("orderBy", $filtros)) {
            $consulta->orderBy($filtros["sortBy"], $filtros["orderBy"]);
        } else {
            $consulta->orderBy("name", "ASC");
        }

        if (array_key_exists('status', $filtros)) {
            $consulta->where("status", "=", $filtros["status"]);
        }

        if (array_key_exists("has_phone", $filtros) && $filtros["has_phone"] !== null && $filtros["has_phone"] !== "") {
            if ($filtros["has_phone"] === 'yes') {
                $consulta->whereNotNull('phone')->where('phone', '!=', '');
            } elseif ($filtros["has_phone"] === 'no') {
                $consulta->where(function($q) {
                    $q->whereNull('phone')->orWhere('phone', '=', '');
                });
            }
        }

        if (array_key_exists("user_id", $filtros) && $filtros["user_id"] !== null && $filtros["user_id"] !== "") {
            $consulta->where("clients.user_id", "=", $filtros["user_id"]);
        }

        return $consulta;
    }

    public function filterWithoutPaginate(array $filtros): Collection
    {
        $consulta = $this->builerPaginate($filtros);
        return $consulta->get();
    }

    public function consultAllWithoutCompany(): Collection
    {
        return Client::query()->get();
    }

    public function deleteById(string|int $id): void
    {
        Client::where("id", "=", $id)->delete();
    }

    public function filtrar($filtros, $perPage = 10): LengthAwarePaginator
    {
        $consulta = $this->builerPaginate($filtros);
        return $consulta->paginate($perPage);
    }

    public function assignCompany(int $client_id, int $company_id): ?Model
    {
        $client = $this->consultById((string) $client_id);
        if (!$client) {
            return null;
        }
        $client->company_id = $company_id;
        $client->save();

        return $client;
    }

    public function removerAssignCompany(int $client_id): ?Model
    {
        $client = $this->consultById((string) $client_id);
        if (!$client) {
            return null;
        }
        $client->company_id = null;
        $client->save();

        return $client;
    }

    public function bulkCleanupInvalid(): int
    {
        // 1. Limpiar teléfonos inválidos por formato/patrón basura
        $invalidCount = Client::where(function ($query) {
                $query->where('phone', 'REGEXP', '^[0]+$')
                    ->orWhere('phone', 'REGEXP', '^04[12][246]$')
                    ->orWhere('phone', 'REGEXP', '^4[12][246]$')
                    ->orWhere('phone', 'REGEXP', '^04$')
                    ->orWhere('phone', '12345678')
                    ->orWhere(function($q) {
                        $q->whereNotNull('phone')
                          ->where('phone', '!=', '')
                          ->whereRaw("LENGTH(REGEXP_REPLACE(phone, '[^0-9]', '')) < 10");
                    });
            })
            ->update(['phone' => null]);

        // 2. Limpiar teléfonos duplicados dejando el cliente más reciente o con más actividad
        $duplicatePhones = Client::select('phone')
            ->whereNotNull('phone')
            ->where('phone', '!=', '')
            ->groupBy('phone')
            ->havingRaw('COUNT(*) > 1')
            ->pluck('phone');

        $duplicateCleanedCount = 0;

        foreach ($duplicatePhones as $phone) {
            // Obtener el ID del cliente más reciente o con id más alto que conserve el número
            $keepClientId = Client::where('phone', $phone)
                ->orderByDesc('id')
                ->value('id');

            if ($keepClientId) {
                $affected = Client::where('phone', $phone)
                    ->where('id', '!=', $keepClientId)
                    ->update(['phone' => null]);

                $duplicateCleanedCount += $affected;
            }
        }

        return $invalidCount + $duplicateCleanedCount;
    }

    public function pending(array $filters, int $perPage = 10): LengthAwarePaginator
    {
        $consulta = $this->builerPaginate($filters);
        if (!isset($filters['status'])) {
            $consulta->where('status', 1);
        }
        return $consulta->paginate($perPage);
    }

    public function exportExcel(array $filtros): \App\Exports\ClientsExport
    {
        $query = $this->builerPaginate($filtros);
        return new \App\Exports\ClientsExport($query);
    }

    public function updateCompany(int $client_id, int $company_id, bool $status): ?Model
    {
        if ($status) {
            return $this->assignCompany($client_id, $company_id);
        } else {
            return $this->removerAssignCompany($client_id);
        }
    }
}
