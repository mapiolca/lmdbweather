<?php
/* Copyright (C) 2026 Pierre Ardoin <developpeur@lesmetiersdubatiment.fr> */
require_once DOL_DOCUMENT_ROOT.'/core/modules/DolibarrModules.class.php';

class modLmdbWeather extends DolibarrModules
{
	public $license = 'GPL-3.0-or-later';

	public function __construct($db)
	{
		$this->db = $db;
		$this->numero = 450950;
		$this->rights_class = 'lmdbweather';
		$this->family = 'Les Métiers du Bâtiment';
		$this->module_position = '505';
		$this->name = 'LmdbWeather';
		$this->description = 'LmdbWeatherDesc';
		$this->descriptionlong = 'LmdbWeatherDesc';
		$this->version = '0.1.0';
		$this->const_name = 'MAIN_MODULE_LMDBWEATHER';
		$this->picto = 'fa-cloud-sun';
		$this->editor_name = 'Les Métiers du Bâtiment';
		$this->editor_url = 'https://lesmetiersdubatiment.fr';
		$this->phpmin = [8, 0];
		$this->need_dolibarr_version = [20, 0];
		$this->langfiles = ['lmdbweather@lmdbweather'];
		$this->depends = $this->requiredby = $this->conflictwith = [];
		$this->config_page_url = ['setup.php@lmdbweather'];
		$this->dirs = $this->module_parts = $this->const = $this->menu = $this->tabs = $this->boxes = [];
		$this->rights = [];
		$r = 0;
		$r++;
		$this->rights[$r][0] = $this->numero * 100 + $r;
		$this->rights[$r][1] = 'LmdbWeatherRead';
		$this->rights[$r][4] = 'forecast';
		$this->rights[$r][5] = 'read';
		$this->cronjobs = [[
			'label'=>'LmdbWeatherRefresh', 'jobtype'=>'method',
			'class'=>'/lmdbweather/class/lmdbweather.class.php', 'objectname'=>'LmdbWeather',
			'method'=>'refresh', 'parameters'=>'', 'comment'=>'LmdbWeatherRefreshNote',
			'frequency'=>12, 'unitfrequency'=>3600, 'status'=>0, 'priority'=>50,
			'test'=>'isModEnabled("lmdbweather") && (getDolGlobalInt("LMDBWEATHER_OPENMETEO") || getDolGlobalInt("LMDBWEATHER_METNO"))',
		]];
	}

	public function init($options = '')
	{
		if ($this->_load_tables('/lmdbweather/sql/') < 0) return -1;
		global $conf;
		// Native registration skips existing jobs. Preserve schedules and custom conditions.
		$legacy = 'isModEnabled("lmdbweather") && getDolGlobalInt("LMDBWEATHER_METNO")';
		$sql = "UPDATE ".MAIN_DB_PREFIX."cronjob SET test='".$this->db->escape($this->cronjobs[0]['test'])."'"
			." WHERE entity=".(int) $conf->entity." AND module_name='lmdbweather' AND label='LmdbWeatherRefresh'"
			." AND test='".$this->db->escape($legacy)."'";
		if (!$this->db->query($sql)) return -1;
		return $this->_init([], $options);
	}

	public function remove($options = '')
	{
		return $this->_remove([], $options);
	}

	// Preserve the administrator's schedule. The job checks both activation flags.
	public function delete_cronjobs()
	{
		return 0;
	}
}
