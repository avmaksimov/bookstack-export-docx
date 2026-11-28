<?php
namespace DocxExport;

use BookStack\Entities\Queries\BookQueries;
use BookStack\Entities\Queries\ChapterQueries;
use BookStack\Entities\Queries\PageQueries;
use BookStack\Exports\ExportFormatter;
use BookStack\Http\Controller;
use Symfony\Component\Process\Process;
use RuntimeException;
use Throwable;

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
        $formatter = app(ExportFormatter::class);
        $dir = sys_get_temp_dir() . '/bs-docx-export-' . bin2hex(random_bytes(16));
        if (!mkdir($dir, 0700)) {
            abort(500);
        }
        try {
            $contained = match ($type) {
                'book' => $formatter->bookToContainedHtml($entity),
                'chapter' => $formatter->chapterToContainedHtml($entity),
                'page' => $formatter->pageToContainedHtml($entity),
            };
            $html = SafeHtml::fromContained($contained, $entity->name);
            $input = $dir . '/input.html';
            $output = $dir . '/output.docx';
            if (file_put_contents($input, $html) === false) {
                throw new RuntimeException('Cannot write export input');
            }
            chmod($input, 0600);
            $args = [$binary, '--sandbox', '--from=html', '--to=docx', '--output=' . $output, $input];
            $process = new Process($args, $dir);
            $process->setTimeout(45);
            $process->disableOutput();
            $process->mustRun();
            if (!is_file($output) || filesize($output) === 0 || filesize($output) > 64 * 1024 * 1024) {
                throw new RuntimeException('Invalid export output');
            }
            $content = file_get_contents($output);
            if ($content === false) {
                throw new RuntimeException('Cannot read export output');
            }
        } catch (Throwable $e) {
            // Avoid logging document contents, converter arguments or credentials.
            logger()->warning('DOCX Export failed', ['exception_type'=>get_class($e)]);
            abort(500, Registry::text('export_failed'));
        } finally {
            foreach (glob($dir . '/*') ?: [] as $file) {
                if (is_file($file)) {
                    unlink($file);
                }
            }
            rmdir($dir);
        }
        return $this->createDownload()->directly($content, $slug . '.docx');
    }
}
