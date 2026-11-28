using System.Threading.RateLimiting;
using Microsoft.AspNetCore.HttpOverrides;
using Microsoft.Extensions.Options;
using Rezervacije;

var builder = WebApplication.CreateBuilder(args);

// Stvarni podaci (IBAN, e-mail, lozinke) žive u appsettings.Local.json, koji nije u repozitoriju.
// U lokalnoj probi se ne učitava, da proba ostane na probnim podacima.
if (!builder.Environment.IsDevelopment())
{
    builder.Configuration.AddJsonFile("appsettings.Local.json", optional: true, reloadOnChange: false);
    builder.Configuration.AddEnvironmentVariables();
    builder.Configuration.AddCommandLine(args); // argumenti pri pokretanju imaju zadnju riječ
}

builder.Services.Configure<AppOptions>(builder.Configuration.GetSection("Apartman"));
builder.Services.AddSingleton<Clock>();
builder.Services.AddSingleton<Db>();
builder.Services.AddSingleton<Mailer>();
builder.Services.AddSingleton<Booking>();
builder.Services.AddHostedService(sp => sp.GetRequiredService<Mailer>());
builder.Services.AddHostedService<ReminderService>();
builder.Services.AddRateLimiter(o =>
{
    o.RejectionStatusCode = StatusCodes.Status429TooManyRequests;
    string Ip(HttpContext c) => c.Connection.RemoteIpAddress?.ToString() ?? "-";
    o.AddPolicy("booking", c => RateLimitPartition.GetFixedWindowLimiter(Ip(c),
        _ => new FixedWindowRateLimiterOptions { PermitLimit = 8, Window = TimeSpan.FromHours(1) }));
    o.AddPolicy("admin", c => RateLimitPartition.GetFixedWindowLimiter(Ip(c),
        _ => new FixedWindowRateLimiterOptions { PermitLimit = 60, Window = TimeSpan.FromMinutes(1) }));
});

var app = builder.Build();
var opt = app.Services.GetRequiredService<IOptions<AppOptions>>().Value;
app.Services.GetRequiredService<Db>(); // stvori bazu pri pokretanju

if (!opt.BookingEnabled) app.Logger.LogWarning("IBAN i primatelj nisu upisani: online rezervacije su isključene dok ih ne dodate u appsettings.json.");
if (opt.AdminPassword.Length == 0) app.Logger.LogWarning("AdminPassword nije postavljen: administracija je nedostupna.");
if (opt.Smtp.Host.Length == 0) app.Logger.LogWarning("SMTP nije postavljen: e-poruke se ne šalju, nego spremaju u Data/outbox.");

app.UseForwardedHeaders(new ForwardedHeadersOptions { ForwardedHeaders = ForwardedHeaders.XForwardedFor | ForwardedHeaders.XForwardedProto });
app.UseDefaultFiles();
app.UseStaticFiles();
app.UseRateLimiter();

IResult Error(Outcome o) => Results.Json(new { error = o.Error }, statusCode: o.Status);

// ---------- Javno ----------

app.MapGet("/api/availability", (Booking b, HttpContext http) =>
{
    http.Response.Headers.CacheControl = "no-store";
    return Results.Json(b.Availability());
});

app.MapPost("/api/reservations", (BookingRequest q, Booking b, HttpContext http) =>
{
    var baseUrl = opt.PublicUrl.Length > 0 ? opt.PublicUrl.TrimEnd('/') : $"{http.Request.Scheme}://{http.Request.Host}";
    var o = b.Create(q, baseUrl);
    return o.Reservation is { } r ? Results.Json(b.PublicView(r)) : Error(o);
}).RequireRateLimiting("booking");

app.MapGet("/api/reservations/{code}", (string code, Booking b, Db db, HttpContext http) =>
{
    http.Response.Headers.CacheControl = "no-store";
    var r = code.Length == 8 ? db.ByCode(code.ToUpperInvariant()) : null;
    return r is null ? Results.Json(new { error = "Rezervacija s tim kodom ne postoji." }, statusCode: 404) : Results.Json(b.PublicView(r));
}).RequireRateLimiting("admin");

// ---------- Administracija (HTTP Basic) ----------

var admin = app.MapGroup("").RequireRateLimiting("admin").AddEndpointFilter(async (ctx, next) =>
{
    var http = ctx.HttpContext;
    http.Response.Headers.CacheControl = "no-store";
    if (opt.AdminPassword.Length == 0)
        return Results.Text("Administracija nije postavljena: upišite AdminPassword u appsettings.json.", statusCode: 503);
    if (!Auth.IsAdmin(http, opt))
    {
        http.Response.Headers.WWWAuthenticate = "Basic realm=\"Administracija\", charset=\"UTF-8\"";
        return Results.Unauthorized();
    }
    // Vlastito zaglavlje ne može poslati tuđa stranica, pa štiti od krivotvorenih zahtjeva.
    if (!HttpMethods.IsGet(http.Request.Method) && http.Request.Headers["X-Requested-With"] != "admin")
        return Results.StatusCode(StatusCodes.Status403Forbidden);
    return await next(ctx);
});

admin.MapGet("/admin", (IHostEnvironment env) =>
    Results.File(Path.Combine(env.ContentRootPath, "Admin", "admin.html"), "text/html; charset=utf-8"));

admin.MapGet("/api/admin/reservations", (Booking b, Db db) =>
    Results.Json(new
    {
        bookingEnabled = opt.BookingEnabled,
        smtp = opt.Smtp.Host.Length > 0,
        hostEmail = opt.HostEmail.Length > 0,
        reservations = db.List("ORDER BY arrival, id").Select(b.AdminView)
    }));

admin.MapPost("/api/admin/reservations", (ManualRequest q, Booking b) =>
{
    var o = b.Manual(q);
    return o.Reservation is { } r ? Results.Json(b.AdminView(r)) : Error(o);
});

admin.MapPost("/api/admin/reservations/{id:long}/confirm", (long id, Booking b) =>
{
    var o = b.Confirm(id);
    return o.Reservation is { } r ? Results.Json(b.AdminView(r)) : Error(o);
});

admin.MapPost("/api/admin/reservations/{id:long}/cancel", (long id, Booking b) =>
{
    var o = b.Cancel(id);
    return o.Reservation is { } r ? Results.Json(b.AdminView(r)) : Error(o);
});

app.Run();
