<?php
// Jezgra: postavke, baza, rezervacije, e-pošta i podsjetnici.
declare(strict_types=1);

date_default_timezone_set('Europe/Zagreb');
const ST_PENDING = 'pending';
const ST_CONFIRMED = 'confirmed';
const ST_CANCELLED = 'cancelled';
const ST_EXPIRED = 'expired';
const ACTIVE_SQL = "status IN ('pending','confirmed')";

// ---------- Postavke ----------

function cfg(?string $key = null)
{
    static $c = null;
    if ($c === null) {
        $defaults = [
            'name' => 'Apartman',
            'address' => '',
            'host_name' => '',
            'host_phone' => '',
            'host_email' => '',
            'recipient' => '',
            'iban' => '',
            'admin_password' => '',
            'public_url' => '',
            'data_dir' => '',
            'cron_key' => '',
            'prices' => [6 => 80, 7 => 115, 8 => 115, 9 => 80],
            'max_guests' => 4,
            'min_lead_days' => 2,
            'min_nights' => 5,
            'pay_days' => 3,
            'arrival_reminder_days' => 3,
            'mail' => ['mode' => 'log', 'host' => '', 'port' => 587, 'user' => '', 'password' => '', 'from' => '', 'bcc' => ''],
        ];
        // APARTMAN_CONFIG omogućuje probu s drugom datotekom postavki.
        $file = getenv('APARTMAN_CONFIG') ?: dirname(__DIR__) . '/config.php';
        $user = is_file($file) ? (require $file) : [];
        if (!is_array($user)) $user = [];
        $c = array_merge($defaults, $user);
        $c['mail'] = array_merge($defaults['mail'], isset($user['mail']) && is_array($user['mail']) ? $user['mail'] : []);
    }
    return $key === null ? $c : ($c[$key] ?? null);
}

function booking_enabled(): bool
{
    return trim((string) cfg('iban')) !== '' && trim((string) cfg('recipient')) !== '';
}

function base_url(): string
{
    $u = rtrim((string) cfg('public_url'), '/');
    if ($u !== '') return $u;
    $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
    $host = preg_replace('/[^A-Za-z0-9.\-:\[\]]/', '', (string) ($_SERVER['HTTP_HOST'] ?? 'localhost'));
    $dir = rtrim(str_replace('\\', '/', dirname((string) ($_SERVER['SCRIPT_NAME'] ?? '/'))), '/');
    return ($https ? 'https' : 'http') . '://' . $host . $dir;
}

// ---------- Baza (SQLite, izvan javne mape) ----------

function data_dir(): string
{
    static $dir = null;
    if ($dir !== null) return $dir;
    $site = dirname(__DIR__);
    $wanted = trim((string) cfg('data_dir'));
    // Zadano: mapa pokraj javne mape stranice, do koje preglednik ne može doći.
    $candidates = $wanted !== '' ? [$wanted] : [dirname($site) . '/apartman-cicak-podaci', $site . '/privatno'];
    foreach ($candidates as $d) {
        if (!is_dir($d)) @mkdir($d, 0700, true);
        if (is_dir($d) && is_writable($d)) {
            // Dodatna zaštita ako mapa ipak završi unutar javne mape.
            if (!is_file($d . '/.htaccess')) @file_put_contents($d . '/.htaccess', "Require all denied\nDeny from all\n");
            return $dir = $d;
        }
    }
    throw new RuntimeException('Mapa za podatke nije dostupna za pisanje.');
}

function db(): PDO
{
    static $pdo = null;
    if ($pdo !== null) return $pdo;
    $pdo = new PDO('sqlite:' . data_dir() . '/rezervacije.sqlite');
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
    $pdo->exec('PRAGMA busy_timeout = 5000');
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS reservations(
          id INTEGER PRIMARY KEY AUTOINCREMENT,
          code TEXT NOT NULL UNIQUE,
          arrival TEXT NOT NULL,
          departure TEXT NOT NULL,
          nights INTEGER NOT NULL,
          total INTEGER NOT NULL,
          deposit INTEGER NOT NULL,
          name TEXT NOT NULL,
          email TEXT NOT NULL DEFAULT '',
          phone TEXT NOT NULL DEFAULT '',
          guests INTEGER NOT NULL DEFAULT 0,
          note TEXT NOT NULL DEFAULT '',
          status TEXT NOT NULL,
          source TEXT NOT NULL DEFAULT 'web',
          created_at INTEGER NOT NULL,
          pay_by INTEGER,
          confirmed_at INTEGER,
          pay_reminder_sent INTEGER NOT NULL DEFAULT 0,
          arrival_reminder_sent INTEGER NOT NULL DEFAULT 0
        );
        CREATE INDEX IF NOT EXISTS ix_res_dates ON reservations(status, arrival, departure);
        CREATE TABLE IF NOT EXISTS mail_queue(
          id INTEGER PRIMARY KEY AUTOINCREMENT,
          to_addr TEXT NOT NULL,
          subject TEXT NOT NULL,
          body TEXT NOT NULL,
          attempts INTEGER NOT NULL DEFAULT 0,
          last_error TEXT NOT NULL DEFAULT '',
          created_at INTEGER NOT NULL,
          sent_at INTEGER
        );
        CREATE TABLE IF NOT EXISTS hits(kind TEXT NOT NULL, ip TEXT NOT NULL, ts INTEGER NOT NULL);
        CREATE INDEX IF NOT EXISTS ix_hits ON hits(kind, ip, ts);
        CREATE TABLE IF NOT EXISTS meta(k TEXT PRIMARY KEY, v TEXT NOT NULL);
    ");
    return $pdo;
}

function q(string $sql, array $p = []): PDOStatement
{
    $st = db()->prepare($sql);
    $st->execute($p);
    return $st;
}

function res_by_id(int $id): ?array
{
    $r = q('SELECT * FROM reservations WHERE id = ?', [$id])->fetch();
    return $r ?: null;
}

function res_by_code(string $code): ?array
{
    $r = q('SELECT * FROM reservations WHERE code = ?', [$code])->fetch();
    return $r ?: null;
}

// ---------- Pomoćne ----------

function today(): string
{
    return date('Y-m-d');
}

function add_days(string $ymd, int $n): string
{
    return date('Y-m-d', strtotime($ymd . ' ' . ($n >= 0 ? '+' : '') . $n . ' day'));
}

function valid_date($s): bool
{
    if (!is_string($s) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $s)) return false;
    [$y, $m, $d] = array_map('intval', explode('-', $s));
    return checkdate($m, $d, $y);
}

function day_hr(string $ymd): string
{
    return date('j. n. Y.', strtotime($ymd));
}

function when_hr(int $ts): string
{
    return date('j. n. Y. \u H:i', $ts);
}

function text_len(string $s): int
{
    return function_exists('mb_strlen') ? mb_strlen($s, 'UTF-8') : strlen($s);
}

function has_control(string $s): bool
{
    return (bool) preg_match('/[\x00-\x1F\x7F]/', $s);
}

function client_ip(): string
{
    return substr((string) ($_SERVER['REMOTE_ADDR'] ?? '-'), 0, 60);
}

/** Dopušta najviše $max pokušaja po IP adresi u $window sekundi. */
function rate_ok(string $kind, int $max, int $window, bool $record = true): bool
{
    $now = time();
    q('DELETE FROM hits WHERE ts < ?', [$now - 86400]);
    $n = (int) q('SELECT COUNT(*) FROM hits WHERE kind = ? AND ip = ? AND ts > ?', [$kind, client_ip(), $now - $window])->fetchColumn();
    if ($n >= $max) return false;
    if ($record) q('INSERT INTO hits(kind, ip, ts) VALUES(?,?,?)', [$kind, client_ip(), $now]);
    return true;
}

function new_code(): string
{
    $abc = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';
    $s = '';
    for ($i = 0; $i < 8; $i++) $s .= $abc[random_int(0, strlen($abc) - 1)];
    return $s;
}

function fail(string $error, int $status = 400): array
{
    return ['error' => $error, 'status' => $status];
}

// ---------- Cijene i dostupnost ----------

function price_for(string $ymd): ?int
{
    $m = (int) substr($ymd, 5, 2);
    $p = cfg('prices');
    return isset($p[$m]) ? (int) $p[$m] : null;
}

/** Sezona koja se nudi: tekuća godina dok traje, inače sljedeća. */
function season_year(string $today): int
{
    $months = array_map('intval', array_keys(cfg('prices')));
    $last = $months ? max($months) : 12;
    $y = (int) substr($today, 0, 4);
    $end = sprintf('%04d-%02d-%02d', $y, $last, cal_days($last, $y));
    return $today > $end ? $y + 1 : $y;
}

