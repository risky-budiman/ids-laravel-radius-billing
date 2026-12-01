<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Modul Kepegawaian: absensi (aplikasi/web/manual, radius kantor, selfie), cuti/izin & lembur dengan persetujuan HR,
 * dan penggajian (gaji pokok, tunjangan, potongan absensi, lembur, komisi sales, BPJS, PPh 21 TER) + jurnal otomatis.
 * Hanya menambah tabel baru — tidak mengubah data yang sudah ada.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('work_schedules', function (Blueprint $t) {
            $t->id();
            $t->string('name');
            $t->time('check_in');
            $t->time('check_out');
            $t->unsignedSmallInteger('late_tolerance')->default(0);   // menit
            $t->json('work_days');                                      // ISO 1=Senin … 7=Minggu
            $t->timestamps();
        });

        Schema::create('office_locations', function (Blueprint $t) {
            $t->id();
            $t->string('name');
            $t->decimal('latitude', 10, 7);
            $t->decimal('longitude', 10, 7);
            $t->unsignedInteger('radius')->default(100);               // meter
            $t->boolean('is_active')->default(true);
            $t->timestamps();
        });

        Schema::create('holidays', function (Blueprint $t) {
            $t->id();
            $t->date('date')->unique();
            $t->string('name');
            $t->timestamps();
        });

        Schema::create('employees', function (Blueprint $t) {
            $t->id();
            $t->foreignId('user_id')->unique()->constrained()->cascadeOnDelete();
            $t->string('employee_number')->nullable()->unique();
            $t->string('nik', 32)->nullable();
            $t->string('npwp', 32)->nullable();
            $t->string('phone', 32)->nullable();
            $t->string('position')->nullable();
            $t->string('department')->nullable();
            $t->string('employment_type', 20)->default('permanent');   // permanent | contract | probation | daily
            $t->date('join_date')->nullable();
            $t->date('end_date')->nullable();                           // berhenti / habis kontrak
            $t->boolean('is_active')->default(true);
            $t->foreignId('work_schedule_id')->nullable()->constrained()->nullOnDelete();
            $t->string('attendance_mode', 20)->default('office');       // office (wajib di radius kantor) | anywhere (lapangan)
            $t->decimal('base_salary', 15, 2)->default(0);
            $t->decimal('overtime_rate', 15, 2)->nullable();            // tarif lembur flat per jam (opsional)
            $t->string('ptkp_status', 8)->default('TK/0');
            $t->boolean('bpjs_kesehatan')->default(false);
            $t->boolean('bpjs_ketenagakerjaan')->default(false);
            $t->decimal('bpjs_wage', 15, 2)->nullable();                // dasar upah BPJS (kosong = gaji pokok + tunjangan tetap)
            $t->boolean('payroll_enabled')->default(true);
            $t->text('notes')->nullable();
            $t->timestamps();
        });

        Schema::create('payroll_components', function (Blueprint $t) {
            $t->id();
            $t->string('name');
            $t->string('type', 12);                                     // earning | deduction
            $t->string('calculation', 16)->default('fixed');            // fixed (per bulan) | per_day (per hari hadir)
            $t->boolean('is_taxable')->default(true);
            $t->boolean('in_overtime_base')->default(false);            // tunjangan tetap: ikut dasar lembur & BPJS
            $t->boolean('is_active')->default(true);
            $t->timestamps();
        });

        Schema::create('employee_components', function (Blueprint $t) {
            $t->id();
            $t->foreignId('employee_id')->constrained()->cascadeOnDelete();
            $t->foreignId('payroll_component_id')->constrained()->cascadeOnDelete();
            $t->decimal('amount', 15, 2);
            $t->timestamps();
            $t->unique(['employee_id', 'payroll_component_id']);
        });

        Schema::create('leave_types', function (Blueprint $t) {
            $t->id();
            $t->string('name');
            $t->string('code', 10)->unique();
            $t->string('attendance_status', 12)->default('leave');      // leave | sick | permit | duty
            $t->boolean('is_paid')->default(true);
            $t->unsignedSmallInteger('annual_quota')->nullable();       // null = tanpa kuota
            $t->boolean('requires_attachment')->default(false);
            $t->boolean('is_active')->default(true);
            $t->timestamps();
        });

        Schema::create('leave_requests', function (Blueprint $t) {
            $t->id();
            $t->foreignId('user_id')->constrained()->cascadeOnDelete();
            $t->foreignId('leave_type_id')->constrained();
            $t->date('start_date');
            $t->date('end_date');
            $t->unsignedSmallInteger('days');
            $t->text('reason');
            $t->string('attachment')->nullable();
            $t->string('status', 12)->default('pending');               // pending | approved | rejected | canceled
            $t->foreignId('reviewed_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamp('reviewed_at')->nullable();
            $t->text('review_note')->nullable();
            $t->timestamps();
            $t->index(['user_id', 'status']);
        });

        Schema::create('overtime_requests', function (Blueprint $t) {
            $t->id();
            $t->foreignId('user_id')->constrained()->cascadeOnDelete();
            $t->date('date');
            $t->time('start_time');
            $t->time('end_time');
            $t->unsignedSmallInteger('minutes');
            $t->unsignedSmallInteger('approved_minutes')->nullable();
            $t->text('reason');
            $t->string('status', 12)->default('pending');
            $t->foreignId('reviewed_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamp('reviewed_at')->nullable();
            $t->text('review_note')->nullable();
            $t->foreignId('payslip_id')->nullable();                    // sudah dibayar di slip mana
            $t->timestamps();
            $t->index(['user_id', 'date']);
        });

        Schema::create('attendances', function (Blueprint $t) {
            $t->id();
            $t->foreignId('user_id')->constrained()->cascadeOnDelete();
            $t->date('date');
            $t->string('status', 12)->default('present');               // present | leave | sick | permit | duty | absent | off
            $t->dateTime('check_in_at')->nullable();
            $t->dateTime('check_out_at')->nullable();
            $t->decimal('check_in_lat', 10, 7)->nullable();
            $t->decimal('check_in_lng', 10, 7)->nullable();
            $t->decimal('check_out_lat', 10, 7)->nullable();
            $t->decimal('check_out_lng', 10, 7)->nullable();
            $t->unsignedInteger('check_in_accuracy')->nullable();
            $t->unsignedInteger('check_in_distance')->nullable();       // meter ke kantor terdekat
            $t->foreignId('office_location_id')->nullable()->constrained()->nullOnDelete();
            $t->string('check_in_photo')->nullable();
            $t->string('check_out_photo')->nullable();
            $t->string('source', 10)->default('web');                   // app | web | manual | system
            $t->unsignedSmallInteger('late_minutes')->default(0);
            $t->unsignedSmallInteger('early_minutes')->default(0);
            $t->foreignId('leave_request_id')->nullable()->constrained()->nullOnDelete();
            $t->text('note')->nullable();
            $t->foreignId('edited_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamps();
            $t->unique(['user_id', 'date']);
            $t->index('date');
        });

        Schema::create('payroll_runs', function (Blueprint $t) {
            $t->id();
            $t->string('period', 7)->unique();                          // Y-m
            $t->string('status', 12)->default('draft');                 // draft | approved | paid
            $t->decimal('total_gross', 15, 2)->default(0);
            $t->decimal('total_net', 15, 2)->default(0);
            $t->decimal('total_company_cost', 15, 2)->default(0);
            $t->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $t->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamp('approved_at')->nullable();
            $t->foreignId('paid_by')->nullable()->constrained('users')->nullOnDelete();
            $t->date('paid_at')->nullable();
            $t->foreignId('bank_account_id')->nullable()->constrained()->nullOnDelete();
            $t->foreignId('accrual_journal_id')->nullable();
            $t->foreignId('payment_journal_id')->nullable();
            $t->foreignId('bank_transaction_id')->nullable();
            $t->text('notes')->nullable();
            $t->timestamps();
        });

        Schema::create('payslips', function (Blueprint $t) {
            $t->id();
            $t->foreignId('payroll_run_id')->constrained()->cascadeOnDelete();
            $t->foreignId('user_id')->constrained()->cascadeOnDelete();
            $t->foreignId('employee_id')->nullable()->constrained()->nullOnDelete();
            $t->string('employee_name');
            $t->string('position')->nullable();
            $t->string('ptkp_status', 8)->nullable();
            $t->decimal('base_salary', 15, 2)->default(0);
            $t->decimal('total_earnings', 15, 2)->default(0);
            $t->decimal('total_deductions', 15, 2)->default(0);
            $t->decimal('tax_gross', 15, 2)->default(0);                // penghasilan bruto untuk PPh 21
            $t->decimal('pph21', 15, 2)->default(0);
            $t->decimal('company_contributions', 15, 2)->default(0);
            $t->decimal('commission', 15, 2)->default(0);
            $t->decimal('net_pay', 15, 2)->default(0);
            $t->json('summary')->nullable();                            // ringkasan hari kerja/hadir/telat/lembur
            $t->timestamps();
            $t->unique(['payroll_run_id', 'user_id']);
        });

        Schema::create('payslip_items', function (Blueprint $t) {
            $t->id();
            $t->foreignId('payslip_id')->constrained()->cascadeOnDelete();
            $t->string('type', 12);                                     // earning | deduction | company
            $t->string('code', 30);
            $t->string('label');
            $t->decimal('amount', 15, 2);
            $t->boolean('is_taxable')->default(true);
            $t->boolean('is_manual')->default(false);
            $t->unsignedSmallInteger('sort')->default(0);
            $t->timestamps();
        });

        $now = now();
        DB::table('work_schedules')->insert([
            'name' => 'Senin–Sabtu 08:00–17:00', 'check_in' => '08:00:00', 'check_out' => '17:00:00',
            'late_tolerance' => 10, 'work_days' => json_encode([1, 2, 3, 4, 5, 6]), 'created_at' => $now, 'updated_at' => $now,
        ]);
        DB::table('leave_types')->insert([
            ['name' => 'Cuti Tahunan', 'code' => 'CT', 'attendance_status' => 'leave', 'is_paid' => true, 'annual_quota' => 12, 'requires_attachment' => false],
            ['name' => 'Sakit', 'code' => 'SKT', 'attendance_status' => 'sick', 'is_paid' => true, 'annual_quota' => null, 'requires_attachment' => true],
            ['name' => 'Izin', 'code' => 'IZN', 'attendance_status' => 'permit', 'is_paid' => false, 'annual_quota' => null, 'requires_attachment' => false],
            ['name' => 'Dinas Luar', 'code' => 'DL', 'attendance_status' => 'duty', 'is_paid' => true, 'annual_quota' => null, 'requires_attachment' => false],
            ['name' => 'Cuti Khusus (menikah, duka, melahirkan)', 'code' => 'CK', 'attendance_status' => 'leave', 'is_paid' => true, 'annual_quota' => null, 'requires_attachment' => true],
        ]);
        DB::table('leave_types')->update(['is_active' => true, 'created_at' => $now, 'updated_at' => $now]);
        DB::table('payroll_components')->insert([
            ['name' => 'Tunjangan Jabatan', 'type' => 'earning', 'calculation' => 'fixed', 'is_taxable' => true, 'in_overtime_base' => true],
            ['name' => 'Tunjangan Transport', 'type' => 'earning', 'calculation' => 'per_day', 'is_taxable' => true, 'in_overtime_base' => false],
            ['name' => 'Uang Makan', 'type' => 'earning', 'calculation' => 'per_day', 'is_taxable' => true, 'in_overtime_base' => false],
            ['name' => 'Tunjangan Komunikasi', 'type' => 'earning', 'calculation' => 'fixed', 'is_taxable' => true, 'in_overtime_base' => false],
            ['name' => 'Cicilan Kasbon', 'type' => 'deduction', 'calculation' => 'fixed', 'is_taxable' => false, 'in_overtime_base' => false],
        ]);
        DB::table('payroll_components')->update(['is_active' => true, 'created_at' => $now, 'updated_at' => $now]);
    }

    public function down(): void
    {
        foreach (['payslip_items', 'payslips', 'payroll_runs', 'attendances', 'overtime_requests', 'leave_requests', 'leave_types',
                  'employee_components', 'payroll_components', 'employees', 'holidays', 'office_locations', 'work_schedules'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
