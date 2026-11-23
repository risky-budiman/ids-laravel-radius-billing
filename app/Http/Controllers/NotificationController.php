<?php

namespace App\Http\Controllers;

use App\Support\NotificationPresenter;
use Illuminate\Http\Request;

/**
 * Notifikasi staf (lonceng di navbar & halaman Notifikasi). Setiap notifikasi sudah ditujukan ke penerimanya
 * saat dikirim, jadi tidak ada penyaringan per role di sini.
 */
class NotificationController extends Controller
{
    /** JSON untuk panel lonceng: jumlah belum dibaca yang sebenarnya + 15 notifikasi terbaru. */
    public function feed(Request $request)
    {
        $user = $request->user();
        $filter = $request->query('filter') === 'unread' ? 'unread' : 'all';

        $query = $filter === 'unread' ? $user->unreadNotifications() : $user->notifications();

        return response()->json([
            'unread_count' => $user->unreadNotifications()->count(),
            'items' => $query->latest()->take(15)->get()->map(fn ($n) => NotificationPresenter::present($n))->values(),
        ]);
    }

    /** Halaman Notifikasi: semua notifikasi dengan filter & halaman. */
    public function index(Request $request)
    {
        $user = $request->user();
        $filter = $request->query('filter') === 'unread' ? 'unread' : 'all';
        $query = $filter === 'unread' ? $user->unreadNotifications() : $user->notifications();

        $notifications = $query->latest()->paginate(20)->withQueryString();
        $items = $notifications->getCollection()->map(fn ($n) => NotificationPresenter::present($n));

        return view('notifications.index', [
            'notifications' => $notifications,
            'groups' => $items->groupBy('day'),
            'filter' => $filter,
            'unreadCount' => $user->unreadNotifications()->count(),
            'totalCount' => $user->notifications()->count(),
        ]);
    }

    /** Tandai satu (id) atau semua notifikasi sudah dibaca. */
    public function markAsRead(Request $request)
    {
        $request->validate(['id' => 'nullable|string|max:64']);
        $query = $request->user()->unreadNotifications();
        if ($request->filled('id')) {
            $query->whereKey($request->input('id'));
        }
        $query->update(['read_at' => now()]);

        return $request->expectsJson()
            ? response()->json(['success' => true, 'unread_count' => $request->user()->unreadNotifications()->count()])
            : back()->with('success', 'Notifikasi ditandai sudah dibaca.');
    }

    /** Buka notifikasi: tandai dibaca lalu arahkan ke tautannya (atau kembali ke daftar bila tanpa tautan). */
    public function open(Request $request, string $id)
    {
        $notification = $request->user()->notifications()->whereKey($id)->firstOrFail();
        $notification->markAsRead();

        return redirect(NotificationPresenter::present($notification)['url'] ?? route('notifications.index'));
    }

    /** Hapus satu notifikasi milik pengguna. */
    public function destroy(Request $request, string $id)
    {
        $request->user()->notifications()->whereKey($id)->delete();

        return $request->expectsJson()
            ? response()->json(['success' => true, 'unread_count' => $request->user()->unreadNotifications()->count()])
            : back()->with('success', 'Notifikasi dihapus.');
    }

    /** Hapus semua notifikasi yang sudah dibaca. */
    public function destroyRead(Request $request)
    {
        $deleted = $request->user()->readNotifications()->delete();

        return back()->with('success', $deleted ? "{$deleted} notifikasi yang sudah dibaca dihapus." : 'Tidak ada notifikasi yang sudah dibaca.');
    }
}
