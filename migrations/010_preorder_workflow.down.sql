-- 010_preorder_workflow.down.sql
ALTER TABLE `orders`
  DROP INDEX `idx_orders_preorder`,
  DROP COLUMN `preorder_note`,
  DROP COLUMN `preorder_eta`,
  DROP COLUMN `preorder_stage`,
  DROP COLUMN `advance_paid`,
  DROP COLUMN `is_preorder`,
  MODIFY COLUMN `payment_status` ENUM('unpaid','paid','refunded') NOT NULL DEFAULT 'unpaid';
