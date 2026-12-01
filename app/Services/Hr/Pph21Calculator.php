<?php

namespace App\Services\Hr;

/**
 * PPh 21 pegawai tetap (PP 58/2023, PMK 168/2023):
 *  - Januari–November: Tarif Efektif Rata-rata (TER) bulanan × penghasilan bruto sebulan.
 *  - Desember / bulan terakhir bekerja: PPh setahun (tarif Pasal 17) dikurangi PPh yang sudah dipotong Jan–Nov.
 * Tabel di bawah disalin dari lampiran PP 58/2023 — bila ada perubahan peraturan, perbarui di sini.
 */
class Pph21Calculator
{
    /** Kategori TER menurut status PTKP. */
    public const CATEGORY = [
        'TK/0' => 'A', 'TK/1' => 'A', 'K/0' => 'A',
        'TK/2' => 'B', 'TK/3' => 'B', 'K/1' => 'B', 'K/2' => 'B',
        'K/3' => 'C',
    ];

    /** PTKP setahun. */
    public const PTKP = [
        'TK/0' => 54000000, 'TK/1' => 58500000, 'TK/2' => 63000000, 'TK/3' => 67500000,
        'K/0' => 58500000, 'K/1' => 63000000, 'K/2' => 67500000, 'K/3' => 72000000,
    ];

    /** [batas atas bruto bulanan, tarif %]; baris terakhir tanpa batas. */
    public const TER = [
        'A' => [
            [5400000, 0], [5650000, 0.25], [5950000, 0.5], [6300000, 0.75], [6750000, 1], [7500000, 1.25], [8550000, 1.5], [9650000, 1.75],
            [10050000, 2], [10350000, 2.25], [10700000, 2.5], [11050000, 3], [11600000, 3.5], [12500000, 4], [13750000, 5], [15100000, 6],
            [16950000, 7], [19750000, 8], [24150000, 9], [26450000, 10], [28000000, 11], [30050000, 12], [32400000, 13], [35400000, 14],
            [39100000, 15], [43850000, 16], [47800000, 17], [51400000, 18], [56300000, 19], [62200000, 20], [68600000, 21], [77500000, 22],
            [89000000, 23], [103000000, 24], [125000000, 25], [157000000, 26], [206000000, 27], [337000000, 28], [454000000, 29],
            [550000000, 30], [695000000, 31], [910000000, 32], [1400000000, 33], [PHP_INT_MAX, 34],
        ],
        'B' => [
            [6200000, 0], [6500000, 0.25], [6850000, 0.5], [7300000, 0.75], [9200000, 1], [10750000, 1.5], [11250000, 2], [11600000, 2.5],
            [12600000, 3], [13600000, 4], [14950000, 5], [16400000, 6], [18450000, 7], [21850000, 8], [26000000, 9], [27700000, 10],
            [29350000, 11], [31450000, 12], [33950000, 13], [37100000, 14], [41100000, 15], [45800000, 16], [49500000, 17], [53800000, 18],
            [58500000, 19], [64000000, 20], [71000000, 21], [80000000, 22], [93000000, 23], [109000000, 24], [129000000, 25],
            [163000000, 26], [211000000, 27], [374000000, 28], [459000000, 29], [555000000, 30], [704000000, 31], [957000000, 32],
            [1405000000, 33], [PHP_INT_MAX, 34],
        ],
        'C' => [
            [6600000, 0], [6950000, 0.25], [7350000, 0.5], [7800000, 0.75], [8850000, 1], [9800000, 1.25], [10950000, 1.5], [11200000, 1.75],
            [12050000, 2], [12950000, 3], [14150000, 4], [15550000, 5], [17050000, 6], [19500000, 7], [22700000, 8], [26600000, 9],
            [28100000, 10], [30100000, 11], [32600000, 12], [35400000, 13], [38900000, 14], [43000000, 15], [47400000, 16], [51200000, 17],
            [55800000, 18], [60400000, 19], [66700000, 20], [74500000, 21], [83200000, 22], [95600000, 23], [110000000, 24],
            [134000000, 25], [169000000, 26], [221000000, 27], [390000000, 28], [463000000, 29], [561000000, 30], [709000000, 31],
            [965000000, 32], [1419000000, 33], [PHP_INT_MAX, 34],
        ],
    ];

    /** Lapisan tarif Pasal 17 (UU HPP): [batas atas PKP, tarif %]. */
    public const PASAL17 = [[60000000, 5], [250000000, 15], [500000000, 25], [5000000000, 30], [PHP_INT_MAX, 35]];

    public static function terRate(string $ptkp, float $monthlyGross): float
    {
        $cat = self::CATEGORY[$ptkp] ?? 'A';
        foreach (self::TER[$cat] as [$max, $rate]) {
            if ($monthlyGross <= $max) {
                return $rate;
            }
        }

        return 34;
    }

    /** PPh 21 bulanan metode TER (dibulatkan ke bawah). */
    public static function monthly(string $ptkp, float $monthlyGross): float
    {
        return floor(max(0, $monthlyGross) * self::terRate($ptkp, $monthlyGross) / 100);
    }

    /**
     * PPh 21 setahun (tarif Pasal 17).
     *
     * @param  float  $annualGross  bruto setahun (atau selama masa kerja di tahun itu)
     * @param  float  $annualPensionContrib  iuran JHT + JP yang dibayar pegawai setahun
     * @param  int  $months  jumlah bulan bekerja di tahun itu (batas biaya jabatan Rp500.000/bulan)
     * @return array{tax: float, pkp: float, neto: float, job_cost: float}
     */
    public static function annual(string $ptkp, float $annualGross, float $annualPensionContrib, int $months = 12): array
    {
        $jobCost = min($annualGross * 0.05, 500000 * max(1, $months));
        $neto = $annualGross - $jobCost - $annualPensionContrib;
        $pkp = max(0, floor(($neto - (self::PTKP[$ptkp] ?? self::PTKP['TK/0'])) / 1000) * 1000);
        $tax = 0.0;
        $lower = 0;
        foreach (self::PASAL17 as [$max, $rate]) {
            if ($pkp <= $lower) {
                break;
            }
            $tax += (min($pkp, $max) - $lower) * $rate / 100;
            $lower = $max;
        }

        return ['tax' => floor($tax), 'pkp' => $pkp, 'neto' => $neto, 'job_cost' => $jobCost];
    }
}
