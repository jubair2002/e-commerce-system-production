-- 014_private_api.down.sql
ALTER TABLE `order_requests` DROP COLUMN `confirmation_id`;
DROP TABLE IF EXISTS `api_audit_log`;
DROP TABLE IF EXISTS `api_clients`;
