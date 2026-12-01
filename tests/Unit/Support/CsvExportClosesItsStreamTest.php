<?php

namespace NewSolari\Core\Tests\Unit\Support;

use NewSolari\Core\Support\CsvExport;
use PHPUnit\Framework\TestCase;

/**
 * fromRows() closes its temporary stream when a row is refused (a cell that is not a scalar,
 * null or Stringable throws): the exception's trace still refers to the stream (its frames keep
 * their arguments), so a stream left open would stay open for as long as the exception is kept
 * (a logger, a report, a retry loop holding it).
 */
class CsvExportClosesItsStreamTest extends TestCase
{
    public function test_a_refused_row_leaves_no_stream_open(): void
    {
        $before = count(get_resources('stream'));
        try {
            CsvExport::fromRows(['A', 'B'], [['ok', 'fine'], ['x', ['not', 'a', 'cell']]]);
            $this->fail('an array cell was written');
        } catch (\InvalidArgumentException $e) {
            $this->assertSame('A CSV cell must be a scalar, null or Stringable, array given', $e->getMessage());
            $this->assertSame($before, count(get_resources('stream')), 'the temporary stream is still open');
        }
    }

    public function test_a_finished_export_leaves_no_stream_open(): void
    {
        $before = count(get_resources('stream'));
        $this->assertSame("A\nx\n", CsvExport::fromRows(['A'], [['x']]));
        $this->assertSame($before, count(get_resources('stream')));
    }
}
