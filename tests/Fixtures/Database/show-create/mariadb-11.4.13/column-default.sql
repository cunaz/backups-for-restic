CREATE TABLE `t_default` (
  `id` int(11) NOT NULL,
  `a` varchar(64) DEFAULT 'lf\n|crlf\r\n|cr\r|tab	|end',
  `b` text DEFAULT NULL,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci