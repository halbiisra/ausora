/* AUSORA — login.js (halaman index.html) */
(async () => {
  await Store.init();
  const existing = Auth.current();
  if (existing) {
    Auth.redirect(existing);
    return;
  }

  const $ = (s) => document.querySelector(s);
  const loginForm = $("#loginForm");
  const registerForm = $("#registerForm");

  function showError(el, msgs) {
    const list = [].concat(msgs);
    el.hidden = false;
    el.innerHTML =
      list.length > 1
        ? "<ul>" + list.map((m) => `<li>${U.esc(m)}</li>`).join("") + "</ul>"
        : U.esc(list[0]);
  }

  /* Tab Login / Daftar */
  function setTab(which) {
    const isLogin = which === "login";
    loginForm.hidden = !isLogin;
    registerForm.hidden = isLogin;
    $("#tabLogin").classList.toggle("active", isLogin);
    $("#tabRegister").classList.toggle("active", !isLogin);
    $("#tabLogin").setAttribute("aria-selected", isLogin);
    $("#tabRegister").setAttribute("aria-selected", !isLogin);
  }
  $("#tabLogin").addEventListener("click", () => setTab("login"));
  $("#tabRegister").addEventListener("click", () => setTab("register"));

  /* Ikon mata lihat/sembunyi Kata Sandi dipasang otomatis oleh UI.revealify (ui.js) */


  /* Login */
  loginForm.addEventListener("submit", async (e) => {
    e.preventDefault();
    const err = $("#loginError");
    const btn = loginForm.querySelector('button[type="submit"]');
    btn.disabled = true;
    const res = await Auth.login($("#lUser").value, $("#lPass").value);
    btn.disabled = false;
    if (!res.ok) {
      showError(err, res.error);
      return;
    }
    err.hidden = true;
    Auth.redirect(res.user, { welcome: true });
  });

  /* Daftar (pemohon / guru) */
  $("#rUnit").insertAdjacentHTML(
    "beforeend",
    U.UNITS.map((u) => `<option>${U.esc(u)}</option>`).join(""),
  );
  registerForm.addEventListener("submit", async (e) => {
    e.preventDefault();
    const f = registerForm.elements;
    const btn = registerForm.querySelector('button[type="submit"]');
    btn.disabled = true;
    const res = await Auth.register({
      name: f.name.value,
      unit: f.unit.value,
      email: f.email.value,
      password: f.password.value,
      password2: f.password2.value,
    });
    btn.disabled = false;
    if (!res.ok) {
      showError($("#registerError"), res.errors);
      return;
    }
    Auth.redirect(res.user, { welcome: true });
  });

  /* Lupa Kata Sandi — OTP lewat email, 3 langkah dalam satu modal:
   *   1) isi email akun  2) masukkan kode 6 digit yang dikirim ke email  3) buat password baru.
   * Berlaku untuk semua peran (pemohon, Admin TU, Admin Kepala Unit). Kode dibuat & diperiksa di server (api/auth.php). */
  function forgotFlow(prefillEmail) {
    const body = document.createElement("div");
    body.className = "fp";
    body.innerHTML = `
      <ol class="fp-steps" aria-hidden="true"><li class="on">Email</li><li>Kode OTP</li><li>Kata Sandi baru</li></ol>

      <form class="fp-step" data-step="1" novalidate>
        <p class="fp-lead">Masukkan email akun Anda. Kami kirim <strong>kode OTP 6 digit</strong> ke email tersebut.</p>
        <div class="field"><label for="fpEmail">Email</label>
          <input id="fpEmail" type="email" autocomplete="email" autocapitalize="none" value="${U.esc(prefillEmail || "")}" required></div>
        <div class="form-error" role="alert" hidden></div>
        <button type="submit" class="btn primary block">Kirim kode OTP</button>
      </form>

      <form class="fp-step" data-step="2" novalidate hidden>
        <p class="fp-lead">Kode dikirim ke <strong data-fp-email></strong>. Cek kotak masuk (atau folder spam), lalu masukkan 6 digit kode.</p>
        <div class="otp" role="group" aria-label="Kode OTP 6 digit">
          ${[0, 1, 2, 3, 4, 5].map((i) => `<input class="otp-box" inputmode="numeric" pattern="[0-9]*" maxlength="1" autocomplete="${i === 0 ? "one-time-code" : "off"}" aria-label="Digit ${i + 1}">`).join("")}
        </div>
        <p class="fp-timer" aria-live="polite"><span data-fp-exp></span></p>
        <div class="form-error" role="alert" hidden></div>
        <button type="submit" class="btn primary block">Verifikasi kode</button>
        <div class="fp-row">
          <button type="button" class="link" data-fp-resend disabled>Kirim ulang kode</button>
          <button type="button" class="link" data-fp-change>Ganti email</button>
        </div>
      </form>

      <form class="fp-step" data-step="3" novalidate hidden>
        <p class="fp-lead">Kode benar. Buat Kata Sandi baru untuk akun Anda.</p>
        <div class="field"><label for="fpPass">Kata Sandi baru</label>
          <input id="fpPass" type="password" autocomplete="new-password" required></div>
        <div class="field"><label for="fpPass2">Ulangi Kata Sandi baru</label>
          <input id="fpPass2" type="password" autocomplete="new-password" required></div>
        <div class="form-error" role="alert" hidden></div>
        <button type="submit" class="btn primary block">Simpan Kata Sandi baru</button>
      </form>`;

    const modal = UI.modal({ title: "Lupa Kata sandi", body });
    const steps = [...body.querySelectorAll(".fp-step")];
    const dots = [...body.querySelectorAll(".fp-steps li")];
    const boxes = [...body.querySelectorAll(".otp-box")];
    const emailIn = body.querySelector("#fpEmail");
    const resendBtn = body.querySelector("[data-fp-resend]");
    let email = "";
    let tick = null;
    let resendAt = 0;
    let expAt = 0;

    const stepEl = (n) => steps[n - 1];
    const errOf = (n) => stepEl(n).querySelector(".form-error");
    const say = (n, msg) => {
      const el = errOf(n);
      el.hidden = !msg;
      el.textContent = msg || "";
    };
    const busy = (n, on) => {
      stepEl(n).querySelectorAll("button, input").forEach((x) => (x.disabled = on));
      if (!on && n === 2) paintTimer();
    };

    function go(n) {
      steps.forEach((el, i) => (el.hidden = i !== n - 1));
      dots.forEach((d, i) => d.classList.toggle("on", i < n));
      const first = stepEl(n).querySelector("input:not([disabled])");
      if (first) first.focus();
    }

    /* Hitung mundur: tombol kirim ulang aktif setelah 60 detik; kode kedaluwarsa 10 menit */
    function paintTimer() {
      const now = Date.now();
      const wait = Math.max(0, Math.ceil((resendAt - now) / 1000));
      const left = Math.max(0, Math.ceil((expAt - now) / 1000));
      resendBtn.disabled = wait > 0;
      resendBtn.textContent = wait > 0 ? `Kirim ulang kode (${wait} dtk)` : "Kirim ulang kode";
      const t = body.querySelector("[data-fp-exp]");
      t.textContent =
        left > 0
          ? `Kode berlaku ${Math.floor(left / 60)}:${String(left % 60).padStart(2, "0")} lagi.`
          : "Kode sudah kedaluwarsa. Kirim ulang kode.";
    }
    function startTimers(r) {
      resendAt = Date.now() + (r.cooldown || 60) * 1000;
      expAt = Date.now() + (r.ttl || 600) * 1000;
      clearInterval(tick);
      tick = setInterval(() => {
        if (!document.body.contains(body)) return clearInterval(tick);
        paintTimer();
      }, 1000);
      paintTimer();
    }

    async function sendCode(fromStep) {
      say(fromStep, "");
      busy(fromStep, true);
      const r = await Auth.forgotRequest(email);
      busy(fromStep, false);
      if (!r.ok) {
        say(fromStep, r.error);
        return false;
      }
      body.querySelector("[data-fp-email]").textContent = email;
      boxes.forEach((b) => (b.value = ""));
      startTimers(r);
      return true;
    }

    /* Langkah 1: kirim kode */
    stepEl(1).addEventListener("submit", async (e) => {
      e.preventDefault();
      email = emailIn.value.trim().toLowerCase();
      if (!/^\S+@\S+\.\S+$/.test(email)) return say(1, "Masukkan alamat email yang valid.");
      if (await sendCode(1)) {
        go(2);
        UI.toast("Jika email terdaftar, kode OTP sudah dikirim.", "ok");
      }
    });

    /* Langkah 2: kotak OTP (otomatis pindah, tempel 6 digit, backspace, panah) */
    const code = () => boxes.map((b) => b.value).join("");
    boxes.forEach((box, i) => {
      box.addEventListener("input", () => {
        box.value = box.value.replace(/\D/g, "").slice(-1);
        if (box.value && i < 5) boxes[i + 1].focus();
        if (code().length === 6) stepEl(2).requestSubmit();
      });
      box.addEventListener("keydown", (e) => {
        if (e.key === "Backspace" && !box.value && i > 0) {
          boxes[i - 1].value = "";
          boxes[i - 1].focus();
        } else if (e.key === "ArrowLeft" && i > 0) boxes[i - 1].focus();
        else if (e.key === "ArrowRight" && i < 5) boxes[i + 1].focus();
      });
      box.addEventListener("focus", () => box.select());
      box.addEventListener("paste", (e) => {
        const digits = ((e.clipboardData || window.clipboardData).getData("text") || "").replace(/\D/g, "").slice(0, 6);
        if (!digits) return;
        e.preventDefault();
        boxes.forEach((b, k) => (b.value = digits[k] || ""));
        boxes[Math.min(digits.length, 5)].focus();
        if (digits.length === 6) stepEl(2).requestSubmit();
      });
    });
    stepEl(2).addEventListener("submit", async (e) => {
      e.preventDefault();
      if (code().length !== 6) return say(2, "Masukkan 6 digit kode OTP.");
      say(2, "");
      busy(2, true);
      const r = await Auth.forgotVerify(email, code());
      busy(2, false);
      if (!r.ok) {
        say(2, r.error);
        boxes.forEach((b) => (b.value = ""));
        boxes[0].focus();
        return;
      }
      clearInterval(tick);
      go(3);
    });
    resendBtn.addEventListener("click", async () => {
      if (await sendCode(2)) {
        UI.toast("Kode OTP baru sudah dikirim.", "ok");
        boxes[0].focus();
      }
    });
    body.querySelector("[data-fp-change]").addEventListener("click", () => {
      clearInterval(tick);
      say(1, "");
      go(1);
    });

    /* Langkah 3: Kata Sandi baru */
    stepEl(3).addEventListener("submit", async (e) => {
      e.preventDefault();
      say(3, "");
      busy(3, true);
      const r = await Auth.forgotReset(body.querySelector("#fpPass").value, body.querySelector("#fpPass2").value);
      busy(3, false);
      if (!r.ok) return say(3, r.error);
      modal.close();
      $("#lUser").value = email;
      $("#lPass").value = "";
      $("#lPass").focus();
      UI.toast("Kata Sandi berhasil diubah. Silakan login dengan Kata Sandi baru.", "ok", 6000);
    });
  }
  $("#forgotBtn").addEventListener("click", () => forgotFlow($("#lUser").value.trim()));
})();
