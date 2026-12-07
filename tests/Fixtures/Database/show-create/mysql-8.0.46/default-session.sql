CREATE TABLE `t_dsession` (
  `id` int NOT NULL,
  `u` varchar(300) COLLATE utf8mb4_unicode_ci DEFAULT (current_user()),
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci