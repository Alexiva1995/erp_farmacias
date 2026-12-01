<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class SupplierConnection extends Model
{
    protected $fillable = [
        "supplier_id",
        "type",
        "host",
        "port",
        "username",
        "client_code",
        "password",
        "path",
        "pasv",
        "has_header",
        "structure",
        "secondary_structure",
        "tertiary_structure",
        "invoice_path",
        "invoice_structure",
        "credit_days_email",
        "credit_days_cod_col",
        "credit_days_col",
        "last_connection",
    ];

    protected $casts = [
        "pasv" => "boolean",
        "has_header" => "boolean",
        "structure" => "array",
        "secondary_structure" => "array",
        "tertiary_structure" => "array",
        "invoice_structure" => "array",
    ];

    public function supplier(): BelongsTo
    {
        return $this->belongsTo(Supplier::class);
    }
}
