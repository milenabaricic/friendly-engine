using System.Globalization;
using System.Net;
using System.Net.Mail;
using System.Security.Cryptography;
using System.Text;
using System.Threading.Channels;
using Microsoft.Data.Sqlite;
using Microsoft.Extensions.Options;

namespace Rezervacije;

// ---------- Postavke (appsettings.json, odjeljak "Apartman") ----------

public class SmtpOptions
{
    public string Host { get; set; } = "";
    public int Port { get; set; } = 587;
    public string User { get; set; } = "";
    public string Password { get; set; } = "";
    public string From { get; set; } = "";
    public bool UseSsl { get; set; } = true;
}

public class AppOptions
{
    public string Name { get; set; } = "Apartman";
    public string Address { get; set; } = "";
    public string HostName { get; set; } = "";
    public string HostPhone { get; set; } = "";
    public string HostEmail { get; set; } = "";
    public string Recipient { get; set; } = "";
    public string Iban { get; set; } = "";
    public string AdminUser { get; set; } = "admin";
    public string AdminPassword { get; set; } = "";
    public string PublicUrl { get; set; } = "";
    public string DatabasePath { get; set; } = "Data/rezervacije.db";
    /// <summary>Mjesec (1-12) -> cijena noćenja u eurima. Mjeseci bez cijene nisu u ponudi.</summary>
    public Dictionary<string, int> Prices { get; set; } = new();
    public int MaxGuests { get; set; } = 4;
    public int MinLeadDays { get; set; } = 2;
    public int PayDays { get; set; } = 3;
    public int ArrivalReminderDays { get; set; } = 3;
    public int ReminderIntervalSeconds { get; set; } = 600;
    public SmtpOptions Smtp { get; set; } = new();

    public bool BookingEnabled => Iban.Trim().Length > 0 && Recipient.Trim().Length > 0;
}

// ---------- Podaci ----------

public record Reservation(
    long Id, string Code, DateOnly Arrival, DateOnly Departure, int Nights, int Total, int Deposit,
    string Name, string Email, string Phone, int Guests, string Note, string Status, string Source,
    DateTime CreatedAt, DateTime? PayBy, DateTime? ConfirmedAt, bool PayReminderSent, bool ArrivalReminderSent);

public record BookingRequest(string? Arrival, string? Departure, string? Name, string? Email, string? Phone, int Guests, string? Note, string? Website);
public record ManualRequest(string? Arrival, string? Departure, string? Name, string? Phone, string? Note);
public record Mail(string To, string Subject, string Body);
public record Outcome(Reservation? Reservation, string? Error = null, int Status = 200);

public static class Status
{
    public const string Pending = "pending", Confirmed = "confirmed", Cancelled = "cancelled", Expired = "expired";
}

public class Clock
{
    static readonly TimeZoneInfo Tz = TimeZoneInfo.FindSystemTimeZoneById("Europe/Zagreb");
    public DateTime UtcNow => DateTime.UtcNow;
    public DateOnly Today => DateOnly.FromDateTime(Local(UtcNow));
    public static DateTime Local(DateTime utc) => TimeZoneInfo.ConvertTimeFromUtc(DateTime.SpecifyKind(utc, DateTimeKind.Utc), Tz);
    public static DateTime ToUtc(DateTime local) => TimeZoneInfo.ConvertTimeToUtc(DateTime.SpecifyKind(local, DateTimeKind.Unspecified), Tz);
}

public class Db
{
    readonly string _cs;

    public Db(IOptions<AppOptions> o, IHostEnvironment env)
    {
        var path = Path.IsPathRooted(o.Value.DatabasePath) ? o.Value.DatabasePath : Path.Combine(env.ContentRootPath, o.Value.DatabasePath);
        Directory.CreateDirectory(Path.GetDirectoryName(path)!);
        _cs = new SqliteConnectionStringBuilder { DataSource = path }.ToString();
        using var c = Open();
        Cmd(c, "PRAGMA journal_mode=WAL").ExecuteNonQuery();
        Cmd(c, """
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
              created_at TEXT NOT NULL,
              pay_by TEXT,
              confirmed_at TEXT,
              pay_reminder_sent INTEGER NOT NULL DEFAULT 0,
              arrival_reminder_sent INTEGER NOT NULL DEFAULT 0
            );
            CREATE INDEX IF NOT EXISTS ix_res_dates ON reservations(status, arrival, departure);
            """).ExecuteNonQuery();
    }

