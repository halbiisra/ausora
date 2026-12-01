<?php

return [
    'db_host' => 'localhost',
    'db_name' => 'ausora_db',
    'db_user' => 'root',
    'db_pass' => '1515',

    'timezone' => 'Asia/Jakarta',      // semua tanggal & jam memakai WIB (UTC+7)

    /* false = email hanya disimpan di tabel notifikasi (simulasi / Kotak Email aplikasi).
     * true  = email DIKIRIM sungguhan lewat SMTP (api/mailer.php, pengaturan di config/mail.php).
     *         Hasilnya dicatat di notifikasi.status_kirim (Terkirim / Gagal). */
    'kirim_email_nyata' => true,

    /* Alamat web aplikasi (tanpa garis miring akhir). Dipakai untuk tombol "Buka Ausora" di email.
     * Contoh: 'https://domainanda.com' atau 'http://localhost/ausora'. Kosongkan bila tidak ingin tombol. */
    'app_url' => '',

    /* true = tampilkan pesan error PHP (HANYA saat uji coba, matikan di hosting) */
    'debug' => false,

];
