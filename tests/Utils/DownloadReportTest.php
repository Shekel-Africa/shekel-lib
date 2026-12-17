<?php

namespace Shekel\ShekelLib\Tests\Utils;

use Barryvdh\DomPDF\ServiceProvider as DomPdfServiceProvider;
use Illuminate\Filesystem\Filesystem;
use Orchestra\Testbench\TestCase;
use Shekel\ShekelLib\Utils\DownloadReport;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * S20-5078: an export whose query matches no rows must download an empty
 * file, not fail with "Undefined array key 0" (a 500 in every service).
 */
class DownloadReportTest extends TestCase
{
    private string $viewRoot;

    protected function getPackageProviders($app)
    {
        return [DomPdfServiceProvider::class];
    }

    protected function getEnvironmentSetUp($app)
    {
        // PdfDownloader renders `vendor.shekel-lib.pdf_view`, the view a
        // service publishes. Publish it into a throwaway view path.
        $this->viewRoot = sys_get_temp_dir().'/shekel-lib-views-'.bin2hex(random_bytes(4));
        $target = $this->viewRoot.'/vendor/shekel-lib';
        (new Filesystem())->ensureDirectoryExists($target);
        copy(__DIR__.'/../../resources/views/pdf_view.blade.php', $target.'/pdf_view.blade.php');
        $app['config']->set('view.paths', [$this->viewRoot]);
        $app['config']->set('view.compiled', $this->viewRoot.'/compiled');
        (new Filesystem())->ensureDirectoryExists($this->viewRoot.'/compiled');
    }

    protected function tearDown(): void
    {
        parent::tearDown();
        (new Filesystem())->deleteDirectory($this->viewRoot);
    }

    public function emptyCollections(): array
    {
        return [
            'csv' => ['csv'],
            'xls' => ['xls'],
            'pdf' => ['pdf'],
            'upper-case type' => ['CSV'],
        ];
    }

    /** @dataProvider emptyCollections */
    public function test_an_empty_collection_downloads_instead_of_failing(string $type): void
    {
        $response = DownloadReport::download([], 'cars', $type);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertStringContainsString(
            'cars_'.date('d-m-Y').'.'.strtolower($type),
            $response->headers->get('Content-Disposition')
        );
    }

    public function test_an_empty_csv_is_an_empty_file(): void
    {
        $this->assertSame('', $this->body(DownloadReport::download([], 'cars', 'csv')));
        $this->assertSame('', $this->body(DownloadReport::download([], 'cars', 'xls')));
    }

    public function test_an_empty_pdf_is_still_a_pdf(): void
    {
        $this->assertStringStartsWith('%PDF', $this->body(DownloadReport::download([], 'cars', 'pdf')));
        $this->assertStringStartsWith('%PDF', $this->body(DownloadReport::download([], 'cars', 'pdf', true)));
    }

    public function test_rows_still_export_with_the_first_rows_keys_as_the_header(): void
    {
        $rows = [
            ['make' => 'Toyota', 'model' => 'Corolla'],
            ['make' => 'Honda', 'model' => 'Civic'],
        ];

        $this->assertSame("make,model\nToyota,Corolla\nHonda,Civic\n", $this->body(DownloadReport::download($rows, 'cars', 'csv')));
        $this->assertSame("make,model\nToyota\tCorolla\nHonda\tCivic\n", $this->body(DownloadReport::download($rows, 'cars', 'xls')));
    }

    public function test_a_collection_not_keyed_from_zero_still_has_a_header(): void
    {
        // e.g. the result of array_filter() on a list of rows.
        $rows = [3 => ['make' => 'Toyota', 'model' => 'Corolla']];

        $this->assertSame("make,model\nToyota,Corolla\n", $this->body(DownloadReport::download($rows, 'cars', 'csv')));
    }

    private function body(Response $response): string
    {
        if ($response instanceof BinaryFileResponse) {
            return file_get_contents($response->getFile()->getPathname());
        }

        return (string) $response->getContent();
    }
}
