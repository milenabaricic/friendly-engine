# Apartman Čičak: stranica s rezervacijama

ASP.NET Core (.NET 9) aplikacija sa SQLite bazom. Poslužuje stranicu apartmana, kalendar iz baze, obrazac za rezervaciju, e-poruke i administraciju.

## Što treba upisati prije objave

Stvarni podaci idu u `appsettings.Local.json` (odjeljak `Apartman`), koji nije u git repozitoriju. Kopirajte `appsettings.Local.example.json` u `appsettings.Local.json` i popunite ga; njegove vrijednosti nadjačavaju `appsettings.json`.

| Postavka | Čemu služi |
| --- | --- |
| `Iban`, `Recipient` | Račun i primatelj za akontaciju. Dok su prazni, online rezervacije su isključene. |
| `HostEmail` | Adresa na koju domaćica dobiva obavijesti o novim i isteklim rezervacijama. Više adresa odvojite zarezom. |
| `AdminPassword` | Lozinka za `/admin` (korisničko ime je `AdminUser`, zadano `admin`). Dok je prazna, administracija ne radi. |
| `PublicUrl` | Javna adresa stranice, npr. `https://apartman-cicak.hr`. Koristi se za poveznice u e-porukama. |
| `Smtp` | Poslužitelj za slanje e-pošte (`Host`, `Port`, `User`, `Password`, `From`). Dok je `Host` prazan, poruke se ne šalju nego spremaju u `Data/outbox`. |

Lozinke je sigurnije zadati varijablama okruženja nego u datoteci, npr. `Apartman__AdminPassword` i `Apartman__Smtp__Password`.

Ostale postavke: `Prices` (mjesec → cijena noćenja), `PayDays` (rok uplate akontacije, zadano 3 dana), `MinLeadDays` (najraniji dolazak, zadano za 2 dana), `ArrivalReminderDays` (podsjetnik pred dolazak, zadano 3 dana), `MaxGuests`.

## Kako radi

1. Gost u kalendaru odabere dolazak i odlazak, upiše podatke i pošalje. Termin se odmah zatvara u kalendaru.
2. Gost i domaćica dobivaju e-mail. Gostu stižu podaci za uplatu akontacije (cijena prvog noćenja) i rok.
3. Dan prije isteka roka gost dobiva podsjetnik. Ako se uplata ne potvrdi do roka, rezervacija istječe i termin se sam oslobađa.
4. Kad uplata stigne, domaćica na `/admin` klikne **Uplata stigla, potvrdi**. Gost dobiva potvrdu rezervacije.
5. Nekoliko dana prije dolaska gost dobiva podsjetnik s adresom i ostatkom za platiti.

Na `/admin` se mogu i ručno dodati zauzeća (telefon, drugi portali) te otkazati rezervacije.

## Pokretanje

Lokalna proba (probni podaci iz `appsettings.Development.json`, baza `Data/proba.db`):

```bash
dotnet run --no-launch-profile -- --environment Development --urls http://localhost:5080
```

Objava na poslužitelj:

```bash
dotnet publish -c Release -o publish
```

Mapu `publish` kopirajte na poslužitelj s instaliranim ASP.NET Core 9 runtimeom i pokrenite `dotnet Rezervacije.dll` iza HTTPS reverse proxyja (nginx, Caddy, IIS). HTTPS je obavezan jer se lozinka administracije šalje pri svakom zahtjevu.

Baza je jedna datoteka, `Data/rezervacije.db`. Nju redovito kopirajte kao sigurnosnu kopiju i nemojte je prebrisati pri novoj objavi.
