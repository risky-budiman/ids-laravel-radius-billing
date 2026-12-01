<?php

namespace App\Http\Controllers\Accounting;

use App\Http\Controllers\Controller;
use App\Services\Finance\HeaderReclassService;
use Illuminate\Http\Request;

/** Akuntansi › Pindahkan dari Akun Induk: baris jurnal di 4000/5000 dipindah ke akun rincian sekaligus. */
class HeaderReclassController extends Controller
{
    public function index(HeaderReclassService $service)
    {
        $lines = $service->lines();
        $targets = $lines->pluck('header')->unique('id')->mapWithKeys(fn ($h) => [$h->id => $service->targets($h)]);

        return view('accounting.header-reclass', ['lines' => $lines, 'targets' => $targets]);
    }

    public function apply(Request $request, HeaderReclassService $service)
    {
        $data = $request->validate(['move' => 'array', 'move.*' => 'nullable|integer|exists:chart_of_accounts,id', 'pick' => 'array']);
        $moves = collect($data['move'] ?? [])->only(array_keys(array_filter($request->input('pick', []))))->all();
        if (! $moves) {
            return back()->with('error', 'Centang baris yang akan dipindahkan dan pilih akun rinciannya.');
        }
        $n = $service->apply($moves, $request->user());

        return back()->with($n ? 'success' : 'error', $n
            ? "{$n} baris dipindahkan ke akun rincian. Total laba rugi & neraca tidak berubah; laporan per akun kini lebih tepat."
            : 'Tidak ada baris yang dipindahkan (sudah dipindah, atau akun tujuan tidak sesuai).');
    }
}
