<?php
/* AUSORA — auth.php
 * POST JSON {action: login | register | logout | change_password | set_photo | remove_photo |
 *                    forgot_request | forgot_verify | forgot_reset}. Login memakai EMAIL.
 *
 * LUPA KATA SANDI (OTP lewat email) — 3 langkah:
 *   forgot_request {email}          -> server mengirim kode 6 digit ke email akun (berlaku 10 menit)
 *   forgot_verify  {email, code}    -> kode benar -> sesi diberi izin ganti sandi (10 menit)
 *   forgot_reset   {password, password2} -> kata sandi baru disimpan */
require __DIR__ . '/bootstrap.php';

$d = body();
$action = $d['action'] ?? '';

if ($action === 'login') {
    $email = strtolower(str($d['identity'] ?? '', 150));
    $pass = (string) ($d['password'] ?? '');
    $ip = client_ip();

    /* Batasi percobaan: maks. 8 kegagalan / 15 menit per IP atau per akun */
    q('DELETE FROM login_attempts WHERE at_time < ?', [time() - 86400]);
    $n = (int) one('SELECT COUNT(*) AS n FROM login_attempts WHERE at_time > ? AND (ip = ? OR ident = ?)', [time() - 900, $ip, $email])['n'];
    if ($n >= 8)
        fail('Terlalu banyak percobaan login. Coba lagi dalam 15 menit.', 429);

    $u = $email === '' ? null : one(USER_SELECT . ' WHERE p.email = ? LIMIT 1', [$email]);
    if (!$u || !password_verify($pass, $u['kata_sandi_hash'])) {
        q('INSERT INTO login_attempts (ident, ip, at_time) VALUES (?, ?, ?)', [$email, $ip, time()]);
        fail('Email atau Kata Sandi salah.', 401);
    }
    if ($u['status_akun'] !== 'Aktif')
        fail('Akun ini dinonaktifkan. Hubungi TU.', 403);

    q('DELETE FROM login_attempts WHERE ident = ?', [$email]);
    if (password_needs_rehash($u['kata_sandi_hash'], PASSWORD_DEFAULT)) {
        q('UPDATE pengguna SET kata_sandi_hash = ? WHERE id_pengguna = ?', [password_hash($pass, PASSWORD_DEFAULT), $u['id_pengguna']]);
    }
    session_regenerate_id(true);
    $_SESSION['uid'] = (int) $u['id_pengguna'];
    send(['ok' => true, 'user' => u_out($u, true)]);
}

if ($action === 'register') {          // pendaftaran mandiri: selalu peran Pemohon
    $e = validate_account($d, null, true);
    if ($e)
        fail($e);
    q("INSERT INTO pengguna (id_unit, nama_lengkap, email, kata_sandi_hash, peran, status_akun, dibuat_pada, diperbarui_pada)
       VALUES (?, ?, ?, ?, 'Pemohon', 'Aktif', ?, ?)", [
        unit_id($d['unit']),
        str($d['name'], 120),
        str($d['email'], 150),
        password_hash((string) $d['password'], PASSWORD_DEFAULT),
        now_dt(),
        now_dt(),
    ]);
    $id = (int) db()->lastInsertId();
    session_regenerate_id(true);
    $_SESSION['uid'] = $id;
    send(['ok' => true, 'user' => u_out(one(USER_SELECT . ' WHERE p.id_pengguna = ?', [$id]), true)]);
}

if ($action === 'logout') {
    $_SESSION = [];
    if (ini_get('session.use_cookies')) {
        $p = session_get_cookie_params();
        setcookie(session_name(), '', time() - 3600, $p['path'], $p['domain'] ?? '', $p['secure'], $p['httponly']);
    }
    session_destroy();
    send(['ok' => true]);
}

if ($action === 'change_password') {
    $me = need_login();
    $old = (string) ($d['old'] ?? '');
    $new = (string) ($d['new'] ?? '');
    $e = [];
    if (!password_verify($old, $me['kata_sandi_hash']))
        $e[] = 'Kata Sandi lama salah.';
    if (strlen($new) < 6)
        $e[] = 'Kata Sandi baru minimal 6 karakter.';
    if (strlen($new) > 72)
        $e[] = 'Kata Sandi baru maksimal 72 karakter.';
    if ($new !== (string) ($d['new2'] ?? ''))
        $e[] = 'Konfirmasi Kata Sandi baru tidak sama.';
    if ($new !== '' && $new === $old)
        $e[] = 'Kata Sandi baru harus berbeda dari yang lama.';
    if ($e)
        fail($e);
    q('UPDATE pengguna SET kata_sandi_hash = ?, diperbarui_pada = ? WHERE id_pengguna = ?', [password_hash($new, PASSWORD_DEFAULT), now_dt(), $me['id_pengguna']]);
    send(['ok' => true]);
}

