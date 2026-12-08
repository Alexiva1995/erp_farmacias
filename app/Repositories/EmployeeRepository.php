<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Models\Employee;
use App\Models\EmployeeHealthConsumption;
use App\Models\EmployeePaymentCalculation;
use App\Models\ExchangeRate;
use App\Models\Order;
use App\Models\Payslip;
use App\Models\PayslipDetails;
use App\Models\Client;
use App\Models\Role;
use App\Models\SalaryConcept;
use App\Models\User;
use App\Models\UsersSalaryDetails;
use Exception;
use Illuminate\Http\UploadedFile;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;
use App\Contracts\Employee as EmployeeContract;

class EmployeeRepository implements EmployeeContract
{
  public function list(array $data): LengthAwarePaginator
  {
    $search = $data['search'] ?? '';
    $perPage = (int) ($data['perPage'] ?? 10);
    $active = filter_var($data['active'] ?? true, FILTER_VALIDATE_BOOLEAN);

    $userRelation = \Illuminate\Support\Facades\Schema::hasColumn('users', 'require_2fa')
      ? 'user:id,email,role_id,require_2fa'
      : 'user:id,email,role_id';

    return Employee::query()
      ->select([
        'employees.id',
        'employees.name',
        'employees.last_name',
        'employees.identification',
        'employees.is_active',
        'employees.photo',
        'employees.user_id',
        'employees.total_package_usd',
        'employees.saldo_deuda',
        'employees.created_at',
      ])
      ->with([
        $userRelation,
        'user.role:id,name',
        'resignation:id,employee_id,start_date,effective_date,request_date',
      ])
      ->leftJoin('users', 'users.id', '=', 'employees.user_id')
      ->when(!empty($search), function ($query) use ($search) {
        $query->where(function ($q) use ($search) {
          $q->where('employees.name', 'like', "%$search%")
            ->orWhere('employees.last_name', 'like', "%$search%")
            ->orWhere('users.email', 'like', "%$search%")
            ->orWhere('employees.identification', 'like', "%$search%");
        });
      })
      ->when(auth()->user()?->role_id === 3, function ($query) {
        $query->where('employees.user_id', auth()->id());
      })
      ->where('employees.is_active', '=', $active)
      ->paginate($perPage);
  }

  public function store(array $data): bool
  {
    $username = $data['name'] . " " . $data["last_name"];
    $role = $data['role'];
    $email = $data['email'];
    $password = $data['password'];
    $role_id = Role::find($role)->id;

    $userPayload = [
      'username' => $username,
      'role_id' => $role_id,
      "email" => $email,
      'is_active' => true,
      'password_hash' => Hash::make($password),
    ];

    if (\Illuminate\Support\Facades\Schema::hasColumn('users', 'require_2fa')) {
      $userPayload['require_2fa'] = array_key_exists('require_2fa', $data)
        ? filter_var($data['require_2fa'], FILTER_VALIDATE_BOOLEAN)
        : true;
    }

    $user = User::create($userPayload);

    $concept = SalaryConcept::create([
      'name' => 'Bono de Alimentación',
      'type' => 'salary',
      'frequency' => 'monthly'
    ]);

    $user->salaries()->create([
      'amount' => 40,
      'salary_concept_id' => $concept->id
    ]);

    unset($role);
    unset($email);
    unset($password);

    unset($data['require_2fa']);
    $data = array_merge($data, ['is_active' => true]);
    $user->employee()->create($data);

    return !empty($user);
  }

  public function fire(Employee $employee): bool
  {
    $employee->update(['is_active' => false]);

    return true;
  }

  public function update(Employee $employee, array $data): bool
  {
    $name = $data['name'] ?? $employee->name;
    $lastName = $data['last_name'] ?? $employee->last_name;
    $username = $name . " " . $lastName;
    
    $role = $data['role'] ?? $employee->user?->role_id;
    $email = $data['email'] ?? $employee->user?->email;
    
    $role_id = $role ? (Role::find($role)?->id ?? $employee->user?->role_id) : $employee->user?->role_id;
    
    $userData = [
      'username' => $username,
      'role_id' => $role_id,
      "email" => $email,
    ];

    if (!empty($data['password'])) {
      $userData['password_hash'] = Hash::make($data['password']);
    }

    if (
      array_key_exists('require_2fa', $data)
      && \Illuminate\Support\Facades\Schema::hasColumn('users', 'require_2fa')
    ) {
      $userData['require_2fa'] = filter_var($data['require_2fa'], FILTER_VALIDATE_BOOLEAN);
    }

    $employee->user()->update($userData);

    unset($data['password'], $data['role'], $data['require_2fa']);

    if (isset($data['created_at']) && auth()->user()->role_id === 1) {
      $employee->created_at = $data['created_at'];
    }

    $employee->fill($data);
    $employee->save();

    return !empty($employee->user);
  }

  public function profile(Employee $employee): Employee|null
  {
    $userRelation = \Illuminate\Support\Facades\Schema::hasColumn('users', 'require_2fa')
      ? 'user:id,username,email,role_id,require_2fa'
      : 'user:id,username,email,role_id';

    return $employee->load([
      $userRelation,
      'user.role:id,name',
      'resignation:id,employee_id,start_date,effective_date,request_date',
    ]);
  }

  public function storeVoucher(Employee $employee, array $data): bool
  {
    $salary_concept = SalaryConcept::create($data);
    $rre = $employee->user->salaries()->create([
      ...$data,
      'salary_concept_id' => $salary_concept->id
    ]);

    return true;
  }

  public function getVouchers(Employee $employee): LengthAwarePaginator
  {
    $results = $employee->user->salaries()->with('concept')->paginate(10);
    return $results;
  }

  public function deleteVoucher(UsersSalaryDetails $voucher): bool
  {
    $voucher->delete();
    $voucher->concept->delete();
    return true;
  }

  public function deleteEmployee(Employee $employee): bool
  {
    // Si el empleado está soft deleted, restaurarlo primero
    if ($employee->trashed()) {
      $employee->restore();
    }
    
    $employee->is_active = false;
    $employee->save();
    return true;
  }

  public function storeDocuments(Employee $employee, array $data): bool
  {
    $toUpdate = [];

    foreach (['photo', 'ci_file', 'rif', 'residence_letter', 'cv'] as $key) {
      if (array_key_exists($key, $data)) {
        $toUpdate[$key] = $this->handleDocument(
          $data[$key],
          $employee[$key],
          "employees/$key"
        );
      }
    }

    if ($toUpdate) {
      $employee->update($toUpdate);
    }

    return true;
  }

  private function handleDocument(
    ?UploadedFile $file,
    ?string $currentPath,
    string $folder,
    string $disk = 'public'
  ): ?string {
    if (!$file) {
      return $currentPath;
    }

    if ($currentPath) {
      Storage::disk($disk)->delete($currentPath);
    }

    $extension = $file->getClientOriginalExtension() ?: $file->guessExtension();
    $filename = time() . '_' . uniqid() . ($extension ? '.' . $extension : '');

    return $file->storeAs($folder, $filename, $disk);
  }

  public function downloadDocument(Employee $employee, string $file): Exception|StreamedResponse
  {
    $validFiles = ['ci_file', 'rif', 'residence_letter', 'cv'];
    if (!in_array($file, $validFiles)) {
      throw new Exception('Documento inválido');
    }

    $path = $employee->$file;
    if (empty($path)) {
      throw new Exception('El archivo no existe');
    }

    if (!Storage::disk('public')->exists($path)) {
      throw new Exception('File not found');
    }

    return Storage::disk('public')->download($path, null, [
      'Content-Type' => 'application/pdf'
    ]);
  }

  public function reset2FA(Employee $employee): bool
  {
    $employee->user->update(['token_login' => null]);
    return true;
  }

  private const SALARIO_BASE = 40.00;
  private const BONO_ALIMENTACION = 40.00;

  /**
   * Deuda anterior para un mes dado: nuevo_saldo_deuda del mes anterior, o saldo actual del empleado si no hay registro previo.
   */
  private function getSaldoDeudaAnteriorParaMes(Employee $employee, int $year, int $month): float
  {
    $prevMonth = $month - 1;
    $prevYear = $year;
    if ($prevMonth < 1) {
      $prevMonth = 12;
      $prevYear = $year - 1;
    }
    $prev = EmployeePaymentCalculation::where('employee_id', $employee->id)
      ->where('year', $prevYear)
      ->where('month', $prevMonth)
      ->first();
    return $prev ? (float) $prev->nuevo_saldo_deuda : (float) ($employee->saldo_deuda ?? 0);
  }

  /**
   * Obtener datos para la vista de pagos: empleado, historial y opcionalmente distribución (conceptos) del mes.
   */
  public function getPayments(Employee $employee, array $data): array
  {
    $employee->refresh();
    
    // Si la columna 'fortnight' no existe en la BD, la quitamos del order by.
    // Usamos el id de mayor a menor como forma alternativa de ordenamiento secundario
    $history = EmployeePaymentCalculation::where('employee_id', $employee->id)
      ->orderByDesc('year')
      ->orderByDesc('month')
      ->orderByDesc('id')
      ->limit(24)
      ->get();

    // Si no hay cálculos individuales, consultar historial de nóminas procesadas (payslips / payslip_details)
    $mappedHistory = $history->map(fn (EmployeePaymentCalculation $row) => [
      'id' => $row->id,
      'year' => $row->year,
      'month' => $row->month,
      'fortnight' => $row->fortnight,
      'fecha' => sprintf('%04d-%02d-%02d', $row->year, $row->month, $row->fortnight == 1 ? 15 : 30),
      'salario_base' => $row->salario_base,
      'bono_alimentacion' => $row->bono_alimentacion,
      'beneficio_salud' => $row->beneficio_salud ?? $row->consumo_total_a_descontar,
      'consumo_farmacia_actual' => $row->consumo_farmacia_actual,
      'saldo_deuda_anterior' => $row->saldo_deuda_anterior,
      'incentivo_metas' => $row->incentivo_metas,
      'total_pagado_usd' => $row->total_pagado_usd,
      'total_pagado_ves' => $row->total_pagado_ves,
      'exchange_rate_ves' => $row->exchange_rate_ves,
      'created_at' => $row->created_at?->toIso8601String(),
    ])->values()->all();

    if (empty($mappedHistory) && $employee->user_id) {
      $mappedHistory = $this->getPayslipHistoryForUser((int) $employee->user_id);
    }

    $result = [
      'employee' => [
        'id' => $employee->id,
        'total_package_usd' => $employee->total_package_usd,
        'saldo_deuda' => $employee->saldo_deuda ?? 0,
      ],
      'history' => $mappedHistory,
    ];

    $packageOverride = isset($data['total_package_usd']) ? (float) $data['total_package_usd'] : null;
    $totalPackageUsd = $packageOverride ?? (float) ($employee->total_package_usd ?? 0);
    $salarioBase = $this->getEmployeeSalarioBase($employee);
    $bonoAlimentacion = self::BONO_ALIMENTACION;
    
    // Obtener consumo del mes actual para visualización
    $consumoSaludReintegro = $this->getTotalConsumoFarmacia($employee, (int) now()->month, (int) now()->year);

    // Para la vista global, calculamos la capacidad mensual tras fijos y salud
    // No puede exceder el sobrante del paquete
    $maximoParaVariable = max(0, $totalPackageUsd - $salarioBase - $bonoAlimentacion);
    $saludLimitado = min($consumoSaludReintegro, $maximoParaVariable);
    $disponibleParaOtros = max(0, $maximoParaVariable - $saludLimitado);

    $result['distribution'] = [
      'month' => (int) now()->month,
      'year' => (int) now()->year,
      'total_package_usd' => $totalPackageUsd,
      'concepts' => [
        ['name' => 'Salario Básico Mensual', 'amount' => $salarioBase, 'fixed' => true],
        ['name' => 'Bono de Alimentación', 'amount' => $bonoAlimentacion, 'fixed' => true],
        ['name' => 'Asistencia Social de Salud (Art. 105 LOTTT)', 'amount' => $saludLimitado, 'fixed' => false], // Visualización mes actual
        ['name' => 'Bono Extraordinario de Rendimiento', 'amount' => $disponibleParaOtros, 'fixed' => false],
      ],
      'total_a_cobrar' => $totalPackageUsd,
    ];

    return $result;
  }

  private function getEmployeeSalarioBase(Employee $employee): float
  {
      $concept = SalaryConcept::where('name', 'Salario Básico Mensual')->first();
      if (!$concept || !$employee->user) return 40.00;

      $detail = $employee->user->salaries()->where('salary_concept_id', $concept->id)->first();
      return $detail ? (float) $detail->amount : 40.00;
  }

  /**
   * Calcular el consumo total del empleado en la farmacia como cliente (por cédula).
   * Suma todas las órdenes completadas del empleado como cliente, sin filtro de mes.
   */
  private function getTotalConsumoFarmacia(Employee $employee, int $month, int $year): float
  {
    $identification = $employee->identification;
    $ordersTotal = 0.0;
    
    if ($identification) {
      $client = Client::where('identification', $identification)->first();
      if ($client) {
        $ordersTotal = (float) Order::where('client_id', $client->id)
          ->whereMonth('order_date', $month)
          ->whereYear('order_date', $year)
          ->where(function ($q) {
            $q->where('status', 'Completed')
              ->orWhereNotNull('completed_at');
          })
          ->sum('total_amount_usd');
      }
    }

    // Sumar consumo manual/crédito si existe
    $manualConsumption = (float) \DB::table('employee_health_consumption')
      ->where('employee_id', $employee->id)
      ->where('month', $month)
      ->where('year', $year)
      ->value('amount') ?? 0.0;

    return round($ordersTotal + $manualConsumption, 2);
  }

  /**
   * Registrar o actualizar consumo salud para un mes (para que se traiga automáticamente al procesar nómina).
   */
  public function setHealthConsumption(Employee $employee, int $year, int $month, float $amount): void
  {
    EmployeeHealthConsumption::updateOrCreate(
      [
        'employee_id' => $employee->id,
        'year' => $year,
        'month' => $month,
      ],
      ['amount' => round($amount, 2)]
    );
  }

  /**
   * Ejecutar cálculo de nómina: consumo y deuda se traen automáticamente; se guarda tasa BCV y totales.
   */
  public function runPaymentCalculation(Employee $employee, array $data): array
  {
    $employee->refresh();
    $totalPackageUsd = (float) ($employee->total_package_usd ?? 0);
    if ($totalPackageUsd <= 0) {
      throw new \InvalidArgumentException('El empleado debe tener Paquete total (USD) definido en su perfil.');
    }

    $year = (int) ($data['year'] ?? now()->year);
    $month = (int) ($data['month'] ?? now()->month);
    $fortnight = isset($data['fortnight']) ? (int) $data['fortnight'] : (now()->day <= 15 ? 1 : 2);

    $consumoFarmaciaActual = isset($data['consumo_farmacia_actual'])
      ? (float) $data['consumo_farmacia_actual']
      : $this->getTotalConsumoFarmacia($employee, $month, $year);

    $saldoDeudaAnterior = $this->getSaldoDeudaAnteriorParaMes($employee, $year, $month);
    $salarioBase = $this->getEmployeeSalarioBase($employee);

    $calc = $this->computePaymentCalculation($totalPackageUsd, $consumoFarmaciaActual, $saldoDeudaAnterior, $salarioBase, $fortnight);

    $totalPagadoUsd = round($calc['total_quincena'], 2);
    $bcv = ExchangeRate::where('currency_code', 'BS')->orderByDesc('updated_at')->first();
    $exchangeRateVes = $bcv ? (float) $bcv->rate : null;
    $totalPagadoVes = $exchangeRateVes !== null ? round($totalPagadoUsd * $exchangeRateVes, 2) : 0;

    $record = EmployeePaymentCalculation::create([
      'employee_id' => $employee->id,
      'year' => $year,
      'month' => $month,
      'fortnight' => $fortnight,
      'total_package_usd' => $totalPackageUsd,
      'salario_base' => $calc['salario_base'],
      'bono_alimentacion' => $calc['bono_alimentacion'],
      'consumo_farmacia_actual' => $consumoFarmaciaActual,
      'saldo_deuda_anterior' => $saldoDeudaAnterior,
      'disponible_para_incentivo' => $calc['disponible_para_incentivo'] ?? 0,
      'consumo_total_a_descontar' => $calc['consumo_total_a_descontar'] ?? 0,
      'beneficio_salud' => $calc['salud_pagado'],
      'incentivo_metas' => $calc['incentivo_metas'],
      'nuevo_saldo_deuda' => $calc['nuevo_saldo_deuda'],
      'deduccion_ivss' => $calc['deduccion_ivss'],
      'deduccion_rpe' => $calc['deduccion_rpe'],
      'deduccion_faov' => $calc['deduccion_faov'],
      'exchange_rate_ves' => $exchangeRateVes,
      'total_pagado_usd' => $totalPagadoUsd,
      'total_pagado_ves' => $totalPagadoVes,
    ]);

    if ($fortnight == 2) {
      $employee->update(['saldo_deuda' => $calc['nuevo_saldo_deuda']]);
    }

    return [
      'calculation' => array_merge($calc, [
        'id' => $record->id,
        'year' => $year,
        'month' => $month,
        'fortnight' => $fortnight,
        'consumo_farmacia_actual' => $consumoFarmaciaActual,
        'exchange_rate_ves' => $exchangeRateVes,
        'total_pagado_usd' => $totalPagadoUsd,
        'total_pagado_ves' => $totalPagadoVes,
      ]),
      'employee' => [
        'id' => $employee->id,
        'saldo_deuda' => $employee->fresh()->saldo_deuda,
      ],
    ];
  }

