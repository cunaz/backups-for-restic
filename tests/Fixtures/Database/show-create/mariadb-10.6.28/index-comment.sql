CREATE TABLE `t_icomment` (
  `id` int(11) NOT NULL,
  `a` int(11) DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `k` (`a`) COMMENT 'lf\n|crlf\r\n|cr\r|tab	|end'
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci