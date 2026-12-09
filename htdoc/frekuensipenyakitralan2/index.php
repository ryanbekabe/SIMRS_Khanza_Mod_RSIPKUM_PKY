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
        <h2>Kunjungan Non Lansia &amp; Lansia per Hari</h2>
        <p class="info">Total <?= number_format(array_sum(array_column($kunjungan, 'jumlah')), 0, ',', '.') ?> pendaftaran
            · Non Lansia <?= number_format(array_sum(array_column($kunjungan, 'non_lansia')), 0, ',', '.') ?>
            · Lansia (≥ 60 th) <?= number_format(array_sum(array_column($kunjungan, 'lansia')), 0, ',', '.') ?>
            · <?= e($periode) ?></p>
        <div class="dash-box"><canvas id="cLansia"></canvas></div>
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
        <button type="button" class="btn" id="btnXlsPasien">Export Excel</button>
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
    let key = '', dir = 1, tampil = [];
    const umurHari = s => { const [n, u] = String(s).split(' '); return (+n || 0) * ({Th: 365, Bl: 30, Hr: 1}[u] || 1); };
    const draw = () => {
        const k = q.value.toLowerCase();
        let rows = PASIEN.filter(r => !k || (r.nm_pasien + ' ' + r.diagnosa + ' ' + r.nm_dokter).toLowerCase().includes(k));
        if (key && key !== 'no') rows = [...rows].sort((a, b) => dir * (key === 'umur'
            ? umurHari(a.umur) - umurHari(b.umur)
            : a[key].localeCompare(b[key], 'id')));
        tampil = rows;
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

    document.getElementById('btnXlsPasien').addEventListener('click', () => {
        const head = ['No', 'Nama Pasien', 'Umur', 'Diagnosa', 'Dokter'];
        const body = tampil.map((r, i) => [i + 1, r.nm_pasien, r.umur, r.diagnosa, r.nm_dokter]);
        const nama = `DaftarPasienDiagnosa_${QUERY.match(/tgl1=([^&]*)/)[1]}_sd_${QUERY.match(/tgl2=([^&]*)/)[1]}.xlsx`;
        unduhXlsx(nama, 'Pasien', [[`Daftar Pasien & Diagnosa Rawat Jalan (${PERIODE})`], [], head, ...body], [6, 32, 10, 55, 32]);
    });
})();

