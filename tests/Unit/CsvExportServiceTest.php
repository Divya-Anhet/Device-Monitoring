<?php

namespace Tests\Unit;

use App\Services\CsvExportService;
use Tests\TestCase;

class CsvExportServiceTest extends TestCase
{
    public function test_sanitize_cell_prefixes_formula_triggers_with_single_quote(): void
    {
        $this->assertSame("'=cmd|'/C calc'!A0", CsvExportService::sanitizeCell("=cmd|'/C calc'!A0"));
        $this->assertSame("'+SUM(A1:A2)", CsvExportService::sanitizeCell('+SUM(A1:A2)'));
        $this->assertSame("'-1+1", CsvExportService::sanitizeCell('-1+1'));
        $this->assertSame("'@SUM(1,2)", CsvExportService::sanitizeCell('@SUM(1,2)'));
        $this->assertSame("'\t=1", CsvExportService::sanitizeCell("\t=1"));
        $this->assertSame("'\r=1", CsvExportService::sanitizeCell("\r=1"));

        // Safe values remain unchanged
        $this->assertSame('Google Chrome', CsvExportService::sanitizeCell('Google Chrome'));
        $this->assertSame('hello=world', CsvExportService::sanitizeCell('hello=world'));
        $this->assertSame('', CsvExportService::sanitizeCell(''));
        $this->assertSame(42, CsvExportService::sanitizeCell(42));
        $this->assertNull(CsvExportService::sanitizeCell(null));
    }

    public function test_stream_applies_formula_injection_sanitization_to_cells(): void
    {
        $response = CsvExportService::stream(
            'test.csv',
            ['Name', 'Title'],
            function ($writer) {
                $writer(['=1+1', "+cmd|'foo'"]);
                $writer(['Normal User', '@admin']);
            }
        );

        ob_start();
        $response->sendContent();
        $output = ob_get_clean();

        $this->assertStringContainsString("'=1+1", $output);
        $this->assertStringContainsString("'+cmd|'foo'", $output);
        $this->assertStringContainsString("'@admin", $output);
        $this->assertStringContainsString('Normal User', $output);
    }
}
