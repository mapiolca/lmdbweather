<?php
/* Copyright (C) 2026 Pierre Ardoin <developpeur@lesmetiersdubatiment.fr> */
require_once __DIR__.'/lmdbweathermet.class.php';

/**
 * @phpstan-type Forecast array{version:1,source:string,status:string,reason:string,publishedAt:?int,fetchedAt:?int,hours:list<array<string,int|float|bool|null>>}
 */
final class LmdbWeather
{
	private DoliDB $db;
	private LmdbWeatherProvider $provider;
	public string $output = '';
	public string $error = '';

	public function __construct(DoliDB $db, ?LmdbWeatherProvider $provider = null)
	{
		$this->db = $db;
		$this->provider = $provider ?? new LmdbWeatherMet();
	}

	/** @return array<string,bool> */
	public static function capabilities(): array
	{
		return [
			'Forecast'=>isModEnabled('lmdbweather') && getDolGlobalInt('LMDBWEATHER_METNO') === 1 && extension_loaded('curl') && !getDolGlobalString('MAIN_CURL_DISABLE_VERIFYPEER'),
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
		return ['version'=>1,'source'=>'MET Norway','status'=>'unknown','reason'=>$reason,'publishedAt'=>null,'fetchedAt'=>null,'hours'=>[]];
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
		// Reserve the point before making the remote call. No database lock during HTTP.
		$retry = $now + 3600 * max(3, min(6, getDolGlobalInt('LMDBWEATHER_CACHE_HOURS', 3)));
		$claim = $db->query("UPDATE $table SET retry_at=$retry, failure='pending'".$where." AND retry_at <= $now");
		if (!$claim) throw new RuntimeException('cache');
		if ($db->affected_rows($claim) > 0) {
			try {
				$forecast = $this->provider->fetch($lat, $lon, $now);
				$payload = $db->escape(json_encode($forecast['hours'], JSON_THROW_ON_ERROR));
				$published = (int) $forecast['publishedAt'];
				$set = "failure=NULL,published_at=$published,fetched_at=$now,payload='$payload'";
			} catch (Throwable $e) {
				$reason = in_array($e->getMessage(), ['quota','provider','stale','empty'], true) ? $e->getMessage() : 'invalid';
				$set = "failure='".$db->escape($reason)."',payload=NULL";
				dol_syslog('LMDBWeather '.$reason, LOG_WARNING);
			}
			if (!$db->query("UPDATE $table SET ".$set.$where." AND retry_at=$retry")) throw new RuntimeException('cache');
		}
		$res = $db->query("SELECT failure,payload,published_at,fetched_at FROM $table".$where);
		if (!$res || !($row = $db->fetch_object($res))) throw new RuntimeException('cache');
		if ($row->failure !== null) return self::unavailable((string) $row->failure);
		if ((int) $row->published_at < $now - 43200 || (int) $row->fetched_at > $now) return self::unavailable('stale');
		$series = json_decode((string) $row->payload, true, 10, JSON_THROW_ON_ERROR);
		if (!is_array($series)) throw new RuntimeException('cache');
		$result = self::unavailable('coverage');
		$result['publishedAt'] = (int) $row->published_at;
		$result['fetchedAt'] = (int) $row->fetched_at;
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
