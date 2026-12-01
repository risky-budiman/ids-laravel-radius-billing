<?php

namespace App\Http\Controllers\Hr;

use App\Http\Controllers\Controller;
use App\Models\Hr\Employee;
use App\Models\Hr\PayrollComponent;
use App\Models\Hr\WorkSchedule;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** Data kepegawaian per akun staf: jabatan, jadwal & mode absen, gaji pokok, tunjangan, BPJS, PTKP. */
class EmployeeController extends Controller
{
    public function index(Request $request)
    {
        $q = trim((string) $request->get('q'));
        $users = User::with('employee.schedule')
            ->whereIn('role', [User::ROLE_ADMINISTRATOR, User::ROLE_ADMIN, User::ROLE_TEKNISI, User::ROLE_KASIR, User::ROLE_SALES, User::ROLE_CS, User::ROLE_HR])
            ->when($q !== '', fn ($w) => $w->where(fn ($x) => $x->where('name', 'like', "%{$q}%")->orWhere('email', 'like', "%{$q}%")))
            ->orderByDesc('is_active')->orderBy('name')->paginate(30)->withQueryString();

        return view('hr.employees.index', ['users' => $users, 'q' => $q, 'roles' => User::STAFF_ROLES]);
    }

    public function edit(User $user)
    {
        abort_unless($user->isEmployeeRole(), 404);
        $employee = $user->employee ?? new Employee(['user_id' => $user->id, 'is_active' => true, 'payroll_enabled' => true,
            'attendance_mode' => $user->isTeknisi() || $user->isSales() ? 'anywhere' : 'office', 'ptkp_status' => 'TK/0',
            'work_schedule_id' => WorkSchedule::value('id'), 'employment_type' => 'permanent']);

        return view('hr.employees.edit', [
            'user' => $user, 'employee' => $employee,
            'schedules' => WorkSchedule::orderBy('name')->get(),
            'components' => PayrollComponent::where('is_active', true)->orderBy('type')->orderBy('name')->get(),
            'amounts' => $employee->exists ? $employee->components->pluck('pivot.amount', 'id') : collect(),
            'activeLoans' => \App\Models\Hr\EmployeeLoan::with('payments')->where('user_id', $user->id)->where('status', 'active')->get(),
        ]);
    }

    public function update(Request $request, User $user)
    {
        abort_unless($user->isEmployeeRole(), 404);
        $employee = $user->employee;
        $data = $request->validate([
            'employee_number' => ['nullable', 'string', 'max:50', Rule::unique('employees', 'employee_number')->ignore($employee?->id)],
            'nik' => 'nullable|string|max:32', 'npwp' => 'nullable|string|max:32', 'phone' => 'nullable|string|max:32',
            'position' => 'nullable|string|max:100', 'department' => 'nullable|string|max:100',
            'employment_type' => ['required', Rule::in(array_keys(Employee::EMPLOYMENT_TYPES))],
            'join_date' => 'nullable|date', 'end_date' => 'nullable|date|after_or_equal:join_date',
            'is_active' => 'boolean', 'work_schedule_id' => 'nullable|exists:work_schedules,id',
            'attendance_mode' => ['required', Rule::in(array_keys(Employee::ATTENDANCE_MODES))],
            'base_salary' => 'required|numeric|min:0', 'overtime_rate' => 'nullable|numeric|min:0',
            'ptkp_status' => ['required', Rule::in(Employee::PTKP)],
            'bpjs_kesehatan' => 'boolean', 'bpjs_ketenagakerjaan' => 'boolean', 'bpjs_wage' => 'nullable|numeric|min:0',
            'payroll_enabled' => 'boolean', 'notes' => 'nullable|string|max:2000',
            'components' => 'array', 'components.*' => 'nullable|numeric|min:0',
        ]);
        foreach (['is_active', 'bpjs_kesehatan', 'bpjs_ketenagakerjaan', 'payroll_enabled'] as $flag) {
            $data[$flag] = $request->boolean($flag);
        }
        $components = collect($data['components'] ?? [])->filter(fn ($v) => (float) $v > 0)
            ->only(PayrollComponent::pluck('id')->all())->map(fn ($v) => ['amount' => (float) $v]);
        unset($data['components']);

        $employee = Employee::updateOrCreate(['user_id' => $user->id], $data);
        $employee->components()->sync($components->all());

        return redirect()->route('hr.employees.index')->with('success', "Data kepegawaian {$user->name} disimpan.");
    }
}
