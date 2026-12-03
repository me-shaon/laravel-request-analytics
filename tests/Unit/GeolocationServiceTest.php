<?php

declare(strict_types=1);

namespace MeShaon\RequestAnalytics\Tests\Unit;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use MeShaon\RequestAnalytics\Exceptions\GeolocationProviderException;
use MeShaon\RequestAnalytics\Services\GeolocationService;
use MeShaon\RequestAnalytics\Tests\TestCase;
use PHPUnit\Framework\Attributes\Test;

class GeolocationServiceTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Cache::flush();

        config([
            'request-analytics.geolocation.provider' => 'internetdata',
            'request-analytics.geolocation.api_key' => null,
        ]);
    }

    #[Test]
    public function it_looks_up_internetdata_without_a_key(): void
    {
        Http::fake([
            'api.internetdata.io/*' => Http::response(
                file_get_contents(__DIR__.'/../Fixtures/internetdata-8.8.8.8.json'),
                200,
                ['Content-Type' => 'application/json']
            ),
        ]);

        $location = (new GeolocationService)->lookup('8.8.8.8');

        $this->assertSame([
            'country' => 'United States',
            'country_code' => 'US',
            'region' => '',
            'city' => '',
            'latitude' => null,
            'longitude' => null,
            'timezone' => 'America/Los_Angeles',
            'isp' => 'Google LLC',
        ], $location);

        Http::assertSent(fn (Request $request): bool => $request->url() === 'https://api.internetdata.io/8.8.8.8'
            && ! $request->hasHeader('Authorization'));
    }

    #[Test]
    public function it_sends_the_internetdata_key_and_reads_the_city(): void
    {
        config(['request-analytics.geolocation.api_key' => 'test-key']);

        Http::fake([
            'api.internetdata.io/*' => Http::response([
                'ip' => '8.8.8.8',
                'is_bogon' => false,
                'location' => [
                    'country' => 'US',
                    'country_name' => 'United States',
                    'timezone' => 'America/Los_Angeles',
                    'region' => 'California',
                    'region_code' => 'US-CA',
                    'city' => 'Mountain View',
                    'postal_code' => '94040',
                    'latitude' => 37.38605,
                    'longitude' => -122.08385,
                ],
                'asn' => ['asn' => 15169, 'name' => 'Google LLC'],
            ]),
        ]);

        $location = (new GeolocationService)->lookup('8.8.8.8');

        $this->assertSame('Mountain View', $location['city']);
        $this->assertSame('California', $location['region']);
        $this->assertSame(37.38605, $location['latitude']);
        $this->assertSame(-122.08385, $location['longitude']);

        Http::assertSent(fn (Request $request): bool => $request->header('Authorization') === ['Bearer test-key']);
    }

    #[Test]
    public function it_returns_no_coordinates_when_internetdata_answers_zero_and_zero(): void
    {
        Http::fake([
            'api.internetdata.io/*' => Http::response([
                'is_bogon' => false,
                'location' => [
                    'country' => 'GB',
                    'country_name' => 'United Kingdom',
                    'timezone' => 'Europe/London',
                    'city' => '',
                    'latitude' => 0,
                    'longitude' => 0,
                ],
            ]),
        ]);

        $location = (new GeolocationService)->lookup('81.2.69.160');

        $this->assertSame('GB', $location['country_code']);
        $this->assertNull($location['latitude']);
        $this->assertNull($location['longitude']);
    }

    #[Test]
    public function it_returns_the_default_location_for_an_internetdata_bogon(): void
    {
        Http::fake([
            'api.internetdata.io/*' => Http::response([
                'ip' => '100.64.0.1',
                'is_bogon' => true,
                'location' => ['country' => '', 'country_name' => '', 'timezone' => ''],
                'asn' => ['asn' => 0, 'name' => ''],
            ]),
        ]);

        $location = (new GeolocationService)->lookup('100.64.0.1');

        $this->assertSame('', $location['country']);
        $this->assertSame('', $location['country_code']);
        $this->assertNull($location['latitude']);
    }

    #[Test]
    public function it_returns_the_default_location_when_internetdata_refuses(): void
    {
        Http::fake(['api.internetdata.io/*' => Http::response('', 429)]);

        $location = (new GeolocationService)->lookup('8.8.8.8');

        $this->assertSame('', $location['country_code']);
        $this->assertNull($location['longitude']);
    }

    #[Test]
    public function it_throws_a_provider_exception_when_internetdata_is_unreachable(): void
    {
        Http::fake(fn () => throw new ConnectionException('timeout'));

        $this->expectException(GeolocationProviderException::class);

        (new GeolocationService)->lookup('8.8.8.8');
    }

    #[Test]
    public function it_does_not_call_internetdata_for_a_local_ip(): void
    {
        Http::fake();

        $location = (new GeolocationService)->lookup('192.168.1.10');

        $this->assertSame('', $location['country']);
        Http::assertNothingSent();
    }
}
