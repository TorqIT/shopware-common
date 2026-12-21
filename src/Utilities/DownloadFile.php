<?php declare(strict_types=1);

namespace Torq\Shopware\Common\Utilities;

use Dompdf\Dompdf;
use Dompdf\Options;
use OpenSpout\Common\Entity\Cell;
use OpenSpout\Common\Entity\Cell\StringCell;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Writer\XLSX\Writer;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Symfony\Component\HttpFoundation\Response;

class DownloadFile
{
    /**
     * Needs openspout/openspout.
     *
     * @param list<mixed> $headers
     * @param array<array-key, list<mixed>> $data
     */
    public static function downloadAsExcel(array $headers, array $data, string $filename): Response
    {
        $tmpXLSX = tempnam(sys_get_temp_dir(), '_export_');
        if ($tmpXLSX === false) {
            throw new \RuntimeException('Could not create a temporary file for the Excel export.');
        }

        try {
            $writer = new Writer();
            $writer->openToFile($tmpXLSX);
            $writer->addRow(self::row($headers));
            foreach ($data as $row) {
                $writer->addRow(self::row($row));
            }
            $writer->close();

            $content = (string) file_get_contents($tmpXLSX);
        } finally {
            unlink($tmpXLSX);
        }

        return self::download($content, 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', $filename);
    }

    /**
     * OpenSpout writes any string starting with "=" as a live formula, so user data like "=HYPERLINK(...)" would
     * run when the file is opened. Strings are written as text instead.
     *
     * @param list<mixed> $values
     */
    private static function row(array $values): Row
    {
        return new Row(array_map(
            static fn (mixed $value): Cell => \is_string($value) ? new StringCell($value, null) : Cell::fromValue($value),
            $values,
        ));
    }

    /**
     * Needs dompdf/dompdf, and symfony/dom-crawler when $domRef is given.
     *
     * With $allowRemoteResources, Dompdf fetches every image, stylesheet and font URL in the HTML from the server.
     * Turn it on only for HTML that holds no user-supplied markup.
     */
    public static function downloadAsPdf(
        Response $response,
        ?string $domRef = null,
        string $filename = 'download',
        bool $allowRemoteResources = false,
        string $disposition = HeaderUtils::DISPOSITION_ATTACHMENT,
    ): Response {
        $html = (string) $response->getContent();
        if ($domRef !== null && $domRef !== '') {
            $html = (new Crawler($html))->filter($domRef)->first()->html();
        }

        $options = new Options();
        $options->setIsRemoteEnabled($allowRemoteResources);

        $dompdf = new Dompdf($options);
        $dompdf->loadHtml($html);
        $dompdf->render();

        return self::download((string) $dompdf->output(), 'application/pdf', $filename . '.pdf', $disposition);
    }

    private static function download(
        string $content,
        string $contentType,
        string $filename,
        string $disposition = HeaderUtils::DISPOSITION_ATTACHMENT,
    ): Response {
        $response = new Response($content, Response::HTTP_OK, [
            'Content-Type' => $contentType,
            'Content-Disposition' => self::disposition($disposition, $filename),
        ]);
        $response->setLastModified(new \DateTimeImmutable());

        return $response;
    }

    private static function disposition(string $disposition, string $filename): string
    {
        $filename = preg_replace('/[\x00-\x1f\x7f\/\\\\%]/u', '_', $filename) ?? 'download';
        $asciiFallback = preg_replace('/[^\x20-\x7e]/', '_', $filename) ?? 'download';

        return HeaderUtils::makeDisposition($disposition, $filename, $asciiFallback);
    }
}
