<?php

namespace App\Http\Controllers\Hr;

use App\Http\Controllers\Controller;
use App\Models\ActivityLog;
use App\Models\ChartOfAccount;
use App\Models\Hr\Holiday;
use App\Models\Hr\LeaveType;
use App\Models\Hr\OfficeLocation;
use App\Models\Hr\PayrollComponent;
use App\Models\Hr\WorkSchedule;
use App\Services\Hr\HrSettings;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** Pengaturan Kepegawaian: aturan absensi & potongan, BPJS, PPh 21, akun jurnal, jadwal, lokasi kantor, jenis cuti, komponen gaji, hari libur. */
class SettingsController extends Controller
{
    use NormalizesTimes;

    public function index(Request $request)
    {
        $year = (int) $request->get('year', now()->year);

        return view('hr.settings', [
            'tab' => $request->get('tab', 'rules'),
            'values' => collect(HrSettings::DEFAULTS)->mapWithKeys(fn ($v, $k) => [$k => HrSettings::get($k)]),
            'accounts' => ChartOfAccount::where('is_active', true)->orderBy('code')->get(['id', 'code', 'name', 'type']),
            'accountValues' => collect(HrSettings::ACCOUNT_KEYS)->mapWithKeys(fn ($l, $k) => [$k => HrSettings::account($k)]),
            'schedules' => WorkSchedule::orderBy('name')->get(),
            'offices' => OfficeLocation::orderBy('name')->get(),
            'leaveTypes' => LeaveType::orderBy('id')->get(),
            'components' => PayrollComponent::orderBy('type')->orderBy('name')->get(),
            'holidays' => Holiday::whereYear('date', $year)->orderBy('date')->get(),
            'year' => $year,
        ]);
    }

    public function update(Request $request)
    {
        $data = $request->validate([
            'hr_late_deduction_mode' => 'required|in:none,per_occurrence,per_minute',
            'hr_late_deduction_amount' => 'required|numeric|min:0',
            'hr_overtime_mode' => 'required|in:kepmen,flat',
            'hr_overtime_flat_rate' => 'required|numeric|min:0',
            'hr_bpjs_kes_company' => 'required|numeric|min:0|max:100', 'hr_bpjs_kes_employee' => 'required|numeric|min:0|max:100',
            'hr_bpjs_kes_cap' => 'required|numeric|min:0',
            'hr_bpjs_jht_company' => 'required|numeric|min:0|max:100', 'hr_bpjs_jht_employee' => 'required|numeric|min:0|max:100',
            'hr_bpjs_jp_company' => 'required|numeric|min:0|max:100', 'hr_bpjs_jp_employee' => 'required|numeric|min:0|max:100',
            'hr_bpjs_jp_cap' => 'required|numeric|min:0',
            'hr_bpjs_jkk' => 'required|numeric|min:0|max:100', 'hr_bpjs_jkm' => 'required|numeric|min:0|max:100',
            'accounts' => 'array', 'accounts.*' => 'nullable|exists:chart_of_accounts,id',
        ]);
        foreach (['hr_selfie_required', 'hr_auto_absent', 'hr_absent_deduction', 'hr_include_sales_commission', 'hr_pph21_enabled'] as $flag) {
            $data[$flag] = $request->boolean($flag) ? '1' : '0';
        }
        foreach (array_keys(HrSettings::ACCOUNT_KEYS) as $key) {
            if (! empty($data['accounts'][$key])) {
                $data[$key] = $data['accounts'][$key];
            }
        }
        unset($data['accounts']);
        HrSettings::set($data);

        return back()->with('success', 'Pengaturan kepegawaian disimpan.');
    }

