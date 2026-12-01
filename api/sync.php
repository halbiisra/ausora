<?php
/* AUSORA — sync.php
 * GET: seluruh data yang BOLEH dilihat pengguna yang sedang login.
 *  - Admin (TU / Kepala_Unit): semua pengguna, permohonan, aula.
 *  - Pemohon: akunnya sendiri + daftar admin (untuk notifikasi), permohonan miliknya +
 *    jadwal terisi milik orang lain (tanpa data pribadi). */
require __DIR__ . '/bootstrap.php';

$me = me();
if (!$me) send(['ok' => true, 'me' => null, 'users' => [], 'rooms' => [], 'bookings' => [], 'notifs' => [], 'mails' => [], 'units' => unit_names()]);
$admin = is_admin($me);
$mid = (int)$me['id_pengguna'];

/* Pengguna */
$users = [];
if ($admin) {
    foreach (q(USER_SELECT . ' ORDER BY p.id_pengguna')->fetchAll() as $r) $users[] = u_out($r, true);
} else {
    $users[] = u_out($me, true);
    foreach (q(USER_SELECT . " WHERE p.peran <> 'Pemohon' AND p.status_akun = 'Aktif'")->fetchAll() as $r) $users[] = u_out($r, false);
}

$rooms = array_map('room_out', q('SELECT * FROM aula ORDER BY nama_aula')->fetchAll());

/* Permohonan */
$bookings = [];
if ($admin) {
    foreach (q(BOOKING_SELECT . ' ORDER BY p.dibuat_pada DESC')->fetchAll() as $r) $bookings[] = b_out($r, true);
} else {
    foreach (q(BOOKING_SELECT . ' WHERE p.id_pemohon = ? ORDER BY p.dibuat_pada DESC', [$mid])->fetchAll() as $r) $bookings[] = b_out($r, true);
    $others = q(BOOKING_SELECT . " WHERE p.id_pemohon <> ? AND p.status IN ('Menunggu','Diteruskan','Disetujui')
                                   AND p.tanggal_peminjaman >= CURDATE() - INTERVAL 62 DAY", [$mid])->fetchAll();
    foreach ($others as $r) $bookings[] = b_out($r, false);
}

/* Notifikasi: kanal Aplikasi (lonceng) dan Email (kotak email pemohon) */
$notifs = array_map('n_out', q("SELECT * FROM notifikasi WHERE id_penerima = ? AND kanal = 'Aplikasi' ORDER BY dibuat_pada DESC, id_notifikasi DESC LIMIT 300", [$mid])->fetchAll());
$mails = $admin ? [] : array_map('m_out', q("SELECT n.*, p.email FROM notifikasi n JOIN pengguna p ON p.id_pengguna = n.id_penerima
        WHERE n.id_penerima = ? AND n.kanal = 'Email' ORDER BY n.dibuat_pada DESC, n.id_notifikasi DESC LIMIT 300", [$mid])->fetchAll());

send(['ok' => true, 'me' => u_out($me, true), 'users' => $users, 'rooms' => $rooms, 'bookings' => $bookings,
      'notifs' => $notifs, 'mails' => $mails, 'units' => unit_names(), 'serverTime' => now_dt()]);
