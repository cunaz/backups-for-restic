CREATE TABLE `t_ccomment` (
  `id` int(11) NOT NULL COMMENT 'lf\n|crlf\r\n|cr\r|tab	|end',
  `b` int(11) DEFAULT NULL,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci