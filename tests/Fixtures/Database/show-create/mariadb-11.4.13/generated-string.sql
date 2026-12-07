CREATE TABLE `t_generated` (
  `id` int(11) NOT NULL,
  `c` varchar(64) DEFAULT NULL,
  `g` varchar(128) GENERATED ALWAYS AS (concat(`c`,'lf\n|crlf\r\n|cr\r|tab\t|end')) VIRTUAL,
  `s` varchar(128) GENERATED ALWAYS AS (concat('lf\n|crlf\r\n|cr\r|tab\t|end',`c`)) STORED,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci