/* AUSORA — flow.js
 * Alur status permohonan (sesuai activity diagram):
 *   Pemohon ajukan -> Menunggu -> [TU] Diteruskan -> [Kepala Unit] Disetujui | Ditolak
 *   Pemohon dapat membatalkan hanya selama status Menunggu -> Dibatalkan.
 * Semua fungsi membaca ulang data terbaru dari Store sebelum mengubah status,
 * dan mengembalikan { ok, ... } atau { ok:false, error }.
 * Perubahan dikirim ke server yang memeriksa ulang hak akses, kapasitas, dan bentrok jadwal. */
const Flow = (() => {
  const label = (b) => `${b.code} (${b.nama})`;

  /* Validasi pengajuan: isian formulir, file unggahan, kapasitas, dan bentrok jadwal. */
  function validate(v, user) {
    const e = [];
    /* Nama dan unit selalu mengikuti data akun (tidak bisa diubah saat booking). */
    if (user) {
      v.nama = user.name || v.nama;
      if (user.unit && U.UNITS.includes(user.unit)) v.unit = user.unit;
    }
    const room = Store.rooms.get(v.roomId);
    if (v.nama.length < 3) e.push("Nama lengkap minimal 3 karakter.");
    if (!U.UNITS.includes(v.unit)) e.push("Pilih unit.");
    /* Peminjaman satu hari (ERD: permohonan.tanggal_peminjaman) */
    if (!v.startDate) e.push("Tanggal peminjaman wajib diisi.");
    else if (v.startDate < U.today())
      e.push("Tanggal peminjaman tidak boleh sebelum hari ini.");
    v.endDate = v.startDate;
    if (!v.startTime || !v.endTime)
      e.push("Jam mulai dan jam selesai wajib diisi.");
    else {
      if (U.toMin(v.endTime) <= U.toMin(v.startTime))
        e.push("Jam selesai harus setelah jam mulai.");
      if (
        U.toMin(v.startTime) < U.toMin(U.OPEN_HOUR) ||
        U.toMin(v.endTime) > U.toMin(U.CLOSE_HOUR)
      )
        e.push("Jam peminjaman harus dalam 07.00 – 21.00.");
    }
    if (!v.kegiatan || !v.kegiatan.trim()) e.push("Nama kegiatan wajib diisi.");
    else if (v.kegiatan.trim().length < 3)
      e.push("Nama kegiatan minimal 3 karakter.");
    if (v.file) {
      const ext = (v.file.name.split(".").pop() || "").toLowerCase();
      if (!U.DOC_RULE.exts.includes(ext))
        e.push(
          `Dokumen pendukung harus berformat ${U.DOC_RULE.exts.join(", ").toUpperCase()}.`,
        );
      if (v.file.size > U.DOC_RULE.maxBytes)
        e.push(
          `Ukuran dokumen pendukung maksimal ${U.fmtSize(U.DOC_RULE.maxBytes)}.`,
        );
    }
    if (!room) e.push("Pilih ruangan.");
    else if (v.peserta > room.capacity)
      e.push(
        `Jumlah peserta melebihi kapasitas ${room.name} (${U.fmtNum(room.capacity)} orang).`,
      );
    if (!v.agree) e.push("Centang persetujuan ketentuan peminjaman.");
    /* Bentrok jadwal → ditolak otomatis & tidak disimpan */
    if (!e.length) {
      const c = U.findConflict(v, Store.bookings.all(), ["disetujui"]);
      if (c)
        e.push(
          `Jadwal bentrok dengan peminjaman yang sudah disetujui: ${room.name}, ${U.rangeLabel(c.startDate, c.endDate)}, ${U.timeRange(c)}. Pilih jam atau ruangan lain.`,
        );
    }
    return e;
  }

  /* Simpan permohonan baru (status Menunggu) lalu beri tahu semua TU. */
  function create(user, v, doc) {
    const b = Store.bookings.add({
      id: U.uid("b-"),
      code: U.bookingCode(),
      userId: user.id,
      nama: user.name,
      unit: user.unit && U.UNITS.includes(user.unit) ? user.unit : v.unit,
      startDate: v.startDate,
      endDate: v.endDate,
      startTime: v.startTime,
      endTime: v.endTime,
      roomId: v.roomId,
      peserta: v.peserta,
      kegiatan: v.kegiatan.trim(),
      doc: doc || null,
      status: "menunggu",
      note: "",
      createdAt: Date.now(),
      tuNote: "",
      seatsPrepared: null,
      forwardedAt: null,
      forwardedBy: "",
      decidedAt: null,
      decidedBy: "",
      alasan: "",
      cancelledAt: null,
    });
    return b;
  }

  /* TU: catat kesiapan aula & jumlah kursi, lalu teruskan ke Kepala Unit. */
  function forward(id, tu, { tuNote, seats }) {
    const b = Store.bookings.get(id);
    if (!b) return { ok: false, error: "Permohonan tidak ditemukan." };
    if (b.status !== "menunggu")
      return {
        ok: false,
        error: `Permohonan sudah berstatus ${U.STATUS[b.status]} dan tidak bisa diteruskan.`,
      };
    const n = Number(seats);
    if (!tuNote || !tuNote.trim())
      return { ok: false, error: "Catatan kesiapan aula wajib diisi." };
    if (!Number.isInteger(n) || n < 1)
      return {
        ok: false,
        error: "Jumlah kursi yang disiapkan harus berupa angka ≥ 1.",
      };
    const u = Store.bookings.update(id, {
      status: "diteruskan",
      tuNote: tuNote.trim(),
      seatsPrepared: n,
      forwardedAt: Date.now(),
      forwardedBy: tu.name,
    });
    return { ok: true, booking: u };
  }

  /* Notifikasi & email ke pemohon/admin dibuat oleh SERVER (api/notify.php) setelah status tersimpan. */

  /* Kepala Unit: setujui — periksa ulang bentrok & kapasitas, catat pemberi & waktu keputusan. */
  function approve(id, kepala) {
    const b = Store.bookings.get(id);
    if (!b) return { ok: false, error: "Permohonan tidak ditemukan." };
    if (b.status !== "diteruskan")
      return {
        ok: false,
        error: `Permohonan berstatus ${U.STATUS[b.status]}; hanya yang Diteruskan yang bisa diputuskan.`,
      };
    const room = Store.rooms.get(b.roomId);
    if (room && b.peserta > room.capacity)
      return {
        ok: false,
        error: `Tidak dapat disetujui: ${U.fmtNum(b.peserta)} peserta melebihi kapasitas ${room.name} (${U.fmtNum(room.capacity)}).`,
      };
    const c = U.findConflict(b, Store.bookings.all(), ["disetujui"], b.id);
    if (c)
      return {
        ok: false,
        error: `Tidak dapat disetujui: jadwal masih bentrok dengan ${c.code} (${U.rangeLabel(c.startDate, c.endDate)}, ${U.timeRange(c)}).`,
      };
    const u = Store.bookings.update(id, {
      status: "disetujui",
      decidedAt: Date.now(),
      decidedBy: kepala.name,
      alasan: "",
    });
    return { ok: true, booking: u };
  }

  /* Kepala Unit: tolak — alasan wajib. */
  function reject(id, kepala, alasan) {
    const b = Store.bookings.get(id);
    if (!b) return { ok: false, error: "Permohonan tidak ditemukan." };
    if (b.status !== "diteruskan")
      return {
        ok: false,
        error: `Permohonan berstatus ${U.STATUS[b.status]}; hanya yang Diteruskan yang bisa diputuskan.`,
      };
    if (!alasan || !alasan.trim())
      return { ok: false, error: "Alasan penolakan wajib diisi." };
    const u = Store.bookings.update(id, {
      status: "ditolak",
      alasan: alasan.trim(),
      decidedAt: Date.now(),
      decidedBy: kepala.name,
    });
    return { ok: true, booking: u };
  }

  /* Pemohon: batalkan selama Menunggu / Diteruskan. Jadwal otomatis kembali tersedia. */
  function cancel(id, user) {
    const b = Store.bookings.get(id);
    if (!b || b.userId !== user.id)
      return { ok: false, error: "Permohonan tidak ditemukan." };
    if (!U.CANCELLABLE.includes(b.status))
      return {
        ok: false,
        error: `Permohonan berstatus ${U.STATUS[b.status]} dan tidak dapat dibatalkan.`,
      };
    const u = Store.bookings.update(id, {
      status: "dibatalkan",
      cancelledAt: Date.now(),
    });
    return { ok: true, booking: u };
  }

  return { validate, create, forward, approve, reject, cancel };
})();
