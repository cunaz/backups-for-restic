CREATE TABLE `t_dother` (
  `id` int NOT NULL,
  `r` double DEFAULT (rand()),
  `f` bigint DEFAULT (floor((rand() * 1000))),
  `n` int DEFAULT ((1 + 2)),
  `m` int DEFAULT (-(1)),
  `p` int DEFAULT ((`id` + 1)),
  `t` text COLLATE utf8mb4_unicode_ci DEFAULT (_utf8mb4'x'),
  `c` varchar(10) COLLATE utf8mb4_unicode_ci DEFAULT (concat(_utf8mb4'a',_utf8mb4'b')),
  `i` varchar(5) COLLATE utf8mb4_unicode_ci DEFAULT (if((rand() > 0.5),_utf8mb4'a',_utf8mb4'b')),
  `k` varchar(5) COLLATE utf8mb4_unicode_ci DEFAULT ((_utf8mb4'a' collate utf8mb4_bin)),
  `h` varbinary(4) DEFAULT (0x00ff),
  `b` bit(4) DEFAULT (0x05),
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci