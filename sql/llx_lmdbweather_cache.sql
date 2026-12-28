CREATE TABLE llx_lmdbweather_cache (
 rowid integer AUTO_INCREMENT PRIMARY KEY,
 entity integer DEFAULT 1 NOT NULL,
 lat_e4 integer NOT NULL,
 lon_e4 integer NOT NULL,
 requested_until bigint DEFAULT 0 NOT NULL,
 retry_at bigint DEFAULT 0 NOT NULL,
 fetched_at bigint DEFAULT 0 NOT NULL,
 published_at bigint DEFAULT 0 NOT NULL,
 failure varchar(40) DEFAULT NULL,
 payload mediumtext
) ENGINE=innodb;
