-- Anonymisation des bases vmail et amavisd (schémas de v2/vmail.sql et v2/amavisd.sql).
-- À exécuter UNIQUEMENT sur des copies locales nommées vmail_anon / amavisd_anon, via anonymize.sh.
-- Variables attendues : @salt (aléatoire, jetable) et @pw (hash bcrypt du mot de passe de test).
--
-- Principe : chaque adresse / domaine est remplacé par un pseudonyme dérivé de md5(salt + valeur).
-- Même valeur => même pseudonyme, dans les deux bases : jointures, portée par domaine, statistiques
-- et listes blanches/noires restent cohérentes. Sans le sel, on ne peut pas remonter à l'original.

DELIMITER $$

-- ---------- vmail ----------
USE vmail_anon$$
DROP FUNCTION IF EXISTS anon_dom$$
CREATE FUNCTION anon_dom(d VARCHAR(255)) RETURNS VARCHAR(255) DETERMINISTIC
BEGIN
  IF d IS NULL OR d = '' THEN RETURN d; END IF;
  RETURN CONCAT(IF(LEFT(d,1) = '.', '.', ''), 'd', LEFT(MD5(CONCAT(@salt, TRIM(LEADING '.' FROM d))), 6), '.example');
END$$
DROP FUNCTION IF EXISTS anon_email$$
CREATE FUNCTION anon_email(e VARCHAR(255)) RETURNS VARCHAR(255) DETERMINISTIC
BEGIN
  IF e IS NULL OR LOCATE('@', e) = 0 THEN RETURN e; END IF;
  RETURN CONCAT(IF(LEFT(e,1) = '@', '', CONCAT('u', LEFT(MD5(CONCAT(@salt, SUBSTRING_INDEX(e,'@',1))), 8))),
                '@', anon_dom(SUBSTRING_INDEX(e,'@',-1)));
END$$
DELIMITER ;

-- Tables inutiles pour v2 et riches en données personnelles : vidées.
TRUNCATE admin; TRUNCATE alias_domain; TRUNCATE anyone_shares; TRUNCATE deleted_mailboxes; TRUNCATE expires;
TRUNCATE forwardings; TRUNCATE last_login; TRUNCATE maillist_owners; TRUNCATE maillists; TRUNCATE moderators;
TRUNCATE recipient_bcc_domain; TRUNCATE recipient_bcc_user; TRUNCATE sender_bcc_domain; TRUNCATE sender_bcc_user;
TRUNCATE sender_relayhost; TRUNCATE share_folder; TRUNCATE used_quota;

-- Comptes d'administration (ancien -> nouveau) : affiché au terminal uniquement, jamais écrit dans les dumps.
SELECT username AS ancien, anon_email(username) AS nouveau, IF(isglobaladmin = 1, 'global', 'domaine') AS role
  FROM mailbox WHERE isadmin = 1 OR isglobaladmin = 1 ORDER BY isglobaladmin DESC, username LIMIT 10;

UPDATE mailbox SET
  maildir = CONCAT(anon_dom(domain), '/', LEFT(MD5(CONCAT(@salt, username)), 8), '/'),
  name = CONCAT('Utilisateur ', LEFT(MD5(CONCAT(@salt, username)), 6)),
  username = anon_email(username), domain = anon_dom(domain), password = @pw,
  first_name = '', last_name = '', mobile = '', telephone = '', birthday = '0001-01-01', recovery_email = '',
  department = '', `rank` = '', employeeid = '', disclaimer = '', settings = '', allow_nets = '';
UPDATE domain SET description = CONCAT('Domaine ', LEFT(MD5(CONCAT(@salt, domain)), 6)),
  domain = anon_dom(domain), disclaimer = '', settings = '', transport = 'dovecot';
UPDATE domain_admins SET username = anon_email(username), domain = anon_dom(domain);
UPDATE alias SET address = anon_email(address), name = '', domain = anon_dom(domain);

DROP FUNCTION anon_email; DROP FUNCTION anon_dom;

-- ---------- amavisd ----------
DELIMITER $$
USE amavisd_anon$$
DROP FUNCTION IF EXISTS anon_dom$$
CREATE FUNCTION anon_dom(d VARCHAR(255)) RETURNS VARCHAR(255) DETERMINISTIC
BEGIN
  IF d IS NULL OR d = '' THEN RETURN d; END IF;
  RETURN CONCAT(IF(LEFT(d,1) = '.', '.', ''), 'd', LEFT(MD5(CONCAT(@salt, TRIM(LEADING '.' FROM d))), 6), '.example');
