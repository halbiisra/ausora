/* AUSORA — auth.js
 * Login (email), registrasi pemohon, edit profil, foto profil, ubah kata sandi, lupa kata sandi (OTP email), penjaga halaman,
 * dan pengalihan otomatis berdasarkan peran:
 *   admin (TU / Kepala Unit) -> admin.html  (menu menyesuaikan jenis admin)
 *   client (Pemohon / guru)  -> client.html
 * Akun TU & Kepala Unit dibuat saat penyiapan sistem; pemohon mendaftar sendiri. */
const Auth = (() => {
  const home = (u) => (u.role === "admin" ? "admin.html" : "client.html");

  function current() {
    const s = Store.session.get();
    const u = s ? Store.users.get(s.id) : null;
    return u && u.active !== false ? u : null;
  }

  /* Hasil (Promise): { ok, user } atau { ok:false, error } — diperiksa oleh server (api/auth.php) */
  async function login(identity, password) {
    try {
      const r = await Store.api("auth.php", { action: "login", identity, password });
      return r.ok ? { ok: true, user: r.user } : { ok: false, error: r.error };
    } catch (err) {
      return { ok: false, error: err.message };
    }
  }

  /* Validasi data akun pemohon (nama, unit, email, password). Server memeriksa ulang. */
  function validateAccount(d, { ignoreId = null, needPassword = true } = {}) {
    const errors = [];
    const name = (d.name || "").trim();
    const email = (d.email || "").trim();
    if (name.length < 3) errors.push("Nama lengkap minimal 3 karakter.");
    if (!U.UNITS.includes(d.unit)) errors.push("Pilih unit.");
    if (!/^\S+@\S+\.\S+$/.test(email)) errors.push("Format email tidak valid.");
    else {
      const dupE = Store.users.byLogin(email);
      if (dupE && dupE.id !== ignoreId) errors.push("Email sudah terdaftar.");
    }
    if (needPassword || d.password) {
      if ((d.password || "").length < 6)
        errors.push("Kata Sandi minimal 6 karakter.");
      if (d.password !== d.password2)
        errors.push("Konfirmasi Kata Sandi tidak sama.");
    }
    return errors;
  }

  /* Pendaftaran pemohon (Promise). Format dicek di browser, keunikan & aturan lain dicek server. */
  async function register(d) {
    const errors = validateAccount(d);
    if (errors.length) return { ok: false, errors };
    try {
      const r = await Store.api("auth.php", {
        action: "register",
        name: d.name.trim(),
        email: d.email.trim(),
        password: d.password,
        password2: d.password2,
        unit: d.unit,
      });
      return r.ok
        ? { ok: true, user: r.user }
        : { ok: false, errors: r.errors || [r.error] };
    } catch (err) {
      return { ok: false, errors: [err.message] };
    }
  }

  /* Edit profil sendiri: HANYA nama lengkap. Email (dan unit pemohon) ditetapkan saat pendaftaran. */
  function updateProfile(id, d) {
    const name = (d.name || "").trim();
    if (name.length < 3)
      return { ok: false, errors: ["Nama lengkap minimal 3 karakter."] };
    /* Disimpan ke server; bila ditolak, muncul pemberitahuan dan data dikembalikan. */
    return { ok: true, user: Store.users.update(id, { name }) };
  }

  /* Promise: password lama diverifikasi oleh server. */
  async function changePassword(id, oldPw, newPw, newPw2) {
    const errors = [];
    if ((newPw || "").length < 6)
      errors.push("Kata sandi baru minimal 6 karakter.");
    if (newPw !== newPw2) errors.push("Konfirmasi Kata Sandi baru tidak sama.");
    if (newPw && newPw === oldPw)
      errors.push("Kata Sandi baru harus berbeda dari yang lama.");
    if (errors.length) return { ok: false, errors };
    try {
      const r = await Store.api("auth.php", { action: "change_password", old: oldPw, new: newPw, new2: newPw2 });
      return r.ok ? { ok: true } : { ok: false, errors: r.errors || [r.error] };
    } catch (err) {
      return { ok: false, errors: [err.message] };
    }
  }

  /* ---------- Foto profil (Promise). Foto sudah dikecilkan di browser (lihat Account.resizeImage). ---------- */
  async function setPhoto(dataUrl) {
    try {
      const r = await Store.api("auth.php", { action: "set_photo", data: dataUrl });
      if (!r.ok) return { ok: false, errors: r.errors || [r.error] };
      return { ok: true, user: Store.users.refresh(r.user) };
    } catch (err) {
      return { ok: false, errors: [err.message] };
    }
  }
  async function removePhoto() {
    try {
      const r = await Store.api("auth.php", { action: "remove_photo" });
      if (!r.ok) return { ok: false, errors: r.errors || [r.error] };
      return { ok: true, user: Store.users.refresh(r.user) };
    } catch (err) {
      return { ok: false, errors: [err.message] };
    }
  }

  /* ---------- Lupa kata sandi via OTP email (Promise; hasil { ok } atau { ok:false, error }) ---------- */
  async function forgotCall(payload) {
    try {
      const r = await Store.api("auth.php", payload);
      return r.ok ? r : { ok: false, error: r.error };
    } catch (err) {
      return { ok: false, error: err.message };
    }
  }
  const forgotRequest = (email) => forgotCall({ action: "forgot_request", email });
  const forgotVerify = (email, code) => forgotCall({ action: "forgot_verify", email, code });
  async function forgotReset(password, password2) {
    const errors = [];
    if ((password || "").length < 6) errors.push("Kata Sandi baru minimal 6 karakter.");
    if (password !== password2) errors.push("Konfirmasi Kata Sandi tidak sama.");
    if (errors.length) return { ok: false, error: errors[0], errors };
    const r = await forgotCall({ action: "forgot_reset", password, password2 });
    return r.ok ? r : { ok: false, error: r.error, errors: [r.error] };
  }

  function guard(allowedRoles) {
    const u = current();
    if (!u) {
      location.replace("index.html");
      return null;
    }
    if (!allowedRoles.includes(u.role)) {
      location.replace(home(u));
      return null;
    }
    return u;
  }

  /* Setelah login/daftar baru: tampilkan halaman Selamat datang (welcome.html) lebih dulu.
   * Tanpa opsi, langsung ke halaman utama (mis. pengguna yang sudah login membuka index.html). */
  function redirect(u, { welcome = false } = {}) {
    location.replace(welcome ? "welcome.html" : home(u));
  }
  function logout() {
    Store.api("auth.php", { action: "logout" })
      .catch(() => {})
      .finally(() => {
        Store.session.clear();
        location.replace("index.html");
      });
  }

  return {
    current,
    login,
    register,
    validateAccount,
    updateProfile,
    changePassword,
    setPhoto,
    removePhoto,
    forgotRequest,
    forgotVerify,
    forgotReset,
    home,
    guard,
    redirect,
    logout,
  };
})();
