<?php

namespace App\Services;

use Symfony\Component\HttpFoundation\StreamedResponse;

class CsvExportService
{
    /**
     * Neutralize spreadsheet formula injection by prefixing risky leading characters.
     */
    public static function sanitizeCell(mixed $value): mixed
    {
        if (! is_string($value) || $value === '') {
            return $value;
        }

        if (preg_match('/^[=+\-@\t\r]/', $value)) {
            return "'" . $value;
        }

        return $value;
    }

    /**
     * Stream a CSV download response.
     *
     * @param string $filename
     * @param array $headers
     * @param \Closure $rowCallback Function that accepts a writer closure ($writeRow([col1, col2, ...]))
     * @return StreamedResponse
     */
    public static function stream(string $filename, array $headers, \Closure $rowCallback): StreamedResponse
    {
        $responseHeaders = [
            'Content-Type' => 'text/csv; charset=utf-8',
            'Content-Disposition' => "attachment; filename=\"{$filename}\"",
            'Pragma' => 'no-cache',
            'Cache-Control' => 'must-revalidate, post-check=0, pre-check=0',
            'Expires' => '0',
        ];

        return response()->stream(function () use ($headers, $rowCallback) {
            $handle = fopen('php://output', 'w');

            // UTF-8 BOM for proper Excel display
            fputs($handle, "\xEF\xBB\xBF");

            // Write header
            fputcsv($handle, array_map([self::class, 'sanitizeCell'], $headers));

            $writeRow = function (array $row) use ($handle) {
                fputcsv($handle, array_map([self::class, 'sanitizeCell'], $row));
            };

            $rowCallback($writeRow);

            fclose($handle);
        }, 200, $responseHeaders);
    }
}
