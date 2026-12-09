# Dovolená

Jednoduchá aplikace pro plánování a schvalování dovolené. Používá PHP, SQLite, HTML, CSS a JavaScript bez frameworků a Composer závislostí.

## Požadavky a spuštění

- PHP 8.1 nebo novější s rozšířeními `PDO` a `pdo_sqlite`.
- Webový server musí mít právo vytvořit a zapisovat do adresáře `data`.

Z kořenového adresáře projektu spusťte:

```sh
php -S localhost:8000
```

Otevřete `http://localhost:8000`. Databáze `data/dovolena.sqlite` a výchozí účet administrátora se vytvoří automaticky při prvním spuštění.

**Výchozí přihlášení:** `admin` / `admin`. Po prvním přihlášení změňte heslo v části Můj profil. Další uživatele vytvoří administrátor; jejich počáteční heslo musí mít alespoň 8 znaků.

## Schvalování a oprávnění

- Zaměstnanec ukládá žádost jako koncept a odešle ji svému nadřízenému.
- Žádost schvaluje nebo zamítá přímý nadřízený žadatele. Jeho souhlas žádost rovnou uzavře jako schválenou.
- Vedoucí vidí přímé i nepřímé podřízené v hierarchii, jejich žádosti a žádosti čekající na jeho rozhodnutí.
- Administrátor vidí všechny účty a žádosti, spravuje oprávnění a hierarchii a může rozhodnout o libovolné čekající žádosti.
- Uživatelé spravují zobrazované jméno, příjmení, e-mail a své heslo v profilu.

## Provozní poznámka

Účet `admin` / `admin` je pouze výchozí přístup pro první instalaci. Aplikaci nevystavujte do veřejné sítě, dokud toto heslo nezměníte a nezajistíte HTTPS. Zálohujte soubor `data/dovolena.sqlite`.

Adresář `data` musí být pro webové klienty nepřístupný. Přiložený `data/.htaccess` jej chrání na Apache; na Nginx přidejte do konfigurace serveru `location ^~ /data/ { deny all; }`. Vestavěný PHP server používejte pouze pro lokální vývoj.