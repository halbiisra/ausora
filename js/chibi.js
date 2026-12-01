/* AUSORA — chibi.js : ngumpet saat mengetik password, mengintip saat password ditampilkan */
(() => {
  const card = document.querySelector(".login-card");
  const tim = card && card.querySelector(".tim");
  if (!tim) return;

  function cek() {
    /* .input-wrap dibuat ui.js, hanya membungkus input password dan tombol mata */
    const aktif = document.activeElement;
    const wrap = card.contains(aktif) ? aktif.closest(".input-wrap") : null;
    const terlihat = !!wrap && wrap.querySelector("input").type === "text";
    tim.classList.toggle("tutup", !!wrap && !terlihat);
    tim.classList.toggle("intip", terlihat);
  }

  card.addEventListener("focusin", cek);
  card.addEventListener("focusout", () => setTimeout(cek));
  card.addEventListener("click", cek); /* setelah ikon mata mengubah tipe input */
})();