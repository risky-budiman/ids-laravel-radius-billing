<?php

namespace App\Http\Controllers;

use App\Models\ActivityLog;
use App\Models\Customer;
use App\Models\Invoice;
use App\Services\LateFeeService;
use App\Services\OptionalFeatures;
use App\Services\RadiusSessionLock;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Pengaturan › Fitur Opsional (administrator): denda keterlambatan, gabung invoice, stop tagihan isolir,
 * dan kunci sesi RADIUS. Semua bawaan nonaktif.
 */
class OptionalFeaturesController extends Controller
{
    public function index(LateFeeService $lateFees, RadiusSessionLock $locks)
    {
        $lateFee = OptionalFeatures::lateFee();
        $lateFeeCandidates = OptionalFeatures::enabled(OptionalFeatures::LATE_FEE) ? $lateFees->candidates()->count() : null;

        return view('settings.optional-features', [
            'enabled' => collect(OptionalFeatures::FEATURES)->mapWithKeys(fn ($f) => [$f => OptionalFeatures::enabled($f)])->all(),
            'lateFee' => $lateFee,
            'lateFeeCandidates' => $lateFeeCandidates,
            'lateFeeTotal' => Invoice::where('late_fee', '>', 0)->sum('late_fee'),
            'mergeCandidates' => Customer::whereHas('invoices', fn ($q) => $q->recurringBill()->where('status', 'unpaid'), '>=', 2)->count(),
            'mergedCount' => Invoice::where('status', Invoice::STATUS_MERGED)->count(),
            'suspendedCount' => Customer::where('status', Customer::STATUS_SUSPENDED)->count(),
            'lockMinutes' => OptionalFeatures::sessionLockMinutes(),
            'activeLocks' => $locks->active(),
            'administratorCount' => \App\Models\User::where('role', \App\Models\User::ROLE_ADMINISTRATOR)->where('is_active', true)->count(),
            'pendingCashRequests' => \App\Models\BankTransactionChangeRequest::pending()->count(),
        ]);
    }

    public function update(Request $request, string $feature, RadiusSessionLock $locks)
    {
        abort_unless(in_array($feature, OptionalFeatures::FEATURES, true), 404);

        $rules = ['enabled' => 'required|boolean'];
        if ($feature === OptionalFeatures::LATE_FEE) {
            $rules += [
                'late_fee_type' => ['required', Rule::in(['flat', 'percent'])],
                'late_fee_value' => ['required', 'numeric', 'min:0', $request->input('late_fee_type') === 'percent' ? 'max:' . OptionalFeatures::LATE_FEE_MAX_PERCENT : 'max:100000000'],
                'late_fee_after_days' => 'required|integer|min:0|max:' . OptionalFeatures::LATE_FEE_MAX_DAYS,
            ];
        }
        if ($feature === OptionalFeatures::SESSION_LOCK) {
            $rules['session_lock_minutes'] = 'required|integer|min:' . OptionalFeatures::SESSION_LOCK_MIN_MINUTES . '|max:' . OptionalFeatures::SESSION_LOCK_MAX_MINUTES;
        }
        $data = $request->validate($rules, [], [
            'late_fee_value' => 'besar denda', 'late_fee_after_days' => 'hari setelah jatuh tempo', 'session_lock_minutes' => 'lama kunci',
        ]);
        $on = (bool) $data['enabled'];

        if ($feature === OptionalFeatures::LATE_FEE) {
            if ($on && (float) $data['late_fee_value'] <= 0) {
                return back()->withInput()->withErrors(['late_fee_value' => 'Isi besar denda lebih dari 0 untuk mengaktifkan denda.']);
            }
            OptionalFeatures::set('late_fee_type', $data['late_fee_type']);
            OptionalFeatures::set('late_fee_value', (string) $data['late_fee_value']);
            OptionalFeatures::set('late_fee_after_days', (string) $data['late_fee_after_days']);
        }
        if ($feature === OptionalFeatures::SESSION_LOCK) {
            OptionalFeatures::set('session_lock_minutes', (string) $data['session_lock_minutes']);
        }

        // Persetujuan kas butuh pemeriksa: pengajuan administrator harus disetujui administrator LAIN
        if ($on && $feature === OptionalFeatures::CASH_APPROVAL && ! OptionalFeatures::enabled($feature)
            && \App\Models\User::where('role', \App\Models\User::ROLE_ADMINISTRATOR)->where('is_active', true)->count() < 2) {
            return back()->withErrors(['enabled' => 'Persetujuan kas butuh minimal 2 akun Administrator aktif (yang mengajukan tidak bisa menyetujui sendiri).']);
        }
        $was = OptionalFeatures::enabled($feature);
        if ($was !== $on) {
            OptionalFeatures::setEnabled($feature, $on);
            ActivityLog::log("feature_{$feature}_" . ($on ? 'enabled' : 'disabled'), 'Fitur opsional ' . self::label($feature) . ' ' . ($on ? 'DIAKTIFKAN' : 'DINONAKTIFKAN') . '.');
        }
        $released = (! $on && $feature === OptionalFeatures::SESSION_LOCK) ? $locks->releaseAll() : 0;

        $msg = self::label($feature) . ($on ? ' aktif.' : ' nonaktif.')
            . ($was === $on ? ' Pengaturan disimpan.' : '')
            . ($released ? " {$released} kunci sesi dilepas." : '');

        return redirect()->route('settings.features', ['#' . $feature])->with('success', $msg);
    }

    /** Lepas satu kunci sesi secara manual. */
    public function releaseLock(Request $request, RadiusSessionLock $locks)
    {
        $username = (string) $request->validate(['username' => 'required|string|max:255'])['username'];
        $locks->release($username);
        ActivityLog::log('session_unlocked', "Kunci login PPPoE {$username} dilepas manual.");

        return redirect()->route('settings.features', ['#session_lock'])->with('success', "Kunci login {$username} dilepas.");
    }

    public static function label(string $feature): string
    {
        return [
            OptionalFeatures::LATE_FEE => 'Denda keterlambatan',
            OptionalFeatures::MERGE_INVOICE => 'Gabung invoice',
            OptionalFeatures::SKIP_SUSPENDED => 'Stop tagihan isolir',
            OptionalFeatures::SESSION_LOCK => 'Kunci sesi',
            OptionalFeatures::CASH_APPROVAL => 'Persetujuan kas',
        ][$feature] ?? $feature;
    }
}
