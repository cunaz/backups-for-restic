CREATE TABLE `t_dexpr` (
  `id` int NOT NULL,
  `a` varchar(64) COLLATE utf8mb4_unicode_ci DEFAULT (concat(_utf8mb4'lf\n|crlf\r\n|cr\r|tab	|end',_utf8mb4'x')),
  `j` json DEFAULT (json_object(_utf8mb4'k',_utf8mb4'lf\n|crlf\r\n|cr\r|tab	|end')),
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci