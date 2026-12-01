/* AUSORA — usermenu.js
 * Dropdown akun di topbar (Profil, Kata sandi, Keluar).
 * Tombol #profileBtn, #passBtn, #logoutBtn tetap sama, jadi account.js dan Auth.logout tidak berubah.
 * Dibuka dengan klik; ditutup dengan klik di luar, Esc, atau memilih menu. Mendukung panah atas/bawah. */
(() => {
  const root = document.getElementById("userMenu");
  if (!root) return;
  const btn = root.querySelector(".usermenu-trigger");
  const list = root.querySelector(".usermenu-list");
  const items = () => [...list.querySelectorAll('[role="menuitem"]')];

  function syncHead() {
    const name = document.getElementById("userName");
    const role = document.getElementById("userRole");
    list.querySelector("[data-um-name]").textContent = name ? name.textContent : "";
    list.querySelector("[data-um-role]").textContent = role ? role.textContent : "";
  }

  function open(focusFirst) {
    syncHead();
    list.hidden = false;
    btn.setAttribute("aria-expanded", "true");
    if (focusFirst) items()[0].focus();
  }

  function close(returnFocus) {
    if (list.hidden) return;
    list.hidden = true;
    btn.setAttribute("aria-expanded", "false");
    if (returnFocus) btn.focus();
  }

  btn.addEventListener("click", () => (list.hidden ? open(false) : close(false)));

  btn.addEventListener("keydown", (e) => {
    if (e.key === "ArrowDown") {
      e.preventDefault();
      open(true);
    }
  });

  list.addEventListener("keydown", (e) => {
    const els = items();
    const i = els.indexOf(document.activeElement);
    if (e.key === "ArrowDown") {
      e.preventDefault();
      els[(i + 1) % els.length].focus();
    } else if (e.key === "ArrowUp") {
      e.preventDefault();
      els[(i - 1 + els.length) % els.length].focus();
    } else if (e.key === "Home") {
      e.preventDefault();
      els[0].focus();
    } else if (e.key === "End") {
      e.preventDefault();
      els[els.length - 1].focus();
    } else if (e.key === "Tab") {
      close(false);
    }
  });

  /* Memilih menu: tutup dropdown (aksinya dipasang oleh account.js / auth.js pada tombolnya) */
  list.addEventListener("click", (e) => {
    if (e.target.closest('[role="menuitem"]')) close(false);
  });

  document.addEventListener("click", (e) => {
    if (!root.contains(e.target)) close(false);
  });

  document.addEventListener("keydown", (e) => {
    if (e.key === "Escape") close(true);
  });
})();
