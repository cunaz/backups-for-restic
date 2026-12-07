CREATE TABLE `t_inet6` (
  `id` inet6 NOT NULL,
  `a` inet6 DEFAULT '::1',
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci