ALTER TABLE llx_lmdbweather_cache ADD UNIQUE KEY uk_lw_location (entity,lat_e4,lon_e4);
ALTER TABLE llx_lmdbweather_cache ADD INDEX idx_lw_due (entity,retry_at,requested_until);
