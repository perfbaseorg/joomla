CREATE TABLE IF NOT EXISTS `#__perfbase_traces` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `uuid` char(36) NOT NULL,
  `payload` longtext NOT NULL,
  `extension_version` varchar(64) NOT NULL,
  `wire_version` smallint unsigned NOT NULL,
  `created_at` char(20) NOT NULL,
  `size` int unsigned NOT NULL,
  `claim` char(32) DEFAULT NULL,
  `claimed_until` bigint unsigned DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_order` (`created_at`, `id`),
  KEY `idx_claim` (`claim`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
