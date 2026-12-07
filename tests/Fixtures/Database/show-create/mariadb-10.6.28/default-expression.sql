CREATE TABLE `t_dexpr` (
  `id` int(11) NOT NULL,
  `a` varchar(64) DEFAULT concat('lf\n|crlf\r\n|cr\r|tab	|end','x'),
  `j` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT json_object('k','lf\n|crlf\r\n|cr\r|tab	|end') CHECK (json_valid(`j`)),
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci