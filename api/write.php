<?php
/* Ausora — write.php
 * POST JSON {c: users|rooms|bookings|notifs|mails, op: add|update, id?, data:{}}
 * Semua aturan hak akses & alur status DIPERIKSA DI SINI (server), bukan hanya di browser.
 * Perubahan status permohonan + tabel catatan_kesiapan / keputusan dilakukan dalam SATU transaksi. */
require __DIR__ . '/bootstrap.php';
require __DIR__ . '/notify.php';

$me = need_login();
$d = body();
$c = $d['c'] ?? '';
$op = $d['op'] ?? '';
$id = ctype_digit((string) ($d['id'] ?? '')) ? (int) $d['id'] : 0;
$tempId = is_string($d['data']['id'] ?? null) ? $d['data']['id'] : null;   // id sementara dari browser (untuk rekonsiliasi)
$data = is_array($d['data'] ?? null) ? $d['data'] : [];

$meId = (int) $me['id_pengguna'];
$isTU = $me['peran'] === 'TU';
$isKepala = $me['peran'] === 'Kepala_Unit';
$isClient = $me['peran'] === 'Pemohon';

function done(array $item, ?string $tempId = null)
{
    send(['ok' => true, 'item' => $item, 'tempId' => $tempId]);
}
function forbid()
{
    fail('Anda tidak berhak melakukan tindakan ini.', 403);
}
function user_row(int $id)
{
    return one(USER_SELECT . ' WHERE p.id_pengguna = ?', [$id]);
}

/* ====================== PENGGUNA ====================== */
if ($c === 'users') {
    if ($op === 'add') {                         // TU menambah akun Pemohon
        if (!$isTU)
            forbid();
        $e = validate_account($data, null, true);
        if ($e)
            fail($e);
        q("INSERT INTO pengguna (id_unit, nama_lengkap, email, kata_sandi_hash, peran, status_akun, dibuat_pada, diperbarui_pada)
           VALUES (?, ?, ?, ?, 'Pemohon', 'Aktif', ?, ?)", [
            unit_id($data['unit']),
            str($data['name'], 120),
            str($data['email'], 150),
            password_hash((string) $data['password'], PASSWORD_DEFAULT),
            now_dt(),
            now_dt(),
        ]);
        done(u_out(user_row((int) db()->lastInsertId()), true), $tempId);
    }
    if ($op === 'update') {
        $t = $id ? user_row($id) : null;
        if (!$t)
            fail('Akun tidak ditemukan.', 404);

        if ((int) $t['id_pengguna'] === $meId) {  // edit profil sendiri: hanya nama lengkap
            $name = str($data['name'] ?? $t['nama_lengkap'], 120);
            if (mb_strlen($name) < 3)
                fail('Nama lengkap minimal 3 karakter.');
            q('UPDATE pengguna SET nama_lengkap = ?, diperbarui_pada = ? WHERE id_pengguna = ?', [$name, now_dt(), $meId]);
            done(u_out(user_row($meId), true));
        }

        if ($isTU && $t['peran'] === 'Pemohon') {   // TU mengelola akun Pemohon
            if (array_key_exists('active', $data) && count($data) === 1) {
                q('UPDATE pengguna SET status_akun = ?, diperbarui_pada = ? WHERE id_pengguna = ?', [$data['active'] ? 'Aktif' : 'Nonaktif', now_dt(), $id]);
            } else {
                $m = array_merge(['name' => $t['nama_lengkap'], 'unit' => (string) $t['nama_unit'], 'email' => $t['email']], $data);
                $e = validate_account($m, $id, false);
                if ($e)
                    fail($e);
                q(
                    'UPDATE pengguna SET nama_lengkap = ?, id_unit = ?, email = ?, diperbarui_pada = ? WHERE id_pengguna = ?',
                    [str($m['name'], 120), unit_id($m['unit']), str($m['email'], 150), now_dt(), $id]
                );
                if (!empty($data['password'])) {
                    q('UPDATE pengguna SET kata_sandi_hash = ? WHERE id_pengguna = ?', [password_hash((string) $data['password'], PASSWORD_DEFAULT), $id]);
                }
                if (array_key_exists('active', $data)) {
                    q('UPDATE pengguna SET status_akun = ? WHERE id_pengguna = ?', [$data['active'] ? 'Aktif' : 'Nonaktif', $id]);
                }
            }
            done(u_out(user_row($id), true));
        }
        forbid();
    }
    fail('Operasi tidak dikenal.');
}

/* ====================== AULA ====================== */
if ($c === 'rooms') {
    if (!$isTU)
        forbid();

    if ($op === 'add') {
        $name = str($data['name'] ?? '', 80);
        $cap = (int) ($data['capacity'] ?? 0);
        $seats = (int) ($data['seats'] ?? 0);
        $e = [];
        if (mb_strlen($name) < 3)
            $e[] = 'Nama aula minimal 3 karakter.';
        if ($cap < 1 || $cap > 100000)
            $e[] = 'Kapasitas tidak valid.';
        if ($seats < 1)
            $e[] = 'Jumlah kursi harus angka ≥ 1.';
        elseif ($seats > $cap)
            $e[] = 'Jumlah kursi tidak boleh melebihi kapasitas.';
        if (one('SELECT id_aula FROM aula WHERE nama_aula = ?', [$name]))
            $e[] = 'Data sudah tersedia.';
        if ($e)
            fail($e);
        q('INSERT INTO aula (nama_aula, kapasitas_maksimal, jumlah_kursi, diperbarui_pada) VALUES (?, ?, ?, ?)', [$name, $cap, $seats, now_dt()]);
        done(room_out(one('SELECT * FROM aula WHERE id_aula = ?', [(int) db()->lastInsertId()])), $tempId);
    }

    if ($op === 'remove') {
        $r = $id ? one('SELECT * FROM aula WHERE id_aula = ?', [$id]) : null;
        if (!$r)
            fail('Ruangan tidak ditemukan.', 404);
        $aktif = (int) one("SELECT COUNT(*) AS n FROM permohonan WHERE id_aula = ? AND status IN ('Menunggu','Diteruskan','Disetujui') AND tanggal_peminjaman >= ?", [$id, date('Y-m-d')])['n'];
        if ($aktif > 0)
            fail("Aula masih punya {$aktif} peminjaman aktif atau mendatang.");
        $riwayat = (int) one('SELECT COUNT(*) AS n FROM permohonan WHERE id_aula = ?', [$id])['n'];
        if ($riwayat > 0)
            fail("Aula ini sudah punya {$riwayat} riwayat peminjaman, jadi nggak bisa dihapus.");
        q('DELETE FROM aula WHERE id_aula = ?', [$id]);
        send(['ok' => true]);
    }

    if ($op !== 'update')
        forbid();
    
    $r = $id ? one('SELECT * FROM aula WHERE id_aula = ?', [$id]) : null;
    if (!$r)
        fail('Ruangan tidak ditemukan.', 404);
    $name = str($data['name'] ?? $r['nama_aula'], 80);
    $cap = (int) ($data['capacity'] ?? $r['kapasitas_maksimal']);
    $seats = (int) ($data['seats'] ?? $r['jumlah_kursi']);
    $e = [];
    if (mb_strlen($name) < 3)
        $e[] = 'Nama aula minimal 3 karakter.';
    if ($cap < 1 || $cap > 100000)
        $e[] = 'Kapasitas tidak valid.';
    if ($seats < 1)
        $e[] = 'Jumlah kursi harus angka ≥ 1.';
    elseif ($seats > $cap)
        $e[] = 'Jumlah kursi tidak boleh melebihi kapasitas.';
    if (one('SELECT id_aula FROM aula WHERE nama_aula = ? AND id_aula <> ?', [$name, $id]))
        $e[] = 'Nama aula sudah dipakai.';
    if ($e)
        fail($e);
    q('UPDATE aula SET nama_aula = ?, kapasitas_maksimal = ?, jumlah_kursi = ?, diperbarui_pada = ? WHERE id_aula = ?', [$name, $cap, $seats, now_dt(), $id]);
    done(room_out(one('SELECT * FROM aula WHERE id_aula = ?', [$id])));
}

/* ====================== PERMOHONAN ====================== */
/* Bentrok = aula sama, tanggal sama, jam beririsan, dan sudah Disetujui. */
function find_conflict(int $room, string $tgl, string $mulai, string $selesai, int $ignoreId)
{
    return one("SELECT id_permohonan, jam_mulai, jam_selesai FROM permohonan
                WHERE status = 'Disetujui' AND id_aula = ? AND tanggal_peminjaman = ? AND id_permohonan <> ?
                  AND jam_mulai < ? AND jam_selesai > ? LIMIT 1", [$room, $tgl, $ignoreId, $selesai, $mulai]);
}
function conflict_msg(array $c, string $roomName, string $tgl): string
{
    return 'Jadwal bentrok dengan peminjaman yang sudah disetujui (' . b_code($c['id_permohonan']) . "): $roomName, $tgl, "
        . substr($c['jam_mulai'], 0, 5) . '–' . substr($c['jam_selesai'], 0, 5) . '. Pilih jam atau ruangan lain.';
}

/* Simpan dokumen pendukung (data URL base64) ke api/storage/docs; kembalikan [nama, tipe, ukuran, lokasi] */
function save_doc($doc): array
{
    if (!is_array($doc) || !is_string($doc['data'] ?? null) || !is_string($doc['name'] ?? null))
        fail('Dokumen pendukung tidak valid.');
    $name = str($doc['name'], 200);
    $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));
    if (!in_array($ext, DOC_EXTS, true))
        fail('Dokumen pendukung harus berformat PDF, JPG, atau PNG.');
    $parts = explode(',', $doc['data'], 2);
    if (count($parts) !== 2)
        fail('Dokumen pendukung rusak.');
    $bin = base64_decode($parts[1], true);
    if ($bin === false || $bin === '')
        fail('Dokumen pendukung rusak.');
    if (strlen($bin) > DOC_MAX_BYTES)
        fail('Ukuran dokumen pendukung maksimal 1 MB.');
    $magic = ['pdf' => "%PDF", 'jpg' => "\xFF\xD8\xFF", 'jpeg' => "\xFF\xD8\xFF", 'png' => "\x89PNG"];
    if (strncmp($bin, $magic[$ext], strlen($magic[$ext])) !== 0)
        fail('Isi dokumen tidak sesuai dengan ekstensinya.');
    $dir = __DIR__ . '/storage/docs';
    if (!is_dir($dir) && !mkdir($dir, 0755, true))
        throw new Exception('Folder storage/docs tidak bisa dibuat.');
    $file = bin2hex(random_bytes(16)) . '.' . $ext;
    if (file_put_contents("$dir/$file", $bin) === false)
        throw new Exception('Gagal menyimpan dokumen (cek izin folder api/storage/docs).');
    $mime = ['pdf' => 'application/pdf', 'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'png' => 'image/png'][$ext];
    return [$name, $mime, strlen($bin), $file];
}

if ($c === 'bookings') {
    if ($op === 'add') {
        if (!$isClient)
            forbid();
        $room = one('SELECT * FROM aula WHERE id_aula = ?', [(int) ($data['roomId'] ?? 0)]);
        $e = [];
        $tgl = $data['startDate'] ?? '';
        $mulai = $data['startTime'] ?? '';
        $selesai = $data['endTime'] ?? '';
        $kegiatan = str($data['kegiatan'] ?? '', 200);
        $peserta = (int) ($data['peserta'] ?? 0);
        if (!$room)
            $e[] = 'Pilih ruangan.';
        if (!valid_date($tgl))
            $e[] = 'Tanggal peminjaman tidak valid.';
        elseif ($tgl < date('Y-m-d'))
            $e[] = 'Tanggal peminjaman tidak boleh sebelum hari ini.';
        if (!valid_time($mulai) || !valid_time($selesai))
            $e[] = 'Jam mulai dan jam selesai wajib diisi.';
        else {
            if (to_min($selesai) <= to_min($mulai))
                $e[] = 'Jam selesai harus setelah jam mulai.';
            if (to_min($mulai) < 7 * 60 || to_min($selesai) > 21 * 60)
                $e[] = 'Jam peminjaman harus dalam 07.00 – 21.00.';
        }
        if (mb_strlen($kegiatan) < 3)
            $e[] = 'Nama kegiatan minimal 3 karakter.';
        if ($peserta < 1)
            $e[] = 'Jumlah peserta tidak valid.';
        if ($room && $peserta > (int) $room['kapasitas_maksimal'])
            $e[] = "Jumlah peserta melebihi kapasitas {$room['nama_aula']} ({$room['kapasitas_maksimal']} orang).";
        if ($e)
            fail($e);

        $docInfo = null;
        if (!empty($data['doc']))
            $docInfo = save_doc($data['doc']);

        db()->beginTransaction();
        try {
            one('SELECT id_aula FROM aula WHERE id_aula = ? FOR UPDATE', [$room['id_aula']]);   // serialisasi per aula
            $cf = find_conflict((int) $room['id_aula'], $tgl, $mulai, $selesai, 0);
            if ($cf) {
                db()->rollBack();
                if ($docInfo)
                    @unlink(__DIR__ . '/storage/docs/' . $docInfo[3]);
                fail(conflict_msg($cf, $room['nama_aula'], $tgl), 409);
            }
            q("INSERT INTO permohonan (id_pemohon, id_aula, nama_kegiatan, tanggal_peminjaman, jam_mulai, jam_selesai,
                   jumlah_peserta, jumlah_kursi_diajukan, status, dibuat_pada, diperbarui_pada)
               VALUES (?,?,?,?,?,?,?,?,'Menunggu',?,?)",
                [$meId, $room['id_aula'], $kegiatan, $tgl, $mulai . ':00', $selesai . ':00', $peserta, $peserta, now_dt(), now_dt()]
            );
            $pid = (int) db()->lastInsertId();
            if ($docInfo) {
                q(
                    'INSERT INTO dokumen_pendukung (id_permohonan, nama_dokumen, lokasi_dokumen, tipe_dokumen, ukuran_dokumen, diunggah_pada) VALUES (?,?,?,?,?,?)',
                    [$pid, $docInfo[0], $docInfo[3], $docInfo[1], $docInfo[2], now_dt()]
                );
            }
            db()->commit();
        } catch (Throwable $ex) {
            if (db()->inTransaction())
                db()->rollBack();
            if ($docInfo)
                @unlink(__DIR__ . '/storage/docs/' . $docInfo[3]);
            throw $ex;
        }
        $nb = get_booking($pid);
        notify_submitted($nb);   // lonceng TU + email ke pemohon & Admin TU
        done(b_out($nb, true), $tempId);
    }

    if ($op === 'update') {
        $newStatus = $data['status'] ?? '';
        if (!$id)
            fail('Permohonan tidak ditemukan.', 404);
        db()->beginTransaction();
        try {
            $b = one('SELECT * FROM permohonan WHERE id_permohonan = ? FOR UPDATE', [$id]);
            if (!$b) {
                db()->rollBack();
                fail('Permohonan tidak ditemukan.', 404);
            }
            $now = now_dt();

            if ($newStatus === 'diteruskan') {                 // TU: catat kesiapan & teruskan
                if (!$isTU) {
                    db()->rollBack();
                    forbid();
                }
                if ($b['status'] !== 'Menunggu') {
                    db()->rollBack();
                    fail("Permohonan sudah berstatus {$b['status']} dan tidak bisa diteruskan.");
                }
                $note = str($data['tuNote'] ?? '', 2000);
                $seats = (int) ($data['seatsPrepared'] ?? 0);
                if ($note === '') {
                    db()->rollBack();
                    fail('Catatan kesiapan aula wajib diisi.');
                }
                if ($seats < 1) {
                    db()->rollBack();
                    fail('Jumlah kursi yang disiapkan harus berupa angka ≥ 1.');
                }
                q('INSERT INTO catatan_kesiapan (id_permohonan, id_tu, catatan, jumlah_kursi_disiapkan, dibuat_pada) VALUES (?,?,?,?,?)', [$id, $meId, $note, $seats, $now]);
                q("UPDATE permohonan SET status = 'Diteruskan', id_tu_penerus = ?, waktu_diteruskan = ?, diperbarui_pada = ? WHERE id_permohonan = ?", [$meId, $now, $now, $id]);

            } elseif ($newStatus === 'disetujui' || $newStatus === 'ditolak') {   // Kepala Unit memutuskan
                if (!$isKepala) {
                    db()->rollBack();
                    forbid();
                }
                if ($b['status'] !== 'Diteruskan') {
                    db()->rollBack();
                    fail("Permohonan berstatus {$b['status']}; hanya yang Diteruskan yang bisa diputuskan.");
                }
                if ($newStatus === 'disetujui') {
                    $room = one('SELECT * FROM aula WHERE id_aula = ? FOR UPDATE', [$b['id_aula']]);
                    if ($room && (int) $b['jumlah_peserta'] > (int) $room['kapasitas_maksimal']) {
                        db()->rollBack();
                        fail("Tidak dapat disetujui: {$b['jumlah_peserta']} peserta melebihi kapasitas {$room['nama_aula']} ({$room['kapasitas_maksimal']}).");
                    }
                    $cf = find_conflict((int) $b['id_aula'], $b['tanggal_peminjaman'], substr($b['jam_mulai'], 0, 5), substr($b['jam_selesai'], 0, 5), $id);
                    if ($cf) {
                        db()->rollBack();
                        fail('Tidak dapat disetujui: jadwal masih bentrok dengan ' . b_code($cf['id_permohonan']) . ' (' . substr($cf['jam_mulai'], 0, 5) . '–' . substr($cf['jam_selesai'], 0, 5) . ').', 409);
                    }
                    $alasan = null;
                } else {
                    $alasan = str($data['alasan'] ?? '', 2000);
                    if ($alasan === '') {
                        db()->rollBack();
                        fail('Alasan penolakan wajib diisi.');
                    }
                }
                q('INSERT INTO keputusan (id_permohonan, id_kepala_unit, alasan_penolakan, waktu_keputusan) VALUES (?,?,?,?)', [$id, $meId, $alasan, $now]);
                q('UPDATE permohonan SET status = ?, diperbarui_pada = ? WHERE id_permohonan = ?', [$newStatus === 'disetujui' ? 'Disetujui' : 'Ditolak', $now, $id]);

            } elseif ($newStatus === 'dibatalkan') {           // Pemohon: batalkan miliknya (hanya dari Menunggu)
                if (!$isClient || (int) $b['id_pemohon'] !== $meId) {
                    db()->rollBack();
                    fail('Permohonan tidak ditemukan.', 404);
                }
                if ($b['status'] !== 'Menunggu') {
                    db()->rollBack();
                    fail("Permohonan berstatus {$b['status']} dan tidak dapat dibatalkan.");
                }
                q("UPDATE permohonan SET status = 'Dibatalkan', waktu_dibatalkan = ?, diperbarui_pada = ? WHERE id_permohonan = ?", [$now, $now, $id]);

            } else {
                db()->rollBack();
                fail('Perubahan status tidak dikenal.');
            }
            db()->commit();
        } catch (Throwable $ex) {
            if (db()->inTransaction())
                db()->rollBack();
            throw $ex;
        }
        $nb = get_booking($id);
        if ($newStatus === 'diteruskan') {
            notify_forwarded($nb);       // lonceng Kepala Unit + email ke pemohon & Kepala Unit
        } elseif ($newStatus === 'dibatalkan') {
            notify_role('Kepala_Unit', $nb, 'Dibatalkan', 'Permohonan ' . b_label($nb) . ' dibatalkan oleh pemohon.');
            notify_role('TU', $nb, 'Dibatalkan', 'Permohonan ' . b_label($nb) . ' dibatalkan oleh pemohon.');
            notify_decision($nb, 'Dibatalkan');   // email ke pemohon & Admin TU
        } else {
            notify_decision($nb, $newStatus === 'disetujui' ? 'Disetujui' : 'Ditolak');   // email ke pemohon & Admin TU
        }
        done(b_out($nb, true));
    }
    fail('Operasi tidak dikenal.');
}

/* ====================== NOTIFIKASI ====================== */
/* Dibuat oleh server (notify.php). Browser hanya boleh menandai "sudah dibaca" miliknya sendiri. */
if ($c === 'notifs' && $op === 'update') {
    $n = $id ? one("SELECT * FROM notifikasi WHERE id_notifikasi = ? AND id_penerima = ? AND kanal = 'Aplikasi'", [$id, $meId]) : null;
    if (!$n)
        fail('Notifikasi tidak ditemukan.', 404);
    q('UPDATE notifikasi SET status_baca = 1 WHERE id_notifikasi = ?', [$id]);
    done(n_out(one('SELECT * FROM notifikasi WHERE id_notifikasi = ?', [$id])));
}
if ($c === 'mails' && $op === 'update') {
    send(['ok' => true]);        // status_baca diabaikan untuk kanal Email
}
if ($c === 'notifs' || $c === 'mails')
    forbid();

fail('Koleksi data tidak dikenal.');
