<?php

namespace Nit\AgraniHr\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * A payment of a payslip, in part or in full. Payments made together (one "Pay all", or one payslip's payment)
 * share a batch and its posting; undoing one undoes its batch. Write through PayrollService.
 *
 * @property int $id
 * @property int $payroll_id
 * @property int $payroll_item_id
 * @property int $employee_id
 * @property int $branch_id
 * @property string $batch
 * @property string $amount
 * @property Carbon $payment_date
 * @property string $settlement_account
 * @property string|null $reference
 * @property string|null $accounting_reference
 * @property Carbon|null $reversed_at
 */
class PayrollPayment extends Model
{
    protected $table = 'hr_payroll_payments';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'amount' => 'decimal:2',
            'payment_date' => 'date',
            'reversed_at' => 'datetime',
            'payroll_id' => 'integer',
            'payroll_item_id' => 'integer',
            'employee_id' => 'integer',
            'branch_id' => 'integer',
            'paid_by' => 'integer',
        ];
    }

    public function payroll(): BelongsTo
    {
        return $this->belongsTo(Payroll::class, 'payroll_id');
    }

    public function item(): BelongsTo
    {
        return $this->belongsTo(PayrollItem::class, 'payroll_item_id');
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class, 'employee_id');
    }

    /**
     * Payments not undone.
     *
     * @param  Builder<self>  $query
     */
    public function scopeLive(Builder $query): void
    {
        $query->whereNull('reversed_at');
    }
}
