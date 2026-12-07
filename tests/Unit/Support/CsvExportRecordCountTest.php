<?php

namespace NewSolari\Core\Tests\Unit\Support;

use NewSolari\Core\Support\CsvExport;
use PHPUnit\Framework\TestCase;

/**
 * CsvExport::recordCount() counts the records of a CSV text as a CSV reader reads them, and a blank
 * line is no record (its docblock): fgetcsv() reads a blank line as [null], which is skipped. The
 * export's row count (MiniAppControllerTrait, ExportRowCountTest) never meets a blank line, since
 * every export writes several columns; this pins the documented rule itself.
 */
class CsvExportRecordCountTest extends TestCase
{
    public function test_a_blank_line_is_no_record(): void
    {
        $this->assertSame(2, CsvExport::recordCount("A,B\n\nx,y\n\n"));
        $this->assertSame(2, CsvExport::recordCount("\nA,B\r\n\r\nx,y"));
        $this->assertSame(0, CsvExport::recordCount("\n\n"));
        $this->assertSame(0, CsvExport::recordCount(''));
    }
}
