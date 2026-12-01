<?php
/* Pengaturan SMTP untuk email otomatis Ausora (dipakai api/mailer.php).
 *
 * GMAIL: 'password' BUKAN password login Gmail, melainkan "Sandi Aplikasi" (App Password, 16 huruf):
 *   Akun Google -> Keamanan -> aktifkan Verifikasi 2 Langkah -> Sandi aplikasi -> buat -> salin ke bawah.
 * encryption: 'tls' = port 587 (STARTTLS) | 'ssl' = port 465 | '' = tanpa enkripsi (hanya uji lokal) */
return [
    'host'       => 'smtp.gmail.com',
    'port'       => 587,
    'username'   => 'huesseleon@gmail.com',
    'password'   => 'zyax zqhx cjmk ihkx',                 // <-- ISI dengan Sandi Aplikasi Gmail
    'encryption' => 'tls',
    'timeout'    => 10,                        // detik; batas tunggu SMTP agar halaman tidak menggantung
    'from_email' => 'huesseleon@gmail.com',
    'from_name'  => 'Ausora Web',
];
