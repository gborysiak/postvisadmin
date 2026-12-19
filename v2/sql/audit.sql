-- Journal d'audit de PostVis Admin v2. À exécuter UNE fois, dans la base Amavis (POSTFIX_DB), avec un compte
-- autorisé à créer des tables. Table nouvelle : Postfix, Amavis et Dovecot ne la lisent pas, aucune table existante
-- n'est modifiée. L'application n'a besoin ensuite que de INSERT et SELECT dessus.
--
--   mysql -u root amavisd < v2/sql/audit.sql
CREATE TABLE IF NOT EXISTS `postvis_audit` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `ts` datetime NOT NULL,
  `actor` varchar(255) NOT NULL DEFAULT '',
  `role` varchar(10) NOT NULL DEFAULT '',
  `action` varchar(40) NOT NULL,
  `target` varchar(255) NOT NULL DEFAULT '',
  `detail` text DEFAULT NULL,
  `ip` varchar(45) NOT NULL DEFAULT '',
  PRIMARY KEY (`id`),
  KEY `audit_ts` (`ts`),
  KEY `audit_actor` (`actor`),
  KEY `audit_action` (`action`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
