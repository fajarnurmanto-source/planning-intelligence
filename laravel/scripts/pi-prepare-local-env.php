<?php

// Fresh installation only. Existing runtime configuration is never rewritten.
$project = dirname(__DIR__);
$env = $project.DIRECTORY_SEPARATOR.'.env';
$template = $env.'.example';
$fail = static function (string $message): never {
    fwrite(STDERR, $message.PHP_EOL);
    exit(1);
};
if (file_exists($env) || is_link($env)) {
    $fail('Instalasi sudah memiliki .env. Gunakan prosedur pembaruan, bukan setup instalasi baru.');
}
if (!is_file($template) || !is_readable($template)) {
    $fail('Template .env.example instalasi tidak tersedia. Konfigurasi tidak diubah.');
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
    $public = realpath($project.DIRECTORY_SEPARATOR.'public');
    $normalize = static function (string $path): string {
        $path = rtrim(str_replace('\\', '/', $path), '/');
        return DIRECTORY_SEPARATOR === '\\' ? strtolower($path) : $path;
    };
    if ($public !== false && ($normalize($absolute) === $normalize($public)
        || str_starts_with($normalize($absolute), $normalize($public).'/'))) {
        $fail('Folder data tidak boleh berada dalam direktori web public.');
    }
    if (preg_match('/[\x00-\x1f"$\\\\]/', $absolute)) {
        $fail('Nama folder mengandung karakter yang tidak dapat ditulis aman ke konfigurasi.');
    }
    $setting = 'PI_LOCAL_STORAGE_ROOT="'.$absolute.'"'.PHP_EOL;
}

$content = file_get_contents($template);
if ($content === false) {
    $fail('Template instalasi tidak dapat dibaca.');
}
$content = preg_replace('/^[ \t]*(?:export[ \t]+)?PI_LOCAL_STORAGE_ROOT[ \t]*=[^\r\n]*(?:\r?\n|$)/m', '', $content);
if ($content === null) {
    $fail('Template instalasi tidak dapat diproses.');
}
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
