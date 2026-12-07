CREATE TABLE `t_intro` (
  `id` int NOT NULL,
  `c` varchar(64) CHARACTER SET latin1 COLLATE latin1_swedish_ci DEFAULT NULL,
  `b` varbinary(64) DEFAULT NULL,
  `g` varbinary(128) GENERATED ALWAYS AS (concat(`b`,_binary'lf\n|crlf\r\n|cr\r|tab	|end')) VIRTUAL,
  PRIMARY KEY (`id`),
  CONSTRAINT `i_chk` CHECK ((`c` <> _latin1'lf\n|crlf\r\n|cr\r|tab	|end?'))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci