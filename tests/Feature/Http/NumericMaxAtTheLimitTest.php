<?php

namespace NewSolari\Core\Tests\Feature\Http;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use NewSolari\Identity\Models\IdentityPartition;
use NewSolari\Identity\Models\IdentityUser;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * A money column at its exact limit through a route, on SQLite and MySQL (C-108; CORE-6,
 * coverage/core.md CORE-58; the property is NumericSizeExactPropertyTest): an invoice's
 * discount_amount and a line's unit_price are DECIMAL(15,2), validated `numeric|max:9999999999999.99`
 * (invoices' Money::MAX_15_2). Sent as a JSON number, 9999999999999.99 - the largest value the
 * column holds - was refused (422: Laravel read the float through PHP's 14-digit print, 1.0E+13),
 * and so was 9999999999999.98. Now both are accepted and stored to the cent; a cent over the limit
 * is still refused, naming the field (the discount, and a line's unit_price).
 */
class NumericMaxAtTheLimitTest extends TestCase
{
    use RefreshDatabase;

    private IdentityUser $user;

    private string $partition = 'partition-nummax-01';

    protected function setUp(): void
    {
        parent::setUp();
        IdentityPartition::create(['record_id' => $this->partition, 'name' => 'Numeric max']);
        $this->user = IdentityUser::create([
            'record_id' => 'user-nummax-01', 'partition_id' => $this->partition,
            'username' => 'nummax', 'email' => 'nummax@example.com', 'password_hash' => 'password', 'is_active' => true,
        ]);
        $this->user->setSystemUser(true);
    }

    /** @param array<string, mixed> $body */
    private function create(array $body): \Illuminate\Testing\TestResponse
    {
        return $this->authenticateAs($this->user, $this->partition)->postJson('/api/invoices', $body + ['issue_date' => '2026-01-05']);
    }

    /** A DECIMAL(15,2) as both databases return it (MySQL a string, SQLite a string or a number). */
    private static function decimal(mixed $value): string
    {
        return is_string($value) ? $value : var_export($value, true);
    }

    /**
     * The discount at the column's limit. (A line's unit_price at the limit passes its rule too, but
     * on SQLite the invoice's totals then read the stored line back as a REAL through PHP's
     * 14-digit print - invoices' Money::of(), Laravel's decimal cast - and refuse the subtotal as
     * over the limit; MySQL returns DECIMALs as text. That is invoices' reading, not the rule:
     * reported, and the line is not sent here.)
     */
    #[Test]
    public function test_the_largest_amount_a_money_column_holds_is_accepted_and_stored(): void
    {
        foreach ([9999999999999.99, 9999999999999.98] as $amount) {
            $created = $this->create(['discount_amount' => $amount]);
            $this->assertSame(201, $created->status(), $created->getContent());
            $id = $created->json('result.record_id');

            $this->assertSame(var_export($amount, true), self::decimal(DB::table('invoices')->where('record_id', $id)->value('discount_amount')));
        }
    }

    #[Test]
    public function test_a_cent_over_the_limit_is_refused_naming_the_field(): void
    {
        $before = DB::table('invoices')->count();

        $discount = $this->create(['discount_amount' => 10000000000000.00]);
        $this->assertSame(422, $discount->status(), $discount->getContent());
        $this->assertStringContainsString('discount', strtolower((string) $discount->getContent()));

        $line = $this->create(['line_items' => [['description' => 'Over', 'quantity' => 1, 'unit_price' => 10000000000000.00]]]);
        $this->assertSame(422, $line->status(), $line->getContent());
        $this->assertStringContainsString('unit', strtolower((string) $line->getContent()));

        $this->assertSame($before, DB::table('invoices')->count(), 'nothing written');
    }
}
