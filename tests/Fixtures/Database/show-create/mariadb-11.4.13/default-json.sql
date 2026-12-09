CREATE TABLE `t_djson` (
  `id` int(11) NOT NULL,
  `ja` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT json_array() CHECK (json_valid(`ja`)),
  `jo` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT json_object() CHECK (json_valid(`jo`)),
  `jk` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT json_object('k',1,'a',json_array(1,'x',NULL)) CHECK (json_valid(`jk`)),
  `jq` varchar(20) DEFAULT json_quote('x'),
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci