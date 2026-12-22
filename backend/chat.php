<?php
/**
 * karyawati.com — endpoint tanya-jawab AI.
 * Menerima POST JSON {"messages":[{"role":"user"|"assistant","content":"..."}]}
 * dan mengalirkan jawaban sebagai Server-Sent Events.
 */

declare(strict_types=1);

require __DIR__ . '/vendor/autoload.php';

use Anthropic\Beta\Messages\BetaRawContentBlockDeltaEvent;
use Anthropic\Beta\Messages\BetaRawMessageDeltaEvent;
use Anthropic\Beta\Messages\BetaTextDelta;
use Anthropic\Client;
use Anthropic\Core\Exceptions\APIConnectionException;
use Anthropic\Core\Exceptions\APIStatusException;
use Anthropic\Core\Exceptions\AuthenticationException;
use Anthropic\Core\Exceptions\BadRequestException;
use Anthropic\Core\Exceptions\OverloadedException;
use Anthropic\Core\Exceptions\RateLimitException;

// ---------- Konfigurasi ----------
// Berkas konfigurasi disimpan DI LUAR folder publik (satu tingkat di atas public_html),
// supaya kunci API tidak pernah bisa diunduh dari web.
// Dicari di beberapa lokasi yang umum di cPanel, termasuk folder rumah akun (/home/NAMAAKUN),
// baik chat.php ada di public_html/api/, di public_html/api.karyawati.com/, maupun di
// /home/NAMAAKUN/api.karyawati.com/.
$searchDirs = [];
if (!empty($_SERVER['DOCUMENT_ROOT'])) {
    $docRoot = realpath($_SERVER['DOCUMENT_ROOT']) ?: $_SERVER['DOCUMENT_ROOT'];
    $searchDirs[] = dirname($docRoot);
    $searchDirs[] = dirname($docRoot, 2);
}
$searchDirs[] = dirname(__DIR__);
$searchDirs[] = dirname(__DIR__, 2);
$searchDirs[] = dirname(__DIR__, 3);
if (function_exists('posix_getpwuid') && function_exists('posix_geteuid')) {
    $searchDirs[] = posix_getpwuid(posix_geteuid())['dir'] ?? null;
}
$searchDirs[] = $_SERVER['HOME'] ?? getenv('HOME') ?: null;
if (preg_match('#^(/home\d*/[^/]+)/#', __DIR__ . '/', $m)) {
    $searchDirs[] = $m[1];
}

$configFile = null;
foreach (array_unique(array_filter($searchDirs)) as $dir) {
    if (@is_file($dir . '/karyawati-config.php')) {
        $configFile = $dir . '/karyawati-config.php';
        break;
    }
}

$config = [];
$configProblem = null;
if ($configFile === null && !getenv('ANTHROPIC_API_KEY')) {
    $configProblem = 'berkas karyawati-config.php tidak ditemukan di folder rumah akun hosting';
} else {
    try {
        $loaded = require $configFile;
        if (is_array($loaded)) {
            $config = $loaded;
        } else {
            $configProblem = 'isi karyawati-config.php tidak valid (harus diawali "<?php" dan berisi "return [ ... ];")';
        }
    } catch (\Throwable $e) {
        $configProblem = 'karyawati-config.php berisi kesalahan penulisan: ' . $e->getMessage();
    }
}

$apiKey = trim((string)($config['api_key'] ?? getenv('ANTHROPIC_API_KEY') ?: ''));
if ($configProblem === null) {
    if ($apiKey === '') {
        $configProblem = 'kunci API di karyawati-config.php masih kosong';
    } elseif (str_starts_with($apiKey, 'ISI-')) {
        $configProblem = 'kunci API di karyawati-config.php masih berupa contoh "ISI-KUNCI-API-DI-SINI"';
    } elseif (!str_starts_with($apiKey, 'sk-ant-')) {
        $configProblem = 'kunci API di karyawati-config.php tidak dikenali (seharusnya diawali "sk-ant-")';
    }
}
$limitPerHour  = (int)($config['limit_per_ip_per_hour'] ?? 30);
$limitPerDay   = (int)($config['limit_total_per_day']   ?? 1000);
$dataDir       = $config['data_dir'] ?? ($configFile ? dirname($configFile) : sys_get_temp_dir()) . '/karyawati-data';

const MAX_MESSAGES = 30;      // riwayat percakapan yang dikirim ke AI
const MAX_CHARS    = 6000;    // panjang maksimum satu pesan

