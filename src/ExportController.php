<?php
namespace DocxExport;

use BookStack\Entities\Queries\BookQueries;
use BookStack\Entities\Queries\ChapterQueries;
use BookStack\Entities\Queries\PageQueries;
use BookStack\Exports\ExportFormatter;
use BookStack\Http\Controller;
use Symfony\Component\Process\Exception\ProcessTimedOutException;
use Symfony\Component\Process\Process;
use RuntimeException;
use Throwable;

require_once __DIR__ . '/Converter.php';
require_once __DIR__ . '/Toc.php';
require_once __DIR__ . '/DocxLayout.php';
require_once __DIR__ . '/Media.php';
require_once __DIR__ . '/Limits.php';
require_once __DIR__ . '/ExportLock.php';

final class ExportController extends Controller
{
    public function book(BookQueries $queries, string $bookSlug)
    {
        return $this->export($queries->findVisibleBySlugOrFail($bookSlug), 'book', $bookSlug);
    }

    public function chapter(ChapterQueries $queries, string $bookSlug, string $chapterSlug)
    {
        return $this->export($queries->findVisibleBySlugsOrFail($bookSlug, $chapterSlug), 'chapter', $chapterSlug);
    }

    public function page(PageQueries $queries, string $bookSlug, string $pageSlug)
    {
        return $this->export($queries->findVisibleBySlugsOrFail($bookSlug, $pageSlug), 'page', $pageSlug);
    }

    private function export($entity, string $type, string $slug)
    {
        $binary = Registry::binary();
        abort_unless($binary !== null, 503, Registry::text('missing'));
        // The installation path scopes the lock without requiring writable storage/.
        try {
            $lock = ExportLock::open(sys_get_temp_dir(), realpath(base_path()) ?: base_path());
        } catch (Throwable $e) {
            logger()->warning('DOCX Export failed', ['stage' => 'lock', 'exception_type' => get_class($e)]);
            abort(503, Registry::text('export_failed'));
        }
        if (!flock($lock, LOCK_EX | LOCK_NB)) {
            fclose($lock);
            abort(429, Registry::text('busy'));
        }

        $started = hrtime(true);
        $dir = null;
        $process = null;
        $stage = 'prepare';
        $status = 500;
        $message = 'export_failed';
        $metrics = ['entity_type' => $type, 'timeout_seconds' => Limits::timeout(), 'heap_mib' => Limits::heapMiB()];
        try {
            $candidate = sys_get_temp_dir() . '/bs-docx-export-' . bin2hex(random_bytes(16));
            if (!mkdir($candidate, 0700)) {
                throw new RuntimeException('Cannot create export directory');
            }
            $dir = $candidate;
            // Also covers PHP fatal errors and ordinary request shutdown; SIGKILL
            // or host failure may still leave a private directory behind.
            register_shutdown_function(static function () use ($dir): void {
                if (is_dir($dir)) {
                    Media::cleanup($dir);
                }
            });
            $formatter = app(ExportFormatter::class);
            $contained = match ($type) {
                'book' => $formatter->bookToContainedHtml($entity),
                'chapter' => $formatter->chapterToContainedHtml($entity),
                'page' => $formatter->pageToContainedHtml($entity),
            };
            // Only visible pages in the selected entity are candidates. Links also
            // checks that the target is present in the native export HTML.
            if ($type === 'page') {
                $visiblePages = [$entity];
            } else {
                $query = app(PageQueries::class)->visibleForList();
                $visiblePages = $type === 'book'
                    ? $query->where('book_id', '=', $entity->id)->where('draft', '=', false)->get()
                    : $query->where('chapter_id', '=', $entity->id)->get();
            }
            $pages = [];
            foreach ($visiblePages as $page) {
                $pages[(int) $page->id] = ['url' => $page->getUrl(), 'permalink' => $page->getPermalink()];
            }
            $html = SafeHtml::fromContained($contained, $entity->name, $type, $pages);
            unset($contained, $visiblePages, $pages);
            $metrics['original_html_bytes'] = strlen($html);
            $stage = 'media';
            $media = Media::prepare($html, $dir);
            unset($html);
            $metrics['html_bytes'] = strlen($media['html']);
            $metrics['image_references'] = $media['references'];
            $metrics['unique_images'] = $media['unique'];
            $metrics['media_bytes'] = $media['bytes'];
            $input = $dir . '/input.html';
            $output = $dir . '/output.docx';
            if (file_put_contents($input, $media['html']) !== $metrics['html_bytes'] || !chmod($input, 0600)) {
                throw new RuntimeException('Cannot write export input');
            }
            unset($media);
            $stage = 'convert';
            $args = Converter::arguments($binary, $input, $output, $type, true, $metrics['heap_mib']);
            $process = new Process($args, $dir);
            $process->setTimeout($metrics['timeout_seconds']);
            $process->disableOutput();
            $conversionStarted = hrtime(true);
            try {
                $process->mustRun();
            } finally {
                $metrics['conversion_ms'] = (int) ((hrtime(true) - $conversionStarted) / 1000000);
            }
            $stage = 'output';
            $metrics['output_bytes'] = is_file($output) ? filesize($output) : 0;
            if (!$metrics['output_bytes'] || $metrics['output_bytes'] > 64 * 1024 * 1024) {
                throw new RuntimeException('Invalid export output');
            }
            $stage = 'layout';
            DocxLayout::prepare($output);
            $stage = 'toc';
            Toc::prepare($output, $type);
            clearstatcache(true, $output);
            $metrics['output_bytes'] = filesize($output);
            if (!$metrics['output_bytes'] || $metrics['output_bytes'] > 64 * 1024 * 1024) {
                throw new RuntimeException('Invalid export output');
            }
            $stage = 'download';
            $content = file_get_contents($output);
            if ($content === false) {
                throw new RuntimeException('Cannot read export output');
            }
            logger()->info('DOCX Export completed', $metrics + ['duration_ms' => (int) ((hrtime(true) - $started) / 1000000)]);
        } catch (Throwable $e) {
            if ($e instanceof ProcessTimedOutException) {
                $status = 504;
                $message = 'timeout';
            }
            // Avoid logging document contents, paths, converter arguments, stderr or credentials.
            logger()->warning('DOCX Export failed', $metrics + [
                'stage' => $stage,
                'exception_type' => get_class($e),
                'exit_code' => $process !== null && $process->isStarted() ? $process->getExitCode() : null,
                'duration_ms' => (int) ((hrtime(true) - $started) / 1000000),
            ]);
            abort($status, Registry::text($message));
        } finally {
            if ($dir !== null) {
                Media::cleanup($dir);
            }
            flock($lock, LOCK_UN);
            fclose($lock);
        }
        return $this->createDownload()->directly($content, $slug . '.docx');
    }
}