    public SqliteConnection Open()
    {
        var c = new SqliteConnection(_cs);
        c.Open();
        return c;
    }

    public static SqliteCommand Cmd(SqliteConnection c, string sql, SqliteTransaction? tx = null, params (string, object?)[] p)
    {
        var cmd = c.CreateCommand();
        cmd.CommandText = sql;
        cmd.Transaction = tx;
        foreach (var (name, value) in p) cmd.Parameters.AddWithValue(name, value ?? DBNull.Value);
        return cmd;
    }

    public List<Reservation> List(string where = "", params (string, object?)[] p)
    {
        using var c = Open();
        using var r = Cmd(c, "SELECT * FROM reservations " + where, null, p).ExecuteReader();
        var list = new List<Reservation>();
        while (r.Read()) list.Add(Read(r));
        return list;
    }

    public Reservation? ById(long id) => List("WHERE id=$id", ("$id", id)).FirstOrDefault();
    public Reservation? ByCode(string code) => List("WHERE code=$c", ("$c", code)).FirstOrDefault();

    public int Exec(string sql, params (string, object?)[] p)
    {
        using var c = Open();
        return Cmd(c, sql, null, p).ExecuteNonQuery();
    }

    static Reservation Read(SqliteDataReader r)
    {
        string S(string n) => r.GetString(r.GetOrdinal(n));
        int I(string n) => r.GetInt32(r.GetOrdinal(n));
        DateTime? T(string n) => r.IsDBNull(r.GetOrdinal(n)) ? null : Time(S(n));
        return new Reservation(r.GetInt64(r.GetOrdinal("id")), S("code"), Date(S("arrival")), Date(S("departure")),
            I("nights"), I("total"), I("deposit"), S("name"), S("email"), S("phone"), I("guests"), S("note"),
            S("status"), S("source"), Time(S("created_at")), T("pay_by"), T("confirmed_at"),
            I("pay_reminder_sent") != 0, I("arrival_reminder_sent") != 0);
    }

    public static string Iso(DateOnly d) => d.ToString("yyyy-MM-dd", CultureInfo.InvariantCulture);
    public static string Iso(DateTime utc) => utc.ToString("o", CultureInfo.InvariantCulture);
    public static DateOnly Date(string s) => DateOnly.ParseExact(s, "yyyy-MM-dd", CultureInfo.InvariantCulture);
    static DateTime Time(string s) => DateTime.Parse(s, CultureInfo.InvariantCulture, DateTimeStyles.RoundtripKind);
}

// ---------- E-pošta ----------

/// <summary>Šalje poruke u pozadini. Bez SMTP postavki poruke sprema u Data/outbox da se ništa ne izgubi.</summary>
public class Mailer(IOptions<AppOptions> options, IHostEnvironment env, ILogger<Mailer> log) : BackgroundService
{
    readonly Channel<Mail> _queue = Channel.CreateUnbounded<Mail>();
    readonly AppOptions _o = options.Value;

    public void Send(string to, string subject, string body)
    {
        // Više adresa odvaja se zarezom ili točka-zarezom (npr. HostEmail za dvije osobe).
        foreach (var one in (to ?? "").Split([',', ';'], StringSplitOptions.RemoveEmptyEntries | StringSplitOptions.TrimEntries))
            _queue.Writer.TryWrite(new Mail(one, subject, body));
    }

