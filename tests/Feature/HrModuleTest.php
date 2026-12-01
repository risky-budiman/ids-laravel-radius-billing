<?php

namespace Tests\Feature;

use App\Models\BankAccount;
use App\Models\ChartOfAccount;
use App\Models\Hr\Attendance;
use App\Models\Hr\Employee;
use App\Models\Hr\Holiday;
use App\Models\Hr\LeaveRequest;
use App\Models\Hr\LeaveType;
use App\Models\Hr\OfficeLocation;
use App\Models\Hr\OvertimeRequest;
use App\Models\Hr\PayrollComponent;
use App\Models\Hr\PayrollRun;
use App\Models\Hr\WorkSchedule;
use App\Models\Journal;
use App\Models\JournalItem;
use App\Models\User;
use App\Services\Hr\HrSettings;
use App\Services\Hr\Pph21Calculator;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** Modul Kepegawaian: absensi (radius/selfie), cuti/izin & lembur dengan persetujuan HR, penggajian + jurnal, hak akses. */
class HrModuleTest extends TestCase
{
    use RefreshDatabase;

    private const PHOTO = 'data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==';

    private User $admin;
    private User $hr;
    private User $tech;
    private WorkSchedule $schedule;
    private OfficeLocation $office;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        Carbon::setTestNow('2026-12-01 08:20:00');   // Selasa
        $this->admin = User::factory()->create(['role' => 'administrator', 'is_active' => true]);
        $this->hr = User::factory()->create(['role' => 'hr', 'is_active' => true]);
        $this->tech = User::factory()->create(['role' => 'teknisi', 'is_active' => true]);
        $this->schedule = WorkSchedule::firstOrFail();   // Senin–Sabtu 08:00–17:00, toleransi 10
        $this->office = OfficeLocation::create(['name' => 'Kantor Pusat', 'latitude' => -6.2, 'longitude' => 106.8, 'radius' => 100, 'is_active' => true]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function employee(User $u, array $attrs = []): Employee
    {
        return Employee::create($attrs + ['user_id' => $u->id, 'work_schedule_id' => $this->schedule->id, 'attendance_mode' => 'office',
            'base_salary' => 5000000, 'join_date' => '2026-01-01', 'ptkp_status' => 'TK/0']);
    }

    public function test_migration_links_payroll_accounts(): void
    {
        foreach (array_keys(HrSettings::ACCOUNT_KEYS) as $key) {
            $this->assertNotNull(ChartOfAccount::find(HrSettings::account($key)), $key);
        }
        $this->assertSame('Beban Gaji', ChartOfAccount::find(HrSettings::account('hr_acc_salary_expense'))->name);
    }

    public function test_check_in_inside_radius_records_late_minutes_and_photo(): void
    {
        $this->employee($this->tech);
        $this->actingAs($this->tech)->post(route('my-attendance.check-in'), ['lat' => -6.2003, 'lng' => 106.8, 'accuracy' => 15, 'photo' => self::PHOTO])
            ->assertSessionHas('success');

        $row = Attendance::firstOrFail();
        $this->assertSame('present', $row->status);
        $this->assertSame(20, $row->late_minutes);   // 08:20 vs 08:00, toleransi 10 → telat 20
        $this->assertSame($this->office->id, $row->office_location_id);
        Storage::disk('local')->assertExists($row->check_in_photo);

        // HR bisa melihat foto, staf lain tidak
        $this->actingAs($this->hr)->get(route('hr.files.attendance', [$row, 'in']))->assertOk();
        $other = User::factory()->create(['role' => 'kasir', 'is_active' => true]);
        $this->actingAs($other)->get(route('hr.files.attendance', [$row, 'in']))->assertForbidden();

        // Absen pulang lebih awal
        Carbon::setTestNow('2026-12-01 16:30:00');
        $this->actingAs($this->tech)->post(route('my-attendance.check-out'), ['lat' => -6.2, 'lng' => 106.8, 'photo' => self::PHOTO])->assertSessionHas('success');
        $this->assertSame(30, $row->fresh()->early_minutes);
    }

    public function test_check_in_rules_radius_mock_selfie_and_double(): void
    {
        $this->employee($this->tech);
        $this->actingAs($this->tech);

        $this->post(route('my-attendance.check-in'), ['lat' => -6.21, 'lng' => 106.8, 'photo' => self::PHOTO])->assertSessionHas('error');   // ±1,1 km
        $this->post(route('my-attendance.check-in'), ['lat' => -6.2, 'lng' => 106.8])->assertSessionHas('error');                           // tanpa selfie
        $this->post(route('my-attendance.check-in'), ['photo' => self::PHOTO])->assertSessionHas('error');                                  // tanpa lokasi
        $this->assertSame(0, Attendance::count());

        // Mode lapangan: boleh di luar radius, jarak tetap dicatat
        $this->tech->employee->update(['attendance_mode' => 'anywhere']);
        $this->post(route('my-attendance.check-in'), ['lat' => -6.21, 'lng' => 106.8, 'photo' => self::PHOTO])->assertSessionHas('success');
        $row = Attendance::firstOrFail();
        $this->assertNull($row->office_location_id);
        $this->assertGreaterThan(1000, $row->check_in_distance);
        $this->post(route('my-attendance.check-in'), ['lat' => -6.2, 'lng' => 106.8, 'photo' => self::PHOTO])->assertSessionHas('error');  // dua kali

        // Tanpa data kepegawaian
        $this->actingAs(User::factory()->create(['role' => 'kasir', 'is_active' => true]))
            ->post(route('my-attendance.check-in'), ['lat' => -6.2, 'lng' => 106.8, 'photo' => self::PHOTO])->assertSessionHas('error');
    }

    public function test_api_check_in_with_photo_and_mock_detection(): void
    {
        $this->employee($this->tech);
        Sanctum::actingAs($this->tech);
        $this->getJson('/api/v1/admin/hr/me')->assertOk()->assertJsonPath('data.can_check_in', true)->assertJsonPath('data.is_hr', false);

        $this->postJson('/api/v1/admin/hr/attendance/check-in', ['latitude' => -6.2, 'longitude' => 106.8, 'is_mocked' => true,
            'photo' => UploadedFile::fake()->image('s.jpg')])->assertStatus(422);
        $this->post('/api/v1/admin/hr/attendance/check-in', ['latitude' => -6.2, 'longitude' => 106.8, 'accuracy' => 10,
            'photo' => UploadedFile::fake()->image('s.jpg')], ['Accept' => 'application/json'])->assertOk()->assertJsonPath('data.late_minutes', 20);
        $this->getJson('/api/v1/admin/hr/me')->assertJsonPath('data.can_check_out', true);

        // Mitra bukan karyawan
        Sanctum::actingAs(User::factory()->create(['role' => 'mitra', 'is_active' => true]));
        $this->getJson('/api/v1/admin/hr/me')->assertForbidden();
    }

    public function test_leave_request_approval_fills_attendance_and_respects_quota(): void
    {
        $this->employee($this->tech);
        $this->employee($this->hr);
        Holiday::create(['date' => '2026-12-03', 'name' => 'Libur uji']);
        $annual = LeaveType::where('code', 'CT')->firstOrFail();

        // 2–5 Des (Rabu–Sabtu) = 3 hari kerja (tanggal 3 libur)
        $this->actingAs($this->tech)->post(route('my-leaves.store'), ['leave_type_id' => $annual->id, 'start_date' => '2026-12-02', 'end_date' => '2026-12-05', 'reason' => 'Acara keluarga'])
            ->assertSessionHas('success');
        $req = LeaveRequest::firstOrFail();
        $this->assertSame(3, $req->days);
        $this->assertSame(1, $this->hr->notifications()->count());

        // Tumpang tindih ditolak; kuota 12 → sisa 9
        $this->post(route('my-leaves.store'), ['leave_type_id' => $annual->id, 'start_date' => '2026-12-04', 'reason' => 'x'])->assertSessionHas('error');
        $this->post(route('my-leaves.store'), ['leave_type_id' => $annual->id, 'start_date' => '2026-12-07', 'end_date' => '2026-12-22', 'reason' => 'x'])->assertSessionHas('error');

        // Teknisi tidak bisa menyetujui; HR bisa
        $this->post(route('hr.leaves.approve', $req))->assertForbidden();
        $this->actingAs($this->hr)->post(route('hr.leaves.approve', $req))->assertSessionHas('success');
        $this->assertSame('approved', $req->fresh()->status);
        $this->assertSame(['2026-12-02', '2026-12-04', '2026-12-05'], Attendance::where('user_id', $this->tech->id)->orderBy('date')->get()->map(fn ($a) => $a->date->toDateString())->all());
        $this->assertSame(['leave'], Attendance::pluck('status')->unique()->values()->all());

        // HR tidak boleh memutuskan pengajuannya sendiri
        $this->post(route('my-leaves.store'), ['leave_type_id' => $annual->id, 'start_date' => '2026-12-10', 'reason' => 'Pribadi']);
        $own = LeaveRequest::where('user_id', $this->hr->id)->firstOrFail();
        $this->post(route('hr.leaves.approve', $own))->assertSessionHas('error');
        $this->actingAs($this->admin)->post(route('hr.leaves.approve', $own))->assertSessionHas('success');

        // Pembatalan oleh HR menghapus absensi yang terisi otomatis
        $this->actingAs($this->hr)->post(route('hr.leaves.cancel', $req))->assertSessionHas('success');
        $this->assertSame(0, Attendance::where('user_id', $this->tech->id)->count());
    }

    public function test_mark_absent_skips_holidays_leave_and_non_work_days(): void
    {
        $this->employee($this->tech);
        $other = User::factory()->create(['role' => 'kasir', 'is_active' => true]);
        $this->employee($other);
        Attendance::create(['user_id' => $other->id, 'date' => '2026-12-01', 'status' => 'present', 'check_in_at' => now()]);

        $this->artisan('hr:mark-absent')->assertSuccessful();
        $this->assertSame('absent', Attendance::where('user_id', $this->tech->id)->value('status'));
        $this->assertSame(1, Attendance::where('status', 'absent')->count());

        $this->artisan('hr:mark-absent', ['--date' => '2026-11-29'])->assertSuccessful();   // Minggu
        Holiday::create(['date' => '2026-11-30', 'name' => 'Libur']);
        $this->artisan('hr:mark-absent', ['--date' => '2026-11-30'])->assertSuccessful();
        $this->assertSame(1, Attendance::where('status', 'absent')->count());
    }

    public function test_pph21_ter_and_annual(): void
    {
        $this->assertSame(0.0, Pph21Calculator::monthly('TK/0', 5400000));
        $this->assertSame(200000.0, Pph21Calculator::monthly('TK/0', 10000000));   // TER A 2%
        $this->assertSame(150000.0, Pph21Calculator::monthly('K/1', 10000000));    // TER B 1,5%
        $this->assertSame(150000.0, Pph21Calculator::monthly('K/3', 10000000));    // TER C 1,5%
        $this->assertSame(118750.0, Pph21Calculator::monthly('K/3', 9500000));     // TER C 1,25%
        // Bruto 120 jt, iuran JHT+JP 3,6 jt: neto 110,4 jt − PTKP 54 jt = PKP 56,4 jt × 5%
        $this->assertSame(2820000.0, Pph21Calculator::annual('TK/0', 120000000, 3600000)['tax']);
        // Bruto 360 jt (biaya jabatan maks. 6 jt) → PKP 300 jt: 60jt×5% + 190jt×15% + 50jt×25%
        $this->assertSame(44000000.0, Pph21Calculator::annual('TK/0', 360000000, 0)['tax']);
        // Biaya jabatan dibatasi Rp500.000 × bulan bekerja
        $this->assertEquals(3000000, Pph21Calculator::annual('TK/0', 100000000, 0, 6)['job_cost']);
    }

    public function test_payroll_calculation_approval_and_payment_journals(): void
    {
        HrSettings::set(['hr_late_deduction_mode' => 'per_occurrence', 'hr_late_deduction_amount' => 10000]);
        $emp = $this->employee($this->tech, ['bpjs_kesehatan' => true, 'bpjs_ketenagakerjaan' => true]);
        $position = PayrollComponent::where('name', 'Tunjangan Jabatan')->firstOrFail();   // tetap, dasar lembur
        $meal = PayrollComponent::where('name', 'Uang Makan')->firstOrFail();               // per hari hadir
        $emp->components()->sync([$position->id => ['amount' => 1000000], $meal->id => ['amount' => 25000]]);

        // November 2026: 25 hari kerja (Senin–Sabtu). 20 hadir (2 telat), 1 alpa
        $days = app(\App\Services\Hr\WorkCalendar::class)->workDays($this->schedule, Carbon::parse('2026-11-01')->toImmutable(), Carbon::parse('2026-11-30')->toImmutable());
        $this->assertCount(25, $days);
        foreach (array_slice($days, 0, 20) as $i => $d) {
            Attendance::create(['user_id' => $this->tech->id, 'date' => $d, 'status' => 'present', 'check_in_at' => "$d 08:00", 'late_minutes' => $i < 2 ? 15 : 0]);
        }
        Attendance::create(['user_id' => $this->tech->id, 'date' => $days[20], 'status' => 'absent']);
        // Lembur 2 jam di hari kerja: 6 jt/173 × (1,5 + 2)
        OvertimeRequest::create(['user_id' => $this->tech->id, 'date' => $days[3], 'start_time' => '17:00', 'end_time' => '19:00', 'minutes' => 120, 'reason' => 'Gangguan', 'status' => 'approved']);

        $this->actingAs($this->hr)->post(route('hr.payroll.store'), ['period' => '2026-11'])->assertRedirect();
        $run = PayrollRun::firstOrFail();
        $slip = $run->payslips()->with('items')->firstOrFail();
        $item = fn ($code) => $slip->items->firstWhere('code', $code)?->amount;

        $this->assertEquals(5000000, $item('base'));
        $this->assertEquals(1000000, $item('comp_' . $position->id));
        $this->assertEquals(500000, $item('comp_' . $meal->id));                // 20 × 25.000
        $this->assertEquals(round(6000000 / 173 * 3.5), $item('overtime'));     // 121.387
        $this->assertEquals(20000, $item('late'));
        $this->assertEquals(240000, $item('absent'));                           // 6 jt / 25
        $this->assertEquals(60000, $item('bpjs_kes'));
        $this->assertEquals(120000, $item('bpjs_jht'));
        $this->assertEquals(60000, $item('bpjs_jp'));
        $this->assertEquals(240000, $item('co_bpjs_kes'));
        // Bruto PPh = 6.500.000 + 121.387 − 260.000 + BPJS Kes 240.000 + JKK 14.400 + JKM 18.000
        $this->assertEquals(6633787, $slip->tax_gross);
        $this->assertEquals(floor(6633787 * 0.01), $slip->pph21);               // TER A 1%
        $this->assertEquals($slip->total_earnings - $slip->total_deductions, $slip->net_pay);

        // HR tidak bisa menyetujui (bawaan administrator); karyawan belum bisa melihat slip draf
        $this->post(route('hr.payroll.approve', $run))->assertForbidden();
        $this->actingAs($this->tech)->get(route('my-payslips.show', $slip))->assertForbidden();

        // Baris manual (bonus kena pajak) ikut dihitung & bertahan saat hitung ulang
        $this->actingAs($this->hr)->post(route('hr.payroll.items.store', $slip), ['type' => 'earning', 'label' => 'Bonus', 'amount' => 500000, 'is_taxable' => 1])->assertSessionHas('success');
        $this->post(route('hr.payroll.regenerate', $run))->assertSessionHas('success');
        $slip = $run->payslips()->with('items')->firstOrFail();
        $this->assertEquals(500000, $slip->items->firstWhere('label', 'Bonus')?->amount);

        // Setujui: jurnal seimbang, utang gaji = gaji bersih
        $this->actingAs($this->admin)->post(route('hr.payroll.approve', $run))->assertSessionHas('success');
        $run->refresh();
        $this->assertSame('approved', $run->status);
        $items = JournalItem::where('journal_id', $run->accrual_journal_id)->get();
        $this->assertEqualsWithDelta($items->sum('debit'), $items->sum('credit'), 0.01);
        $payable = $items->firstWhere('account_id', HrSettings::account('hr_acc_salary_payable'));
        $this->assertEqualsWithDelta($slip->net_pay, $payable->credit, 0.01);
        $this->assertSame('2026-11-30', Journal::find($run->accrual_journal_id)->date->toDateString());
        $this->assertSame(1, OvertimeRequest::whereNotNull('payslip_id')->count());
        $this->actingAs($this->tech)->get(route('my-payslips.show', $slip))->assertOk()->assertSee('SLIP GAJI');

        // Bayar: saldo bank berkurang, utang gaji lunas
        $coa = ChartOfAccount::create(['code' => '1199', 'name' => 'Bank Uji', 'type' => 'asset']);
        $bank = BankAccount::create(['bank_name' => 'BANK UJI', 'account_name' => 'PT', 'account_number' => '1', 'type' => 'bank', 'balance' => 50000000, 'is_active' => true, 'chart_of_account_id' => $coa->id]);
        $this->actingAs($this->admin)->post(route('hr.payroll.pay', $run), ['bank_account_id' => $bank->id, 'paid_at' => '2026-12-01'])->assertSessionHas('success');
        $this->assertSame('paid', $run->fresh()->status);
        $this->assertEqualsWithDelta(50000000 - $slip->net_pay, (float) $bank->fresh()->balance, 0.01);
        $payItems = JournalItem::where('journal_id', $run->fresh()->payment_journal_id)->get();
        $this->assertEqualsWithDelta($slip->net_pay, $payItems->firstWhere('account_id', $coa->id)->credit, 0.01);
        $this->assertSame(0, Journal::where('reference', 'like', 'TRX-%')->count());   // tanpa jurnal ganda dari mutasi kas
    }

    public function test_payroll_reopen_removes_journal_and_commission_withdrawal(): void
    {
        $sales = User::factory()->create(['role' => 'sales', 'is_active' => true]);
        $this->employee($sales, ['attendance_mode' => 'anywhere', 'base_salary' => 3000000]);
        $package = \App\Models\Package::create(['name' => 'P10', 'type' => 'pppoe', 'price' => 150000, 'upload_speed' => '10M', 'download_speed' => '10M']);
        $customer = \App\Models\Customer::create(['customer_code' => 'C-HR', 'username' => 'c-hr', 'name' => 'Pelanggan', 'phone' => '0811', 'package_id' => $package->id]);
        $invoice = \App\Models\Invoice::create(['customer_id' => $customer->id, 'invoice_number' => 'INV-HR-1', 'amount' => 1000000, 'status' => 'paid', 'due_date' => now()]);
        \App\Models\SalesCommission::create(['sales_id' => $sales->id, 'customer_id' => $customer->id, 'invoice_id' => $invoice->id, 'base_amount' => 1000000,
            'commission_rate' => 10, 'commission_type' => 'percentage', 'commission_amount' => 100000, 'status' => 'pending']);

        $this->actingAs($this->admin)->post(route('hr.payroll.store'), ['period' => '2026-11']);
        $run = PayrollRun::firstOrFail();
        $this->assertEquals(100000, $run->payslips()->first()->commission);
        $this->post(route('hr.payroll.approve', $run))->assertSessionHas('success');
        $this->assertEquals(0, app(\App\Services\SalesCommissionService::class)->getSalesBalance($sales->id));

        $this->post(route('hr.payroll.reopen', $run))->assertSessionHas('success');
        $this->assertSame('draft', $run->fresh()->status);
        $this->assertSame(0, Journal::where('reference', 'PAYROLL-2026-11')->count());
        $this->assertEquals(100000, app(\App\Services\SalesCommissionService::class)->getSalesBalance($sales->id));
    }

    public function test_access_and_pages_render(): void
    {
        $this->employee($this->tech);
        $kasir = User::factory()->create(['role' => 'kasir', 'is_active' => true]);
        $mitra = User::factory()->create(['role' => 'mitra', 'is_active' => true]);

        foreach ([$this->admin, $this->hr] as $u) {
            $this->actingAs($u);
            foreach ([route('hr.employees.index'), route('hr.employees.edit', $this->tech), route('hr.attendance.index'), route('hr.attendance.index', ['view' => 'month']),
                      route('hr.attendance.show', $this->tech), route('hr.approvals.index'), route('hr.payroll.index'),
                      route('hr.settings'), route('hr.settings', ['tab' => 'schedules']), route('hr.settings', ['tab' => 'offices']),
                      route('hr.settings', ['tab' => 'leave-types']), route('hr.settings', ['tab' => 'components']), route('hr.settings', ['tab' => 'holidays']),
                      route('my-attendance.index'), route('my-leaves.index'), route('my-overtime.index'), route('my-payslips.index')] as $url) {
                $this->get($url)->assertOk();
            }
        }
        $this->get(route('dashboard'))->assertOk()->assertSee('Absensi Saya')->assertSee('Penggajian');
        $this->get(route('api.search', ['q' => 'ab']))->assertForbidden();   // HR tidak mencari data pelanggan

        $this->actingAs($this->tech)->get(route('my-attendance.index'))->assertOk()->assertSee('Absen masuk');
        $this->get(route('dashboard'))->assertSee('Absensi Saya')->assertDontSee('Data Karyawan');
        $this->actingAs($kasir)->get(route('hr.payroll.index'))->assertForbidden();
        $this->actingAs($mitra)->get(route('my-attendance.index'))->assertForbidden();

        // Data karyawan disimpan dari form
        $this->actingAs($this->hr)->put(route('hr.employees.update', $kasir), [
            'employment_type' => 'contract', 'attendance_mode' => 'office', 'base_salary' => 4000000, 'ptkp_status' => 'K/1',
            'is_active' => 1, 'payroll_enabled' => 1, 'work_schedule_id' => $this->schedule->id, 'components' => [PayrollComponent::first()->id => 250000],
        ])->assertRedirect(route('hr.employees.index'));
        $this->assertEquals(4000000, $kasir->fresh()->employee->base_salary);
        $this->assertCount(1, $kasir->fresh()->employee->components);
    }

    public function test_time_inputs_accept_seconds_dots_and_single_digit_hours(): void
    {
        $this->employee($this->tech);
        $this->actingAs($this->hr);

        // Jadwal: "08:00:00" (detik dari browser) & "17.30" (format Indonesia)
        $this->put(route('hr.settings.schedules.update', $this->schedule), ['name' => 'Kantor', 'check_in' => '08:00:00', 'check_out' => '17.30',
            'late_tolerance' => 10, 'work_days' => [1, 2, 3, 4, 5]])->assertSessionHasNoErrors();
        $this->assertSame(['08:00', '17:30'], [substr($this->schedule->fresh()->check_in, 0, 5), substr($this->schedule->fresh()->check_out, 0, 5)]);

        // Koreksi manual: "8.15" & "17:05:00"
        $this->post(route('hr.attendance.save'), ['user_id' => $this->tech->id, 'date' => '2026-11-30', 'status' => 'present',
            'check_in' => '8.15', 'check_out' => '17:05:00', 'note' => 'Lupa absen'])->assertSessionHasNoErrors()->assertSessionHas('success');
        $row = Attendance::where('user_id', $this->tech->id)->firstOrFail();
        $this->assertSame('08:15', $row->check_in_at->format('H:i'));
        $this->assertSame(15, $row->late_minutes);   // melewati toleransi 10 menit → telat dihitung penuh

        // Format yang memang salah tetap ditolak dengan pesan jelas
        $this->post(route('hr.attendance.save'), ['user_id' => $this->tech->id, 'date' => '2026-11-30', 'status' => 'present',
            'check_in' => '25:99', 'note' => 'x'])->assertSessionHasErrors(['check_in' => 'Jam masuk harus berformat JJ:MM, mis. 08:00.']);

        // Lembur dari aplikasi: "17.00" – "19.00"
        Sanctum::actingAs($this->tech);
        $this->postJson('/api/v1/admin/hr/overtime', ['date' => '2026-11-30', 'start_time' => '17.00', 'end_time' => '19:00:00', 'reason' => 'Gangguan'])
            ->assertCreated()->assertJsonPath('data.minutes', 120);
    }

    public function test_night_shift_checks_out_after_midnight(): void
    {
        $night = WorkSchedule::create(['name' => 'Shift malam', 'check_in' => '22:00', 'check_out' => '06:00', 'late_tolerance' => 10, 'work_days' => [1, 2, 3, 4, 5, 6, 7]]);
        $this->employee($this->tech, ['work_schedule_id' => $night->id, 'attendance_mode' => 'anywhere']);
        $this->actingAs($this->tech);

        Carbon::setTestNow('2026-12-01 22:05:00');
        $this->post(route('my-attendance.check-in'), ['lat' => -6.2, 'lng' => 106.8, 'photo' => self::PHOTO])->assertSessionHas('success');

        // Lewat tengah malam: absen pulang menutup shift kemarin, bukan ditolak / membuka absen baru
        Carbon::setTestNow('2026-12-02 05:30:00');
        $this->get(route('my-attendance.index'))->assertSee('Absen pulang')->assertSee('Shift malam sejak');
        $this->post(route('my-attendance.check-in'), ['lat' => -6.2, 'lng' => 106.8, 'photo' => self::PHOTO])->assertSessionHas('error');
        $this->post(route('my-attendance.check-out'), ['lat' => -6.2, 'lng' => 106.8, 'photo' => self::PHOTO])->assertSessionHas('success');
        $row = Attendance::where('user_id', $this->tech->id)->firstOrFail();
        $this->assertSame('2026-12-01', $row->date->toDateString());
        $this->assertSame(30, $row->early_minutes);   // jadwal pulang 06:00 keesokan hari
        $this->assertSame(1, Attendance::count());

        // Koreksi manual shift malam: pulang 06:10 = keesokan hari
        $this->actingAs($this->hr)->post(route('hr.attendance.save'), ['user_id' => $this->tech->id, 'date' => '2026-11-30', 'status' => 'present',
            'check_in' => '22:00', 'check_out' => '06:10', 'note' => 'Lupa absen'])->assertSessionHas('success');
        $this->assertSame('2026-12-01 06:10', Attendance::where('user_id', $this->tech->id)->whereDate('date', '2026-11-30')->first()->check_out_at->format('Y-m-d H:i'));
    }

    public function test_payroll_payment_is_locked_and_needs_enough_balance(): void
    {
        $this->employee($this->tech);
        $this->actingAs($this->admin)->post(route('hr.payroll.store'), ['period' => '2026-11']);
        $run = PayrollRun::firstOrFail();
        $this->post(route('hr.payroll.approve', $run))->assertSessionHas('success');
        $bank = BankAccount::create(['bank_name' => 'KAS KECIL', 'account_name' => 'PT', 'account_number' => '2', 'type' => 'cash', 'balance' => 1000, 'is_active' => true]);

        $this->post(route('hr.payroll.pay', $run), ['bank_account_id' => $bank->id, 'paid_at' => '2026-12-01'])->assertSessionHas('error');
        $this->assertSame('approved', $run->fresh()->status);

        $bank->update(['balance' => 100000000]);
        $this->post(route('hr.payroll.pay', $run), ['bank_account_id' => $bank->id, 'paid_at' => '2026-12-01'])->assertSessionHas('success');
        $trx = \App\Models\BankTransaction::findOrFail($run->fresh()->bank_transaction_id);
        $this->delete(route('bank-transactions.destroy', $trx))->assertSessionHas('error');
        $this->assertNotNull($trx->fresh());
    }

    public function test_employee_loan_from_request_to_paid_off_through_payroll(): void
    {
        $this->employee($this->tech, ['base_salary' => 5000000]);
        $loans = app(\App\Services\Hr\LoanService::class);
        $receivable = HrSettings::account('hr_acc_employee_receivable');
        $coa = ChartOfAccount::create(['code' => '1198', 'name' => 'Bank Pinjaman', 'type' => 'asset']);
        $bank = BankAccount::create(['bank_name' => 'BANK UJI', 'account_name' => 'PT', 'account_number' => '9', 'type' => 'bank', 'balance' => 50000000, 'is_active' => true, 'chart_of_account_id' => $coa->id]);

        // 1. Karyawan mengajukan Rp2.500.000 dicicil 3 bulan
        $this->actingAs($this->tech)->post(route('my-loans.store'), ['amount' => 2500000, 'tenor' => 3, 'reason' => 'Biaya sekolah'])->assertSessionHas('success');
        $loan = \App\Models\Hr\EmployeeLoan::firstOrFail();
        $this->assertSame('pending', $loan->status);
        $this->assertEquals(834000, $loan->installment);   // ceil(2.500.000 / 3) dibulatkan ke ribuan
        $this->post(route('my-loans.store'), ['amount' => 100000, 'tenor' => 1, 'reason' => 'x'])->assertSessionHas('error');   // masih ada yang menunggu
        $this->post(route('hr.loans.approve', $loan), [])->assertForbidden();

        // 2. HR menyetujui cicilan Rp1.000.000 mulai gaji November; pencairan oleh administrator
        $this->actingAs($this->hr)->post(route('hr.loans.approve', $loan), ['amount' => 2500000, 'installment' => 1000000, 'start_period' => '2026-11'])->assertSessionHas('success');
        $this->post(route('hr.loans.disburse', $loan), ['bank_account_id' => $bank->id, 'date' => '2026-11-05'])->assertForbidden();
        $this->actingAs($this->admin)->post(route('hr.loans.disburse', $loan), ['bank_account_id' => $bank->id, 'date' => '2026-11-05'])->assertSessionHas('success');
        $loan->refresh();
        $this->assertSame('active', $loan->status);
        $this->assertEquals(47500000, (float) $bank->fresh()->balance);
        $j = JournalItem::where('journal_id', $loan->journal_id)->get();
        $this->assertEquals(2500000, $j->firstWhere('account_id', $receivable)->debit);
        $this->assertEquals(2500000, $j->firstWhere('account_id', $coa->id)->credit);
        $this->assertSame(['2026-12', '2027-01', '2027-02'], array_column($loans->schedule($loan), 'period'));   // rencana mulai bulan berjalan
        $this->delete(route('bank-transactions.destroy', $loan->bank_transaction_id))->assertSessionHas('error');

        // 3. Gaji November memotong cicilan ke-1
        $this->post(route('hr.payroll.store'), ['period' => '2026-11']);
        $run = PayrollRun::where('period', '2026-11')->firstOrFail();
        $line = $run->payslips()->first()->items()->where('code', 'loan_' . $loan->id)->firstOrFail();
        $this->assertEquals(1000000, $line->amount);
        $this->assertStringContainsString('ke-1 (sisa setelah ini Rp 1.500.000)', $line->label);
        $this->post(route('hr.payroll.approve', $run))->assertSessionHas('success');
        $this->assertEquals(1500000, $loan->fresh()->remaining());
        $accrual = JournalItem::where('journal_id', $run->fresh()->accrual_journal_id)->get();
        $this->assertEquals(1000000, $accrual->firstWhere('account_id', $receivable)->credit);

        // 4. Bayar tunai Rp500.000 (melebihi sisa ditolak)
        $this->post(route('hr.loans.payments.store', $loan), ['amount' => 2000000, 'bank_account_id' => $bank->id, 'date' => '2026-11-28'])->assertSessionHas('error');
        $this->post(route('hr.loans.payments.store', $loan), ['amount' => 500000, 'bank_account_id' => $bank->id, 'date' => '2026-11-28', 'note' => 'Bonus'])->assertSessionHas('success');
        $this->assertEquals(1000000, $loan->fresh()->remaining());
        $this->assertEquals(48000000, (float) $bank->fresh()->balance);
        $this->assertSame(['2026-12'], array_column($loans->schedule($loan->fresh()), 'period'));

        // 5. Gaji Desember memotong sisa Rp1.000.000 → LUNAS
        $this->post(route('hr.payroll.store'), ['period' => '2026-12']);
        $dec = PayrollRun::where('period', '2026-12')->firstOrFail();
        $this->post(route('hr.payroll.approve', $dec))->assertSessionHas('success');
        $loan->refresh();
        $this->assertSame('paid_off', $loan->status);
        $this->assertEquals(0, $loan->remaining());
        $this->assertSame([], $loans->schedule($loan));
        $this->get(route('hr.loans.show', $loan))->assertOk()->assertSee('Lunas');

        // 6. Gaji Desember dikembalikan ke draf → pinjaman berjalan lagi dengan sisa Rp1.000.000
        $this->post(route('hr.payroll.reopen', $dec))->assertSessionHas('success');
        $this->assertSame('active', $loan->fresh()->status);
        $this->assertEquals(1000000, $loan->fresh()->remaining());

        $this->get(route('hr.loans.index'))->assertOk()->assertSee($loan->loan_number);
        $this->get(route('hr.loans.show', $loan))->assertOk()->assertSee('Rencana cicilan sampai lunas')->assertSee('LUNAS');
        $this->actingAs($this->tech)->get(route('my-loans.index'))->assertOk()->assertSee('Rp 1.000.000');
    }

    public function test_two_drafts_cannot_deduct_the_same_loan_twice_and_leaving_employee_settles(): void
    {
        $emp = $this->employee($this->tech, ['base_salary' => 5000000]);
        $loans = app(\App\Services\Hr\LoanService::class);
        $bank = BankAccount::create(['bank_name' => 'KAS', 'account_name' => 'PT', 'account_number' => '4', 'type' => 'cash', 'balance' => 10000000, 'is_active' => true]);
        $loan = $loans->request($this->tech, 1500000, 3, 'Motor');
        $loans->approve($this->hr, $loan, 1500000, 1000000, '2026-11');
        $loans->disburse($loan->fresh(), $bank, '2026-11-01', $this->admin);
        $this->actingAs($this->admin);

        // Draf Nov & Des dibuat sebelum ada yang disetujui: Nov potong 1.000.000, Des juga hitung 1.000.000 (sisa saat itu 1.500.000)
        $this->post(route('hr.payroll.store'), ['period' => '2026-11']);
        $this->post(route('hr.payroll.store'), ['period' => '2026-12']);
        [$nov, $dec] = [PayrollRun::where('period', '2026-11')->first(), PayrollRun::where('period', '2026-12')->first()];
        $this->post(route('hr.payroll.approve', $nov))->assertSessionHas('success');
        $this->assertEquals(500000, $loan->fresh()->remaining());

        // Draf Des sudah basi (1.000.000 > sisa 500.000) → ditolak sampai dihitung ulang
        $this->post(route('hr.payroll.approve', $dec))->assertSessionHas('error');
        $this->assertSame('draft', $dec->fresh()->status);
        $this->post(route('hr.payroll.regenerate', $dec));
        $this->assertEquals(500000, $dec->payslips()->first()->items()->where('code', 'loan_' . $loan->id)->value('amount'));
        $this->post(route('hr.payroll.approve', $dec))->assertSessionHas('success');
        $this->assertSame('paid_off', $loan->fresh()->status);

        // Karyawan berhenti di bulan berjalan: seluruh sisa ditagih di gaji terakhir walau cicilan lebih kecil
        $loan2 = $loans->request($this->tech, 3000000, 6, 'Renovasi');
        $loans->approve($this->hr, $loan2, 3000000, 500000, '2027-01');
        $loans->disburse($loan2->fresh(), $bank, '2026-12-01', $this->admin);
        $this->post(route('hr.payroll.reopen', $dec));
        $emp->update(['end_date' => '2026-12-31']);
        $this->get(route('hr.employees.edit', $this->tech))->assertSee('Masih ada pinjaman berjalan');
        $this->post(route('hr.payroll.regenerate', $dec));
        $item = $dec->payslips()->first()->items()->where('code', 'loan_' . $loan2->id)->first();
        $this->assertEquals(3000000, $item->amount);
        $this->assertStringContainsString('Pelunasan pinjaman', $item->label);
    }

    public function test_loan_deduction_never_makes_net_pay_negative_and_api_flow(): void
    {
        $this->employee($this->tech, ['base_salary' => 600000]);
        Sanctum::actingAs($this->tech);
        $this->postJson('/api/v1/admin/hr/loans', ['amount' => 3000000, 'tenor' => 3, 'reason' => 'Darurat'])->assertCreated()->assertJsonPath('data.status', 'pending');
        $loan = \App\Models\Hr\EmployeeLoan::firstOrFail();

        Sanctum::actingAs($this->hr);
        $this->getJson('/api/v1/admin/hr/approvals')->assertOk()->assertJsonPath('data.loans.0.number', $loan->loan_number);
        $this->postJson("/api/v1/admin/hr/approvals/loans/{$loan->id}", ['decision' => 'approve', 'start_period' => '2026-11'])->assertOk();
        $bank = BankAccount::create(['bank_name' => 'KAS', 'account_name' => 'PT', 'account_number' => '3', 'type' => 'cash', 'balance' => 10000000, 'is_active' => true]);
        app(\App\Services\Hr\LoanService::class)->disburse($loan->fresh(), $bank, '2026-11-02', $this->admin);

        $this->actingAs($this->admin, 'web')->post(route('hr.payroll.store'), ['period' => '2026-11']);
        $slip = PayrollRun::firstOrFail()->payslips()->with('items')->firstOrFail();
        $item = $slip->items->firstWhere('code', 'loan_' . $loan->id);
        $this->assertEquals(0, $slip->net_pay);           // gaji 600.000 habis untuk cicilan, tidak minus
        $this->assertEquals(600000, $item->amount);
        $this->assertStringContainsString('dikurangi, gaji tidak cukup', $item->label);

        Sanctum::actingAs($this->tech);
        $this->getJson('/api/v1/admin/hr/loans')->assertOk()->assertJsonPath('data.0.remaining', 3000000)->assertJsonCount(3, 'data.0.schedule');
    }
}
