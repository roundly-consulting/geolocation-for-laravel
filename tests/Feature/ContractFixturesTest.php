<?php

declare(strict_types=1);

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Sleep;
use RoundlyConsulting\Geolocation\DataTransferObjects\BoundingBox;
use RoundlyConsulting\Geolocation\DataTransferObjects\Coordinates;
use RoundlyConsulting\Geolocation\DataTransferObjects\Distance;
use RoundlyConsulting\Geolocation\DataTransferObjects\DistanceQuery;
use RoundlyConsulting\Geolocation\DataTransferObjects\GeolocationQuery;
use RoundlyConsulting\Geolocation\DataTransferObjects\Location;
use RoundlyConsulting\Geolocation\Enum\DistanceType;
use RoundlyConsulting\Geolocation\Enum\GeolocationType;
use RoundlyConsulting\Geolocation\Exceptions\DatabaseNotFoundException;
use RoundlyConsulting\Geolocation\Exceptions\DatabaseUpdateException;
use RoundlyConsulting\Geolocation\Exceptions\GeolocationException;
use RoundlyConsulting\Geolocation\Exceptions\InvalidCoordinatesException;
use RoundlyConsulting\Geolocation\Exceptions\InvalidDatabaseException;
use RoundlyConsulting\Geolocation\Exceptions\ProviderUnavailableException;
use RoundlyConsulting\Geolocation\Exceptions\RateLimitExceededException;
use RoundlyConsulting\Geolocation\Exceptions\UnknownProviderException;
use RoundlyConsulting\Geolocation\MaxMind\Reader;
use RoundlyConsulting\Geolocation\Providers\GoogleProvider;
use RoundlyConsulting\Geolocation\Providers\IP2LocationProvider;
use RoundlyConsulting\Geolocation\Providers\IpInfoProvider;
use RoundlyConsulting\Geolocation\Providers\MaxMindWebServiceProvider;
use RoundlyConsulting\Geolocation\Rules\CoordinatesRule;
use RoundlyConsulting\Geolocation\Support\Decimal;
use RoundlyConsulting\Geolocation\Support\Redactor;

/*
 * The contract fixtures the Rust twin (geolocation-for-rust-laravel) copies byte-identical: the
 * geometry (distance, bearing, midpoint, bounding box, near, within, contains), the JSON wire
 * form of every DTO and its cache read-back, PHP's float strings and cache keys, every
 * provider's request and response mapping, the Routes API tiling, the MaxMind reader's decoded
 * records, every exception message and the redactor, and the coordinates rule. Run with
 * GEOLOCATION_WRITE_CONTRACT=1 to rewrite them.
 */

function geolocationContract(string $name, string $actual): void
{
    $path = __DIR__.'/../Fixtures/contract/'.$name;

    if (getenv('GEOLOCATION_WRITE_CONTRACT') === '1') {
        @mkdir(dirname($path), 0777, true);
        file_put_contents($path, $actual);
    }

    expect($actual)->toBe((string) file_get_contents($path), "contract fixture [{$name}]");
}

/**
 * As geolocationContract(), for trigonometry: sin, cos, atan2 and friends come from the platform's
 * libm, which may differ in the last bit between macOS and glibc, so numbers (bare or inside a
 * JSON string) match within a relative 1e-12 and everything else exactly.
 *
 * @param  array<mixed>  $actual
 */
function geolocationContractClose(string $name, array $actual): void
{
    $path = __DIR__.'/../Fixtures/contract/'.$name;

    if (getenv('GEOLOCATION_WRITE_CONTRACT') === '1') {
        @mkdir(dirname($path), 0777, true);
        file_put_contents($path, geolocationContractJson($actual));
    }

    $expected = json_decode((string) file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);

    expect(geolocationContractMatches($expected, json_decode(geolocationContractJson($actual), true, flags: JSON_THROW_ON_ERROR)))
        ->toBeTrue("contract fixture [{$name}]");
}

