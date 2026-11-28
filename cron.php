<?php
// Podsjetnici, istek neplaćenih rezervacija i ponovno slanje neuspjelih poruka.
// Pokreće ga cron zadatak hostinga (svakih 15 minuta) ili poziv cron.php?key=... s ključem iz config.php.
declare(strict_types=1);
require __DIR__ . '/lib/app.php';

if (PHP_SAPI !== 'cli') {
    $key = (string) cfg('cron_key');
    if ($key === '' || !hash_equals($key, (string) ($_GET['key'] ?? ''))) {
        http_response_code(403);
        exit('Zabranjeno');
    }
    header('Content-Type: text/plain; charset=utf-8');
    header('Cache-Control: no-store');
}

try {
    tick();
    flush_mail(30);
    echo "OK\n";
} catch (Throwable $e) {
    error_log('Apartman cron: ' . $e->getMessage());
    if (PHP_SAPI !== 'cli') http_response_code(500);
    echo "Greska\n";
}
