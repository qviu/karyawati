<?php
// Salin menjadi karyawati-config.php dan SIMPAN DI LUAR folder publik
// (contoh: /home/NAMAAKUN/karyawati-config.php). Jangan pernah membagikan isinya.
return [
    // Kunci API dari https://platform.claude.com (menu API Keys)
    'api_key' => 'ISI-KUNCI-API-DI-SINI',

    // Batas pemakaian untuk menjaga biaya
    'limit_per_ip_per_hour' => 30,   // pertanyaan per pengunjung per jam
    'limit_total_per_day'   => 1000, // pertanyaan seluruh situs per hari

    // Domain yang boleh memanggil chat.php (halaman GitHub Pages)
    'allowed_origins' => ['https://www.karyawati.com', 'https://karyawati.com', 'https://qviu.github.io'],
];