    protected override async Task ExecuteAsync(CancellationToken ct)
    {
        await foreach (var m in _queue.Reader.ReadAllAsync(ct))
        {
            try
            {
                if (_o.Smtp.Host.Trim().Length == 0)
                {
                    Save(m, "nije-poslano");
                    log.LogWarning("SMTP nije postavljen. Poruka za {To} spremljena je u Data/outbox: {Subject}", m.To, m.Subject);
                    continue;
                }
                var from = _o.Smtp.From.Trim().Length > 0 ? _o.Smtp.From : _o.HostEmail;
                using var client = new SmtpClient(_o.Smtp.Host, _o.Smtp.Port) { EnableSsl = _o.Smtp.UseSsl };
                if (_o.Smtp.User.Length > 0) client.Credentials = new NetworkCredential(_o.Smtp.User, _o.Smtp.Password);
                using var msg = new MailMessage(new MailAddress(from, _o.Name, Encoding.UTF8), new MailAddress(m.To))
                {
                    Subject = m.Subject, Body = m.Body, SubjectEncoding = Encoding.UTF8, BodyEncoding = Encoding.UTF8
                };
                await client.SendMailAsync(msg, ct);
                log.LogInformation("Poslano {To}: {Subject}", m.To, m.Subject);
            }
            catch (OperationCanceledException) { throw; }
            catch (Exception e)
            {
                log.LogError(e, "Slanje poruke za {To} nije uspjelo: {Subject}", m.To, m.Subject);
                Save(m, "neuspjelo");
            }
        }
    }

    void Save(Mail m, string tag)
    {
        var dir = Path.Combine(env.ContentRootPath, "Data", "outbox");
        Directory.CreateDirectory(dir);
        var name = $"{DateTime.UtcNow:yyyyMMdd-HHmmss-fff}-{tag}-{Guid.NewGuid():N}".Substring(0, 44) + ".txt";
        File.WriteAllText(Path.Combine(dir, name), $"Za: {m.To}\nPredmet: {m.Subject}\n\n{m.Body}\n", Encoding.UTF8);
    }
}

// ---------- Rezervacije ----------

public class Booking(Db db, Clock clock, Mailer mail, IOptions<AppOptions> options, ILogger<Booking> log)
{
    readonly AppOptions _o = options.Value;
    static readonly CultureInfo Hr = CultureInfo.GetCultureInfo("hr-HR");
    const string Active = "status IN ('pending','confirmed')";

    public int? Price(DateOnly d) => _o.Prices.TryGetValue(d.Month.ToString(CultureInfo.InvariantCulture), out var p) ? p : null;

    /// <summary>Sezona koja se nudi: tekuća godina dok traje, inače sljedeća.</summary>
    public int SeasonYear(DateOnly today)
    {
        var last = _o.Prices.Keys.Select(int.Parse).DefaultIfEmpty(12).Max();
        return today > new DateOnly(today.Year, last, DateTime.DaysInMonth(today.Year, last)) ? today.Year + 1 : today.Year;
    }

    public object Availability()
    {
        var today = clock.Today;
        var year = SeasonYear(today);
        var booked = new SortedSet<string>();
        foreach (var r in db.List($"WHERE {Active} AND departure > $t", ("$t", Db.Iso(today))))
            for (var d = r.Arrival; d < r.Departure; d = d.AddDays(1)) booked.Add(Db.Iso(d));
        return new
        {
            name = _o.Name,
            year,
            today = Db.Iso(today),
            firstArrival = Db.Iso(today.AddDays(_o.MinLeadDays)),
            months = _o.Prices.Select(p => new { month = int.Parse(p.Key), price = p.Value }).OrderBy(m => m.month),
            booked,
            maxGuests = _o.MaxGuests,
            payDays = _o.PayDays,
            bookingEnabled = _o.BookingEnabled
        };
    }

