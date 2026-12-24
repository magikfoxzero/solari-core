#!/usr/bin/env python3
"""Cases for AddressListTest, decided by Python's ipaddress (not by our code).

    gen_address_list_cases.py [random cases] [seed] > address_list_cases.json

Each case: [entry, client, expected], expected null when the entry is malformed. An IPv4-mapped
address or range counts as the IPv4 one, on both sides; the families are otherwise apart.
"""
import ipaddress as ip, json, random, sys

N = int(sys.argv[1]) if len(sys.argv) > 1 else 300
R = random.Random(int(sys.argv[2]) if len(sys.argv) > 2 else 7)
MAPPED = 0xFFFF << 32


def spell(version, value):
    if version == 4:
        four, six = ip.IPv4Address(value), ip.IPv6Address(MAPPED | value)
        return R.choice([str(four), f"::ffff:{four}", f"::FFFF:{four}", "::ffff:%x:%x" % (value >> 16, value & 0xFFFF), six.exploded])
    six = ip.IPv6Address(value)
    return R.choice([six.compressed, six.exploded, six.compressed.upper(), six.exploded.upper()])


def expected(entry, client):
    c = ip.ip_address(client)
    c = getattr(c, "ipv4_mapped", None) or c
    try:
        n = ip.ip_network(entry, strict=False)
    except ValueError:
        return None
    mapped = getattr(ip.ip_address(entry.split("/")[0]), "ipv4_mapped", None)
    if mapped:
        if n.prefixlen < 96:
            return None
        n = ip.ip_network(f"{mapped}/{n.prefixlen - 96}", strict=False)
    return c.version == n.version and c in n


def case(version, prefix):
    bits = 32 if version == 4 else 128
    base = R.getrandbits(bits)
    other = R.choice([
        base ^ R.getrandbits(bits - prefix) if prefix < bits else base,    # inside
        base ^ (1 << (bits - prefix)) if prefix else R.getrandbits(bits),  # the last network bit
        base ^ (1 << (bits - prefix - 1)) if prefix < bits else base,      # the first host bit
        R.getrandbits(bits),
    ])
    entry = spell(version, base)
    whole = 128 if ":" in entry else 32
    if version == 4 and whole == 128:
        prefix = R.choice([prefix + 96] * 9 + [prefix])
    client = spell(version, other) if R.random() < 0.95 else spell(10 - version, R.getrandbits(160 - bits))
    if prefix != whole or R.random() < 0.5:
        entry = f"{entry}/{prefix}"
    return [entry, client, expected(entry, client)]


out = [case(4, p) for p in range(33)] + [case(6, p) for p in range(129)]
for _ in range(N):
    v = R.choice([4, 6])
    out.append(case(v, R.randrange(33 if v == 4 else 129)))
print("[\n" + ",\n".join(json.dumps(c) for c in out) + "\n]")
