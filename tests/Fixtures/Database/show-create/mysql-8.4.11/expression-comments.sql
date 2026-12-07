CREATE TABLE `t_exprcomment` (
  `id` int NOT NULL,
  `c` int DEFAULT NULL,
  `g` int GENERATED ALWAYS AS (((`c` + 1) + 2)) VIRTUAL,
  `s` int GENERATED ALWAYS AS ((`c` * 2)) STORED,
  PRIMARY KEY (`id`),
  CONSTRAINT `e_chk` CHECK (((`c` > 0) and (`c` < 100)))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci