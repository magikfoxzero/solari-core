<?php

namespace NewSolari\Core\Tests\Unit\Security;

use NewSolari\Core\Security\AddressList;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * AddressList against a reference that is not our code (Python's ipaddress, tests/Fixtures/
 * gen_address_list_cases.py: every prefix length of both families, every spelling), and the
 * entries that are no address or range. On the code before, the lists compared text or one family's
 * spelling: ::ffff:203.0.113.7 was not in 203.0.113.0/24, nor 2001:DB8::1 in 2001:db8::1.
 */
class AddressListTest extends TestCase
{
    public function test_it_agrees_with_pythons_ipaddress(): void
    {
        $cases = json_decode((string) file_get_contents(__DIR__.'/../../Fixtures/address_list_cases.json'), true, 512, JSON_THROW_ON_ERROR);
        $this->assertIsArray($cases);
        $this->assertGreaterThan(400, count($cases));
        $wrong = [];
        foreach ($cases as [$entry, $client, $expected]) {
            $list = AddressList::of([$entry]);
            $address = AddressList::pack($client);
            $answer = $list->malformed !== [] ? null : ($address !== null && $list->contains($address));
            if ($answer !== $expected) {
                $wrong[] = [$entry, $client, $expected, $answer];
            }
        }
        $this->assertSame([], $wrong);
    }

    /** @return array<string, array{string}> */
    public static function malformedEntries(): array
    {
        return array_map(fn (string $entry): array => [$entry], [
            'blank' => ' ', 'word' => 'localhost', 'no prefix' => '10.0.0.0/', 'no address' => '/8', 'word prefix' => '10.0.0.0/8x',
            'negative' => '10.0.0.0/-8', 'netmask' => '10.0.0.0/255.0.0.0', 'past 32' => '10.0.0.0/33', 'past 128' => '2001:db8::/129',
            'past any integer' => '10.0.0.0/99999999999999999999', 'two prefixes' => '10.0.0.0/8/16', 'three octets' => '10.0.0/24',
            'octal' => '010.0.0.1', 'octet past 255' => '10.0.0.256', 'port' => '10.0.0.1:80', 'brackets' => '[2001:db8::1]',
            'zone' => 'fe80::1%eth0', 'mapped, prefix 95' => '::ffff:10.0.0.0/95', 'mapped, IPv4 prefix' => '::ffff:10.0.0.0/8',
            'text after a NUL' => "10.0.0.1\0x",
        ]);
    }

    #[DataProvider('malformedEntries')]
    public function test_a_malformed_entry_is_kept_apart_and_matches_nobody(string $entry): void
    {
        $list = AddressList::of([$entry]);

        $this->assertSame([$entry], $list->malformed);
        $this->assertTrue($list->configured(), 'an allow list with a typo is still an allow list');
        foreach (['10.0.0.0', '10.0.0.1', '0.0.0.0', '::', '2001:db8::', '2001:db8::1', 'fe80::1'] as $client) {
            $this->assertFalse($list->contains((string) AddressList::pack($client)), $client);
        }
    }

    public function test_the_good_entries_around_a_malformed_one_keep_working(): void
    {
        $list = AddressList::of(['typo', " 203.0.113.7\t", 'typo/8', '2001:DB8::/32']);

        $this->assertSame(['typo', 'typo/8'], $list->malformed);
        $this->assertTrue($list->configured());
        $this->assertTrue($list->contains((string) AddressList::pack('::ffff:203.0.113.7')));
        $this->assertTrue($list->contains((string) AddressList::pack('2001:db8:1::1')));
        $this->assertFalse($list->contains((string) AddressList::pack('203.0.113.8')));
    }

    public function test_a_list_of_good_entries_and_an_empty_one(): void
    {
        $this->assertTrue(AddressList::of(['10.0.0.1'])->configured());
        $this->assertSame([], AddressList::of(['10.0.0.1'])->malformed);
        $this->assertFalse(AddressList::of([])->configured());
    }

    public function test_the_families_are_apart(): void
    {
        foreach (['::/0', '::/96', '::/64'] as $entry) {
            $this->assertFalse(AddressList::of([$entry])->contains((string) AddressList::pack('10.0.0.1')), $entry);
            $this->assertFalse(AddressList::of([$entry])->contains((string) AddressList::pack('::ffff:10.0.0.1')), $entry);
        }
        foreach (['0.0.0.0/0', '::ffff:0.0.0.0/96'] as $entry) {
            $this->assertFalse(AddressList::of([$entry])->contains((string) AddressList::pack('::1')), $entry);
            $this->assertTrue(AddressList::of([$entry])->contains((string) AddressList::pack('255.0.0.1')), $entry);
        }
    }

    public function test_what_is_no_address_packs_to_null(): void
    {
        foreach (['', 'unknown', '10.0.0.0/8', "10.0.0.1\0", '10.0.0.1 ', 'fe80::1%eth0'] as $text) {
            $this->assertNull(AddressList::pack($text), $text);
        }
        $this->assertSame("\x0a\0\0\x01", AddressList::pack('::FFFF:10.0.0.1'));
        $this->assertSame(str_repeat("\0", 15)."\x01", AddressList::pack('::1'));
    }
}
