-- Fortnox-style voucher series per company: A manual, B kundfakturor, C kundinbetalningar,
-- D leverantörsfakturor, E leverantörsbetalningar. Existing series (and vouchers) are kept as they are.
INSERT IGNORE INTO bookkeeping_voucher_series (tenant_id, code, name) SELECT id, 'A', 'Verifikationer' FROM bookkeeping_tenants;
INSERT IGNORE INTO bookkeeping_voucher_series (tenant_id, code, name) SELECT id, 'B', 'Kundfakturor' FROM bookkeeping_tenants;
INSERT IGNORE INTO bookkeeping_voucher_series (tenant_id, code, name) SELECT id, 'C', 'Kundinbetalningar' FROM bookkeeping_tenants;
INSERT IGNORE INTO bookkeeping_voucher_series (tenant_id, code, name) SELECT id, 'D', 'Leverantörsfakturor' FROM bookkeeping_tenants;
INSERT IGNORE INTO bookkeeping_voucher_series (tenant_id, code, name) SELECT id, 'E', 'Leverantörsbetalningar' FROM bookkeeping_tenants;

-- Invoices book into B, their payments into C (companies that still had the old default A move to B).
ALTER TABLE bookkeeping_invoice_settings
  MODIFY voucher_series VARCHAR(5) NOT NULL DEFAULT 'B',
  ADD COLUMN payment_series VARCHAR(5) NOT NULL DEFAULT 'C' AFTER voucher_series;
UPDATE bookkeeping_invoice_settings SET voucher_series = 'B' WHERE voucher_series = 'A';
