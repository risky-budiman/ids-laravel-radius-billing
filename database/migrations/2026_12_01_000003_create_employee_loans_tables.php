<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Pinjaman karyawan (kasbon): diajukan → disetujui HR → dicairkan dari kas/bank → dicicil lewat potongan gaji
 * bulanan atau dibayar tunai → lunas. Saldo = pokok − semua pembayaran.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('employee_loans', function (Blueprint $t) {
            $t->id();
            $t->string('loan_number')->unique();
            $t->foreignId('user_id')->constrained();
            $t->decimal('amount', 15, 2);                         // pokok pinjaman
            $t->decimal('installment', 15, 2);                    // cicilan per bulan
            $t->unsignedSmallInteger('requested_tenor')->nullable();
            $t->string('start_period', 7)->nullable();            // Y-m: gaji bulan pertama yang dipotong
            $t->text('reason');
            $t->string('status', 12)->default('pending');         // pending | approved | active | paid_off | rejected | canceled
            $t->boolean('is_paused')->default(false);             // potongan gaji ditunda sementara
            $t->foreignId('requested_by')->nullable()->constrained('users')->nullOnDelete();
            $t->foreignId('reviewed_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamp('reviewed_at')->nullable();
            $t->text('review_note')->nullable();
            $t->date('disbursed_at')->nullable();
            $t->foreignId('disbursed_by')->nullable()->constrained('users')->nullOnDelete();
            $t->foreignId('bank_account_id')->nullable()->constrained()->nullOnDelete();
            $t->foreignId('journal_id')->nullable();
            $t->foreignId('bank_transaction_id')->nullable();
            $t->date('paid_off_at')->nullable();
            $t->timestamps();
            $t->index(['user_id', 'status']);
        });

        Schema::create('employee_loan_payments', function (Blueprint $t) {
            $t->id();
            $t->foreignId('employee_loan_id')->constrained()->cascadeOnDelete();
            $t->date('date');
            $t->decimal('amount', 15, 2);
            $t->string('method', 10);                             // payroll | cash
            $t->string('period', 7)->nullable();                  // bulan gaji (potongan gaji)
            $t->foreignId('payslip_id')->nullable();
            $t->foreignId('payroll_run_id')->nullable();
            $t->foreignId('bank_account_id')->nullable()->constrained()->nullOnDelete();
            $t->foreignId('journal_id')->nullable();
            $t->foreignId('bank_transaction_id')->nullable();
            $t->string('note')->nullable();
            $t->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamps();
        });

        // Komponen "Cicilan Kasbon" (potongan tetap tanpa saldo) digantikan fitur Pinjaman Karyawan
        if (Schema::hasTable('payroll_components')) {
            DB::table('payroll_components')->where('name', 'Cicilan Kasbon')->whereNotExists(fn ($q) => $q->from('employee_components')
                ->whereColumn('employee_components.payroll_component_id', 'payroll_components.id'))->delete();
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('employee_loan_payments');
        Schema::dropIfExists('employee_loans');
    }
};