    public Outcome Create(BookingRequest q, string baseUrl)
    {
        if (!_o.BookingEnabled) return Fail("Online rezervacije trenutno nisu dostupne. Nazovite domaćicu.", 503);
        if (!string.IsNullOrEmpty(q.Website)) return Fail("Rezervacija nije zaprimljena.");
        if (!TryDates(q.Arrival, q.Departure, out var arr, out var dep)) return Fail("Odaberite dan dolaska i dan odlaska.");

        var today = clock.Today;
        if (arr < today.AddDays(_o.MinLeadDays)) return Fail($"Dolazak je moguć najranije {Day(today.AddDays(_o.MinLeadDays))}");
        var nights = dep.DayNumber - arr.DayNumber;
        if (nights > 60) return Fail("Najdulji boravak je 60 noćenja.");
        int total = 0, year = SeasonYear(today);
        for (var d = arr; d < dep; d = d.AddDays(1))
        {
            var p = Price(d);
            if (p is null || d.Year != year) return Fail("Odabrani termin je izvan sezone za koju primamo rezervacije.");
            total += p.Value;
        }

        var name = (q.Name ?? "").Trim();
        var email = (q.Email ?? "").Trim();
        var phone = (q.Phone ?? "").Trim();
        var note = (q.Note ?? "").Trim();
        if (name.Length is < 3 or > 100 || name.Any(char.IsControl)) return Fail("Upišite ime i prezime.");
        if (email.Length > 150 || email.Any(ch => char.IsControl(ch) || char.IsWhiteSpace(ch)) || !MailAddress.TryCreate(email, out var parsed) || parsed.Address != email || !parsed.Host.Contains('.'))
            return Fail("Upišite ispravnu e-mail adresu.");
        if (phone.Length is < 6 or > 30 || phone.Any(ch => !(char.IsDigit(ch) || " +-/()".Contains(ch)))) return Fail("Upišite broj mobitela.");
        if (q.Guests < 1 || q.Guests > _o.MaxGuests) return Fail($"Apartman prima najviše {_o.MaxGuests} osobe.");
        if (note.Length > 1000) return Fail("Napomena je preduga.");

        var now = clock.UtcNow;
        // Rok uplate: PayDays dana, ali najkasnije dan prije dolaska u podne.
        var latest = Clock.ToUtc(arr.AddDays(-1).ToDateTime(new TimeOnly(12, 0)));
        var payBy = now.AddDays(_o.PayDays) < latest ? now.AddDays(_o.PayDays) : latest;
        var deposit = Price(arr)!.Value; // akontacija = cijena jednog (prvog) noćenja

        var r = Insert(arr, dep, nights, total, deposit, name, email, phone, q.Guests, note, Status.Pending, "web", now, payBy);
        if (r is null) return Fail("Netko je upravo rezervirao dio tog termina. Odaberite druge datume.", 409);

        var link = $"{baseUrl}/status.html?kod={r.Code}";
        mail.Send(r.Email, $"{_o.Name}: rezervacija {r.Code} čeka uplatu akontacije", Texts.Received(_o, r, link));
        mail.Send(_o.HostEmail, $"Nova rezervacija {r.Code}: {Day(r.Arrival)} – {Day(r.Departure)}", Texts.HostNew(_o, r, baseUrl));
        log.LogInformation("Nova rezervacija {Code} {Arrival}–{Departure}", r.Code, r.Arrival, r.Departure);
        return new Outcome(r);
    }

    /// <summary>Ručni unos iz administracije (telefon, drugi portali, vlastita blokada). Odmah je potvrđen i ne šalje poruke.</summary>
    public Outcome Manual(ManualRequest q)
    {
        if (!TryDates(q.Arrival, q.Departure, out var arr, out var dep)) return Fail("Upišite dolazak i odlazak (odlazak nakon dolaska).");
        var name = (q.Name ?? "").Trim();
        if (name.Length == 0) name = "Ručni unos";
        if (name.Length > 100 || (q.Phone ?? "").Length > 30 || (q.Note ?? "").Length > 1000) return Fail("Tekst je predug.");
        var nights = dep.DayNumber - arr.DayNumber;
        var total = 0;
        for (var d = arr; d < dep; d = d.AddDays(1)) total += Price(d) ?? 0;
        var r = Insert(arr, dep, nights, total, 0, name, "", (q.Phone ?? "").Trim(), 0, (q.Note ?? "").Trim(), Status.Confirmed, "manual", clock.UtcNow, null);
        return r is null ? Fail("Termin se preklapa s postojećom rezervacijom.", 409) : new Outcome(r);
    }

    public Outcome Confirm(long id)
    {
        var n = db.Exec("UPDATE reservations SET status='confirmed', confirmed_at=$now WHERE id=$id AND status='pending'",
            ("$now", Db.Iso(clock.UtcNow)), ("$id", id));
        var r = db.ById(id);
        if (r is null) return Fail("Rezervacija ne postoji.", 404);
        if (n == 0) return Fail("Rezervacija više ne čeka uplatu.", 409);
        mail.Send(r.Email, $"{_o.Name}: rezervacija {r.Code} je potvrđena", Texts.Confirmed(_o, r));
        return new Outcome(r);
    }

    public Outcome Cancel(long id)
    {
        var n = db.Exec($"UPDATE reservations SET status='cancelled' WHERE id=$id AND {Active}", ("$id", id));
        var r = db.ById(id);
        if (r is null) return Fail("Rezervacija ne postoji.", 404);
        if (n == 0) return Fail("Rezervacija je već zatvorena.", 409);
        mail.Send(r.Email, $"{_o.Name}: rezervacija {r.Code} je otkazana", Texts.Cancelled(_o, r));
        return new Outcome(r);
    }

    /// <summary>Periodična obrada: istek neplaćenih rezervacija i podsjetnici.</summary>
    public void Tick()
    {
        var now = clock.UtcNow;
        var today = clock.Today;
        var baseUrl = _o.PublicUrl.TrimEnd('/');
        foreach (var r in db.List($"WHERE {Active}"))
        {
            var link = baseUrl.Length > 0 ? $"{baseUrl}/status.html?kod={r.Code}" : "";
            if (r.Status == Status.Pending && r.PayBy is { } payBy)
            {
                if (payBy <= now)
                {
                    if (db.Exec("UPDATE reservations SET status='expired' WHERE id=$id AND status='pending'", ("$id", r.Id)) == 1)
                    {
                        mail.Send(r.Email, $"{_o.Name}: rezervacija {r.Code} je istekla", Texts.Expired(_o, r));
                        mail.Send(_o.HostEmail, $"Istekla rezervacija {r.Code}: termin je ponovno slobodan", Texts.HostExpired(_o, r));
                        log.LogInformation("Rezervacija {Code} je istekla", r.Code);
                    }
                }
                else if (!r.PayReminderSent && payBy - now <= TimeSpan.FromHours(24) && now - r.CreatedAt >= TimeSpan.FromHours(12))
                {
                    if (db.Exec("UPDATE reservations SET pay_reminder_sent=1 WHERE id=$id AND pay_reminder_sent=0", ("$id", r.Id)) == 1)
                        mail.Send(r.Email, $"{_o.Name}: podsjetnik na uplatu akontacije ({r.Code})", Texts.PayReminder(_o, r, link));
                }
            }
            else if (r.Status == Status.Confirmed && r.Source == "web" && !r.ArrivalReminderSent
                     && r.Arrival >= today && r.Arrival.DayNumber - today.DayNumber <= _o.ArrivalReminderDays)
            {
                if (db.Exec("UPDATE reservations SET arrival_reminder_sent=1 WHERE id=$id AND arrival_reminder_sent=0", ("$id", r.Id)) == 1)
                    mail.Send(r.Email, $"{_o.Name}: vidimo se {Day(r.Arrival)}", Texts.ArrivalReminder(_o, r));
            }
        }
    }

    public object PublicView(Reservation r) => new
    {
        code = r.Code,
        status = r.Status,
        arrival = Db.Iso(r.Arrival),
        departure = Db.Iso(r.Departure),
        nights = r.Nights,
        total = r.Total,
        deposit = r.Deposit,
        payBy = r.PayBy is { } p ? When(p) : null,
        recipient = r.Status == Status.Pending ? _o.Recipient : null,
        iban = r.Status == Status.Pending ? _o.Iban : null,
        description = r.Status == Status.Pending ? Texts.PaymentNote(r) : null
    };

    public object AdminView(Reservation r) => new
    {
        id = r.Id, code = r.Code, status = r.Status, source = r.Source,
        arrival = Db.Iso(r.Arrival), departure = Db.Iso(r.Departure), nights = r.Nights, total = r.Total, deposit = r.Deposit,
        name = r.Name, email = r.Email, phone = r.Phone, guests = r.Guests, note = r.Note,
        created = When(r.CreatedAt), payBy = r.PayBy is { } p ? When(p) : null
    };

