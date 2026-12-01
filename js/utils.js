/* AUSORA — utils.js
 * Fungsi bantu murni: tanggal, waktu, format teks, deteksi bentrok jadwal. */
const U = (() => {
  const DAYS = ['Minggu', 'Senin', 'Selasa', 'Rabu', 'Kamis', 'Jumat', 'Sabtu'];
  const MONTHS = ['Januari', 'Februari', 'Maret', 'April', 'Mei', 'Juni', 'Juli', 'Agustus', 'September', 'Oktober', 'November', 'Desember'];
  const MON_S = ['Jan', 'Feb', 'Mar', 'Apr', 'Mei', 'Jun', 'Jul', 'Agu', 'Sep', 'Okt', 'Nov', 'Des'];
  const STATUS = { menunggu: 'Menunggu', diteruskan: 'Diteruskan', disetujui: 'Disetujui', ditolak: 'Ditolak', dibatalkan: 'Dibatalkan' };
  /* Status yang tidak lagi memakai jadwal (slot kembali tersedia di kalender) */
  const INACTIVE = ['ditolak', 'dibatalkan'];
  /* Status yang masih dalam proses (belum diputuskan) */
  const PENDING = ['menunggu', 'diteruskan'];
  /* Pembatalan hanya boleh dari status Menunggu (ERD) */
  const CANCELLABLE = ['menunggu'];
  const UNITS = ['TK', 'SD', 'SMP', 'SMA', 'Tata Usaha / Umum'];
  /* Unggahan dokumen pendukung */
  const DOC_RULE = { maxBytes: 1 * 1024 * 1024, exts: ['pdf', 'jpg', 'jpeg', 'png'] };   // ERD: PDF/JPG/PNG, maks. 1 MB
  const OPEN_HOUR = '07:00';
  const CLOSE_HOUR = '21:00';

  const pad = n => String(n).padStart(2, '0');
  const iso = d => `${d.getFullYear()}-${pad(d.getMonth() + 1)}-${pad(d.getDate())}`;
  const parse = s => { const [y, m, d] = s.split('-').map(Number); return new Date(y, m - 1, d); };
  const today = () => iso(new Date());
  const addDays = (s, n) => { const d = parse(s); d.setDate(d.getDate() + n); return iso(d); };
  const longDate = s => { const d = parse(s); return `${DAYS[d.getDay()]}, ${d.getDate()} ${MON_S[d.getMonth()]} ${d.getFullYear()}`; };
  const rangeLabel = (a, b) => (a === b ? longDate(a) : `${longDate(a)} – ${longDate(b)}`);
  const toMin = t => { const [h, m] = t.split(':').map(Number); return h * 60 + m; };
  const timeRange = b => `${b.startTime.replace(':', '.')} - ${b.endTime.replace(':', '.')}`;
  const fmtNum = n => Number(n).toLocaleString('id-ID');
  const esc = v => String(v == null ? '' : v).replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
  const badge = s => `<span class="badge ${s}">${STATUS[s] || s}</span>`;
  const uid = p => p + Date.now().toString(36).slice(-4) + Math.random().toString(36).slice(2, 8);
  const bookingCode = () => 'AU-' + Math.random().toString(36).slice(2, 7).toUpperCase(); /* kode booking */
  const timeAgo = ts => {
    const s = Math.floor((Date.now() - ts) / 1000);
    if (s < 60) return 'baru saja';
    if (s < 3600) return Math.floor(s / 60) + ' menit lalu';
    if (s < 86400) return Math.floor(s / 3600) + ' jam lalu';
    return Math.floor(s / 86400) + ' hari lalu';
  };

  /* Dua pemesanan bentrok bila ruangnya sama, rentang tanggal beririsan,
   * dan jam harian beririsan. Jam selesai = jam mulai berikutnya TIDAK bentrok. */
  const datesOverlap = (a, b) => a.startDate <= b.endDate && b.startDate <= a.endDate;
  const timesOverlap = (a, b) => toMin(a.startTime) < toMin(b.endTime) && toMin(b.startTime) < toMin(a.endTime);
  function findConflict(candidate, all, statuses, ignoreId) {
    return all.find(x =>
      x.id !== ignoreId &&
      statuses.includes(x.status) &&
      x.roomId === candidate.roomId &&
      datesOverlap(x, candidate) &&
      timesOverlap(x, candidate)) || null;
  }

  const typeLabel = t => ({ guru: 'Guru', tu: 'Admin TU', kepala: 'Admin Kepala Unit' }[t] || t);
  const wib = ts => new Date(ts).toLocaleString('id-ID', { timeZone: 'Asia/Jakarta', day: 'numeric', month: 'short', year: 'numeric', hour: '2-digit', minute: '2-digit' }).replace(/\./g, ':') + ' WIB';
  const fmtSize = n => (n >= 1048576 ? (n / 1048576).toFixed(1) + ' MB' : Math.max(1, Math.round(n / 1024)) + ' KB');

  /* Baca file unggahan jadi objek dokumen {name,type,size,data} (data = data URL) */
  function readDoc(file) {
    return new Promise((resolve, reject) => {
      const r = new FileReader();
      r.onload = () => resolve({ name: file.name, type: file.type, size: file.size, data: r.result });
      r.onerror = () => reject(r.error);
      r.readAsDataURL(file);
    });
  }
  /* Buka dokumen pendukung di tab baru. Dokumen diambil dari server (api/doc.php) —
   * hanya admin dan pemilik permohonan yang berhak. Memakai Blob agar tampil/terunduh aman. */
  async function openDoc(b) {
    try {
      const res = await fetch('api/doc.php?booking=' + encodeURIComponent(b.id), { credentials: 'same-origin' });
      if (!res.ok) {
        let msg = 'Dokumen tidak dapat dibuka.';
        try { msg = (await res.json()).error || msg; } catch (e) { /* bukan JSON */ }
        throw new Error(msg);
      }
      const blob = await res.blob();
      const url = URL.createObjectURL(blob);
      const w = window.open(url, '_blank');
      if (!w) { const a = document.createElement('a'); a.href = url; a.download = (b.doc && b.doc.name) || 'dokumen'; a.click(); }
      setTimeout(() => URL.revokeObjectURL(url), 60000);
    } catch (err) {
      if (typeof UI !== 'undefined') UI.toast(err.message, 'warn'); else alert(err.message);
    }
  }

  return {
    MONTHS, STATUS, INACTIVE, PENDING, CANCELLABLE, UNITS, DOC_RULE, OPEN_HOUR, CLOSE_HOUR,
    pad, iso, parse, today, addDays, longDate, rangeLabel, toMin, timeRange, fmtNum, esc, badge, uid, bookingCode, timeAgo,
    findConflict, typeLabel, wib, fmtSize, readDoc, openDoc,
  };
})();
