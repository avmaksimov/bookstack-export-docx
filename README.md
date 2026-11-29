# BookStack DOCX Export

[Русский](README.ru.md)

A third-party BookStack theme module that adds **Microsoft Word (.docx)** to the native export menu for pages, chapters and books. Select the format to download a document directly. No additional settings, database changes or core modifications are required.

## Requirements

- BookStack with Theme System Modules support and an active theme.
- PHP DOM, ZipArchive and Pandoc with `--sandbox` support, installed in the environment running PHP.

The module uses the native BookStack HTML exporter and converts its output with Pandoc. Native export formats, including PDF, are not modified.

## Installation and updates

Back up the active theme first. If you have not configured a theme, see [Applying themes and hacks](https://www.bookstackapp.com/hacks/applying/). Install Pandoc using the appropriate package manager for your system (for example `sudo apt install pandoc` on Debian/Ubuntu). Check that `pandoc --help` lists `--sandbox`; some distribution packages are too old.

Install directly from the latest published release by running the following from the BookStack application directory as the application user:

```sh
php artisan bookstack:install-module https://github.com/avmaksimov/bookstack-export-docx/releases/latest/download/bookstack-export-docx.zip
```

Alternatively, download the installation ZIP from [Releases](https://github.com/avmaksimov/bookstack-export-docx/releases), not the automatically generated source archive. Run the following from the BookStack application directory as the application user:

```sh
php artisan bookstack:install-module /path/to/bookstack-export-docx.zip
```

Confirm installation after checking the source. When updating, select **Replace existing module**. For a fixed version, use its release asset URL instead of the latest-release URL. Clear compiled views if necessary with `php artisan view:clear`.

### LinuxServer.io Docker

Extend your existing BookStack image using the following `Dockerfile`:

```dockerfile
ARG BOOKSTACK_TAG
FROM lscr.io/linuxserver/bookstack:${BOOKSTACK_TAG}
RUN apk add --no-cache pandoc-cli
```

Pass your deployed BookStack tag as `--build-arg BOOKSTACK_TAG=YOUR_TAG` when building the image. Rebuild the image and recreate the container with your existing persistent mounts. Do not install Pandoc only inside a disposable running container.

With Pandoc installed, run:

```sh
docker exec -it -u abc -w /app/www bookstack php artisan bookstack:install-module https://github.com/avmaksimov/bookstack-export-docx/releases/latest/download/bookstack-export-docx.zip
```

For installation from a local ZIP, first copy it into the container, then run:

```sh
docker exec -it -u abc -w /app/www bookstack php artisan bookstack:install-module /tmp/bookstack-export-docx.zip
```

For other Docker images, adapt the container name, application user and application directory. For offline servers, copy the ZIP and install Pandoc from trusted offline packages. The module does not require network access during conversion.

## Usage

Open a page, chapter or book, choose Export → Microsoft Word (.docx), and wait for the download. An indeterminate progress indicator is shown while the document is being generated. The interface supports English and Russian, with English fallback. The entry is hidden when Pandoc is not found.

![Microsoft Word in the BookStack export menu](https://raw.githubusercontent.com/avmaksimov/bookstack-export-docx/main/screenshots/export-menu.png)

![Exported document in LibreOffice Writer](https://raw.githubusercontent.com/avmaksimov/bookstack-export-docx/main/screenshots/export-result.png)

[Download an example DOCX document](https://github.com/avmaksimov/bookstack-export-docx/blob/main/examples/bookstack-docx-export.docx?raw=true).

## Related Modules

[BookStack Export Menu](https://github.com/avmaksimov/bookstack-export-menu) — personalize the native export menu, manage format visibility and ordering, and configure menu behavior.

Both modules can be used independently or together.

## Formatting and heading hierarchy

The exported page, chapter or book name is written once using Word's **Title** style. The levels of headings within the document follow its exported structure. A large heading in a standalone page is Heading 1; when exported as part of a chapter or book, it is nested beneath the page name.

| BookStack element | HTML | Page export | Chapter export | Book: page outside a chapter | Book: page inside a chapter |
| --- | --- | --- | --- | --- | --- |
| Exported entity name | `h1` | Title | Title | Title | Title |
| Chapter name | `h1` | — | — | — | Heading 1 |
| Page name | `h1` | — | Heading 1 | Heading 1 | Heading 2 |
| Header Large | `h2` | Heading 1 | Heading 2 | Heading 2 | Heading 3 |
| Header Medium | `h3` | Heading 2 | Heading 3 | Heading 3 | Heading 4 |
| Header Small | `h4` | Heading 3 | Heading 4 | Heading 4 | Heading 5 |
| Header Tiny | `h5` | Heading 4 | Heading 5 | Heading 5 | Heading 6 |

Heading styles can be used in Word's navigation pane and for a table of contents. Custom HTML headings are limited to Heading 6. The original BookStack export formats are unchanged.

Chapter and book exports include a native Word table of contents (levels 1–6) without a visible title, instead of the native BookStack contents list. A standalone page has no automatic table of contents. The initial field contains heading text but no calculated page numbers. Update the table of contents after opening the DOCX to calculate page numbers and activate navigation links (Word: Update Field; LibreOffice Writer: Update Index/Table). Empty books or chapters without headings have no table of contents. TOC paragraph styles preserve the hierarchy when the field is refreshed. The DOCX requests field updates on opening, but automatic recalculation depends on the editor. Update the contents before exporting to PDF.

| BookStack element | HTML | DOCX representation |
| --- | --- | --- |
| Paragraph | `p` | First Paragraph / Body Text |
| Bold, italic, underline, strikethrough | `strong`, `em`, `u`, `s` | Character formatting |
| Subscript / superscript | `sub`, `sup` | Subscript / superscript |
| Highlight | `mark` | Text highlighting |
| Bullet / ordered list | `ul`, `ol` | Editable list |
| Table | `table` | Editable table |
| Blockquote | `blockquote` | Block Text |
| Code block | `pre`, `code` | Source Code |
| Inline code | `code` | Verbatim Char |
| Web and email links | `a` | Hyperlink |
| Supported embedded raster image | `img` | Embedded image without hyperlink |

Appearance depends on Pandoc and the document editor. Custom HTML/CSS and callout styling are not guaranteed to be reproduced. Heading normalization relies on the native BookStack export layout.

### Links and bookmarks

Links to pages included in the exported document, including BookStack permanent page links, are converted to Word bookmarks. Links to supported anchors (headings, paragraphs, divs and spans) in those pages use unique page-scoped bookmarks, so identical heading names in different pages do not conflict. Links to pages or anchors outside the export, unsupported anchors, attachments, external sites and email addresses remain web or email links. Attachments are not embedded. Images are embedded without their enclosing hyperlink. URLs with query parameters are preserved rather than rewritten.

## Security and limitations

The module uses BookStack's content-export permission, visible-entity queries, CSRF protection and export rate limit. HTML is sanitized, and Pandoc runs with `--sandbox` in a private temporary directory. These are defense-in-depth measures, not a complete OS security boundary. External images, SVG, iframes and inline styles are omitted. Raster images embedded by BookStack are supported. Links wrapping images are removed; ordinary text hyperlinks are retained. Output may differ from the original HTML. The conversion timeout is 45 seconds; HTML and output limits are 48 MiB and 64 MiB respectively. Output is buffered in the browser. Review restricted content and resource limits before use with untrusted authors.

## Uninstall

Move `bookstack-docx-export` out of the active theme's `modules/` directory, then run `php artisan view:clear` if necessary. No database changes or module-specific settings need to be removed.

## Development

Run `php tests/safe-html.php` and `php tests/headings.php --pandoc` and `php tests/links.php --pandoc` with PHP DOM, ZipArchive and Pandoc and lint the PHP source files with `php -l`. Build an installation ZIP with `python3 scripts/package.py`. The module manifest is at the ZIP root.

The security integration test, `tests/security.php`, checks real HTTP requests, access controls, exclusion of restricted content from exported documents, authentication and CSRF.

**Run only in an isolated disposable test instance**, never in production: the script changes the default administrator password and creates test fixtures. Use a separate internal Docker network without published ports, empty volumes, MariaDB with the network alias `database`, and a LinuxServer.io BookStack container with Pandoc. Set `APP_URL=http://127.0.0.1`, `AUTH_METHOD=standard`, `DB_HOST=database`, and `APP_THEME=custom`; disable public access, retain the default `admin@admin.com` account, and install the module into the active theme. The script checks the expected module version; update that check when testing a different version. Remove the disposable instance and its volumes after the test.

```sh
docker exec -i -u abc -w /app/www bs-docx-security-test-app php < tests/security.php
```

Tests, example documents and screenshots are repository-only and are not included in the installation ZIP.

## License

MIT. This independent module is not affiliated with the BookStack project.
