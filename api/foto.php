<?php
/* AUSORA — foto.php?id=<id_pengguna>  → foto profil.
 * Harus login. Admin boleh melihat foto semua pengguna; pemohon hanya foto sendiri dan foto admin. */
require __DIR__ . '/bootstrap.php';
$me = need_login();

$id = (int) ($_GET['id'] ?? 0);
$t = one('SELECT id_pengguna, peran, foto_profil FROM pengguna WHERE id_pengguna = ?', [$id]);
if (!$t || empty($t['foto_profil']))
    fail('Foto tidak ditemukan.', 404);
if (!is_admin($me) && $id !== (int) $me['id_pengguna'] && $t['peran'] === 'Pemohon')
    fail('Anda tidak berhak melihat foto ini.', 403);

$name = basename($t['foto_profil']);
$file = __DIR__ . '/storage/avatars/' . $name;
if (!preg_match('/^[A-Za-z0-9_]+\.(jpg|png|webp)$/', $name) || !is_file($file))
    fail('Berkas foto sudah tidak ada di server.', 404);

$types = ['jpg' => 'image/jpeg', 'png' => 'image/png', 'webp' => 'image/webp'];
$ext = strtolower(pathinfo($file, PATHINFO_EXTENSION));

header_remove('Cache-Control');
header('Cache-Control: private, max-age=86400');   // aman di-cache: URL memakai ?v= yang berubah saat foto diganti
header('Content-Type: ' . $types[$ext]);
header('Content-Length: ' . filesize($file));
readfile($file);
