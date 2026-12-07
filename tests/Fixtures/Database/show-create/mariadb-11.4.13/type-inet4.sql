CREATE TABLE `t_inet4` (
  `id` inet4 NOT NULL,
  `a` inet4 DEFAULT '192.0.2.1',
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci