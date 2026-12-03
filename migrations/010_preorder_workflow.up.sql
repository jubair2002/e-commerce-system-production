-- 010_preorder_workflow.up.sql
-- Adds partial payment & extended pre-order tracking fields to orders.

ALTER TABLE `orders`
  MODIFY COLUMN `payment_status` ENUM('unpaid','partial','paid','refunded') NOT NULL DEFAULT 'unpaid',
  ADD COLUMN `is_preorder` TINYINT(1) NOT NULL DEFAULT 0 AFTER `status`,
  ADD COLUMN `advance_paid` DECIMAL(12,2) NOT NULL DEFAULT 0.00 AFTER `payment_status`,
  ADD COLUMN `preorder_stage` VARCHAR(40) NULL DEFAULT NULL AFTER `is_preorder`,
  ADD COLUMN `preorder_eta` DATE NULL DEFAULT NULL AFTER `preorder_stage`,
  ADD COLUMN `preorder_note` VARCHAR(500) NULL DEFAULT NULL AFTER `preorder_eta`,
  ADD KEY `idx_orders_preorder` (`is_preorder`, `preorder_stage`);

UPDATE `orders` o
SET o.is_preorder = 1,
    o.preorder_stage = COALESCE(o.preorder_stage, 'awaiting_advance')
WHERE EXISTS (
    SELECT 1 FROM order_items oi
    JOIN products p ON p.id = oi.product_id
    WHERE oi.order_id = o.id AND p.is_preorder = 1
);
