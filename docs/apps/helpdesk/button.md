<!--
  @file button.md
  @path docs/apps/helpdesk/button.md
  @project JS web-platform
  @author JS
  @created 2026
  @description How the button "Nahlásit chybu" is connected (in Czech): in our administration, and in
    the own system of a client (the signed request with an example).
  @dependencies api/app/Support/Support/SupportLink.php, HelpdeskButtonController
-->

# Tlačítko „Nahlásit chybu“

## Klient s naší administrací

1. Helpdesk → Projekty → projekt klienta → **Vytvořit klíč** (ukáže se jednou).
2. V administraci klienta: Core → **Hlášení chyb** → vložit klíč → **Uložit a vyzkoušet**.
3. Kdo smí hlásit, dostane oprávnění `core-support-use` (sysadmin ho má vždy). Uvidí i ostatní hlášení projektu.

Změna klíče nepotřebuje novou verzi ani restart. Dokud se nový klíč neuloží, tlačítko otevře helpdesk
bez vyplněného projektu. Klíč je v databázi klienta šifrovaný (`APP_KEY`).

Žádný skript klíč nezadá: u nového klienta je to **ruční krok po prvním vydání** (postup nového klienta:
[deploy_workflow.md, kapitola 13](../../deploy/deploy_workflow.md#13-nový-klient-kopie-platformy)). Bez klíče se tlačítko nezobrazí.

## Zkouška na vlastním počítači

Výchozí adresy podpory (`api/config/support.php`) míří na jonclsolutions.com, místní klíč by tam neplatil.
V repozitáři centrály zapíše `init-workspace.sh` do nového `api/.env` místní adresy sám. Do existujícího je doplňte
a restartujte `./dev.sh`:

```bash
SUPPORT_PAGE_URL=https://localhost:4200/helpdesk
SUPPORT_LINK_URL=http://localhost:8000/api/helpdesk/button
PHP_CLI_SERVER_WORKERS=4
```

Poslední řádek v šabloně už je – s jedním procesem by API nemohlo volat samo sebe. Port 8000 je port uvnitř kontejneru API – nemění se, ani když má `dev/.env` jiný `API_PORT`. Na server tyto řádky
nepatří.

## Klient s vlastním systémem

Kdo přijde přes tlačítko, vidí všechna hlášení projektu – klient má tlačítko ukázat jen lidem, kteří je vidět smějí.

Bez programování stačí odkaz na `https://jonclsolutions.com/helpdesk` a kód podpory. Tlačítko
s vyplněným projektem přidá jeho programátor: **server** (nikdy ne prohlížeč ani mobilní nebo
desktopová aplikace – klíč by šel přečíst) pošle podepsaný požadavek a otevře adresu z odpovědi.

`POST https://jonclsolutions.com/api/helpdesk/button`, tělo JSON:

| Pole | Povinné | Co to je |
|---|---|---|
| `email`, `name` | ano | kdo hlásí |
| `page` | ne | stránka, na které byl |
| `version` | ne | verze systému |
| `lang` | ne | `cz` (výchozí) nebo `en` |

Klíč má tvar `<id>_<tajná část>`: `id` jde do hlavičky, tajná část jen podepisuje.

| Hlavička | Hodnota |
|---|---|
| `X-Support-Id` | `hdp_…` (část klíče před druhým podtržítkem) |
| `X-Support-Timestamp` | čas v sekundách (Unix), rozdíl nejvýš 5 minut |
| `X-Support-Nonce` | 32 náhodných hex znaků, pokaždé jiné |
| `X-Support-Signature` | `sha256=` + HMAC-SHA256 tajnou částí nad `<čas>\n<nonce>\n<přesné tělo>` |

```php
[$prefix, $id, $secret] = explode('_', $key); // $key z bezpečného úložiště serveru
$body = json_encode(['email' => $user->email, 'name' => $user->name, 'page' => $page]);
$time = (string) time();
$nonce = bin2hex(random_bytes(16));
$headers = [
    'Content-Type: application/json',
    "X-Support-Id: {$prefix}_{$id}",
    "X-Support-Timestamp: {$time}",
    "X-Support-Nonce: {$nonce}",
    'X-Support-Signature: sha256=' . hash_hmac('sha256', "{$time}\n{$nonce}\n{$body}", $secret),
];
```

Odpověď `{"data": {"url": "…"}}` – adresa platí 5 minut a jde otevřít jednou. Při jakékoli jiné
odpovědi otevřete `https://jonclsolutions.com/helpdesk`. `401` = klíč neplatí nebo nesedí podpis, `422` =
chybné údaje, `429` = víc než 30 požadavků za minutu.
