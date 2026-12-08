# doublespark/contao-atlas-bundle

A small Contao bundle that lets Doublespark Atlas publish news entries to a Contao site. Targets Contao 4.13 and 5.x. A plain
Symfony controller, no API Platform, no dependencies beyond Contao's own.

## Installing on a site

Installed like every other Doublespark bundle: through the site's own Git repository, never by changing code on the server.

1. In the site repo (locally, on the same PHP version as the site), add the VCS repository and require a tagged version:

   ```json
   "repositories": [
       { "type": "vcs", "url": "https://github.com/doublespark/contao-atlas-bundle" }
   ],
   "require": {
       "doublespark/contao-atlas-bundle": "dev-main"
   }
   ```

   then `composer update doublespark/contao-atlas-bundle` so only this package is added to `composer.lock`.
2. Add `/config/atlas_api.yaml` to the site's `.gitignore` (it holds the token hash and is written on the server, never committed).
3. Commit `composer.json`, `composer.lock` and `.gitignore`, push to GitHub.
4. On the server: `git pull`, `composer install` (never `require` or `update`), then `php vendor/bin/contao-console contao:migrate --no-interaction`
   to create `tl_atlas_news_ref` and (v0.10) `tl_atlas_redirect`.
5. Atlas writes `config/atlas_api.yaml` (the token hash) and runs its smoke test.

Like the other in-house Doublespark bundles, sites require `dev-main` and `composer.lock` pins the exact commit, so `composer install`
on a server always installs exactly what was committed. To ship a change: commit here, then in each site repo run
`composer update doublespark/contao-atlas-bundle` locally, commit the lock file and deploy as above.

## What it adds

- `POST /atlas-api/news` creates a news entry in a named archive. Fields: `archive_id`, `headline`, `teaser`, `body_html`, `alias`,
  `meta_title`, `meta_description`, `author_id`, `publish_at` (Europe/London unless it carries its own offset), `published` (bool),
  `atlas_ref` (required string), `category_ids` (optional list of whole numbers, v0.2). Returns `{id, url, author_id}` with 201, plus
  `category_ids` (read back from the database) on a site that has the categories mechanism. If an entry with that `atlas_ref` already exists it returns the
  existing `{id, url}` with 200 and creates nothing.
- `POST /atlas-api/news/{id}` (or `PUT`, same route) updates an entry this API created. Same fields, all optional; `published` sets or
  clears publication. `atlas_ref` is fixed at creation. POST is accepted because some servers' nginx refuses PUT with a 405 (Urban
  Square, 30 October 2026); Atlas sends POST.
- `category_ids` (v0.2) replaces the entry's categories on PUT (`[]` clears them; leaving it out changes nothing). It needs the news categories
  extension's data model on the site: a `tl_news_category` table and a relation table with `news_id` and `category_id` columns (normally
  `tl_news_categories`), found by looking at the schema, not assumed. If `tl_news` has a `categories` column that can hold text, the serialised id list is
  written there as well. **No mechanism, or a category id the site does not have, is a 422 naming the problem and nothing is saved; categories are never
  silently dropped.** A malformed `category_ids` is a 400. Not run against a live site (no PHP here): the extension's table names are matched by shape.
- Category column mode (30 October 2026), for a site with its own category dropdown instead of the extension (Doublespark: `tl_news.primary_category`, a whole-number
  id; the label comes from the site's own Options class). Set `category_mode: column` and `category_column: <name>` in `config/atlas_api.yaml` (Atlas writes them
  with `contao-set-token --category-mode column --category-column <name>`). Then `category_ids` must hold **exactly one** whole number (422 naming the rule otherwise, an
  empty list included); the column must exist in `tl_news` and not be one the bundle or Contao owns (422 otherwise); the value is written in the column's real type and
  the answer echoes `category_ids` as `[value]` read back from the column. The extension mechanism is not used in this mode. Without `category_mode` the behaviour is
  exactly as above. Not run against a live site (no PHP here).
- Author (v0.2): `author_id` must be a back-end user (`tl_user`), else 422. On create, a missing `author_id` falls back to
  `doublespark_contao_atlas.default_author_id` (set in the site's own `config/config.yaml`, NOT in `config/atlas_api.yaml`, which `contao-set-token` rewrites)
  if that user exists, else the column is left to its own default; an explicit 0 is never written. Core Contao's news archive has no author field of its
  own (not checked against a live site), so there is no archive level default. Atlas keeps a per-site default (Doublespark: tl_user id 2, Gary Cottam) and
  sends it as `author_id` on every post, with a per-post override. On update, `author_id` changes the author only when sent.
- Both need `Authorization: Bearer <token>`. No token or a wrong one is 401; an id this API did not create is 404.
- `config/atlas_api.yaml` holds `doublespark_contao_atlas: token_hash: '<sha256>'`. Atlas writes it on the server (outside Git, the file is gitignored) with a hash it
  computed itself, so the plain token never reaches the site.
- `php bin/console atlas:mint-token [--rotate]` generates a token, stores only its sha256 in `config/atlas_api.yaml` (mode 0600),
  and prints the token once to stdout (everything else goes to stderr). Clear the cache afterwards.
- A table, `tl_atlas_news_ref`, records the entries the API created. Run `contao:migrate` after installing to create it.

### v0.11.0 (8 December 2026) - read and replace a page's FAQs

**Not run against a live site.** Everything that needs Contao itself is the stand-in in `tests/standins.php` (models, `Versions`, the framework); the proof on a site is
Atlas's first real Publish on a dev site. Nothing here is deployed by this commit: a site gets it when its `composer.lock` is moved to this commit (see "Installing on a
site"). No `contao:migrate` is needed (no new table).

- `GET /atlas-api/pages/{id}/faqs` reads the page's FAQs, `POST` or `PUT` (same route) changes them. Bearer token as every other call. The SHAPE the site keeps its
  FAQs in is **supplied by Atlas on every call** (query parameters on the GET, `config` in the POST body), because a custom element type is the site's own and this
  bundle cannot know it. Two shapes:
  - `shape: "elements"`: one content element per FAQ, of one type, in the page's article. `element_type`, `question_field` and `answer_field` (tl_content columns,
    for example `headline` and `text`, or a site's own `faq_question` and `faq_answer`), `css_class` (a class token the FAQ elements carry; **required for `text`**,
    so ordinary text blocks are never taken for FAQs) and `article_id` (only to choose when FAQ elements sit in more than one article, else the write is a 422
    naming the articles). A new FAQ is a **copy of the last existing FAQ element** in that article with its question and answer replaced, so every other column
    the site's element has (an icon, a setting) keeps the value the site's own FAQs carry, and it is placed straight after that element. A page with no existing FAQ
    element is a 422 (`no_existing_faq`): the bundle does not guess a custom element's columns. The question is stored as Contao's `{unit, value}` headline when
    the question field is `headline` (the heading level of the element it was copied from), else as text; `&`, `<` and `>` are stored as entities and read back decoded.
    The column names must exist in `tl_content` and not be ones Contao owns (400 / problem otherwise).
  - `shape: "faq_module"`: Contao's own FAQ module, records in `tl_faq`. The module is found from the page's own articles (a `module` element whose module is type
    `faqpage` or `faqlist`; `module_id` chooses when there are several) and the category from the module's `faq_categories` (`category_id` chooses when it reads
    several, and must be one of them). **The bundle never creates a category, a module or any wiring**: a page with none answers `no_faq_module` and Atlas reports it.
    A category another module reads, or this module placed on another page, is never written to (`category_shared`, naming them): the records would change those pages
    too. A module that is not in the page's own articles (it may come from the layout) is refused. New records get the next sorting after the last in the category, a unique alias
    from the question, and the author of the last record.
- **Read answer:** `{page_id, url, shape, config, container, module, categories, faqs: [{id, article_id | category_id, position, sorting, published, live, question,
  answer, css_id, css_class | alias}], problems: [{code, message}]}`. `id` is the number a template prints as `id="faq-<id>"`. `published` is the flag (an element's
  `invisible` inverted, a record's `published`); `live` is published AND inside its start and stop times, which is what a visitor can see. `problems` is why a write would
  be refused; a read never fails for them.
- **Write:** `{config, operations: [1 to 100]}` with `create {question, answer, published}`, `publish {faq_id, published}` and `reorder {order: [faq ids]}`. There is **no
  delete**: a FAQ is retired by `publish` with `published: false`. Every operation's shape is checked first (400 `{error, index}`), then each against the page (404 not one of
  this page's FAQs, 422 a refusal above), then they are applied in order in one transaction; one that fails rolls the whole list back. `reorder` gives the listed records
  the sorting values they already hold, in the order asked: a permutation, put back by listing the earlier order (all in one article or category, else 422). Atlas's Publish
  creates the new set unpublished in one call, then switches (new on, old off) in a second call; Revert is one call (old on, new off), so a page is never empty and never shows both.
  Answer: `{page_id, results: [{op, faq_id, previous, now}], versions, cache_tags, cache_cleared, faqs}`.
- **Audit trail** as the other page writes: a Contao version (user "Atlas API") before and after each row written, in the same transaction (a failing version step is the
  500 `{step: "versions"}` and rolls everything back), and the cache tags `contao.db.tl_content.<id>`, `contao.db.tl_article.<id>`, `contao.db.tl_faq.<id>`,
  `contao.db.tl_faq_category.<id>` and `contao.db.tl_page.<id>`. The Atlas side keeps the revert record and the change log.
- **FAQPage schema.** The bundle does not read or write any. Whether a site's FAQPage JSON-LD comes from the same records is the site's own template (not in this bundle).
- `GET /atlas-api/images` answers `bundle_version` `0.11.0` and adds `pages_faq_read` and `pages_faq_write` to `capabilities`.
- **Tests.** `php tests/pages_faq_sqlite.php` (214 checks, all passed here) drives the real controller and editor against SQLite in the 5.x and 4.13 shapes for four FAQ
  shapes: text elements marked by a class, Contao's FAQ module, and two custom element types (one with an extra column of its own, one with its own question and answer
  columns; those two types and their columns are invented for the test). `tests/pages_write_sqlite.php` (156 checks) still passes; its stand-ins moved unchanged into
  `tests/standins.php`, which both now require. Inference, not checked: the entity storage of question text, `tl_module.faq_categories` as a serialised id list, the
  `module` column of a module element, and that `tl_faq` has the columns used on every Contao version.

### v0.10.0 (19 November 2026) - page address, page content, versions

**Not run against a live site.** Everything that needs Contao itself was replaced by a stand-in in the test: `PageModel`/`ContentModel` saves, Contao's
`Versions`, `Controller::loadDataContainer`, url-rewrite's columns and its router cache, and the redirect listener inside a real kernel. The proof on a
site is the Atlas smoke test against the `atlas:test-page` page. Run `contao:migrate` after installing (it creates `tl_atlas_redirect`).

- **Address.** `POST`/`PUT /atlas-api/pages/{id}` also takes `alias`, written through `PageModel::save()` like the meta fields. Refused with **422**
  `{error, field: "alias"}` and nothing saved: an empty alias, whitespace, a leading or trailing slash, `//`, `.` or `..` as a part, purely numeric, over
  255 characters, any character other than letters and digits (any script), `-`, `_`, `.` and `/`; an alias another page under the same site root has
  (found by walking `pid` up, as the address lookup does; the same alias under another root is fine); a change on a root or folder page; and, an
  addition to the brief, **a change on the home page** (alias `index`), because the 301 from `/` it would leave takes over the site's front door. An
  alias that is not a string is a 400. An alias equal to the current one changes nothing and makes no redirect.
- **Pages below.** Every page under the changed one whose alias starts with `<old alias>/` gets `<new alias>/` instead, in the same action, each checked
  for the same uniqueness first (one collision refuses the whole action), each versioned, saved through the model and given its own 301.
- **Answer:** `{id, pageTitle, description, alias, url, previous: {pageTitle, description, alias, url}, versions: [{table, id, version}], descendants:
  [{id, previous_alias, alias, previous_url, url}], redirects: [{from, to, host, status: 301, mechanism, id}], redirects_collapsed: [{id, from,
  previous_to, to, mechanism}], redirects_deactivated: [{id, from, to, mechanism}], cache_tags, cache_cleared, router_cache_cleared}`. `url` is
  `https://<root dns><path>` when the root has a dns, else the path; the path is `/` + the root's URL prefix + the alias + the root's URL suffix (the
  home page is `/` or `/<prefix>/`). `from`/`to` are paths; `host` is the root's dns or null. `GET /atlas-api/pages?url=` also answers `url`.
