/* AUSORA — account.js
 * Fitur umum semua peran: Edit Profil (nama + foto) & Ubah Kata Sandi (modal).
 * Pemasangan: Account.mount(user, onUpdate) — butuh tombol #profileBtn dan #passBtn. */
const Account = (() => {
  const unitOptions = (sel) =>
    U.UNITS.map(
      (u) => `<option ${u === sel ? "selected" : ""}>${U.esc(u)}</option>`,
    ).join("");

  function errBox(body) {
    return body.querySelector(".form-error");
  }
  function showErr(body, errs) {
    const el = errBox(body);
    el.hidden = false;
    el.innerHTML =
      errs.length > 1
        ? "<ul>" + errs.map((m) => `<li>${U.esc(m)}</li>`).join("") + "</ul>"
        : U.esc(errs[0]);
  }

  const CAMERA =
    '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M23 19a2 2 0 0 1-2 2H3a2 2 0 0 1-2-2V8a2 2 0 0 1 2-2h4l2-3h6l2 3h4a2 2 0 0 1 2 2Z"/><circle cx="12" cy="13" r="4"/></svg>';

  /* Foto dipotong persegi dari tengah dan dikecilkan ke 320x320 JPEG (± 20–50 KB) sebelum dikirim ke server. */
  const PHOTO_SIZE = 320;
  const PHOTO_MAX_RAW = 10 * 1024 * 1024; // batas file asli yang dipilih: 10 MB
  function resizeImage(file) {
    return new Promise((resolve, reject) => {
      if (!/^image\/(jpeg|png|webp|gif)$/i.test(file.type))
        return reject(new Error("Pilih foto berformat JPG, PNG, atau WebP."));
      if (file.size > PHOTO_MAX_RAW)
        return reject(new Error("Ukuran foto terlalu besar (maks. 10 MB)."));
      const url = URL.createObjectURL(file);
      const img = new Image();
      img.onload = () => {
        URL.revokeObjectURL(url);
        const side = Math.min(img.naturalWidth, img.naturalHeight);
        if (!side) return reject(new Error("Foto tidak dapat dibaca."));
        const sx = (img.naturalWidth - side) / 2;
        const sy = (img.naturalHeight - side) / 2;
        const c = document.createElement("canvas");
        c.width = c.height = PHOTO_SIZE;
        const ctx = c.getContext("2d");
        ctx.fillStyle = "#fff"; // PNG transparan -> latar putih
        ctx.fillRect(0, 0, PHOTO_SIZE, PHOTO_SIZE);
        ctx.drawImage(img, sx, sy, side, side, 0, 0, PHOTO_SIZE, PHOTO_SIZE);
        resolve(c.toDataURL("image/jpeg", 0.86));
      };
      img.onerror = () => {
        URL.revokeObjectURL(url);
        reject(new Error("Foto tidak dapat dibaca. Coba format JPG atau PNG."));
      };
      img.src = url;
    });
  }

  /* Edit profil: nama lengkap + foto profil. Email (serta unit untuk pemohon) ditetapkan saat pendaftaran → hanya tampil. */
  function profileModal(user, onUpdate) {
    const isAdmin = user.role === "admin";
    const body = document.createElement("div");
    body.innerHTML = `
      <div class="profile-head">
        <div class="photo-edit">
          <span class="avatar avatar-lg" id="pPhotoPrev" aria-hidden="true"></span>
          <button type="button" class="photo-cam" id="pPhotoPick" aria-label="Ubah foto profil" title="Ubah foto profil">${CAMERA}</button>
        </div>
        <div class="name-edit">
          <input id="pName" class="name-input editing" value="${U.esc(user.name)}" autocomplete="name" aria-label="Nama lengkap" maxlength="60">
          <div class="photo-actions">
            <button type="button" class="btn ghost sm" id="pPhotoDel" hidden>Hapus foto</button>
          </div>
        </div>
        <input type="file" id="pPhotoFile" accept="image/jpeg,image/png,image/webp" hidden>
      </div>
      <p class="hint photo-hint">Foto dipotong persegi otomatis. Format JPG, PNG, atau WebP.</p>
      <div class="field"><label for="pEmail">Email</label><input id="pEmail" value="${U.esc(user.email)}" disabled></div>
      ${isAdmin ? "" : `<div class="field"><label for="pUnit">Unit</label><input id="pUnit" value="${U.esc(user.unit || "")}" disabled></div>`}
      <p class="hint lock-note">Email${isAdmin ? "" : " dan unit"} ditetapkan saat pendaftaran sehingga tidak dapat diubah.</p>
      <div class="form-error" role="alert" hidden></div>`;

    const nameIn = body.querySelector("#pName");
    const prev = body.querySelector("#pPhotoPrev");
    const fileIn = body.querySelector("#pPhotoFile");
    const delBtn = body.querySelector("#pPhotoDel");
    let pending = null; // data URL foto baru yang belum disimpan
    let removing = false; // hapus foto saat Simpan

    const paintPrev = () => {
      const photo = pending || (removing ? "" : user.photo);
      UI.paintAvatar(prev, { name: nameIn.value || user.name, photo });
      delBtn.hidden = !photo;
    };
    paintPrev();
    nameIn.addEventListener("input", paintPrev);

    const pick = () => fileIn.click();
    body.querySelector("#pPhotoPick").addEventListener("click", pick);
    fileIn.addEventListener("change", async () => {
      const f = fileIn.files && fileIn.files[0];
      fileIn.value = "";
      if (!f) return;
      try {
        pending = await resizeImage(f);
        removing = false;
        errBox(body).hidden = true;
        paintPrev();
      } catch (err) {
        showErr(body, [err.message]);
      }
    });
    delBtn.addEventListener("click", () => {
      pending = null;
      removing = true;
      paintPrev();
    });

    UI.modal({
      title: "Edit profil",
      body,
      actions: [
        { label: "Batal", kind: "ghost" },
        {
          label: "Simpan",
          kind: "primary",
          onClick: async (close, bd) => {
            const btn = bd.querySelector(".modal-foot .btn.primary");
            btn.disabled = true;
            try {
              /* 1) foto (bila diubah) */
              if (pending) {
                const r = await Auth.setPhoto(pending);
                if (!r.ok) return showErr(body, r.errors);
              } else if (removing && user.photo) {
                const r = await Auth.removePhoto();
                if (!r.ok) return showErr(body, r.errors);
              }
              /* 2) nama */
              const res = Auth.updateProfile(user.id, { name: nameIn.value });
              if (!res.ok) return showErr(body, res.errors);
              await Store.flush();
              close();
              UI.toast("Profil diperbarui.", "ok");
              if (onUpdate) onUpdate(Store.users.get(user.id) || res.user);
            } finally {
              btn.disabled = false;
            }
          },
        },
      ],
    });
  }

  function passwordModal(user) {
    const body = document.createElement("div");
    body.innerHTML = `
      <div class="field"><label for="wOld">Kata Sandi lama</label><input id="wOld" type="password" autocomplete="current-password"></div>
      <div class="field"><label for="wNew">Kata Sandi baru</label><input id="wNew" type="password" autocomplete="new-password"></div>
      <div class="field"><label for="wNew2">Ulangi Kata Sandi baru</label><input id="wNew2" type="password" autocomplete="new-password"></div>
      <div class="form-error" role="alert" hidden></div>`;
    UI.modal({
      title: "Ubah kata sandi",
      body,
      actions: [
        { label: "Batal", kind: "ghost" },
        {
          label: "Simpan",
          kind: "primary",
          onClick: async (close) => {
            const res = await Auth.changePassword(
              user.id,
              body.querySelector("#wOld").value,
              body.querySelector("#wNew").value,
              body.querySelector("#wNew2").value,
            );
            if (!res.ok) {
              showErr(body, res.errors);
              return;
            }
            close();
            UI.toast("Kata sandi diperbarui.", "ok");
          },
        },
      ],
    });
  }

  function mount(user, onUpdate) {
    document
      .getElementById("profileBtn")
      .addEventListener("click", () =>
        profileModal(Store.users.get(user.id), onUpdate),
      );
    document
      .getElementById("passBtn")
      .addEventListener("click", () => passwordModal(Store.users.get(user.id)));
  }

  return { mount, unitOptions };
})();
