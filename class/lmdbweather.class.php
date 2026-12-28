<?php
/* Copyright (C) 2026 Pierre Ardoin <developpeur@lesmetiersdubatiment.fr> */
require_once __DIR__.'/lmdbweatheropenmeteo.class.php';

/**
 * @phpstan-type Forecast array{version:1,source:string,fallbackReason:string,status:string,reason:string,publishedAt:?int,fetchedAt:?int,hours:list<array<string,int|float|bool|null>>}
 */
final class LmdbWeather
{
	private DoliDB $db;
	private LmdbWeatherProvider $provider;
	private LmdbWeatherProvider $openMeteo;
	public string $output = '';
	public string $error = '';

	public function __construct(DoliDB $db, ?LmdbWeatherProvider $provider = null, ?LmdbWeatherProvider $openMeteo = null)
	{
		$this->db = $db;
		$this->provider = $provider ?? new LmdbWeatherMet();
		$this->openMeteo = $openMeteo ?? new LmdbWeatherOpenMeteo();
	}

	/** @return array<string,bool> */
	public static function capabilities(): array
	{
		return [
			'Forecast'=>isModEnabled('lmdbweather') && (getDolGlobalInt('LMDBWEATHER_METNO') === 1 || getDolGlobalInt('LMDBWEATHER_OPENMETEO') === 1) && extension_loaded('curl') && !getDolGlobalString('MAIN_CURL_DISABLE_VERIFYPEER'),
			'Scheduler'=>isModEnabled('cron'),
		];
	}

	/** Intersect UTC hours with [from, to), Unix timestamps.
	 * @return Forecast */
	public function getForecast(User $user, float $latitude, float $longitude, int $from, int $to, string $granularity = 'hourly'): array
	{
		global $conf;
		$entity = (int) ($conf->entity ?? 0);
		if ($entity < 1 || (int) $user->id < 1 || $user->socid || !$user->hasRight('lmdbweather', 'forecast', 'read')) {
			return self::unavailable('forbidden');
		}
		return $this->forecastInterval($entity,$latitude,$longitude,$from,$to,$granularity);
	}

	/** Internal native job entry only. Entity comes from the scheduler, never from request data.
	 * @return Forecast */
	public function getScheduledForecast(float $latitude, float $longitude, int $from, int $to): array
	{
		global $conf;
		$entity = (int) ($conf->entity ?? 0);
		if ($entity < 1 || !isModEnabled('cron')) return self::unavailable('disabled');
		return $this->forecastInterval($entity,$latitude,$longitude,$from,$to,'hourly');
	}

	/** @return Forecast */
	private function forecastInterval(int $entity, float $latitude, float $longitude, int $from, int $to, string $granularity): array
	{
		if (!self::capabilities()['Forecast']) return self::unavailable('disabled');
		$now = dol_now();
		if (!is_finite($latitude) || !is_finite($longitude) || abs($latitude)>90 || abs($longitude)>180
			|| $granularity !== 'hourly' || $to <= $from || $to <= $now || $from < $now - 86400 || $to > $now + 30*86400) {
			return self::unavailable('invalid');
		}
		try {
			return $this->lookup($entity, (int) round($latitude*10000), (int) round($longitude*10000), $from, $to, $now);
		} catch (Throwable $e) {
			dol_syslog('LMDBWeather cache unavailable', LOG_ERR);
			return self::unavailable('cache');
		}
	}

	/** @return Forecast */
	private static function unavailable(string $reason): array
	{
		return ['version'=>1,'source'=>'','fallbackReason'=>'','status'=>'unknown','reason'=>$reason,'publishedAt'=>null,'fetchedAt'=>null,'hours'=>[]];
	}

	/** @return Forecast */
	private function lookup(int $entity, int $lat, int $lon, int $from, int $to, int $now): array
	{
		$db = $this->db;
		$table = MAIN_DB_PREFIX.'lmdbweather_cache';
		$where = " WHERE entity=$entity AND lat_e4=$lat AND lon_e4=$lon";
		$sql = "INSERT INTO $table (entity,lat_e4,lon_e4,requested_until) VALUES ($entity,$lat,$lon,$to)"
			." ON DUPLICATE KEY UPDATE requested_until=GREATEST(requested_until,$to)";
		if (!$db->query($sql)) throw new RuntimeException('cache');
		$providers = [];
		if (getDolGlobalInt('LMDBWEATHER_OPENMETEO') === 1) $providers[LmdbWeatherOpenMeteo::SOURCE] = $this->openMeteo;
		if (getDolGlobalInt('LMDBWEATHER_METNO') === 1) $providers['MET Norway'] = $this->provider;
		$retry = $now + 3600 * max(3, min(6, getDolGlobalInt('LMDBWEATHER_CACHE_HOURS', 3)));
		// Each source keeps its own expiry. Claim the point only during an actual refresh.
		$firstFailure = '';
		$result = self::unavailable('disabled');
		foreach ($providers as $source=>$provider) {
			$res = $db->query("SELECT failure,payload,retry_at FROM $table".$where);
			if (!$res || !($row = $db->fetch_object($res))) throw new RuntimeException('cache');
			$raw = (string) $row->payload;
			$cached = $raw === '' ? [] : json_decode($raw, true, 12, JSON_THROW_ON_ERROR);
			$entries = $cached['providers'] ?? [];
			$entry = $entries[$source] ?? null;
			if (!is_array($entry) || ($entry['until'] ?? 0) <= $now) {
				$lease = $now + 120;
				$prior = (int) $row->retry_at;
				// Compare the previous state too, so another worker cannot overwrite a completed refresh.
				$claim = $db->query("UPDATE $table SET retry_at=$lease, failure='pending'".$where
					." AND retry_at=$prior AND (failure IS NULL OR failure <> 'pending' OR retry_at <= $now)"
					." AND COALESCE(payload,'')='".$db->escape($raw)."'");
				if (!$claim) throw new RuntimeException('cache');
				if (!$db->affected_rows($claim)) return self::unavailable('pending');
				$entry = ['until'=>$retry, 'fetchedAt'=>$now];
				try {
					$entry += $provider->fetch($lat, $lon, $now);
					$published = (int) $entry['publishedAt'];
					$set = "published_at=$published,fetched_at=$now";
				} catch (Throwable $e) {
					$entry['failure'] = in_array($e->getMessage(), ['quota','provider','stale','empty','coverage'], true) ? $e->getMessage() : 'invalid';
					$set = "failure='".$db->escape($entry['failure'])."'";
					dol_syslog('LMDBWeather '.$source.' '.$entry['failure'], LOG_WARNING);
				}
				$entries[$source] = $entry;
				$encoded = json_encode(['providers'=>$entries], JSON_THROW_ON_ERROR);
				$payload = $db->escape($encoded);
				$entry = json_decode($encoded, true, 12, JSON_THROW_ON_ERROR)['providers'][$source];
				if (!isset($entry['failure'])) $set .= ',failure=NULL';
				$done = $db->query("UPDATE $table SET retry_at=$retry,payload='$payload',".$set.$where." AND failure='pending' AND retry_at=$lease");
				if (!$done || !$db->affected_rows($done)) throw new RuntimeException('cache');
			}
			$result = self::interval($entry, $from, $to, $now);
			$result['source'] = $source;
			$result['fallbackReason'] = $firstFailure;
			if ($result['hours']) break;
			$firstFailure = $result['reason'];
		}
		return $result;
	}

	/** @param array{failure?:string,publishedAt?:?int,fetchedAt:int,hours?:array<int,array<string,float|int|bool|null>>} $entry
	 * @return Forecast */
	private static function interval(array $entry, int $from, int $to, int $now): array
	{
		if (isset($entry['failure'])) return self::unavailable($entry['failure']);
		$published = $entry['publishedAt'] ?? null;
		if (($published ?? $entry['fetchedAt']) < $now - 43200 || $entry['fetchedAt'] > $now) return self::unavailable('stale');
		$series = $entry['hours'] ?? [];
		$result = self::unavailable('coverage');
		$result['publishedAt'] = $published;
		$result['fetchedAt'] = $entry['fetchedAt'];
		$complete = true;
		for ($t = $from - $from % 3600; $t < $to; $t += 3600) {
			$hour = $series[$t] ?? null;
			if (!is_array($hour) || ($hour['time'] ?? null) !== $t) {
				$complete = false;
				continue;
			}
			if (in_array(null, $hour, true)) $complete = false;
			$result['hours'][] = $hour;
		}
		if ($result['hours']) {
			$result['status'] = $complete ? 'ok' : 'partial';
			$result['reason'] = $complete ? '' : 'incomplete';
		}
		return $result;
	}

	/** Native scheduled job. Never promote the scheduler's tracing account. */
	public function refresh(): int
	{
		global $conf;
		$entity = (int) ($conf->entity ?? 0);
		$this->output = $this->error = '';
		if ($entity < 1 || in_array(false, self::capabilities(), true)) {
			$this->error = 'LMDBWeather disabled';
			return 1;
		}
		$now = dol_now();
		$table = MAIN_DB_PREFIX.'lmdbweather_cache';
		$db = $this->db;
		$cutoff = $now - 86400;
		if (!$db->query("DELETE FROM $table WHERE entity=$entity AND requested_until < $cutoff AND retry_at <= $now")) {
			$this->error = 'LMDBWeather cache';
			return 1;
		}
		$res = $db->query("SELECT lat_e4,lon_e4,requested_until FROM $table WHERE entity=$entity AND requested_until > $now"
			." AND retry_at <= $now ORDER BY retry_at,rowid".$db->plimit(25));
		if (!$res) {
			$this->error = 'LMDBWeather cache';
			return 1;
		}
		$count = 0;
		while ($row = $db->fetch_object($res)) {
			try {
				$result = $this->lookup($entity, (int) $row->lat_e4, (int) $row->lon_e4, $now, (int) $row->requested_until, $now);
				if ($result['status'] === 'unknown') {
					$this->error = 'LMDBWeather '.$result['reason'];
					return 1;
				}
			} catch (Throwable $e) {
				$this->error = 'LMDBWeather cache';
				return 1;
			}
			$count++;
			usleep(100000);
		}
		$this->output = 'LMDBWeather '.$count;
		return 0;
	}
}
