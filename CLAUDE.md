# CLAUDE.md

This file provides guidance to Claude Code (claude.ai/code) when working with code in this repository.

## Overview

BRAGBook Gallery is a WordPress plugin (v4.9.7-beta3) for before/after medical and cosmetic procedure galleries. Cases, procedures, providers and practices are synced from the BRAGBook API into WordPress post types and taxonomies, then rendered by shortcodes. PHP 8.2+ with namespaces (`BRAGBookGallery\Includes\...`), WordPress 6.8+, WordPress coding standards.

## Commands

### Frontend
```bash
npm install
npm run build      # JS (webpack, dev + prod) and CSS (sass, expanded + compressed)
npm run watch      # watch JS and SCSS
npm run test:e2e   # Playwright, needs the local site running
```

Run `npm run build` after any change under `src/`. The built `assets/js/*.js` and `assets/css/*.css` are committed. The `*.min.js` and `*.min.css` files are git-ignored; the release workflow builds them.

`npm run lint:js` and `npm run lint:css` currently crash: `@wordpress/eslint-plugin` and `stylelint-config-standard-scss` are not installed. The ESLint post-edit hook fails for the same reason. Verify with the build instead.

### PHP
```bash
composer install
composer run phpcs     # WordPress coding standards
composer run phpstan
```

The existing files carry many phpcs errors. Compare the counts before and after your change instead of expecting zero:
```bash
vendor/bin/phpcs -q --report=summary <file>
git show origin/main:<file> | vendor/bin/phpcs -q --report=summary --stdin-path=<file>
```

### Tests
`composer run test` runs 0 tests: `tests/bootstrap.php` exits when `ABSPATH` is undefined, so the PHPUnit classes in `tests/unit/*Test.php` never load.

The working tests are the self-checks in `tests/unit/test-*.php`. Each one stubs the WordPress functions it needs, loads one class and uses `assert`. Run one with:
```bash
php -d zend.assertions=1 tests/unit/test-sidebar-provider.php
PLUGIN_DIR="$PWD" php -d zend.assertions=1 tests/unit/test-changelog-markdown.php   # this one needs PLUGIN_DIR
```
A bug fix adds or extends a self-check that fails before the fix. Load a private method with `ReflectionMethod`, or build a class without its constructor (which adds hooks) with `ReflectionClass::newInstanceWithoutConstructor()`.

The local site is `http://bragbook.local` (Local by Flywheel). WP-CLI cannot reach its database from the shell, so check pages with `curl` or the browser.

## Architecture

- **Bootstrap**: `brag-book-gallery.php` → `includes/autoload.php` (PSR-4 style) → `Core\Setup` (singleton) creates the services and hooks.
- **Logging**: use `brag_book_log()` (`includes/functions/log.php`), never `error_log()`. It does nothing unless `WP_DEBUG` is on.

| Directory | Contents |
|---|---|
| `includes/core/` | `Setup`, `Settings_Helper`, `Updater` (GitHub releases, beta/RC/stable channels); traits `Trait_Api`, `Trait_Tools`, `Trait_Sanitizer`, `Trait_Rate_Limit` (per-IP throttle for public endpoints) |
| `includes/extend/` | `Post_Types`, `Taxonomies`, `Template_Manager`, `Provider_Filter` (provider dropdown + AJAX), `Location_Search` |
| `includes/shortcodes/` | `Gallery_Handler`, `Case_Handler`, `Cases_Handler`, `Carousel_Handler`, `Favorites_Handler`, `Sidebar_Handler`, `HTML_Renderer`; traits `Trait_Provider_Query`, `Trait_Location_Query`, `Trait_Image_Variants` |
| `includes/sync/` | `Data_Sync`, `Chunked_Data_Sync`, `Sync_Api`, `Sync_Ajax_Handler`, `Orphan_Manager`, `Provider_Image_Sync` |
| `includes/seo/` | `SEO_Manager`, `On_Page`, `Sitemap`, `Medical_Schema`, `Adjacent_Links`, `Content_Meta_Description` |
| `includes/admin/` | `core/` (menu, settings base and manager), `pages/` (General, API, API Test, Sync, Debug, Help, Dashboard, Communications, Default, Changelog), `debug/`, `sync/`, `ui/` |
| `includes/data/`, `includes/rest/`, `includes/communications/` | `Database`, REST `Endpoints`, `Communications` |

### Content model
- Post types: `brag_book_cases` (`Post_Types::POST_TYPE_CASES`), `brag_book_practices`.
- Taxonomies: `brag_book_procedures` (parent terms are categories, children are procedures, ordered by `procedure_order` term meta) and `brag_book_providers` (API ID in `provider_id` or, from older syncs, `provider_member_id` term meta).
- Case meta uses the `brag_book_gallery_` prefix. Read the key the sync writes, for example `brag_book_gallery_patient_age` (not `brag_book_gallery_age`) and `brag_book_gallery_seo_page_title`.
- A case post title is `"{procedure} #{case ID}"`. The same case synced under several procedures exists as several posts that share `brag_book_gallery_case_id`.
- With an SEO plugin active, sync writes the API SEO title and description to that plugin's meta (`rank_math_title`, `_aioseo_title`, ...).

### Page context and views
`Gallery_Handler::determine_page_context()` picks the view: single case, procedure archive, provider archive (`/providers/{slug}/`), favorites, column view, tiles landing, procedure view or full gallery. The layout per page type comes from the options `brag_book_gallery_main_gallery_view`, `brag_book_gallery_procedures_view` (`default`|`tiles`), `brag_book_gallery_cases_view` (`default`|`alternative`) and `brag_book_gallery_favorites_view`. Provider archives reuse the procedure layout.

Providers are on only when `brag_book_gallery_enable_providers` is set. On a provider page the procedure menu (`[brag_book_gallery_sidebar provider="{term_id}"]`) lists only that provider's procedures, and its links carry `?provider={slug}` so the procedure page opens with that provider chosen in the provider filter.

### JavaScript
Webpack entries in `src/js/` build to `assets/js/brag-book-gallery-*.js`: `frontend`, `carousel-frontend`, `admin`, `sync-admin`, `stage-sync`, `location-search`, `provider-filter`. Frontend modules are in `src/js/modules/` (`main-app.js` is the controller).

Use the helpers in `modules/utilities.js`:
- `setFavorited(element, isSaved)`: never write `dataset.favorited` directly. It also sets `aria-pressed`.
- `scrollBehavior()` / `prefersReducedMotion()`: never pass `behavior: 'smooth'` directly.

### SCSS
`src/scss/frontend.scss` and `admin.scss`, split into `structure/`, `components/` and `settings/`. Custom properties are `--wp--custom--brag-book-gallery--*`, defined in `structure/_wrapper.scss`.

Accessibility rules:
- Do not add `outline: none`. One shared `:focus-visible` ring lives in `structure/_wrapper.scss`.
- A global `prefers-reduced-motion` block stops animations. A loader that must keep moving overrides it, as `components/loading/_index.scss` does.
- Tap targets are at least 44px (`--wp--custom--brag-book-gallery--spacer--7xl`).

## Shortcodes

### Main Gallery
```
[brag_book_gallery]
[brag_book_gallery provider="dr-jane-smith"]
[brag_book_gallery provider_id="43"]
[brag_book_gallery tag="p"]
```
- **Auto-detection**: detects the page context and shows the matching view. No parameters needed.
- `provider`: provider taxonomy slug. Renders the provider archive on any page: the same procedure/filter dropdowns, the provider-scoped case grid and Load More, and the provider context that keeps a case's next/previous links inside that provider.
- `provider_id`: the provider's API ID, for when the slug isn't to hand. `provider` wins if both are given.
- `tag`: element wrapping the `.brag-book-gallery-content-title` title. One of `h1`-`h6`, `p`, `div`, `span`; anything else falls back to `h1`. Applies to the gallery title and to the case title rendered through the same shortcode, for that render only.

### Case pages
The heading defaults to `<strong>{procedure}</strong> Before & After #{case ID}`. An SEO headline replaces it. On single case pages only, `Case_Handler::filter_case_page_title()` adds "Before & After" before the trailing number of the `<title>`. It uses the API SEO title, or the post title when there is none, and leaves a title alone that already has it or ends without a number.

### Carousel
```
[brag_book_carousel procedure="arm-lift" limit="5"]
[brag_book_carousel provider_id="43" limit="5"]
```
- Parameters: `procedure`, `procedure_id`, `provider_id`, `limit`, `show_controls`, `show_pagination`, `autoplay`, `autoplay_delay`
- `provider_id`: filters to a single provider (matched against the `brag_book_providers` taxonomy assigned to each case).
- Autoplay does not start when the visitor prefers reduced motion.
- `[bragbook_carousel_shortcode]` is a legacy alias.

### Cases Grid
```
[brag_book_gallery_cases]
[brag_book_gallery_cases provider_id="123"]
```
- Parameters: `api_token`, `website_property_id`, `procedure_ids`, `provider_id`, `limit`, `page`, `columns`, `show_details`, `class`
- `provider_id`: filters cases to a single provider (matched against the `brag_book_providers` term's `provider_id`/`provider_member_id` meta). Results page at the site's global items-per-page setting, continued by the Load More button.

### Procedures Grid
```
[brag_book_gallery_procedures provider_id="43" limit="20"]
```
- Parameters: `provider_id`, `limit`, `randomize`
- `provider_id`: filters cases to a single provider (matched against the `brag_book_providers` taxonomy assigned to each case); returns every case the provider appears on, whether primary or secondary. Supports AJAX "load more".
- `limit`: cases per load. Omit it to use the site's global items-per-page setting (the default); an explicit value overrides that setting.
- `randomize`: `"true"` shuffles the cases on every page load instead of using the curated order. The shuffle is seeded per page load and the seed travels with the Load More button, so later pages continue the same shuffled list rather than re-drawing.
- Each card prints `data-age`, `data-gender` and so on; the Age and other demographic filters are built from them.

### Providers List
```
[brag_book_gallery_providers]
```
Every provider with cases, with photo, linking to the provider's page. The plugin creates a `/providers/` page with this shortcode while providers are enabled.

### Sidebar, Single Case, Favorites
```
[brag_book_gallery_sidebar show_counts="true" hide_empty="true" provider="0"]
[brag_book_gallery_case case_id="12345"]
[brag_book_gallery_favorites]
```

## Changelog and releases

Every user-facing change gets an entry in three files. Add new entries under `Unreleased` until the release renames that heading:
- `CHANGELOG.md`: Keep a Changelog format. The admin Changelog page (`Changelog_Page`) renders this file, so the page needs no separate edit.
- `readme.txt`: WordPress readme. Short plain-language lines (`* Added:` / `* Fixed:` / `* Changed:`).
- `brag-book-gallery-changelog.txt`: technical lines naming the classes, hooks and meta keys.

`README.md` only has a title.

Release (see `RELEASE.md`):
1. Bump the version in `brag-book-gallery.php` and `package.json`.
2. Rename the `Unreleased` headings.
3. Merge to `main`.
4. Push a tag `vX.Y.Z`, `vX.Y.Z-rcN` or `vX.Y.Z-betaN`. `.github/workflows/release.yml` builds the zip and the GitHub release. It is the only CI. Nothing runs on pull requests.

Work goes on a feature branch and into `main` through a pull request with a merge commit. Commit messages follow Conventional Commits (`fix(scope): ...`, `feat(scope): ...`, `docs(...)`).

## Notes

- Settings are WordPress options prefixed `brag_book_gallery_`. There are no custom tables.
- Custom CSS is stored in `brag_book_gallery_custom_css` and injected once per page.
- Debug mode adds logging and shorter cache times.
- Node 18+ and npm 9+ are needed for builds.
- ESLint and Stylelint configs use tabs. Prettier uses 4-space tabs and single quotes.
