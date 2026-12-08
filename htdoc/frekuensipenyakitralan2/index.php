<?php
declare(strict_types=1);
require __DIR__ . '/lib.php';
$auth = require_login();

$f = Filter::fromRequest($_GET);
$sudahCari = isset($_GET['tgl1']);
$data = [];
$kunjungan = [];
$pasien = [];
$error = '';
if ($sudahCari) {
    try {
        $data = ambil_data($f);
        $kunjungan = ambil_kunjungan_harian($f);
        $pasien = ambil_rincian($f);
    } catch (PDOException $ex) {
        error_log('Frekuensi penyakit ralan: ' . $ex->getMessage());
        $error = 'Gagal mengambil data dari database.';
    }
}

// Form "Input" (filter lanjutan) dibuka otomatis jika ada filter yang terisi
$filterTerbuka = $f->poli . $f->dokter . $f->penjab . $f->kabupaten . $f->kecamatan . $f->kelurahan !== '';
$periode = tgl_indo($f->tgl1) . ' s.d. ' . tgl_indo($f->tgl2);

$lookupFields = [
    'poli'      => 'Poliklinik',
    'penjab'    => 'Cara Bayar',
    'kabupaten' => 'Kabupaten',
    'kecamatan' => 'Kecamatan',
    'kelurahan' => 'Kelurahan',
];
?>
<!doctype html>
<html lang="id">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title><?= e(config('app_title')) ?></title>
<link rel="stylesheet" href="style.css">
</head>
<body>
<?= trial_banner() ?>
<header class="topbar">
    <h1>::[ Frekuensi Penyakit Di Rawat Jalan ]::</h1>
    <div><?= e($auth['nama']) ?> · <a href="logout.php">Keluar</a></div>
</header>

<form method="get" id="frm" class="panel">
    <div class="row">
        <label>Periode
            <input type="date" name="tgl1" value="<?= e($f->tgl1) ?>" required>
        </label>
        <label>s.d.
            <input type="date" name="tgl2" value="<?= e($f->tgl2) ?>" required>
        </label>
        <label class="grow">Key Word
            <input type="search" name="cari" maxlength="90" value="<?= e($f->cari) ?>" placeholder="Kode / nama penyakit">
        </label>
        <button type="submit" class="btn primary">Cari</button>
        <button type="button" class="btn" id="btnAll">Semua</button>
    </div>

    <details <?= $filterTerbuka ? 'open' : '' ?>>
        <summary>Filter lanjutan</summary>
        <div class="grid">
            <label class="span-all">Dokter <small>(bisa pilih lebih dari 1)</small>
                <input type="hidden" name="dokter" id="dokterVal" value="<?= e($f->dokter) ?>">
                <span class="chips" id="dokterChips"></span>
                <span class="lookup">
                    <input id="dokterInput" list="dl-dokter" data-lookup="dokter" autocomplete="off"
                           placeholder="Ketik nama dokter lalu pilih / Enter (kosong = semua)">
                    <button type="button" class="clear" title="Kosongkan semua dokter" id="dokterClear">×</button>
                </span>
                <datalist id="dl-dokter"></datalist>
            </label>
            <?php foreach ($lookupFields as $name => $label): ?>
                <label><?= e($label) ?>
                    <span class="lookup">
                        <input name="<?= $name ?>" list="dl-<?= $name ?>" value="<?= e($f->$name) ?>"
                               data-lookup="<?= $name ?>" autocomplete="off" placeholder="Semua">
                        <button type="button" class="clear" title="Kosongkan" data-clear="<?= $name ?>">×</button>
                    </span>
                    <datalist id="dl-<?= $name ?>"></datalist>
                </label>
            <?php endforeach; ?>
        </div>
    </details>
</form>

<?php if ($error): ?><div class="alert"><?= e($error) ?></div><?php endif; ?>

<?php if ($sudahCari && !$error): ?>
<section class="dash">
    <div class="panel">
        <h2>Kunjungan Pasien Rawat Jalan per Hari</h2>
        <p class="info">Total <?= number_format(array_sum(array_column($kunjungan, 'jumlah')), 0, ',', '.') ?> pendaftaran · <?= e($periode) ?></p>
        <div class="dash-box"><canvas id="cKunjungan"></canvas></div>
    </div>
    <div class="panel">
        <h2>10 Diagnosa Terbanyak</h2>
        <p class="info">Diagnosa utama · <?= e($periode) ?></p>
        <div class="dash-box"><canvas id="cDiagnosa"></canvas></div>
    </div>
</section>
<?php endif; ?>

<div class="toolbar">
    <span id="recordInfo">Record : <?= count($data) ?></span>
    <span class="spacer"></span>
    <?php if ($data): ?>
        <button type="button" class="btn" data-chart="top-bar">10 Terbanyak (Batang)</button>
        <button type="button" class="btn" data-chart="top-pie">10 Terbanyak (Pie)</button>
        <button type="button" class="btn" data-chart="low-bar">10 Terkecil (Batang)</button>
        <button type="button" class="btn" data-chart="low-pie">10 Terkecil (Pie)</button>
        <a class="btn" href="rincian.php?<?= e($f->toQuery()) ?>">Rincian Pasien</a>
        <a class="btn" href="export.php?<?= e($f->toQuery()) ?>">Excel/CSV</a>
        <button type="button" class="btn primary" id="btnCetak">Cetak</button>
    <?php endif; ?>
</div>

<div class="table-wrap">
    <table id="tbl">
        <thead>
        <tr>
            <?php foreach (KOLOM as $key => $label): ?>
                <th data-key="<?= $key ?>" class="<?= in_array($key, ['kd_penyakit', 'penyakit', 'diagnosa_lain'], true) ? '' : 'n' ?>"><?= e($label) ?></th>
            <?php endforeach; ?>
        </tr>
        </thead>
        <tbody>
        <?php if (!$data): ?>
            <tr><td colspan="8" class="empty"><?= $sudahCari ? 'Tidak ada data pada periode/filter ini.' : 'Pilih periode lalu klik Cari.' ?></td></tr>
        <?php endif; ?>
        </tbody>
    </table>
</div>

<?php if ($sudahCari && !$error): ?>
<section class="panel pasien">
    <div class="toolbar">
        <h2>Daftar Pasien &amp; Diagnosa</h2>
        <span class="spacer"></span>
        <input type="search" id="cariPasien" placeholder="Cari nama / diagnosa…">
        <span id="pasienInfo"></span>
    </div>
    <div class="table-wrap">
        <table id="tblPasien">
            <thead>
            <tr>
                <th data-key="no">No</th>
                <th data-key="nm_pasien">Nama Pasien</th>
                <th data-key="umur">Umur</th>
                <th data-key="diagnosa">Diagnosa</th>
                <th data-key="nm_dokter">Dokter</th>
            </tr>
            </thead>
            <tbody></tbody>
        </table>
    </div>
</section>
<?php endif; ?>

<dialog id="chartDlg">
    <div class="dlg-head">
        <strong id="chartTitle"></strong>
        <button type="button" class="btn" onclick="this.closest('dialog').close()">Tutup</button>
    </div>
    <div class="chart-box"><canvas id="chartCanvas"></canvas></div>
</dialog>

<script src="https://cdnjs.cloudflare.com/ajax/libs/Chart.js/4.4.1/chart.umd.min.js"></script>
<script>
const DATA = <?= json_encode($data, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP) ?>;
const PERIODE = <?= json_encode($periode, JSON_HEX_TAG) ?>;
const QUERY = <?= json_encode($f->toQuery(), JSON_HEX_TAG) ?>;
const KUNJUNGAN = <?= json_encode($kunjungan, JSON_HEX_TAG) ?>;
const PASIEN = <?= json_encode(array_map(static fn($r) => [
    'nm_pasien' => $r['nm_pasien'],
    'umur'      => $r['umur'],
    'diagnosa'  => $r['kd_penyakit'] . ' - ' . $r['nm_penyakit'],
    'nm_dokter' => $r['nm_dokter'],
], $pasien), JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP) ?>;
const NUM_COLS =['lk_hidup', 'pr_hidup', 'lk_mati', 'pr_mati', 'jumlah'];

/* ---------- Tabel + sorting (klik header kolom, seperti JTable) ---------- */
let sortKey = 'kd_penyakit', sortDir = 1;
const tbody = document.querySelector('#tbl tbody');

function esc(s) {
    return String(s).replace(/[&<>"']/g, c => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));
}

function render() {
    if (!DATA.length) return;
    const rows = [...DATA].sort((a, b) => {
        const x = a[sortKey], y = b[sortKey];
        return sortDir * (typeof x === 'number' ? x - y : String(x).localeCompare(String(y), 'id', {numeric: true}));
    });
    tbody.innerHTML = rows.map(r => `<tr>
        <td><a href="rincian.php?${QUERY}&kd=${encodeURIComponent(r.kd_penyakit)}" title="Lihat rincian pasien">${esc(r.kd_penyakit)}</a></td><td>${esc(r.penyakit)}</td><td class="lain">${esc(r.diagnosa_lain)}</td>
        ${NUM_COLS.map(k => `<td class="n">${r[k]}</td>`).join('')}
    </tr>`).join('');
    document.querySelectorAll('#tbl th').forEach(th => {
        th.dataset.sort = th.dataset.key === sortKey ? (sortDir > 0 ? 'asc' : 'desc') : '';
    });
}

document.querySelectorAll('#tbl th').forEach(th => th.addEventListener('click', () => {
    const k = th.dataset.key;
    if (sortKey === k) sortDir = -sortDir;
    else { sortKey = k; sortDir = NUM_COLS.includes(k) ? -1 : 1; }
    render();
}));
render();

/* ---------- Tombol ---------- */
document.getElementById('btnAll').addEventListener('click', () => {
    const frm = document.getElementById('frm');
    frm.querySelectorAll('input:not([type=date])').forEach(i => i.value = '');
    frm.submit();
});

document.getElementById('btnCetak')?.addEventListener('click', () => {
    window.open(`cetak.php?${QUERY}&sort=${sortKey}&dir=${sortDir > 0 ? 'asc' : 'desc'}`, '_blank');
});

document.querySelectorAll('[data-clear]').forEach(b => b.addEventListener('click', () => {
    document.querySelector(`input[name="${b.dataset.clear}"]`).value = '';
}));

/* ---------- Lookup (pengganti dialog cari poli/dokter/dll) ---------- */
document.querySelectorAll('input[data-lookup]').forEach(inp => {
    let timer;
    const load = () => {
        clearTimeout(timer);
        timer = setTimeout(async () => {
            try {
                const res = await fetch(`lookup.php?jenis=${inp.dataset.lookup}&q=${encodeURIComponent(inp.value)}`);
                const list = await res.json();
                if (!Array.isArray(list)) return;
                document.getElementById('dl-' + inp.dataset.lookup).innerHTML =
                    list.map(o => `<option value="${esc(o.nama)}">${esc(o.kode)}</option>`).join('');
            } catch (e) { console.error(e); }
        }, 250);
    };
    inp.addEventListener('focus', load, {once: true});
    inp.addEventListener('input', load);
});

/* ---------- Multi dokter (chip) ---------- */
(() => {
    const val = document.getElementById('dokterVal');
    const inp = document.getElementById('dokterInput');
    const box = document.getElementById('dokterChips');
    let list = val.value ? val.value.split(';').map(s => s.trim()).filter(Boolean) : [];
    const sync = () => {
        val.value = list.join('; ');
        box.innerHTML = list.map((n, i) =>
            `<span class="chip">${esc(n)}<button type="button" data-i="${i}" title="Hapus">×</button></span>`).join('');
    };
    const add = () => {
        const n = inp.value.trim().replace(/;/g, '');
        if (n && !list.includes(n)) list.push(n);
        inp.value = '';
        sync();
    };
    // Pilih dari datalist langsung menambah chip
    inp.addEventListener('input', e => {
        if (e.inputType === 'insertReplacementText' || e.inputType === undefined ||
            [...document.getElementById('dl-dokter').options].some(o => o.value === inp.value)) add();
    });
    inp.addEventListener('keydown', e => { if (e.key === 'Enter') { e.preventDefault(); add(); } });
    box.addEventListener('click', e => {
        const i = e.target.dataset.i;
        if (i !== undefined) { list.splice(+i, 1); sync(); }
    });
    document.getElementById('dokterClear').addEventListener('click', () => { list = []; inp.value = ''; sync(); });
    // Teks yang belum jadi chip tetap ikut saat Cari
    document.getElementById('frm').addEventListener('submit', add);
    sync();
})();

/* ---------- Tabel pasien: nama, umur, diagnosa ---------- */
(() => {
    const tb = document.querySelector('#tblPasien tbody');
    if (!tb) return;
    const q = document.getElementById('cariPasien');
    let key = '', dir = 1;
    const umurHari = s => { const [n, u] = String(s).split(' '); return (+n || 0) * ({Th: 365, Bl: 30, Hr: 1}[u] || 1); };
    const draw = () => {
        const k = q.value.toLowerCase();
        let rows = PASIEN.filter(r => !k || (r.nm_pasien + ' ' + r.diagnosa + ' ' + r.nm_dokter).toLowerCase().includes(k));
        if (key && key !== 'no') rows = [...rows].sort((a, b) => dir * (key === 'umur'
            ? umurHari(a.umur) - umurHari(b.umur)
            : a[key].localeCompare(b[key], 'id')));
        tb.innerHTML = rows.length ? rows.map((r, i) => `<tr><td class="n">${i + 1}</td><td>${esc(r.nm_pasien)}</td>
            <td>${esc(r.umur)}</td><td>${esc(r.diagnosa)}</td><td>${esc(r.nm_dokter)}</td></tr>`).join('')
            : '<tr><td colspan="5" class="empty">Tidak ada data.</td></tr>';
        document.getElementById('pasienInfo').textContent = `${rows.length} pasien`;
        document.querySelectorAll('#tblPasien th').forEach(th =>
            th.dataset.sort = th.dataset.key === key ? (dir > 0 ? 'asc' : 'desc') : '');
    };
    document.querySelectorAll('#tblPasien th').forEach(th => th.addEventListener('click', () => {
        if (key === th.dataset.key) dir = -dir; else { key = th.dataset.key; dir = 1; }
        draw();
    }));
    q.addEventListener('input', draw);
    draw();
})();

/* ---------- Dashboard: kunjungan per hari + diagnosa terbanyak ---------- */
const HARI = ['Min','Sen','Sel','Rab','Kam','Jum','Sab'];
const fmtTgl = s => { const [y, m, d] = s.split('-'); return `${HARI[new Date(y, m - 1, d).getDay()]} ${d}/${m}`; };

if (window.Chart && document.getElementById('cKunjungan')) {
    new Chart(document.getElementById('cKunjungan'), {
        type: KUNJUNGAN.length > 31 ? 'line' : 'bar',
        data: {
            labels: KUNJUNGAN.map(k => fmtTgl(k.tgl)),
            datasets: [{ label: 'Pasien mendaftar', data: KUNJUNGAN.map(k => k.jumlah),
                         backgroundColor: '#2f8a5e', borderColor: '#2f8a5e', pointRadius: 2, fill: false }]
        },
        options: {
            maintainAspectRatio: false,
            plugins: { legend: { display: false } },
            scales: { y: { beginAtZero: true, ticks: { precision: 0 }, title: { display: true, text: 'Jumlah Pasien' } } }
        }
    });
}

if (window.Chart && DATA.length && document.getElementById('cDiagnosa')) {
    const top = [...DATA].sort((a, b) => b.jumlah - a.jumlah).slice(0, 10);
    new Chart(document.getElementById('cDiagnosa'), {
        type: 'bar',
        data: {
            labels: top.map(r => `${r.kd_penyakit} ${r.penyakit.length > 35 ? r.penyakit.slice(0, 35) + '…' : r.penyakit}`),
            datasets: [{ label: 'Jumlah', data: top.map(r => r.jumlah), backgroundColor: '#2a78d6' }]
        },
        options: {
            indexAxis: 'y',
            maintainAspectRatio: false,
            plugins: {
                legend: { display: false },
                tooltip: { callbacks: { title: i => `${top[i[0].dataIndex].kd_penyakit} - ${top[i[0].dataIndex].penyakit}` } }
            },
            scales: { x: { beginAtZero: true, ticks: { precision: 0 }, title: { display: true, text: 'Jumlah Kunjungan' } } }
        }
    });
}

/* ---------- Grafik 10 besar / 10 terkecil ---------- */
let chart;
const PALETTE = ['#2a78d6','#e0773a','#2fa36b','#c94a6b','#8a63c8','#c9a227','#2aa3b5','#7a8b99','#d65a9e','#5b8c2a'];

document.querySelectorAll('[data-chart]').forEach(b => b.addEventListener('click', () => {
    const [urut, jenis] = b.dataset.chart.split('-');
    const rows = [...DATA].sort((a, x) => urut === 'top' ? x.jumlah - a.jumlah : a.jumlah - x.jumlah).slice(0, 10);
    const title = (urut === 'top' ? '10 Besar' : '10 Terkecil') + ' Penyakit Di Rawat Jalan';
    const labels = rows.map(r => `${r.kd_penyakit}, ${r.penyakit}, ${r.jumlah}`);

    document.getElementById('chartTitle').textContent = `Grafik ${title} (${PERIODE})`;
    chart?.destroy();
    chart = new Chart(document.getElementById('chartCanvas'), jenis === 'bar' ? {
        type: 'bar',
        data: {
            labels: [PERIODE],
            datasets: rows.map((r, i) => ({ label: labels[i], data: [r.jumlah], backgroundColor: PALETTE[i] }))
        },
        options: {
            maintainAspectRatio: false,
            plugins: { title: { display: true, text: title }, legend: { position: 'bottom' } },
            scales: {
                x: { title: { display: true, text: 'Periode' } },
                y: { beginAtZero: true, ticks: { precision: 0 }, title: { display: true, text: 'Jumlah Penyakit' } }
            }
        }
    } : {
        type: 'pie',
        data: { labels, datasets: [{ data: rows.map(r => r.jumlah), backgroundColor: PALETTE }] },
        options: {
            maintainAspectRatio: false,
            plugins: { title: { display: true, text: title }, legend: { position: 'right' } }
        }
    });
    document.getElementById('chartDlg').showModal();
}));
</script>
</body>
</html>
