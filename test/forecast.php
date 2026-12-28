<?php
/* CLI tests with a simulated Dolibarr context and SQLite in memory. */
if (PHP_SAPI !== 'cli') exit;
require_once __DIR__.'/../class/lmdbweather.class.php';

const MAIN_DB_PREFIX = 'tenant_';
$now = strtotime('2026-10-25T00:00:00Z');
$conf = (object) ['entity'=>2];
$enabled = true;
function dol_now(): int { global $now; return $now; }
function dol_syslog(string $message, int $level): void {}
function isModEnabled(string $module): bool { return true; }
function getDolGlobalString(string $key): string { return ''; }
function getDolGlobalInt(string $key, int $default = 0): int {
	global $enabled, $open;
	if ($key === 'LMDBWEATHER_OPENMETEO') return (int) ($open ?? false);
	return $key === 'LMDBWEATHER_METNO' ? (int) $enabled : $default;
}
class User {
	public int $id = 1;
	public int $socid = 0;
	public bool $read = true;
	public function hasRight(string $module, string $object, string $right): bool {
		return $this->read && [$module,$object,$right] === ['lmdbweather','forecast','read'];
	}
}
class DoliDB {
	private PDO $pdo;
	public function __construct() {
		$this->pdo = new PDO('sqlite::memory:');
		$this->pdo->exec('CREATE TABLE tenant_lmdbweather_cache(rowid INTEGER PRIMARY KEY, entity INT, lat_e4 INT, lon_e4 INT,
			requested_until INT DEFAULT 0, retry_at INT DEFAULT 0, fetched_at INT DEFAULT 0, published_at INT DEFAULT 0, failure TEXT, payload TEXT,
			UNIQUE(entity,lat_e4,lon_e4))');
	}
	public function query(string $sql) {
		return $this->pdo->query(str_replace('ON DUPLICATE KEY UPDATE requested_until=GREATEST(', 'ON CONFLICT DO UPDATE SET requested_until=MAX(', $sql));
	}
	public function affected_rows(PDOStatement $stmt): int { return $stmt->rowCount(); }
	public function fetch_object(PDOStatement $stmt) { return $stmt->fetchObject(); }
	public function escape(string $str): string { return str_replace("'", "''", $str); }
	public function plimit(int $limit): string { return ' LIMIT '.$limit; }
}
class Fixture implements LmdbWeatherProvider {
	public int $calls = 0;
	public string $failure = '';
	public function fetch(int $latE4, int $lonE4, int $now): array {
		$this->calls++;
		if ($this->failure) throw new RuntimeException($this->failure);
		$series = [];
		for ($i=0; $i<2; $i++) {
			$series[] = ['time'=>gmdate('Y-m-d\TH:i:s\Z', $now+$i*3600),'data'=>[
				'instant'=>['details'=>['air_temperature'=>0,'wind_speed'=>10,'relative_humidity'=>110]],
				'next_1_hours'=>['details'=>['precipitation_amount'=>0], 'summary'=>['symbol_code'=>$i ? 'rainandthunder' : 'cloudy']],
			]];
		}
		$series[] = ['time'=>gmdate('Y-m-d\TH:i:s\Z', $now+7200),'data'=>['next_6_hours'=>[]]];
		$units = ['air_temperature'=>'celsius','wind_speed'=>'m/s','precipitation_amount'=>'mm','relative_humidity'=>'%'];
		$data = ['meta'=>['updated_at'=>gmdate('Y-m-d\TH:i:s\Z',$now),'units'=>$units],'timeseries'=>$series];
		return LmdbWeatherMet::normalize(json_encode(['properties'=>$data], JSON_THROW_ON_ERROR), $now);
	}
}
function check(bool $ok, string $label): void {
	if (!$ok) throw new RuntimeException($label);
}
$db = new DoliDB();
$provider = new Fixture();
$service = new LmdbWeather($db, $provider);
$user = new User();
$get = fn() => $service->getForecast($user, 45, 0, dol_now()+1200, dol_now()+7200);
$user->read = false;
check($get()['reason'] === 'forbidden', 'rights');
$user->read = true;
$user->socid = 5;
check($get()['reason'] === 'forbidden', 'external');
$user->socid = 0;
$enabled = false;
check($get()['reason'] === 'disabled', 'provider off');
$enabled = true;
check($service->getForecast($user,NAN,0,$now,$now+3600)['reason'] === 'invalid' && !$provider->calls, 'coordinates');
$forecast = $get();
check($forecast['status'] === 'partial' && count($forecast['hours']) === 2, 'coverage');
[$a,$b] = $forecast['hours'];
check($a['windKmh'] == 36 && $a['temperatureC'] == 0 && $a['precipitationMm'] === 0, 'units and zero');
check($a['humidityPercent'] === null && $a['gustKmh'] === null && $a['thunder'] === null && $b['thunder'] === true, 'unknown');
$tz = new DateTimeZone('Europe/Paris');
check((new DateTimeImmutable('@'.$a['time']))->setTimezone($tz)->format('H:i') === '02:00'
	&& (new DateTimeImmutable('@'.$b['time']))->setTimezone($tz)->format('H:i') === '02:00', 'DST');
