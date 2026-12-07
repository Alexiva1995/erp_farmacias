<?php

declare(strict_types=1);

namespace App\Services;

use App\Contracts\PurchaseOrder;
use App\Models\AutoOrder;
use App\Repositories\AutoOrderDetailsRepository;
use App\Repositories\AutoOrdersRepository;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Illuminate\Database\Eloquent\Builder;

class PurchaseOrderServices implements PurchaseOrder
{
  public function __construct(
    protected AutoOrdersRepository $autoOrdersRepository,
    protected AutoOrderDetailsRepository $autoOrderDetailsRepository,
    protected \App\Contracts\Suppliers\DronenaEdiServiceInterface $dronenaEdiService,
    protected \App\Contracts\Suppliers\DronenaApiServiceInterface $dronenaApiService,
    protected \App\Contracts\Suppliers\VitalclinicFtpServiceInterface $vitalclinicFtpService,
    protected \App\Contracts\Suppliers\DrocercaFtpServiceInterface $drocercaFtpService,
    protected \App\Contracts\Suppliers\MarfartaPcCorreoServiceInterface $marfartaPcCorreoService,
    protected \App\Contracts\Suppliers\CristmedicalsApiServiceInterface $cristmedicalsApiService,
    protected \App\Contracts\Suppliers\DromegaFtpServiceInterface $dromegaFtpService,
    protected \App\Contracts\Suppliers\ContinentalFtpServiceInterface $continentalFtpService,
  ) {
  }

  public function baseQuery(): Builder
  {
    return $this->autoOrdersRepository->baseQuery();
  }

  public function applyFilters(Builder $query, array $filters = []): mixed
  {
    return $this->autoOrdersRepository->applyFilters($query, $filters);
  }

  public function getAll(array $data): LengthAwarePaginator
  {
    return $this->autoOrdersRepository->getAll($data);
  }

  public function getHistory(array $data): mixed
  {
    $data["itemsPerPage"] ??= 10;

    return $this->autoOrdersRepository->getHistory($data);
  }

  public function delete(AutoOrder $autoOrder): bool
  {
    return $this->autoOrdersRepository->delete($autoOrder);
  }

  public function update(AutoOrder $autoOrder, array $data): array
  {
    return $this->autoOrdersRepository->update($autoOrder, $data);
  }

  public function getExportableData(AutoOrder $autoOrder): Collection
  {
    return $this->autoOrdersRepository->getExportableData($autoOrder);
  }

  public function getStats(array $data): array
  {
    return $this->autoOrdersRepository->getStats($data);
  }

  public function confirmSent(AutoOrder $autoOrder, bool $force = false): bool
  {
    $supplier = $autoOrder->supplier ?: \App\Models\Supplier::find($autoOrder->supplier_id);

    // Validación de pedido mínimo configurado para el proveedor
    if ($supplier && !empty($supplier->min_order_amount) && (float)$supplier->min_order_amount > 0) {
      $totalAmount = (float)($autoOrder->total_amount ?? 0);
      $minOrderAmount = (float)$supplier->min_order_amount;
      if ($totalAmount < $minOrderAmount) {
        throw new \Exception("El monto total del pedido (" . number_format($totalAmount, 2) . ") no alcanza el pedido mínimo configurado para este proveedor (" . number_format($minOrderAmount, 2) . ").");
      }
    }
    
    // Si no es confirmación manual forzada, intentar transmisión automatizada
    if (!$force) {
      // Identificar proveedor automatizado (Dronena, Vitalclinic, Drocerca, Mafarta, Cristmedicals, Dromega, Continental)
      $isDronena = false;
    $isVitalclinic = false;
    $isDrocerca = false;
    $isMafarta = false;
    $isCristmedicals = false;
    $isDromega = false;
    $isContinental = false;

    if ($supplier) {
      $supplierName = strtoupper($supplier->name);
      if (str_contains($supplierName, 'NENA') || str_contains($supplierName, 'DRONENA')) {
        $isDronena = true;
      } else {
        $hasDronenaFtp = $supplier->connections()->where('host', 'LIKE', '%dronena%')->exists();
        if ($hasDronenaFtp) {
          $isDronena = true;
        }
      }

      if (str_contains($supplierName, 'VITALCLINIC') || str_contains($supplierName, 'VITAL CLINIC')) {
        $isVitalclinic = true;
      } else {
        $hasVitalclinicFtp = $supplier->connections()->where(function ($query) {
          $query->where('host', 'LIKE', '%vitalclinic%')
            ->orWhere('username', 'LIKE', '%vitalclinic%');
        })->exists();
        if ($hasVitalclinicFtp) {
          $isVitalclinic = true;
        }
      }

      if (str_contains($supplierName, 'DROCERCA') || str_contains($supplierName, 'CERCA')) {
        $isDrocerca = true;
      } else {
        $hasDrocercaFtp = $supplier->connections()->where(function ($query) {
          $query->where('host', 'LIKE', '%drocerca%')
            ->orWhere('username', 'LIKE', '%drocerca%')
            ->orWhere('type', 'drocerca_bot');
        })->exists();
        if ($hasDrocercaFtp) {
          $isDrocerca = true;
        }
      }

      if (str_contains($supplierName, 'MAFARTA') || str_contains($supplierName, 'COBECA') || (int)$supplier->id === 23 || (int)$supplier->id === 1011) {
        $isMafarta = true;
      }

      if (str_contains($supplierName, 'CRIST') || str_contains($supplierName, 'CRISTALMEDICALS') || (int)$supplier->id === 1002) {
        $isCristmedicals = true;
      } else {
        $hasCristmedicalsApi = $supplier->connections()->where('host', 'LIKE', '%cristmedicals%')->exists();
        if ($hasCristmedicalsApi) {
          $isCristmedicals = true;
        }
      }

      if (str_contains($supplierName, 'DROMEGA') || str_contains($supplierName, 'MEGA') || in_array((int)$supplier->id, [9, 15, 38, 1005])) {
        $isDromega = true;
      } else {
        $hasDromegaFtp = $supplier->connections()->where(function ($query) {
          $query->where('host', 'LIKE', '%dromega%')
            ->orWhere('username', 'LIKE', '%dromega%');
        })->exists();
        if ($hasDromegaFtp) {
          $isDromega = true;
        }
      }

      if (str_contains($supplierName, 'CONTIN') || (int)$supplier->id === 1032) {
        $isContinental = true;
      } else {
        $hasContinentalFtp = $supplier->connections()->where(function ($query) {
          $query->where('host', 'LIKE', '%186.167.68.54%')
            ->orWhere('host', 'LIKE', '%contin%')
            ->orWhere('username', 'LIKE', '%contin%');
        })->exists();
        if ($hasContinentalFtp) {
          $isContinental = true;
        }
      }
    }

    if ($isDronena) {
      // Usar API REST de Droguería Nena solo si existe una conexión API/HTTP configurada; de lo contrario mantener FTP/EDI intacto
      $hasDronenaApi = $supplier?->connections()
        ->whereIn('type', ['api', 'http'])
        ->whereNotNull('username')
        ->where('username', '!=', '')
        ->whereNotNull('password')
        ->where('password', '!=', '')
        ->exists() ?? false;

      if ($hasDronenaApi) {
        try {
          $this->dronenaApiService->sendOrderApi($autoOrder);
        } catch (\Throwable $e) {
          \Illuminate\Support\Facades\Log::error("[DRONENA API] Error transmitiendo pedido automático #{$autoOrder->id}: " . $e->getMessage());
          throw new \Exception("Error al transmitir el pedido a Droguería Nena por API: " . $e->getMessage());
        }
      } else {
        try {
          $this->dronenaEdiService->sendOrderFtp($autoOrder);
        } catch (\Throwable $e) {
          \Illuminate\Support\Facades\Log::error("[DRONENA EDI] Error transmitiendo pedido automático #{$autoOrder->id}: " . $e->getMessage());
          throw new \Exception("Error al transmitir el pedido a Droguería Nena por FTP: " . $e->getMessage());
        }
      }
    }

    if ($isVitalclinic) {
      try {
        $this->vitalclinicFtpService->sendOrderFtp($autoOrder);
      } catch (\Throwable $e) {
        \Illuminate\Support\Facades\Log::error("[VITALCLINIC FTP] Error transmitiendo pedido automático #{$autoOrder->id}: " . $e->getMessage());
        throw new \Exception("Error al transmitir el pedido a Droguería Vitalclinic por FTP: " . $e->getMessage());
      }
    }

    if ($isDrocerca) {
      try {
        $this->drocercaFtpService->sendOrderFtp($autoOrder);
      } catch (\Throwable $e) {
        \Illuminate\Support\Facades\Log::error("[DROCERCA FTP] Error transmitiendo pedido automático #{$autoOrder->id}: " . $e->getMessage());
        throw new \Exception("Error al transmitir el pedido a Drocerca por FTP: " . $e->getMessage());
      }
    }

    if ($isMafarta) {
      try {
        $this->marfartaPcCorreoService->sendOrderApi($autoOrder);
      } catch (\Throwable $e) {
        \Illuminate\Support\Facades\Log::error("[MAFARTA API] Error transmitiendo pedido automático #{$autoOrder->id}: " . $e->getMessage());
        throw new \Exception("Error al transmitir el pedido a Droguerías Cobeca / Mafarta por API: " . $e->getMessage());
      }
    }

    if ($isCristmedicals) {
      try {
        $this->cristmedicalsApiService->sendOrderApi($autoOrder);
      } catch (\Throwable $e) {
        \Illuminate\Support\Facades\Log::error("[CRISTMEDICALS API] Error transmitiendo pedido automático #{$autoOrder->id}: " . $e->getMessage());
        throw new \Exception("Error al transmitir el pedido a Cristmedicals por API: " . $e->getMessage());
      }
    }

    if ($isDromega) {
      try {
        $this->dromegaFtpService->sendOrderFtp($autoOrder);
      } catch (\Throwable $e) {
        \Illuminate\Support\Facades\Log::error("[DROMEGA FTP] Error transmitiendo pedido automático #{$autoOrder->id}: " . $e->getMessage());
        throw new \Exception("Error al transmitir el pedido a Dromega por FTP: " . $e->getMessage());
      }
    }

    if ($isContinental) {
      try {
        $this->continentalFtpService->sendOrderFtp($autoOrder);
      } catch (\Throwable $e) {
        \Illuminate\Support\Facades\Log::error("[CONTINENTAL FTP] Error transmitiendo pedido automático #{$autoOrder->id}: " . $e->getMessage());
        throw new \Exception("Error al transmitir el pedido a Droguería Intercontinental por FTP: " . $e->getMessage());
      }
    }
    }

    return $this->autoOrdersRepository->confirmSent($autoOrder);
  }

  public function finish(AutoOrder $autoOrder): bool
  {
    return $this->autoOrdersRepository->finish($autoOrder);
  }

  /**
   * Finaliza masivamente todas las órdenes que coinciden con el estado (Pendiente/Enviada) y filtros activos.
   */
  public function finishAll(array $filters = []): int
  {
    $statusValue = isset($filters['status']) ? (int) $filters['status'] : \App\Enums\AutoOrderStatus::SENT->value;

    $query = AutoOrder::query()->where('status', $statusValue);

    if (!empty($filters['selectedSupplier'])) {
      $query->where('supplier_id', (int) $filters['selectedSupplier']);
    }

    if (!empty($filters['start_date'])) {
      $query->whereDate('order_date', '>=', $filters['start_date']);
    }

    if (!empty($filters['end_date'])) {
      $query->whereDate('order_date', '<=', $filters['end_date']);
    }

    if (!empty($filters['search'])) {
      $search = trim((string) $filters['search']);
      $query->where(function ($q) use ($search) {
        $q->where('id', 'LIKE', "%{$search}%")
          ->orWhereHas('supplier', fn ($sq) => $sq->where('name', 'LIKE', "%{$search}%"));
      });
    }

    $orders = $query->get();
    $finishedCount = 0;

    foreach ($orders as $order) {
      if ($this->autoOrdersRepository->finish($order)) {
        $finishedCount++;
      }
    }

    return $finishedCount;
  }

  public function rejectPendingDetails(AutoOrder $autoOrder): void
  {
    $this->autoOrdersRepository->rejectPendingDetails($autoOrder);
  }

  public function revertToSent(AutoOrder $autoOrder): bool
  {
    return $this->autoOrdersRepository->revertToSent($autoOrder);
  }
}
