-- Apply after taking a verified backup. No historical rows or balances are rewritten.
ALTER TABLE product_batches
    ADD COLUMN goods_receipt_item_id INT NULL,
    ADD UNIQUE KEY uq_product_batch_receipt_item (goods_receipt_item_id),
    ADD CONSTRAINT fk_product_batch_receipt_item FOREIGN KEY (goods_receipt_item_id)
        REFERENCES goods_receipt_items (id) ON DELETE SET NULL;

ALTER TABLE material_issue_items
    ADD COLUMN product_batch_id INT NULL,
    ADD KEY idx_issue_item_product_batch (product_batch_id),
    ADD CONSTRAINT fk_issue_item_product_batch FOREIGN KEY (product_batch_id)
        REFERENCES product_batches (id);

ALTER TABLE material_issues
    ADD COLUMN material_requisition_id INT NULL,
    ADD KEY idx_issue_material_requisition (material_requisition_id),
    ADD CONSTRAINT fk_issue_material_requisition FOREIGN KEY (material_requisition_id)
        REFERENCES material_requisitions (id);

ALTER TABLE material_issues
    ADD COLUMN material_requisition_previous_status VARCHAR(20) NULL;
