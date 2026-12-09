CREATE TABLE `t_djson` (
  `id` int NOT NULL,
  `ja` json DEFAULT (json_array()),
  `jo` json DEFAULT (json_object()),
  `jk` json DEFAULT (json_object(_utf8mb4'k',1,_utf8mb4'a',json_array(1,_utf8mb4'x',NULL))),
  `jq` varchar(20) COLLATE utf8mb4_unicode_ci DEFAULT (json_quote(_utf8mb4'x')),
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci