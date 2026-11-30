<?php

namespace NewSolari\Core\Tests\Unit\Support;

use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use NewSolari\Core\Support\Pagination;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class PaginationTest extends TestCase
{
    /** @param array<string, mixed> $query */
    private static function request(array $query): Request
    {
        return Request::create('/api/probe', 'GET', $query);
    }

    #[Test]
    public function a_missing_or_empty_page_size_is_the_default(): void
    {
        $this->assertSame(15, Pagination::perPage(self::request([])));
        $this->assertSame(20, Pagination::perPage(self::request(['per_page' => '']), 20));
    }

    #[Test]
    public function a_page_size_is_read_and_capped_at_the_maximum(): void
    {
        $this->assertSame(7, Pagination::perPage(self::request(['per_page' => '7'])));
        $this->assertSame(100, Pagination::perPage(self::request(['per_page' => '5000'])));
        $this->assertSame(50, Pagination::perPage(self::request(['per_page' => '5000']), 10, 50));
    }

    /** @return iterable<string, array{mixed}> */
    public static function badPageSizes(): iterable
    {
        yield 'a word' => ['abc'];
        yield 'zero' => ['0'];
        yield 'negative' => ['-5'];
        yield 'a fraction' => ['1.5'];
        yield 'an array' => [['1']];
    }

    /** The cast made these 1 (or 0, a paginate() TypeError further on): now a 422. */
    #[Test]
    #[DataProvider('badPageSizes')]
    public function a_page_size_that_is_not_a_positive_integer_is_refused(mixed $value): void
    {
        $this->expectException(ValidationException::class);
        Pagination::perPage(self::request(['per_page' => $value]));
    }

    /** A page size under an endpoint's own name (?limit=), by the same rule: each module read its own by hand. */
    #[Test]
    public function a_page_size_is_read_under_the_name_given(): void
    {
        $this->assertSame(7, Pagination::perPage(self::request(['limit' => '7', 'per_page' => '3']), 10, 50, 'limit'));
        $this->assertSame(50, Pagination::perPage(self::request(['limit' => '5000']), 10, 50, 'limit'));
        $this->assertSame(10, Pagination::perPage(self::request(['per_page' => '3']), 10, 50, 'limit'));
        $this->expectException(ValidationException::class);
        Pagination::perPage(self::request(['limit' => '0', 'per_page' => '3']), 10, 50, 'limit');
    }

    #[Test]
    public function the_page_is_read_and_checked(): void
    {
        $this->assertSame(1, Pagination::page(self::request([])));
        $this->assertSame(3, Pagination::page(self::request(['page' => '3'])));
        $this->expectException(ValidationException::class);
        Pagination::page(self::request(['page' => 'x']));
    }
}
