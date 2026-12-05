<?php

declare(strict_types=1);

/*
 * The provider scenarios ContractFixturesTest runs to write providers.json: a provider, the
 * config it runs with, the call, and the responses the faked HTTP client answers with in turn
 * ('connection' fails the request as a refused connection does). Every value is plain data, so
 * the Rust twin replays the same scenarios from the fixture.
 */

$route = static fn (int $origin, int $destination, mixed $meters, mixed $duration, ?array $localized = null, string $condition = 'ROUTE_EXISTS', array $status = []): array => array_filter([
    'originIndex' => $origin,
    'destinationIndex' => $destination,
    'status' => $status,
    'distanceMeters' => $meters,
    'duration' => $duration,
    'condition' => $condition,
    'localizedValues' => $localized,
], static fn (mixed $value): bool => $value !== null);

$localized = ['distance' => ['text' => '133 km'], 'duration' => ['text' => '1 hour 30 mins'], 'staticDuration' => ['text' => '1 hour 30 mins']];

$googleResult = [
    'formatted_address' => 'Hlavná 1, 010 01 Žilina, Slovakia',
    'address_components' => [
        ['long_name' => '1', 'short_name' => '1', 'types' => ['street_number']],
        ['long_name' => 'Hlavná', 'short_name' => 'Hlavná', 'types' => ['route']],
        ['long_name' => 'Žilina', 'short_name' => 'ZA', 'types' => ['locality', 'political']],
        ['long_name' => 'Žilinský kraj', 'short_name' => 'ZI', 'types' => ['administrative_area_level_1', 'political']],
        ['long_name' => 'Slovakia', 'short_name' => 'SK', 'types' => ['country', 'political']],
        ['long_name' => '010 01', 'short_name' => '010 01', 'types' => ['postal_code']],
    ],
    'geometry' => ['location' => ['lat' => 49.2231, 'lng' => 18.7394]],
];

$ipinfo = ['ip' => '8.8.8.8', 'city' => 'Mountain View', 'region' => 'California', 'country' => 'US', 'loc' => '37.4056,-122.0775', 'postal' => '94043', 'timezone' => 'America/Los_Angeles'];

$ip2location = ['ip' => '8.8.8.8', 'country_code' => 'US', 'country_name' => 'United States of America', 'region_name' => 'California', 'city_name' => 'Mountain View', 'latitude' => 37.38605, 'longitude' => -122.08385, 'zip_code' => '94035', 'time_zone' => '-07:00', 'asn' => '15169'];

$maxmind = [
    'city' => ['geoname_id' => 5375480, 'names' => ['en' => 'Mountain View', 'de' => 'Mountain View']],
    'country' => ['iso_code' => 'US', 'names' => ['en' => 'United States']],
    'location' => ['latitude' => 37.386, 'longitude' => -122.0838, 'time_zone' => 'America/Los_Angeles', 'accuracy_radius' => 1000],
    'postal' => ['code' => '94035'],
    'subdivisions' => [['iso_code' => 'CA', 'names' => ['en' => 'California']]],
];

$maxmindConfig = ['maxmind_web' => ['enabled' => true, 'account_id' => '12345', 'license_key' => 'mm-license']];

return [
    // IPinfo
    'ipinfo_anonymous' => ['provider' => 'ipinfo', 'call' => ['kind' => 'locate', 'ip' => '8.8.8.8'], 'responses' => [['body' => $ipinfo]]],
    'ipinfo_token' => ['provider' => 'ipinfo', 'config' => ['ipinfo' => ['token' => 'ipinfo-token', 'url' => 'https://ipinfo.example/v1/']], 'call' => ['kind' => 'locate', 'ip' => '2001:4860:4860::8888'], 'responses' => [['body' => $ipinfo]]],
    'ipinfo_city_only' => ['provider' => 'ipinfo', 'call' => ['kind' => 'locate', 'ip' => '8.8.8.8'], 'responses' => [['body' => ['city' => 'Brno', 'loc' => '49.1951,16.6068']]]],
    'ipinfo_loose_types' => ['provider' => 'ipinfo', 'call' => ['kind' => 'locate', 'ip' => '8.8.8.8'], 'responses' => [['body' => ['city' => 123, 'region' => null, 'country' => true, 'loc' => '48.1abc, 17.1', 'postal' => 1.5, 'timezone' => false]]]],
    'ipinfo_array_field' => ['provider' => 'ipinfo', 'call' => ['kind' => 'locate', 'ip' => '8.8.8.8'], 'responses' => [['body' => ['country' => ['US'], 'loc' => '1,2']]]],
    'ipinfo_no_loc' => ['provider' => 'ipinfo', 'call' => ['kind' => 'locate', 'ip' => '10.0.0.1'], 'responses' => [['body' => ['ip' => '10.0.0.1', 'bogon' => true]]]],
    'ipinfo_loc_without_comma' => ['provider' => 'ipinfo', 'call' => ['kind' => 'locate', 'ip' => '8.8.8.8'], 'responses' => [['body' => ['loc' => '37.4']]]],
    'ipinfo_extra_parts' => ['provider' => 'ipinfo', 'call' => ['kind' => 'locate', 'ip' => '8.8.8.8'], 'responses' => [['body' => ['city' => 'X', 'loc' => '1,2,3']]]],
    'ipinfo_not_json' => ['provider' => 'ipinfo', 'call' => ['kind' => 'locate', 'ip' => '8.8.8.8'], 'responses' => [['body' => '<html>nope</html>']]],
    'ipinfo_429' => ['provider' => 'ipinfo', 'call' => ['kind' => 'locate', 'ip' => '8.8.8.8'], 'responses' => [['body' => ['error' => 'rate'], 'status' => 429]]],
    'ipinfo_bad_ip' => ['provider' => 'ipinfo', 'call' => ['kind' => 'locate', 'ip' => '8.8.8'], 'responses' => []],
    'ipinfo_address_only' => ['provider' => 'ipinfo', 'call' => ['kind' => 'locate', 'address' => 'Main St'], 'responses' => []],
    'ipinfo_connection' => ['provider' => 'ipinfo', 'config' => ['ipinfo' => ['token' => 'ipinfo-token']], 'call' => ['kind' => 'locate', 'ip' => '8.8.8.8'], 'responses' => ['connection']],

    // IP2Location.io
    'ip2location_keyless' => ['provider' => 'ip2location', 'call' => ['kind' => 'locate', 'ip' => '8.8.8.8'], 'responses' => [['body' => $ip2location]]],
    'ip2location_key' => ['provider' => 'ip2location', 'config' => ['ip2location' => ['key' => 'ip2-key/+ x']], 'call' => ['kind' => 'locate', 'ip' => '::ffff:8.8.8.8'], 'responses' => [['body' => $ip2location]]],
    'ip2location_dashes' => ['provider' => 'ip2location', 'call' => ['kind' => 'locate', 'ip' => '8.8.8.8'], 'responses' => [['body' => ['country_code' => 'US', 'region_name' => '-', 'city_name' => '-', 'latitude' => '37.75', 'longitude' => ' -97.8', 'zip_code' => '-', 'time_zone' => '-']]]],
    'ip2location_private' => ['provider' => 'ip2location', 'call' => ['kind' => 'locate', 'ip' => '10.0.0.1'], 'responses' => [['body' => ['ip' => '10.0.0.1', 'country_code' => null, 'region_name' => null, 'city_name' => null, 'latitude' => null, 'longitude' => null, 'zip_code' => null, 'time_zone' => null]]]],
    'ip2location_error' => ['provider' => 'ip2location', 'call' => ['kind' => 'locate', 'ip' => '8.8.8.8'], 'responses' => [['body' => ['error' => ['error_code' => 10000, 'error_message' => 'Invalid API key.']]]]],
    'ip2location_junk_numbers' => ['provider' => 'ip2location', 'call' => ['kind' => 'locate', 'ip' => '8.8.8.8'], 'responses' => [['body' => ['city_name' => 'X', 'latitude' => 'north', 'longitude' => '1e1', 'zip_code' => 12345, 'time_zone' => true]]]],
    'ip2location_list_body' => ['provider' => 'ip2location', 'call' => ['kind' => 'locate', 'ip' => '8.8.8.8'], 'responses' => [['body' => [1, 2]]]],
    'ip2location_500' => ['provider' => 'ip2location', 'call' => ['kind' => 'locate', 'ip' => '8.8.8.8'], 'responses' => [['body' => '', 'status' => 500]]],
    'ip2location_connection' => ['provider' => 'ip2location', 'config' => ['ip2location' => ['key' => 'ip2-key']], 'call' => ['kind' => 'locate', 'ip' => '8.8.8.8'], 'responses' => ['connection']],

    // MaxMind GeoIP2 web service
    'maxmind_web_disabled' => ['provider' => 'maxmind_web', 'call' => ['kind' => 'locate', 'ip' => '8.8.8.8'], 'responses' => []],
    'maxmind_web_city' => ['provider' => 'maxmind_web', 'config' => $maxmindConfig, 'call' => ['kind' => 'locate', 'ip' => '8.8.8.8'], 'responses' => [['body' => $maxmind]]],
    'maxmind_web_insights' => ['provider' => 'maxmind_web', 'config' => array_replace_recursive($maxmindConfig, ['maxmind_web' => ['service' => 'insights', 'base_url' => 'https://geoip.example/geoip/v2.1/']]), 'call' => ['kind' => 'locate', 'ip' => '2001:db8::1'], 'responses' => [['body' => $maxmind]]],
    'maxmind_web_country_only' => ['provider' => 'maxmind_web', 'config' => $maxmindConfig, 'call' => ['kind' => 'locate', 'ip' => '8.8.8.8'], 'responses' => [['body' => ['country' => ['iso_code' => 'US'], 'subdivisions' => 'none', 'location' => ['latitude' => '37.75', 'longitude' => null]]]]],
    'maxmind_web_404' => ['provider' => 'maxmind_web', 'config' => $maxmindConfig, 'call' => ['kind' => 'locate', 'ip' => '8.8.8.8'], 'responses' => [['body' => ['code' => 'IP_ADDRESS_NOT_FOUND'], 'status' => 404]]],
    'maxmind_web_not_json' => ['provider' => 'maxmind_web', 'config' => $maxmindConfig, 'call' => ['kind' => 'locate', 'ip' => '8.8.8.8'], 'responses' => [['body' => 'oops']]],

    // Google Geocoding
    'google_address' => ['provider' => 'google', 'config' => ['google' => ['key' => 'GOOGLE-SECRET']], 'call' => ['kind' => 'locate', 'address' => 'Hlavná 1, Žilina & co/+'], 'responses' => [['body' => ['status' => 'OK', 'results' => [$googleResult]]]]],
    'google_reverse_tiny' => ['provider' => 'google', 'config' => ['google' => ['key' => 'GOOGLE-SECRET']], 'call' => ['kind' => 'locate', 'latitude' => '1.0e-5', 'longitude' => '-17.10674000000001'], 'responses' => [['body' => ['status' => 'OK', 'results' => [$googleResult]]]]],
    'google_keyless' => ['provider' => 'google', 'call' => ['kind' => 'locate', 'address' => 'x'], 'responses' => [['body' => ['status' => 'OK', 'results' => [['formatted_address' => 'X', 'address_components' => [['long_name' => 'Main Street 1', 'types' => ['street_address']], ['long_name' => 'Route', 'types' => ['route']], ['short_name' => 'SK', 'long_name' => 7, 'types' => ['country']]], 'geometry' => ['location' => ['lat' => 48, 'lng' => '17.5']]]]]]]],
    'google_zero_results' => ['provider' => 'google', 'config' => ['google' => ['key' => 'GOOGLE-SECRET']], 'call' => ['kind' => 'locate', 'address' => 'nowhere'], 'responses' => [['body' => ['status' => 'ZERO_RESULTS', 'results' => []]]]],
    'google_denied' => ['provider' => 'google', 'config' => ['google' => ['key' => 'GOOGLE-SECRET']], 'call' => ['kind' => 'locate', 'address' => 'x'], 'responses' => [['body' => ['status' => 'REQUEST_DENIED', 'error_message' => 'The provided API key GOOGLE-SECRET is invalid.', 'results' => []]]]],
    'google_denied_bare' => ['provider' => 'google', 'config' => ['google' => ['key' => 'GOOGLE-SECRET']], 'call' => ['kind' => 'locate', 'address' => 'x'], 'responses' => [['body' => ['status' => 'OVER_QUERY_LIMIT']]]],
    'google_no_geometry' => ['provider' => 'google', 'config' => ['google' => ['key' => 'GOOGLE-SECRET']], 'call' => ['kind' => 'locate', 'address' => 'x'], 'responses' => [['body' => ['status' => 'OK', 'results' => [['formatted_address' => 'X']]]]]],
    'google_500' => ['provider' => 'google', 'config' => ['google' => ['key' => 'GOOGLE-SECRET']], 'call' => ['kind' => 'locate', 'address' => 'x'], 'responses' => [['body' => ['status' => 'UNKNOWN_ERROR'], 'status' => 500]]],
    'google_ip_only' => ['provider' => 'google', 'call' => ['kind' => 'locate', 'ip' => '8.8.8.8'], 'responses' => []],
    'google_connection' => ['provider' => 'google', 'config' => ['google' => ['key' => 'GOOGLE-SECRET']], 'call' => ['kind' => 'locate', 'address' => 'x'], 'responses' => ['connection']],

    // Google Routes API
    'routes_driving' => ['provider' => 'google', 'config' => ['google' => ['key' => 'GOOGLE-SECRET']], 'call' => ['kind' => 'distance', 'from' => ['48.1482', '17.1067'], 'to' => ['49.2', '16.6068'], 'type' => 'Driving'], 'responses' => [['body' => [$route(0, 0, 133000, '5400s', $localized)]]]],
    'routes_walking_keyless' => ['provider' => 'google', 'config' => ['google' => ['routes_url' => 'https://routes.example/']], 'call' => ['kind' => 'distance', 'from' => ['48', '17'], 'to' => ['48.001', '17.0'], 'type' => 'Walking'], 'responses' => [['body' => [['status' => [], 'distanceMeters' => '120.9', 'duration' => '90.5s', 'condition' => 'ROUTE_EXISTS']]]]],
    'routes_fraction' => ['provider' => 'google', 'config' => ['google' => ['key' => 'GOOGLE-SECRET']], 'call' => ['kind' => 'distance', 'from' => ['0', '0'], 'to' => ['1.0e-5', '-0.0'], 'type' => 'Driving'], 'responses' => [['body' => [['duration' => '160.4s', 'condition' => 'ROUTE_EXISTS', 'localizedValues' => ['distance' => ['text' => ''], 'duration' => 'x']]]]]],
    'routes_not_found' => ['provider' => 'google', 'config' => ['google' => ['key' => 'GOOGLE-SECRET']], 'call' => ['kind' => 'distance', 'from' => ['0', '0'], 'to' => ['1', '1'], 'type' => 'Driving'], 'responses' => [['body' => [$route(0, 0, null, null, null, 'ROUTE_NOT_FOUND')]]]],
    'routes_status_code' => ['provider' => 'google', 'config' => ['google' => ['key' => 'GOOGLE-SECRET']], 'call' => ['kind' => 'distance', 'from' => ['0', '0'], 'to' => ['1', '1'], 'type' => 'Driving'], 'responses' => [['body' => [$route(0, 0, 10, '1s', null, 'ROUTE_EXISTS', ['code' => 5, 'message' => 'Not found'])]]]],
    'routes_bad_duration' => ['provider' => 'google', 'config' => ['google' => ['key' => 'GOOGLE-SECRET']], 'call' => ['kind' => 'distance', 'from' => ['0', '0'], 'to' => ['1', '1'], 'type' => 'Driving'], 'responses' => [['body' => [$route(0, 0, 10, '1.5m')]]]],
    'routes_huge_meters' => ['provider' => 'google', 'config' => ['google' => ['key' => 'GOOGLE-SECRET']], 'call' => ['kind' => 'distance', 'from' => ['0', '0'], 'to' => ['1', '1'], 'type' => 'Driving'], 'responses' => [['body' => [$route(0, 0, '99999999999999999999', '1s')]]]],
    'routes_float_meters' => ['provider' => 'google', 'config' => ['google' => ['key' => 'GOOGLE-SECRET']], 'call' => ['kind' => 'distance', 'from' => ['0', '0'], 'to' => ['1', '1'], 'type' => 'Driving'], 'responses' => [['body' => [$route(0, 0, 1.0e30, '1s')]]]],
    'routes_empty' => ['provider' => 'google', 'config' => ['google' => ['key' => 'GOOGLE-SECRET']], 'call' => ['kind' => 'distance', 'from' => ['0', '0'], 'to' => ['1', '1'], 'type' => 'Driving'], 'responses' => [['body' => []]]],
    'routes_rejected' => ['provider' => 'google', 'config' => ['google' => ['key' => 'GOOGLE-SECRET']], 'call' => ['kind' => 'distance', 'from' => ['0', '0'], 'to' => ['1', '1'], 'type' => 'Driving'], 'responses' => [['body' => ['error' => ['code' => 403, 'message' => 'Routes API has not been used with key GOOGLE-SECRET.', 'status' => 'PERMISSION_DENIED']], 'status' => 403]]],
    'routes_error_element' => ['provider' => 'google', 'config' => ['google' => ['key' => 'GOOGLE-SECRET']], 'call' => ['kind' => 'distance', 'from' => ['0', '0'], 'to' => ['1', '1'], 'type' => 'Driving'], 'responses' => [['body' => [['error' => ['code' => 429, 'message' => 'Quota exceeded.', 'status' => 'RESOURCE_EXHAUSTED']]]]]],
    'routes_bare_status' => ['provider' => 'google', 'config' => ['google' => ['key' => 'GOOGLE-SECRET']], 'call' => ['kind' => 'distance', 'from' => ['0', '0'], 'to' => ['1', '1'], 'type' => 'Driving'], 'responses' => [['body' => '', 'status' => 502]]],
    'routes_object_body' => ['provider' => 'google', 'config' => ['google' => ['key' => 'GOOGLE-SECRET']], 'call' => ['kind' => 'distance', 'from' => ['0', '0'], 'to' => ['1', '1'], 'type' => 'Driving'], 'responses' => [['body' => $route(0, 0, 10, '1s', $localized)]]],
    'routes_connection' => ['provider' => 'google', 'config' => ['google' => ['key' => 'GOOGLE-SECRET']], 'call' => ['kind' => 'distance', 'from' => ['0', '0'], 'to' => ['1', '1'], 'type' => 'Driving'], 'responses' => ['connection']],
    'matrix_shuffled' => ['provider' => 'google', 'config' => ['google' => ['key' => 'GOOGLE-SECRET']], 'call' => ['kind' => 'matrix', 'origins' => [['48', '17'], ['49', '18']], 'destinations' => [['50', '14'], ['47.5', '19'], ['48.7', '21.2']], 'type' => 'Walking'], 'responses' => [['body' => [
        $route(1, 2, 300, '30s'), $route(0, 0, 100, '10s', $localized), ['destinationIndex' => 1, 'condition' => 'ROUTE_EXISTS', 'duration' => '20s', 'distanceMeters' => 200],
        $route(1, 0, 400, '40s', null, 'ROUTE_NOT_FOUND'), $route(5, 0, 1, '1s'), $route(-1, 0, 1, '1s'), ['originIndex' => '1', 'destinationIndex' => 1, 'condition' => 'ROUTE_EXISTS', 'duration' => '9s'], 'junk',
    ]]]],
    'matrix_rejected' => ['provider' => 'google', 'config' => ['google' => ['key' => 'GOOGLE-SECRET']], 'call' => ['kind' => 'matrix', 'origins' => [['48', '17']], 'destinations' => [['50', '14'], ['47.5', '19']], 'type' => 'Driving'], 'responses' => [['body' => ['error' => ['status' => 'INVALID_ARGUMENT']], 'status' => 400]]],
    'matrix_empty' => ['provider' => 'google', 'config' => ['google' => ['key' => 'GOOGLE-SECRET']], 'call' => ['kind' => 'matrix', 'origins' => [], 'destinations' => [['50', '14']], 'type' => 'Driving'], 'responses' => []],
];
