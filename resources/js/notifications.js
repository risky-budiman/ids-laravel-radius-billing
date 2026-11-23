/**
 * Panel lonceng notifikasi staf (navbar). Sumber data: GET /admin/api/notifications.
 * Diperbarui lewat WebSocket (Reverb) bila tersedia, dengan polling cadangan tiap 60 detik saat tab aktif.
 */
const TONES = {
    rose: 'bg-rose-50 text-rose-600 dark:bg-rose-500/15 dark:text-rose-400',
    sky: 'bg-sky-50 text-sky-600 dark:bg-sky-500/15 dark:text-sky-400',
    amber: 'bg-amber-50 text-amber-600 dark:bg-amber-500/15 dark:text-amber-400',
    primary: 'bg-primary-50 text-primary-600 dark:bg-primary-500/15 dark:text-primary-400',
};
const DAY_ORDER = ['Hari ini', 'Kemarin', '7 hari terakhir', 'Lebih lama'];
const POLL_MS = 60_000;
const ZERO_ID = '00000000-0000-0000-0000-000000000000';

export default function notificationBell(cfg) {
    const csrf = () => document.querySelector('meta[name=csrf-token]')?.content ?? '';
    const send = (url, method, body) => fetch(url, {
        method,
        keepalive: true,
        headers: { 'Accept': 'application/json', 'Content-Type': 'application/json', 'X-CSRF-TOKEN': csrf() },
        body: body ? JSON.stringify(body) : undefined,
    }).then((r) => (r.ok ? r.json() : Promise.reject(r)));

    return {
        ...cfg,
        isOpen: false,
        filter: 'all',
        items: [],
        unreadCount: 0,
        loading: false,
        loaded: false,
        error: false,
        lastAlertAt: 0,
        // Banner izin di panel hanya setelah pop-up izin bawaan layout ditutup ("Nanti saja"), supaya tidak dobel
        needPermission: 'Notification' in window && Notification.permission === 'default'
            && (() => { try { return !!sessionStorage.getItem('dismissed_notif_banner') || !document.getElementById('notif-permission-banner'); } catch (e) { return true; } })(),

        get grouped() {
            const map = new Map();
            for (const n of this.items) {
                if (!map.has(n.day)) map.set(n.day, []);
                map.get(n.day).push(n);
            }
            return [...map.entries()]
                .sort(([a], [b]) => DAY_ORDER.indexOf(a) - DAY_ORDER.indexOf(b))
                .map(([day, items]) => ({ day, items }));
        },

        toneClass(tone) {
            return TONES[tone] ?? TONES.primary;
        },

        init() {
            this.fetchFeed();
            this.listen();
            // Cadangan bila WebSocket tidak tersambung: perbarui jumlah belum dibaca secara berkala
            setInterval(() => document.visibilityState === 'visible' && this.fetchFeed(), POLL_MS);
            document.addEventListener('visibilitychange', () => document.visibilityState === 'visible' && this.fetchFeed());
        },

        toggle() {
            this.isOpen = !this.isOpen;
            if (this.isOpen) this.fetchFeed();
        },

        setFilter(f) {
            if (this.filter === f) return;
            this.filter = f;
            this.loaded = false;
            this.items = [];
            this.fetchFeed();
        },

        fetchFeed() {
            this.loading = true;
            const url = `${this.feedUrl}${this.filter === 'unread' ? '?filter=unread' : ''}`;
            return fetch(url, { headers: { 'Accept': 'application/json' } })
                .then((r) => (r.ok ? r.json() : Promise.reject(r)))
                .then((data) => {
                    this.items = data.items ?? [];
                    this.unreadCount = data.unread_count ?? 0;
                    this.error = false;
                    this.loaded = true;
                })
                .catch(() => { this.error = true; this.loaded = true; })
                .finally(() => { this.loading = false; });
        },

        /** Bertautan: lewat /notifications/{id}/open (tandai dibaca di server lalu redirect). Tanpa tautan: tandai dibaca. */
        open(n) {
            if (n.url) {
                window.location.href = this.openUrl.replace(ZERO_ID, n.id);
                return;
            }
            this.markRead(n);
        },

        markRead(n) {
            if (n.read) return;
            n.read = true;
            this.unreadCount = Math.max(0, this.unreadCount - 1);
            if (this.filter === 'unread') this.items = this.items.filter((i) => i.id !== n.id);
            send(this.readUrl, 'POST', { id: n.id })
                .then((d) => { this.unreadCount = d.unread_count ?? this.unreadCount; })
                .catch(() => this.fetchFeed());
        },

        markAllRead() {
            if (!this.unreadCount) return;
            this.items.forEach((i) => { i.read = true; });
            if (this.filter === 'unread') this.items = [];
            this.unreadCount = 0;
            send(this.readUrl, 'POST').then(() => this.fetchFeed()).catch(() => this.fetchFeed());
        },

        remove(n) {
            this.items = this.items.filter((i) => i.id !== n.id);
            if (!n.read) this.unreadCount = Math.max(0, this.unreadCount - 1);
            send(this.destroyUrl.replace(ZERO_ID, n.id), 'DELETE')
                .then((d) => { this.unreadCount = d.unread_count ?? this.unreadCount; })
                .catch(() => this.fetchFeed());
        },

        /** Notifikasi baru masuk: perbarui daftar, tampilkan toast & notifikasi desktop (sekali per 1,5 detik). */
        alert(message) {
            this.fetchFeed();
            const now = Date.now();
            if (now - this.lastAlertAt < 1500) return;
            this.lastAlertAt = now;

            // showGlobalToast sudah membunyikan chime; bunyikan sendiri hanya bila toast tidak tersedia
            if (message && typeof window.showGlobalToast === 'function') window.showGlobalToast(message);
            else if (typeof window.playNotificationChime === 'function') window.playNotificationChime();
            if (!message) return;
            if ('Notification' in window && Notification.permission === 'granted' && document.visibilityState !== 'visible') {
                const title = `${this.appName} · Notifikasi`;
                const opts = { body: message, icon: this.icon, badge: this.icon, tag: `notif-${now}` };
                const fallback = () => { try { new Notification(title, opts); } catch (e) { /* browser menolak */ } };
                if ('serviceWorker' in navigator) {
                    navigator.serviceWorker.getRegistration().then((reg) => (reg ? reg.showNotification(title, opts) : fallback())).catch(fallback);
                } else {
                    fallback();
                }
            }
        },

        listen() {
            if (!this.userId) return;
            let tries = 0;
            const setup = () => {
                if (!window.Echo) {
                    if (++tries < 40) setTimeout(setup, 300);
                    return;
                }
                // Notifikasi database yang di-broadcast: isinya ada di `data` (dulu dibaca dari root → selalu "Notifikasi Baru")
                window.Echo.private(`App.Models.User.${this.userId}`)
                    .notification((n) => this.alert(n?.data?.message ?? n?.message ?? 'Notifikasi baru'));
                window.Echo.private('admin.tickets')
                    .listen('.ticket.created', (e) => this.alert(e?.ticket ? `Tiket baru ${e.ticket.ticket_number ?? ''} — ${e.ticket.subject ?? ''}` : 'Tiket baru'))
                    .listen('.ticket.reply.created', (e) => this.alert(e?.reply ? `Balasan tiket ${e.reply.ticket_number ?? ''}: ${e.reply.message ?? ''}` : 'Balasan tiket baru'))
                    .listen('.ticket.updated', () => this.fetchFeed());
            };
            setup();
        },

        requestPermission() {
            if (!('Notification' in window)) { this.needPermission = false; return; }
            // Helper global (layout) membuka kunci audio + meminta izin; jangan minta izin dua kali
            const req = typeof window.requestDesktopNotificationPermission === 'function'
                ? (window.requestDesktopNotificationPermission(), Promise.resolve())
                : Notification.requestPermission();
            const check = () => { this.needPermission = Notification.permission === 'default'; };
            req.then(check);
            setTimeout(check, 3000);
        },
    };
}
