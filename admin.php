<?php
// Administracija: prijava lozinkom, potvrda uplate, otkazivanje, ručni unos.
declare(strict_types=1);
require __DIR__ . '/lib/app.php';

header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: DENY');
header('Referrer-Policy: same-origin');

$https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
session_name('cicak_admin');
session_set_cookie_params(['lifetime' => 0, 'path' => '/', 'httponly' => true, 'samesite' => 'Strict', 'secure' => $https]);
session_start();

$r = (string) ($_GET['r'] ?? '');
$method = (string) ($_SERVER['REQUEST_METHOD'] ?? 'GET');
$password = (string) cfg('admin_password');

function view(string $file, array $vars): void
{
    $html = (string) file_get_contents(__DIR__ . '/lib/' . $file);
    foreach ($vars as $k => $v) $html = str_replace('{{' . $k . '}}', htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8'), $html);
    header('Content-Type: text/html; charset=utf-8');
    echo $html;
}

try {
    if ($password === '') {
        http_response_code(503);
        header('Content-Type: text/plain; charset=utf-8');
        exit('Administracija nije postavljena: upišite admin_password u config.php.');
    }

    // Sesija istječe nakon 8 sati mirovanja.
    if (!empty($_SESSION['admin']) && time() - (int) ($_SESSION['seen'] ?? 0) > 28800) $_SESSION = [];
    $logged = !empty($_SESSION['admin']);
    if ($logged) $_SESSION['seen'] = time();

    if ($r === 'login' && $method === 'POST') {
        if (!rate_ok('login', 5, 900, false)) {
            http_response_code(429);
            view('login.view.html', ['ERROR' => 'Previše neuspjelih pokušaja. Pokušajte ponovno za 15 minuta.']);
            exit;
        }
        if (hash_equals($password, (string) ($_POST['password'] ?? ''))) {
            session_regenerate_id(true);
            $_SESSION = ['admin' => true, 'seen' => time(), 'csrf' => bin2hex(random_bytes(16))];
            header('Location: admin.php', true, 303);
            exit;
        }
        q('INSERT INTO hits(kind, ip, ts) VALUES(?,?,?)', ['login', client_ip(), time()]);
        http_response_code(401);
        view('login.view.html', ['ERROR' => 'Lozinka nije ispravna.']);
        exit;
    }

    if (!$logged) {
        if ($r !== '') {
            json_out(['error' => 'Prijava je istekla. Osvježite stranicu i prijavite se ponovno.'], 401);
            exit;
        }
        view('login.view.html', ['ERROR' => '']);
        exit;
    }

    $csrf = (string) $_SESSION['csrf'];

    if ($r === '') {
        view('admin.view.html', ['CSRF' => $csrf]);
        exit;
    }

    if ($r === 'list' && $method === 'GET') {
        $mail = cfg('mail');
        $failed = q('SELECT COUNT(*) AS n, MAX(last_error) AS e FROM mail_queue WHERE sent_at IS NULL AND attempts > 0')->fetch();
        json_out([
            'bookingEnabled' => booking_enabled(),
            'smtp' => in_array((string) $mail['mode'], ['smtp', 'mail'], true),
            'hostEmail' => trim((string) cfg('host_email')) !== '',
            'mailFailed' => (int) $failed['n'],
            'mailError' => (string) ($failed['e'] ?? ''),
            'reservations' => array_map('admin_view', q('SELECT * FROM reservations ORDER BY arrival, id')->fetchAll()),
        ]);
        exit;
    }

    // Sve što mijenja podatke traži POST i token sesije.
    $token = (string) ($_SERVER['HTTP_X_CSRF'] ?? ($_POST['csrf'] ?? ''));
    if ($method !== 'POST' || !hash_equals($csrf, $token)) {
        json_out(['error' => 'Zahtjev nije prihvaćen. Osvježite stranicu.'], 403);
        exit;
    }

    if ($r === 'logout') {
        $_SESSION = [];
        session_destroy();
        header('Location: admin.php', true, 303);
        exit;
    }

    $id = (int) ($_GET['id'] ?? 0);
    if ($r === 'confirm') $out = confirm_booking($id);
    elseif ($r === 'cancel') $out = cancel_booking($id);
    elseif ($r === 'manual') $out = manual_booking(json_in());
    else $out = fail('Nepoznat zahtjev.', 404);

    if (isset($out['error'])) {
        json_out(['error' => $out['error']], $out['status']);
        exit;
    }
    json_out(admin_view($out['ok']));
    finish_response();
    try {
        flush_mail();
    } catch (Throwable $e) {
        error_log('Apartman mail: ' . $e->getMessage());
    }
} catch (Throwable $e) {
    error_log('Apartman admin: ' . $e->getMessage());
    json_out(['error' => 'Greška na poslužitelju.'], 500);
}
