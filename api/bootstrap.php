<?php
/* AUSORA — bootstrap.php
 * Fungsi inti semua endpoint: koneksi database (PDO), sesi, respon JSON, input, dan
 * pengubah bentuk data dari tabel ERD (snake_case, bahasa Indonesia) ke bentuk yang dipakai
 * front-end. Kompatibel PHP 7.4+. */

$CFG = require __DIR__ . '/config.php';
date_default_timezone_set($CFG['timezone']);
error_reporting(E_ALL);
ini_set('display_errors', !empty($CFG['debug']) ? '1' : '0');
ini_set('log_errors', '1');

$https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
    || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
session_name('RUMASESS');
session_set_cookie_params(['lifetime' => 0, 'path' => '/', 'secure' => $https, 'httponly' => true, 'samesite' => 'Lax']);
session_start();

header('X-Content-Type-Options: nosniff');
header('Cache-Control: no-store');

const DOC_EXTS = ['pdf', 'jpg', 'jpeg', 'png'];
const DOC_MAX_BYTES = 1 * 1024 * 1024;           // dokumen_pendukung: maks. 1 MB
const PHOTO_MAX_BYTES = 600 * 1024;              // foto profil (sudah dikecilkan di browser, biasanya < 60 KB)
const OTP_TTL = 600;                             // masa berlaku kode OTP: 10 menit
const OTP_COOLDOWN = 60;                         // jeda minimal antar permintaan kode: 60 detik

/* ---------- Respon ---------- */
function send(array $data, int $code = 200)
{
    http_response_code($code);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}
function fail($msgs, int $code = 400)
{
    $list = array_values((array) $msgs);
    send(['ok' => false, 'error' => $list[0], 'errors' => $list], $code);
}
set_exception_handler(function ($e) {
    error_log('[AUSORA] ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
    global $CFG;
    $msg = !empty($CFG['debug']) ? $e->getMessage() : 'Terjadi kesalahan pada server.';
    send(['ok' => false, 'error' => $msg, 'errors' => [$msg]], 500);
});

/* ---------- Database ---------- */
function db(): PDO
{
    static $pdo = null;
    if ($pdo === null) {
        global $CFG;
        $pdo = new PDO(
            "mysql:host={$CFG['db_host']};dbname={$CFG['db_name']};charset=utf8mb4",
            $CFG['db_user'],
            $CFG['db_pass'],
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC, PDO::ATTR_EMULATE_PREPARES => false]
        );
        $pdo->exec("SET time_zone = '+07:00'");   // WIB
    }
    return $pdo;
}
function q(string $sql, array $params = []): PDOStatement
{
    $st = db()->prepare($sql);
    $st->execute($params);
    return $st;
}
function one(string $sql, array $params = [])
{
    $r = q($sql, $params)->fetch();
    return $r === false ? null : $r;
}

/* ---------- Input ---------- */
/* Semua POST wajib JSON: form lintas-situs tidak bisa mengirim tipe ini (anti-CSRF). */
function body(): array
{
    if ($_SERVER['REQUEST_METHOD'] !== 'POST')
        fail('Metode tidak diizinkan.', 405);
    if (stripos($_SERVER['CONTENT_TYPE'] ?? '', 'application/json') !== 0)
        fail('Permintaan tidak valid.', 415);
    $d = json_decode(file_get_contents('php://input'), true);
    if (!is_array($d))
        fail('Data tidak terbaca (mungkin ukuran unggahan melebihi batas server).');
    return $d;
}
function str($v, int $max = 255): string
{
    $s = is_string($v) ? trim($v) : (is_numeric($v) ? (string) $v : '');
    $s = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/', '', $s);
    return mb_substr($s, 0, $max);
}
function now_dt(): string
{
    return date('Y-m-d H:i:s');
}                 // WIB
function ms($dt)
{
    return $dt ? strtotime((string) $dt) * 1000 : null;
}   // DATETIME WIB -> milidetik
function client_ip(): string
{
    return substr($_SERVER['REMOTE_ADDR'] ?? '0.0.0.0', 0, 45);
}

/* ---------- Peran (ERD) <-> bentuk front-end ---------- */
function role_of(string $peran): array
{
    if ($peran === 'TU')
        return ['admin', 'tu'];
    if ($peran === 'Kepala_Unit')
        return ['admin', 'kepala'];
    return ['client', 'guru'];
}

/* ---------- Sesi & pengguna ---------- */
const USER_SELECT = 'SELECT p.*, un.nama_unit FROM pengguna p LEFT JOIN unit un ON un.id_unit = p.id_unit';

function me(): ?array
{
    static $cache = false;
    if ($cache !== false)
        return $cache;
    $uid = $_SESSION['uid'] ?? null;
    if (!$uid)
        return $cache = null;
    $u = one(USER_SELECT . " WHERE p.id_pengguna = ? AND p.status_akun = 'Aktif'", [(int) $uid]);
    if (!$u) {
        unset($_SESSION['uid']);
        return $cache = null;
    }
    return $cache = $u;
}
function need_login(): array
{
    $u = me();
    if (!$u)
        fail('Sesi berakhir. Silakan login kembali.', 401);
    return $u;
}
function is_admin(array $u): bool
{
    return $u['peran'] !== 'Pemohon';
}
function unit_id(string $nama): ?int
{
    $r = one('SELECT id_unit FROM unit WHERE nama_unit = ?', [$nama]);
    return $r ? (int) $r['id_unit'] : null;
}
function unit_names(): array
{
    return array_column(q('SELECT nama_unit FROM unit ORDER BY id_unit')->fetchAll(), 'nama_unit');
}

/* ---------- Pengubah bentuk data (tabel ERD -> front-end) ---------- */
function u_out(array $r, bool $full): array
{
    [$role, $type] = role_of($r['peran']);
    return [
        'id' => (string) $r['id_pengguna'],
        'role' => $role,
        'type' => $type,
        'name' => $r['nama_lengkap'],
        'unit' => (string) ($r['nama_unit'] ?? ''),
        'active' => $r['status_akun'] === 'Aktif',
        'email' => $full ? $r['email'] : '',
        /* URL foto (lewat api/foto.php, harus login); '' = tampilkan inisial. ?v= agar cache ikut berganti saat foto diganti */
        'photo' => !empty($r['foto_profil'])
            ? 'api/foto.php?id=' . (int) $r['id_pengguna'] . '&v=' . substr(md5($r['foto_profil']), 0, 8)
            : '',
    ];
}
function room_out(array $r): array
{
    return [
        'id' => (string) $r['id_aula'],
        'name' => $r['nama_aula'],
        'capacity' => (int) $r['kapasitas_maksimal'],
        'seats' => (int) $r['jumlah_kursi']
    ];
}

/* Satu query gabungan: permohonan + pemohon + unit + catatan TU + keputusan + dokumen */
const BOOKING_SELECT = "SELECT p.*, u.nama_lengkap AS nama_pemohon, u.email AS email_pemohon, un.nama_unit,
        ck.catatan, ck.jumlah_kursi_disiapkan, tu.nama_lengkap AS nama_tu,
        k.alasan_penolakan, k.waktu_keputusan, kp.nama_lengkap AS nama_kepala,
        d.nama_dokumen, d.tipe_dokumen, d.ukuran_dokumen, d.lokasi_dokumen
    FROM permohonan p
    JOIN pengguna u ON u.id_pengguna = p.id_pemohon
    LEFT JOIN unit un ON un.id_unit = u.id_unit
    LEFT JOIN catatan_kesiapan ck ON ck.id_permohonan = p.id_permohonan
    LEFT JOIN pengguna tu ON tu.id_pengguna = p.id_tu_penerus
    LEFT JOIN keputusan k ON k.id_permohonan = p.id_permohonan
    LEFT JOIN pengguna kp ON kp.id_pengguna = k.id_kepala_unit
    LEFT JOIN dokumen_pendukung d ON d.id_permohonan = p.id_permohonan";

function b_code($id): string
{
    return 'AU-' . str_pad((string) $id, 5, '0', STR_PAD_LEFT);
}

