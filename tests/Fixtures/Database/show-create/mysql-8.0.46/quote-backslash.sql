CREATE TABLE `t_quote` (
  `id` int NOT NULL,
  `a` varchar(64) COLLATE utf8mb4_unicode_ci DEFAULT 'it''s a \\ back\\slash \0 nul  sub' COMMENT 'it''s \\',
  `e` enum('it''s','b\\s') COLLATE utf8mb4_unicode_ci DEFAULT 'it''s',
  `g` varchar(80) COLLATE utf8mb4_unicode_ci GENERATED ALWAYS AS (concat(`a`,_utf8mb4'it\'s \\')) VIRTUAL,
  PRIMARY KEY (`id`),
  CONSTRAINT `q_chk` CHECK ((`a` <> _utf8mb4'it\'s \\'))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='it''s \\'