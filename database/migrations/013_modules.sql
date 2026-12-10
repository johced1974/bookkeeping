-- Modules per company, switched on/off by the super admin. Existing companies keep both.
ALTER TABLE bookkeeping_tenants
  ADD COLUMN module_bookkeeping TINYINT(1) NOT NULL DEFAULT 1,
  ADD COLUMN module_invoicing TINYINT(1) NOT NULL DEFAULT 1;
