<?php

namespace NewSolari\Core\Tests\Unit\Http;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use NewSolari\Core\Constants\ApiConstants;
use NewSolari\Core\Contracts\IdentityUserContract;
use NewSolari\Core\Http\BaseController;
use NewSolari\Core\Http\Traits\MiniAppControllerTrait;
use NewSolari\Core\Plugin\MiniAppBase;
use NewSolari\Core\Support\CsvExport;
use NewSolari\Identity\Models\Group;
use NewSolari\Identity\Models\IdentityPartition;
use NewSolari\Identity\Models\IdentityUser;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * The generic export's row_count and its "limited" warning count the rows the plugin exported,
 * not the lines of the CSV text (MiniAppControllerTrait::exportWithPlugin(); found by BLK-2,
 * 2026-12-05, fixed by CORE-RESTORE: coverage/core.md CORE-49). A cell holding a line break is
 * one quoted cell over two lines (RFC 4180): counting newlines made three rows of two-line cells
 * six, and 5,000 such rows 10,000 - the EXPORT_MAX_ROWS boundary, where the response warned that
 * the export was limited when nothing was cut.
 */
class ExportRowCountTest extends TestCase
{
    use RefreshDatabase;

    /**
     * A controller whose plugin exports $rows rows of CSV (or JSON), each with a line break in a
     * cell when $breaks.
     */
    private function controller(int $rows, bool $breaks): BaseController
    {
        $controller = new class extends BaseController
        {
            use MiniAppControllerTrait;

            public int $rows = 0;

            public bool $breaks = false;

            public function export(Request $request): JsonResponse
            {
                $rows = $this->rows;
                $breaks = $this->breaks;
                $plugin = new class($rows, $breaks) extends MiniAppBase
                {
                    protected $pluginId = 'export-count-mini-app';

                    protected $pluginName = 'Groups';

                    public function __construct(private int $rows, private bool $breaks)
                    {
                        parent::__construct();
                    }

                    public function getDataModel(): string
                    {
                        return Group::class;
                    }

                    public function getValidationRules(): array
                    {
                        return [];
                    }

                    /**
                     * @param  array<string, mixed>  $filters
                     * @return array{format: string, data: string|list<array<string, string>>}
                     */
                    public function exportProbe(IdentityUserContract $user, array $filters, string $format): array
                    {
                        $rows = [];
                        for ($i = 0; $i < $this->rows; $i++) {
                            $rows[] = ['name' => "row {$i}", 'notes' => $this->breaks ? "first line\nsecond line {$i}" : "one line {$i}"];
                        }
                        if ($format === 'json') {
                            return ['format' => 'json', 'data' => $rows];
                        }

                        return ['format' => 'csv', 'data' => CsvExport::fromRows(['Name', 'Notes'], array_map('array_values', $rows))];
                    }
                };

                return $this->exportWithPlugin($request, $plugin, 'exportProbe');
            }
        };
        $controller->rows = $rows;
        $controller->breaks = $breaks;

        return $controller;
    }

    /** @return array{0: int, 1: bool} row_count, and whether the response warns of a limit */
    private function export(int $rows, bool $breaks, string $format = 'csv'): array
    {
        IdentityPartition::firstOrCreate(['record_id' => 'export-count-p'], ['name' => 'Export count']);
        $user = IdentityUser::firstOrCreate(['record_id' => 'export-count-u'], [
            'partition_id' => 'export-count-p', 'username' => 'exportcount', 'email' => 'exportcount@example.com',
            'password_hash' => 'password', 'is_active' => true,
        ]);
        $user->setSystemUser(true);
        $request = Request::create('/api/x/export?format='.$format, 'GET');
        $request->attributes->set('authenticated_user', $user);

        $response = $this->controller($rows, $breaks)->export($request);
        $this->assertSame(200, $response->getStatusCode(), (string) $response->getContent());
        $result = $response->getData(true)['result'];

        return [$result['row_count'], array_key_exists('warning', $result)];
    }

    public static function counts(): array
    {
        $max = ApiConstants::EXPORT_MAX_ROWS;

        return [
            'three rows, one line each' => [3, false, 3, false],
            'three rows with a line break in a cell' => [3, true, 3, false],
            'no rows' => [0, true, 0, false],
            'half the limit with line breaks (counted as the limit before)' => [intdiv($max, 2), true, intdiv($max, 2), false],
            'one below the limit with line breaks' => [$max - 1, true, $max - 1, false],
            'the limit with line breaks: limited' => [$max, true, $max, true],
            'the limit without line breaks: limited' => [$max, false, $max, true],
        ];
    }

    #[Test]
    #[DataProvider('counts')]
    public function test_the_csv_row_count_is_the_rows_exported(int $rows, bool $breaks, int $count, bool $limited): void
    {
        $this->assertSame([$count, $limited], $this->export($rows, $breaks));
    }

    #[Test]
    public function test_the_json_row_count_is_the_rows_exported(): void
    {
        $this->assertSame([3, false], $this->export(3, true, 'json'));
        $this->assertSame([ApiConstants::EXPORT_MAX_ROWS, true], $this->export(ApiConstants::EXPORT_MAX_ROWS, true, 'json'));
    }
}
