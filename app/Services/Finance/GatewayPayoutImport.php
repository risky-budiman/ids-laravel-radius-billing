<?php

namespace App\Services\Finance;

use App\Models\BankAccount;
use App\Models\GatewayTransaction;
use App\Models\User;
use PhpOffice\PhpSpreadsheet\IOFactory;

/**
 * Impor Laporan Payout/Settlement gateway (CSV/Excel dari dashboard): biaya estimasi per pembayaran diganti biaya
 * ASLI (gross − bersih, atau kolom biaya), dan — bila dipilih — pembayaran di laporan dicatat sebagai payout ke bank.
 * Kolom dikenali dari judulnya; admin bisa mengganti pemetaan di pratinjau.
 */
class GatewayPayoutImport
{
    /** Kata kunci judul kolom per isian (huruf kecil). */
    public const FIELDS = [
        'order_id' => ['order id', 'order_id', 'orderid', 'merchant order', 'id pesanan', 'external id', 'external_id', 'merchantorderid'],
        'gross' => ['gross amount', 'gross', 'transaction amount', 'amount', 'nominal', 'jumlah'],
        'net' => ['net amount', 'nett', 'net', 'settlement amount', 'payout amount', 'amount received', 'diterima', 'bersih'],
        'fee' => ['total fee', 'mdr', 'fee', 'biaya'],
        'date' => ['settlement time', 'settlement date', 'payout date', 'tanggal settlement', 'settled', 'transaction time', 'date', 'tanggal'],
    ];

    public function __construct(private GatewayLedgerService $ledger)
    {
    }

    /** @return array{headers: array<int, string>, rows: array<int, array<int, mixed>>} */
    public function read(string $path): array
    {
        if (in_array(strtolower(pathinfo($path, PATHINFO_EXTENSION)), ['csv', 'txt'], true)) {
            // Pemisah ditentukan dari baris judul (yang memuat "order"), bukan dari baris pertama: laporan bisa diawali
            // keterangan seperti "Merchant: PT …" yang membuat deteksi otomatis memilih ":".
            $delimiter = ',';
            foreach (array_slice(file($path, FILE_IGNORE_NEW_LINES) ?: [], 0, 50) as $line) {
                if (stripos($line, 'order') !== false) {
                    $counts = [',' => substr_count($line, ','), ';' => substr_count($line, ';'), "\t" => substr_count($line, "\t")];
                    arsort($counts);
                    $delimiter = (string) array_key_first($counts);
                    break;
                }
            }
            // Dibaca sebagai teks mentah: pembaca spreadsheet mengubah "200.000" (ribuan ala Indonesia) menjadi 200
            $sheet = [];
            if (($fh = fopen($path, 'r')) !== false) {
                while (($row = fgetcsv($fh, 0, $delimiter, '"', '\\')) !== false) {
                    $sheet[] = array_map(fn ($c) => $c === null ? null : trim(preg_replace('/^\xEF\xBB\xBF/', '', (string) $c)), $row);
                }
                fclose($fh);
            }
        } else {
            $sheet = IOFactory::load($path)->getActiveSheet()->toArray(null, true, false, false);
        }
        foreach ($sheet as $i => $row) {
            $cells = array_map(fn ($c) => mb_strtolower(trim((string) $c)), $row);
            if (count(array_filter($cells)) >= 3 && $this->guessColumn($cells, self::FIELDS['order_id']) !== null) {
                $rows = array_values(array_filter(array_slice($sheet, $i + 1), fn ($r) => count(array_filter($r, fn ($c) => trim((string) $c) !== '')) >= 2));

                return ['headers' => array_map(fn ($c) => trim((string) $c), $row), 'rows' => $rows];
            }
        }

        return ['headers' => [], 'rows' => []];
    }

    /** @return array<string, ?int> isian => indeks kolom */
    public function autoMap(array $headers): array
    {
        $lower = array_map(fn ($h) => mb_strtolower($h), $headers);
        $map = [];
        $taken = [];
        foreach (['order_id', 'net', 'gross', 'fee', 'date'] as $field) {
            $map[$field] = $this->guessColumn($lower, self::FIELDS[$field], $taken);
            if ($map[$field] !== null) {
                $taken[] = $map[$field];
            }
        }

        return $map;
    }

    /**
     * Terapkan: koreksi biaya per pembayaran yang dikenali, lalu (opsional) catat payout ke rekening.
     *
     * @return array{rows: int, matched: int, corrected: int, fee_diff: float, not_found: array<int, string>, payout: float, payout_count: int}
     */
    public function apply(string $provider, array $rows, array $map, ?BankAccount $payoutTo, ?string $payoutDate, ?User $by): array
    {
        $result = ['rows' => 0, 'matched' => 0, 'corrected' => 0, 'fee_diff' => 0.0, 'not_found' => [], 'payout' => 0.0, 'payout_count' => 0];
        $toSettle = collect();
        foreach ($rows as $row) {
            $orderId = trim((string) ($row[$map['order_id']] ?? ''));
            if ($orderId === '') {
                continue;
            }
            $result['rows']++;
            $payment = GatewayTransaction::where('provider', $provider)->where('type', 'payment')->where('external_id', $orderId)->first();
            if (! $payment) {
                $result['not_found'][] = $orderId;
                continue;
            }
            $result['matched']++;
            $gross = $this->money($row[$map['gross'] ?? -1] ?? null) ?? $payment->amount;
            $net = $this->money($row[$map['net'] ?? -1] ?? null);
            $fee = $net !== null ? round($gross - $net, 2) : $this->money($row[$map['fee'] ?? -1] ?? null);
            if ($fee !== null && $fee >= 0) {
                $diff = $this->ledger->correctFee($payment, $fee, $by);
                if ($diff != 0) {
                    $result['corrected']++;
                    $result['fee_diff'] += $diff;
                }
            }
            if ($payoutTo && $payment->payout_id === null) {
                $toSettle->push($payment->fresh());
            }
        }
        if ($payoutTo && $toSettle->isNotEmpty()) {
            $amount = round($toSettle->sum(fn ($p) => $this->ledger->netOf($p)), 2);
            if ($amount > 0) {
                $this->ledger->withdraw($provider, $payoutTo, $amount, 0, $payoutDate ?: now()->toDateString(), 'PAYOUT-IMPORT-' . now()->format('YmdHis'), $by, null, $toSettle);
                $result['payout'] = $amount;
                $result['payout_count'] = $toSettle->count();
            }
        }

        return $result;
    }

    /** "1.050", "1,050.00", "Rp 4.440", 4440 → float */
    public function money(mixed $v): ?float
    {
        if ($v === null || $v === '') {
            return null;
        }
        if (is_int($v) || is_float($v)) {
            return (float) $v;   // dari Excel: sudah angka
        }
        // Teks: "200.000" = dua ratus ribu (titik ribuan), "148950.00" / "1.050,50" = desimal 2 digit
        $s = preg_replace('/[^\d,.\-]/', '', (string) $v);
        if ($s === '' || $s === '-') {
            return null;
        }
        // Pemisah desimal = tanda terakhir bila diikuti 1–2 digit
        if (preg_match('/[.,](\d{1,2})$/', $s, $m) && substr_count($s, '.') + substr_count($s, ',') >= 1 && strlen($m[1]) <= 2) {
            $int = preg_replace('/[.,]/', '', substr($s, 0, -strlen($m[0])));

            return (float) ($int . '.' . $m[1]);
        }

        return (float) preg_replace('/[.,]/', '', $s);
    }

    private function guessColumn(array $lowerHeaders, array $keywords, array $exclude = []): ?int
    {
        foreach ($keywords as $k) {                       // judul persis dulu
            foreach ($lowerHeaders as $i => $h) {
                if (! in_array($i, $exclude, true) && $h === $k) {
                    return $i;
                }
            }
        }
        foreach ($keywords as $k) {                       // lalu mengandung kata kunci
            foreach ($lowerHeaders as $i => $h) {
                if (! in_array($i, $exclude, true) && $h !== '' && str_contains($h, $k)) {
                    return $i;
                }
            }
        }

        return null;
    }
}