function geolocationContractMatches(mixed $expected, mixed $actual): bool
{
    if (is_array($expected) && is_array($actual)) {
        if (array_keys($expected) !== array_keys($actual)) {
            return false;
        }

        foreach ($expected as $key => $value) {
            if (! geolocationContractMatches($value, $actual[$key])) {
                return false;
            }
        }

        return true;
    }

    if (is_string($expected) && is_string($actual) && $expected !== $actual) {
        $decodedExpected = json_decode($expected, true);
        $decodedActual = json_decode($actual, true);

        return $decodedExpected !== null && $decodedActual !== null && ! is_string($decodedExpected)
            && geolocationContractMatches($decodedExpected, $decodedActual);
    }

    if ((is_int($expected) || is_float($expected)) && (is_int($actual) || is_float($actual))) {
        $difference = abs((float) $expected - (float) $actual);

        return $difference <= 1e-12 || $difference <= 1e-12 * max(abs((float) $expected), abs((float) $actual));
    }

    return $expected === $actual;
}

/** @param array<mixed> $value */
function geolocationContractJson(array $value): string
{
    return json_encode($value, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)."\n";
}

/**
 * A float written as text both twins parse the same way; NAN and the infinities by name.
 */
function geolocationContractNumber(float $value): string
{
    return match (true) {
        is_nan($value) => 'NAN',
        $value === INF => 'INF',
        $value === -INF => '-INF',
        default => json_encode($value, JSON_THROW_ON_ERROR),
    };
}

function geolocationContractFloat(string $text): float
{
    return match ($text) {
        'NAN' => NAN,
        'INF' => INF,
        '-INF' => -INF,
        default => (float) $text,
    };
}

/**
 * The outcome of a call: its JSON, or the exception's message.
 *
 * @return array{json?: string, error?: string}
 */
function geolocationContractOutcome(Closure $call): array
{
    try {
        $result = $call();
    } catch (GeolocationException $e) {
        return ['error' => $e->getMessage()];
    }

    return ['json' => json_encode($result, JSON_THROW_ON_ERROR)];
}

it('pins the geometry', function (): void {
    $points = [
        ['0', '0'], ['48.1486', '17.1077'], ['50.0755', '14.4378'], ['90', '0'], ['-90', '0'],
        ['89.9999', '179.9999'], ['0', '180'], ['0', '-180'], ['0', '179.5'], ['-10', '-179.5'],
        ['-33.8688', '151.2093'], ['40.7128', '-74.006'], ['1.0e-5', '1.0e-5'], ['-0.0', '-0.0'],
        ['45', '90'], ['10', '10'],
    ];
    $point = static fn (array $pair): Coordinates => new Coordinates(geolocationContractFloat($pair[0]), geolocationContractFloat($pair[1]));

    $pairs = [];

    foreach ($points as $from) {
        foreach ($points as $to) {
            $a = $point($from);
            $b = $point($to);
            $pairs[] = [
                'from' => $from,
                'to' => $to,
                'distance' => json_encode($a->distanceTo($b), JSON_THROW_ON_ERROR),
                'bearing' => json_encode($a->bearingTo($b), JSON_THROW_ON_ERROR),
                'midpoint' => json_encode($a->midpointTo($b), JSON_THROW_ON_ERROR),
                'near_1000' => $a->near($b, 1000.0),
            ];
        }
    }

    $radii = ['0', '0.001', '1', '10', '100', '1000', '5000', '20015', '1.0e9', '-5', 'INF', 'NAN'];
    $probes = [['0', '0'], ['48.1486', '17.1077'], ['89.99', '0'], ['0', '179.9'], ['0', '-179.9'], ['-89.99', '100']];
    $boxes = [];

    foreach ($points as $center) {
        foreach ($radii as $radius) {
            $box = geolocationContractOutcome(fn (): BoundingBox => $point($center)->boundingBox(geolocationContractFloat($radius)));
            $entry = ['center' => $center, 'radius' => $radius] + $box;

            if (isset($box['json'])) {
                $built = $point($center)->boundingBox(geolocationContractFloat($radius));
                $entry['crosses'] = $built->crossesAntimeridian();
                $entry['contains'] = array_map(static fn (array $probe): bool => $built->contains($point($probe)), $probes);
            }

            $boxes[] = $entry;
        }
    }

    $polygons = [
        'square' => [['48', '17'], ['48', '18'], ['49', '18'], ['49', '17']],
        'antimeridian' => [['10', '170'], ['10', '-170'], ['-10', '-170'], ['-10', '170']],
        'triangle' => [['0', '0'], ['10', '5'], ['0', '10']],
        'closed' => [['0', '0'], ['0', '10'], ['10', '10'], ['10', '0'], ['0', '0']],
        'line' => [['0', '0'], ['10', '10']],
    ];
    $insides = [['48.5', '17.5'], ['48.5', '18.5'], ['0', '180'], ['0', '-175'], ['0', '175'], ['0', '160'], ['2', '5'], ['5', '5'], ['0', '0'], ['10', '5']];
    $within = [];

    foreach ($polygons as $name => $vertices) {
        $ring = array_map($point, $vertices);

        foreach ($insides as $inside) {
            $within[] = ['polygon' => $name, 'point' => $inside, 'within' => $point($inside)->within($ring)];
        }
    }

    $construct = [];

    foreach ([['91', '0'], ['-91', '0'], ['0', '181'], ['0', '-181.5'], ['NAN', '0'], ['0', 'NAN'], ['INF', '0'], ['0', '-INF'], ['90', '180'], ['-90', '-180'], ['90.000000001', '0']] as $pair) {
        $construct[] = ['input' => $pair] + geolocationContractOutcome(fn (): Coordinates => $point($pair));
    }

    geolocationContractClose('geometry.json', [
        'polygons' => $polygons,
        'probes' => $probes,
        'pairs' => $pairs,
        'boxes' => $boxes,
        'within' => $within,
        'construct' => $construct,
    ]);
});

