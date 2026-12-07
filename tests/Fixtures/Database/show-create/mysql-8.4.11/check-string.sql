CREATE TABLE `t_check` (
  `id` int NOT NULL,
  `c` varchar(64) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  PRIMARY KEY (`id`),
  CONSTRAINT `c_text` CHECK ((`c` <> _utf8mb4'lf\n|crlf\r\n|cr\r|tab	|end'))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci