<?php

declare(strict_types=1);

namespace RoundlyConsulting\Geolocation\Exceptions;

final class InvalidCoordinatesException extends GeolocationException
{
    public static function latitude(float $latitude): self
    {
        return new self('Latitude ['.self::number($latitude).'] is out of the range [-90, 90].');
    }

    public static function longitude(float $longitude): self
    {
        return new self('Longitude ['.self::number($longitude).'] is out of the range [-180, 180].');
    }

    public static function radius(float $radiusKm): self
    {
        return new self('Radius ['.self::number($radiusKm).'] is not a number.');
    }

    /**
     * PHP 8.5 warns when NAN is coerced to a string, so it is spelled out.
     */
    private static function number(float $value): string
    {
        return is_nan($value) ? 'NAN' : (string) $value;
    }

    public static function notCoordinates(): self
    {
        return new self('The coordinates attribute must be set to a Coordinates instance or null.');
    }
}
