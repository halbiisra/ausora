/* AUSORA — calendar.js
 * Komponen kalender bulanan. Klik tanggal -> onSelect(tanggalISO).
 * Dipakai bersama oleh mode client dan mode admin. */
function createCalendar(root, { onSelect, initialDate } = {}) {
  const start = U.parse(initialDate || U.today());
  let year = start.getFullYear();
  let month = start.getMonth();
  let selected = initialDate || U.today();
  let focusNav = null;
  let view = "day"; // "day" | "month" (pilih bulan) | "year" (pilih tahun)
  let yearPageStart = 0; // tahun pertama pada halaman pilih-tahun (12 tahun per halaman)
  const todayKey = U.today();
  const thisYear = U.parse(todayKey).getFullYear();
  const thisMonth = U.parse(todayKey).getMonth();
  const MON_S = ["Jan", "Feb", "Mar", "Apr", "Mei", "Jun", "Jul", "Agu", "Sep", "Okt", "Nov", "Des"];
  const yearPageOf = (y) => y - (((y % 12) + 12) % 12); // awal halaman 12 tahun yang memuat y

  /* Hitung penanda per tanggal untuk bulan yang tampil (pemesanan multi-hari ikut dihitung). */
  function marks() {
    const first = U.iso(new Date(year, month, 1));
    const last = U.iso(new Date(year, month + 1, 0));
    const m = {};
    Store.bookings.all().forEach((b) => {
      if (
        U.INACTIVE.includes(b.status) ||
        b.endDate < first ||
        b.startDate > last
      )
        return;
      let d = b.startDate < first ? first : b.startDate;
      const end = b.endDate > last ? last : b.endDate;
      while (d <= end) {
        (m[d] = m[d] || { disetujui: 0, menunggu: 0 })[
          b.status === "disetujui" ? "disetujui" : "menunggu"
        ]++;
        d = U.addDays(d, 1);
      }
    });
    return m;
  }

  /* Pilih bulan (12 kotak) — judul tahun bisa diklik untuk pindah ke pilih tahun */
  function renderMonths() {
    const cells = U.MONTHS.map((name, i) => {
      const cls = ["cal-pick"];
      if (i === month) cls.push("is-selected");
      if (year === thisYear && i === thisMonth) cls.push("is-today");
      return `<button type="button" class="${cls.join(" ")}" data-pick-month="${i}" aria-pressed="${i === month}" aria-label="${name} ${year}">${MON_S[i]}</button>`;
    }).join("");
    root.innerHTML = `
      <div class="cal-head">
        <button type="button" class="icon-btn" data-nav-year="-1" aria-label="Tahun sebelumnya">‹</button>
        <div class="cal-title"><button type="button" class="cal-title-btn" data-open="year" aria-label="Pilih tahun, saat ini ${year}">${year}</button></div>
        <button type="button" class="icon-btn" data-nav-year="1" aria-label="Tahun berikutnya">›</button>
      </div>
      <div class="cal-picker cal-picker-month" role="group" aria-label="Pilih bulan tahun ${year}">${cells}</div>
      <div class="cal-foot">
        <button type="button" class="btn ghost sm" data-back>Kembali ke kalender</button>
        <button type="button" class="btn ghost sm" data-today>Hari ini</button>
      </div>`;
    const cur = root.querySelector(".cal-pick.is-selected") || root.querySelector(".cal-pick");
    if (cur) cur.focus();
  }

  /* Pilih tahun (12 tahun per halaman) */
  function renderYears() {
    const from = yearPageStart;
    let cells = "";
    for (let y = from; y < from + 12; y++) {
      const cls = ["cal-pick"];
      if (y === year) cls.push("is-selected");
      if (y === thisYear) cls.push("is-today");
      cells += `<button type="button" class="${cls.join(" ")}" data-pick-year="${y}" aria-pressed="${y === year}">${y}</button>`;
    }
    root.innerHTML = `
      <div class="cal-head">
        <button type="button" class="icon-btn" data-nav-page="-1" aria-label="12 tahun sebelumnya">‹</button>
        <div class="cal-title"><strong>${from} – ${from + 11}</strong></div>
        <button type="button" class="icon-btn" data-nav-page="1" aria-label="12 tahun berikutnya">›</button>
      </div>
      <div class="cal-picker cal-picker-year" role="group" aria-label="Pilih tahun">${cells}</div>
      <div class="cal-foot">
        <button type="button" class="btn ghost sm" data-back>Kembali ke kalender</button>
        <button type="button" class="btn ghost sm" data-today>Hari ini</button>
      </div>`;
    const cur = root.querySelector(".cal-pick.is-selected") || root.querySelector(".cal-pick");
    if (cur) cur.focus();
  }

  function render() {
    if (view === "month") return renderMonths();
    if (view === "year") return renderYears();
    const first = new Date(year, month, 1);
    const offset = (first.getDay() + 6) % 7; // minggu dimulai Senin
    const total = new Date(year, month + 1, 0).getDate();
    const mk = marks();
    const today = U.today();

    let cells = "";
    for (let i = 0; i < offset; i++)
      cells += '<span class="cal-pad" aria-hidden="true"></span>';
    for (let d = 1; d <= total; d++) {
      const key = `${year}-${U.pad(month + 1)}-${U.pad(d)}`;
      const info = mk[key];
      const cls = ["cal-day"];
      if (key === today) cls.push("is-today");
      if (key === selected) cls.push("is-selected");
      if (key < today) cls.push("is-past");
      const dots = info
        ? `<span class="cal-dots">${info.disetujui ? '<i class="dot ok"></i>' : ""}${info.menunggu ? '<i class="dot wait"></i>' : ""}</span>`
        : "";
      const label = `${U.longDate(key)}${info ? `, ${info.disetujui + info.menunggu} jadwal` : ", kosong"}`;
      cells += `<button type="button" class="${cls.join(" ")}" data-date="${key}" aria-label="${label}" aria-pressed="${key === selected}">${d}${dots}</button>`;
    }

    root.innerHTML = `
      <div class="cal-head">
        <button type="button" class="icon-btn" data-nav="-1" aria-label="Bulan sebelumnya">‹</button>
        <div class="cal-title">
          <button type="button" class="cal-title-btn" data-open="month" aria-label="Pilih bulan, saat ini ${U.MONTHS[month]}"><strong>${U.MONTHS[month]}</strong></button>
          <button type="button" class="cal-title-btn" data-open="year" aria-label="Pilih tahun, saat ini ${year}"><span>${year}</span></button>
        </div>
        <button type="button" class="icon-btn" data-nav="1" aria-label="Bulan berikutnya">›</button>
      </div>
      <div class="cal-grid cal-dow" aria-hidden="true">${["Sen", "Sel", "Rab", "Kam", "Jum", "Sab", "Min"].map((d) => `<span>${d}</span>`).join("")}</div>
      <div class="cal-grid">${cells}</div>
      <div class="cal-foot">
        <span class="legend"><i class="dot ok"></i> Disetujui</span>
        <span class="legend"><i class="dot wait"></i> Diproses</span>
        <button type="button" class="btn ghost sm" data-today>Hari ini</button>
      </div>`;
    if (focusNav) {
      const b = root.querySelector(`[data-nav="${focusNav}"]`);
      if (b) b.focus();
      focusNav = null;
    }
  }

  root.addEventListener("click", (e) => {
    /* ---- Pilih bulan / tahun ---- */
    const open = e.target.closest("[data-open]");
    if (open) {
      if (open.dataset.open === "month") view = "month";
      else {
        view = "year";
        yearPageStart = yearPageOf(year);
      }
      render();
      return;
    }
    const pm = e.target.closest("[data-pick-month]");
    if (pm) {
      month = Number(pm.dataset.pickMonth);
      view = "day";
      render();
      const t = root.querySelector(`[data-open="month"]`);
      if (t) t.focus();
      return;
    }
    const py = e.target.closest("[data-pick-year]");
    if (py) {
      year = Number(py.dataset.pickYear);
      view = "month"; // lanjut memilih bulan pada tahun tersebut
      render();
      return;
    }
    const ny = e.target.closest("[data-nav-year]");
    if (ny) {
      year += Number(ny.dataset.navYear);
      render();
      const b = root.querySelector(`[data-nav-year="${ny.dataset.navYear}"]`);
      if (b) b.focus();
      return;
    }
    const np = e.target.closest("[data-nav-page]");
    if (np) {
      yearPageStart += 12 * Number(np.dataset.navPage);
      render();
      const b = root.querySelector(`[data-nav-page="${np.dataset.navPage}"]`);
      if (b) b.focus();
      return;
    }
    if (e.target.closest("[data-back]")) {
      view = "day";
      render();
      return;
    }

    const nav = e.target.closest("[data-nav]");
    if (nav) {
      const n = Number(nav.dataset.nav);
      month += n;
      if (month < 0) {
        month = 11;
        year--;
      }
      if (month > 11) {
        month = 0;
        year++;
      }
      focusNav = String(n);
      render();
      return;
    }
    if (e.target.closest("[data-today]")) {
      const t = U.parse(U.today());
      year = t.getFullYear();
      month = t.getMonth();
      selected = U.today();
      view = "day";
      render();
      if (onSelect) onSelect(selected);
      return;
    }
    const day = e.target.closest("[data-date]");
    if (day) {
      selected = day.dataset.date;
      render();
      const again = root.querySelector(`[data-date="${selected}"]`);
      if (again) again.focus();
      if (onSelect) onSelect(selected);
    }
  });

  root.addEventListener("keydown", (e) => {
    if (e.key === "Escape" && view !== "day") {
      e.stopPropagation();
      view = "day";
      render();
      const t = root.querySelector('[data-open="month"]');
      if (t) t.focus();
    }
  });

  render();
  return { refresh: render, getSelected: () => selected };
}
