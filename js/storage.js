/* AUSORA — storage.js (versi server: PHP + MySQL)
 * Antarmuka Store SAMA seperti versi localStorage (Store.users.all/get/add/update, dst.),
 * tetapi datanya dimuat dari server (api/sync.php) ke memori saat halaman dibuka,
 * dan setiap perubahan dikirim ke server (api/write.php) secara berurutan.
 *  - Pembacaan tetap sinkron (dari cache) sehingga kode lama tidak perlu diubah.
 *  - Server-lah yang memeriksa hak akses & alur status; bila ditolak, tampilan dikembalikan.
 *  - Perubahan dari pengguna lain terdeteksi lewat polling berkala (Store.onChange).
 *  - Sesi login memakai cookie sesi PHP (1 login per browser). */
const Store = (() => {
  const API = 'api/';
  const POLL_MS = 8000;
  const KEYS = ['users', 'rooms', 'bookings', 'notifs', 'mails'];
  const cache = { users: [], rooms: [], bookings: [], notifs: [], mails: [] };
  let me = null;
  let sig = {};
  const idMap = {};          // id sementara (dibuat browser) -> id asli dari database
  let pending = 0;
  let queue = Promise.resolve();
  let timer = null;
  const subs = [];

  /* ---------- HTTP ---------- */
  async function api(file, payload) {
    const opt = { credentials: 'same-origin', cache: 'no-store' };
    if (payload) {
      opt.method = 'POST';
      opt.headers = { 'Content-Type': 'application/json' };
      opt.body = JSON.stringify(payload);
    }
    let res;
    try { res = await fetch(API + file, opt); }
    catch (e) { throw new Error('Tidak dapat terhubung ke server. Periksa koneksi internet.'); }
    let data = null;
    try { data = await res.json(); } catch (e) { /* bukan JSON */ }
    if (!data) throw new Error('Server memberi respon yang tidak dikenal (HTTP ' + res.status + '). Periksa konfigurasi PHP & database.');
    return data;
  }

  /* ---------- Cache ---------- */
  function apply(d) {
    me = d.me || null;
    KEYS.forEach(k => { cache[k] = d[k] || []; });
    KEYS.forEach(k => { sig[k] = JSON.stringify(cache[k]); });
    /* Daftar unit mengikuti tabel `unit` di database */
    if (d.units && d.units.length && typeof U !== 'undefined') U.UNITS.splice(0, U.UNITS.length, ...d.units);
  }

  function fatal(err) {
    document.body.innerHTML =
      '<div style="max-width:520px;margin:12vh auto;padding:24px;font-family:system-ui,sans-serif;line-height:1.5">' +
      '<h2 style="margin:0 0 8px">Tidak dapat memuat data</h2>' +
      '<p>' + String(err.message || err).replace(/[<>&]/g, '') + '</p>' +
      '<p style="color:#666;font-size:14px">Pastikan database sudah diimpor dan <code>api/config.php</code> berisi data koneksi yang benar. ' +
      'Jika membuka lewat file:// atau tanpa PHP, aplikasi tidak bisa berjalan — gunakan XAMPP/hosting.</p>' +
      '<button onclick="location.reload()" style="padding:8px 16px">Coba lagi</button></div>';
  }

  /* Muat data awal. Dipanggil sekali di setiap halaman sebelum kode lain berjalan. */
  async function init() {
    try { apply(await api('sync.php')); }
    catch (e) { fatal(e); throw e; }
    startPolling();
  }

  /* Ambil ulang dari server. force = anggap semua koleksi berubah (mis. setelah penolakan server). */
  async function resync(force) {
    let d;
    try { d = await api('sync.php'); } catch (e) { return; }
    if (me && !d.me) { location.replace('index.html'); return; }   // sesi habis
    if (pending > 0 && !force) return;     // ada perubahan lokal yang belum terkirim: jangan menimpanya
    const before = Object.assign({}, sig);
    apply(d);
    KEYS.forEach(k => { if (force || before[k] !== sig[k]) subs.forEach(cb => cb('AUSORA.' + k)); });
  }

  function startPolling() {
    if (timer) return;
    timer = setInterval(() => { if (!document.hidden && pending === 0) resync(false); }, POLL_MS);
    document.addEventListener('visibilitychange', () => { if (!document.hidden && pending === 0) resync(false); });
  }

  /* ---------- Penulisan ke server (berurutan) ---------- */
  function send(payload, localKey) {
    pending++;
    queue = queue.then(async () => {
      let bad = false;
      try {
        if (payload.id && idMap[payload.id]) payload.id = idMap[payload.id];   // id sementara sudah punya id asli
        const r = await api('write.php', payload);
        if (r.ok) {
          if (r.item) {
            const arr = cache[localKey];
            if (r.tempId) idMap[r.tempId] = r.item.id;
            let i = arr.findIndex(x => x.id === (r.tempId || r.item.id));
            if (i < 0) i = arr.findIndex(x => x.id === r.item.id);
            if (i >= 0) arr[i] = r.item; else arr.push(r.item);
            if (localKey === 'users' && me && r.item.id === me.id) me = r.item;
          }
        } else {
          bad = true;
          UI.toast(r.error || 'Perubahan gagal disimpan.', 'warn', 6000);
        }
      } catch (e) {
        bad = true;
        UI.toast(e.message, 'warn', 6000);
      } finally {
        pending--;
      }
      if (bad) await resync(true);           // kembalikan tampilan ke data server
    });
    return queue;
  }

  /* ---------- Koleksi ---------- */
  const strip = (o, fields) => { const c = Object.assign({}, o); fields.forEach(f => delete c[f]); return c; };

  function list(key, hooks = {}) {
    return {
      all: () => cache[key],
      get: id => cache[key].find(x => x.id === id || x.id === idMap[id]) || null,
      add(item) {
        const copy = hooks.cache ? hooks.cache(item) : Object.assign({}, item);
        cache[key].push(copy);
        send({ c: key, op: 'add', data: item }, key);
        return copy;
      },
      update(id, patch) {
        const i = cache[key].findIndex(x => x.id === id || x.id === idMap[id]);
        if (i < 0) return null;
        cache[key][i] = Object.assign({}, cache[key][i], hooks.cachePatch ? hooks.cachePatch(patch) : patch);
        send({ c: key, op: 'update', id, data: patch }, key);
        return cache[key][i];
      },
      remove(id) {
        const i = cache[key].findIndex(x => x.id === id || x.id === idMap[id]);
        if (i < 0) return false;
        cache[key].splice(i, 1);
        send({ c: key, op: 'remove', id }, key);
        return true;
      },
    };
  }

  /* Kata sandi TIDAK PERNAH disimpan di cache browser. */
  const users = Object.assign(
    list('users', { cache: u => strip(u, ['password', 'password2']), cachePatch: p => strip(p, ['password', 'password2']) }),
    {
      /* Login memakai EMAIL (sesuai ERD: tabel pengguna tidak punya username) */
      byLogin(v) {
        const q = String(v || '').trim().toLowerCase();
        if (!q) return null;
        return cache.users.find(u => (u.email || '').toLowerCase() === q) || null;
      },
      /* Ganti data pengguna di cache dengan data resmi dari server (mis. setelah foto profil diubah) */
      refresh(item) {
        const i = cache.users.findIndex(x => x.id === item.id);
        if (i >= 0) cache.users[i] = item; else cache.users.push(item);
        if (me && me.id === item.id) me = item;
        sig.users = JSON.stringify(cache.users);   // agar polling tidak menganggapnya perubahan orang lain
        return item;
      },
      /* Semua admin dengan jenis tertentu ('tu' / 'kepala') yang masih aktif */
      admins: type => cache.users.filter(u => u.role === 'admin' && u.type === type && u.active !== false),
    }
  );
  /* Isi dokumen (base64) hanya dikirim ke server, tidak disimpan di cache. */
  const bookings = list('bookings', {
    cache: b => Object.assign({}, b, b.doc ? { doc: { name: b.doc.name, type: b.doc.type, size: b.doc.size } } : {}),
  });
  const rooms = list('rooms');
  const mails = list('mails');
  const notifs = list('notifs');

  /* Sesi: cookie PHP; Store.session hanya cermin dari hasil sync. */
  const session = {
    get() { return me ? { id: me.id } : null; },
    set() {}, clear() { me = null; },
  };

  function onChange(cb) { subs.push(cb); }

  const flush = () => queue;   // menunggu semua penulisan yang sedang antre

  return { init, api, flush, users, rooms, bookings, mails, notifs, session, onChange };
})();
