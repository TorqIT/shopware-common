<?php declare(strict_types=1);

namespace Torq\Shopware\Common\Tests\Utilities;

use Dompdf\Dompdf;
use OpenSpout\Reader\XLSX\Reader;
use OpenSpout\Writer\XLSX\Writer;
use PHPUnit\Framework\TestCase;
use Symfony\Component\CssSelector\CssSelectorConverter;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Symfony\Component\HttpFoundation\Response;
use Torq\Shopware\Common\Utilities\DownloadFile;

class DownloadFileTest extends TestCase
{
    public function testDownloadsAnExcelAttachment(): void
    {
        $this->requireClass(Writer::class, 'openspout/openspout');

        $response = DownloadFile::downloadAsExcel(['Number', 'Name'], [['SW-1', 'Bolt'], ['SW-2', 'Nut']], 'products.xlsx');

        static::assertSame('attachment; filename=products.xlsx', $response->headers->get('Content-Disposition'));
        static::assertSame([['Number', 'Name'], ['SW-1', 'Bolt'], ['SW-2', 'Nut']], $this->readRows((string) $response->getContent()));
    }

    public function testWritesFormulaLikeStringsAsText(): void
    {
        $this->requireClass(Writer::class, 'openspout/openspout');

        $response = DownloadFile::downloadAsExcel(['Name'], [['=HYPERLINK("http://example.invalid","click")'], ['=1+1']], 'products.xlsx');

        $sheet = $this->readSheetXml((string) $response->getContent());
        static::assertStringNotContainsString('<f>', $sheet);
        static::assertStringContainsString('=1+1', $sheet);
    }

    public function testDownloadsAPdfAttachment(): void
    {
        $this->requireClass(Dompdf::class, 'dompdf/dompdf');

        $response = DownloadFile::downloadAsPdf(new Response('<html><body><p>Invoice</p></body></html>'), null, 'invoice');

        static::assertSame('attachment; filename=invoice.pdf', $response->headers->get('Content-Disposition'));
        static::assertSame('application/pdf', $response->headers->get('Content-Type'));
        static::assertStringStartsWith('%PDF-', (string) $response->getContent());
    }

    public function testDownloadsAPdfInline(): void
    {
        $this->requireClass(Dompdf::class, 'dompdf/dompdf');

        $response = DownloadFile::downloadAsPdf(
            new Response('<p>Invoice</p>'),
            filename: 'invoice',
            disposition: HeaderUtils::DISPOSITION_INLINE,
        );

        static::assertSame('inline; filename=invoice.pdf', $response->headers->get('Content-Disposition'));
    }

    public function testRendersOnlyTheSelectedElement(): void
    {
        $this->requireClass(Dompdf::class, 'dompdf/dompdf');
        $this->requireClass(Crawler::class, 'symfony/dom-crawler');
        $this->requireClass(CssSelectorConverter::class, 'symfony/css-selector');

        $response = DownloadFile::downloadAsPdf(new Response('<div id="invoice"><p>Invoice</p></div>'), '#invoice');

        static::assertStringStartsWith('%PDF-', (string) $response->getContent());
    }

    public function testMakesTheFilenameSafeForTheHeader(): void
    {
        $this->requireClass(Dompdf::class, 'dompdf/dompdf');

        $response = DownloadFile::downloadAsPdf(new Response('<p>x</p>'), null, "../ä\"b%\r\nc");

        static::assertSame(
            'attachment; filename="..___\\"b___c.pdf"; filename*=utf-8\'\'.._%C3%A4%22b___c.pdf',
            $response->headers->get('Content-Disposition')
        );
    }

    private function requireClass(string $class, string $package): void
    {
        if (!class_exists($class)) {
            static::markTestSkipped(\sprintf('Needs %s.', $package));
        }
    }

    private function readSheetXml(string $xlsx): string
    {
        $path = (string) tempnam(sys_get_temp_dir(), 'xlsx');
        file_put_contents($path, $xlsx);

        $zip = new \ZipArchive();
        $zip->open($path);
        $sheet = (string) $zip->getFromName('xl/worksheets/sheet1.xml');
        $zip->close();
        unlink($path);

        return $sheet;
    }

    /**
     * @return list<list<mixed>>
     */
    private function readRows(string $xlsx): array
    {
        $path = (string) tempnam(sys_get_temp_dir(), 'xlsx');
        file_put_contents($path, $xlsx);

        $reader = new Reader();
        $reader->open($path);
        $rows = [];
        foreach ($reader->getSheetIterator() as $sheet) {
            foreach ($sheet->getRowIterator() as $row) {
                $rows[] = $row->toArray();
            }
        }
        $reader->close();
        unlink($path);

        return $rows;
    }
}
