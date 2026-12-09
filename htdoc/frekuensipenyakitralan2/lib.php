<?php
declare(strict_types=1);

/*
 * Port PHP 8.2 dari laporan/DlgFrekuensiPenyakitRalan.java
 *
 * Perbedaan utama dengan versi Java:
 * - Versi Java menjalankan 1 query utama + 5 query per penyakit (N+1) dan
 *   menulis ke tabel temporary_surveilens_penyakit. Di sini semua dihitung
 *   dengan 2 query agregat (COUNT DISTINCT / GROUP_CONCAT) tanpa menulis
 *   ke database, dengan hasil yang sama.
 */

session_start([
    'cookie_httponly' => true,
    'cookie_samesite' => 'Lax',
    'use_strict_mode' => true,
]);

$CONFIG = require __DIR__ . '/config.php';

function config(string $key): mixed
{
    global $CONFIG;
    return $CONFIG[$key] ?? null;
}

function db(): PDO
{
    static $pdo = null;
    if ($pdo instanceof PDO) {
        return $pdo;
    }
    $c = config('db');
    $dsn = sprintf('mysql:host=%s;port=%d;dbname=%s;charset=%s', $c['host'], $c['port'], $c['name'], $c['charset']);
    $pdo = new PDO($dsn, $c['user'], $c['pass'], [
        PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES   => false,
    ]);
    // Daftar "Diagnosa Lain" bisa panjang
    $pdo->exec('SET SESSION group_concat_max_len = 1000000');
    return $pdo;
}

function e(mixed $v): string
{
    return htmlspecialchars((string) $v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function csrf_token(): string
{
    if (empty($_SESSION['csrf'])) {
        $_SESSION['csrf'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf'];
}

function csrf_check(?string $token): bool
{
    return is_string($token) && hash_equals($_SESSION['csrf'] ?? '', $token);
}

/* ------------------------------------------------------------------ */
/* Otentikasi (sama dengan fungsi/akses.java)                          */
/* ------------------------------------------------------------------ */

/**
 * @return array{nama:string, penyakit_ralan:bool}|null
 */
function login_attempt(string $user, string $pass): ?array
{
    $ku = config('aes_user_key');
    $kp = config('aes_pass_key');

    $st = db()->prepare('SELECT 1 FROM admin WHERE usere = AES_ENCRYPT(?, ?) AND passworde = AES_ENCRYPT(?, ?)');
    $st->execute([$user, $ku, $pass, $kp]);
    if ($st->fetchColumn()) {
        return ['nama' => 'Admin Utama', 'penyakit_ralan' => true];
    }

    $st = db()->prepare('SELECT penyakit_ralan FROM user WHERE id_user = AES_ENCRYPT(?, ?) AND password = AES_ENCRYPT(?, ?)');
    $st->execute([$user, $ku, $pass, $kp]);
    $row = $st->fetch();
    if ($row) {
        return ['nama' => $user, 'penyakit_ralan' => $row['penyakit_ralan'] === 'true'];
    }
    return null;
}

function require_login(): array
{
    $ip = client_ip();
    if (($sisa = ip_blacklist_sisa($ip)) > 0) {
        akses_ditolak($sisa);
    }
    if (empty($_SESSION['auth'])) {
        header('Location: login.php');
        exit;
    }
    if (!$_SESSION['auth']['penyakit_ralan']) {
        http_response_code(403);
        exit('Maaf, Anda tidak memiliki hak akses ke menu Frekuensi Penyakit Ralan.');
    }
    if (ip_whitelisted($ip)) {
        unset($_SESSION['trial_until']);
    } else {
        $_SESSION['trial_until'] ??= time() + (int) config('trial_seconds');
        if (time() >= $_SESSION['trial_until']) {
            blacklist_ip($ip);
            $_SESSION = [];
            session_destroy();
            akses_ditolak((int) config('blacklist_seconds'));
        }
    }
    return $_SESSION['auth'];
}

/* ------------------------------------------------------------------ */
/* Whitelist / blacklist IP + perkenalan (disimpan di data/akses.json) */
/* ------------------------------------------------------------------ */

function client_ip(): string
{
    if (config('trust_proxy') && !empty($_SERVER['HTTP_X_FORWARDED_FOR'])) {
        $ip = trim(explode(',', (string) $_SERVER['HTTP_X_FORWARDED_FOR'])[0]);
        if (filter_var($ip, FILTER_VALIDATE_IP)) {
            return $ip;
        }
    }
    return (string) ($_SERVER['REMOTE_ADDR'] ?? '0.0.0.0');
}

/**
 * Baca-ubah-tulis data akses secara atomik (flock).
 * $fn menerima array data by-reference; nilai kembaliannya diteruskan.
 */
function akses_store(?callable $fn = null): mixed
{
    $dir  = __DIR__ . '/data';
    $file = $dir . '/akses.json';
    if (!is_dir($dir)) {
        @mkdir($dir, 0770, true);
    }
    $h = @fopen($file, 'c+');
    if (!$h) {
        error_log("Frekuensi penyakit: tidak bisa menulis $file (cek folder data/ & permission)");
        http_response_code(500);
        exit('Konfigurasi server belum lengkap: folder <b>data/</b> belum ada atau tidak bisa ditulis oleh PHP. '
            . 'Buat folder tersebut dan beri izin tulis untuk user web server (mis. chown www-data / chmod 770).');
    }
    try {
        flock($h, $fn ? LOCK_EX : LOCK_SH);
        $data = json_decode((string) stream_get_contents($h), true) ?: [];
        $data += ['whitelist' => [], 'blacklist' => [], 'pending' => []];
        if (!$fn) {
            return $data;
        }
        // bersihkan yang kedaluwarsa
        $now = time();
        $data['blacklist'] = array_filter($data['blacklist'], fn($until) => $until > $now);
        $data['pending'] = array_filter($data['pending'], fn($p) => $p['at'] > $now - 86400);

        $ret = $fn($data);
        ftruncate($h, 0);
        rewind($h);
        fwrite($h, json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        fflush($h);
        return $ret;
    } finally {
        flock($h, LOCK_UN);
        fclose($h);
    }
}

function ip_whitelisted(string $ip): bool
{
    return isset(akses_store()['whitelist'][$ip]);
}

/** Sisa detik blacklist, 0 jika tidak diblokir. */
function ip_blacklist_sisa(string $ip): int
{
    return max(0, (int) (akses_store()['blacklist'][$ip] ?? 0) - time());
}

function blacklist_ip(string $ip): void
{
    akses_store(function (array &$d) use ($ip) {
        $d['blacklist'][$ip] = time() + (int) config('blacklist_seconds');
    });
}

/** Halaman gelap "akses ditolak", lalu berhenti. */
function akses_ditolak(int $sisa): never
{
    http_response_code(403);
    if (str_contains((string) ($_SERVER['HTTP_ACCEPT'] ?? ''), 'application/json')
        || basename((string) $_SERVER['SCRIPT_NAME']) === 'lookup.php') {
        header('Content-Type: application/json');
        exit(json_encode(['error' => 'diblokir', 'sisa' => $sisa]));
    }
    $menit = (int) ceil($sisa / 60);
    require __DIR__ . '/blokir.php';
    exit;
}

function telegram_kirim(string $html): bool
{
    $t = config('telegram') ?? [];
    if (empty($t['bot_token']) || empty($t['chat_id'])) {
        error_log('Telegram belum dikonfigurasi');
        return false;
    }
    if (!function_exists('curl_init')) {
        error_log('Ekstensi PHP curl tidak aktif, notifikasi Telegram tidak terkirim');
        return false;
    }
    $ch = curl_init('https://api.telegram.org/bot' . $t['bot_token'] . '/sendMessage');
    curl_setopt_array($ch, [
        CURLOPT_POST           => true,
        CURLOPT_POSTFIELDS     => http_build_query([
            'chat_id'    => $t['chat_id'],
            'text'       => $html,
            'parse_mode' => 'HTML',
            // Wajib: preview link Telegram akan membuka URL verifikasi
            'disable_web_page_preview' => 'true',
        ]),
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT        => 10,
    ]);
    $res = curl_exec($ch);
    $ok = $res !== false && (json_decode((string) $res, true)['ok'] ?? false);
    if (!$ok) {
        error_log('Telegram gagal: ' . ($res === false ? curl_error($ch) : $res));
    }
    curl_close($ch);
    return (bool) $ok;
}

/** Banner hitung mundur untuk IP yang belum di-whitelist (dipanggil di halaman setelah login). */
function trial_banner(): string
{
    if (!isset($_SESSION['trial_until'])) {
        return '';
    }
    $sisa = max(0, $_SESSION['trial_until'] - time());
    return <<<HTML
<div id="trialBar" class="trial-bar">IP Anda belum diverifikasi. Sesi berakhir dalam <b id="trialSisa">{$sisa}</b> detik.
 <a href="intro.php">Perkenalkan diri</a></div>
<div id="trialDark" class="trial-dark" hidden><div class="glitch" data-text="WAKTU HABIS">WAKTU HABIS</div><p>Akses tidak dikenal terdeteksi&hellip;</p></div>
<script>
(() => {
    let s = {$sisa};
    const el = document.getElementById('trialSisa');
    const t = setInterval(() => {
        el.textContent = --s < 0 ? 0 : s;
        if (s > 0) return;
        clearInterval(t);
        document.getElementById('trialDark').hidden = false;
        document.body.classList.add('kiamat');
        // Server yang memutuskan: logout + blacklist, atau lanjut jika sudah di-whitelist
        setTimeout(() => location.href = 'index.php', 3500);
    }, 1000);
})();
</script>
HTML;
}

/* ------------------------------------------------------------------ */
/* Filter                                                              */
/* ------------------------------------------------------------------ */

final readonly class Filter
{
    public function __construct(
        public string $tgl1,
        public string $tgl2,
        public string $poli = '',
        public string $dokter = '',
        public string $penjab = '',
        public string $kabupaten = '',
        public string $kecamatan = '',
        public string $kelurahan = '',
        public string $cari = '',
    ) {}

    public static function fromRequest(array $q): self
    {
        $today = date('Y-m-d');
        $str = static fn(string $k, int $max = 100): string => mb_substr(trim((string) ($q[$k] ?? '')), 0, $max);
        $tgl = static function (string $k) use ($q, $today): string {
            $v = (string) ($q[$k] ?? '');
            $d = DateTimeImmutable::createFromFormat('!Y-m-d', $v);
            return ($d && $d->format('Y-m-d') === $v) ? $v : $today;
        };

        return new self(
            tgl1: $tgl('tgl1'),
            tgl2: $tgl('tgl2'),
            poli: $str('poli'),
            // Bisa lebih dari 1 dokter, dipisah titik koma (nama dokter bisa mengandung koma)
            dokter: implode('; ', array_slice(array_values(array_unique(array_filter(
                array_map('trim', explode(';', $str('dokter', 2000))), 'strlen'))), 0, 50)),
            penjab: $str('penjab'),
            kabupaten: $str('kabupaten'),
            kecamatan: $str('kecamatan'),
            kelurahan: $str('kelurahan'),
            cari: $str('cari', 90), // batasInput 90 karakter di versi Java
        );
    }

    /** @return list<string> */
    public function dokterList(): array
    {
        return $this->dokter === '' ? [] : explode('; ', $this->dokter);
    }

    public function toQuery(): string
    {
        return http_build_query(get_object_vars($this));
    }
}

/**
 * Kondisi filter poli/dokter/cara bayar/wilayah (dokter boleh lebih dari 1 → IN).
 *
 * @return array{0:string, 1:list<string>}
 */
function filter_where(Filter $f): array
{
    $sql = '';
    $params = [];
    if ($dok = $f->dokterList()) {
        $sql .= ' AND d.nm_dokter IN (' . implode(',', array_fill(0, count($dok), '?')) . ') ';
        array_push($params, ...$dok);
    }
    foreach ([
        'pl.nm_poli'    => $f->poli,
        'pj.png_jawab'  => $f->penjab,
        'kb.nm_kab'     => $f->kabupaten,
        'kc.nm_kec'     => $f->kecamatan,
        'kl.nm_kel'     => $f->kelurahan,
    ] as $col => $val) {
        if ($val !== '') {
            $sql .= " AND $col = ? ";
            $params[] = $val;
        }
    }
    return [$sql, $params];
}

/**
 * FROM + WHERE yang identik dengan query di tampil() versi Java.
 *
 * @return array{0:string, 1:list<string>}
 */
function base_from_where(Filter $f, bool $withCari, string $extraJoin = ''): array
{
    $sql = "FROM diagnosa_pasien dp
            INNER JOIN penyakit   p  ON p.kd_penyakit  = dp.kd_penyakit
            INNER JOIN reg_periksa rp ON rp.no_rawat    = dp.no_rawat
            INNER JOIN dokter     d  ON rp.kd_dokter   = d.kd_dokter
            INNER JOIN pasien     ps ON rp.no_rkm_medis = ps.no_rkm_medis
            INNER JOIN poliklinik pl ON rp.kd_poli     = pl.kd_poli
            INNER JOIN penjab     pj ON rp.kd_pj       = pj.kd_pj
            INNER JOIN kabupaten  kb ON ps.kd_kab      = kb.kd_kab
            INNER JOIN kecamatan  kc ON ps.kd_kec      = kc.kd_kec
            INNER JOIN kelurahan  kl ON ps.kd_kel      = kl.kd_kel
            $extraJoin
            WHERE rp.status_lanjut = 'Ralan'
              AND dp.status = 'Ralan'
              AND dp.prioritas = '1'
              AND rp.tgl_registrasi BETWEEN ? AND ? ";
    $params = [$f->tgl1, $f->tgl2];
    [$w, $p] = filter_where($f);
    $sql .= $w;
    array_push($params, ...$p);

    if ($withCari && $f->cari !== '') {
        $sql .= ' AND (p.kd_penyakit LIKE ? OR p.nm_penyakit LIKE ?) ';
        $like = '%' . $f->cari . '%';
        $params[] = $like;
        $params[] = $like;
    }
    return [$sql, $params];
}

/**
 * Hasil setara dengan isi tabMode pada versi Java.
 *
 * @return list<array{kd_penyakit:string, penyakit:string, diagnosa_lain:string,
 *                    lk_hidup:int, pr_hidup:int, lk_mati:int, pr_mati:int, jumlah:int}>
 */
function ambil_data(Filter $f): array
{
    [$fromWhere, $params] = base_from_where($f, true);
    [$fromWhereMati] = base_from_where($f, true, 'LEFT JOIN pasien_mati pm ON pm.no_rkm_medis = ps.no_rkm_medis');

    // i = jumlah no_rawat; a/b = Lk/Pr yang tercatat di pasien_mati;
    // c/d = total Lk/Pr dikurangi yang mati (sama dengan logika Java).
    $sql = "SELECT p.kd_penyakit,
                   SUBSTRING(p.nm_penyakit, 1, 80) AS penyakit,
                   COUNT(DISTINCT dp.no_rawat) AS jumlah,
                   COUNT(DISTINCT CASE WHEN ps.jk = 'L' THEN dp.no_rawat END) AS total_lk,
                   COUNT(DISTINCT CASE WHEN ps.jk = 'P' THEN dp.no_rawat END) AS total_pr,
                   COUNT(DISTINCT CASE WHEN ps.jk = 'L' AND pm.no_rkm_medis IS NOT NULL THEN dp.no_rawat END) AS lk_mati,
                   COUNT(DISTINCT CASE WHEN ps.jk = 'P' AND pm.no_rkm_medis IS NOT NULL THEN dp.no_rawat END) AS pr_mati
            $fromWhereMati
            GROUP BY p.kd_penyakit
            ORDER BY p.kd_penyakit";
    $st = db()->prepare($sql);
    $st->execute($params);
    $rows = $st->fetchAll();
    if (!$rows) {
        return [];
    }

    // Diagnosa sekunder (prioritas <> 1) dari kunjungan yang sama
    $sql2 = "SELECT x.kd_penyakit,
                    GROUP_CONCAT(DISTINCT d2.kd_penyakit ORDER BY d2.kd_penyakit SEPARATOR ', ') AS lain
             FROM (SELECT DISTINCT dp.kd_penyakit, dp.no_rawat $fromWhere) x
             INNER JOIN diagnosa_pasien d2
                     ON d2.no_rawat = x.no_rawat AND d2.prioritas <> '1' AND d2.status = 'Ralan'
             GROUP BY x.kd_penyakit";
    $st2 = db()->prepare($sql2);
    $st2->execute($params);
    $lain = $st2->fetchAll(PDO::FETCH_KEY_PAIR);

    $hasil = [];
    foreach ($rows as $r) {
        $hasil[] = [
            'kd_penyakit'   => (string) $r['kd_penyakit'],
            'penyakit'      => (string) $r['penyakit'],
            'diagnosa_lain' => (string) ($lain[$r['kd_penyakit']] ?? ''),
            'lk_hidup'      => (int) $r['total_lk'] - (int) $r['lk_mati'],
            'pr_hidup'      => (int) $r['total_pr'] - (int) $r['pr_mati'],
            'lk_mati'       => (int) $r['lk_mati'],
            'pr_mati'       => (int) $r['pr_mati'],
            'jumlah'        => (int) $r['jumlah'],
        ];
    }
    return $hasil;
}

const KOLOM = [
    'kd_penyakit'   => 'Kode',
    'penyakit'      => 'Nama Penyakit',
    'diagnosa_lain' => 'Diagnosa Lain',
    'lk_hidup'      => 'Lk2(Hidup)',
    'pr_hidup'      => 'Pr(Hidup)',
    'lk_mati'       => 'Lk2(Mati)',
    'pr_mati'       => 'Pr(Mati)',
    'jumlah'        => 'Jumlah',
];

/* ------------------------------------------------------------------ */
/* Rincian Pasien (satu baris per kunjungan, diagnosa utama)           */
/* ------------------------------------------------------------------ */

const KOLOM_RINCIAN = [
    'tgl_registrasi' => 'Tanggal',
    'no_rawat'       => 'No. Rawat',
    'no_rkm_medis'   => 'No. RM',
    'nm_pasien'      => 'Nama Pasien',
    'jk'             => 'JK',
    'umur'           => 'Umur',
    'kd_penyakit'    => 'Kode Diagnosa',
    'nm_penyakit'    => 'Diagnosa',
    'diagnosa_lain'  => 'Diagnosa Lain',
    'nm_poli'        => 'Poliklinik',
    'nm_dokter'      => 'Dokter',
];

/**
 * Filter sama dengan laporan frekuensi; $kd opsional untuk membatasi satu kode penyakit.
 *
 * @return list<array<string,string>>
 */
function ambil_rincian(Filter $f, string $kd = ''): array
{
    [$fromWhere, $params] = base_from_where($f, true);
    if ($kd !== '') {
        $fromWhere .= ' AND dp.kd_penyakit = ? ';
        $params[] = $kd;
    }

    // Umur diambil dari reg_periksa (umur saat daftar), seperti di SIMRS Khanza.
    $sql = "SELECT rp.tgl_registrasi, rp.no_rawat, ps.no_rkm_medis, ps.nm_pasien, ps.jk,
                   CONCAT(rp.umurdaftar, ' ', rp.sttsumur) AS umur,
                   p.kd_penyakit, p.nm_penyakit,
                   (SELECT GROUP_CONCAT(d2.kd_penyakit ORDER BY d2.prioritas SEPARATOR ', ')
                      FROM diagnosa_pasien d2
                     WHERE d2.no_rawat = dp.no_rawat AND d2.prioritas <> '1' AND d2.status = 'Ralan') AS diagnosa_lain,
                   pl.nm_poli, d.nm_dokter
            $fromWhere
            ORDER BY rp.tgl_registrasi, rp.no_rawat";
    $st = db()->prepare($sql);
    $st->execute($params);

    $hasil = [];
    foreach ($st->fetchAll() as $r) {
        $row = [];
        foreach (array_keys(KOLOM_RINCIAN) as $k) {
            $row[$k] = (string) ($r[$k] ?? '');
        }
        $hasil[] = $row;
    }
    return $hasil;
}

/**
 * Jumlah kunjungan (pendaftaran) rawat jalan per hari pada periode terpilih.
 * Dihitung dari reg_periksa — termasuk pasien yang belum diberi diagnosa.
 * Filter poli/dokter/cara bayar/wilayah ikut diterapkan; Key Word (diagnosa) tidak.
 *
 * Lansia = umur saat daftar >= 60 tahun (Permenkes / UU 13/1998).
 *
 * @return list<array{tgl:string, jumlah:int, lansia:int, non_lansia:int}>  setiap hari dalam periode, 0 jika kosong
 */
function ambil_kunjungan_harian(Filter $f): array
{
    $sql = "SELECT rp.tgl_registrasi AS tgl, COUNT(*) AS jumlah,
                   SUM(rp.sttsumur = 'Th' AND rp.umurdaftar >= 60) AS lansia
            FROM reg_periksa rp
            INNER JOIN dokter     d  ON rp.kd_dokter    = d.kd_dokter
            INNER JOIN pasien     ps ON rp.no_rkm_medis = ps.no_rkm_medis
            INNER JOIN poliklinik pl ON rp.kd_poli      = pl.kd_poli
            INNER JOIN penjab     pj ON rp.kd_pj        = pj.kd_pj
            INNER JOIN kabupaten  kb ON ps.kd_kab       = kb.kd_kab
            INNER JOIN kecamatan  kc ON ps.kd_kec       = kc.kd_kec
            INNER JOIN kelurahan  kl ON ps.kd_kel       = kl.kd_kel
            WHERE rp.status_lanjut = 'Ralan'
              AND rp.stts <> 'Batal'
              AND rp.tgl_registrasi BETWEEN ? AND ? ";
    $params = [$f->tgl1, $f->tgl2];
    [$w, $p] = filter_where($f);
    $sql .= $w;
    array_push($params, ...$p);
    $sql .= ' GROUP BY rp.tgl_registrasi';

    $st = db()->prepare($sql);
    $st->execute($params);
    $map = array_column($st->fetchAll(), null, 'tgl');

    $hasil = [];
    $d   = new DateTimeImmutable($f->tgl1);
    $end = new DateTimeImmutable($f->tgl2);
    for ($n = 0; $d <= $end && $n < 366; $d = $d->modify('+1 day'), $n++) {
        $k = $d->format('Y-m-d');
        $jml = (int) ($map[$k]['jumlah'] ?? 0);
        $lan = (int) ($map[$k]['lansia'] ?? 0);
        $hasil[] = ['tgl' => $k, 'jumlah' => $jml, 'lansia' => $lan, 'non_lansia' => $jml - $lan];
    }
    return $hasil;
}

function tgl_indo(string $ymd): string
{
    $d = DateTimeImmutable::createFromFormat('!Y-m-d', $ymd);
    return $d ? $d->format('d-m-Y') : $ymd;
}
