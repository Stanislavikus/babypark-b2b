<?php

namespace Tests\Unit\Connectors\Transport\Dns;

use App\Support\Connectors\Transport\Dns\ConnectorDnsResolution;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class ConnectorDnsResolutionTest extends TestCase
{
    #[Test]
    public function interpret_records_rejects_duplicate_terminal_addresses_with_different_ipv6_spellings(): void
    {
        $records = [
            [
                'type' => 'AAAA',
                'ipv6' => '2001:0db8:0000:0000:0000:0000:0000:0001',
            ],
            [
                'type' => 'AAAA',
                'ipv6' => '2001:db8::1',
            ],
        ];

        $result = ConnectorDnsResolution::interpretRecords($records);

        $this->assertSame('error', $result['type']);
        $this->assertSame('invalid_record', $result['reason']);
    }

    #[Test]
    public function resolve_hostname_with_injected_lookup_rejects_duplicate_terminal_addresses(): void
    {
        $result = ConnectorDnsResolution::resolveHostname(
            'dup.example.com',
            static fn (string $absoluteName): array => [
                [
                    'type' => 'AAAA',
                    'host' => 'dup.example.com',
                    'ipv6' => '2001:0db8:0000:0000:0000:0000:0000:0001',
                ],
                [
                    'type' => 'AAAA',
                    'host' => 'dup.example.com',
                    'ipv6' => '2001:db8::1',
                ],
            ],
        );

        $this->assertSame('error', $result['status']);
        $this->assertSame('invalid_record', $result['reason']);
    }

    #[Test]
    public function resolve_hostname_with_injected_lookup_returns_protocol_v1_ok_envelope(): void
    {
        $result = ConnectorDnsResolution::resolveHostname(
            'public.example.com',
            static fn (string $absoluteName): array => [
                [
                    'type' => 'A',
                    'host' => 'public.example.com',
                    'ip' => '93.184.216.34',
                ],
            ],
        );

        $this->assertSame('ok', $result['status']);
        $this->assertSame('public.example.com', $result['requested_hostname']);
        $this->assertSame([], $result['cname_chain']);
        $this->assertSame('93.184.216.34', $result['terminal']['addresses'][0]['address']);
    }

    #[Test]
    public function an_alias_answered_together_with_the_addresses_of_its_target_is_followed(): void
    {
        $target = [['host' => 'cdn.example', 'type' => 'A', 'ip' => '93.184.216.34']];
        $answers = [
            'www.shop.example.' => [...$target, ['host' => 'www.shop.example', 'type' => 'CNAME', 'target' => 'cdn.example']],
            'cdn.example.' => $target,
        ];

        $result = ConnectorDnsResolution::resolveHostname('www.shop.example', static fn (string $name): array => $answers[$name]);

        $this->assertSame('ok', $result['status']);
        $this->assertSame([['owner' => 'www.shop.example', 'target' => 'cdn.example']], $result['cname_chain']);
        $this->assertSame(['owner' => 'cdn.example', 'addresses' => [['family' => 'ipv4', 'address' => '93.184.216.34']]], $result['terminal']);
    }

    #[Test]
    public function an_alias_with_an_address_of_its_own_name_is_still_refused(): void
    {
        $result = ConnectorDnsResolution::resolveHostname('www.shop.example', static fn (): array => [
            ['host' => 'www.shop.example', 'type' => 'CNAME', 'target' => 'cdn.example'],
            ['host' => 'WWW.shop.example', 'type' => 'A', 'ip' => '93.184.216.34'],
        ]);

        $this->assertSame(['error', 'cname_with_address_records'], [$result['status'], $result['reason']]);
    }
}
