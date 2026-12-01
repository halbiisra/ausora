/* AUSORA — idle.js : keluar otomatis kalau lama nggak ada aktivitas */
(() => {
  const BATAS_MENIT = 10;       // diam segini lama -> keluar otomatis
  const PERINGATAN_DETIK = 60;  // peringatan muncul segini detik sebelum keluar
  const KEY = "ausora_aktivitas_terakhir";

  const BATAS = BATAS_MENIT * 60 * 1000;
  const WARN = PERINGATAN_DETIK * 1000;

  let terakhir = Date.now();
  let peringatan = false;
  let modal = null;
  let jalan = true;

  // catat aktivitas (juga dibagi ke tab lain lewat localStorage)
  function catat() {
    terakhir = Date.now();
    try { localStorage.setItem(KEY, String(terakhir)); } catch (e) {}
  }
  function bacaTerakhir() {
    try {
      const v = Number(localStorage.getItem(KEY));
      if (v > terakhir) terakhir = v;
    } catch (e) {}
    return terakhir;
  }

  // gerakan user = aktivitas (dibatasi 1x per detik biar ringan)
  let tahan = 0;
  ["mousemove", "mousedown", "keydown", "scroll", "touchstart", "wheel"].forEach((ev) =>
    window.addEventListener(
      ev,
      () => {
        if (peringatan) return;                 // saat peringatan muncul, harus klik tombol
        const n = Date.now();
        if (n - tahan < 1000) return;
        tahan = n;
        catat();
      },
      { passive: true, capture: true }
    )
  );

  function tutupPeringatan() {
    peringatan = false;
    if (modal) { modal.close(); modal = null; }
  }

  function tampilPeringatan(sisa) {
    if (modal) {
      const el = modal.el.querySelector("#idleSisa");
      if (el) el.textContent = sisa;
      return;
    }
    peringatan = true;
    modal = UI.modal({
      title: "Masih di sana?",
      body: `<p>Kamu sudah lama nggak aktif. Demi keamanan, kamu akan keluar otomatis dalam <strong id="idleSisa">${sisa}</strong> detik.</p>`,
      actions: [
        { label: "Keluar sekarang", kind: "ghost", onClick: () => keluar() },
        { label: "Tetap masuk", kind: "primary", onClick: (close) => { close(); modal = null; peringatan = false; catat(); } },
      ],
    });
  }

  function keluar() {
    if (!jalan) return;
    jalan = false;
    try { sessionStorage.setItem("ausora_idle", "1"); } catch (e) {}
    Auth.logout();
  }

  // cek tiap 1 detik
  setInterval(() => {
    // modal ditutup pakai Esc / klik luar = anggap masih mau lanjut
    if (peringatan && modal && !document.body.contains(modal.el)) {
      modal = null; peringatan = false; catat(); return;
    }
    const diam = Date.now() - bacaTerakhir();
    if (diam >= BATAS) return keluar();
    if (diam >= BATAS - WARN) tampilPeringatan(Math.ceil((BATAS - diam) / 1000));
    else if (peringatan) tutupPeringatan();   // user aktif di tab lain
  }, 1000);

  catat();
})();