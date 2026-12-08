<?php
declare(strict_types=1);

/**
 * Konfigurasi koneksi database SIMRS Khanza.
 * Sesuaikan dengan setting/database.xml pada aplikasi Java.
 */
return [
    'db' => [
        'host'    => '10.8.0.2',
        'port'    => 3306,
        'name'    => 'sik',
        'user'    => 'root',
        'pass'    => '',
        'charset' => 'utf8mb4',
    ],
    // Kunci AES yang dipakai SIMRS Khanza (fungsi/akses.java)
    'aes_user_key' => 'nur',
    'aes_pass_key' => 'windi',

    'nama_instansi' => 'RUMAH SAKIT',
    'app_title'     => 'Frekuensi Penyakit Rawat Jalan',

    // URL publik aplikasi ini (dipakai untuk link verifikasi di Telegram)
    'base_url' => 'https://rsipalangkaraya.online/frekuensipenyakitralan2',
    // Bot Telegram: buat lewat @BotFather, tambahkan bot ke grup, chat_id grup diawali "-"
    'telegram' => [
        'bot_token' => '',
        'chat_id'   => '',
    ],
    // true hanya jika aplikasi berada di belakang reverse proxy (pakai X-Forwarded-For)
    'trust_proxy'       => false,
    'trial_seconds'     => 60,   // batas waktu login untuk IP yang belum di-whitelist
    'blacklist_seconds' => 600,  // lama blacklist setelah batas waktu habis
];
