<?php
declare(strict_types=1);
/*
 * Dibuka admin dari link di grup Telegram. GET hanya menampilkan data;
 * persetujuan lewat tombol (POST) agar tidak tersetujui otomatis oleh preview/crawler.
 */
require __DIR__ . '/lib.php';

$token = (string) ($_GET['token'] ?? '');
$pesan = '';
$data  = akses_store();
$p     = preg_match('/^[a-f0-9]{8}_[a-f0-9]{24}$/', $token) ? ($data['pending'][$token] ?? null) : null;

if ($p && $_SERVER['REQUEST_METHOD'] === 'POST' && csrf_check($_POST['csrf'] ?? null)) {
    $setuju = ($_POST['aksi'] ?? '') === 'izinkan';
    akses_store(function (array &$d) use ($token, $p, $setuju) {
        unset($d['pending'][$token]);
        if ($setuju) {
            $d['whitelist'][$p['ip']] = [
                'nama' => $p['nama'], 'keperluan' => $p['keperluan'],
                'diminta' => date('c', $p['at']), 'disetujui' => date('c'),
            ];
            unset($d['blacklist'][$p['ip']]);
        }
    });
    $pesan = $setuju ? "IP {$p['ip']} ({$p['nama']}) sudah masuk whitelist." : "Permintaan {$p['nama']} ditolak.";
    telegram_kirim(($setuju ? '✅ ' : '❌ ') . htmlspecialchars($pesan, ENT_QUOTES, 'UTF-8'));
    $p = null;
}
?>
<!doctype html>
<html lang="id">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex">
<title>Verifikasi Akses - <?= e(config('app_title')) ?></title>
<link rel="stylesheet" href="style.css">
</head>
<body class="login-page">
<div class="login-box">
    <h1>Verifikasi Akses</h1>
    <?php if ($pesan): ?>
        <div class="alert ok"><?= e($pesan) ?></div>
    <?php elseif (!$p): ?>
        <div class="alert">Token tidak valid, kedaluwarsa (24 jam), atau sudah diproses.</div>
    <?php else: ?>
        <table class="kv">
            <tr><th>Nama</th><td><?= e($p['nama']) ?></td></tr>
            <tr><th>Keperluan</th><td><?= nl2br(e($p['keperluan'])) ?></td></tr>
            <tr><th>IP</th><td><code><?= e($p['ip']) ?></code></td></tr>
            <tr><th>Waktu</th><td><?= e(date('d-m-Y H:i:s', $p['at'])) ?></td></tr>
        </table>
        <form method="post" class="row">
            <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
            <button name="aksi" value="izinkan" class="btn primary">Izinkan (Whitelist)</button>
            <button name="aksi" value="tolak" class="btn">Tolak</button>
        </form>
    <?php endif; ?>
</div>
</body>
</html>
