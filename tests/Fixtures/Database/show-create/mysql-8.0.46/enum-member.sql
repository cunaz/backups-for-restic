CREATE TABLE `t_enum` (
  `id` int NOT NULL,
  `e` enum('lf\n|crlf\r\n|cr\r|tab	|end','plain') COLLATE utf8mb4_unicode_ci DEFAULT 'plain',
  `s` set('lf\n|crlf\r\n|cr\r|tab	|end','x') COLLATE utf8mb4_unicode_ci DEFAULT 'x',
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci