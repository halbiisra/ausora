<?php
/* Ausora — notify.php
 * Mengisi tabel `notifikasi` (kanal Aplikasi & Email) OLEH SERVER, setelah perubahan status
 * benar-benar tersimpan — jadi tidak ada notifikasi palsu bila server menolak perubahan.
 *
 * EMAIL SEBAGAI "JEMBATAN" PEMOHON <-> ADMIN
 *   Pengajuan baru   : email konfirmasi -> Pemohon   | email "ada permohonan baru"      -> Admin TU
 *   TU meneruskan    : email progres    -> Pemohon   | email "menunggu keputusan"       -> Kepala Unit
 *   Disetujui/Ditolak: email keputusan  -> Pemohon   | email info keputusan             -> Admin TU
 *   Dibatalkan       : email konfirmasi -> Pemohon   | email info pembatalan            -> Admin TU
 *   Email ke admin memakai Reply-To = email pemohon, email ke pemohon memakai Reply-To = email TU,
 *   sehingga tombol "Balas" langsung menghubungkan kedua pihak.
 *
 * Mode email (api/config.php):  kirim_email_nyata = false -> simulasi (hanya tersimpan di tabel notifikasi)
 *                               kirim_email_nyata = true  -> dikirim lewat SMTP (api/mailer.php + config/mail.php) */

function d_longdate(string $s): string
{
    static $days = ['Minggu', 'Senin', 'Selasa', 'Rabu', 'Kamis', 'Jumat', 'Sabtu'];
    static $mon = ['Jan', 'Feb', 'Mar', 'Apr', 'Mei', 'Jun', 'Jul', 'Agu', 'Sep', 'Okt', 'Nov', 'Des'];
    $t = strtotime($s . ' 12:00:00');
    return $days[(int)date('w', $t)] . ', ' . (int)date('j', $t) . ' ' . $mon[(int)date('n', $t) - 1] . ' ' . date('Y', $t);
}
function d_wib(string $dt): string
{
    static $mon = ['Jan', 'Feb', 'Mar', 'Apr', 'Mei', 'Jun', 'Jul', 'Agu', 'Sep', 'Okt', 'Nov', 'Des'];
    $t = strtotime($dt);
    return (int)date('j', $t) . ' ' . $mon[(int)date('n', $t) - 1] . ' ' . date('Y H:i', $t) . ' WIB';
}
function b_label(array $b): string { return b_code($b['id_permohonan']) . ' (' . $b['nama_pemohon'] . ')'; }

/* $jenis: Permohonan_Baru | Diteruskan | Disetujui | Ditolak | Dibatalkan ; $kanal: Aplikasi | Email */
function push_notif(int $penerima, int $idPermohonan, string $jenis, string $kanal, string $pesan, string $statusKirim = 'Terkirim'): void
{
    q('INSERT INTO notifikasi (id_penerima, id_permohonan, jenis_notifikasi, kanal, pesan, status_baca, status_kirim, dibuat_pada)
       VALUES (?,?,?,?,?,0,?,?)', [$penerima, $idPermohonan, $jenis, $kanal, $pesan, $statusKirim, now_dt()]);
}
/* Notifikasi dalam aplikasi (lonceng) untuk semua admin aktif dengan peran tertentu */
function notify_role(string $peran, array $b, string $jenis, string $pesan): void
{
    foreach (q("SELECT id_pengguna FROM pengguna WHERE peran = ? AND status_akun = 'Aktif'", [$peran])->fetchAll() as $a) {
        push_notif((int)$a['id_pengguna'], (int)$b['id_permohonan'], $jenis, 'Aplikasi', $pesan);
    }
}

/* =====================================================================
 *  PENYUSUN ISI EMAIL
 *  Satu struktur data ($m) dirender dua kali: teks biasa (disimpan di Kotak Email & AltBody)
 *  dan HTML (yang dilihat penerima di Gmail dsb.).
 * ===================================================================== */

/* Ringkasan permohonan sebagai pasangan label => nilai */
function b_rows(array $b): array
{
    $room = one('SELECT nama_aula FROM aula WHERE id_aula = ?', [$b['id_aula']]);
    $rows = [
        'Kode'     => b_code($b['id_permohonan']),
        'Pemohon'  => $b['nama_pemohon'],
        'Unit'     => $b['nama_unit'] ?? '',
        'Ruangan'  => $room ? $room['nama_aula'] : '-',
        'Tanggal'  => d_longdate($b['tanggal_peminjaman']),
        'Waktu'    => str_replace(':', '.', substr($b['jam_mulai'], 0, 5)) . ' - ' . str_replace(':', '.', substr($b['jam_selesai'], 0, 5)),
        'Peserta'  => $b['jumlah_peserta'] . ' orang',
        'Kegiatan' => $b['nama_kegiatan'],
    ];
    return array_filter($rows, function ($v) { return $v !== '' && $v !== null; });
}

/* Isi email per (jenis kejadian, penerima = pemohon / admin).
 * Hasil: judul, warna, intro, rows (ringkasan), extra (baris tambahan), ke ('pemohon'|'admin'), subject */
function mail_parts(array $b, string $jenis, bool $untukAdmin): array
{
    $kode = b_code($b['id_permohonan']);
    $nama = $b['nama_pemohon'];
    $oleh = '';
    if (!empty($b['nama_kepala'])) {
        $oleh = $b['nama_kepala'] . (!empty($b['waktu_keputusan']) ? ' pada ' . d_wib($b['waktu_keputusan']) : '');
    }
    $m = ['rows' => b_rows($b), 'extra' => [], 'ke' => $untukAdmin ? 'admin' : 'pemohon'];

    if (!$untukAdmin) {                                          // ----- email KE PEMOHON
        $m['sapa'] = "Halo {$nama},";
        switch ($jenis) {
            case 'Permohonan_Baru':
                $m += ['judul' => 'Permohonan Diterima', 'warna' => '#2563eb', 'subject' => "[Ausora] Permohonan diterima ($kode)",
                       'intro' => 'Permohonan peminjaman aula sudah kami terima dan diteruskan ke TU untuk diperiksa. Status saat ini: MENUNGGU.'];
                break;
            case 'Diteruskan':
                $m += ['judul' => 'Permohonan Diteruskan ke Kepala Unit', 'warna' => '#d97706', 'subject' => "[Ausora] Permohonan diteruskan ($kode)",
                       'intro' => 'TU telah memeriksa permohonanmu dan meneruskannya ke Kepala Unit untuk diputuskan. Status saat ini: DITERUSKAN.'];
                if (!empty($b['catatan'])) $m['extra']['Catatan TU'] = $b['catatan'];
                break;
            case 'Disetujui':
                $m += ['judul' => 'Peminjaman Disetujui', 'warna' => '#16a34a', 'subject' => "[Ausora] Peminjaman DISETUJUI ($kode)",
                       'intro' => 'Kabar baik! Peminjaman aula telah DISETUJUI. Jadwal sudah tercatat di kalender Ausora.'];
                if ($oleh) $m['extra']['Diputuskan oleh'] = $oleh;
                break;
            case 'Ditolak':
                $m += ['judul' => 'Peminjaman Ditolak', 'warna' => '#dc2626', 'subject' => "[Ausora] Peminjaman DITOLAK ($kode)",
                       'intro' => 'Mohon maaf, peminjaman aula belum dapat disetujui. Silakan ajukan jadwal lain melalui Ausora.'];
                if ($oleh) $m['extra']['Diputuskan oleh'] = $oleh;
                $m['extra']['Alasan penolakan'] = $b['alasan_penolakan'] ?: '-';
                break;
            default: // Dibatalkan
                $m += ['judul' => 'Peminjaman Dibatalkan', 'warna' => '#6b7280', 'subject' => "[Ausora] Peminjaman DIBATALKAN ($kode)",
                       'intro' => 'Permohonan peminjaman aula telah DIBATALKAN sesuai permintaanmu. Jadwal kembali tersedia di kalender.'];
        }
        $m['salam'] = "Salam,\nTata Usaha Sekolah";
        return $m;
    }

    $m['sapa'] = 'Halo,';                                        // ----- email KE ADMIN
    switch ($jenis) {
        case 'Permohonan_Baru':
            $m += ['judul' => 'Permohonan Baru Masuk', 'warna' => '#2563eb', 'subject' => "[Ausora] Permohonan baru dari $nama ($kode)",
                   'intro' => "Ada permohonan peminjaman aula baru dari {$nama} yang menunggu pemeriksaan TU."];
            break;
        case 'Diteruskan':
            $m += ['judul' => 'Menunggu Keputusan Anda', 'warna' => '#d97706', 'subject' => "[Ausora] Menunggu keputusan: $kode ($nama)",
                   'intro' => "TU telah memeriksa dan meneruskan permohonan dari {$nama}. Mohon diputuskan (setujui/tolak)."];
            if (!empty($b['nama_tu'])) $m['extra']['Diteruskan oleh'] = $b['nama_tu'];
            if (!empty($b['catatan'])) $m['extra']['Catatan kesiapan aula'] = $b['catatan'];
            if ($b['jumlah_kursi_disiapkan'] !== null) $m['extra']['Kursi disiapkan'] = $b['jumlah_kursi_disiapkan'] . ' kursi';
            break;
        case 'Disetujui':
            $m += ['judul' => 'Permohonan Disetujui', 'warna' => '#16a34a', 'subject' => "[Ausora] DISETUJUI: $kode ($nama)",
                   'intro' => "Permohonan dari {$nama} telah DISETUJUI Kepala Unit. Pemohon sudah diberi tahu lewat email."];
            if ($oleh) $m['extra']['Diputuskan oleh'] = $oleh;
            break;
        case 'Ditolak':
            $m += ['judul' => 'Permohonan Ditolak', 'warna' => '#dc2626', 'subject' => "[Ausora] DITOLAK: $kode ($nama)",
                   'intro' => "Permohonan dari {$nama} telah DITOLAK Kepala Unit. Pemohon sudah diberi tahu lewat email."];
            if ($oleh) $m['extra']['Diputuskan oleh'] = $oleh;
            $m['extra']['Alasan penolakan'] = $b['alasan_penolakan'] ?: '-';
            break;
        default: // Dibatalkan
            $m += ['judul' => 'Permohonan Dibatalkan', 'warna' => '#6b7280', 'subject' => "[Ausora] DIBATALKAN: $kode ($nama)",
                   'intro' => "{$nama} membatalkan permohonannya. Jadwal kembali tersedia di kalender."];
    }
    if (!empty($b['email_pemohon'])) {
        $m['extra']['Kontak pemohon'] = $b['email_pemohon'] . '  (tekan "Balas" untuk menghubungi langsung)';
    }
    $m['salam'] = 'Pesan otomatis dari sistem Ausora — Peminjaman Aula Sekolah.';
    return $m;
}

function mail_text(array $m): string
{
    $out = $m['sapa'] . "\n\n" . $m['intro'] . "\n\n";
    foreach ($m['rows'] as $k => $v) $out .= str_pad($k, 10) . ': ' . $v . "\n";
    foreach ($m['extra'] as $k => $v) $out .= $k . ': ' . $v . "\n";
    return rtrim($out) . "\n\n" . $m['salam'];
}

function mail_html(array $m, string $tombolUrl = ''): string
{
    $h = function ($s) { return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); };
    $warna = $h($m['warna']);
    $rows = '';
    foreach ($m['rows'] as $k => $v) {
        $rows .= "<tr><td style='padding:6px 12px 6px 0;color:#6b7280;vertical-align:top;white-space:nowrap'>{$h($k)}</td>"
               . "<td style='padding:6px 0;color:#111827'><strong>{$h($v)}</strong></td></tr>";
    }
    $extra = '';
    foreach ($m['extra'] as $k => $v) {
        $extra .= "<p style='margin:14px 0 0;padding:10px 12px;background:#f9fafb;border-left:3px solid {$warna};color:#111827'>"
                . "<span style='color:#6b7280'>{$h($k)}</span><br>" . nl2br($h($v)) . '</p>';
    }
    $tombol = $tombolUrl
        ? "<p style='margin:22px 0 0'><a href='{$h($tombolUrl)}' style='background:{$warna};color:#ffffff;text-decoration:none;padding:10px 18px;border-radius:6px;display:inline-block;font-weight:bold'>Buka Ausora</a></p>"
        : '';
    return "<div style='background:#f3f4f6;padding:24px 12px;font-family:Arial,Helvetica,sans-serif'>"
         . "<div style='max-width:560px;margin:0 auto;background:#ffffff;border-radius:8px;overflow:hidden;border:1px solid #e5e7eb'>"
         . "<div style='background:{$warna};color:#ffffff;padding:18px 22px;font-size:18px;font-weight:bold'>{$h($m['judul'])}</div>"
         . "<div style='padding:22px;line-height:1.6;color:#111827;font-size:14px'>"
         . "<p style='margin:0 0 12px'>{$h($m['sapa'])}</p><p style='margin:0 0 16px'>{$h($m['intro'])}</p>"
         . "<table role='presentation' style='border-collapse:collapse;font-size:14px'>{$rows}</table>{$extra}{$tombol}"
         . "<p style='margin:24px 0 0;color:#6b7280;font-size:13px'>" . nl2br($h($m['salam'])) . '</p>'
         . '</div></div></div>';
}

/* =====================================================================
 *  PENGIRIMAN: satu fungsi untuk semua email (pemohon & admin)
 * ===================================================================== */

/* Kirim (atau simulasikan) satu email ke satu pengguna, lalu catat di tabel notifikasi (kanal Email).
 * Tidak pernah melempar error: kegagalan email hanya mencatat status_kirim = 'Gagal'. */
function send_email_to(int $uid, int $pid, string $jenis, array $m, ?array $replyTo): void
{
    global $CFG;
    $plain = mail_text($m);
    $status = 'Terkirim';
    if (!empty($CFG['kirim_email_nyata'])) {
        $ok = false;
        try {
            $u = one('SELECT email, nama_lengkap FROM pengguna WHERE id_pengguna = ?', [$uid]);
            if ($u) {
                require_once __DIR__ . '/mailer.php';
                $url = !empty($CFG['app_url'])
                    ? rtrim($CFG['app_url'], '/') . '/' . ($m['ke'] === 'admin' ? 'admin.html' : 'client.html') : '';
                $ok = kirimEmail($u['email'], $m['subject'], mail_html($m, $url), $plain, $replyTo, $u['nama_lengkap']);
            }
        } catch (Throwable $e) {
            error_log('Ausora notify: email ke pengguna ' . $uid . ' gagal — ' . $e->getMessage());
        }
        $status = $ok ? 'Terkirim' : 'Gagal';
    }
    push_notif($uid, $pid, $jenis, 'Email', $plain, $status);
}

