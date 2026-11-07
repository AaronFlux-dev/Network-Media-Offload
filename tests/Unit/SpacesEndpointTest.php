<?php

declare(strict_types=1);

namespace NetworkMediaOffload\Tests\Unit;

use NetworkMediaOffload\Storage\SpacesEndpoint;
use PHPUnit\Framework\TestCase;

/**
 * plan/07-OPEN-QUESTIONS.md #56, M7: the region goes into a hostname.
 */
final class SpacesEndpointTest extends TestCase
{
    public function test_real_region_codes_are_accepted(): void
    {
        foreach (['nyc3', 'sfo3', 'ams3', 'sgp1', 'fra1', 'syd1', 'atl1'] as $region) {
            $this->assertTrue(SpacesEndpoint::isValidRegion($region), $region);
        }

        $this->assertSame('https://nyc3.digitaloceanspaces.com', SpacesEndpoint::forRegion('nyc3'));
    }

    public function test_anything_that_could_change_the_host_is_rejected(): void
    {
        foreach (['evil.com/x', 'nyc3.attacker.net#', 'NYC3', 'nyc', 'nyc3 ', '../nyc3', 'nyc3@x'] as $region) {
            $this->assertFalse(SpacesEndpoint::isValidRegion($region), $region);
        }

        $this->expectException(\InvalidArgumentException::class);
        SpacesEndpoint::forRegion('attacker.example/');
    }
}
