<?php
/* Copyright (C) 2026 Pierre Ardoin <developpeur@lesmetiersdubatiment.fr> */
require_once __DIR__.'/lmdbweathermet.class.php';

final class LmdbWeatherOpenMeteo implements LmdbWeatherProvider
{
	public const SOURCE = 'Open-Meteo (Météo-France AROME / ARPEGE)';

	public function fetch(int $latE4, int $lonE4, int $now): array
	{
		require_once DOL_DOCUMENT_ROOT.'/core/lib/geturl.lib.php';
		$url = sprintf('https://api.open-meteo.com/v1/meteofrance?latitude=%.4F&longitude=%.4F', $latE4/10000, $lonE4/10000)
			.'&timeformat=unixtime&timezone=GMT&wind_speed_unit=kmh&precipitation_unit=mm&temperature_unit=celsius'
			.'&hourly=temperature_2m,relative_humidity_2m,precipitation,wind_speed_10m,wind_gusts_10m,weather_code';
		$response = getURLContent($url, 'GET', '', 0, ['Accept: application/json'], ['https'], 0, 1);
		$status = (int) ($response['http_code'] ?? 0);
		if ($status === 429) throw new RuntimeException('quota');
		if ($status !== 200 || !is_string($response['content'] ?? null)) throw new RuntimeException('provider');
		return self::normalize($response['content'], $now);
	}

	/** @return array{publishedAt:null,hours:array<int,array<string,float|int|bool|null>>} */
	public static function normalize(string $body, int $now): array
	{
		if (strlen($body) > 2000000) throw new RuntimeException('invalid');
		$data = json_decode($body, true, 12, JSON_THROW_ON_ERROR);
		$series = $data['hourly'] ?? null;
		$units = $data['hourly_units'] ?? null;
		$times = $series['time'] ?? null;
		if (!is_array($times) || !is_array($units) || ($units['time'] ?? '') !== 'unixtime'
			|| ($data['utc_offset_seconds'] ?? null) !== 0 || count($times) > 744) throw new RuntimeException('invalid');
		$measure = static function (string $key, int $index, string $unit, float $min, float $max) use ($series, $units): ?float {
			$values = $series[$key] ?? null;
			if (!is_array($values) || ($units[$key] ?? '') !== $unit) return null;
			$value = $values[$index] ?? null;
			return (is_int($value) || is_float($value)) && $value >= $min && $value <= $max ? (float) $value : null;
		};
		$hours = [];
		$previous = null;
		foreach ($times as $i=>$time) {
			if (!is_int($i) || !is_int($time) || $time % 3600 || ($previous !== null && $time !== $previous + 3600)) {
				throw new RuntimeException('invalid');
			}
			$previous = $time;
			// Precipitation, gusts and convective codes describe the hour ending at i+1.
			$code = $measure('weather_code', $i+1, 'wmo code', 0, 99);
			$hour = [
				'temperatureC'=>$measure('temperature_2m', $i, '°C', -120, 80),
				'precipitationMm'=>$measure('precipitation', $i+1, 'mm', 0, 10000),
				'probabilityPercent'=>null,
				'windKmh'=>$measure('wind_speed_10m', $i, 'km/h', 0, 500),
				'gustKmh'=>$measure('wind_gusts_10m', $i+1, 'km/h', 0, 500),
				'thunder'=>in_array($code, [95.0,96.0,99.0], true) ? true : null,
				'humidityPercent'=>$measure('relative_humidity_2m', $i, '%', 0, 100),
			];
			if (count(array_filter($hour, 'is_null')) < count($hour)) {
				if ($code !== null && floor($code) === $code) $hour['weatherCode'] = (int) $code;
				$hours[$time] = ['time'=>$time] + $hour;
			}
		}
		if (!$hours) throw new RuntimeException('empty');
		if (!isset($hours[$now - $now % 3600])) throw new RuntimeException('coverage');
		// generationtime_ms is processing time, not a publication timestamp.
		return ['publishedAt'=>null, 'hours'=>$hours];
	}
}
