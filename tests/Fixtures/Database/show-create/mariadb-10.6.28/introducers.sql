CREATE TABLE `t_intro` (
  `id` int(11) NOT NULL,
  `c` varchar(64) CHARACTER SET latin1 COLLATE latin1_swedish_ci DEFAULT NULL,
  `b` varbinary(64) DEFAULT NULL,
  `g` varbinary(128) GENERATED ALWAYS AS (concat(`b`,_binary'lfx0A|crlfx0Dx0A|crx0D|tabx09|end')) VIRTUAL,
  PRIMARY KEY (`id`),
  CONSTRAINT `i_chk` CHECK (`c` <> _latin1'lfx0A|crlfx0Dx0A|crx0D|tabx09|endxE9')
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci