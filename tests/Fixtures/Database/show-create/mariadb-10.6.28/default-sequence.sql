CREATE TABLE `t_dsequence` (
  `id` int(11) NOT NULL,
  `n` bigint(20) DEFAULT nextval(`bfr_record_show_create`.`s_next`),
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci