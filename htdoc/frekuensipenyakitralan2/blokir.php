<?php
// Di-include oleh akses_ditolak(); $menit tersedia dari sana.
if (!function_exists('akses_ditolak')) { http_response_code(404); exit; }
?>
<!doctype html>
<html lang="id">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta http-equiv="refresh" content="60">
<title>AKSES DITOLAK</title>
<link rel="stylesheet" href="style.css">
</head>
<body class="blokir">
<div class="trial-dark">
    <div class="glitch" data-text="AKSES DITOLAK">AKSES DITOLAK</div>
    <p>Perangkat Anda tidak dikenali dan telah diblokir.</p>
    <p class="kecil">Coba lagi dalam <?= (int) $menit ?> menit.</p>
</div>
</body>
</html>