check($service->getForecast($user,45,0,$now+7200,$now+20000)['reason'] === 'coverage' && $provider->calls === 1, 'cached, no interpolation');
$conf->entity = 3;
$provider->failure = 'quota';
check($get()['reason'] === 'quota' && $get()['hours'] === [] && $provider->calls === 2, 'isolated negative cache');
$conf->entity = 2;
check($get()['hours'] === [$a,$b], 'isolated success');
$now += 10800;
$provider->failure = '';
$user->read = false;
check($service->refresh() === 0 && $provider->calls === 3, 'job independent of tracing account');
$user->read = true;
check($get()['fetchedAt'] === $now && $provider->calls === 3, 'refreshed');
foreach (['stale','provider','invalid'] as $failure) {
	$provider->failure = $failure;
	$now += 10800;
	check($get()['reason'] === $failure && $get()['hours'] === [], 'failure '.$failure);
}
$open = true;
$enabled = true;
$provider = new Fixture();
$primary = new class implements LmdbWeatherProvider {
	public int $calls = 0;
	public string $failure = '';
	public function fetch(int $latE4, int $lonE4, int $now): array {
		$this->calls++;
		if ($this->failure) throw new RuntimeException($this->failure);
		$base = $now - $now % 3600;
		return LmdbWeatherOpenMeteo::normalize(json_encode([
			'utc_offset_seconds'=>0,
			'hourly_units'=>['time'=>'unixtime','temperature_2m'=>'°C','relative_humidity_2m'=>'%','wind_speed_10m'=>'km/h',
				'precipitation'=>'mm','wind_gusts_10m'=>'km/h','weather_code'=>'wmo code'],
			'hourly'=>['time'=>[$base,$base+3600,$base+7200],'temperature_2m'=>[0,12,15],'wind_speed_10m'=>[10,12,15],
				'relative_humidity_2m'=>[101,88,79],'precipitation'=>[11,0,2],'weather_code'=>[0,95,1],'wind_gusts_10m'=>[20,55,null]],
		], JSON_THROW_ON_ERROR), $now);
	}
};
$service = new LmdbWeather(new DoliDB(), $provider, $primary);
$readPoint = fn() => $service->getForecast($user, 45, 0, dol_now(), dol_now()+7200);
$f = $readPoint();
check($f['source'] === LmdbWeatherOpenMeteo::SOURCE && $f['publishedAt'] === null && $f['status'] === 'partial', 'primary');
[$a,$b] = $f['hours'];
check($a['weatherCode'] === 95 && $b['weatherCode'] === 1 && $a['temperatureC'] === 0 && $a['windKmh'] === 10 && $a['gustKmh'] === 55 && $a['precipitationMm'] === 0 && $a['thunder'] === true, 'preceding hour');
check($a['humidityPercent'] === null && $b['probabilityPercent'] === null && $b['gustKmh'] === null && $b['thunder'] === null, 'missing measurements');
check($readPoint() === $f && $primary->calls === 1 && !$provider->calls, 'no fallback on usable partial result');
$open = false;
check($readPoint()['source'] === 'MET Norway' && $provider->calls === 1, 'source disabled');
$open = true;
check($readPoint() === $f && $primary->calls === 1, 'reuse source');
foreach (['quota','invalid','empty','coverage','provider','stale'] as $failure) {
	$now += 10800;
	$primary->failure = $failure;
	$f = $readPoint();
	check($f['source'] === 'MET Norway' && $f['fallbackReason'] === $failure && $f['hours'] && $readPoint() === $f, 'fallback '.$failure);
}
$enabled = false;
check($readPoint()['reason'] === 'stale' && !$readPoint()['hours'], 'disabled backup');
$enabled = true;
$now += 10800;
$provider->failure = 'quota';
check($readPoint()['status'] === 'unknown' && $readPoint()['reason'] === 'quota', 'both fail');
$primary->failure = '';
$now += 10800;
check($readPoint()['source'] === LmdbWeatherOpenMeteo::SOURCE && $readPoint()['hours'], 'primary recovered');
$user->read = false;
check($readPoint()['reason'] === 'forbidden', 'interactive permission retained');
check((bool) $service->getScheduledForecast(45,0,$now,$now+7200)['hours'], 'scheduler uses entity cache without interactive rights');
$conf->entity = 0;
check(!$service->getScheduledForecast(45,0,$now,$now+7200)['hours'], 'scheduler requires entity');
echo "Forecast tests passed\n";
