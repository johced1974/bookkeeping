-- VAT rate per account (momskod), used by the voucher editor to pre-fill the VAT row. NULL = no automatic VAT.
ALTER TABLE bookkeeping_accounts
  ADD COLUMN vat_rate TINYINT UNSIGNED NULL AFTER vat_box;