function cal_days(int $month, int $year): int
{
    return (int) date('t', mktime(12, 0, 0, $month, 1, $year));
}

function availability(): array
{
    $today = today();
    $booked = [];
    foreach (q('SELECT arrival, departure FROM reservations WHERE ' . ACTIVE_SQL . ' AND departure > ?', [$today]) as $r) {
        for ($d = $r['arrival']; $d < $r['departure']; $d = add_days($d, 1)) $booked[$d] = true;
    }
    ksort($booked);
    $months = [];
    $prices = cfg('prices');
    ksort($prices);
    foreach ($prices as $m => $p) $months[] = ['month' => (int) $m, 'price' => (int) $p];
    return [
        'name' => cfg('name'),
        'year' => season_year($today),
        'today' => $today,
        'firstArrival' => add_days($today, (int) cfg('min_lead_days')),
        'months' => $months,
        'booked' => array_keys($booked),
        'maxGuests' => (int) cfg('max_guests'),
        'minNights' => max(1, (int) cfg('min_nights')),
        'payDays' => (int) cfg('pay_days'),
        'bookingEnabled' => booking_enabled(),
    ];
}

// ---------- Rezervacije ----------

function insert_reservation(array $v): ?array
{
    $pdo = db();
    $pdo->exec('BEGIN IMMEDIATE'); // zaključava upis: provjera i unos su jedna cjelina
    try {
        $clash = (int) q('SELECT COUNT(*) FROM reservations WHERE ' . ACTIVE_SQL . ' AND arrival < ? AND departure > ?', [$v['departure'], $v['arrival']])->fetchColumn();
        if ($clash > 0) {
            $pdo->exec('ROLLBACK');
            return null;
        }
        $code = new_code();
        q('INSERT INTO reservations(code, arrival, departure, nights, total, deposit, name, email, phone, guests, note, status, source, created_at, pay_by, confirmed_at)
           VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)', [
            $code, $v['arrival'], $v['departure'], $v['nights'], $v['total'], $v['deposit'], $v['name'], $v['email'], $v['phone'],
            $v['guests'], $v['note'], $v['status'], $v['source'], $v['now'], $v['pay_by'], $v['status'] === ST_CONFIRMED ? $v['now'] : null,
        ]);
        $pdo->exec('COMMIT');
        return res_by_code($code);
    } catch (Throwable $e) {
        $pdo->exec('ROLLBACK');
        throw $e;
    }
}

function create_booking(array $in, string $baseUrl): array
{
    if (!booking_enabled()) return fail('Online rezervacije trenutno nisu dostupne. Nazovite domaćicu.', 503);
    if (!empty($in['website'])) return fail('Rezervacija nije zaprimljena.');
    $arr = $in['arrival'] ?? null;
    $dep = $in['departure'] ?? null;
    if (!valid_date($arr) || !valid_date($dep) || $dep <= $arr) return fail('Odaberite dan dolaska i dan odlaska.');

    $today = today();
    $first = add_days($today, (int) cfg('min_lead_days'));
    if ($arr < $first) return fail('Dolazak je moguć najranije ' . day_hr($first));
    $nights = (int) round((strtotime($dep . ' 12:00') - strtotime($arr . ' 12:00')) / 86400);
    $min = max(1, (int) cfg('min_nights'));
    if ($nights < $min) return fail('Najkraći boravak je ' . $min . ' noćenja.');
    if ($nights > 60) return fail('Najdulji boravak je 60 noćenja.');
    $year = season_year($today);
    $total = 0;
    for ($d = $arr; $d < $dep; $d = add_days($d, 1)) {
        $p = price_for($d);
        if ($p === null || (int) substr($d, 0, 4) !== $year) return fail('Odabrani termin je izvan sezone za koju primamo rezervacije.');
        $total += $p;
    }

    $name = trim((string) ($in['name'] ?? ''));
    $email = trim((string) ($in['email'] ?? ''));
    $phone = trim((string) ($in['phone'] ?? ''));
    $note = trim((string) ($in['note'] ?? ''));
    $guests = (int) ($in['guests'] ?? 0);
    if (text_len($name) < 3 || text_len($name) > 100 || has_control($name)) return fail('Upišite ime i prezime.');
    if (strlen($email) > 150 || has_control($email) || !filter_var($email, FILTER_VALIDATE_EMAIL)) return fail('Upišite ispravnu e-mail adresu.');
    if (!preg_match('/^[0-9 +\-\/()]{6,30}$/', $phone)) return fail('Upišite broj mobitela.');
    if ($guests < 1 || $guests > (int) cfg('max_guests')) return fail('Apartman prima najviše ' . (int) cfg('max_guests') . ' osobe.');
    if (text_len($note) > 1000) return fail('Napomena je preduga.');
    $note = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', '', $note);

    $now = time();
    // Rok uplate: pay_days dana, ali najkasnije dan prije dolaska u podne.
    $latest = strtotime(add_days($arr, -1) . ' 12:00');
    $payBy = min($now + (int) cfg('pay_days') * 86400, $latest);

    $r = insert_reservation([
        'arrival' => $arr, 'departure' => $dep, 'nights' => $nights, 'total' => $total,
        'deposit' => price_for($arr), // akontacija = cijena jednog (prvog) noćenja
        'name' => $name, 'email' => $email, 'phone' => $phone, 'guests' => $guests, 'note' => $note,
        'status' => ST_PENDING, 'source' => 'web', 'now' => $now, 'pay_by' => $payBy,
    ]);
    if ($r === null) return fail('Netko je upravo rezervirao dio tog termina. Odaberite druge datume.', 409);

    $link = $baseUrl . '/status.html?kod=' . $r['code'];
    queue_mail($r['email'], cfg('name') . ': rezervacija ' . $r['code'] . ' čeka uplatu akontacije', text_received($r, $link));
    queue_mail((string) cfg('host_email'), 'Nova rezervacija ' . $r['code'] . ': ' . day_hr($r['arrival']) . ' – ' . day_hr($r['departure']), text_host_new($r, $baseUrl));
    return ['ok' => $r];
}

/** Ručni unos iz administracije (telefon, drugi portali). Odmah je potvrđen i ne šalje poruke. */
function manual_booking(array $in): array
{
    $arr = $in['arrival'] ?? null;
    $dep = $in['departure'] ?? null;
    if (!valid_date($arr) || !valid_date($dep) || $dep <= $arr) return fail('Upišite dolazak i odlazak (odlazak nakon dolaska).');
    $name = trim((string) ($in['name'] ?? ''));
    $phone = trim((string) ($in['phone'] ?? ''));
    if ($name === '') $name = 'Ručni unos';
    if (text_len($name) > 100 || text_len($phone) > 30 || has_control($name . $phone)) return fail('Tekst nije ispravan.');
    $nights = (int) round((strtotime($dep . ' 12:00') - strtotime($arr . ' 12:00')) / 86400);
    if ($nights > 366) return fail('Raspon je predug.');
    $total = 0;
    for ($d = $arr; $d < $dep; $d = add_days($d, 1)) $total += (int) (price_for($d) ?? 0);
    $r = insert_reservation([
        'arrival' => $arr, 'departure' => $dep, 'nights' => $nights, 'total' => $total, 'deposit' => 0,
        'name' => $name, 'email' => '', 'phone' => $phone, 'guests' => 0, 'note' => '',
        'status' => ST_CONFIRMED, 'source' => 'manual', 'now' => time(), 'pay_by' => null,
    ]);
    return $r === null ? fail('Termin se preklapa s postojećom rezervacijom.', 409) : ['ok' => $r];
}

function confirm_booking(int $id): array
{
    $n = q("UPDATE reservations SET status='confirmed', confirmed_at=? WHERE id=? AND status='pending'", [time(), $id])->rowCount();
    $r = res_by_id($id);
    if ($r === null) return fail('Rezervacija ne postoji.', 404);
    if ($n === 0) return fail('Rezervacija više ne čeka uplatu.', 409);
    queue_mail($r['email'], cfg('name') . ': rezervacija ' . $r['code'] . ' je potvrđena', text_confirmed($r));
    return ['ok' => $r];
}

function cancel_booking(int $id): array
{
    $n = q("UPDATE reservations SET status='cancelled' WHERE id=? AND " . ACTIVE_SQL, [$id])->rowCount();
    $r = res_by_id($id);
    if ($r === null) return fail('Rezervacija ne postoji.', 404);
    if ($n === 0) return fail('Rezervacija je već zatvorena.', 409);
    queue_mail($r['email'], cfg('name') . ': rezervacija ' . $r['code'] . ' je otkazana', text_cancelled($r));
    return ['ok' => $r];
}

