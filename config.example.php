<?php
// Postavke stranice. Kopirajte ovu datoteku u config.php i popunite je.
// config.php sadrži lozinke i ne ide u git repozitorij.
return [
    'name' => 'Apartman Čičak',
    'address' => 'Rogovske opatije 2, Sv. Filip i Jakov',
    'host_name' => 'Milena Baričić',
    'host_phone' => '095 554 9139',

    // Kamo stižu obavijesti o novim i isteklim rezervacijama. Više adresa odvojite zarezom.
    'host_email' => '',

    // Račun za akontaciju. Dok su ova dva polja prazna, online rezervacije su isključene.
    'recipient' => '',
    'iban' => '',

    // Lozinka za admin.php. Dok je prazna, administracija ne radi.
    'admin_password' => '',

    // Javna adresa stranice bez kose crte na kraju, npr. https://apartman-cicak.hr
    'public_url' => '',

    // Tajni ključ za pokretanje cron.php preko adrese (cron.php?key=...). Prazno = samo naredbeni redak.
    'cron_key' => '',

    // Mjesec => cijena noćenja u eurima. Mjeseci bez cijene nisu u ponudi.
    'prices' => [6 => 80, 7 => 115, 8 => 115, 9 => 80],
    'max_guests' => 4,
    'min_lead_days' => 2,          // najraniji dolazak: za koliko dana od rezervacije
    'min_nights' => 5,             // najkraći boravak (broj noćenja)
    'pay_days' => 3,               // rok za uplatu akontacije
    'arrival_reminder_days' => 3,  // podsjetnik gostu toliko dana prije dolaska

    // Slanje e-pošte. mode: 'smtp' (vanjski poslužitelj, npr. Gmail), 'mail' (pošta hostinga) ili 'log' (ne šalje, samo sprema).
    'mail' => [
        'mode' => 'log',
        'host' => '',
        'port' => 587,
        'user' => '',
        'password' => '',
        'from' => '',
        // Skrivena kopija svake poslane poruke (npr. za arhivu). Više adresa odvojite zarezom.
        'bcc' => '',
    ],
];