/* ---------- Ekspor .xlsx tanpa library (ZIP tanpa kompresi) ---------- */
function unduhXlsx(namaFile, namaSheet, baris, lebar = []) {
    const x = v => String(v).replace(/[&<>"]/g, c => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;'}[c]))
                            .replace(/[\x00-\x08\x0B\x0C\x0E-\x1F]/g, '');
    const kol = n => { let s = ''; for (n++; n; n = Math.floor((n - 1) / 26)) s = String.fromCharCode(65 + (n - 1) % 26) + s; return s; };
    const rows = baris.map((r, ri) => `<row r="${ri + 1}">` + r.map((v, ci) => {
        const ref = kol(ci) + (ri + 1), st = ri === 2 ? ' s="1"' : '';
        return typeof v === 'number'
            ? `<c r="${ref}"${st}><v>${v}</v></c>`
            : `<c r="${ref}" t="inlineStr"${st}><is><t xml:space="preserve">${x(v)}</t></is></c>`;
    }).join('') + '</row>').join('');
    const cols = lebar.length ? '<cols>' + lebar.map((w, i) => `<col min="${i + 1}" max="${i + 1}" width="${w}" customWidth="1"/>`).join('') + '</cols>' : '';
    const files = {
        '[Content_Types].xml': '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/><Default Extension="xml" ContentType="application/xml"/><Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/><Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/><Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/></Types>',
        '_rels/.rels': '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/></Relationships>',
        'xl/workbook.xml': `<?xml version="1.0" encoding="UTF-8" standalone="yes"?><workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"><sheets><sheet name="${x(namaSheet)}" sheetId="1" r:id="rId1"/></sheets></workbook>`,
        'xl/_rels/workbook.xml.rels': '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet1.xml"/><Relationship Id="rId2" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/></Relationships>',
        'xl/styles.xml': '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><fonts count="2"><font><sz val="11"/><name val="Calibri"/></font><font><b/><sz val="11"/><name val="Calibri"/></font></fonts><fills count="2"><fill><patternFill patternType="none"/></fill><fill><patternFill patternType="gray125"/></fill></fills><borders count="1"><border/></borders><cellStyleXfs count="1"><xf/></cellStyleXfs><cellXfs count="2"><xf/><xf fontId="1" applyFont="1"/></cellXfs></styleSheet>',
        'xl/worksheets/sheet1.xml': `<?xml version="1.0" encoding="UTF-8" standalone="yes"?><worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><sheetViews><sheetView workbookViewId="0"><pane ySplit="3" topLeftCell="A4" activePane="bottomLeft" state="frozen"/></sheetView></sheetViews>${cols}<sheetData>${rows}</sheetData>${baris.length > 3 ? `<autoFilter ref="A3:${kol(baris[2].length - 1)}${baris.length}"/>` : ''}</worksheet>`,
    };
    // ZIP "stored" (tanpa kompresi) + CRC32
    const enc = new TextEncoder(), crcT = [...Array(256)].map((_, n) => { for (let k = 0; k < 8; k++) n = n & 1 ? 0xEDB88320 ^ (n >>> 1) : n >>> 1; return n >>> 0; });
    const crc = b => { let c = ~0; for (const v of b) c = crcT[(c ^ v) & 255] ^ (c >>> 8); return ~c >>> 0; };
    const u16 = n => [n & 255, n >>> 8 & 255], u32 = n => [n & 255, n >>> 8 & 255, n >>> 16 & 255, n >>> 24 & 255];
    const parts = [], central = []; let off = 0;
    for (const [nm, isi] of Object.entries(files)) {
        const n = enc.encode(nm), d = enc.encode(isi), c = crc(d);
        const meta = [...u16(20), ...u16(0x0800), ...u16(0), ...u16(0), ...u16(0x21), ...u32(c), ...u32(d.length), ...u32(d.length), ...u16(n.length), ...u16(0)];
        const lh = new Uint8Array([...u32(0x04034b50), ...meta, ...n]);
        parts.push(lh, d);
        central.push(new Uint8Array([...u32(0x02014b50), ...u16(20), ...meta, ...u16(0), ...u16(0), ...u16(0), ...u32(0), ...u32(off), ...n]));
        off += lh.length + d.length;
    }
    const cdLen = central.reduce((a, b) => a + b.length, 0), cnt = central.length;
    const end = new Uint8Array([...u32(0x06054b50), ...u16(0), ...u16(0), ...u16(cnt), ...u16(cnt), ...u32(cdLen), ...u32(off), ...u16(0)]);
    const a = document.createElement('a');
    a.href = URL.createObjectURL(new Blob([...parts, ...central, end], {type: 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'}));
    a.download = namaFile;
    document.body.appendChild(a); a.click(); a.remove();
    setTimeout(() => URL.revokeObjectURL(a.href), 1000);
}

/* ---------- Dashboard: kunjungan per hari + diagnosa terbanyak ---------- */
const HARI = ['Min','Sen','Sel','Rab','Kam','Jum','Sab'];
const fmtTgl = s => { const [y, m, d] = s.split('-'); return `${HARI[new Date(y, m - 1, d).getDay()]} ${d}/${m}`; };

if (window.Chart && document.getElementById('cLansia')) {
    const garis = KUNJUNGAN.length > 31;
    new Chart(document.getElementById('cLansia'), {
        type: garis ? 'line' : 'bar',
        data: {
            labels: KUNJUNGAN.map(k => fmtTgl(k.tgl)),
            datasets: [
                { label: 'Non Lansia (< 60 th)', data: KUNJUNGAN.map(k => k.non_lansia),
                  backgroundColor: '#2a78d6', borderColor: '#2a78d6', pointRadius: 2, fill: false },
                { label: 'Lansia (≥ 60 th)', data: KUNJUNGAN.map(k => k.lansia),
                  backgroundColor: '#e0773a', borderColor: '#e0773a', pointRadius: 2, fill: false }
            ]
        },
        options: {
            maintainAspectRatio: false,
            interaction: { mode: 'index', intersect: false },
            plugins: {
                legend: { position: 'bottom' },
                tooltip: { callbacks: { footer: i => `Total: ${KUNJUNGAN[i[0].dataIndex].jumlah}` } }
            },
            scales: {
                x: { stacked: !garis },
                y: { stacked: !garis, beginAtZero: true, ticks: { precision: 0 }, title: { display: true, text: 'Jumlah Pasien' } }
            }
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
