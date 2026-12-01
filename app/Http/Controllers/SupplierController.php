<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use App\Models\Supplier;

class SupplierController extends Controller
{
    public function index()
    {
        $suppliers = Supplier::orderBy('name')->paginate(10);
        return view('inventory.suppliers.index', compact('suppliers'));
    }

    /** Tambah pemasok lewat modal di halaman daftar (dulu rute ini error 500: view create tidak ada). */
    public function create()
    {
        return redirect()->route('suppliers.index');
    }

    public function store(Request $request)
    {
        $validated = $request->validate([
            'name' => 'required|string|max:255',
            'contact_person' => 'nullable|string|max:255',
            'phone' => 'nullable|string|max:20',
            'email' => 'nullable|email|max:255',
            'address' => 'nullable|string',
        ]);

        Supplier::create($validated);
        return redirect()->route('suppliers.index')->with('success', 'Supplier created successfully.');
    }

    public function show(string $id)
    {
        return redirect()->route('suppliers.index');
    }

    public function edit(Supplier $supplier)
    {
        return view('inventory.suppliers.edit', compact('supplier'));
    }

    public function update(Request $request, Supplier $supplier)
    {
        $validated = $request->validate([
            'name' => 'required|string|max:255',
            'contact_person' => 'nullable|string|max:255',
            'phone' => 'nullable|string|max:20',
            'email' => 'nullable|email|max:255',
            'address' => 'nullable|string',
            'is_active' => 'boolean'
        ]);
        $validated['is_active'] = $request->boolean('is_active');

        $supplier->update($validated);
        return redirect()->route('suppliers.index')->with('success', 'Pemasok diperbarui.');
    }

    public function destroy(Supplier $supplier)
    {
        // Pemasok yang punya riwayat barang masuk / PO tidak dihapus (riwayat jadi tanpa pemasok) — nonaktifkan saja
        $used = \Illuminate\Support\Facades\DB::table('inventory_movements')->where('supplier_id', $supplier->id)->count()
            + \Illuminate\Support\Facades\DB::table('purchase_orders')->where('supplier_id', $supplier->id)->count();
        if ($used > 0) {
            return redirect()->route('suppliers.index')->with('error', "Pemasok {$supplier->name} sudah dipakai di {$used} transaksi barang masuk / PO. Nonaktifkan lewat Ubah, jangan dihapus.");
        }
        $supplier->delete();
        return redirect()->route('suppliers.index')->with('success', 'Pemasok dihapus.');
    }
}
