<?php

declare(strict_types=1);

namespace NewSolari\Core\Security;

/**
 * A configured list of client addresses and CIDR ranges, matched on the packed binary form
 * (inet_pton), so every spelling of an address is the same address: upper or lower case,
 * compressed or in full, and an IPv4 address written as IPv4-mapped IPv6 (::ffff:203.0.113.7,
 * ::ffff:cb00:7107) is that IPv4 address, in an entry and in a client alike.
 *
 * The two families are apart: an IPv4 range holds IPv4 clients only and an IPv6 range IPv6 clients
 * only, so ::/0 is every IPv6 client and no IPv4 one. An IPv4-mapped range is an IPv4 range
 * (::ffff:10.0.0.0/104 is 10.0.0.0/8); with a prefix under 96 it would reach out of the mapped
 * block, which nobody writes on purpose (::ffff:10.0.0.0/8 means 10.0.0.0/8 and says ::/8), so it
 * is malformed. Bits past the prefix are ignored: 10.1.2.3/8 is 10.0.0.0/8.
 *
 * An entry that is no address or range matches nobody, is kept in $malformed for the caller to
 * report, and still makes the list configured(): an allow list whose only entry is a typo admits
 * nobody, instead of being taken for no allow list at all.
 */
final readonly class AddressList
{
    /** The first 12 bytes of an IPv4-mapped IPv6 address (RFC 4291 2.5.5.2). */
    private const MAPPED = "\0\0\0\0\0\0\0\0\0\0\xff\xff";

    /**
     * @param  list<array{string, string}>  $ranges  the network and its mask, packed (4 or 16 bytes)
     * @param  list<string>  $malformed  the entries that are no address or range, as configured
     */
    private function __construct(private array $ranges, public array $malformed) {}

    /** @param  list<string>  $entries  addresses or ranges; blanks around one are ignored */
    public static function of(array $entries): self
    {
        $ranges = $malformed = [];
        foreach ($entries as $entry) {
            $range = self::range(trim($entry));
            if ($range === null) {
                $malformed[] = $entry;
            } else {
                $ranges[] = $range;
            }
        }

        return new self($ranges, $malformed);
    }

    /** Whether the list has any entry, a malformed one included. */
    public function configured(): bool
    {
        return $this->ranges !== [] || $this->malformed !== [];
    }

    /** @param  string  $address  as pack() returns it */
    public function contains(string $address): bool
    {
        foreach ($this->ranges as [$network, $mask]) {
            // & cuts the longer of two strings, so an address of the other family must not get to it
            if (strlen($address) === strlen($mask) && ($address & $mask) === $network) {
                return true;
            }
        }

        return false;
    }

    /** The address in 4 bytes (IPv4, mapped or not) or 16 (IPv6), or null when it is no address. */
    public static function pack(string $address): ?string
    {
        $bytes = self::bytes($address);

        return $bytes !== null && str_starts_with($bytes, self::MAPPED) ? substr($bytes, 12) : $bytes;
    }

    /** @return ?array{string, string} the network and its mask, or null for a malformed entry */
    private static function range(string $entry): ?array
    {
        $parts = explode('/', $entry, 2);
        $bytes = self::bytes($parts[0]);
        $prefix = $parts[1] ?? null;
        if ($bytes === null) {
            return null;
        }
        $bits = $most = strlen($bytes) * 8;
        if ($prefix !== null) {
            $bits = (int) $prefix;
            if (! ctype_digit($prefix) || $bits > $most) {
                return null;
            }
        }
        if (str_starts_with($bytes, self::MAPPED)) {
            if ($bits < 96) {
                return null;
            }
            $bytes = substr($bytes, 12);
            $bits -= 96;
        }
        $length = strlen($bytes);
        // whole bytes of ones, the byte the prefix ends in (its first 0 to 7 bits), zeros
        $ones = str_repeat("\xff", intdiv($bits, 8))."\x00\x80\xc0\xe0\xf0\xf8\xfc\xfe"[$bits % 8];
        $mask = str_pad(substr($ones, 0, $length), $length, "\0");

        return [$bytes & $mask, $mask];
    }

    /** inet_pton() without its warning; it reads a C string, so what follows a NUL would go unseen. */
    private static function bytes(string $address): ?string
    {
        $bytes = str_contains($address, "\0") ? false : @inet_pton($address);

        return $bytes === false ? null : $bytes;
    }
}