- **Redirects, the site's own mechanism first.** When the site has terminal42/contao-url-rewrite (found by schema: `tl_url_rewrite` with `requestPath`,
  `responseUri` and `responseCode`; doublespark.co.uk has 1.8.4) each 301 is a rule there: name `Atlas: <old path> -> <new path>`, type `basic`,
  priority 0, active, `requestHosts` the root's dns (empty list when none), `requestPath` the old path, `requestRequirements` an empty list,
  `responseCode` 301, `responseUri` the new path, `tstamp`; every column only when it exists and in its real type. **Inference, not checked:** those
  column names and meanings are from memory of the url-rewrite 1.x source, which is not on the build machine. url-rewrite turns its rules into
  Symfony routes, so afterwards the router cache is cleared: through url-rewrite's own `RewriteContainerListener::onRecordsModified()` when that is a
  service (inference: class and method name from memory), else by deleting `url_matching_routes.php`, `url_generating_routes.php` and their `.meta`
  files from the cache folder (`router_cache_cleared` true; null on a site using the bundle's own table). With opcache set never to revalidate, a
  deleted compiled file could still be served until opcache is reset (inference, not checked on a server).
- **Without url-rewrite** the bundle keeps the rule in its own `tl_atlas_redirect` (id, tstamp, host, source_path, target_path, status_code, page_id,
  created; indexed on source_path and target_path) and `RedirectListener` answers it: `kernel.request` priority 40 (above the router's 32), main request,
  GET and HEAD only, never `/atlas-api/` or `/contao`, one check that the table exists per request and one indexed lookup; a rule for the host beats
  one for any host; the query string is kept. A rule is switched off by `status_code` 0 (kept, never deleted). A page created later at an old address
  is shadowed by its rule until the rule is switched off.
- **Chains and loops, in either mechanism.** Before a rule old -> new is added, every active rule whose source is the new path is switched off
  (url-rewrite `inactive` '1', own table `status_code` 0) and reported in `redirects_deactivated`, and every other active rule whose target is the old
  path is pointed at the new path and reported in `redirects_collapsed`, so an older address answers straight to the current one and renaming back
  never leaves a loop. For url-rewrite, a target written without the leading slash or as `https://<host>/...` counts too, and rules for another host
  are left alone.
- **Content.** `GET /atlas-api/pages/{id}/content` answers `{page_id, url, articles: [{id, title, alias, inColumn, sorting, published, elements: [{id,
  article_id, type, headline: {unit, value}, text, css_id, css_class, invisible, sorting, position, writable}]}]}`: articles and elements by sorting,
  `position` 0-based within the article, `writable` true for text and headline elements. Elements with ptable `tl_article` (or an empty ptable on very
  old rows) count; elements nested in a Contao 5 element group do not, and are "not on this page" for a write.
- `POST`/`PUT /atlas-api/pages/{id}/content` with `{operations: [1 to 20]}`: `update {element_id, headline?, text?}` (text and headline elements only,
  else 422; text on a headline element is 400), `add {article_id, position, type: "text"|"headline", headline?, text?, css_id?, css_class?}` (a position
  past the end appends), `move {element_id, position, article_id?}` (any type), `remove {element_id}` (text and headline only, else 422). An element or
  article not on this page is 404. Every operation's shape is checked first (400 `{error, index}`, nothing saved), then each is checked against the page,
  then they are applied in order in one transaction; one that fails while being applied (for example an update of an element an earlier operation
  removed) rolls the whole list back. `headline` is a string (an h2) or `{unit: h1 to h6, value}`, stored as Contao's serialised pair; `css_id` and
  `css_class` are the serialised `cssID` pair; `invisible` is written in the column's type (char(1) on 4.13, boolean on 5.x). Rows are written through
  `ContentModel` (`findByPk`/set/`save`, `new ContentModel`, `delete()`); the article's elements are then renumbered 128, 256, ... (the neighbours by a
  plain sorting update, without versions). The HTML is stored as sent (no back-end input filter runs on a model save). Answer: `{page_id, results: [{op,
  element_id, previous, now}], versions, cache_tags, cache_cleared, content}`, `previous`/`now` in the read's element shape, `content` the read after the write.
- **Versions** on every write, the v0.4 meta write included: `Controller::loadDataContainer($table)` through the framework adapter, `new
  \Contao\Versions($table, $id)` (user name "Atlas API" where `setUsername` exists), `initialize()` before the change (stores the current state if the
  row has none; before a delete it keeps the removed element's history), save, then `create()`. The version number reported is MAX(version) from
  `tl_version` for that table and id, which reads the same on 4.13 and 5.x (`create()` returns nothing on 4.13, as remembered). If the version step
  throws, the whole action is rolled back and the answer is 500 `{step: "versions", version_step, table, id, message}`. **Inference, not checked:** that
  `Versions` behaves this way outside the back end, and that Contao's model and `Versions` write through the same database connection as the bundle,
  so the transaction covers them.
- **Cache.** After the commit, through `contao.cache.tag_manager` as before: `contao.db.tl_page.<id>` for the page and each renamed page; for content,
  `contao.db.tl_content.<id>` per element touched, `contao.db.tl_article.<id>` per article touched (both ends of a move) and `contao.db.tl_page.<id>`.
- **`atlas:test-page create`** makes, under the site's first root (type root, lowest sorting then id), one page: title "Atlas write test", alias
  `atlas-write-test`, regular, unpublished, hidden from navigation, `noSearch` on, robots `noindex,nofollow`, sitemap `map_never` where the column
  exists (4.13; on 5.x the column may not exist and robots keeps it out, inference), with one published article (`atlas-write-test-article`, column
  main) holding one text element (h2 "Atlas write test", "Atlas write test. Safe to remove."). It prints only the page id. If that page (that title and
  alias under the first root) exists it prints its id and creates nothing; if another page under that root has the alias it fails and says so.
  **`atlas:test-page remove`** removes that page (refused if it has child pages) with its articles and elements, its rows in `tl_atlas_redirect`, and
  url-rewrite rules named `Atlas: ...` whose paths contain `atlas-write-test` (then clears the router cache), and prints `removed <id>` or `none`. A
  test page left under another alias (a smoke test stopped half way) is not found: rename it back first. Console only, never a route.
- `GET /atlas-api/images` answers `bundle_version` `0.10.0` and adds `pages_alias_write`, `pages_redirects`, `pages_content_read`, `pages_content_write`
  and `pages_versions` to `capabilities`.
- **Tests.** `php tests/pages_write_sqlite.php` (156 checks, all passed here) drives the real controller, writers, redirect store, listener, version
  wrapper and command against SQLite in the 5.x shape (boolean flags) and the 4.13 shape (char(1) flags, `sitemap`), with both redirect mechanisms:
  the address change and its answer, 16 malformed aliases and duplicates refused with nothing changed, root/folder/home refused, descendants and their
  301s, a chain collapsed, a loop rule switched off, the url-rewrite row and router cache, the own table and the listener's 301, the version step
  failing (rolled back), content read order and every operation, 400/404/422 refusals with nothing changed, a rollback across operations, versions
  before each write, and `atlas:test-page`. With a composer vendor (`BUNDLE_TEST_VENDOR`) it uses the real DBAL and HttpFoundation; on this build
  machine there is none, so it fell back to its own in-file stand-ins (a PDO-backed Connection and minimal Request/Response, RequestEvent, Console
  and Filesystem classes), which is how it ran here. `tests/pages_sqlite.php` (v0.8, 25 checks) also passed against those stand-ins, loaded from a
  temporary vendor folder outside the repo. `tests/api_sqlite.php` and `tests/images_sqlite.php` need library checkouts under `tests/lib/` and were
  `php -l` only (`NewsWriter` now takes its numeric-column test from the shared `ColumnTypes`; behaviour unchanged).

### v0.3 (30 October 2026)

- `elements`, instead of `body_html` (sending both is a 400): a list of 1 to 50 blocks, each `{section_id, headline, html}`. Each becomes one `tl_content`
  text element, in order, with `section_id` as its CSS id (empty means none, otherwise a CSS id) and `headline` as an h2 element headline (empty means none).
  A re-send replaces the elements this API made and leaves any a person added in the back end alone. The answer carries `elements_count`, read back.
  The element ids are kept in `tl_atlas_news_ref.content_ids`, which `contao:migrate` adds; until it has run, a list is refused with a 500 naming it.
- Optional fields, each written only where the site's `tl_news` has the column, and reported as `fields_applied` / `fields_unsupported` in the answer
  (`category_ids` counts as applied whenever it is accepted):
  `featured` (bool, core `featured`), `link_text` (core `linkText`, Contao 5 only), `og_title` and `og_description` (`hofff_st_og_title` /
  `hofff_st_og_description` from hofff/contao-social-tags, which also switches the extension on for the entry and sets its type to `article` when it has none).
  Column names checked in the sources of Contao 4.13.56 and 5.7 and of hofff/contao-social-tags 2.0.4 on 30 October 2026.
- `POST /atlas-api/news/{id}/delete` with `{"atlas_ref": "<the entry's ref>"}` deletes an entry this API created, with all its content elements and category
  links. A missing or different `atlas_ref` is a 409 and nothing is deleted; an id this API did not create is a 404. POST, not DELETE, for the same servers that refuse PUT.
- `php tests/api_sqlite.php` drives the real controller and writer against SQLite in the shape of a Contao 5.7 site and a 4.13 site (29 checks). It needs
  doctrine/dbal 3, symfony/http-foundation and their small dependencies as plain checkouts under `tests/lib/` or the folder named by `BUNDLE_TEST_LIB`.
  It proves the PHP logic only, not a site: MySQL types and Contao's own rendering are proved by the Atlas Connect job's smoke test on each site.

### v0.4 (2 November 2026)

- `GET /atlas-api/pages?url=<page address or path>` returns `{id, alias, type, pageTitle, description}` for the page whose alias matches the path (an empty path
  means the home page, alias `index`). 404 when none, 409 naming the ids when several site roots share the alias.
- `POST` or `PUT /atlas-api/pages/{id}` sets `pageTitle` and/or `description` (strings, 255 characters at most) on `tl_page` through `PageModel::save()`, then
  invalidates the page's cache tag (`contao.db.tl_page.<id>`) through `contao.cache.tag_manager` when the site has it. The answer carries the new values, the
  `previous` ones and `cache_cleared` (false means no tag manager was found, so a cached copy may stay until it expires). POST because some servers refuse PUT.
- Same bearer token as the news calls. The two columns have the same names on Contao 4.13 and 5.x (checked in the sources of 4.13.56 and 5.7, 2 November 2026).
  Not run against a live site (no PHP project here); the Atlas smoke test on each site is the proof.

### v0.9.1 (9 November 2026) - resolve addresses in batches

- `POST /atlas-api/images/resolve-batch` with a JSON body `{"urls": [...]}` (1 to 200 addresses) gives the same answers, in the same order, as
  `GET /atlas-api/images/resolve`, through the same lookup. Read-only. The list answer advertises it as capability `images_resolve_batch` and reports
  `bundle_version` 0.9.1. Why: Atlas asked the GET call 20 addresses at a time, and a site with thousands of stored variant addresses was rate limited by
  Cloudflare (HTTP 429, error 1015). The GET call is unchanged for an older caller. Not run against a live site; `php -l` only (the test libraries are not in this checkout).

### v0.9 (4 November 2026) - the entry image goes in the site's own folder

- `image` gains an optional `folder`: a folder inside the upload path that the site already uses for its blog images, sent already resolved by Atlas
  (Doublespark: `files/blog-news/2026/news/banner`, from the client's "Blog image folder" setting `files/blog-news/{year}/news/banner`, the year being the post's
  publish year in Europe/London). The bundle never fills in a pattern itself.
- **The folder is checked before anything is written.** It must start with the upload path (`files/`) and name a folder below it, use forward slashes only,
  and every part must be letters, digits, hyphens, underscores or dots, never `.` or `..` on its own. An absolute path (`/...`, `C:/...`), a backslash, `..`,
  an empty part (`files//x`), a space, the upload path itself or anything outside it is a **400** naming `image.folder`, and nothing is saved.
- Missing folders are created and the file (with its parent folders) is registered through `Dbafs::addResource`, as in v0.6.
- **Name.** With a folder the file is named after `filename` alone, as a slug (`brightonseo-2026-ppc-strategies.jpg`), with no `atlas-piece-N-` in front.
- **Collisions.** If a file of that name is already in the folder and it is not the entry's own image (its `tl_files` uuid is not the entry's
  `singleSRC`), it is never overwritten: `<slug>-2.<ext>` is written instead, then `-3` and so on. A file on disk that `tl_files` does not know counts as
  someone else's too. Re-sending the same entry overwrites its own file, as before. The uuid of an existing file is read with `FilesModel::findByPath`
  (**inference, not checked:** from memory of Contao 4.13 and 5.x, Contao's source is not on the build machine; the stand-in in the test answers from a map).
- **No folder sent: exactly v0.6** (`files/atlas-news/<atlas_ref>-<slug>.<ext>`), so an older Atlas keeps working. A file the entry used before (for example
  under `files/atlas-news/`) is left where it is; the API never moves or deletes a file.
- `php tests/api_sqlite.php` gains the folder checks: folder accepted (slug name, created and registered), path traversal and the other bad forms refused with
  400 on create and update, a collision with a registered and an unregistered foreign file, another entry sending the same name, a re-send overwriting its
  own file, and no folder falling back. The SQLite test libraries are not on the build machine, so it was linted only (`php -l`); `NewsImageStore` itself was
  driven directly with a stand-in for Dbafs and `tl_files` (folder rules, own re-send, foreign collision, fallback), and passed.

### v0.8.1 (4 November 2026) - read an image's original bytes by uuid

(The Atlas brief called this v0.7.2. The bundle was already at v0.8 when it was written, so the number follows v0.8.)

- `GET /atlas-api/images/file?uuid=<32 hex>`, the same bearer token as every other call. Streams the original file with its content type (set from the
  extension: jpg, jpeg, png, webp, gif, svg, avif; never guessed from the bytes), `Cache-Control: private, max-age=3600`, an ETag and `If-None-Match` support,
  `X-Content-Type-Options: nosniff`, and a sandbox policy so an SVG opened on its own runs no script.
- It reads the file from disk. It never asks for the file's public address, so it works whatever the folder's public setting: the folder the news publisher
  creates (`files/atlas-news`) is a plain `mkdir` with no `.public` marker, and on Contao 5 the public address of a file in such a folder is not served
  directly, while the file itself is on disk and in the file database.
- Answers: 200 the bytes. 400 `uuid` is not 32 hex characters. 401 without the token. 404 with `{error, reason, uuid, path}`: `reason` `unknown_uuid` (no image
  file with that uuid in `tl_files`; a row that is not an image extension counts as this, so the endpoint never streams a pdf) or `file_not_on_disk` (in
  `tl_files`, not on disk, unreadable, or a path that resolves outside the project folder). Atlas treats exactly those two reasons as "file missing".
- `GET /atlas-api/images` now answers `bundle_version` `0.8.1` and adds `images_file_read` to `capabilities`. Atlas uses the endpoint only for a site that
  advertises it, and falls back to the public address for a site that does not.
- `php tests/images_sqlite.php` covers it (bytes and type, cache headers, 304, svg, not on disk, unknown uuid, a pdf row, a path out of the project folder, a
  bad uuid, no token). **Not run here:** that test needs the libraries named at its top, which are not on the build machine. `locateFile` (the decision part) was
  run against a stub connection and answered ok / file_not_on_disk / file_not_on_disk (outside the project) / unknown_uuid (a pdf) / unknown_uuid correctly; the
  controller's headers and the 304 are `php -l` only. The proof on a site is `GET /atlas-api/images/file` for the Doublespark news image.

### v0.8 (3 November 2026) - an address resolves to a page the way Contao routes it

- `GET /atlas-api/pages?url=` used to match the path's alias against every page on the site, so a site with two roots that each have a home page (alias `index`)
  answered 409 for every address (www.sjhallplant.com, ids 3 and 161, found 3 November 2026). It now resolves in Contao's order: the URL's **host** picks the
  site root (a root whose `dns` is that host; else its www or apex twin; else a root with an empty `dns`, which answers any host), the root's **URL prefix**
  (`urlPrefix`, the language) and **URL suffix** (`urlSuffix`) are taken off the path, then the alias is matched, and only among pages that sit under that root
  (found by walking up `pid`). An empty path is the home page (alias `index`). A URL with no host (a bare path) is not filtered by host, as before.
- **The 409 stays.** If more than one page still matches inside the chosen root(s), nothing is chosen and the ids are named. Writes (`POST`/`PUT /atlas-api/pages/{id}`)
  are by id and unchanged. `images/resolve` resolves files and generated image variants, not pages, so it shares no lookup with this and is unchanged.
- Leniency, on purpose: a path missing the root's suffix still resolves (the address is handed over by a person); a root-type page or a folder is never a match.
- **Inference, not checked:** implemented in the bundle's own SQL and PHP, not through Contao's page finder (it routes a live request and its API differs between 4.13
  and 5.x), and Contao's source is not on the build machine, so the exact www/apex rule and the prefix/suffix handling are from memory of Contao's routing. The
  proof is `contao-connect --verify-only` on each site.
- `php tests/pages_sqlite.php` (needs `BUNDLE_TEST_VENDOR`, a composer `vendor/` with doctrine/dbal and symfony/http-foundation) covers two roots with different dns,
  an empty-dns root beside a matching one, a genuine duplicate inside one root (409), nested pages, and prefix and suffix, on a table with and without the
  `urlPrefix`/`urlSuffix` columns (the 5.x and an older shape). It does not run Contao itself, so 4.13 is a table shape here, not a 4.13 install.

### v0.7.1 (3 November 2026) - invalidate the tags the pages actually carry

v0.7 invalidated only `contao.db.tl_files.<id>`. On the live Doublespark site the cache-busted fetch showed the new alt and title on every page but the plain
fetch still served the old HTML on about half of them, so page responses are not tagged with the file.

- A file write (`POST /atlas-api/images/meta`, `target: "file"`) now invalidates, in one call, the file's tag **and** the tags of every row that references the
  file, found by the same schema scan as `GET /atlas-api/images` (every binary(16) column and every blob list, galleries included), and of each row's parents:
  `contao.db.<table>.<id>` for the row, `contao.db.tl_content.<id>` for each enclosing element, `contao.db.tl_article.<id>`, `contao.db.tl_page.<id>`,
  `contao.db.tl_news.<id>` and `contao.db.tl_news_archive.<id>` (the archive is what a news list page is built from), and any other parent table the scan finds.
  The full list is in `cache_tags` in the answer. A placement write invalidates that row's tag and its parents', now through the same resolver.
- `POST /atlas-api/images/invalidate` with `{"uuid": "<32 hex>"}` does the same invalidation **without changing any data** (404 for an unknown file, 400 for a bad
  uuid, 401 without the token). The answer is `{target, uuid, changed: false, cache_tags, cache_cleared, logged}`. A line naming Atlas goes to Contao's system log.
- `GET /atlas-api/images` answers `bundle_version` `0.8` and `capabilities` `["images_meta_write", "images_invalidate"]`. Each placement's `parent` also carries
  `content_chain` (the enclosing element ids) and `news_archive_id`.
- `CacheTags` (pure) does the resolution and is covered by `php tests/image_meta.php`. **Inference, not checked:** Contao's source is not on the build machine, so that
  these are exactly the tags a page response carries is unproved; `contao.cache.tag_manager` is still the call (the one `PageMetaWriter` uses). Contao 5 also has an
  entity-level helper (`contao.cache.entity_tags`, as remembered), which was not used because it could not be checked here. The proof is Atlas's re-verify on the site.
  `ContaoImageMetaGateway` and `tests/images_sqlite.php` were not run here (the SQLite test needs libraries that are not on this machine): `php -l` only.

### v0.7 (3 November 2026) - write image alt and title (Image Optimisation Phase 3)

(The version after v0.6, which was the news entry image; the Phase 3 brief called this v0.6.)

- `POST /atlas-api/images/meta`, the same bearer token as every other call. JSON body: `uuid` (the file's 32 hex characters), `language` (a code such as
  `en`; left out it is the language of the site's fallback root page, 422 when there is none), `target`, `alt` and/or `title` (255 characters at most; only
  the fields sent are changed), and for each field sent `expected_alt` / `expected_title`: the value the caller believes is live (`""` for empty).
- `target` is `"file"` (the file's own meta in that language) or a placement `{"table":"tl_content","id":12,"column":"singleSRC"}` as `GET /atlas-api/images`
  returns it (`table`, `row_id`, `column`): the element's own override, its `alt` and `imageTitle` columns.
- **Refuses rather than overwrites.** If any field's live value is not exactly the expected one the answer is 409 with `live` (both values) and `mismatch`
  (expected against live per field), and nothing is written. Meta that cannot be read as a serialised list is 422 and is never replaced.
- File: `tl_files.meta` is read as Contao's serialised language => fields list, the language's `alt` and `title` are set, and the list is saved through
  `FilesModel::save()`. The caption, link, license and every other key of that language, and every other language, are carried through unchanged.
- Placement: only `alt`, `imageTitle` and `tstamp` of that row, and only while the row has `overwriteMeta` on and holds this file in `column`. A gallery
  (list) column, a table without the three columns and a row that does not hold the file are 422; no such row is 404.
- Answer: `before` and `after` (`alt`, `title`), `changed` (false when the live values already equal the new ones, nothing then written, invalidated or
  logged), `cache_tags`, `cache_cleared` and `logged`.
- **Cache.** After a change the HTTP cache is invalidated by tag through `contao.cache.tag_manager` (the way `PageMetaWriter` already does): `contao.db.tl_files.<id>`
  for a file; for a placement `contao.db.<table>.<id>` and the tags of its parents (the article, the page, the news entry). `cache_cleared` is false when
  the site has no tag manager (Contao 4.13 sites may not), so a cached copy can stay until it expires; Atlas's verification fetches the live page to see.
  Which tags Contao's own backend save invalidates was not checked against Contao's source on this machine: these are the `contao.db.<table>.<id>` form that
  v0.4 already uses for pages.
- **Log.** A line naming Atlas is written to Contao's system log (`monolog.logger.contao.general`, General) for every change.
- `GET /atlas-api/images` now also answers `bundle_version` and `capabilities` (`["images_meta_write"]`), which is how Atlas knows a site can take the write.
- `php tests/image_meta.php` runs with no libraries (a fake gateway stands in for Contao and the database): the meta array handling, the 409 refusal, the file path, the
  placement path, the cache and log calls. `ContaoImageMetaGateway` (FilesModel, DBAL) is not covered by it and not run against a live Contao: `php -l` only.

### v0.6 (2 November 2026) - card heading and entry image

- `subheadline` (string, 255 at most) on create and update, written to core `tl_news.subheadline`: many news list templates show it as the card heading
  (Doublespark's `news_latest.html5` does). Reported in `fields_applied`.
- `image` on create and update: `{"filename": "...", "data_base64": "...", "alt": "..."}`. JPEG, PNG or WebP (read from the bytes, not the name), at most
  5 MB decoded, alt text required. The file is written to `<upload path>/atlas-news/<atlas_ref>-<file name>.<type>` (normally `files/atlas-news/`), registered
  through Contao's own `Dbafs::addResource` (which adds the folder to the file manager and returns the uuid), and set as the entry's main image:
  `addImage`, `singleSRC` (the uuid), `overwriteMeta` and `alt`. The answer carries `image_path` and lists `image` in `fields_applied`. Leaving `image` out
  changes nothing; re-sending the same file name overwrites that file; a different name is a new file and the old one is left in the file manager.
- Bad image bytes (not base64, over 5 MB, another type) are a 422 and nothing is saved; a missing or bad shape, or no alt text, is a 400.
- The image columns have the same names on Contao 4.13 and 5.x (checked in the sources of 4.13.56 and 5.7.0, 2 November 2026); flags are written by the
  column's real type (char(1) on 4.13, boolean on 5.x). `php tests/api_sqlite.php` covers both shapes with a stand-in for Dbafs; the real Dbafs call and the
  web server's request size limit are proved by the Atlas smoke test on each site.

### v0.5.2 (2 November 2026) - fix: generated variants no longer rejected for their folder

`GET /atlas-api/images/resolve` refused every generated variant whose one-character folder was not the first character of the hash in the file name.
On the live Doublespark site the folder is unrelated to that hash (`assets/images/3/map-19q9c3b6bzgg216.webp`, `assets/images/h/cntech-8pg9ss5qb645k1t.webp`),
so 1,941 of 2,339 stored-page references came back unresolved; the few that resolved by file name (45) are most likely those where the folder happened to match (inference). The folder is no longer checked: the source is
found from `<source name>-<hash>.<format>` alone, as before. Still read-only. `tests/images_sqlite.php` now covers the live samples (map, todd-research,
hotjar, a hyphenated logo name, and cntech with a .webp and a .png source as ambiguous). The test libraries are not on the build machine, so only `php -l` ran here.

### v0.5.1 (2 November 2026) - fix: image list answered 500

`GET /atlas-api/images` failed with `array_push(): Argument #1 ($array) must be of type array, null given` for any image that is used only in a
gallery (a `multiSRC` list) and in no single-image column: its placement list had not been started, and `array_push` was handed null. The list is
now started when the first gallery placement is added. Empty, NULL, truncated and non-array `multiSRC` values and meta values (`''`, NULL, `false`,
a bare string) were checked and already read as "none"; `tests/images_sqlite.php` now covers each of them (the check count is higher than the 31 below). Still read-only.

### v0.5 (2 November 2026) - read-only image inventory

Nothing in v0.5 writes: the two routes are GET only, run SELECT statements and read files, and never ask Contao's image factory for a variant
(which would create one). Same bearer token as the other calls.

- `GET /atlas-api/images?page=N&per_page=M` (per_page 1 to 500, default 100) lists every image file in `tl_files` (jpg, jpeg, png, webp, gif, svg,
  avif, any case), oldest id first: `id`, `uuid` (lower-case hex), `path`, `hash`, `extension`, `width` and `height` (from the file header, or an SVG's
  width/height or viewBox; null when the file is not on this server's disk), `meta` per language (alt, title, caption, link, license and whatever else
  the serialised array holds), and `placements`. The answer also carries `total`, `pages` and `uuid_columns` (every column the scan covered).
- A placement is any row whose UUID column references the file. The columns come from `information_schema`, never a fixed list: every `binary(16)`
  column (one UUID, e.g. `singleSRC`, `hofff_st_og_image`, Doublespark's `dsImg_*Src` and `tl_ds_portfolio.main_image`) and every blob column (a
  serialised list, e.g. `multiSRC`) of every `tl_` table, except `tl_files` itself, Contao's bookkeeping tables (versions, undo, log, search, crawl,
  cron, message queue, sessions), user and member permissions, image sizes, and blob columns whose name starts with `order` (`orderSRC` repeats
  `multiSRC` in sort order). Each placement has `table`, `column`, `column_kind` (`binary`: one image, `blob`: a list such as a gallery), `row_id`, `element_type` (the row's `type`), `published` (`invisible` inverted
  where the table has it, else `published`, else null), `overwrite_meta` (null when the table has no such column), the placement's own `alt`,
  `title` (`imageTitle`) and `caption` only when `overwriteMeta` is set, and `parent`: `page_id`/`page_alias`, `article_id`, `news_id`/`news_alias`,
  or `parent_table`/`parent_id` for anything else, plus `url` where Contao can work one out. Content elements are followed through nested elements
  (Contao 5 element groups) to their article or news entry.
- `GET /atlas-api/images/resolve?url[]=...&url[]=...` (1 to 20 addresses; a single `url=` also works) maps rendered addresses to source files. Each
  answer has `uuid`, `path`, `candidates` and `method`: `file_path` (a `files/` address), `deferred_store` (a variant Contao has not generated yet:
  `assets/images/deferred/<variant>.json` names its source exactly), `filename` (a generated variant), `ambiguous` (several image files share the
  name; all are listed as candidates) or `unresolved`.
- Why the file name, not the image factory: contao/image names a variant `<source file name>-<hash>.<format>` in a folder named after the hash's first
  character (`Resizer::createCachePath`); the hash covers the resize settings and cannot be reversed, the factory only works forwards (source to
  variant, creating it), and the deferred record is deleted once the variant is generated. So the deferred store resolves only variants not yet
  generated, and the file name is the general route. This is read from the contao/image source, not proved on a live site; the Atlas inventory
  job's unresolved and ambiguous counts are the live measure.
- `php tests/images_sqlite.php` drives the real controller and service against SQLite with `information_schema` attached, in the shape of a Contao 5.7
  site with Doublespark's custom columns (31 checks, including one that nothing in the database or project folder changed). Same libraries as
  `tests/api_sqlite.php`. Not run against a live site or MySQL here.
- `ContentUrls` is now the one place the bundle works out a news entry's or a page's public address (news publishing uses it too).

## Not covered

Renaming files is not part of this version. Redirects are covered since v0.10, for page address changes only (a 301 from each old page address to the
new one); the API does not create, edit or delete redirects for anything else, and it never deletes a redirect (the loop guard switches one off).
Content elements other than text and headline can be read and moved but not changed, added or removed by the content endpoint; FAQ elements and FAQ records are changed only through the v0.11 FAQ endpoint, to the shape Atlas names. Categories are read by the `contao-site-info`
command (Atlas side), not by an endpoint here.

## Not verified

v0.1 and v0.2 were written without PHP available; both have since passed the Atlas smoke test live on four sites (30 October 2026). The `tl_news` columns `pageTitle` and `description`
are written only if the site's table has them; entry URLs come from `contao.routing.content_url_generator` (Contao 5.3 and later) or
`News::generateNewsUrl` (earlier), and are `null` if Contao cannot work one out. Test on a non-live site first.

## Column types (flags and timestamps)

The writer reads the real column type of `tl_news` and writes by it. `published` is `char(1)` on Contao 4.13 (`'1'` / `''`) but an integer or boolean column on 5.x (`1` / `0`; MySQL strict mode refuses `''` there, SQLSTATE 22007). `start` / `stop` are written as a timestamp (a digit string on string columns, an int on integer columns) and "none" as `''` / `0` (or NULL on a nullable column). Every other column the writer sets (`pid`, `tstamp`, `date`, `time`, `author`, `news_id`, `content_id`, `sorting`) is an integer on both versions and is written as an int; the rest are strings. Not run against a live PHP or database here.