it('pins the wire form of every dto and its cache read-back', function (): void {
    $location = new Location('Žilina, Slovakia / "SK"', 'Hlavná 1', 'Žilina', 'SK', 49.2231, 18.7394, GeolocationType::Geolocation, 'Žilinský kraj', '010 01', 'Europe/Bratislava');
    $encode = [
        ['kind' => 'coordinates', 'input' => ['48.0', '-0.0']],
        ['kind' => 'coordinates', 'input' => ['1.0e-5', '0.30000000000000004']],
        ['kind' => 'coordinates', 'input' => ['-90', '180']],
        ['kind' => 'bounding_box', 'input' => ['-1.5', '179.5', '1.5', '-179.5']],
        ['kind' => 'location', 'input' => $location->toArray()],
        ['kind' => 'location', 'input' => (new Location('', '', '', '', 0.0, 0.0, GeolocationType::Ip))->toArray()],
        ['kind' => 'location', 'input' => (new Location('Default', '', '', 'SK', 48.0, 17.0, GeolocationType::Default))->toArray()],
        ['kind' => 'distance', 'input' => (new Distance('133 km', 133000, '1 hour 30 mins', 5400, DistanceType::Driving))->toArray()],
        ['kind' => 'distance', 'input' => (new Distance('0 m', 0, '0 s', 0, DistanceType::Walking))->toArray()],
    ];

    foreach ($encode as $index => $case) {
        $input = $case['input'];
        $value = match ($case['kind']) {
            'coordinates' => new Coordinates(geolocationContractFloat($input[0]), geolocationContractFloat($input[1])),
            'bounding_box' => new BoundingBox(
                new Coordinates(geolocationContractFloat($input[0]), geolocationContractFloat($input[1])),
                new Coordinates(geolocationContractFloat($input[2]), geolocationContractFloat($input[3])),
            ),
            'location' => Location::tryFromArray($input),
            default => Distance::tryFromArray($input),
        };
        $encode[$index]['json'] = json_encode($value, JSON_THROW_ON_ERROR);
        $encode[$index]['json_unescaped'] = json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $encode[$index]['pretty'] = json_encode($value, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
    }

    $valid = '"humanReadable":"Bratislava","street":"","city":"Bratislava","region":"","postalCode":"","countryIsoCode":"SK"';
    $locations = [
        '{'.$valid.',"latitude":48.14,"longitude":17.1,"timezone":"","type":"IP"}',
        '{'.$valid.',"latitude":"48.14","longitude":" 17","timezone":"","type":"Geolocation"}',
        '{'.$valid.',"latitude":48,"longitude":17,"timezone":"Europe/Bratislava","type":"Default"}',
        '{'.$valid.',"latitude":"1e3","longitude":"0x1A","timezone":"","type":"IP"}',
        '{'.$valid.',"latitude":true,"longitude":1,"timezone":"","type":"IP"}',
        '{'.$valid.',"latitude":48,"longitude":17,"timezone":null,"type":"IP"}',
        '{'.$valid.',"latitude":48,"longitude":17,"timezone":"","type":"Ip"}',
        '{'.$valid.',"latitude":48,"longitude":17,"timezone":""}',
        '{"humanReadable":7,"street":"","city":"","region":"","postalCode":"","countryIsoCode":"","latitude":1,"longitude":1,"timezone":"","type":"IP"}',
        '[]',
        '"Bratislava"',
        'null',
    ];
    $distances = [
        '{"humanReadableDistance":"1 km","distanceInMeters":1000,"humanReadableDuration":"1 min","durationInSeconds":60,"type":"Walking"}',
        '{"humanReadableDistance":"1 km","distanceInMeters":1000.0,"humanReadableDuration":"1 min","durationInSeconds":60,"type":"Walking"}',
        '{"humanReadableDistance":"1 km","distanceInMeters":"1000","humanReadableDuration":"1 min","durationInSeconds":60,"type":"Walking"}',
        '{"humanReadableDistance":"1 km","distanceInMeters":1000,"humanReadableDuration":"1 min","durationInSeconds":60,"type":"Cycling"}',
        '{"humanReadableDistance":null,"distanceInMeters":1000,"humanReadableDuration":"1 min","durationInSeconds":60,"type":"Driving"}',
        '{"distanceInMeters":1000}',
    ];
    $readBack = static fn (string $payload, Closure $read): array => [
        'payload' => $payload,
        'result' => ($built = $read(json_decode($payload, true))) === null ? null : json_encode($built, JSON_THROW_ON_ERROR),
    ];

    geolocationContract('wire.json', geolocationContractJson([
        'encode' => $encode,
        'locations' => array_map(static fn (string $payload): array => $readBack($payload, Location::tryFromArray(...)), $locations),
        'distances' => array_map(static fn (string $payload): array => $readBack($payload, Distance::tryFromArray(...)), $distances),
        'empty' => [
            ['input' => (new Location('', '', '', '', 0.0, 0.0, GeolocationType::Ip, timezone: 'UTC'))->toArray(), 'empty' => true],
            ['input' => (new Location(' ', '', '', '', -0.0, 0.0, GeolocationType::Ip))->toArray(), 'empty' => true],
            ['input' => (new Location('', '', '', 'SK', 0.0, 0.0, GeolocationType::Ip))->toArray(), 'empty' => false],
            ['input' => (new Location('', '', '', '', 0.0, 1.0e-9, GeolocationType::Ip))->toArray(), 'empty' => false],
        ],
    ]));
});

it('pins php float strings, cache keys and ip validation', function (): void {
    $floats = [
        '0.0', '-0.0', '1.0', '48.0', '0.1', '0.30000000000000004', '1.0e-5', '-1.0e-5', '1.0e-13', '-1.0e-13',
        '0.0001', '0.00012345', '1.2345678901234568e17', '1.0e15', '1.0e14', '99999999999999.99',
        '17.10674000000001', '48.14816', '179.99999999999997', '0.3333333333333333', '-123.456', '1.0e25',
        '5.0e-324', '1.7976931348623157e308', '123456.78901234567', '-89.99999999999999', '1.5e-7',
    ];

    $strings = array_map(static fn (string $text): array => [
        'input' => $text,
        'string' => (string) (float) $text,
        'decimal' => Decimal::format((float) $text),
        'json' => json_encode((float) $text, JSON_THROW_ON_ERROR),
    ], $floats);

    $queries = [
        GeolocationQuery::forIp('8.8.8.8'),
        GeolocationQuery::forAddress('Hlavná 1, Žilina'),
        GeolocationQuery::forCoordinates(new Coordinates(48.0, 1.0e-5)),
        GeolocationQuery::forCoordinates(new Coordinates(0.30000000000000004, -0.0)),
        new GeolocationQuery,
        new GeolocationQuery('1.1.1.1', 1.5, null, 'x'),
    ];
    $distanceQueries = [
        DistanceQuery::between(new Coordinates(48.1486, 17.1077), new Coordinates(50.0755, 14.4378)),
        DistanceQuery::between(new Coordinates(0.0, -0.0), new Coordinates(1.0e-5, 180.0), DistanceType::Walking),
    ];

    $ips = [
        '8.8.8.8', '0.0.0.0', '255.255.255.255', '256.1.1.1', '01.1.1.1', '1.1.1', '1.1.1.1 ', ' 1.1.1.1',
        '::1', '::', '2001:db8::1', '::ffff:1.2.3.4', 'fe80::1%eth0', '2001:db8::g', '1:2:3:4:5:6:7:8',
        '1:2:3:4:5:6:7:8:9', '[::1]', 'localhost', '', '1.1.1.1/24', '::ffff:01.2.3.4', '2001:DB8::1',
    ];

    geolocationContract('strings.json', geolocationContractJson([
        'floats' => $strings,
        'pairs' => [
            ['latitude' => '1.0e-5', 'longitude' => '-1.0e-13', 'pair' => Decimal::pair(1.0e-5, -1.0e-13)],
            ['latitude' => '48.14816', 'longitude' => '17.10674000000001', 'pair' => Decimal::pair(48.14816, 17.10674000000001)],
        ],
        'location_keys' => array_map(static fn (GeolocationQuery $query): array => [
            'ip' => $query->ipAddress,
            'latitude' => $query->latitude === null ? null : geolocationContractNumber($query->latitude),
            'longitude' => $query->longitude === null ? null : geolocationContractNumber($query->longitude),
            'address' => $query->address,
            'hash' => $query->cacheKey(),
        ], $queries),
        'distance_keys' => array_map(static fn (DistanceQuery $query): array => [
            'from' => [geolocationContractNumber($query->fromLatitude), geolocationContractNumber($query->fromLongitude)],
            'to' => [geolocationContractNumber($query->toLatitude), geolocationContractNumber($query->toLongitude)],
            'type' => $query->type->value,
            'hash' => $query->cacheKey(),
        ], $distanceQueries),
        'ips' => array_map(static fn (string $ip): array => ['ip' => $ip, 'valid' => filter_var($ip, FILTER_VALIDATE_IP) !== false], $ips),
    ]));
});

it('pins every provider request and response mapping', function (): void {
    Sleep::fake();

    $scenarios = require __DIR__.'/../Fixtures/contract-scenarios.php';
    $pristine = config('geolocation.services');
    $results = [];

    foreach ($scenarios as $name => $scenario) {
        config()->set('geolocation.services', array_replace_recursive($pristine, $scenario['config'] ?? []));
        Http::swap(new HttpFactory);

        foreach (['ipinfo', 'google', 'ip2location', 'maxmind_web'] as $service) {
            config()->set("geolocation.services.{$service}.rate_limits.enabled", false);
            config()->set("geolocation.services.{$service}.retry", 0);
        }

        $responses = $scenario['responses'];
        Http::fake(static function (Request $request) use (&$responses) {
            $next = array_shift($responses);

            if ($next === 'connection') {
                throw new ConnectionException('cURL error 7: Failed to connect for '.$request->url());
            }

            return Http::response($next['body'], $next['status'] ?? 200, ['Content-Type' => 'application/json']);
        });

        $provider = match ($scenario['provider']) {
            'ipinfo' => new IpInfoProvider,
            'ip2location' => new IP2LocationProvider,
            'maxmind_web' => new MaxMindWebServiceProvider,
            default => new GoogleProvider,
        };
        $call = $scenario['call'];

        try {
            $result = match ($call['kind']) {
                'locate' => $provider->locate(new GeolocationQuery(
                    $call['ip'] ?? null,
                    isset($call['latitude']) ? (float) $call['latitude'] : null,
                    isset($call['longitude']) ? (float) $call['longitude'] : null,
                    $call['address'] ?? null,
                )),
                'distance' => $provider->distance(new DistanceQuery((float) $call['from'][0], (float) $call['from'][1], (float) $call['to'][0], (float) $call['to'][1], DistanceType::from($call['type']))),
                default => $provider->distanceMatrix(
                    array_map(static fn (array $pair): Coordinates => new Coordinates((float) $pair[0], (float) $pair[1]), $call['origins']),
                    array_map(static fn (array $pair): Coordinates => new Coordinates((float) $pair[0], (float) $pair[1]), $call['destinations']),
                    DistanceType::from($call['type']),
                )->rows,
            };
            $outcome = ['result' => $result === null ? null : json_encode($result, JSON_THROW_ON_ERROR)];
        } catch (ProviderUnavailableException $e) {
            $outcome = ['unavailable' => $e->getMessage()];
        } catch (ErrorException|TypeError $e) {
            // A warning Laravel turns into an exception (or a type error): the lookup aborts.
            $outcome = ['malformed' => true];
        }

        $requests = array_map(static function (array $pair): array {
            /** @var Request $request */
            [$request] = $pair;
            $headers = [];

            foreach (['Accept', 'Authorization', 'Content-Type', 'X-Goog-Api-Key', 'X-Goog-FieldMask'] as $header) {
                if ($request->hasHeader($header)) {
                    $headers[strtolower($header)] = $request->header($header)[0];
                }
            }

            return [
                'method' => $request->method(),
                'url' => $request->url(),
                'headers' => $headers,
                'body' => $request->method() === 'GET' ? null : $request->body(),
            ];
        }, Http::recorded()->all());

        $results[] = [
            'name' => $name,
            'provider' => $scenario['provider'],
            'config' => $scenario['config'] ?? [],
            'call' => $call,
            'responses' => $scenario['responses'],
            'requests' => $requests,
        ] + $outcome;
    }

    geolocationContract('providers.json', geolocationContractJson($results));
});

it('pins the routes api tiling', function (): void {
    $tile = new ReflectionMethod(GoogleProvider::class, 'tileSize');
    $shapes = [[1, 1], [1, 625], [1, 626], [25, 25], [26, 25], [30, 30], [625, 1], [626, 1], [2000, 3], [3, 2000], [100, 100], [7, 90], [50, 13]];

    geolocationContract('tiles.json', geolocationContractJson(array_map(static fn (array $shape): array => [
        'origins' => $shape[0],
        'destinations' => $shape[1],
        'tile' => $tile->invoke(new GoogleProvider, $shape[0], $shape[1]),
    ], $shapes)));
});

it('pins the maxmind reader', function (): void {
    $databases = [
        'GeoIP2-City-Test.mmdb' => ['2.125.160.216', '81.2.69.142', '216.160.83.56', '89.160.20.112', '10.10.10.10', '::ffff:81.2.69.142', '2001:218::1', '2a02:cf40::1', '175.16.199.0'],
        'MaxMind-DB-test-decoder.mmdb' => ['::1.1.1.0', '::1.1.1.1', '::1.1.1.2', '::1.1.1.3', '::0.0.0.0', '1.1.1.0', '::2.2.0.0'],
        'MaxMind-DB-test-ipv4-24.mmdb' => ['1.1.1.1', '1.1.1.3', '1.1.1.32', '255.255.255.255', '::1', '1.1.1.15'],
        'MaxMind-DB-test-ipv6-32.mmdb' => ['::1:ffff:ffff', '::2:0:40', '::2:0:50', '1.1.1.1', '::0:0:0:1', '::2:0:58'],
    ];
    // Bytes that are not UTF-8 (the decoder database's `bytes` field) cannot be JSON-encoded,
    // so both twins write them as hex.
    $normalise = static function (mixed $value) use (&$normalise): mixed {
        if (is_array($value)) {
            return array_map($normalise, $value);
        }

        return is_string($value) && preg_match('//u', $value) !== 1 ? 'hex:'.bin2hex($value) : $value;
    };
    $out = [];

    foreach ($databases as $file => $ips) {
        $reader = new Reader(__DIR__.'/../Fixtures/test-data/'.$file);
        $metadata = $reader->metadata();
        $records = [];

        foreach ($ips as $ip) {
            $record = $reader->get($ip);
            $records[] = ['ip' => $ip, 'record' => $record === null ? null : json_encode($normalise($record), JSON_THROW_ON_ERROR)];
        }

        $out[] = [
            'file' => $file,
            'metadata' => [
                'node_count' => $metadata->nodeCount,
                'record_size' => $metadata->recordSize,
                'ip_version' => $metadata->ipVersion,
                'database_type' => $metadata->databaseType,
                'node_byte_size' => $metadata->nodeByteSize,
                'search_tree_size' => $metadata->searchTreeSize,
            ],
            'records' => $records,
        ];
    }

    geolocationContract('mmdb.json', geolocationContractJson($out));
});

it('pins every exception message and the redactor', function (): void {
    $retry = RateLimitExceededException::for('ipinfo', 3);
    $messages = [
        'latitude' => InvalidCoordinatesException::latitude(91.0)->getMessage(),
        'latitude_fraction' => InvalidCoordinatesException::latitude(-90.5)->getMessage(),
        'latitude_nan' => InvalidCoordinatesException::latitude(NAN)->getMessage(),
        'longitude' => InvalidCoordinatesException::longitude(-181.5)->getMessage(),
        'longitude_inf' => InvalidCoordinatesException::longitude(INF)->getMessage(),
        'unknown_provider' => UnknownProviderException::named('nominatim')->getMessage(),
        'unavailable' => ProviderUnavailableException::for('google', new ConnectionException('cURL error 28: timed out for https://maps.googleapis.com/maps/api/geocode/json?key=S3CR%2FT&address=x'), ['S3CR/T'])->getMessage(),
        'rejected' => ProviderUnavailableException::rejected('google', 'REQUEST_DENIED: The provided API key S3CR/T is invalid.', ['S3CR/T'])->getMessage(),
        'rate_limit' => $retry->getMessage(),
        'rate_limit_retry_after' => (string) $retry->retryAfterSeconds(),
        'database_path_unset' => DatabaseNotFoundException::forPath(null)->getMessage(),
        'database_path' => DatabaseNotFoundException::forPath('/srv/GeoLite2-City.mmdb')->getMessage(),
        'database_missing_unset' => DatabaseNotFoundException::missing('')->getMessage(),
        'database_missing' => DatabaseNotFoundException::missing('/srv/GeoLite2-City.mmdb')->getMessage(),
        'license_key' => DatabaseUpdateException::missingLicenseKey()->getMessage(),
        'destination' => DatabaseUpdateException::missingPath()->getMessage(),
        'download_failed' => DatabaseUpdateException::downloadFailed(new RuntimeException('HTTP 401 for https://download.maxmind.com/app/geoip_download?edition_id=GeoLite2-City&license_key=abc123&suffix=tar.gz'), ['abc123'])->getMessage(),
        'unpack_failed' => DatabaseUpdateException::unpackFailed(new RuntimeException('The downloaded archive is not valid gzip data.'))->getMessage(),
        'no_member' => DatabaseUpdateException::unpackFailed(new RuntimeException('No .mmdb file was found inside the [GeoLite2-City] archive.'))->getMessage(),
        'metadata' => InvalidDatabaseException::missingMetadata()->getMessage(),
        'truncated' => InvalidDatabaseException::truncated()->getMessage(),
        'malformed' => InvalidDatabaseException::malformed('unknown data type [13]')->getMessage(),
    ];

    $redactions = [];

    foreach ([
        ['GET https://x.test/?key=AbC&ip=1', []],
        ['GET https://x.test/?KEY=AbC&Api_Key=z#frag', []],
        ['https://x.test/?license_key=l1&token=t&access_token=a b', []],
        ['https://x.test/?monkey=1&key=', []],
        ['token=abc', []],
        ['?token=abc&key=def', []],
        ['the secret a b+c/d leaked as a%20b%2Bc%2Fd and a+b%2Bc%2Fd', ['a b+c/d']],
        ['nothing to hide', ['', null, 'absent']],
        ['header X-Goog-Api-Key: GOOGLE-SECRET failed', ['GOOGLE-SECRET']],
    ] as [$message, $secrets]) {
        $redactions[] = ['message' => $message, 'secrets' => $secrets, 'redacted' => Redactor::redact($message, $secrets)];
    }

    geolocationContract('errors.json', geolocationContractJson(['messages' => $messages, 'redactions' => $redactions]));
});

it('pins the coordinates rule', function (): void {
    $values = [
        '"48.1,17.1"', '" 48.1 , 17.1 "', '"91,0"', '"-90,-180"', '"abc,1"', '"1e1,0"', '"0x1A,0"', '"48.1"',
        '"1,2,3"', '"1,"', '",1"', '[48.1,17.1]', '["48.1","17.1"]', '{"latitude":48.1,"longitude":17.1}',
        '{"lat":"48.1","lng":"17.1"}', '{"lat":48.1,"lon":17.1}', '{"latitude":true,"longitude":1}', '[null,1]',
        '[1]', '{"0":10,"1":20}', '48.1', 'true', '{"latitude":95,"longitude":0}', '{"lat":0,"lng":181}',
        '{"latitude":"","longitude":"1"}', '"90,180"', '"-0,-0"', '{"lat":1,"longitude":2}',
    ];

    geolocationContract('rules.json', geolocationContractJson(array_map(static function (string $json): array {
        $validator = Validator::make(['point' => json_decode($json, true)], ['point' => [new CoordinatesRule]]);

        return ['value' => $json, 'passes' => $validator->passes()];
    }, $values)));
});
