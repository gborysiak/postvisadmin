-- Compte MySQL de PostVis Admin v2 avec les droits strictement nécessaires (aucun droit sur les autres tables,
-- aucun DROP/ALTER/CREATE). Valable avec les noms de bases d'iRedMail : vmail et amavisd.
--
-- 1. Remplacer CHANGE_ME par un mot de passe long et aléatoire (le même que DB_PASS dans backend/.env) :
--      sed "s/CHANGE_ME/$(openssl rand -hex 24)/" v2/sql/grants.sql > /root/postvis-grants.sql   # noter le mot de passe !
--    ou éditer le fichier à la main. Ne jamais commiter le fichier rempli.
-- 2. L'exécuter une fois, en root MySQL, APRÈS v2/sql/audit.sql (la table postvis_audit doit exister) :
--      mysql -u root < /root/postvis-grants.sql
--
-- Hôte 'localhost' : l'application et MySQL sont sur la même machine (iRedMail). Si MySQL est distant, remplacer
-- par l'adresse du serveur web.

CREATE USER IF NOT EXISTS 'postvis'@'localhost' IDENTIFIED BY 'CHANGE_ME';

-- Base iRedMail : lecture des comptes, gestion des domaines et des rôles d'administration.
GRANT SELECT ON `vmail`.`alias` TO 'postvis'@'localhost';
GRANT SELECT, UPDATE (`isadmin`, `isglobaladmin`, `modified`) ON `vmail`.`mailbox` TO 'postvis'@'localhost';
GRANT SELECT, INSERT, UPDATE, DELETE ON `vmail`.`domain` TO 'postvis'@'localhost';
GRANT SELECT, INSERT, DELETE ON `vmail`.`domain_admins` TO 'postvis'@'localhost';

-- Base Amavis : messages, quarantaine, listes, politiques, audit.
GRANT SELECT, DELETE ON `amavisd`.`msgs` TO 'postvis'@'localhost';
GRANT SELECT, DELETE, UPDATE (`rs`) ON `amavisd`.`msgrcpt` TO 'postvis'@'localhost';
GRANT SELECT, DELETE ON `amavisd`.`maddr` TO 'postvis'@'localhost';
GRANT SELECT, DELETE ON `amavisd`.`quarantine` TO 'postvis'@'localhost';
GRANT SELECT ON `amavisd`.`users` TO 'postvis'@'localhost';
GRANT SELECT, INSERT ON `amavisd`.`mailaddr` TO 'postvis'@'localhost';
GRANT SELECT, INSERT, UPDATE, DELETE ON `amavisd`.`wblist` TO 'postvis'@'localhost';
GRANT SELECT, INSERT, UPDATE ON `amavisd`.`policy` TO 'postvis'@'localhost';
GRANT SELECT, INSERT, DELETE ON `amavisd`.`postvis_audit` TO 'postvis'@'localhost';

FLUSH PRIVILEGES;
