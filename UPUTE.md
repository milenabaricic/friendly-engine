# Apartman Čičak: postavljanje na web hosting (PHP)

Stranica s kalendarom, online rezervacijama, e-poštom i administracijom. Radi na običnom PHP hostingu (PHP 7.4 ili noviji, s uključenim `pdo_sqlite` i `openssl`). Bazu stvara sama.

## 1. Popunite `config.php`

U datoteci su već IBAN, primatelj, e-mail domaćice i Gmail adresa za slanje. Još treba upisati:

| Postavka | Što upisati |
| --- | --- |
| `admin_password` | Lozinka za `admin.php`. Dok je prazna, administracija ne radi. |
| `mail.password` | Gmail „lozinka aplikacije" za račun iz `mail.user`. |
| `public_url` | Adresa stranice, npr. `https://apartman-cicak.com.hr` (bez kose crte na kraju). |
| `mail.bcc` | Nije obavezno: adresa koja dobiva skrivenu kopiju svake poslane poruke. Više adresa odvojite zarezom. |
| `cron_key` | Dugačak nasumičan niz, samo ako cron pokrećete preko adrese (korak 4). |

## 2. Prenesite datoteke

Sav sadržaj ove mape prenesite u `public_html` (File Manager ili FTP), uključujući skrivene datoteke `.htaccess` i mapu `lib`. `UPUTE.md` i `config.example.php` ne morate prenositi.

Baza se sama stvara u mapi `apartman-cicak-podaci` pokraj `public_html`, do koje preglednik ne može doći. Tu mapu uključite u sigurnosne kopije i ne brišite je pri novom prijenosu.

## 3. Uključite HTTPS

Kad SSL certifikat bude aktivan (u cPanelu obično besplatan Let's Encrypt), u `.htaccess` uklonite znak `#` s tri označena retka. HTTPS je obavezan jer se preko stranice šalju lozinka administracije i podaci gostiju.

## 4. Postavite cron zadatak

Podsjetnici i istek neplaćenih rezervacija trebaju redovito pokretanje. U cPanelu otvorite **Cron Jobs** i dodajte zadatak svakih 15 minuta (`*/15 * * * *`):

```
php /home/KORISNIK/public_html/cron.php
```

`KORISNIK` zamijenite svojim korisničkim imenom na hostingu. Ako hosting dopušta samo pozive preko adrese, upišite `cron_key` u `config.php` i koristite:

```
curl -s "https://VASA-DOMENA/cron.php?key=VAS_KLJUC"
```

Bez crona stranica obradu pokreće sama kad je netko posjeti, najviše jednom u 10 minuta. To je rezerva, ne zamjena: bez posjeta nema ni podsjetnika.

## 5. Provjerite

1. Otvorite stranicu i napravite probnu rezervaciju na svoju e-mail adresu.
2. Trebaju stići poruka gostu i obavijest domaćici.
3. Na `admin.php` se prijavite, potvrdite uplatu pa otkažite probnu rezervaciju.

Ako poruke ne stižu, na `admin.php` se pri vrhu ispisuje zadnja greška slanja. Neki hostinzi blokiraju spajanje na vanjske mail poslužitelje poput Gmaila. Tada na hostingu otvorite e-mail adresu na svojoj domeni i u `config.php` postavite `'mode' => 'mail'` te tu adresu u `mail.from`.

## Kako radi

1. Gost odabere dolazak i odlazak, upiše podatke i pošalje. Termin se odmah zatvara u kalendaru.
2. Gost dobiva podatke za uplatu akontacije (cijena prvog noćenja) i rok; domaćica dobiva obavijest.
3. Dan prije isteka roka gost dobiva podsjetnik. Ako uplata nije potvrđena do roka, rezervacija istječe i termin se oslobađa.
4. Kad uplata stigne, domaćica na `admin.php` klikne **Uplata stigla, potvrdi** i gost dobiva potvrdu.
5. Nekoliko dana prije dolaska gost dobiva podsjetnik s adresom i ostatkom za platiti.

Cijene, rokovi i broj gostiju mijenjaju se u `config.php`.
