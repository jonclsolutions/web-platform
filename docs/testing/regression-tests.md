<!--
  @file regression-tests.md
  @path docs/testing/regression-tests.md
  @project JS web-platform
  @author JS
  @created 2026
  @description Manual regression tests before a release (in Czech): the checklist of scenarios,
    the security scripts that check the API answers 401 / 403, how to get the access token and
    how to run them safely.
  @dependencies tests/regression_tests/administrators/*.sh, tests/regression_tests/administrators/administrators.xlsx
-->

# Ruční regresní testy

Ruční regrese se dělá před každým vydáním (krok 1 v [deploy/deploy_workflow.md](../deploy/deploy_workflow.md#11-běžné-vydání)).
Doplňuje unit testy ([unit-tests.md](unit-tests.md)): ověřuje chování v prohlížeči a to, že API
odmítá i požadavky, které uživatelské rozhraní vůbec nenabídne.

Vše je v `tests/regression_tests/<oblast>/`. Teď existuje oblast `administrators` (účty
administrace).

## Checklist scénářů

`administrators.xlsx` obsahuje 149 scénářů (scénář, nastavení, poznámka, kroky, místo na
screenshoty) – oprávnění a tlačítka podle nich, validace, role, aktivace, 2FA, hesla a jejich
obnova, ochrana sysadmina, koš, export, stránkování, výjimky e-mailové politiky a záznam zamítnutých
pokusů v logu. Projdi je v prohlížeči s testovacími účty a výsledek si zapiš.

## Bezpečnostní skripty

Skripty posílají požadavky přímo na API (`curl`) a každý řádek musí skončit očekávaným kódem.

| Skript | Ověřuje | Očekává |
|---|---|---|
| `test_auth_401.sh` | `core/users` bez přihlášení, s vymyšleným tokenem a volitelně s tokenem z doby před odhlášením | 401 |
| `test_permission_403.sh` | čtení, vytvoření, úprava a smazání účtu uživatelem bez oprávnění `core-administrators-*` | 403 |
| `test_role_escalation_403.sh` | vytvoření účtu s rolí, která má víc oprávnění než volající | 403 |
| `test_account_protection_403.sh` | blokace, změna e-mailu a hesla cizího účtu uživatelem, který není sysadmin | 403, heslo se nezmění |

```bash
cd tests/regression_tests/administrators
./test_auth_401.sh                                # lokální API http://127.0.0.1:8000/api
API=https://test.example.cz/api ./test_permission_403.sh 57
```

Co přesně každý skript potřebuje (role, cílový účet, parametry), je v jeho hlavičce (`@dependencies`,
`@usage`).

**Přístupový token** testovacího uživatele: přihlas se jím v prohlížeči, otevři vývojářské nástroje
→ Network, vyber libovolný požadavek na `/api/…` a zkopíruj hodnotu hlavičky `Authorization` bez
`Bearer `. Skript se na token zeptá skrytě – nezůstane v historii shellu ani na obrazovce.

## Pravidla

- Jen lokální nebo testovací instalace a **jen testovací účty** – skripty mění skutečné účty
  (blokace, hesla). Na produkci je nepouštěj.
- Token nikam neukládej a po testu se odhlas (token tím přestane platit).
- Nová oblast = nová složka `tests/regression_tests/<oblast>/` s checklistem a skripty, které mají
  hlavičku DOCS; doplň ji do tohoto dokumentu.
