CREATE TABLE `t_dtime` (
  `id` int NOT NULL,
  `d` date DEFAULT (curdate()),
  `t` time DEFAULT (curtime()),
  `n` datetime(6) DEFAULT (now(6)),
  `s` datetime DEFAULT (sysdate()),
  `ud` date DEFAULT (utc_date()),
  `ut` time DEFAULT (utc_time()),
  `us` datetime DEFAULT (utc_timestamp()),
  `ux` bigint DEFAULT (unix_timestamp()),
  `later` datetime DEFAULT ((now() + interval 90 minute)),
  `hm` datetime DEFAULT ((now() + interval _utf8mb4'1:30' hour_minute)),
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci