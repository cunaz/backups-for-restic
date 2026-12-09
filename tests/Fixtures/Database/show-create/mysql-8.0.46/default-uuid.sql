CREATE TABLE `t_duuid` (
  `id` int NOT NULL,
  `u` char(36) COLLATE utf8mb4_unicode_ci DEFAULT (uuid()),
  `s` bigint unsigned DEFAULT (uuid_short()),
  `b` binary(16) DEFAULT (uuid_to_bin(uuid())),
  `t` char(36) COLLATE utf8mb4_unicode_ci DEFAULT (bin_to_uuid(uuid_to_bin(uuid(),1),1)),
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci