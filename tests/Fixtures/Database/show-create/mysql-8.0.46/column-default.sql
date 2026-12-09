CREATE TABLE `t_default` (
  `id` int NOT NULL,
  `a` varchar(64) COLLATE utf8mb4_unicode_ci DEFAULT 'lf\n|crlf\r\n|cr\r|tab	|end',
  `b` text COLLATE utf8mb4_unicode_ci,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci