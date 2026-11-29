# Knowledge Base (internal manual of the administration)

The content of the manual shown at `/admin/intranet/knowledge-base`. This folder holds the
pages of the core; every application keeps the pages about itself in the same three files in
`app/Apps/<App>/Resources/knowledge-base/` (`AppManifest::knowledgeBasePath()`), merged with
these by `KnowledgeBase` - a removed application takes its pages with it. These files live
outside the public folder; only signed-in users can read them, through
`GET /api/knowledge-base` and `GET /api/knowledge-base/pages/{id}`. Each user gets only the
pages and sections their permissions allow (`App\Support\KnowledgeBase\KnowledgeBase`).

## Files

- `structure.json` holds the language-neutral part. It is the only place where access is set.
  - `id`: route slug (`/admin/intranet/knowledge-base/{id}`), kebab-case. Never change it once
    published.
  - `group`: menu group, one of `general`, `roles`, `core` or an application id (`web`, `shop`,
    `project-portal`). The heading comes from the admin i18n key
    `knowledge-base.nav_group_{group}`.
  - `order`: order in the menu. Groups are ordered by their lowest `order`.
  - `permission`: who sees the page. Normally this is the permission of the admin page it
    describes (the same value as `data.permission` in `admin-routing.module.ts`).
  - `sections`: optional map of a section `key` to a permission. Use it for sections about
    actions that need more than viewing, e.g. creating, editing or deleting.
  - `devNote`: a note for developers. It is never sent to the browser.
- `cz.json`, `en.json` and any other language file hold the texts of every page: `navLabel`,
  `header` and `sections`. A section has an optional `key`, an optional `heading` and its
  `blocks`.

## Permission values

- `null`: every signed-in user.
- `"core-administrators-view"`: users with that permission.
- `"a|b"`: users with any of the listed permissions.
- `"sysadmin"`: only the sysadmin role.

The sysadmin always sees everything. A page or section the user may not see is left out; a
hidden page answers 404, like a missing one.

## Adding a page

1. Add the page to `structure.json` (`id`, `group`, `order`, `permission`) - of the core here,
   of an application in its folder. Ids must be unique over the core and all applications.
2. Add the page with the same `id` to every language file (of the same folder).
3. To restrict a section, give it a `key` in every language file and map that key in
   `structure.json` → `sections`.
4. Use only these block types:
   - `text`, `lead`: `content`.
   - `alert`: `variant` (info, warning, success or danger) and `content`.
   - `note`: `highlight` and `content`.
   - `image`: `path` under `erp/src/assets/kb/`, `alt` and `caption`.
   - `link`: `label`, `url` and `external`.
   - `list`: `ordered` and `items`.
   - `grid`: `cards` with `title` and `text`.
   - `flow`: `steps` with `label`, `text` and `active`.
5. Run the API tests. `KnowledgeBaseTest` checks that the files fit together: every page exists
   in every language, the permission keys are known, the block types are valid and every link
   of the texts leads somewhere.

## Links in the texts

Any text of a block may hold links written as `[text](target)` (the admin draws them; the search
shows only `text`). Targets:

- `#key` - a chapter of the same page: the section with that `key` (give the section a `key` in
  every language; `chapter-NN` for a numbered chapter, `tab-<tab>` for the chapter of a tab).
- `kb:page` or `kb:page#key` - another page of the manual (and its chapter).
- `/admin/<module>/<page>` (optionally `?query`) - a page of the administration.
- `https://…`, `mailto:…`, `tel:…` - outside.

A link the reader may not open (a chapter or page hidden by the permissions, an admin page
without the permission) is shown as plain text. Text in brackets without `(target)` - e.g. the
placeholders `[Company name]` - stays text.

## Search

`GET /api/knowledge-base/search?q=&lang=` searches the pages and sections the user may see:
every word of at least 2 characters must begin a word of the section, case and diacritics do not
matter and the endings are left out (`KnowledgeBase::stem()`: "jazyků" finds "jazyky",
"zákazníci" finds "zákazník"). A page whose menu label holds the words ranks first, then its
title, then the heading of a section; at most 3 sections of one page. Each result has the page,
the section index (`kb-s-N`), a snippet and the positions of the found words. The admin search
(top bar) uses the same rules for the names and keywords of the pages.

## Chapter of a tab

An admin page with tabs passes `[helpChapter]="'tab-' + activeTab"` to its `<app-page-header>`;
the "?" button then opens the manual at the section with the key `tab-<tab>` (fragment
`kb-k-<key>`). A tab without such a section opens the top of the page.

## Help button of the admin pages

Every admin page has its own page in the manual. The route in `admin-routing.module.ts` names it
in `data.help`, e.g. `{ path: 'administrators', ..., data: { help: 'administrators', permission:
'core-administrators-view' } }`. The help button ("?") at the top right of the page then opens
`/admin/intranet/knowledge-base/administrators`. The button is `<app-page-help>`
(`erp/src/app/admin/components/page-help`) - place it at the right end of the header of a new
page. "Help" in the admin header always opens the manual home.

A new admin page therefore needs a page in the manual too (steps above, the same `permission` as
the route). Until its guide is written, the page holds a short placeholder text.
`KnowledgeBaseTest` fails when an admin page has no `help`, the manual page does not exist, or
it has other readers than the route.

A page missing in the requested language falls back to English, then Czech.
