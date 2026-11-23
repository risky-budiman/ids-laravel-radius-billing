<?php

namespace App\Http\Controllers;

use App\Models\Changelog;

class ChangelogController extends Controller
{
    /**
     * Display a listing of the changelogs.
     */
    public function index()
    {
        $currentVersion = app_version();
        $formattedVersion = str_starts_with($currentVersion, 'v') ? $currentVersion : "v{$currentVersion}";
        
        // Auto-sync current version into database if not yet present
        $exists = Changelog::where('version', $formattedVersion)
            ->orWhere('version', $currentVersion)
            ->exists();
            
        if (!$exists) {
            try {
                \Illuminate\Support\Facades\Artisan::call('app:generate-changelog');
            } catch (\Throwable $e) {}
        }

        // Urut versi (bukan id): entri lama & hasil sinkron bisa tersimpan tidak berurutan
        $all = Changelog::all()->sort(fn ($a, $b) => version_compare(ltrim($b->version, 'v'), ltrim($a->version, 'v'))
            ?: strcmp((string) $b->release_date, (string) $a->release_date))->values();
        $changelogs = new \Illuminate\Pagination\LengthAwarePaginator(
            $all->forPage(request()->integer('page', 1), 15)->values(), $all->count(), 15,
            request()->integer('page', 1), ['path' => request()->url()]);
        $currentVersion = $formattedVersion;
        $fileVersions = self::fileVersions();

        return view('changelog.index', compact('changelogs', 'currentVersion', 'fileVersions'));
    }

    /**
     * Remove the specified changelog from storage.
     */
    public function destroy(Changelog $changelog)
    {
        if (!auth()->user()->isAdministrator()) {
            abort(403);
        }

        // Catatan Rilis disusun otomatis dari CHANGELOG.md; versi resmi akan muncul lagi saat sinkron,
        // jadi hanya entri yatim (tidak ada di file, mis. sisa penomoran lama) yang boleh dihapus.
        if (in_array($changelog->version, self::fileVersions(), true)) {
            return redirect()->back()->with('error', "Versi {$changelog->version} ada di riwayat rilis (CHANGELOG.md) dan tidak bisa dihapus.");
        }

        $changelog->delete();
        return redirect()->back()->with('success', 'Catatan pembaruan dihapus.');
    }

    /** @return list<string> versi (format "v1.2.3") yang tercatat di CHANGELOG.md */
    private static function fileVersions(): array
    {
        $path = base_path('CHANGELOG.md');

        return is_file($path)
            ? array_column(app(\App\Support\ChangelogBuilder::class)->parseMarkdown(file_get_contents($path)), 'version')
            : [];
    }
}