/* Email ke pemohon. Reply-To = TU aktif pertama, agar pemohon bisa membalas ke sekolah. */
function email_pemohon(array $b, string $jenis): void
{
    $tu = one("SELECT email, nama_lengkap FROM pengguna WHERE peran = 'TU' AND status_akun = 'Aktif' ORDER BY id_pengguna LIMIT 1");
    send_email_to((int)$b['id_pemohon'], (int)$b['id_permohonan'], $jenis, mail_parts($b, $jenis, false),
        $tu ? ['email' => $tu['email'], 'nama' => $tu['nama_lengkap']] : null);
}

/* Email ke semua admin aktif berperan $peran. Reply-To = email pemohon. */
function email_admins(string $peran, array $b, string $jenis): void
{
    $reply = !empty($b['email_pemohon']) ? ['email' => $b['email_pemohon'], 'nama' => $b['nama_pemohon']] : null;
    $m = mail_parts($b, $jenis, true);
    foreach (q("SELECT id_pengguna FROM pengguna WHERE peran = ? AND status_akun = 'Aktif'", [$peran])->fetchAll() as $a) {
        send_email_to((int)$a['id_pengguna'], (int)$b['id_permohonan'], $jenis, $m, $reply);
    }
}

/* =====================================================================
 *  TITIK MASUK — dipanggil write.php setelah transaksi di-commit
 * ===================================================================== */

/* Pemohon baru mengajukan */
function notify_submitted(array $b): void
{
    notify_role('TU', $b, 'Permohonan_Baru', 'Permohonan baru ' . b_label($b) . ' menunggu pemeriksaan Anda.');
    email_pemohon($b, 'Permohonan_Baru');       // konfirmasi ke pemohon
    email_admins('TU', $b, 'Permohonan_Baru');  // pemberitahuan ke Admin TU
}

/* TU meneruskan ke Kepala Unit */
function notify_forwarded(array $b): void
{
    notify_role('Kepala_Unit', $b, 'Diteruskan', 'Permohonan ' . b_label($b) . ' diteruskan oleh TU — menunggu keputusan Anda.');
    email_pemohon($b, 'Diteruskan');                  // progres ke pemohon
    email_admins('Kepala_Unit', $b, 'Diteruskan');    // minta keputusan Kepala Unit
}

/* Disetujui | Ditolak | Dibatalkan: kabari pemohon (Aplikasi + Email) dan beri tahu Admin TU lewat email */
function notify_decision(array $b, string $jenis): void
{
    $pid = (int)$b['id_permohonan'];
    $label = ['Disetujui' => 'DISETUJUI', 'Ditolak' => 'DITOLAK', 'Dibatalkan' => 'DIBATALKAN'][$jenis];
    $ringkas = 'Peminjaman ' . b_code($pid) . " kini {$label}." . ($jenis === 'Ditolak' ? ' Alasan: ' . $b['alasan_penolakan'] : '');
    push_notif((int)$b['id_pemohon'], $pid, $jenis, 'Aplikasi', $ringkas);

    email_pemohon($b, $jenis);
    email_admins('TU', $b, $jenis);
}
