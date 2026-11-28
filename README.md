# BookStack DOCX Export

[Русский](README.ru.md)

A third-party BookStack theme module that adds **Microsoft Word (.docx)** to the native export menu for pages, chapters and books. Select the format to download a document directly. No additional settings, database changes or core modifications are required.

## Requirements

- BookStack with Theme System Modules support and an active theme.
- PHP DOM and Pandoc with `--sandbox` support, installed in the environment running PHP.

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

Extend your existing BookStack image using [examples/Dockerfile](examples/Dockerfile) as a starting point. Use the same BookStack tag as your deployment, rebuild the image and recreate the container with your existing persistent mounts. Do not install Pandoc only inside a disposable running container.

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

## Security and limitations

The module uses BookStack's content-export permission, visible-entity queries, CSRF protection and export rate limit. HTML is sanitized, and Pandoc runs with `--sandbox` in a private temporary directory. These are defense-in-depth measures, not a complete OS security boundary. External images, SVG, iframes and inline styles are omitted. Raster images embedded by BookStack are supported. Output may differ from the original HTML. The conversion timeout is 45 seconds; HTML and output limits are 48 MiB and 64 MiB respectively. Output is buffered in the browser. Review restricted content and resource limits before use with untrusted authors.

## Uninstall

Move `bookstack-docx-export` out of the active theme's `modules/` directory, then run `php artisan view:clear` if necessary. No database changes or module-specific settings need to be removed.

## Development

Run `php tests/safe-html.php` with PHP DOM and lint the PHP source files with `php -l`. Build an installation ZIP with `python3 scripts/package.py`. The module manifest is at the ZIP root.

## License

MIT. This independent module is not affiliated with the BookStack project.
