<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ContractTermination extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'return_date' => 'date',
            'deposit_amount' => 'decimal:2',
            'deduction_amount' => 'decimal:2',
            'refund_amount' => 'decimal:2',
            'damage_amount' => 'decimal:2',
            'evidence_files' => 'array',
        ];
    }

    public function contract(): BelongsTo
    {
        return $this->belongsTo(Contract::class);
    }

    public function utilityInvoice(): BelongsTo
    {
        return $this->belongsTo(Invoice::class, 'utility_invoice_id');
    }

    public function damageInvoice(): BelongsTo
    {
        return $this->belongsTo(Invoice::class, 'damage_invoice_id');
    }
}