    Reservation? Insert(DateOnly arr, DateOnly dep, int nights, int total, int deposit, string name, string email, string phone,
        int guests, string note, string status, string source, DateTime now, DateTime? payBy)
    {
        using var c = db.Open();
        using var tx = c.BeginTransaction(deferred: false); // zaključava upis: provjera i unos su jedna cjelina
        var clash = (long)Db.Cmd(c, $"SELECT COUNT(*) FROM reservations WHERE {Active} AND arrival < $dep AND departure > $arr", tx,
            ("$arr", Db.Iso(arr)), ("$dep", Db.Iso(dep))).ExecuteScalar()!;
        if (clash > 0) return null;
        var code = NewCode();
        Db.Cmd(c, """
            INSERT INTO reservations(code, arrival, departure, nights, total, deposit, name, email, phone, guests, note, status, source, created_at, pay_by, confirmed_at)
            VALUES($code,$arr,$dep,$n,$total,$dep0,$name,$email,$phone,$guests,$note,$status,$source,$now,$payBy,$conf)
            """, tx,
            ("$code", code), ("$arr", Db.Iso(arr)), ("$dep", Db.Iso(dep)), ("$n", nights), ("$total", total), ("$dep0", deposit),
            ("$name", name), ("$email", email), ("$phone", phone), ("$guests", guests), ("$note", note), ("$status", status),
            ("$source", source), ("$now", Db.Iso(now)), ("$payBy", payBy is { } p ? Db.Iso(p) : null),
            ("$conf", status == Status.Confirmed ? Db.Iso(now) : null)).ExecuteNonQuery();
        tx.Commit();
        return db.ByCode(code);
    }

    static bool TryDates(string? a, string? b, out DateOnly arr, out DateOnly dep)
    {
        dep = default;
        return DateOnly.TryParseExact(a, "yyyy-MM-dd", CultureInfo.InvariantCulture, DateTimeStyles.None, out arr)
            && DateOnly.TryParseExact(b, "yyyy-MM-dd", CultureInfo.InvariantCulture, DateTimeStyles.None, out dep)
            && dep > arr;
    }

    static string NewCode()
    {
        const string abc = "ABCDEFGHJKLMNPQRSTUVWXYZ23456789";
        return string.Create(8, 0, (span, _) => { for (var i = 0; i < span.Length; i++) span[i] = abc[RandomNumberGenerator.GetInt32(abc.Length)]; });
    }

    static Outcome Fail(string error, int status = 400) => new(null, error, status);
    public static string Day(DateOnly d) => d.ToString("d. M. yyyy.", Hr);
    public static string When(DateTime utc) => Clock.Local(utc).ToString("d. M. yyyy. 'u' HH:mm", Hr);
}

/// <summary>Tekstovi e-poruka.</summary>
public static class Texts
{
    public static string PaymentNote(Reservation r) => $"Akontacija {r.Code}";

    static string Stay(Reservation r) =>
        $"Dolazak:   {Booking.Day(r.Arrival)}\nOdlazak:   {Booking.Day(r.Departure)}\nNoćenja:   {r.Nights}\nUkupno:    {r.Total} €";

    static string Payment(AppOptions o, Reservation r) =>
        $"Iznos:          {r.Deposit} €\nPrimatelj:      {o.Recipient}\nIBAN:           {o.Iban}\nOpis plaćanja:  {PaymentNote(r)}\nRok uplate:     {Booking.When(r.PayBy!.Value)}";

    static string Sign(AppOptions o) => $"Srdačan pozdrav,\n{o.HostName}\n{o.Name}\n{o.Address}\nTel. {o.HostPhone}";

    static string StatusLine(string link) => link.Length > 0 ? $"\nStatus rezervacije možete provjeriti ovdje:\n{link}\n" : "";

    public static string Received(AppOptions o, Reservation r, string link) =>
        $"Poštovani {r.Name},\n\nzaprimili smo vašu rezervaciju {r.Code} i termin čuvamo za vas.\n\n{Stay(r)}\n\n" +
        $"Rezervacija postaje potvrđena kad uplatite akontaciju u iznosu jednog noćenja:\n\n{Payment(o, r)}\n\n" +
        $"Ako uplata ne stigne do roka, rezervacija istječe i termin se oslobađa. Ostatak od {r.Total - r.Deposit} € plaća se pri dolasku.\n" +
        $"{StatusLine(link)}\n{Sign(o)}\n";

    public static string PayReminder(AppOptions o, Reservation r, string link) =>
        $"Poštovani {r.Name},\n\npodsjećamo vas da rezervacija {r.Code} još čeka uplatu akontacije.\n\n{Stay(r)}\n\n{Payment(o, r)}\n\n" +
        $"Nakon isteka roka termin se automatski oslobađa. Ako ste uplatu već poslali, ovu poruku možete zanemariti.\n{StatusLine(link)}\n{Sign(o)}\n";

    public static string Confirmed(AppOptions o, Reservation r) =>
        $"Poštovani {r.Name},\n\nvaša uplata je stigla i rezervacija {r.Code} je potvrđena.\n\n{Stay(r)}\nUplaćeno:  {r.Deposit} €\nOstatak:   {r.Total - r.Deposit} € (plaća se pri dolasku)\n\n" +
        $"Adresa: {o.Address}\nPrije dolaska javit ćemo vam se s podsjetnikom. Za sva pitanja nazovite {o.HostPhone}.\n\n{Sign(o)}\n";

    public static string ArrivalReminder(AppOptions o, Reservation r) =>
        $"Poštovani {r.Name},\n\nveselimo se vašem dolasku {Booking.Day(r.Arrival)}\n\n{Stay(r)}\nOstatak za platiti pri dolasku: {r.Total - r.Deposit} €\n\n" +
        $"Adresa: {o.Address}\nMolimo javite okvirno vrijeme dolaska na {o.HostPhone}.\n\n{Sign(o)}\n";

    public static string Expired(AppOptions o, Reservation r) =>
        $"Poštovani {r.Name},\n\nakontacija za rezervaciju {r.Code} ({Booking.Day(r.Arrival)} – {Booking.Day(r.Departure)}) nije stigla do roka, pa je rezervacija istekla i termin je ponovno slobodan.\n\n" +
        $"Ako ste uplatu ipak poslali ili i dalje želite termin, javite se na {o.HostPhone}.\n\n{Sign(o)}\n";

    public static string Cancelled(AppOptions o, Reservation r) =>
        $"Poštovani {r.Name},\n\nrezervacija {r.Code} ({Booking.Day(r.Arrival)} – {Booking.Day(r.Departure)}) je otkazana.\n\nZa sva pitanja javite se na {o.HostPhone}.\n\n{Sign(o)}\n";

    public static string HostNew(AppOptions o, Reservation r, string baseUrl) =>
        $"Nova rezervacija {r.Code} čeka uplatu akontacije.\n\n{Stay(r)}\nAkontacija: {r.Deposit} € (rok {Booking.When(r.PayBy!.Value)})\n\n" +
        $"Gost:     {r.Name}\nE-mail:   {r.Email}\nMobitel:  {r.Phone}\nOsoba:    {r.Guests}\nNapomena: {(r.Note.Length > 0 ? r.Note : "-")}\n\n" +
        $"Kad uplata stigne, potvrdite rezervaciju u administraciji:\n{baseUrl}/admin\n";

    public static string HostExpired(AppOptions o, Reservation r) =>
        $"Rezervacija {r.Code} ({r.Name}, {Booking.Day(r.Arrival)} – {Booking.Day(r.Departure)}) je istekla jer akontacija nije potvrđena do roka. Termin je ponovno slobodan.\n\nGost: {r.Email}, {r.Phone}\n";
}

public class ReminderService(Booking booking, IOptions<AppOptions> options, ILogger<ReminderService> log) : BackgroundService
{
    protected override async Task ExecuteAsync(CancellationToken ct)
    {
        var every = TimeSpan.FromSeconds(Math.Max(5, options.Value.ReminderIntervalSeconds));
        while (!ct.IsCancellationRequested)
        {
            try { booking.Tick(); }
            catch (Exception e) { log.LogError(e, "Obrada podsjetnika nije uspjela"); }
            await Task.Delay(every, ct);
        }
    }
}

public static class Auth
{
    public static bool IsAdmin(HttpContext http, AppOptions o)
    {
        var h = http.Request.Headers.Authorization.ToString();
        if (!h.StartsWith("Basic ", StringComparison.OrdinalIgnoreCase)) return false;
        try
        {
            var raw = Encoding.UTF8.GetString(Convert.FromBase64String(h[6..].Trim()));
            var i = raw.IndexOf(':');
            return i > 0 && Same(raw[..i], o.AdminUser) & Same(raw[(i + 1)..], o.AdminPassword);
        }
        catch (FormatException) { return false; }
    }

    static bool Same(string a, string b) =>
        CryptographicOperations.FixedTimeEquals(SHA256.HashData(Encoding.UTF8.GetBytes(a)), SHA256.HashData(Encoding.UTF8.GetBytes(b)));
}