function b_out(array $r, bool $full): array
{
    $o = [
        'id' => (string) $r['id_permohonan'],
        'code' => b_code($r['id_permohonan']),
        'userId' => (string) $r['id_pemohon'],
        'roomId' => (string) $r['id_aula'],
        'nama' => $r['nama_pemohon'],
        'unit' => (string) ($r['nama_unit'] ?? ''),
        'startDate' => $r['tanggal_peminjaman'],
        'endDate' => $r['tanggal_peminjaman'],   // peminjaman satu hari
        'startTime' => substr($r['jam_mulai'], 0, 5),
        'endTime' => substr($r['jam_selesai'], 0, 5),
        'peserta' => (int) $r['jumlah_peserta'],
        'kursiDiajukan' => (int) $r['jumlah_kursi_diajukan'],
        'kegiatan' => $r['nama_kegiatan'],
        'note' => '',
        'status' => strtolower($r['status']),
        'createdAt' => ms($r['dibuat_pada']),
        'cancelledAt' => ms($r['waktu_dibatalkan']),
        'forwardedAt' => ms($r['waktu_diteruskan']),
        'forwardedBy' => (string) ($r['nama_tu'] ?? ''),
        'decidedAt' => ms($r['waktu_keputusan']),
        'decidedBy' => (string) ($r['nama_kepala'] ?? ''),
        'seatsPrepared' => $r['jumlah_kursi_disiapkan'] === null ? null : (int) $r['jumlah_kursi_disiapkan'],
        'tuNote' => (string) ($r['catatan'] ?? ''),
        'alasan' => (string) ($r['alasan_penolakan'] ?? ''),
        'doc' => $r['lokasi_dokumen'] ? ['name' => $r['nama_dokumen'], 'type' => $r['tipe_dokumen'], 'size' => (int) $r['ukuran_dokumen']] : null,
    ];
    if (!$full) {   // pemohon lain hanya perlu info jadwal
        $o['doc'] = null;
        $o['tuNote'] = '';
        $o['alasan'] = '';
        $o['seatsPrepared'] = null;
        $o['decidedBy'] = '';
        $o['forwardedBy'] = '';
    }
    return $o;
}
function get_booking(int $id): ?array
{
    return one(BOOKING_SELECT . ' WHERE p.id_permohonan = ?', [$id]);
}

/* Notifikasi kanal Aplikasi -> lonceng ; kanal Email -> Kotak Email (status_baca diabaikan) */
function n_out(array $r): array
{
    return [
        'id' => (string) $r['id_notifikasi'],
        'userId' => (string) $r['id_penerima'],
        'text' => $r['pesan'],
        'bookingId' => (string) $r['id_permohonan'],
        'createdAt' => ms($r['dibuat_pada']),
        'read' => (bool) $r['status_baca']
    ];
}
function m_out(array $r): array
{
    $t = strtoupper(str_replace('_', ' ', $r['jenis_notifikasi']));
    return [
        'id' => (string) $r['id_notifikasi'],
        'to' => (string) ($r['email'] ?? ''),
        'subject' => '[AUSORA] Peminjaman ' . $t . ' (' . b_code($r['id_permohonan']) . ')',
        'body' => $r['pesan'],
        'createdAt' => ms($r['dibuat_pada']),
        'bookingId' => (string) $r['id_permohonan'],
        'kind' => strtolower($r['jenis_notifikasi']),
        'read' => true,
        'sent' => $r['status_kirim']
    ];
}

/* ---------- Validasi bersama ---------- */
function valid_date($s): bool
{
    if (!is_string($s) || !preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $s, $m))
        return false;
    return checkdate((int) $m[2], (int) $m[3], (int) $m[1]);
}
function valid_time($s): bool
{
    return is_string($s) && preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $s);
}
function to_min(string $t): int
{
    [$h, $m] = explode(':', $t);
    return (int) $h * 60 + (int) $m;
}

/* Validasi data akun pemohon. $ignoreId = id akun yang sedang diubah (boleh sama). */
function validate_account(array $d, ?int $ignoreId, bool $needPassword): array
{
    $e = [];
    $name = str($d['name'] ?? '', 120);
    $email = str($d['email'] ?? '', 150);
    if (mb_strlen($name) < 3)
        $e[] = 'Nama lengkap minimal 3 karakter.';
    if (!in_array($d['unit'] ?? '', unit_names(), true))
        $e[] = 'Pilih unit.';
    if (!filter_var($email, FILTER_VALIDATE_EMAIL))
        $e[] = 'Format email tidak valid.';
    else {
        $dup = one('SELECT id_pengguna FROM pengguna WHERE email = ?', [$email]);
        if ($dup && (int) $dup['id_pengguna'] !== $ignoreId)
            $e[] = 'Email sudah terdaftar.';
    }
    $pw = (string) ($d['password'] ?? '');
    if ($needPassword || $pw !== '') {
        if (strlen($pw) < 6)
            $e[] = 'Kata Sandi minimal 6 karakter.';
        if (strlen($pw) > 72)
            $e[] = 'Kata Sandi maksimal 72 karakter.';
        if ($pw !== (string) ($d['password2'] ?? $pw))
            $e[] = 'Konfirmasi Kata Sandi tidak sama.';
    }
    return $e;
}
