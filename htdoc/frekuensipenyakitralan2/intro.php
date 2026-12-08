<?php
declare(strict_types=1);
/*
 * Halaman depan: pengunjung memperkenalkan diri (nama + keperluan).
 * Data dikirim ke grup Telegram beserta link verifikasi untuk memasukkan IP ke whitelist.
 */
require __DIR__ . '/lib.php';

$ip = client_ip();
if (($sisa = ip_blacklist_sisa($ip)) > 0) {
    akses_ditolak($sisa);
}
if (ip_whitelisted($ip)) {
    header('Location: login.php');
    exit;
}

$error = '';
$nama = $keperluan = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $nama      = trim(preg_replace('/\s+/u', ' ', (string) ($_POST['nama'] ?? '')));
    $keperluan = trim((string) ($_POST['keperluan'] ?? ''));

    if (!csrf_check($_POST['csrf'] ?? null)) {
        $error = 'Sesi kedaluwarsa, silakan coba lagi.';
    } elseif (!preg_match('/^[\p{L} .,\'-]{3,60}$/u', $nama) || !preg_match('/\p{L}{2}/u', $nama)) {
        $error = 'Isi nama lengkap Anda dengan benar (3–60 huruf).';
    } elseif (mb_strlen($keperluan) < 15 || mb_strlen($keperluan) > 300 || !preg_match('/(\p{L}+\W+){2,}\p{L}+/u', $keperluan)) {
        $error = 'Jelaskan keperluan Anda dengan jelas (minimal 3 kata, 15–300 karakter).';
    } else {
        $token = bin2hex(random_bytes(4)) . '_' . bin2hex(random_bytes(12));
        $ok = akses_store(function (array &$d) use ($ip, $nama, $keperluan, $token) {
            // Batasi 1 permintaan per IP per 5 menit agar grup tidak dibanjiri
            foreach ($d['pending'] as $p) {
                if ($p['ip'] === $ip && $p['at'] > time() - 300) {
                    return false;
                }
            }
            $d['pending'][$token] = ['ip' => $ip, 'nama' => $nama, 'keperluan' => $keperluan, 'at' => time()];
            return true;
        });

        if (!$ok) {
            $error = 'Permintaan Anda sudah terkirim, mohon tunggu persetujuan admin.';
        } else {
            $link = rtrim((string) config('base_url'), '/') . '/verifikasi.php?token=' . $token;
            $h = static fn(string $s) => htmlspecialchars($s, ENT_QUOTES, 'UTF-8');
            $terkirim = telegram_kirim(
                "🔐 <b>Permintaan Akses</b> — " . $h((string) config('app_title')) . "\n\n"
                . "👤 Nama: <b>" . $h($nama) . "</b>\n"
                . "📝 Keperluan: " . $h($keperluan) . "\n"
                . "🌐 IP: <code>" . $h($ip) . "</code>\n"
                . "🕒 " . date('d-m-Y H:i:s') . "\n"
                . "🖥 " . $h(mb_substr((string) ($_SERVER['HTTP_USER_AGENT'] ?? '-'), 0, 120)) . "\n\n"
                . "Izinkan masuk whitelist:\n" . $h($link)
            );
            $_SESSION['intro'] = ['nama' => $nama, 'terkirim' => $terkirim];
            header('Location: login.php');
            exit;
        }
    }
}
?>
<!doctype html>
<html lang="id">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Perkenalan - <?= e(config('app_title')) ?></title>
<link rel="stylesheet" href="style.css">
</head>
<body class="login-page">
<form method="post" class="login-box">
    <h1><?= e(config('app_title')) ?></h1>
    <p class="info">Silakan perkenalkan diri Anda. Admin akan memverifikasi permintaan ini sebelum perangkat Anda diizinkan.</p>
    <?php if ($error): ?><div class="alert"><?= e($error) ?></div><?php endif; ?>
    <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
    <label>Nama Lengkap<input name="nama" required minlength="3" maxlength="60" value="<?= e($nama) ?>" autofocus></label>
    <label>Keperluan<textarea name="keperluan" required minlength="15" maxlength="300" rows="4"
        placeholder="Contoh: Rekap laporan 10 besar penyakit poli umum bulan November"><?= e($keperluan) ?></textarea></label>
    <button type="submit" class="btn primary">Kirim &amp; Lanjut</button>
    <a class="skip" href="login.php?lewati=1">Lewati</a>
</form>
</body>
</html>