/* ====================== FOTO PROFIL ====================== */
const PHOTO_DIR = __DIR__ . '/storage/avatars';

function photo_delete(?string $file): void
{
    if ($file && preg_match('/^[A-Za-z0-9_]+\.(jpg|png|webp)$/', $file) && is_file(PHOTO_DIR . '/' . $file))
        @unlink(PHOTO_DIR . '/' . $file);
}

if ($action === 'set_photo') {
    $me = need_login();
    $data = (string) ($d['data'] ?? '');
    if (!preg_match('#^data:image/(jpeg|png|webp);base64,#', $data, $m))
        fail('Foto harus berformat JPG, PNG, atau WebP.');
    $bin = base64_decode(substr($data, strpos($data, ',') + 1), true);
    if ($bin === false || $bin === '')
        fail('Foto rusak. Coba pilih foto lain.');
    if (strlen($bin) > PHOTO_MAX_BYTES)
        fail('Ukuran foto terlalu besar (maks. ' . (PHOTO_MAX_BYTES / 1024) . ' KB setelah dikecilkan).');
    $info = @getimagesizefromstring($bin);
    if (!$info || !in_array($info[2], [IMAGETYPE_JPEG, IMAGETYPE_PNG, IMAGETYPE_WEBP], true))
        fail('Isi berkas bukan gambar yang valid.');
    if ($info[0] > 4000 || $info[1] > 4000)
        fail('Dimensi foto terlalu besar.');

    /* Gambar dibuat ulang lewat GD (bila tersedia): membuang metadata/EXIF dan isi tersembunyi, lalu dikecilkan ke maks. 512 px */
    $ext = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'][$info['mime']];
    if (function_exists('imagecreatefromstring') && function_exists('imagejpeg')) {
        $im = @imagecreatefromstring($bin);
        if ($im) {
            $w = imagesx($im);
            $h = imagesy($im);
            $scale = min(1, 512 / max($w, $h));
            $nw = max(1, (int) round($w * $scale));
            $nh = max(1, (int) round($h * $scale));
            $out = imagecreatetruecolor($nw, $nh);
            imagefill($out, 0, 0, imagecolorallocate($out, 255, 255, 255));   // latar putih untuk PNG transparan
            imagecopyresampled($out, $im, 0, 0, 0, 0, $nw, $nh, $w, $h);
            ob_start();
            imagejpeg($out, null, 86);
            $bin = (string) ob_get_clean();
            imagedestroy($im);
            imagedestroy($out);
            $ext = 'jpg';
        }
    }

    if (!is_dir(PHOTO_DIR) && !@mkdir(PHOTO_DIR, 0755, true))
        fail('Folder api/storage/avatars tidak bisa dibuat. Periksa izin folder.', 500);
    $file = 'u' . (int) $me['id_pengguna'] . '_' . bin2hex(random_bytes(6)) . '.' . $ext;
    if (@file_put_contents(PHOTO_DIR . '/' . $file, $bin) === false)
        fail('Gagal menyimpan foto. Periksa izin folder api/storage/avatars.', 500);

    photo_delete($me['foto_profil'] ?? null);
    q('UPDATE pengguna SET foto_profil = ?, diperbarui_pada = ? WHERE id_pengguna = ?', [$file, now_dt(), $me['id_pengguna']]);
    send(['ok' => true, 'user' => u_out(one(USER_SELECT . ' WHERE p.id_pengguna = ?', [$me['id_pengguna']]), true)]);
}

if ($action === 'remove_photo') {
    $me = need_login();
    photo_delete($me['foto_profil'] ?? null);
    q('UPDATE pengguna SET foto_profil = NULL, diperbarui_pada = ? WHERE id_pengguna = ?', [now_dt(), $me['id_pengguna']]);
    send(['ok' => true, 'user' => u_out(one(USER_SELECT . ' WHERE p.id_pengguna = ?', [$me['id_pengguna']]), true)]);
}

/* ====================== LUPA KATA SANDI (OTP) ====================== */
function otp_mail_html(string $nama, string $kode): string
{
    $h = function ($s) { return htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8'); };
    $menit = (int) (OTP_TTL / 60);
    return "<div style='background:#f3f4f6;padding:24px 12px;font-family:Arial,Helvetica,sans-serif'>"
        . "<div style='max-width:480px;margin:0 auto;background:#ffffff;border-radius:10px;overflow:hidden;border:1px solid #e5e7eb'>"
        . "<div style='background:#3D6C9E;color:#ffffff;padding:18px 22px;font-size:18px;font-weight:bold'>Kode OTP Reset Kata Sandi</div>"
        . "<div style='padding:22px;line-height:1.6;color:#111827;font-size:14px'>"
        . "<p style='margin:0 0 12px'>Halo {$h($nama)},</p>"
        . "<p style='margin:0 0 16px'>Kami menerima permintaan untuk mengatur ulang kata sandi akun AUSORA Anda. Masukkan kode berikut di halaman lupa kata sandi:</p>"
        . "<p style='margin:0 0 16px;text-align:center'><span style='display:inline-block;background:#eef4fa;border:1px dashed #3D6C9E;border-radius:10px;padding:12px 22px;font-size:32px;letter-spacing:10px;font-weight:bold;color:#25335A'>{$h($kode)}</span></p>"
        . "<p style='margin:0 0 8px'>Kode berlaku <strong>{$menit} menit</strong>. Jangan bagikan kode ini kepada siapa pun, termasuk pihak yang mengaku dari sekolah.</p>"
        . "<p style='margin:16px 0 0;color:#6b7280;font-size:13px'>Bila Anda tidak merasa memintanya, abaikan email ini — kata sandi Anda tidak berubah.</p>"
        . "</div></div></div>";
}

if ($action === 'forgot_request') {
    $email = strtolower(str($d['email'] ?? '', 150));
    if (!filter_var($email, FILTER_VALIDATE_EMAIL))
        fail('Masukkan alamat email yang valid.');
    $ip = client_ip();
    $now = time();

    q('DELETE FROM otp_reset WHERE waktu_dibuat < ?', [$now - 86400]);
    $last = one('SELECT waktu_dibuat FROM otp_reset WHERE email = ? ORDER BY waktu_dibuat DESC LIMIT 1', [$email]);
    if ($last && $now - (int) $last['waktu_dibuat'] < OTP_COOLDOWN) {
        $sisa = OTP_COOLDOWN - ($now - (int) $last['waktu_dibuat']);
        fail("Tunggu $sisa detik sebelum meminta kode lagi.", 429);
    }
    $perEmail = (int) one('SELECT COUNT(*) AS n FROM otp_reset WHERE email = ? AND waktu_dibuat > ?', [$email, $now - 900])['n'];
    $perIp = (int) one('SELECT COUNT(*) AS n FROM otp_reset WHERE ip = ? AND waktu_dibuat > ?', [$ip, $now - 900])['n'];
    if ($perEmail >= 3 || $perIp >= 10)
        fail('Terlalu banyak permintaan kode. Coba lagi dalam 15 menit.', 429);

    $u = one(USER_SELECT . ' WHERE p.email = ? LIMIT 1', [$email]);
    $aktif = $u && $u['status_akun'] === 'Aktif';

    if (!$aktif) {
        /* Email tidak terdaftar / akun nonaktif: tetap dicatat dan dijawab SAMA agar email terdaftar tidak bisa ditebak */
        q('INSERT INTO otp_reset (id_pengguna, email, kode_hash, ip, waktu_dibuat, waktu_kedaluwarsa, terpakai) VALUES (NULL, ?, NULL, ?, ?, ?, 1)',
            [$email, $ip, $now, $now + OTP_TTL]);
        send(['ok' => true, 'ttl' => OTP_TTL, 'cooldown' => OTP_COOLDOWN]);
    }

    $kode = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
    q('UPDATE otp_reset SET terpakai = 1 WHERE id_pengguna = ? AND terpakai = 0', [$u['id_pengguna']]);
    q('INSERT INTO otp_reset (id_pengguna, email, kode_hash, ip, waktu_dibuat, waktu_kedaluwarsa) VALUES (?, ?, ?, ?, ?, ?)',
        [$u['id_pengguna'], $email, password_hash($kode, PASSWORD_DEFAULT), $ip, $now, $now + OTP_TTL]);
    $idOtp = (int) db()->lastInsertId();

    if (!empty($CFG['kirim_email_nyata'])) {
        require_once __DIR__ . '/mailer.php';
        $teks = "Halo {$u['nama_lengkap']},\n\nKode OTP reset kata sandi AUSORA Anda: $kode\nBerlaku " . (OTP_TTL / 60) . " menit. Jangan bagikan kode ini kepada siapa pun.\n\nBila Anda tidak merasa memintanya, abaikan email ini.";
        $ok = kirimEmail($u['email'], '[AUSORA] Kode OTP reset kata sandi', otp_mail_html($u['nama_lengkap'], $kode), $teks, null, $u['nama_lengkap']);
        if (!$ok) {
            q('UPDATE otp_reset SET terpakai = 1 WHERE id_otp = ?', [$idOtp]);
            fail('Kode OTP gagal dikirim ke email. Coba lagi beberapa saat atau hubungi Admin TU.', 502);
        }
    } else {
        /* Mode simulasi (kirim_email_nyata = false): kode hanya dicatat di log server untuk uji coba lokal */
        error_log("[AUSORA] OTP reset untuk $email = $kode (email asli tidak dikirim: kirim_email_nyata = false)");
    }
    send(['ok' => true, 'ttl' => OTP_TTL, 'cooldown' => OTP_COOLDOWN]);
}

if ($action === 'forgot_verify') {
    $email = strtolower(str($d['email'] ?? '', 150));
    $kode = preg_replace('/\D/', '', (string) ($d['code'] ?? ''));
    if (strlen($kode) !== 6)
        fail('Masukkan 6 digit kode OTP.');

    $row = one('SELECT * FROM otp_reset WHERE email = ? AND terpakai = 0 AND kode_hash IS NOT NULL AND waktu_kedaluwarsa > ? ORDER BY waktu_dibuat DESC LIMIT 1', [$email, time()]);
    if (!$row)
        fail('Kode OTP salah atau sudah kedaluwarsa. Minta kode baru.');
    if ((int) $row['percobaan_salah'] >= 5) {
        q('UPDATE otp_reset SET terpakai = 1 WHERE id_otp = ?', [$row['id_otp']]);
        fail('Terlalu banyak kode salah. Minta kode baru.', 429);
    }
    if (!password_verify($kode, $row['kode_hash'])) {
        q('UPDATE otp_reset SET percobaan_salah = percobaan_salah + 1 WHERE id_otp = ?', [$row['id_otp']]);
        $sisa = 4 - (int) $row['percobaan_salah'];
        if ($sisa <= 0) {
            q('UPDATE otp_reset SET terpakai = 1 WHERE id_otp = ?', [$row['id_otp']]);
            fail('Kode salah. Kesempatan habis, minta kode baru.', 429);
        }
        fail("Kode OTP salah. Sisa kesempatan: $sisa.");
    }
    q('UPDATE otp_reset SET terpakai = 1 WHERE id_otp = ?', [$row['id_otp']]);
    session_regenerate_id(true);
    $_SESSION['reset'] = ['uid' => (int) $row['id_pengguna'], 'exp' => time() + OTP_TTL];
    send(['ok' => true]);
}

if ($action === 'forgot_reset') {
    $r = $_SESSION['reset'] ?? null;
    if (!$r || (int) $r['exp'] < time()) {
        unset($_SESSION['reset']);
        fail('Sesi verifikasi OTP sudah berakhir. Ulangi dari awal.', 403);
    }
    $new = (string) ($d['password'] ?? '');
    $e = [];
    if (strlen($new) < 6)
        $e[] = 'Kata Sandi baru minimal 6 karakter.';
    if (strlen($new) > 72)
        $e[] = 'Kata Sandi baru maksimal 72 karakter.';
    if ($new !== (string) ($d['password2'] ?? ''))
        $e[] = 'Konfirmasi Kata Sandi tidak sama.';
    if ($e)
        fail($e);
    $u = one(USER_SELECT . " WHERE p.id_pengguna = ? AND p.status_akun = 'Aktif'", [(int) $r['uid']]);
    if (!$u) {
        unset($_SESSION['reset']);
        fail('Akun tidak ditemukan atau dinonaktifkan.', 403);
    }
    q('UPDATE pengguna SET kata_sandi_hash = ?, diperbarui_pada = ? WHERE id_pengguna = ?', [password_hash($new, PASSWORD_DEFAULT), now_dt(), $u['id_pengguna']]);
    q('UPDATE otp_reset SET terpakai = 1 WHERE id_pengguna = ?', [$u['id_pengguna']]);
    q('DELETE FROM login_attempts WHERE ident = ?', [strtolower($u['email'])]);   // buka blokir login yang mungkin aktif
    unset($_SESSION['reset']);
    session_regenerate_id(true);
    send(['ok' => true]);
}

fail('Aksi tidak dikenal.');
