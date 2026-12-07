CREATE TABLE `t_uuid` (
  `id` uuid NOT NULL,
  `u` uuid DEFAULT uuid(),
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci