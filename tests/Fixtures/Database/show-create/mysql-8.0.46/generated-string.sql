CREATE TABLE `t_generated` (
  `id` int NOT NULL,
  `c` varchar(64) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `g` varchar(128) COLLATE utf8mb4_unicode_ci GENERATED ALWAYS AS (concat(`c`,_utf8mb4'lf\n|crlf\r\n|cr\r|tab	|end')) VIRTUAL,
  `s` varchar(128) COLLATE utf8mb4_unicode_ci GENERATED ALWAYS AS (concat(_utf8mb4'lf\n|crlf\r\n|cr\r|tab	|end',`c`)) STORED,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci