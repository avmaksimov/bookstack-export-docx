# BookStack DOCX Export

[Русский](README.ru.md)

A third-party BookStack theme module that adds **Microsoft Word (.docx)** to the native export menu for pages, chapters and books. Select the format to download a document directly. No additional settings, database changes or core modifications are required.

## Requirements

- BookStack with Theme System Modules support and an active theme.
- PHP DOM, ZipArchive, GD (with WebP/AVIF support for those formats) and Pandoc with Lua filters, `--sandbox`, GHC RTS heap limits and embedded DOCX data files, installed in the environment running PHP. Pandoc 3.10 has been tested with the optimized media conversion path.

The module uses the native BookStack HTML exporter and converts its output with Pandoc. Native export formats, including PDF, are not modified. No server-side office suite is required.

## Installation and updates

Back up the active theme first. If you have not configured a theme, see [Applying themes and hacks](https://www.bookstackapp.com/hacks/applying/). Install Pandoc using the appropriate package manager for your system or the [official Pandoc packages](https://pandoc.org/installing.html). Check that `pandoc --help` lists `--sandbox` and that the version reports Lua support. Some distribution packages do not embed the DOCX templates and cannot create DOCX files in sandbox mode. If an ordinary sandboxed DOCX conversion reports missing data files, use an official compatible Pandoc build instead of disabling sandbox mode.

Install directly from the latest stable release by running the following from the BookStack application directory as the application user:

```sh
php artisan bookstack:install-module https://github.com/avmaksimov/bookstack-export-docx/releases/latest/download/bookstack-export-docx.zip
```

Alternatively, download the installation ZIP from [Releases](https://github.com/avmaksimov/bookstack-export-docx/releases), not the automatically generated source archive. Run the following from the BookStack application directory as the application user:

```sh
php artisan bookstack:install-module /path/to/bookstack-export-docx.zip
```

Confirm installation after checking the source. When updating, select **Replace existing module**. For a fixed version (including a pre-release), use its release asset URL instead of the latest-release URL. Pre-releases are intended for testing and are not served by the latest stable release URL. Clear compiled views if necessary with `php artisan view:clear`.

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

Chapter and book exports include a native Word table of contents (levels 1–6) without a visible title, instead of the native BookStack contents list. A standalone page has no automatic table of contents. The initial field contains heading text and internal hyperlinks pointing to unique bookmarks; compatible editors can use the links before recalculating the field. Page numbers are not calculated on the server. Update the table of contents after opening the DOCX to calculate page numbers (Word: Update Field; LibreOffice Writer: Update Index/Table). Empty books or chapters without headings have no table of contents. TOC paragraph styles preserve the hierarchy when the field is refreshed. The DOCX requests field updates on opening, but actual recalculation and how cached links are displayed depend on the editor. Update the contents before exporting to PDF.

| BookStack element | HTML | DOCX representation |
| --- | --- | --- |
| Paragraph | `p` | First Paragraph / Body Text |
| Bold, italic, underline, strikethrough | `strong`, `em`, `u`, `s` | Character formatting |
| Subscript / superscript | `sub`, `sup` | Subscript / superscript |
| Highlight | `mark` | Text highlighting |
| Bullet / ordered list | `ul`, `ol` | Editable list |
| Table | `table`, `colgroup`, `col` | Editable table with explicit column proportions and cell alignment where supported |
| Blockquote | `blockquote` | Block Text |
| Code block | `pre`, `code`, saved CodeMirror markup | Source Code; explicit supported language hints enable highlighting |
| Inline code | `code` | Verbatim Char |
| Web and email links | `a` | Hyperlink |
| Supported embedded raster image | `img` | Embedded image without hyperlink |

Appearance depends on Pandoc and the document editor. Custom HTML/CSS and callout styling are not guaranteed to be reproduced. Heading normalization relies on the native BookStack export layout.

Complete column width sets in percent or pixels are normalized to relative DOCX widths, scaled to the explicit percentage table width if present. Incomplete, mixed-unit or spanned column definitions fall back to Pandoc defaults. Row heights remain automatic; page orientation is unchanged. Explicit table headers are retained, but ordinary rows are not guessed to be headers. Saved CodeMirror blocks with recognizable complete line markup are converted to plain editable code without editor controls; ordinary syntax-highlighted code blocks are unchanged.

### Links and bookmarks

Links to pages included in the exported document, including BookStack permanent page links, are converted to Word bookmarks. Links to supported anchors (headings, paragraphs, divs and spans) in those pages use unique page-scoped bookmarks, so identical heading names in different pages do not conflict. Links to pages or anchors outside the export, unsupported anchors, attachments, external sites and email addresses remain web or email links. Attachments are not embedded. Images are embedded without their enclosing hyperlink. URLs with query parameters are preserved rather than rewritten.

## Large exports and optional settings

Validated embedded raster images are extracted into a private temporary directory and deduplicated by SHA-256. A module-owned Lua filter loads only the generated media paths into Pandoc's media bag. This avoids passing large Base64 image strings to the Pandoc HTML parser. Images remain embedded in the resulting DOCX and do not require access to BookStack or an external server.

Inline images in top-level tables with a usable column grid are scaled down to fit the cell, without upscaling or re-encoding. Narrow cells receive smaller horizontal margins when no explicit margins are set. Short rows are marked to stay together using a conservative size heuristic; long rows may split. Single-picture cells are centered horizontally and vertically; picture sizes may differ according to their original dimensions and available cell width. Compact explicit or fully bold leading header rows are kept with the first compact body row without marking inferred headers for repetition. Large screenshots separated by whitespace or soft line breaks in an image-only paragraph may become separate paragraphs; short adjacent explanations are kept with moderately sized standalone pictures where possible. Ordinary cells default to left alignment instead of inheriting column alignment. Fixed-grid cells receive explicit widths; square icons in narrow columns share a size cap without enlargement. Code blocks use a subtle background and border. Short blank separators and redundant soft line breaks within screenshot sequences are compacted; explicit page breaks and bookmarks are preserved. Nested or auto-sized tables may still need manual adjustment.

### Image sizing and pagination policy

- Preserve the author’s intended image size where supported by Pandoc and DOCX. The layout postprocessor retains the display dimensions produced by Pandoc for pictures outside tables, including consecutive large screenshots.
- Pandoc or the document editor may fit images to the available page area. Table images retain the existing cell-width and narrow-icon size limits. No images are enlarged by the layout postprocessor.
- Split eligible whitespace-separated or line-separated groups of large pictures into independent paragraphs and compact redundant spacing without shrinking the pictures to fit more on a page.
- Preserve image order, aspect ratios, embedded media, bookmarks and explicit page breaks during layout adjustment. Keep short explanations with suitable images where possible.
- Actual pagination depends on the document editor. Fidelity and readability take precedence over minimizing page count; users can resize pictures in the exported editable document.

PNG (including draw.io diagrams), JPEG/JPG and GIF are preserved without re-encoding. WebP and AVIF are converted to PNG with PHP GD for broader Office compatibility, retaining dimensions and transparency where supported by the decoder. Identical sources are converted only once. Animation playback, color profiles and high-bit-depth fidelity are not guaranteed; animated WebP/AVIF that cannot be decoded by GD cause an export error. Missing codec support, failed conversion or a converted PNG exceeding 12 MiB also causes an export error rather than silently dropping the image. Existing image limits of 12 MiB per source and 40 million pixels remain; unique prepared media is limited to 64 MiB in total.

The following optional values can be added to BookStack's `.env` or supplied as application environment variables. No changes are required for normal use.

| Variable | Default | Allowed range |
| --- | --- | --- |
| `DOCX_EXPORT_TIMEOUT` | 45 seconds | 15–600 seconds |
| `DOCX_EXPORT_HEAP_MIB` | 512 MiB | 128–4096 MiB |

Invalid or out-of-range values fall back to their defaults. The timeout covers Pandoc conversion only, not HTML preparation, TOC processing or transfer. The heap limit is a GHC RTS limit, not a hard limit on total process memory (RSS), PHP memory or OS resources. Increase these values only after measuring available resources. If configuration caching is in use, clear the BookStack configuration cache (`php artisan config:clear`); refresh PHP workers or recreate the container when required for changed environment variables. Web server, reverse proxy and PHP request limits may also affect export requests.

A nonblocking filesystem lock in a private directory under PHP's temporary directory allows one DOCX export at a time for workers of the same BookStack installation sharing that directory. The application storage directory does not need to be writable. Other requests receive a busy message and can retry later. This is not a distributed lock for separate containers or hosts without a shared temporary directory, nor a hard OS resource boundary. Successful and failed export attempts log sizes, timings and error stages to the BookStack application log without logging document content, paths or converter output. Temporary files are removed at the end of the request, including ordinary failures; forced process termination or host failure may leave a private temporary directory behind.

## Security and limitations

The module uses BookStack's content-export permission, visible-entity queries, CSRF protection and export rate limit. HTML is sanitized, and Pandoc runs with `--sandbox` in a private temporary directory. Lua filters are not restricted by Pandoc's sandbox; only the module-owned filter is used, and it accepts only generated SHA-256 raster filenames in the private media directory. These are defense-in-depth measures, not a complete OS security boundary. External images, SVG, iframes and arbitrary inline styles are omitted. Only validated numeric column widths are reconstructed. Raster images embedded by BookStack are supported. Links wrapping images are removed; ordinary text hyperlinks are retained. Output may differ from the original HTML. The input HTML and output limits remain 48 MiB and 64 MiB respectively. Output is buffered in the browser. Review restricted content and resource limits before use with untrusted authors.

## Uninstall

Move `bookstack-docx-export` out of the active theme's `modules/` directory, then run `php artisan view:clear` if necessary. No database changes are made. Remove the optional `DOCX_EXPORT_*` environment values if you no longer need them.

## Development

Run `php tests/safe-html.php`, `php tests/headings.php --pandoc`, `php tests/links.php --pandoc`, `php tests/media.php --pandoc` and `php tests/image-formats.php --pandoc` with PHP DOM, ZipArchive, GD (including WebP and AVIF) and a compatible Pandoc, and lint the PHP source files with `php -l`. Build an installation ZIP with `python3 scripts/package.py`. The module manifest is at the ZIP root. See [RELEASING.md](https://github.com/avmaksimov/bookstack-export-docx/blob/main/RELEASING.md) for automatic tagged releases.

The security integration test, `tests/security.php`, checks real HTTP requests, access controls, exclusion of restricted content from exported documents, authentication and CSRF.

**Run only in an isolated disposable test instance**, never in production: the script changes the default administrator password and creates test fixtures. Use a separate internal Docker network without published ports, empty volumes, MariaDB with the network alias `database`, and a LinuxServer.io BookStack container with Pandoc. Set `APP_URL=http://127.0.0.1`, `AUTH_METHOD=standard`, `DB_HOST=database`, and `APP_THEME=custom`; disable public access, retain the default `admin@admin.com` account, and install the module into the active theme. The script checks the expected module version; update that check when testing a different version. Remove the disposable instance and its volumes after the test.

```sh
docker exec -i -u abc -w /app/www bs-docx-security-test-app php < tests/security.php
```

Tests, example documents and screenshots are repository-only and are not included in the installation ZIP.

## License

MIT. This independent module is not affiliated with the BookStack project.