END$$
DROP FUNCTION IF EXISTS anon_email$$
CREATE FUNCTION anon_email(e VARCHAR(255)) RETURNS VARCHAR(255) DETERMINISTIC
BEGIN
  IF e IS NULL OR LOCATE('@', e) = 0 THEN RETURN e; END IF;
  RETURN CONCAT(IF(LEFT(e,1) = '@', '', CONCAT('u', LEFT(MD5(CONCAT(@salt, SUBSTRING_INDEX(e,'@',1))), 8))),
                '@', anon_dom(SUBSTRING_INDEX(e,'@',-1)));
END$$
-- IP fictive stable en 10.x.y.z
DROP FUNCTION IF EXISTS anon_ip$$
CREATE FUNCTION anon_ip(ip VARCHAR(255)) RETURNS VARCHAR(255) DETERMINISTIC
BEGIN
  DECLARE c BIGINT UNSIGNED;
  IF ip IS NULL OR ip = '' THEN RETURN ip; END IF;
  SET c = CRC32(CONCAT(@salt, ip));
  RETURN CONCAT('10.', c MOD 256, '.', (c DIV 256) MOD 256, '.', (c DIV 65536) MOD 256);
END$$
DELIMITER ;

TRUNCATE admin; TRUNCATE mailbox;

-- maddr.domain est stocké à l'envers (example.dXXXXXX) : recalculé depuis la nouvelle adresse.
UPDATE maddr SET email = anon_email(email), email_raw = anon_email(email_raw);
UPDATE maddr SET domain = IF(email LIKE '%@%',
  CONCAT('example.', SUBSTRING_INDEX(TRIM(LEADING '.' FROM SUBSTRING_INDEX(email, '@', -1)), '.', 1)), '');

UPDATE mailaddr SET email = anon_email(email);
UPDATE users SET email = anon_email(email), fullname = IF(fullname IS NULL, NULL, 'Anonyme');
UPDATE policy SET policy_name = anon_email(policy_name),
  virus_quarantine_to = anon_email(virus_quarantine_to), spam_quarantine_to = anon_email(spam_quarantine_to),
  banned_quarantine_to = anon_email(banned_quarantine_to), bad_header_quarantine_to = anon_email(bad_header_quarantine_to),
  clean_quarantine_to = anon_email(clean_quarantine_to), other_quarantine_to = anon_email(other_quarantine_to),
  unchecked_quarantine_to = anon_email(unchecked_quarantine_to), archive_quarantine_to = anon_email(archive_quarantine_to),
  newvirus_admin = anon_email(newvirus_admin), virus_admin = anon_email(virus_admin), banned_admin = anon_email(banned_admin),
  bad_header_admin = anon_email(bad_header_admin), spam_admin = anon_email(spam_admin);

-- secret_id = secret de libération de quarantaine : remplacé par une valeur sans rapport.
UPDATE msgs SET from_addr = anon_email(from_addr), client_addr = anon_ip(client_addr), host = 'mx.anon.example',
  subject = CONCAT('Sujet ', LEFT(MD5(CONCAT(@salt, HEX(mail_id))), 8)),
  message_id = CONCAT(LEFT(MD5(CONCAT(@salt, HEX(mail_id), 'm')), 16), '@anon.example'),
  secret_id = UNHEX(LEFT(MD5(CONCAT(@salt, HEX(mail_id), 's')), 32)), quar_loc = '';
UPDATE msgrcpt SET smtp_resp = '250 2.0.0 Ok';

-- Contenu des mails en quarantaine : jamais conservé, remplacé par un message minimal analysable.
-- Bilan affiché au terminal : une ligne sans message correspondant dans msgs est supprimée (v2 ne peut pas l'afficher).
SELECT COUNT(*) AS quarantine_lignes_source, COUNT(DISTINCT mail_id) AS mails_distincts,
  SUM(NOT EXISTS (SELECT 1 FROM msgs m WHERE m.mail_id = quarantine.mail_id)) AS sans_message_correspondant FROM quarantine;
-- Un seul morceau par mail suffit (la numérotation d'Amavis commence à 1, pas à 0).
DELETE q FROM quarantine q JOIN (SELECT mail_id, MIN(chunk_ind) AS first_chunk FROM quarantine GROUP BY mail_id) f
  ON f.mail_id = q.mail_id AND q.chunk_ind > f.first_chunk;
UPDATE quarantine q JOIN msgs m ON m.mail_id = q.mail_id
  SET q.mail_text = CONCAT('From: ', m.from_addr, '\r\nSubject: ', m.subject, '\r\nMessage-ID: <', m.message_id,
                           '>\r\nContent-Type: text/plain; charset=utf-8\r\n\r\nContenu anonymisé.\r\n');
DELETE FROM quarantine WHERE mail_text NOT LIKE 'From: %';
SELECT COUNT(*) AS quarantine_lignes_conservees FROM quarantine;

DROP FUNCTION anon_ip; DROP FUNCTION anon_email; DROP FUNCTION anon_dom;
