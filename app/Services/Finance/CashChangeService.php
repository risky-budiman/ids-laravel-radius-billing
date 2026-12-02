<?php

namespace App\Services\Finance;

use App\Models\ActivityLog;
use App\Models\BankTransaction;
use App\Models\BankTransactionChangeRequest as ChangeRequest;
use App\Models\Journal;
use App\Models\User;
use App\Services\AccountingService;
use App\Services\OptionalFeatures;
use Carbon\Carbon;
use DomainException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Ubah & hapus transaksi Kas & Bank. Tanpa Persetujuan kas: administrator langsung menerapkan. Dengan Persetujuan kas
 * (Pengaturan › Fitur Opsional): administrator atau Finance mengajukan dengan alasan, administrator LAIN menyetujui,
 * baru saldo & jurnal berubah. Pemeriksaan (gaji, pinjaman, tutup buku, transfer) dijalankan saat diajukan dan
 * diulang saat disetujui.
 */
class CashChangeService
{
    public static function approvalEnabled(): bool
    {
        return OptionalFeatures::enabled(OptionalFeatures::CASH_APPROVAL);
    }

    /** Boleh membuka form ubah / mengirim ubah-hapus (langsung atau sebagai pengajuan). */
    public static function canChange(User $user): bool
    {
        return $user->isAdministrator() || (self::approvalEnabled() && $user->isFinance());
    }

    public static function canReview(User $user, ChangeRequest $request): bool
    {
        return $user->isAdministrator() && $user->id !== (int) $request->requested_by && $request->status === ChangeRequest::PENDING;
    }

    /** Alasan transaksi tidak boleh diubah/dihapus (null = boleh). $data = nilai baru untuk ubah, null untuk hapus/buka form. */
    public function blockReason(BankTransaction $trx, ?array $data = null, bool $deleting = false): ?string
    {
        if ($run = \App\Models\Hr\PayrollRun::where('bank_transaction_id', $trx->id)->first()) {
            return "Mutasi ini adalah pembayaran gaji {$run->label()} (jurnal PAYROLL-PAY-{$run->period}). Tidak bisa diubah/dihapus di sini.";
        }
        $loanRef = \App\Models\Hr\EmployeeLoan::where('bank_transaction_id', $trx->id)->value('loan_number')
            ?? \App\Models\Hr\EmployeeLoanPayment::where('bank_transaction_id', $trx->id)->first()?->loan?->loan_number;
        if ($loanRef) {
            return "Mutasi ini bagian dari pinjaman karyawan {$loanRef}. Tidak bisa diubah/dihapus di sini.";
        }

        $partner = $trx->transferPartner();
        if ($locked = $this->lockedPeriodMessage($trx->transaction_date, $data['transaction_date'] ?? null, $deleting ? $partner?->transaction_date : null)) {
            return $locked;
        }
        if ($data !== null && $partner && (round((float) $data['amount'], 2) !== round((float) $trx->amount, 2)
            || Carbon::parse($data['transaction_date'])->format('Y-m-d H:i') !== $trx->transaction_date?->format('Y-m-d H:i')
            || ! empty($data['chart_of_account_id']))) {
            return 'Ini transaksi transfer antar rekening: nominal, tanggal & akun tidak bisa diubah dari satu sisi. Hapus transfernya lalu buat ulang.';
        }

        return null;
    }

    public function pendingFor(BankTransaction $trx): ?ChangeRequest
    {
        return ChangeRequest::pending()->where('bank_transaction_id', $trx->id)->with('requester')->first();
    }

    /** Ajukan perubahan (Persetujuan kas aktif). */
    public function request(BankTransaction $trx, string $action, ?array $data, string $reason, User $by): ChangeRequest
    {
        if ($this->pendingFor($trx)) {
            throw new DomainException('Transaksi ini sudah punya pengajuan yang menunggu persetujuan. Batalkan pengajuan itu dulu bila ingin mengganti.');
        }
        if ($block = $this->blockReason($trx, $data, $action === 'delete')) {
            throw new DomainException($block);
        }

        $req = ChangeRequest::create([
            'bank_transaction_id' => $trx->id, 'action' => $action, 'payload' => $action === 'edit' ? $data : null,
            'snapshot' => $this->snapshot($trx), 'base_updated_at' => $trx->updated_at, 'reason' => $reason,
            'status' => ChangeRequest::PENDING, 'requested_by' => $by->id,
        ]);
        ActivityLog::log('cash_change_requested', ($action === 'delete' ? 'Pengajuan HAPUS' : 'Pengajuan UBAH') . " transaksi TRX-{$trx->id}: {$reason}", $trx,
            ['request_id' => $req->id, 'new' => $req->payload]);

        return $req;
    }

