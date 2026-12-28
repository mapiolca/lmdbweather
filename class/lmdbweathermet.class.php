<?php
/* Copyright (C) 2026 Pierre Ardoin <developpeur@lesmetiersdubatiment.fr> */

interface LmdbWeatherProvider
{
	/** @return array{publishedAt:?int,hours:array<int,array<string,float|int|bool|null>>} */
	public function fetch(int $latE4, int $lonE4, int $now): array;
}

final class LmdbWeatherMet implements LmdbWeatherProvider
{
	public function fetch(int $latE4, int $lonE4, int $now): array
	{
		require_once DOL_DOCUMENT_ROOT.'/core/lib/geturl.lib.php';
		$url = sprintf('https://api.met.no/weatherapi/locationforecast/2.0/complete?lat=%.4F&lon=%.4F', $latE4/10000, $lonE4/10000);
		$headers = ['Accept: application/json', 'User-Agent: LMDBWeather https://lesmetiersdubatiment.fr'];
		$response = getURLContent($url, 'GET', '', 0, $headers, ['https'], 0, 1);
		$status = (int) ($response['http_code'] ?? 0);
		if ($status === 429) throw new RuntimeException('quota');
		if ($status !== 200 || !is_string($response['content'] ?? null)) throw new RuntimeException('provider');
		return self::normalize($response['content'], $now);
	}

	private static function timestamp(?string $value): int
	{
		if (!$value) throw new RuntimeException('invalid');
		$date = DateTimeImmutable::createFromFormat('!Y-m-d\TH:i:s\Z', $value, new DateTimeZone('UTC'));
		if (!$date || $date->format('Y-m-d\TH:i:s\Z') !== $value) throw new RuntimeException('invalid');
		return $date->getTimestamp();
	}

	/** @param array<string,string> $units
	 * @param array<string,float|int|null> $values */
	private static function value(array $units, array $values, string $key, string $unit, float $min = 0, float $max = 10000): ?float
	{
		$v = $values[$key] ?? null;
		if (($units[$key] ?? null) !== $unit || (!is_int($v) && !is_float($v)) || $v < $min || $v > $max) return null;
		return $unit === 'm/s' ? $v * 3.6 : (float) $v;
	}

	/** @return array{publishedAt:int,hours:array<int,array<string,float|int|bool|null>>} */
	public static function normalize(string $body, int $now): array
	{
		if (strlen($body) > 2000000) throw new RuntimeException('invalid');
		$properties = json_decode($body, true, 20, JSON_THROW_ON_ERROR)['properties'] ?? [];
		$published = self::timestamp($properties['meta']['updated_at'] ?? null);
		if ($published > $now + 300 || $published < $now - 43200) throw new RuntimeException('stale');
		$units = $properties['meta']['units'] ?? [];
		$series = $properties['timeseries'] ?? [];
		if (!is_array($series) || !is_array($units)) throw new RuntimeException('invalid');
		$hours = [];
		foreach ($series as $row) {
			// A six-hour aggregate is not an hourly forecast.
			$next = $row['data']['next_1_hours'] ?? null;
			if (!is_array($next)) continue;
			$time = self::timestamp($row['time'] ?? null);
			if ($time % 3600 || isset($hours[$time])) throw new RuntimeException('invalid');
			$instant = $row['data']['instant']['details'] ?? [];
			$details = $next['details'] ?? [];
			$symbol = $next['summary']['symbol_code'] ?? null;
			$thunder = self::value($units, $details, 'probability_of_thunder', '%', 0, 100);
			$hours[$time] = [
				'time'=>$time,
				'temperatureC'=>self::value($units, $instant, 'air_temperature', 'celsius', -120, 80),
				'precipitationMm'=>self::value($units, $details, 'precipitation_amount', 'mm'),
				'probabilityPercent'=>self::value($units, $details, 'probability_of_precipitation', '%', 0, 100),
				'windKmh'=>self::value($units, $instant, 'wind_speed', 'm/s'),
				'gustKmh'=>self::value($units, $instant, 'wind_speed_of_gust', 'm/s'),
				'thunder'=>is_string($symbol) && str_contains($symbol, 'thunder') ? true : ($thunder === null ? null : $thunder > 0),
				'humidityPercent'=>self::value($units, $instant, 'relative_humidity', '%', 0, 100),
			];
		}
		if (!$hours) throw new RuntimeException('empty');
		return ['publishedAt'=>$published, 'hours'=>$hours];
	}
}
