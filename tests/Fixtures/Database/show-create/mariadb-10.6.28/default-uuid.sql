CREATE TABLE `t_duuid` (
  `id` int(11) NOT NULL,
  `u` char(36) DEFAULT uuid(),
  `s` bigint(20) unsigned DEFAULT uuid_short(),
  `b` binary(16) DEFAULT unhex(replace(uuid(),'-','')),
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci