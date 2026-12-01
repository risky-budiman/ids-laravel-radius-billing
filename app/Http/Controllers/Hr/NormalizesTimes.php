<?php

namespace App\Http\Controllers\Hr;

use Illuminate\Http\Request;

/**
 * Input jam dari browser/aplikasi tidak selalu "HH:MM": ada yang mengirim detik ("08:00:00"), titik ala Indonesia
 * ("08.00") atau jam satu digit ("8:00"). Diseragamkan dulu ke HH:MM sebelum divalidasi date_format:H:i.
 */
trait NormalizesTimes
{
    protected function normalizeTimes(Request $request, array $fields): void
    {
        $clean = [];
        foreach ($fields as $field) {
            $v = trim((string) $request->input($field, ''));
            if ($v !== '' && preg_match('/^(\d{1,2})[:.](\d{2})(?:[:.]\d{2})?$/', $v, $m) && (int) $m[1] < 24 && (int) $m[2] < 60) {
                $clean[$field] = sprintf('%02d:%02d', $m[1], $m[2]);
            }
        }
        if ($clean) {
            $request->merge($clean);
        }
    }

    /** Pesan validasi jam yang jelas (bawaan Laravel: "Check in tidak sesuai format H:i"). */
    protected function timeMessages(): array
    {
        return ['*.date_format' => 'Jam :attribute harus berformat JJ:MM, mis. 08:00.'];
    }

    protected function timeAttributes(): array
    {
        return ['check_in' => 'masuk', 'check_out' => 'pulang', 'start_time' => 'mulai', 'end_time' => 'selesai'];
    }
}
