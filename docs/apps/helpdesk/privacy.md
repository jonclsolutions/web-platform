<!--
  @file privacy.md
  @path docs/apps/helpdesk/privacy.md
  @project JS web-platform
  @author JS
  @created 2026
  @description Proposal of the text about the Helpdesk for the privacy policy (Czech and English) and
    what a lawyer should check (in Czech). A proposal - the published policy is edited by hand.
  @dependencies docs/security.md, HelpdeskRetentionSource
-->

# Helpdesk a ochrana osobních údajů

Text je už součástí připravených zásad jonclsolutions.com ([content.md](../web/content.md)).

**Návrh, ne právní rada.** Před zveřejněním ho má zkontrolovat právník. Text se vkládá ručně:
Core → Právní dokumenty → Zásady ochrany osobních údajů → nová verze.

## Návrh textu – česky

> **Hlášení chyb a dotazy (Helpdesk)**
>
> Když nám pošlete hlášení, zpracujeme vaše jméno, e-mail, text hlášení a odpovědí, přílohy a údaje, které
> vyplníte (stránka, čas, verze aplikace), a typ vašeho prohlížeče. Přijdete-li z administrace přes tlačítko
> „Nahlásit chybu“, předvyplní se jméno, e-mail, otevřená stránka a verze systému. Od vašeho zaměstnavatele
> můžeme mít předem jméno a e-mail, abyste mohli hlásit.
>
> Údaje používáme jen k vyřízení hlášení a k péči o projekt. Právním základem je náš oprávněný zájem vyřizovat
> požadavky k projektům klientů (čl. 6 odst. 1 písm. f GDPR); jste-li naším klientem vy sami, plnění smlouvy
> (čl. 6 odst. 1 písm. b GDPR). Proti zpracování z oprávněného zájmu můžete podat námitku.
>
> Hlášení mohou vidět i další lidé, kteří mají přístup k podpoře stejného projektu. Vyřešené hlášení i s přílohami
> smažeme 2 roky po vyřešení. Jméno a e-mail v seznamu lidí, kteří smějí hlásit, máme po dobu spolupráce.
>
> Stránka helpdesku používá jen nezbytnou cookie pro vstup, která platí 8 hodin.
>
> Do hlášení prosím nedávejte hesla ani osobní údaje jiných lidí. Pokud je v něm kvůli řešení chyby potřebujete
> ukázat, zpracujeme je pro správce těchto údajů (našeho klienta) podle smlouvy o zpracování osobních údajů.

## Návrh textu – anglicky

> **Problem reports and questions (Helpdesk)**
>
> When you send us a report, we process your name, e-mail, the text of the report and of the answers, attachments,
> the details you fill in (page, time, version of the application) and the type of your browser. If you come from the
> administration by the button “Report a problem”, your name, e-mail, the open page and the version of the system are
> filled in for you. We may have your name and e-mail from your employer beforehand, so that you can report.
>
> We use the data only to deal with the report and to look after the project. The legal basis is our legitimate
> interest in handling requests about the projects of our clients (Art. 6(1)(f) GDPR); if you are our client
> yourself, the performance of the contract (Art. 6(1)(b) GDPR). You may object to processing based on legitimate
> interest.
>
> Reports may also be seen by other people with access to the support of the same project. We delete a resolved report
> with its attachments 2 years after it was resolved. We keep the name and e-mail in the list of people who may
> report for as long as we work together.
>
> The page of the helpdesk uses only a necessary cookie for the entry, valid for 8 hours.
>
> Please do not put passwords or personal data of other people into a report. If you need to show them to solve a
> problem, we process them for the controller of the data (our client) under a data processing agreement.

## Co má zkontrolovat právník

- **Smlouva o zpracování osobních údajů s klientem** (čl. 28 GDPR). V příloze nebo při opravě můžeme vidět údaje
  zákazníků klienta – tam jsme zpracovatel a smlouva musí být písemná (stačí elektronicky), viz
  [pokyny EDPB 07/2020](https://uoou.gov.cz/media/zahranici/dokumenty/schvalene-pokyny/pokyny-07-2020-k-pojmum-spravce-a-zpracovatele-v-gdpr.pdf).
  Má pokrýt i helpdesk: přílohy, dobu 2 roky a smazání po skončení.
- Zda jako právní základ stačí oprávněný zájem (lidé klienta nejsou stranou smlouvy) a zda je doba 2 roky přiměřená.
- Zda zásady jinde uvádějí příjemce, kteří se týkají i helpdesku (hosting, odesílání e-mailů, ochrana formulářů před roboty).

## Co musí hlídat správce

- Dobu mazání lze změnit v Core → Uchovávání dat – text zásad musí odpovídat.
- **Nevyřešená hlášení se nemažou.** Staré otevřené hlášení je potřeba vyřešit.
- Po konci spolupráce projekt uzavřít a odebrat z něj kontakty – samy se nesmažou.
- Žádost o výmaz: hlášení se smaže v jeho detailu, kontakt v úpravě projektu.
