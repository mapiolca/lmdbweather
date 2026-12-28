<?php
/* Copyright (C) 2026 Pierre Ardoin <developpeur@lesmetiersdubatiment.fr> */

/** @return list<array{0:string,1:string,2:string}> */
function lmdbweatherAdminPrepareHead(): array
{
	global $langs;
	$head = [];
	foreach (['settings'=>'Settings','compatibility'=>'WeatherCompatibility','about'=>'About'] as $tab=>$key) {
		$head[] = [dol_buildpath('/lmdbweather/admin/setup.php', 1).'?tab='.$tab, $langs->trans($key), $tab];
	}
	return $head;
}