/** Periodična obrada: istek neplaćenih rezervacija i podsjetnici. */
function tick(): void
{
    $now = time();
    $today = today();
    $base = rtrim((string) cfg('public_url'), '/');
    foreach (q('SELECT * FROM reservations WHERE ' . ACTIVE_SQL)->fetchAll() as $r) {
        $link = $base !== '' ? $base . '/status.html?kod=' . $r['code'] : '';
        $id = (int) $r['id'];
        if ($r['status'] === ST_PENDING && $r['pay_by'] !== null) {
            $payBy = (int) $r['pay_by'];
            if ($payBy <= $now) {
                if (q("UPDATE reservations SET status='expired' WHERE id=? AND status='pending'", [$id])->rowCount() === 1) {
                    queue_mail($r['email'], cfg('name') . ': rezervacija ' . $r['code'] . ' je istekla', text_expired($r));
                    queue_mail((string) cfg('host_email'), 'Istekla rezervacija ' . $r['code'] . ': termin je ponovno slobodan', text_host_expired($r));
                }
            } elseif (!(int) $r['pay_reminder_sent'] && $payBy - $now <= 86400 && $now - (int) $r['created_at'] >= 43200) {
                if (q('UPDATE reservations SET pay_reminder_sent=1 WHERE id=? AND pay_reminder_sent=0', [$id])->rowCount() === 1) {
                    queue_mail($r['email'], cfg('name') . ': podsjetnik na uplatu akontacije (' . $r['code'] . ')', text_pay_reminder($r, $link));
                }
            }
        } elseif ($r['status'] === ST_CONFIRMED && $r['source'] === 'web' && !(int) $r['arrival_reminder_sent']
            && $r['arrival'] >= $today && $r['arrival'] <= add_days($today, (int) cfg('arrival_reminder_days'))) {
            if (q('UPDATE reservations SET arrival_reminder_sent=1 WHERE id=? AND arrival_reminder_sent=0', [$id])->rowCount() === 1) {
                queue_mail($r['email'], cfg('name') . ': vidimo se ' . day_hr($r['arrival']), text_arrival_reminder($r));
            }
        }
    }
    q("INSERT INTO meta(k, v) VALUES('last_tick', ?) ON CONFLICT(k) DO UPDATE SET v = excluded.v", [(string) $now]);
}

/** Obrada bez cron zadatka: pokreće se uz posjet stranici, najviše jednom u 10 minuta. */
function maybe_tick(): void
{
    $last = (int) (q("SELECT v FROM meta WHERE k='last_tick'")->fetchColumn() ?: 0);
    if (time() - $last >= 600) {
        tick();
        flush_mail();
    }
}

function public_view(array $r): array
{
    $pending = $r['status'] === ST_PENDING;
    return [
        'code' => $r['code'], 'status' => $r['status'], 'arrival' => $r['arrival'], 'departure' => $r['departure'],
        'nights' => (int) $r['nights'], 'total' => (int) $r['total'], 'deposit' => (int) $r['deposit'],
        'payBy' => $r['pay_by'] !== null ? when_hr((int) $r['pay_by']) : null,
        'recipient' => $pending ? cfg('recipient') : null,
        'iban' => $pending ? cfg('iban') : null,
        'description' => $pending ? payment_note($r) : null,
    ];
}

function admin_view(array $r): array
{
    return [
        'id' => (int) $r['id'], 'code' => $r['code'], 'status' => $r['status'], 'source' => $r['source'],
        'arrival' => $r['arrival'], 'departure' => $r['departure'], 'nights' => (int) $r['nights'],
        'total' => (int) $r['total'], 'deposit' => (int) $r['deposit'], 'name' => $r['name'], 'email' => $r['email'],
        'phone' => $r['phone'], 'guests' => (int) $r['guests'], 'note' => $r['note'],
        'created' => when_hr((int) $r['created_at']), 'payBy' => $r['pay_by'] !== null ? when_hr((int) $r['pay_by']) : null,
    ];
}

// ---------- Tekstovi e-poruka ----------

function payment_note(array $r): string
{
    return 'Akontacija ' . $r['code'];
}

function t_stay(array $r): string
{
    return 'Dolazak:   ' . day_hr($r['arrival']) . "\nOdlazak:   " . day_hr($r['departure']) . "\nNoćenja:   " . $r['nights'] . "\nUkupno:    " . $r['total'] . ' €';
}

function t_payment(array $r): string
{
    return 'Iznos:          ' . $r['deposit'] . " €\nPrimatelj:      " . cfg('recipient') . "\nIBAN:           " . cfg('iban')
        . "\nOpis plaćanja:  " . payment_note($r) . "\nRok uplate:     " . when_hr((int) $r['pay_by']);
}

function t_sign(): string
{
    return "Srdačan pozdrav,\n" . cfg('host_name') . "\n" . cfg('name') . "\n" . cfg('address') . "\nTel. " . cfg('host_phone');
}

function t_status(string $link): string
{
    return $link !== '' ? "\nStatus rezervacije možete provjeriti ovdje:\n" . $link . "\n" : '';
}

function t_rest(array $r): int
{
    return (int) $r['total'] - (int) $r['deposit'];
}

function text_received(array $r, string $link): string
{
    return "Poštovani {$r['name']},\n\nzaprimili smo vašu rezervaciju {$r['code']} i termin čuvamo za vas.\n\n" . t_stay($r)
        . "\n\nRezervacija postaje potvrđena kad uplatite akontaciju u iznosu jednog noćenja:\n\n" . t_payment($r)
        . "\n\nAko uplata ne stigne do roka, rezervacija istječe i termin se oslobađa. Ostatak od " . t_rest($r) . " € plaća se pri dolasku.\n"
        . t_status($link) . "\n" . t_sign() . "\n";
}

function text_pay_reminder(array $r, string $link): string
{
    return "Poštovani {$r['name']},\n\npodsjećamo vas da rezervacija {$r['code']} još čeka uplatu akontacije.\n\n" . t_stay($r) . "\n\n" . t_payment($r)
        . "\n\nNakon isteka roka termin se automatski oslobađa. Ako ste uplatu već poslali, ovu poruku možete zanemariti.\n"
        . t_status($link) . "\n" . t_sign() . "\n";
}

function text_confirmed(array $r): string
{
    return "Poštovani {$r['name']},\n\nvaša uplata je stigla i rezervacija {$r['code']} je potvrđena.\n\n" . t_stay($r)
        . "\nUplaćeno:  {$r['deposit']} €\nOstatak:   " . t_rest($r) . " € (plaća se pri dolasku)\n\nAdresa: " . cfg('address')
        . "\nPrije dolaska javit ćemo vam se s podsjetnikom. Za sva pitanja nazovite " . cfg('host_phone') . ".\n\n" . t_sign() . "\n";
}

function text_arrival_reminder(array $r): string
{
    return "Poštovani {$r['name']},\n\nveselimo se vašem dolasku " . day_hr($r['arrival']) . "\n\n" . t_stay($r)
        . "\nOstatak za platiti pri dolasku: " . t_rest($r) . " €\n\nAdresa: " . cfg('address')
        . "\nMolimo javite okvirno vrijeme dolaska na " . cfg('host_phone') . ".\n\n" . t_sign() . "\n";
}

function text_expired(array $r): string
{
    return "Poštovani {$r['name']},\n\nakontacija za rezervaciju {$r['code']} (" . day_hr($r['arrival']) . ' – ' . day_hr($r['departure'])
        . ") nije stigla do roka, pa je rezervacija istekla i termin je ponovno slobodan.\n\nAko ste uplatu ipak poslali ili i dalje želite termin, javite se na "
        . cfg('host_phone') . ".\n\n" . t_sign() . "\n";
}

function text_cancelled(array $r): string
{
    return "Poštovani {$r['name']},\n\nrezervacija {$r['code']} (" . day_hr($r['arrival']) . ' – ' . day_hr($r['departure'])
        . ") je otkazana.\n\nZa sva pitanja javite se na " . cfg('host_phone') . ".\n\n" . t_sign() . "\n";
}

function text_host_new(array $r, string $baseUrl): string
{
    return "Nova rezervacija {$r['code']} čeka uplatu akontacije.\n\n" . t_stay($r) . "\nAkontacija: {$r['deposit']} € (rok " . when_hr((int) $r['pay_by']) . ")\n\n"
        . "Gost:     {$r['name']}\nE-mail:   {$r['email']}\nMobitel:  {$r['phone']}\nOsoba:    {$r['guests']}\nNapomena: " . ($r['note'] !== '' ? $r['note'] : '-')
        . "\n\nKad uplata stigne, potvrdite rezervaciju u administraciji:\n{$baseUrl}/admin.php\n";
}

function text_host_expired(array $r): string
{
    return "Rezervacija {$r['code']} ({$r['name']}, " . day_hr($r['arrival']) . ' – ' . day_hr($r['departure'])
        . ") je istekla jer akontacija nije potvrđena do roka. Termin je ponovno slobodan.\n\nGost: {$r['email']}, {$r['phone']}\n";
}

// ---------- E-pošta ----------

/** Stavlja poruku u red. Više adresa odvaja se zarezom ili točka-zarezom. */
function queue_mail(string $to, string $subject, string $body): void
{
    foreach (preg_split('/[,;]/', $to) as $one) {
        $one = trim($one);
        if ($one === '' || has_control($one) || !filter_var($one, FILTER_VALIDATE_EMAIL)) continue;
        q('INSERT INTO mail_queue(to_addr, subject, body, created_at) VALUES(?,?,?,?)', [$one, $subject, $body, time()]);
    }
}

/** Šalje poruke iz reda. Neuspjele ostaju u redu i pokušavaju se ponovno (najviše 6 puta). */
function flush_mail(int $max = 10): void
{
    $rows = q('SELECT * FROM mail_queue WHERE sent_at IS NULL AND attempts < 6 ORDER BY id LIMIT ' . (int) $max)->fetchAll();
    foreach ($rows as $m) {
        // Zauzmi poruku prije slanja, da je dva istodobna zahtjeva ne pošalju dvaput.
        if (q('UPDATE mail_queue SET attempts = attempts + 1 WHERE id = ? AND attempts = ? AND sent_at IS NULL', [$m['id'], $m['attempts']])->rowCount() !== 1) continue;
        try {
            deliver_mail($m['to_addr'], $m['subject'], $m['body']);
            q("UPDATE mail_queue SET sent_at = ?, last_error = '' WHERE id = ?", [time(), $m['id']]);
        } catch (Throwable $e) {
            q('UPDATE mail_queue SET last_error = ? WHERE id = ?', [substr($e->getMessage(), 0, 300), $m['id']]);
        }
    }
}

function mail_from(): string
{
    $m = cfg('mail');
    $from = trim((string) $m['from']);
    return $from !== '' ? $from : trim((string) $m['user']);
}

function header_word(string $s): string
{
    return '=?UTF-8?B?' . base64_encode(str_replace(["\r", "\n"], ' ', $s)) . '?=';
}

/** Adrese skrivene kopije (mail.bcc) koje dobivaju svaku poslanu poruku; bez adrese kojoj se već šalje. */
function mail_bcc(string $to): array
{
    $out = [];
    foreach (preg_split('/[,;]/', (string) (cfg('mail')['bcc'] ?? '')) as $one) {
        $one = trim($one);
        if ($one === '' || has_control($one) || !filter_var($one, FILTER_VALIDATE_EMAIL)) continue;
        if (strcasecmp($one, $to) !== 0 && !in_array($one, $out, true)) $out[] = $one;
    }
    return $out;
}

function deliver_mail(string $to, string $subject, string $body): void
{
    $m = cfg('mail');
    $mode = (string) $m['mode'];
    if ($mode === 'smtp') {
        smtp_send($m, $to, $subject, $body);
    } elseif ($mode === 'mail') {
        $from = mail_from();
        $headers = 'From: ' . header_word((string) cfg('name')) . ' <' . $from . ">\r\nMIME-Version: 1.0\r\nContent-Type: text/plain; charset=UTF-8\r\nContent-Transfer-Encoding: base64";
        $bcc = mail_bcc($to);
        if ($bcc) $headers .= "\r\nBcc: " . implode(', ', $bcc);
        if (!mail($to, header_word($subject), chunk_split(base64_encode($body)), $headers, '-f' . $from)) throw new RuntimeException('mail() nije prihvatio poruku.');
    } else {
        // 'log': ništa se ne šalje, poruka se sprema u mapu outbox (za probu).
        $dir = data_dir() . '/outbox';
        if (!is_dir($dir)) mkdir($dir, 0700, true);
        file_put_contents($dir . '/' . date('Ymd-His') . '-' . bin2hex(random_bytes(4)) . '.txt', "Za: $to\n" . (mail_bcc($to) ? 'Skrivena kopija: ' . implode(', ', mail_bcc($to)) . "\n" : '') . "Predmet: $subject\n\n$body\n");
    }
}

/** Minimalni SMTP klijent: STARTTLS (587) ili izravni TLS (465), prijava AUTH LOGIN. */
function smtp_send(array $m, string $to, string $subject, string $body): void
{
    $host = (string) $m['host'];
    $port = (int) $m['port'];
    $from = mail_from();
    if ($host === '' || $from === '') throw new RuntimeException('SMTP postavke nisu potpune.');
    $implicit = $port === 465;
    $fp = @stream_socket_client(($implicit ? 'ssl://' : 'tcp://') . $host . ':' . $port, $errno, $errstr, 15);
    if (!$fp) throw new RuntimeException('Spajanje na SMTP nije uspjelo: ' . $errstr);
    stream_set_timeout($fp, 20);
    $cmd = function (?string $line, array $ok) use ($fp): string {
        if ($line !== null) fwrite($fp, $line . "\r\n");
        $reply = '';
        while (($l = fgets($fp, 1024)) !== false) {
            $reply .= $l;
            if (strlen($l) < 4 || $l[3] === ' ') break;
        }
        if (!in_array((int) substr($reply, 0, 3), $ok, true)) throw new RuntimeException('SMTP: ' . trim(substr($reply, 0, 200)));
        return $reply;
    };
    try {
        $ehlo = 'EHLO ' . preg_replace('/[^A-Za-z0-9.\-]/', '', (string) (gethostname() ?: 'localhost'));
        $cmd(null, [220]);
        $cmd($ehlo, [250]);
        if (!$implicit) {
            $cmd('STARTTLS', [220]);
            if (!stream_socket_enable_crypto($fp, true, STREAM_CRYPTO_METHOD_TLS_CLIENT)) throw new RuntimeException('TLS nije uspostavljen.');
            $cmd($ehlo, [250]);
        }
        if ((string) $m['user'] !== '') {
            $cmd('AUTH LOGIN', [334]);
            $cmd(base64_encode((string) $m['user']), [334]);
            $cmd(base64_encode((string) $m['password']), [235]);
        }
        $cmd('MAIL FROM:<' . $from . '>', [250]);
        $cmd('RCPT TO:<' . $to . '>', [250, 251]);
        // Skrivena kopija: dodatni primatelji koji se ne navode u zaglavlju poruke.
        foreach (mail_bcc($to) as $bcc) $cmd('RCPT TO:<' . $bcc . '>', [250, 251]);
        $cmd('DATA', [354]);
        $domain = substr((string) strrchr($from, '@'), 1) ?: 'localhost';
        $data = 'Date: ' . date('r') . "\r\n"
            . 'From: ' . header_word((string) cfg('name')) . ' <' . $from . ">\r\n"
            . 'To: <' . $to . ">\r\n"
            . 'Subject: ' . header_word($subject) . "\r\n"
            . 'Message-ID: <' . bin2hex(random_bytes(12)) . '@' . $domain . ">\r\n"
            . "MIME-Version: 1.0\r\nContent-Type: text/plain; charset=UTF-8\r\nContent-Transfer-Encoding: base64\r\n\r\n"
            . chunk_split(base64_encode($body));
        $cmd($data . '.', [250]);
        try {
            $cmd('QUIT', [221]);
        } catch (Throwable $e) {
            // poruka je već predana
        }
    } finally {
        fclose($fp);
    }
}

// ---------- HTTP ----------

function json_out($data, int $status = 200): void
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    header('X-Content-Type-Options: nosniff');
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
}

function json_in(): array
{
    $raw = file_get_contents('php://input');
    if ($raw === false || strlen($raw) > 20000) return [];
    $d = json_decode($raw, true);
    return is_array($d) ? $d : [];
}

/** Završava odgovor posjetitelju pa nastavlja posao u pozadini (slanje e-pošte). */
function finish_response(): void
{
    if (function_exists('litespeed_finish_request')) litespeed_finish_request();
    elseif (function_exists('fastcgi_finish_request')) fastcgi_finish_request();
    else {
        @ob_end_flush();
        flush();
    }
}
