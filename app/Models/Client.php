<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes; // De la rama 5.0-CRM
use Illuminate\Database\Eloquent\Factories\HasFactory; // De la rama develop

class Client extends Model
{
    // Constantes para los tipos de identificación
    const IDENTIFICATION_TYPE_VENEZOLANO = "V-";
    const IDENTIFICATION_TYPE_GOBIERNO = "G-";
    const IDENTIFICATION_TYPE_EXTRANJERO = "E-";
    const IDENTIFICATION_TYPE_JURIDICO = "J-";
    const IDENTIFICATION_TYPE_PASAPORTE = "P-";

    // Constantes para los tipos de cliente
    const CLIENT_TYPE_NUEVO = 'Nuevo';
    const CLIENT_TYPE_OCASIONAL = 'Ocasional';
    const CLIENT_TYPE_FRECUENTE = 'Frecuente';
    const CLIENT_TYPE_VIP = 'VIP';
    const CLIENT_TYPE_EN_RIESGO = 'En Riesgo';
    const CLIENT_TYPE_INACTIVO = 'Inactivo';

    const CLIENT_TYPES = [
        self::CLIENT_TYPE_NUEVO,
        self::CLIENT_TYPE_OCASIONAL,
        self::CLIENT_TYPE_FRECUENTE,
        self::CLIENT_TYPE_VIP,
        self::CLIENT_TYPE_EN_RIESGO,
        self::CLIENT_TYPE_INACTIVO,
    ];

    use SoftDeletes; // De la rama 5.0-CRM
    use HasFactory; // De la rama develop

    protected $fillable = [
        'identification',
        'identification_type',
        'name',
        'last_name',
        'email',
        'phone',
        'address',
        'birthdate', // De la rama 5.0-CRM
        'company_id', // De la rama 5.0-CRM
        'user_id', // Usuario creador
        'updated_by', // Usuario que actualizó
        'balance',
        'is_spe',
        'status',
        'client_type',
        'cne_verified_at',
        'sales_rep_id',
        'telemarketing_user_id',
        'collector_user_id',
        'credit_limit_usd',
        'default_credit_days',
        'max_monthly_purchase_limit_usd',
        'max_order_units_limit',
        'block_on_overdue',
        'early_payment_discount_pct',
        'commercial_discount_pct',
        'sicm_code',
        'sacs_permit_number',
        'sacs_permit_expires_at',
        'regent_pharmacist_name',
        'regent_pharmacist_ci',
        'regent_mpps_code',
        'can_buy_psychotropics',
        'delivery_route_id',
        'linked_tenant_id',
    ];

    // Casts para los campos de fecha de la rama 5.0-CRM
    protected $casts = [
        'created_at' => 'datetime',
        'updated_at' => 'datetime',
        'cne_verified_at' => 'datetime',
        'sacs_permit_expires_at' => 'date',
        'can_buy_psychotropics' => 'boolean',
        'block_on_overdue' => 'boolean',
        'credit_limit_usd' => 'decimal:2',
        'default_credit_days' => 'integer',
        'max_monthly_purchase_limit_usd' => 'decimal:2',
        'max_order_units_limit' => 'integer',
        'early_payment_discount_pct' => 'decimal:2',
        'commercial_discount_pct' => 'decimal:2',
    ];

    /**
     * Relación con el usuario creador
     */
    public function salesRep()
    {
        return $this->belongsTo(User::class, 'sales_rep_id');
    }

    public function telemarketingUser()
    {
        return $this->belongsTo(User::class, 'telemarketing_user_id');
    }

    public function collectorUser()
    {
        return $this->belongsTo(User::class, 'collector_user_id');
    }

    public function deliveryRoute()
    {
        return $this->belongsTo(DeliveryRoute::class, 'delivery_route_id');
    }

    public function user()
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    /**
     * Relación con el usuario que actualizó
     */
    public function updater()
    {
        return $this->belongsTo(User::class, 'updated_by');
    }

    /**
     * Relación con el modelo Company (de la rama 5.0-CRM)
     * Un cliente pertenece a una compañía.
     */
    public function company()
    {
        return $this->belongsTo(Company::class);
    }

    /**
     * Accesorio para el nombre completo (de la rama 5.0-CRM)
     * Combina el nombre y el apellido en un solo atributo.
     */
    public function getFullNameAttribute()
    {
        return "{$this->name} {$this->last_name}";
    }

    /**
     * Relación con el modelo Order (de la rama develop)
     * Un cliente puede tener muchas órdenes.
     */
    public function orders()
    {
        return $this->hasMany(Order::class);
    }

    /**
     * Relación con el modelo Credit (de la rama develop)
     * Un cliente puede tener muchos créditos.
     */
    public function credits()
    {
        return $this->hasMany(Credit::class);
    }

    public function pendingCredits()
    {
        return $this->hasMany(Credit::class)->where('status', 'Active');
    }
}
