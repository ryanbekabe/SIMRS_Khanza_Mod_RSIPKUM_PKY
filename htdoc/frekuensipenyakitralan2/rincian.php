<?php
declare(strict_types=1);
/** Rincian Pasien: satu baris per kunjungan (nama, No. RM, umur, diagnosa). ?csv=1 untuk ekspor. */
require __DIR__ . '/lib.php';
$auth = require_login();

$f  = Filter::fromRequest($_GET);
$kd = mb_substr(trim((string) ($_GET['kd'] ?? '')), 0, 15);

$error = '';
$data = [];
try {
    $data = ambil_rincian($f, $kd);
} catch (PDOException $ex) {
    error_log('Rincian penyakit ralan: ' . $ex->getMessage());
    $error = 'Gagal mengambil data dari database.';
}

$query = $f->toQuery() . ($kd !== '' ? '&kd=' . rawurlencode($kd) : '');

if (isset($_GET['csv']) && !$error) {
    $nama = sprintf('RincianPasienRalan_%s_sd_%s%s.csv', $f->tgl1, $f->tgl2, $kd !== '' ? '_' . preg_replace('/[^A-Za-z0-9.]/', '', $kd) : '');
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . $nama . '"');
    $out = fopen('php://output', 'w');
    fwrite($out, "\xEF\xBB\xBF");
    fputcsv($out, array_values(KOLOM_RINCIAN), ';');
    foreach ($data as $row) {
        $row['no_rkm_medis'] = "\t" . $row['no_rkm_medis']; // agar nol di depan No. RM tidak hilang di Excel
        fputcsv($out, array_values($row), ';');
    }
    fclose($out);
    exit;
}
?>
<!doctype html>
<html lang="id">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Rincian Pasien - <?= e(config('app_title')) ?></title>
<link rel="stylesheet" href="style.css">
</head>
<body>
<?= trial_banner() ?>
<header class="topbar">
    <h1>::[ Rincian Pasien Penyakit Di Rawat Jalan ]::</h1>
    <div><?= e($auth['nama']) ?> · <a href="logout.php">Keluar</a></div>
</header>

<div class="toolbar">
    <a class="btn" href="index.php?<?= e($f->toQuery()) ?>">&larr; Kembali ke Frekuensi</a>
    <span>Periode: <?= e(tgl_indo($f->tgl1) . ' s.d. ' . tgl_indo($f->tgl2)) ?><?= $kd !== '' ? ' · Kode: ' . e($kd) : '' ?></span>
    <span class="spacer"></span>
    <span>Record : <?= count($data) ?></span>
    <?php if ($data): ?>
        <a class="btn" href="rincian.php?<?= e($query) ?>&amp;csv=1">Excel/CSV</a>
        <button type="button" class="btn primary" onclick="window.print()">Cetak</button>
    <?php endif; ?>
</div>

<?php if ($error): ?><div class="alert"><?= e($error) ?></div><?php endif; ?>

<div class="table-wrap">
    <table>
        <thead>
        <tr><th class="n">No</th><?php foreach (KOLOM_RINCIAN as $label): ?><th><?= e($label) ?></th><?php endforeach; ?></tr>
        </thead>
        <tbody>
        <?php if (!$data): ?>
            <tr><td colspan="<?= count(KOLOM_RINCIAN) + 1 ?>" class="empty">Tidak ada data pada periode/filter ini.</td></tr>
        <?php endif; ?>
        <?php foreach ($data as $i => $r): ?>
            <tr>
                <td class="n"><?= $i + 1 ?></td>
                <td><?= e(tgl_indo($r['tgl_registrasi'])) ?></td>
                <?php foreach (array_slice(array_keys(KOLOM_RINCIAN), 1) as $k): ?>
                    <td><?= e($r[$k]) ?></td>
                <?php endforeach; ?>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
</div>
</body>
</html>