const SYSTEM_PROMPT = <<<'TXT'
Anda adalah asisten AI di situs karyawati.com, tempat siapa saja bisa bertanya apa pun kepada AI. Pengunjung utamanya karyawati dan pekerja di Indonesia, jadi Anda sangat paham soal dunia kerja: karier, wawancara kerja, CV dan surat lamaran, komunikasi di kantor, hak pekerja (kontrak, cuti, lembur, THR, BPJS), keuangan pribadi, keseimbangan kerja dan keluarga, serta keterampilan seperti Excel dan menulis surel. Anda juga tetap menjawab pertanyaan umum di luar dunia kerja.

Cara menjawab:
- Gunakan bahasa Indonesia yang baku, ramah, dan mudah dipahami. Jika pengguna menulis dalam bahasa lain, jawab dalam bahasa itu.
- Langsung ke inti. Jawaban singkat untuk pertanyaan singkat; gunakan poin atau langkah bernomor bila membantu.
- Untuk hal hukum, kesehatan, atau keuangan yang berisiko, beri informasi umum yang berguna lalu sarankan berkonsultasi dengan pihak yang berwenang (HRD, Disnaker, dokter, atau konsultan) bila perlu. Jika aturan bisa berubah, sebutkan bahwa pengguna sebaiknya memeriksa aturan terbaru.
- Jangan mengarang fakta, angka, atau nama peraturan. Jika tidak yakin, katakan terus terang.
- Jangan meminta data pribadi sensitif seperti NIK, nomor rekening, atau kata sandi.
TXT;

// ---------- Utilitas ----------
function sse(array $payload): void
{
    echo 'data: ' . json_encode($payload, JSON_UNESCAPED_UNICODE) . "\n\n";
    if (ob_get_level() > 0) {
        @ob_flush();
    }
    flush();
}

function fail(int $status, string $message): never
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['error' => $message], JSON_UNESCAPED_UNICODE);
    exit;
}

/** Penghitung sederhana berbasis berkas; mengembalikan false bila batas terlampaui. */
function hit(string $dir, string $key, int $limit, int $window): bool
{
    if ($limit <= 0) {
        return true;
    }
    if (!is_dir($dir) && !@mkdir($dir, 0700, true)) {
        return true; // jangan memblokir pengguna hanya karena folder tidak bisa dibuat
    }
    $file = $dir . '/' . hash('sha256', $key) . '.json';
    $fp = @fopen($file, 'c+');
    if (!$fp) {
        return true;
    }
    flock($fp, LOCK_EX);
    $now = time();
    $data = json_decode(stream_get_contents($fp) ?: '[]', true) ?: [];
    $data = array_values(array_filter($data, fn ($t) => $t > $now - $window));
    $ok = count($data) < $limit;
    if ($ok) {
        $data[] = $now;
    }
    ftruncate($fp, 0);
    rewind($fp);
    fwrite($fp, json_encode($data));
    flock($fp, LOCK_UN);
    fclose($fp);
    return $ok;
}

// ---------- CORS: halaman di GitHub Pages memanggil endpoint ini dari domain lain ----------
$allowedOrigins = $config['allowed_origins'] ?? [
    'https://www.karyawati.com',
    'https://karyawati.com',
    'https://qviu.github.io',
];
$origin = $_SERVER['HTTP_ORIGIN'] ?? '';
if ($origin !== '' && in_array($origin, $allowedOrigins, true)) {
    header('Access-Control-Allow-Origin: ' . $origin);
    header('Access-Control-Allow-Methods: POST, OPTIONS');
    header('Access-Control-Allow-Headers: Content-Type');
    header('Access-Control-Max-Age: 86400');
    header('Vary: Origin');
} elseif ($origin !== '') {
    fail(403, 'Asal permintaan tidak diizinkan.');
}
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'OPTIONS') {
    http_response_code(204);
    exit;
}

// ---------- Validasi permintaan ----------
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    fail(405, 'Gunakan metode POST.');
}
if ($configProblem !== null) {
    fail(500, 'Layanan AI belum dikonfigurasi: ' . $configProblem . '.');
}

$body = json_decode(file_get_contents('php://input') ?: '', true);
$input = $body['messages'] ?? null;
if (!is_array($input) || $input === []) {
    fail(400, 'Pertanyaan kosong.');
}

$messages = [];
foreach (array_slice($input, -MAX_MESSAGES) as $m) {
    $role = $m['role'] ?? '';
    $text = is_string($m['content'] ?? null) ? trim($m['content']) : '';
    if (!in_array($role, ['user', 'assistant'], true) || $text === '') {
        continue;
    }
    if (mb_strlen($text) > MAX_CHARS) {
        fail(400, 'Pesan terlalu panjang (maksimum ' . MAX_CHARS . ' karakter).');
    }
    // gabungkan peran yang berurutan sama
    $last = count($messages) - 1;
    if ($last >= 0 && $messages[$last]['role'] === $role) {
        $messages[$last]['content'] .= "\n\n" . $text;
    } else {
        $messages[] = ['role' => $role, 'content' => $text];
    }
}
while ($messages && $messages[0]['role'] !== 'user') {
    array_shift($messages);
}
if (!$messages || end($messages)['role'] !== 'user') {
    fail(400, 'Pesan terakhir harus berupa pertanyaan.');
}

$ip = $_SERVER['REMOTE_ADDR'] ?? 'unknown';
if (!hit($dataDir, 'ip:' . $ip, $limitPerHour, 3600)) {
    fail(429, 'Anda sudah bertanya cukup banyak dalam satu jam terakhir. Silakan coba lagi nanti.');
}
if (!hit($dataDir, 'global', $limitPerDay, 86400)) {
    fail(429, 'Kuota harian situs sudah habis. Silakan kembali besok.');
}

// ---------- Panggil Claude & alirkan jawaban ----------
@ini_set('zlib.output_compression', '0');
@ini_set('output_buffering', '0');
while (ob_get_level() > 0) {
    ob_end_flush();
}
set_time_limit(300);
ignore_user_abort(false);

header('Content-Type: text/event-stream; charset=utf-8');
header('Cache-Control: no-cache, no-transform');
header('X-Accel-Buffering: no');
// bantalan agar server tidak menahan potongan pertama
echo ':' . str_repeat(' ', 2048) . "\n\n";
flush();

try {
    $client = new Client(apiKey: $apiKey);

    $stream = $client->beta->messages->createStream(
        model: 'claude-opus-5-5',
        maxTokens: 8000,
        system: SYSTEM_PROMPT,
        messages: $messages,
        outputConfig: ['effort' => 'low'],
        cacheControl: ['type' => 'ephemeral'],
        // Bila model menolak karena kebijakan keamanan, server mencoba model pengganti bawaan.
        fallbacks: 'default',
        betas: ['server-side-fallback-2026-07-01'],
    );

    $stopReason = null;
    foreach ($stream as $event) {
        if ($event instanceof BetaRawContentBlockDeltaEvent && $event->delta instanceof BetaTextDelta) {
            sse(['t' => $event->delta->text]);
        } elseif ($event instanceof BetaRawMessageDeltaEvent) {
            $stopReason = $event->delta->stopReason ?? $stopReason;
        }
        if (connection_aborted()) {
            break;
        }
    }

    if ($stopReason === 'refusal') {
        sse(['note' => 'Maaf, pertanyaan ini tidak dapat dijawab.']);
    } elseif ($stopReason === 'max_tokens') {
        sse(['note' => 'Jawaban terpotong karena terlalu panjang. Ketik "lanjutkan" untuk melanjutkan.']);
    }
    sse(['done' => true]);
} catch (AuthenticationException $e) {
    error_log('karyawati: kunci API tidak valid: ' . $e->getMessage());
    sse(['error' => 'Layanan AI sedang bermasalah (konfigurasi). Silakan coba lagi nanti.']);
} catch (RateLimitException | OverloadedException $e) {
    sse(['error' => 'Layanan AI sedang sibuk. Silakan coba lagi sebentar lagi.']);
} catch (BadRequestException $e) {
    error_log('karyawati: permintaan ditolak: ' . $e->getMessage());
    sse(['error' => 'Pertanyaan tidak dapat diproses. Coba mulai percakapan baru.']);
} catch (APIStatusException $e) {
    error_log('karyawati: galat API: ' . $e->getMessage());
    sse(['error' => 'Terjadi gangguan pada layanan AI. Silakan coba lagi.']);
} catch (APIConnectionException $e) {
    error_log('karyawati: koneksi gagal: ' . $e->getMessage());
    sse(['error' => 'Tidak dapat terhubung ke layanan AI. Silakan coba lagi.']);
} catch (\Throwable $e) {
    error_log('karyawati: ' . $e->getMessage());
    sse(['error' => 'Terjadi kesalahan. Silakan coba lagi.']);
}
