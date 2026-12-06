<?php

// Fresh installation only. Existing runtime configuration is never rewritten.
$project = dirname(__DIR__);
$env = $project.DIRECTORY_SEPARATOR.'.env';
$fail = static function (string $message): never {
    fwrite(STDERR, $message.PHP_EOL);
    exit(1);
};
if (file_exists($env) || is_link($env)) {
    $fail('Instalasi sudah memiliki .env. Gunakan prosedur pembaruan, bukan setup instalasi baru.');
}
// A missing .env is not proof of a fresh installation.
$db = $project.DIRECTORY_SEPARATOR.'database'.DIRECTORY_SEPARATOR.'database.sqlite';
foreach ([$db, $db.'-wal', $db.'-shm', $project.'/bootstrap/cache/config.php'] as $protected) {
    if (is_link($protected) || (file_exists($protected) && (!is_file($protected) || filesize($protected) !== 0))) {
        $fail('Data atau konfigurasi existing ditemukan. Setup baru ditolak.');
    }
}
foreach (['APP_KEY', 'DB_URL', 'DB_DATABASE', 'PI_LOCAL_STORAGE_ROOT'] as $key) {
    $value = getenv($key);
    if ($value !== false && $value !== '') {
        $fail('Konfigurasi proses existing ditemukan. Gunakan lingkungan instalasi baru.');
    }
}
foreach (['document-evidence', 'document-evidence-backups'] as $namespace) {
    if (file_exists($project.'/storage/app/private/'.$namespace) || is_link($project.'/storage/app/private/'.$namespace)) {
        $fail('Arsip existing ditemukan. Setup baru ditolak.');
    }
}
if ($argc === 2 && $argv[1] === '--check') {
    fwrite(STDOUT, 'PI_LOCAL_FRESH_PREFLIGHT=PASS'.PHP_EOL);
    exit(0);
}

fwrite(STDOUT, "Data dan dokumen PI disimpan pada folder lokal yang Anda pilih. PI mengolah data di perangkat Anda secara default.\nAnda tetap memiliki dan bertanggung jawab atas data tersebut, termasuk akses, pencadangan, dan kewaspadaan terhadap dokumen sensitif atau tidak dikenal. Pencadangan tambahan opsional.\n");
$selected = '';
if ($argc === 2 && str_starts_with($argv[1], '--data-folder=')) {
    $selected = substr($argv[1], strlen('--data-folder='));
} elseif ($argc !== 1) {
    $fail('Gunakan --data-folder=<folder yang sudah tersedia>, atau kosong untuk folder default.');
} elseif (getenv('COMPOSER_NO_INTERACTION') !== '1' && stream_isatty(STDIN)) {
    fwrite(STDOUT, 'Folder data lokal (Enter = lokasi default PI): ');
    $answer = fgets(STDIN);
    if ($answer === false) {
        $fail('Pemilihan folder dibatalkan. Konfigurasi tidak diubah.');
    }
    $selected = rtrim($answer, "\r\n");
}

$setting = '';
if ($selected !== '') {
    $absolute = realpath($selected);
    if ($absolute === false || !is_dir($absolute) || !is_writable($absolute)) {
        $fail('Pilih folder lokal yang tersedia dan dapat ditulis. Konfigurasi tidak diubah.');
    }
    if (DIRECTORY_SEPARATOR === '\\') {
        $absolute = str_replace('\\', '/', $absolute);
        if (!preg_match('~^[A-Za-z]:/~D', $absolute)) {
            $fail('Pilih folder pada drive lokal, bukan lokasi jaringan.');
        }
    }
    $normalize = static function (string $path): string {
        $path = rtrim(str_replace('\\', '/', $path), '/');
        return DIRECTORY_SEPARATOR === '\\' ? strtolower($path) : $path;
    };
    $inside = static fn(string $a, string $b): bool =>
        $normalize($a) === $normalize($b) || str_starts_with($normalize($a), $normalize($b).'/');
    foreach ([$project.'/public', $project.'/storage/app/public'] as $public) {
        $public = realpath($public) ?: $public;
        if ($inside($absolute, $public) || $inside($public, $absolute)) {
            $fail('Pilih folder data terpisah dari direktori web public dan induknya.');
        }
    }
    foreach (['document-evidence', 'document-evidence-backups'] as $namespace) {
        if (file_exists($absolute.DIRECTORY_SEPARATOR.$namespace) || is_link($absolute.DIRECTORY_SEPARATOR.$namespace)) {
            $fail('Folder memuat arsip PI existing. Gunakan prosedur migrasi, bukan instalasi baru.');
        }
    }
    if (preg_match('/[\x00-\x1f"$\\\\]/', $absolute)) {
        $fail('Nama folder mengandung karakter yang tidak dapat ditulis aman ke konfigurasi.');
    }
    $setting = 'PI_LOCAL_STORAGE_ROOT="'.$absolute.'"'.PHP_EOL;
}

// Known, tracked local-only defaults; no dependency on ignored .env.example.
// Archive ceilings are ordinary adjustable application limits, not OS quotas.
$content = <<<'ENV'
APP_NAME="Planning Intelligence"
APP_ENV=production
APP_KEY=
APP_DEBUG=false
APP_URL=http://127.0.0.1:8820
APP_LOCALE=id
APP_FALLBACK_LOCALE=en
DB_CONNECTION=sqlite
FILESYSTEM_DISK=local
SESSION_DRIVER=database
CACHE_STORE=file
QUEUE_CONNECTION=database
PI_DOCUMENT_EVIDENCE_ENABLED=true
PI_DOCUMENT_EVIDENCE_ARCHIVE_QUOTA_BYTES=42949672960
PI_DOCUMENT_EVIDENCE_BACKUP_QUOTA_BYTES=42949672960
PI_DOCUMENT_EVIDENCE_WARNING_PERCENT=80
PI_DOCUMENT_EVIDENCE_QUALIFICATION_SCHEDULED=false
PI_DOCUMENT_EVIDENCE_SCAN_RENEWAL_ENABLED=false
PI_DOCUMENT_EVIDENCE_RETENTION_AUTO_ADMIT=false
PI_DOCUMENT_EVIDENCE_SPARSE_SCHEDULED=false
PI_DOCUMENT_EVIDENCE_NATIVE_WINDOW_SCHEDULED=false
PI_R89_CLOUD_ENABLED=false
ENV;
$content = rtrim($content, "\r\n").PHP_EOL.$setting;
$handle = @fopen($env, 'x');
if ($handle === false) {
    $fail('Konfigurasi sudah ada atau tidak dapat dibuat. Tidak ada penimpaan.');
}
$written = fwrite($handle, $content);
$flushed = fflush($handle);
fclose($handle);
if ($written !== strlen($content) || !$flushed) {
    @unlink($env);
    $fail('Konfigurasi instalasi gagal ditulis.');
}
fwrite(STDOUT, 'PI_LOCAL_STORAGE_SETUP=READY_FOR_FRESH_INSTALL'.PHP_EOL);
