# Changelog

## 1.2.9

Release title: Preserve Original Image Sizes

- Preserve Pandoc-generated body image dimensions instead of shrinking consecutive screenshots to reduce page count.
- Retain screenshot paragraph splitting, spacing adjustments, explicit page breaks, bookmarks and existing table layout rules.
- Document the image sizing and pagination policy in both READMEs and verify unchanged drawing extents in regression tests.

## 1.2.8

Release title: Fix Space-Separated Screenshot Pagination

- Split large picture-only paragraphs whose screenshots are separated by whitespace runs rather than explicit line breaks.
- Apply existing screenshot height and spacing limits to the resulting independent paragraphs.
- Add regression coverage for five space-separated screenshots, preserving mixed content, explicit page breaks and bookmarks.

## 1.2.7

Release title: Compact Screenshot Sequences

- Recognize standalone screenshot sequences separated by short blank paragraphs or soft line breaks, including bookmark-only separators.
- Reduce redundant whitespace and remove the minimum display-width restriction when fitting tall screenshots.
- Preserve explicit page breaks, bookmarks, image aspect ratios and embedded media.
- Extend regression coverage for separated screenshot sequences and idempotence.

## 1.2.6

Release title: Consistent Table Alignment and Compact Screenshots

- Fix screenshot compaction when the generated DOCX lacks explicit page dimensions or margins; use a conservative fallback height and retain independent image paragraphs.
- Test both explicit and missing page geometry without weakening existing checks.
- Include the unpublished 1.2.5 improvements: individual cell alignment, fixed-grid cell widths, consistent icon size caps, subtle code block styling and compact screenshot sequences.

## 1.2.5

Unpublished build (superseded by 1.2.6).

Release title: Consistent Table Alignment and Compact Screenshots

- Preserve individual cell alignment, defaulting ordinary cells to left alignment.
- Set explicit fixed-grid cell widths and use a shared size cap for square icons in narrow columns, without upscaling.
- Add subtle background and borders to code blocks while retaining syntax highlighting.
- Reduce spacing and limit display height for consecutive standalone screenshots where page geometry permits, preserving embedded media.
- Extend regression tests for cell alignment, code styling and screenshot groups.

## 1.2.4

Release title: Refined Image Alignment and Pagination

- Center single-picture table cells horizontally and vertically without enlarging the pictures.
- Keep compact explicit or clearly marked bold leading table headings with the first compact body row, without inventing repeating headers.
- Separate large line-separated screenshot groups into independent paragraphs and keep short preceding explanations with suitable pictures.
- Add regression checks for image alignment, header grouping, pagination hints and unchanged embedded media.

## 1.2.3

Release title: Improved Table and Image Layout

- Fit inline pictures within table cells with a defined grid, preserving their aspect ratio and embedded media; reduce padding in narrow cells.
- Preserve explicit horizontal alignment of table cells and recognized CodeMirror language hints.
- Keep compact table rows together where supported by the document editor; allow long rows to split normally.
- Generate descriptive pre-release titles from the module name, version and optional changelog summary.
- Add regression coverage for table image geometry, row splitting and language hints.

## 1.2.2

- Preserve explicit table column proportions and percentage table widths where complete column widths are available; keep row heights automatic.
- Normalize saved CodeMirror editor markup into standard code blocks without line-number gutters or editor controls.
- Preserve ordinary code blocks and explicitly marked table headers; add layout and DOCX regression tests.

## 1.2.1

- Fixed DOCX exports on installations with read-only application storage directories, including LinuxServer.io Docker.
- Moved the export lock to a private per-installation temporary directory and added lock regression tests.
- Publish automated releases as pre-releases until installation and acceptance testing are complete.

## 1.2.0

- Added AVIF support and PNG normalization of WebP/AVIF for Office compatibility; original PNG, JPEG and GIF files (including draw.io PNG diagrams) remain unchanged.
- Added regression coverage for all native BookStack raster image formats, image deduplication and embedded DOCX media.

- Optimized large book exports by moving validated raster images out of HTML into a private, deduplicated media directory before Pandoc conversion.
- Preserved Pandoc sandbox mode and embedded images without adding any server-side office suite dependency.
- Added a configurable Pandoc heap limit and conversion timeout, and prevented concurrent conversions on a single BookStack instance sharing application storage.
- Added export diagnostics (timings, sizes and error stages) without logging document content or converter output.
- Added localized messages for timeouts and busy exports.
- Added clickable cached table-of-contents entries, while preserving the native updateable TOC. Page numbers still depend on the document editor.
- Added regression tests for media extraction, sandbox restrictions, configuration limits and TOC bookmarks.

## 1.1 (module version 1.0.1)

Published under tag `v1.1`.

- Improved the document heading hierarchy for page, chapter and book exports.
- Added native Word tables of contents and improved internal document links and bookmarks.

## 1.0 (module version 1.0.0)

Published under tag `v1.0`.

- Initial release: export BookStack pages, chapters and books to Microsoft Word (.docx) from the native export menu.
