CREATE TABLE `t_dother` (
  `id` int(11) NOT NULL,
  `r` double DEFAULT rand(),
  `f` bigint(20) DEFAULT floor(rand() * 1000),
  `n` int(11) DEFAULT (1 + 2),
  `m` int(11) DEFAULT -1,
  `t` text DEFAULT 'x',
  `c` varchar(10) DEFAULT concat('a','b'),
  `i` varchar(5) DEFAULT if(rand() > 0.5,'a','b'),
  `b` bit(4) DEFAULT b'101',
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci