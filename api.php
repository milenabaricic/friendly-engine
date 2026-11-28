<?php
// Javni API stranice: dostupnost, nova rezervacija, status rezervacije.
declare(strict_types=1);
require __DIR__ . '/lib/app.php';

try {
    $r = (string) ($_GET['r'] ?? '');
    $method = (string) ($_SERVER['REQUEST_METHOD'] ?? 'GET');

    if ($r === 'availability' && $method === 'GET') {
        json_out(availability());
        finish_response();
        try {
            maybe_tick(); // podsjetnici i istek, ako cron zadatak nije postavljen
        } catch (Throwable $e) {
            error_log('Apartman tick: ' . $e->getMessage());
        }
        exit;
    }

    if ($r === 'reserve' && $method === 'POST') {
        if (!rate_ok('book', 8, 3600)) {
            json_out(['error' => 'Previše pokušaja. Pokušajte ponovno kasnije ili nazovite domaćicu.'], 429);
            exit;
        }
        $out = create_booking(json_in(), base_url());
        if (isset($out['error'])) {
            json_out(['error' => $out['error']], $out['status']);
            exit;
        }
        json_out(public_view($out['ok']));
        finish_response();
        try {
            flush_mail();
        } catch (Throwable $e) {
            error_log('Apartman mail: ' . $e->getMessage());
        }
        exit;
    }

    if ($r === 'status' && $method === 'GET') {
        if (!rate_ok('status', 60, 60)) {
            json_out(['error' => 'Previše zahtjeva. Pokušajte ponovno za minutu.'], 429);
            exit;
        }
        $code = strtoupper(trim((string) ($_GET['kod'] ?? '')));
        $res = preg_match('/^[A-Z0-9]{8}$/', $code) ? res_by_code($code) : null;
        if ($res === null) json_out(['error' => 'Rezervacija s tim kodom ne postoji.'], 404);
        else json_out(public_view($res));
        exit;
    }

    json_out(['error' => 'Nepoznat zahtjev.'], 404);
} catch (Throwable $e) {
    error_log('Apartman API: ' . $e->getMessage());
    json_out(['error' => 'Greška na poslužitelju. Pokušajte ponovno ili nazovite domaćicu.'], 500);
}