    public function approve(ChangeRequest $req, User $by, ?string $note = null): void
    {
        DB::transaction(function () use ($req, $by, $note) {
            $req = ChangeRequest::lockForUpdate()->findOrFail($req->id);
            if (! self::canReview($by, $req)) {
                throw new DomainException($req->status !== ChangeRequest::PENDING ? 'Pengajuan ini sudah diproses.'
                    : 'Pengajuan harus disetujui administrator lain, bukan yang mengajukan.');
            }
            $trx = BankTransaction::lockForUpdate()->find($req->bank_transaction_id);
            if (! $trx) {
                throw new DomainException('Transaksinya sudah tidak ada. Tolak pengajuan ini.');
            }
            if ($req->base_updated_at && $trx->updated_at && ! $trx->updated_at->equalTo($req->base_updated_at)) {
                throw new DomainException('Transaksi sudah berubah setelah diajukan. Tolak pengajuan ini dan minta diajukan ulang.');
            }
            if ($block = $this->blockReason($trx, $req->action === 'edit' ? $req->payload : null, $req->action === 'delete')) {
                throw new DomainException($block);
            }

            $req->action === 'delete' ? $this->applyDelete($trx) : $this->applyUpdate($trx, $req->payload);
            $req->update(['status' => ChangeRequest::APPROVED, 'reviewed_by' => $by->id, 'reviewed_at' => now(), 'review_note' => $note]);
            ActivityLog::log('cash_change_approved', 'Disetujui: ' . ($req->action === 'delete' ? 'hapus' : 'ubah') . " transaksi TRX-{$req->bank_transaction_id} (diajukan {$req->requester?->name})",
                null, ['request_id' => $req->id]);
        });
    }

    public function reject(ChangeRequest $req, User $by, ?string $note): void
    {
        if (! self::canReview($by, $req)) {
            throw new DomainException($req->status !== ChangeRequest::PENDING ? 'Pengajuan ini sudah diproses.' : 'Hanya administrator lain yang bisa menolak.');
        }
        $req->update(['status' => ChangeRequest::REJECTED, 'reviewed_by' => $by->id, 'reviewed_at' => now(), 'review_note' => $note]);
        ActivityLog::log('cash_change_rejected', "Ditolak: pengajuan transaksi TRX-{$req->bank_transaction_id}" . ($note ? " ({$note})" : ''), null, ['request_id' => $req->id]);
    }

    /** Pengaju membatalkan pengajuannya sendiri (administrator lain juga boleh, mis. bila pengaju sudah keluar). */
    public function cancel(ChangeRequest $req, User $by): void
    {
        if ($req->status !== ChangeRequest::PENDING || ($by->id !== (int) $req->requested_by && ! $by->isAdministrator())) {
            throw new DomainException('Pengajuan ini tidak bisa dibatalkan.');
        }
        $req->update(['status' => ChangeRequest::CANCELLED, 'reviewed_by' => $by->id, 'reviewed_at' => now()]);
    }

    public function applyUpdate(BankTransaction $trx, array $data): void
    {
        DB::transaction(function () use ($trx, $data) {
            $trx->updateBalance(true);
            Journal::where('reference', 'TRX-' . $trx->id)->delete();

            $trx->update([
                'description' => $data['description'],
                'amount' => $data['amount'],
                'transaction_date' => $data['transaction_date'],
                'reference_number' => $data['reference_number'] ?? null,
                'chart_of_account_id' => $data['chart_of_account_id'] ?? null,
            ]);

            $trx->refresh();
            $trx->updateBalance();
            try {
                (new AccountingService())->recordBankTransaction($trx);
            } catch (\Exception $e) {
                Log::error("Re-journal failed for TRX-{$trx->id}: " . $e->getMessage());
            }
        });
    }

    /** Hapus transaksi beserta pasangan transfernya; saldo & jurnal dikoreksi oleh event model. */
    public function applyDelete(BankTransaction $trx): void
    {
        DB::transaction(function () use ($trx) {
            if ($trx->related_transaction_id && ($related = BankTransaction::find($trx->related_transaction_id))) {
                $related->delete();
            }
            $trx->delete();
        });
    }

    private function snapshot(BankTransaction $trx): array
    {
        return [
            'account' => trim(($trx->bankAccount?->bank_name ?? '') . ' ' . ($trx->bankAccount?->account_name ?? '')),
            'type' => $trx->type,
            'description' => $trx->description,
            'amount' => (float) $trx->amount,
            'transaction_date' => $trx->transaction_date?->format('Y-m-d H:i'),
            'reference_number' => $trx->reference_number,
            'chart_of_account_id' => $trx->chart_of_account_id,
            'category' => $trx->category ? "{$trx->category->code} - {$trx->category->name}" : null,
        ];
    }

    /**
     * Transaksi di periode yang sudah tutup buku tidak boleh diubah/dihapus: jurnalnya tidak bisa dibuat ulang di periode
     * terkunci (dulu jurnal lama terhapus dan tidak terganti, sehingga laporan periode itu berubah diam-diam).
     */
    public function lockedPeriodMessage(...$dates): ?string
    {
        foreach (array_filter($dates) as $date) {
            if (is_accounting_locked($date)) {
                return 'Periode ' . Carbon::parse($date)->locale('id')->translatedFormat('F Y') . ' sudah tutup buku. '
                    . 'Buka periode itu dulu di Akuntansi › Tutup Buku, ubah transaksinya, lalu tutup kembali.';
            }
        }

        return null;
    }
}
