<?php
declare(strict_types=1);
require __DIR__ . '/lib.php';

$ip = client_ip();
if (($sisa = ip_blacklist_sisa($ip)) > 0) {
    akses_ditolak($sisa);
}
$whitelisted = ip_whitelisted($ip);
$intro = $_SESSION['intro'] ?? null;
// Halaman depan: perkenalan dulu (boleh dilewati, tapi sesi dibatasi)
if (!$whitelisted && !$intro && $_SERVER['REQUEST_METHOD'] === 'GET' && !isset($_GET['lewati'])) {
    header('Location: intro.php');
    exit;
}

$error = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!csrf_check($_POST['csrf'] ?? null)) {
        $error = 'Sesi kedaluwarsa, silakan coba lagi.';
    } else {
        try {
            $auth = login_attempt(trim((string) ($_POST['user'] ?? '')), (string) ($_POST['pass'] ?? ''));
            if ($auth) {
                session_regenerate_id(true);
                $_SESSION['auth'] = $auth;
                $_SESSION['intro'] = $intro;
                if (!ip_whitelisted($ip)) {
                    $_SESSION['trial_until'] = time() + (int) config('trial_seconds');
                }
                header('Location: index.php');
                exit;
            }
            $error = 'User ID atau password salah.';
        } catch (PDOException $ex) {
            error_log('Login error: ' . $ex->getMessage());
            $error = 'Koneksi database gagal.';
        }
    }
}
?>
<!doctype html>
<html lang="id">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Login - <?= e(config('app_title')) ?></title>
<link rel="stylesheet" href="style.css">
</head>
<body class="login-page">
<form method="post" class="login-box">
    <h1><?= e(config('app_title')) ?></h1>
    <?php if (!$whitelisted): ?>
        <div class="alert warn">
            <?php if ($intro): ?>
                Terima kasih, <?= e($intro['nama']) ?>. <?= $intro['terkirim'] ? 'Permintaan Anda sudah dikirim ke admin.' : 'Notifikasi ke admin gagal terkirim.' ?>
                Sampai disetujui, sesi login dibatasi <?= (int) config('trial_seconds') ?> detik.
            <?php else: ?>
                Perangkat Anda belum diverifikasi: sesi login hanya <?= (int) config('trial_seconds') ?> detik.
                <a href="intro.php">Perkenalkan diri</a>
            <?php endif; ?>
        </div>
    <?php endif; ?>
    <?php if ($error): ?><div class="alert"><?= e($error) ?></div><?php endif; ?>
    <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
    <label>User ID<input name="user" required autofocus autocomplete="username"></label>
    <label>Password<input type="password" name="pass" required autocomplete="current-password"></label>
    <button type="submit" class="btn primary">Masuk</button>
</form>
</body>
</html>
