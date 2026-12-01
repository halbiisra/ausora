/* AUSORA — algoritma.js (Desain dan Analisis Algoritma) */
const Algoritma = (() => {
  const keJam = (m) => `${U.pad(Math.floor(m / 60))}:${U.pad(m % 60)}`;

  /* Divide and Conquer: O(n log n) */
  function mergeSort(arr, banding) {
    if (arr.length <= 1) return arr;
    const tengah = Math.floor(arr.length / 2);
    const kiri = mergeSort(arr.slice(0, tengah), banding);
    const kanan = mergeSort(arr.slice(tengah), banding);
    const hasil = [];
    let i = 0,
      j = 0;
    while (i < kiri.length && j < kanan.length)
      hasil.push(banding(kiri[i], kanan[j]) <= 0 ? kiri[i++] : kanan[j++]);
    return hasil.concat(kiri.slice(i), kanan.slice(j));
  }

  /* Rentang waktu yang sudah disetujui, diurutkan lalu digabung */
  function jadwalTerisi(bookings, roomId, tanggal) {
    const data = bookings
      .filter(
        (b) =>
          b.status === "disetujui" &&
          b.roomId === roomId &&
          b.startDate === tanggal,
      )
      .map((b) => [U.toMin(b.startTime), U.toMin(b.endTime)]);
    const gabung = [];
    for (const [mulai, selesai] of mergeSort(data, (a, b) => a[0] - b[0])) {
      const akhir = gabung[gabung.length - 1];
      if (akhir && mulai <= akhir[1]) akhir[1] = Math.max(akhir[1], selesai);
      else gabung.push([mulai, selesai]);
    }
    return gabung;
  }

  /* Dari tiap celah kosong, ambil jam terdekat dengan keinginan pemohon */
  function cariSlot({
    bookings,
    rooms,
    roomId,
    tanggal,
    mulai,
    selesai,
    peserta,
    minimal = 0,
    maks = 3,
  }) {
    const durasi = selesai - mulai;
    if (durasi <= 0) return [];
    const buka = Math.max(U.toMin(U.OPEN_HOUR), Math.ceil(minimal / 15) * 15);
    const tutup = U.toMin(U.CLOSE_HOUR);
    const saran = [];
    for (const room of rooms) {
      if (room.capacity < peserta) continue;
      let awal = buka;
      /* [tutup, tutup] = penanda akhir agar celah terakhir ikut diperiksa */
      for (const [s, e] of [
        ...jadwalTerisi(bookings, room.id, tanggal),
        [tutup, tutup],
      ]) {
        if (s - awal >= durasi) {
          const jam = Math.min(Math.max(mulai, awal), s - durasi);
          saran.push({
            roomId: room.id,
            roomName: room.name,
            startTime: keJam(jam),
            endTime: keJam(jam + durasi),
            pindah: room.id === roomId ? 0 : 1,
            selisih: Math.abs(jam - mulai),
          });
        }
        awal = Math.max(awal, e);
      }
    }
    /* Prioritas: aula yang dipilih, lalu jam terdekat */
    return mergeSort(
      saran,
      (a, b) => a.pindah - b.pindah || a.selisih - b.selisih,
    ).slice(0, maks);
  }

  /* Greedy: dahulukan yang selesai paling awal */
  function rekomendasiSetujui(bookings) {
    const calon = bookings.filter(
      (b) =>
        b.status === "diteruskan" &&
        !U.findConflict(b, bookings, ["disetujui"], b.id),
    );
    const urut = mergeSort(
      calon,
      (a, b) =>
        U.toMin(a.endTime) - U.toMin(b.endTime) || a.createdAt - b.createdAt,
    );
    const selesaiTerakhir = {};
    const terpilih = new Set();
    for (const b of urut) {
      const kunci = `${b.roomId}|${b.startDate}`;
      if (U.toMin(b.startTime) >= (selesaiTerakhir[kunci] || 0)) {
        terpilih.add(b.id);
        selesaiTerakhir[kunci] = U.toMin(b.endTime);
      }
    }
    return terpilih;
  }

  return { mergeSort, jadwalTerisi, cariSlot, rekomendasiSetujui };
})();