    // ---- Jadwal kerja
    public function saveSchedule(Request $request, ?WorkSchedule $schedule = null)
    {
        $this->normalizeTimes($request, ['check_in', 'check_out']);
        $data = $request->validate([
            'name' => 'required|string|max:100', 'check_in' => 'required|date_format:H:i', 'check_out' => 'required|date_format:H:i',
            'late_tolerance' => 'required|integer|min:0|max:240', 'work_days' => 'required|array|min:1', 'work_days.*' => 'integer|between:1,7',
        ], $this->timeMessages() + ['work_days.required' => 'Pilih minimal satu hari kerja.'], $this->timeAttributes());
        $data['work_days'] = array_values(array_unique(array_map('intval', $data['work_days'])));
        $schedule && $schedule->exists ? $schedule->update($data) : WorkSchedule::create($data);

        return $this->back('schedules', 'Jadwal kerja disimpan.');
    }

    public function deleteSchedule(WorkSchedule $schedule)
    {
        if (\App\Models\Hr\Employee::where('work_schedule_id', $schedule->id)->exists()) {
            return $this->back('schedules', 'Jadwal masih dipakai karyawan.', 'error');
        }
        $schedule->delete();

        return $this->back('schedules', 'Jadwal dihapus.');
    }

    // ---- Lokasi kantor
    public function saveOffice(Request $request, ?OfficeLocation $office = null)
    {
        $data = $request->validate([
            'name' => 'required|string|max:100', 'latitude' => 'required|numeric|between:-90,90', 'longitude' => 'required|numeric|between:-180,180',
            'radius' => 'required|integer|min:10|max:5000',
        ]);
        $data['is_active'] = $request->boolean('is_active', true);
        $office && $office->exists ? $office->update($data) : OfficeLocation::create($data);

        return $this->back('offices', 'Lokasi kantor disimpan.');
    }

    public function deleteOffice(OfficeLocation $office)
    {
        $office->delete();

        return $this->back('offices', 'Lokasi kantor dihapus.');
    }

    // ---- Jenis cuti/izin
    public function saveLeaveType(Request $request, ?LeaveType $leaveType = null)
    {
        $data = $request->validate([
            'name' => 'required|string|max:100',
            'code' => ['required', 'string', 'max:10', Rule::unique('leave_types', 'code')->ignore($leaveType?->id)],
            'attendance_status' => ['required', Rule::in(array_keys(LeaveType::ATTENDANCE_STATUSES))],
            'annual_quota' => 'nullable|integer|min:0|max:366',
        ]);
        foreach (['is_paid', 'requires_attachment', 'is_active'] as $flag) {
            $data[$flag] = $request->boolean($flag);
        }
        $leaveType && $leaveType->exists ? $leaveType->update($data) : LeaveType::create($data);

        return $this->back('leave-types', 'Jenis cuti/izin disimpan.');
    }

    // ---- Komponen gaji
    public function saveComponent(Request $request, ?PayrollComponent $component = null)
    {
        $data = $request->validate([
            'name' => 'required|string|max:100', 'type' => 'required|in:earning,deduction',
            'calculation' => ['required', Rule::in(array_keys(PayrollComponent::CALCULATIONS))],
        ]);
        foreach (['is_taxable', 'in_overtime_base', 'is_active'] as $flag) {
            $data[$flag] = $request->boolean($flag);
        }
        if ($data['type'] === 'deduction') {
            $data['calculation'] = 'fixed';
            $data['is_taxable'] = $data['in_overtime_base'] = false;
        }
        $component && $component->exists ? $component->update($data) : PayrollComponent::create($data);

        return $this->back('components', 'Komponen gaji disimpan.');
    }

    // ---- Hari libur
    public function saveHoliday(Request $request)
    {
        $data = $request->validate(['date' => 'required|date|unique:holidays,date', 'name' => 'required|string|max:100']);
        Holiday::create($data);
        ActivityLog::log('holiday_added', "Menambah hari libur {$data['date']}: {$data['name']}");

        return $this->back('holidays', 'Hari libur ditambahkan.');
    }

    public function deleteHoliday(Holiday $holiday)
    {
        $holiday->delete();

        return $this->back('holidays', 'Hari libur dihapus.');
    }

    private function back(string $tab, string $message, string $type = 'success')
    {
        return redirect()->route('hr.settings', ['tab' => $tab])->with($type, $message);
    }
}
