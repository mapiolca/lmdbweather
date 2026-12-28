<?php
/* Copyright (C) 2026 Pierre Ardoin <developpeur@lesmetiersdubatiment.fr> */
$res = @include __DIR__.'/../../../main.inc.php';
if (!$res) $res = @include __DIR__.'/../../main.inc.php';
if (!$res) exit('Dolibarr unavailable');

require_once DOL_DOCUMENT_ROOT.'/core/lib/admin.lib.php';
require_once DOL_DOCUMENT_ROOT.'/core/lib/ajax.lib.php';
require_once __DIR__.'/../core/modules/modLmdbWeather.class.php';
require_once __DIR__.'/../lib/lmdbweather.lib.php';
require_once __DIR__.'/../class/lmdbweather.class.php';

$entity = (int) $conf->entity;
if (!$user->admin || $user->socid || !isModEnabled('lmdbweather') || $entity < 1) accessforbidden();
$langs->loadLangs(['admin','other','lmdbweather@lmdbweather']);
$module = new modLmdbWeather($db);
$tab = GETPOST('tab', 'aZ09');
$head = lmdbweatherAdminPrepareHead();
if (!in_array($tab, array_column($head, 2), true)) $tab = 'settings';
$url = dol_buildpath('/lmdbweather/admin/setup.php', 1);
$features = LmdbWeather::capabilities();
$read = $user->hasRight('lmdbweather', 'forecast', 'read');
$durations = [];
foreach ([3,4,5,6] as $hours) $durations[$hours] = $hours.' '.$langs->trans('Hours');
$switch = GETPOST('action', 'aZ09', 1);
if (empty($conf->use_javascript_ajax) && $_SERVER['REQUEST_METHOD'] === 'GET'
	&& in_array($switch, ['set_LMDBWEATHER_METNO', 'del_LMDBWEATHER_METNO','set_LMDBWEATHER_OPENMETEO','del_LMDBWEATHER_OPENMETEO'], true)) {
	$token = GETPOST('token', 'alpha', 1);
	if (!is_string($token) || $token === '' || !hash_equals((string) currentToken(), $token)) accessforbidden();
	$value = str_starts_with($switch, 'set_') ? '1' : '0';
	if (dolibarr_set_const($db, substr($switch, 4), $value, 'chaine', 0, '', $entity) <= 0) setEventMessages($langs->trans('Error'), null, 'errors');
	header('Location: '.$url);
	exit;
}
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
	$token = GETPOST('token', 'alpha', 2);
	if (!is_string($token) || $token === '' || !hash_equals((string) currentToken(), $token)) accessforbidden();
	$action = GETPOST('action', 'aZ09', 2);
	if ($action === 'save') {
		$duration = GETPOST('duration', 'alphanohtml', 2);
		if (!is_string($duration) || !isset($durations[$duration])) accessforbidden();
		$saved = dolibarr_set_const($db, 'LMDBWEATHER_CACHE_HOURS', $duration, 'chaine', 0, '', $entity);
		setEventMessages($langs->trans($saved > 0 ? 'RecordSaved' : 'Error'), null, $saved > 0 ? 'mesgs' : 'errors');
	} elseif ($action === 'test' && $read && $features['Forecast']) {
		$now = dol_now();
		$result = (new LmdbWeather($db))->getForecast($user, 48.8584, 2.2945, $now, $now + 21600);
		$count = count($result['hours']);
		$message = $langs->trans('WeatherTestResult', $count, $langs->transnoentities('WeatherReason'.($result['reason'] ?: 'ok')));
		if ($result['source'] !== '') $message .= ' · '.dol_escape_htmltag($result['source']);
		if ($result['fallbackReason'] !== '') $message .= ' · '.$langs->trans('WeatherBackupReason', $langs->transnoentities('WeatherReason'.$result['fallbackReason']));
		setEventMessages($message, null, $count ? 'mesgs' : 'errors');
	} else {
		accessforbidden();
	}
	header('Location: '.$url);
	exit;
}

llxHeader('', $langs->trans('LmdbWeather'));
$back = '<a href="'.DOL_URL_ROOT.'/admin/modules.php?search_keyword=lmdbweather">'.$langs->trans('BackToModuleList').'</a>';
print load_fiche_titre($langs->trans('LmdbWeather'), $back, $tab === 'about' ? 'info' : 'title_setup');
print dol_get_fiche_head($head, $tab, $langs->trans('LmdbWeather'), -1, $module->picto);
if ($tab === 'settings') {
	print '<div class="div-table-responsive-no-min"><table class="noborder centpercent">';
	print '<tr class="liste_titre"><th>'.$langs->trans('Parameters').'</th><th>'.$langs->trans('Value').'</th></tr>';
	print '<tr class="oddeven"><td class="titlefield">'.LmdbWeatherOpenMeteo::SOURCE.'<br><span class="opacitymedium">'.$langs->trans('WeatherPrivate').' <a href="https://open-meteo.com/en/terms">'.$langs->trans('WeatherTerms').'</a></span></td><td>'.ajax_constantonoff('LMDBWEATHER_OPENMETEO', [], $entity, 0, 0, 1, 2, 0, 1).'</td></tr>';
	print '<tr class="oddeven"><td class="titlefield">MET Norway · '.$langs->trans('WeatherBackup').'</td><td>'.ajax_constantonoff('LMDBWEATHER_METNO', [], $entity, 0, 0, 1, 2, 0, 1).'</td></tr>';
	print '<tr class="oddeven"><td>'.$langs->trans('WeatherCache').'</td><td class="valuefield">';
	print '<form method="POST" action="'.$url.'"><input type="hidden" name="token" value="'.newToken().'"><input type="hidden" name="action" value="save">';
	print Form::selectarray('duration', $durations, getDolGlobalInt('LMDBWEATHER_CACHE_HOURS', 3));
	print ' <input type="submit" class="button smallpaddingimp" value="'.$langs->trans('Save').'"></form></td></tr>';
	print '</table></div>';
	print load_fiche_titre($langs->trans('WeatherDiagnostic'), '', 'info');
	print '<div class="div-table-responsive-no-min"><table class="noborder centpercent">';
	print '<tr class="liste_titre"><th>'.$langs->trans('Label').'</th><th>'.$langs->trans('Value').'</th></tr>';
	$resql = $db->query('SELECT COUNT(*) AS points, MAX(fetched_at) AS latest FROM '.MAIN_DB_PREFIX.'lmdbweather_cache WHERE entity='.$entity);
	print '<tr class="oddeven"><td>'.$langs->trans('WeatherPoints').'</td><td>';
	if ($resql && ($stats = $db->fetch_object($resql))) {
		print (int) $stats->points.' · '.($stats->latest ? dol_print_date((int) $stats->latest, 'dayhour') : $langs->trans('NoRecordFound'));
	} else print $langs->trans('Error');
	print '</td></tr>';
	if ($features['Forecast'] && $read) {
		print '<tr class="oddeven"><td>'.$langs->trans('WeatherTest').'</td><td class="valuefield">';
		print '<form method="POST" action="'.$url.'"><input type="hidden" name="token" value="'.newToken().'"><input type="hidden" name="action" value="test">';
		print '<input type="submit" class="button smallpaddingimp" value="'.$langs->trans('Test').'"></form></td></tr>';
	}
	print '</table></div>';
} elseif ($tab === 'compatibility') {
	print '<div class="div-table-responsive-no-min"><table class="liste centpercent">';
	print '<tr class="liste_titre"><th>'.$langs->trans('Name').'</th><th>'.$langs->trans('Version').'</th><th>'.$langs->trans('WeatherMinimum').'</th><th>'.$langs->trans('Status').'</th></tr>';
	foreach (['PHP'=>[PHP_VERSION, $module->phpmin], 'Dolibarr'=>[DOL_VERSION, $module->need_dolibarr_version]] as $name=>[$version, $minimum]) {
		$ok = (int) $version >= (int) $minimum[0];
		$outside = $name === 'Dolibarr' && (int) $version > 25;
		print '<tr class="oddeven"><td>'.$name.'</td><td>'.dol_escape_htmltag($version).'</td><td>'.implode('.', $minimum).'</td>';
		print '<td>'.dolGetBadge($langs->trans($outside ? 'WeatherOutside' : ($ok ? 'Available' : 'NotAvailable')), '', $outside ? 'warning' : ($ok ? 'success' : 'danger')).'</td></tr>';
	}
	print '</table></div><p class="opacitymedium">'.$langs->trans('WeatherTarget', $module->need_dolibarr_version[0]).'</p>';
	print load_fiche_titre($langs->trans('WeatherFeatures'), '', 'generic');
	print '<div class="div-table-responsive-no-min"><table class="liste centpercent">';
	print '<tr class="liste_titre"><th>'.$langs->trans('Label').'</th><th>'.$langs->trans('Status').'</th><th>'.$langs->trans('Reason').'</th></tr>';
	foreach ($features as $key=>$enabled) {
		$note = $key === 'Scheduler' ? ($enabled ? 'WeatherSchedulerNote' : 'WeatherCronOff')
			: ($enabled ? 'WeatherReady' : ((getDolGlobalInt('LMDBWEATHER_METNO') === 1 || getDolGlobalInt('LMDBWEATHER_OPENMETEO') === 1) ? 'WeatherForecastNote' : 'WeatherReasondisabled'));
		print '<tr class="oddeven"><td>'.$langs->trans('Weather'.$key).'</td><td>'.dolGetBadge($langs->trans($enabled ? 'Available' : 'Disabled'), '', $enabled ? 'success' : 'warning');
		print '</td><td>'.$langs->trans($note).'</td></tr>';
	}
	print '</table></div>';
} else {
	print '<div class="fichecenter"><div class="fichehalfleft"><div class="div-table-responsive-no-min"><table class="noborder centpercent">';
	print '<tr class="liste_titre"><th colspan="2">'.$langs->trans('WeatherGeneral').'</th></tr>';
	foreach (['Module'=>$langs->transnoentities($module->name), 'Version'=>$module->version, 'Description'=>$langs->transnoentities($module->description),
		'Author'=>$module->editor_name, 'WeatherLicense'=>$module->license, 'WeatherMinimum'=>'Dolibarr '.implode('.', $module->need_dolibarr_version).' / PHP '.implode('.', $module->phpmin),
		'WeatherRequires'=>implode(', ', $module->depends) ?: $langs->transnoentities('None')] as $key=>$value) {
		print '<tr class="oddeven"><td class="titlefield">'.$langs->trans($key).'</td><td>'.dol_escape_htmltag($value).'</td></tr>';
	}
	print '</table></div></div><div class="fichehalfright"><div class="div-table-responsive-no-min"><table class="noborder centpercent">';
	print '<tr class="liste_titre"><th>'.$langs->trans('Resources').'</th></tr>';
	foreach (['WeatherSite'=>$module->editor_url, 'WeatherDocs'=>dol_buildpath('/lmdbweather/README.md', 1), 'WeatherChanges'=>dol_buildpath('/lmdbweather/ChangeLog.md', 1)] as $key=>$link) {
		print '<tr class="oddeven"><td><a href="'.dol_escape_htmltag($link).'">'.$langs->trans($key).'</a></td></tr>';
	}
	print '</table></div><br><table class="noborder centpercent"><tr class="liste_titre"><th>'.$langs->trans('WeatherFeatures').'</th></tr>';
	foreach (['WeatherForecast','WeatherCacheFeature','LmdbWeatherRefresh'] as $label) {
		print '<tr class="oddeven"><td>'.$langs->trans($label).'</td></tr>';
	}
	print '</table></div></div><div class="clearboth"></div>';
}
print '<p>'.$langs->trans('WeatherDisclosure').' <a href="https://open-meteo.com/en/docs/meteofrance-api">Open-Meteo / Météo-France</a> · <a href="https://api.met.no/">MET Norway</a> · <a href="https://creativecommons.org/licenses/by/4.0/">CC BY 4.0</a></p>';
if ($tab === 'settings') {
	print '<p>'.$langs->trans('WeatherSchedulerNote').'</p>';
	if (!$features['Scheduler']) print '<div class="warning">'.$langs->trans('WeatherCronOff').'</div>';
	if (!extension_loaded('curl') || getDolGlobalString('MAIN_CURL_DISABLE_VERIFYPEER')) print '<div class="warning">'.$langs->trans('WeatherForecastNote').'</div>';
}
print dol_get_fiche_end();
llxFooter();
$db->close();
