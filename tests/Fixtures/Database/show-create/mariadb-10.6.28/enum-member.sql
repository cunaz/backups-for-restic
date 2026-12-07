CREATE TABLE `t_enum` (
  `id` int(11) NOT NULL,
  `e` enum('lf\n|crlf\r\n|cr\r|tab	|end','plain') DEFAULT 'plain',
  `s` set('lf\n|crlf\r\n|cr\r|tab	|end','x') DEFAULT 'x',
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci