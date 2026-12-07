CREATE TABLE `t_quote` (
  `id` int(11) NOT NULL,
  `a` varchar(64) DEFAULT 'it''s a \\ back\\slash \0 nul  sub' COMMENT 'it''s \\',
  `e` enum('it''s','b\\s') DEFAULT 'it''s',
  `g` varchar(80) GENERATED ALWAYS AS (concat(`a`,'it\'s \\')) VIRTUAL,
  PRIMARY KEY (`id`),
  CONSTRAINT `q_chk` CHECK (`a` <> 'it\'s \\')
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='it''s \\'