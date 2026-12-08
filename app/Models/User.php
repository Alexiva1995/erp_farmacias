<?php

namespace App\Models;

// use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\HasApiTokens;

class User extends Authenticatable
{
    /** @use HasFactory<\Database\Factories\UserFactory> */
    use HasApiTokens, HasFactory, Notifiable;

    /**
     * Evita que el modelo User consulte la BD maestra cuando SwitchToMasterCatalogConnection cambia la conexión por defecto.
     */
    public function getConnectionName(): ?string
    {
        $conn = parent::getConnectionName();
        if ($conn === null && DB::getDefaultConnection() === 'master_catalog' && app()->bound('master_catalog.auth_connection')) {
            return (string) app('master_catalog.auth_connection');
        }

        return $conn;
    }

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'username',
        'role_id',
        'email',
        'password_hash',
        'is_active',
        'token_login',
        'require_2fa',
        'remember_token',
        'ui_preferences',
        'is_corporate_admin',
        'allowed_branch_ids',
    ];

    /**
     * The attributes that should be hidden for serialization.
     *
     * @var list<string>
     */
    protected $hidden = [
        'password_hash'
    ];

    /**
     * Accesor para name basado en username (evita errores cuando se consulta ->name)
     */
    public function getNameAttribute(): ?string
    {
        return $this->attributes['username'] ?? null;
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'password_hash'  => 'hashed',
            'require_2fa'    => 'boolean',
            'ui_preferences' => 'array',
            'is_corporate_admin' => 'boolean',
            'allowed_branch_ids' => 'array',
        ];
    }

    /**
     * Get the password for authentication.
     * Sanctum necesita este método para validar la sesión cuando el campo se llama diferente a "password"
     *
     * @return string
     */
    public function getAuthPassword()
    {
        return $this->password_hash;
    }

    public function cashClosings()
    {
        return $this->hasMany(CashClosing::class, 'seller_id');
    }

    public function ordersSold()
    {
        return $this->hasMany(Order::class, 'seller_id');
    }

    public function expenses()
    {
        return $this->hasMany(Expense::class);
    }

    public function fiscalHistories()
    {
        return $this->hasMany(FiscalHistory::class);
    }

    public function quotations()
    {
        return $this->hasMany(Quotation::class, 'created_by');
    }

    public function reviewedCounts() // supervisor_id
    {
        return $this->hasMany(ProductCount::class, 'supervisor_id');
    }

    public function payrolls()
    {
        return $this->hasMany(Payroll::class);
    }

    public function payrollDetails()
    {
        return $this->hasMany(PayrollDetail::class);
    }

    public function invoicePayments()
    {
        return $this->hasMany(InvoicePayment::class, 'payment_by');
    }

    public function uploadedInvoices()
    {
        return $this->hasMany(Invoice::class, 'uploaded_by');
    }

    public function registeredInvoices()
    {
        return $this->hasMany(Invoice::class, 'registered_by');
    }

    public function orderedInvoices()
    {
        return $this->hasMany(Invoice::class, 'ordered_by');
    }

    public function inventoryMovements()
    {
        return $this->hasMany(InventoryMovement::class);
    }

    public function psychotropicControls()
    {
        return $this->hasMany(PsychotropicControl::class);
    }

    public function employee()
    {
        return $this->hasOne(Employee::class);
    }

    public function role()
    {
        return $this->belongsTo(Role::class);
    }

    public function salaries()
    {
        return $this->hasMany(UsersSalaryDetails::class);
    }
    public function approvedExecutions()
    {
        return $this->hasMany(CleaningActivityExecution::class, 'approved_by');
    }

    public function config()
    {
        return $this->hasOne(UserConfig::class, 'user_id');
    }
}