  private function computePaymentCalculation(float $totalPackageUsd, float $consumoFarmaciaActual, float $saldoDeudaAnterior, float $salarioBase, int $fortnight): array
  {
    $salarioQuincena = round($salarioBase / 2, 2);
    
    // Deducciones legales (solo 1ra quincena)
    $deduccionIvss = round($salarioBase * 0.04, 2);
    $deduccionRpe = round($salarioBase * 0.005, 2);
    $deduccionFaov = round($salarioBase * 0.01, 2);

    $bonoAlimentacion = self::BONO_ALIMENTACION;
    
    // Solo en 2da quincena aplica la regla del excedente del paquete
    $disponibleParaIncentivo = $totalPackageUsd - $salarioBase - $bonoAlimentacion;
    $consumoTotalADescontar = $consumoFarmaciaActual + $saldoDeudaAnterior;

    $saludPagado = 0;
    $incentivoMetas = 0;
    $nuevoSaldoDeuda = $saldoDeudaAnterior; 

    if ($fortnight == 2) {
      $saludPagado = min($consumoTotalADescontar, max(0, $disponibleParaIncentivo));
      $restanteParaIncentivo = $disponibleParaIncentivo - $saludPagado;

      if ($restanteParaIncentivo > 0) {
        $incentivoMetas = $restanteParaIncentivo;
        $nuevoSaldoDeuda = 0.0;
      } else {
        $incentivoMetas = 0.0;
        $nuevoSaldoDeuda = $consumoTotalADescontar - max(0, $disponibleParaIncentivo);
      }
    }

    if ($fortnight == 1) {
      $totalQuincena = $salarioQuincena - $deduccionIvss - $deduccionRpe - $deduccionFaov;
    } else {
      $totalQuincena = $salarioQuincena + $bonoAlimentacion + $saludPagado + $incentivoMetas;
    }

    return [
      'salario_base' => $salarioQuincena,
      'bono_alimentacion' => $fortnight == 2 ? $bonoAlimentacion : 0,
      'disponible_para_incentivo' => $fortnight == 2 ? round($disponibleParaIncentivo, 2) : 0,
      'consumo_total_a_descontar' => $fortnight == 2 ? round($consumoTotalADescontar, 2) : 0,
      'salud_pagado' => round($saludPagado, 2),
      'incentivo_metas' => round($incentivoMetas, 2),
      'nuevo_saldo_deuda' => round($nuevoSaldoDeuda, 2),
      'deduccion_ivss' => $fortnight == 1 ? $deduccionIvss : 0,
      'deduccion_rpe' => $fortnight == 1 ? $deduccionRpe : 0,
      'deduccion_faov' => $fortnight == 1 ? $deduccionFaov : 0,
      'total_quincena' => round($totalQuincena, 2)
    ];
  }

  public function syncSalaryConcepts(Employee $employee, float $totalPackage): void
  {
    if (!$employee->user) return;

    // 1. Salario Básico Mensual (Fixed $40)
    $baseConcept = SalaryConcept::firstOrCreate(
      ['name' => 'Salario Básico Mensual'],
      ['type' => 'salary', 'frequency' => 'monthly']
    );

    $employee->user->salaries()->updateOrCreate(
      ['salary_concept_id' => $baseConcept->id],
      ['amount' => 40.00]
    );

    // 2. Bono de Alimentación (Fixed $40)
    $foodConcept = SalaryConcept::firstOrCreate(
      ['name' => 'Bono de Alimentación'],
      ['type' => 'salary', 'frequency' => 'monthly']
    );
    $employee->user->salaries()->updateOrCreate(
      ['salary_concept_id' => $foodConcept->id],
      ['amount' => 40.00]
    );

    // 3. Asistencia Social de Salud (Variable, 0 por defecto)
    $healthConcept = SalaryConcept::firstOrCreate(
      ['name' => 'Asistencia Social de Salud (Art. 105 LOTTT)'],
      ['type' => 'salary', 'frequency' => 'monthly']
    );
    $employee->user->salaries()->updateOrCreate(
      ['salary_concept_id' => $healthConcept->id],
      ['amount' => 0.00]
    );

    // 4. Bono Extraordinario de Rendimiento (Variable, 0 por defecto)
    $bonusConcept = SalaryConcept::firstOrCreate(
      ['name' => 'Bono Extraordinario de Rendimiento'],
      ['type' => 'salary', 'frequency' => 'monthly']
    );
    $employee->user->salaries()->updateOrCreate(
      ['salary_concept_id' => $bonusConcept->id],
      ['amount' => 0.00]
    );

    // 5. Deducciones Legales (Placeholders con monto 0, el cálculo lo hace la nómina)
    $legals = [
      ['name' => 'IVSS (4%)', 'type' => 'deduction'],
      ['name' => 'RPE - Paro Forzoso (0.5%)', 'type' => 'deduction'],
      ['name' => 'FAOV (1%)', 'type' => 'deduction'],
    ];

    foreach ($legals as $legal) {
      $concept = SalaryConcept::firstOrCreate(
        ['name' => $legal['name']],
        ['type' => $legal['type'], 'frequency' => 'fortnight']
      );
      $employee->user->salaries()->updateOrCreate(
        ['salary_concept_id' => $concept->id],
        ['amount' => 0.00]
      );
    }

    // Limpieza de nombres antiguos y dinámicos obsoletos
    $dynamicNames = [
        'Performance Bonus', 
        'Salario Base',
        'Gratificación Extraordinaria', 
        'Gratificación Extraordinaria por Rendimiento'
    ];
    $dynamicIds = SalaryConcept::whereIn('name', $dynamicNames)->pluck('id');
    if ($dynamicIds->isNotEmpty()) {
      $employee->user->salaries()->whereIn('salary_concept_id', $dynamicIds)->delete();
    }
  }

  public function updatePayrollSettings(Employee $employee, array $data): array
  {
    $employee->update(array_filter($data));
    
    if (isset($data['total_package_usd'])) {
      $this->syncSalaryConcepts($employee, (float) $data['total_package_usd']);
    }

    // El método profile devuelve un modelo Employee
    return $this->profile($employee)?->toArray() ?? [];
  }

  /**
   * Obtiene el historial agregado desde payslips y payslip_details para un user_id.
   */
  private function getPayslipHistoryForUser(int $userId): array
  {
    $payslipDetails = PayslipDetails::whereHas('salary', function ($q) use ($userId) {
      $q->where('user_id', $userId);
    })
      ->with(['payslip', 'salary.concept'])
      ->get();

    if ($payslipDetails->isEmpty()) {
      return [];
    }

    $grouped = $payslipDetails->groupBy('payslip_id');

    $history = [];
    foreach ($grouped as $payslipId => $details) {
      $payslip = $details->first()?->payslip;
      if (!$payslip || !$payslip->payslip_date) {
        continue;
      }

      $date = \Carbon\Carbon::parse($payslip->payslip_date);
      $totalUsd = (float) $details->sum('amount');
      $rate = (float) ($payslip->exchange_rate ?? 0);
      $totalVes = $rate > 0 ? round($totalUsd * $rate, 2) : 0.00;

      $salarioBase = 0.00;
      $bonoAlim = 0.00;
      $salud = 0.00;
      $incentivos = 0.00;

      foreach ($details as $d) {
        $conceptName = strtolower($d->salary?->concept?->name ?? '');
        $amt = (float) $d->amount;
        if (str_contains($conceptName, 'básico') || str_contains($conceptName, 'base')) {
          $salarioBase += $amt;
        } elseif (str_contains($conceptName, 'alimentaci') || str_contains($conceptName, 'cesta')) {
          $bonoAlim += $amt;
        } elseif (str_contains($conceptName, 'salud') || str_contains($conceptName, 'médic')) {
          $salud += $amt;
        } else {
          $incentivos += $amt;
        }
      }

      $history[] = [
        'id' => (int) $payslipId,
        'year' => (int) $date->year,
        'month' => (int) $date->month,
        'fortnight' => $date->day <= 15 ? 1 : 2,
        'fecha' => $date->format('Y-m-d'),
        'salario_base' => $salarioBase,
        'bono_alimentacion' => $bonoAlim,
        'beneficio_salud' => $salud,
        'consumo_farmacia_actual' => 0.00,
        'saldo_deuda_anterior' => 0.00,
        'incentivo_metas' => $incentivos,
        'total_pagado_usd' => $totalUsd,
        'total_pagado_ves' => $totalVes,
        'exchange_rate_ves' => $rate,
        'created_at' => $payslip->created_at?->toIso8601String(),
      ];
    }

    // Ordenar descendente por fecha
    usort($history, fn ($a, $b) => strcmp($b['fecha'], $a['fecha']));

    return array_slice($history, 0, 24);
  }
}


