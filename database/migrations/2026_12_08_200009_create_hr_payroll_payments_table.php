<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Salaries paid payslip by payslip, in part or in full: each payment of a payslip (a "Pay all" makes one for
 * every payslip still owed, in one posting, its batch), what each payslip has been paid so far, and a payroll
 * that is paid in part ("partly_paid"). Payrolls paid before keep their payment as one batch.
 */
return new class extends Migration
{
    public function up(): void
    {
        $checks = in_array(DB::getDriverName(), ['mysql', 'mariadb'], true);
        if ($checks && self::hasCheck('hr_payrolls', 'hr_payrolls_status_check')) {
            DB::statement('ALTER TABLE hr_payrolls DROP CONSTRAINT hr_payrolls_status_check');
        }
        Schema::table('hr_payrolls', function (Blueprint $table) {
            $table->string('status', 15)->default('draft')->change();
        });

        Schema::table('hr_payroll_items', function (Blueprint $table) {
            $table->decimal('paid_amount', 18, 2)->default(0)->after('net');
        });

        Schema::create('hr_payroll_payments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('payroll_id')->constrained('hr_payrolls')->cascadeOnDelete();
            $table->foreignId('payroll_item_id')->constrained('hr_payroll_items')->cascadeOnDelete();
            $table->foreignId('employee_id')->constrained('hr_employees')->restrictOnDelete();
            $table->unsignedBigInteger('branch_id')->index();
            // The posting step it was paid in ("payment.3"): one batch, one posting.
            $table->string('batch', 30);
            $table->decimal('amount', 18, 2);
            $table->date('payment_date');
            $table->string('settlement_account', 30);
            $table->string('reference', 100)->nullable();
            $table->string('accounting_reference', 100)->nullable();
            $table->unsignedBigInteger('paid_by')->nullable();
            $table->timestamp('reversed_at')->nullable();
            $table->unsignedBigInteger('reversed_by')->nullable();
            $table->string('reversal_reason', 500)->nullable();
            $table->string('reversal_accounting_reference', 100)->nullable();
            $table->timestamps();
            $table->index(['payroll_id', 'batch']);
            $table->index(['employee_id', 'reversed_at']);
        });

        // A payroll paid before: each payslip was paid in full, in the payroll's last payment.
        $paid = DB::table('hr_payrolls')->where('status', 'paid')->get();
        foreach ($paid as $payroll) {
            DB::table('hr_payroll_items')->where('payroll_id', $payroll->id)->update(['paid_amount' => DB::raw('net')]);
            foreach (DB::table('hr_payroll_items')->where('payroll_id', $payroll->id)->where('net', '>', 0)->get() as $item) {
                DB::table('hr_payroll_payments')->insert([
                    'payroll_id' => $payroll->id,
                    'payroll_item_id' => $item->id,
                    'employee_id' => $item->employee_id,
                    'branch_id' => $payroll->branch_id,
                    'batch' => 'payment.'.max(1, (int) $payroll->payment_count),
                    'amount' => $item->net,
                    'payment_date' => $payroll->payment_date ?? now()->toDateString(),
                    'settlement_account' => $payroll->settlement_account ?? '',
                    'reference' => $payroll->payment_reference,
                    'accounting_reference' => $payroll->payment_accounting_reference,
                    'paid_by' => $payroll->paid_by,
                    'created_at' => $payroll->paid_at ?? now(),
                    'updated_at' => $payroll->paid_at ?? now(),
                ]);
            }
        }

        if ($checks) {
            DB::statement("ALTER TABLE hr_payrolls ADD CONSTRAINT hr_payrolls_status_check CHECK (status IN ('draft','approved','partly_paid','paid','reversed'))");
            DB::statement('ALTER TABLE hr_payroll_items ADD CONSTRAINT hr_payroll_items_paid_check CHECK (paid_amount >= 0 AND paid_amount <= net)');
            DB::statement('ALTER TABLE hr_payroll_payments ADD CONSTRAINT hr_payroll_payments_amount_check CHECK (amount > 0)');
        }
    }

    public function down(): void
    {
        $checks = in_array(DB::getDriverName(), ['mysql', 'mariadb'], true);
        if ($checks) {
            foreach (['hr_payrolls' => 'hr_payrolls_status_check', 'hr_payroll_items' => 'hr_payroll_items_paid_check'] as $table => $name) {
                if (self::hasCheck($table, $name)) {
                    DB::statement("ALTER TABLE {$table} DROP CONSTRAINT {$name}");
                }
            }
        }
        // A payroll paid in part goes back to approved: its payments are dropped with the table.
        DB::table('hr_payrolls')->where('status', 'partly_paid')->update(['status' => 'approved']);
        Schema::dropIfExists('hr_payroll_payments');
        Schema::table('hr_payroll_items', function (Blueprint $table) {
            $table->dropColumn('paid_amount');
        });
        Schema::table('hr_payrolls', function (Blueprint $table) {
            $table->string('status', 10)->default('draft')->change();
        });
        if ($checks) {
            DB::statement("ALTER TABLE hr_payrolls ADD CONSTRAINT hr_payrolls_status_check CHECK (status IN ('draft','approved','paid','reversed'))");
        }
    }

    /**
     * Whether a CHECK constraint is there: MySQL before 8.0.16 reads CHECK and drops it, so an older
     * server never kept the one the payroll tables were made with.
     */
    private static function hasCheck(string $table, string $name): bool
    {
        return DB::table('information_schema.TABLE_CONSTRAINTS')
            ->where('CONSTRAINT_SCHEMA', DB::getDatabaseName())
            ->where('TABLE_NAME', $table)
            ->where('CONSTRAINT_NAME', $name)
            ->exists();
    }
};
