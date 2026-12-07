CREATE TABLE `t_check` (
  `id` int(11) NOT NULL,
  `c` varchar(64) DEFAULT NULL,
  PRIMARY KEY (`id`),
  CONSTRAINT `c_text` CHECK (`c` <> 'lf\n|crlf\r\n|cr\r|tab\t|end')
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci