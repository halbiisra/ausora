<?php
/* Ausora — mailer.php
 * Pengirim email SMTP (PHPMailer). Dipanggil oleh notify.php, tidak dipanggil langsung dari browser.
 * Pengaturan SMTP ada di config/mail.php.
 *
 * kirimEmail() TIDAK PERNAH melempar error: bila gagal, hasilnya false dan penyebabnya masuk
 * error_log — jadi kegagalan email tidak akan membatalkan pengajuan/keputusan yang sudah tersimpan. */

use PHPMailer\PHPMailer\PHPMailer;
use PHPMailer\PHPMailer\Exception;

require_once __DIR__ . '/../vendor/autoload.php';

/**
 * @param string      $tujuan      alamat email penerima
 * @param string      $subjek
 * @param string      $html        isi email (HTML)
 * @param string      $teks        isi alternatif teks biasa (untuk klien email tanpa HTML)
 * @param array|null  $replyTo     ['email' => ..., 'nama' => ...] — alamat yang dituju saat penerima menekan "Balas"
 * @param string      $namaTujuan  nama penerima (opsional)
 */
function kirimEmail(string $tujuan, string $subjek, string $html, string $teks = '', ?array $replyTo = null, string $namaTujuan = ''): bool
{
    try {
        $config = require __DIR__ . '/../config/mail.php';

        if (!filter_var($tujuan, FILTER_VALIDATE_EMAIL)) {
            error_log('Ausora mailer: alamat tujuan tidak valid: ' . $tujuan);
            return false;
        }
        if (empty($config['password']) || strpos((string)$config['password'], '*****') !== false) {
            error_log('Ausora mailer: password SMTP di config/mail.php belum diisi.');
            return false;
        }

        $mail = new PHPMailer(true);
        $mail->isSMTP();
        $mail->Host     = $config['host'];
        $mail->Port     = (int)$config['port'];
        $mail->SMTPAuth = true;
        $mail->Username = $config['username'];
        $mail->Password = $config['password'];
        $mail->Timeout  = (int)($config['timeout'] ?? 10);   // jangan menggantung bila SMTP lambat

        $enc = strtolower((string)($config['encryption'] ?? 'tls'));
        if ($enc === 'ssl' || $enc === 'smtps') {
            $mail->SMTPSecure = PHPMailer::ENCRYPTION_SMTPS;      // port 465
        } elseif ($enc === 'tls' || $enc === 'starttls') {
            $mail->SMTPSecure = PHPMailer::ENCRYPTION_STARTTLS;   // port 587
        } else {
            $mail->SMTPSecure  = '';                              // tanpa enkripsi (hanya untuk uji lokal)
            $mail->SMTPAutoTLS = false;
        }

        $mail->CharSet = 'UTF-8';
        $mail->setFrom($config['from_email'], $config['from_name']);
        $mail->addAddress($tujuan, $namaTujuan);
        if ($replyTo && !empty($replyTo['email']) && filter_var($replyTo['email'], FILTER_VALIDATE_EMAIL)) {
            $mail->addReplyTo($replyTo['email'], $replyTo['nama'] ?? '');
        }

        $mail->isHTML(true);
        $mail->Subject = $subjek;
        $mail->Body    = $html;
        $mail->AltBody = $teks !== '' ? $teks : trim(strip_tags($html));

        $mail->send();
        return true;
    } catch (Throwable $e) {   // Exception PHPMailer maupun error lain (mis. vendor/ belum ada)
        error_log('Ausora mailer: gagal mengirim ke ' . $tujuan . ' — ' . $e->getMessage());
        return false;
    }
}
