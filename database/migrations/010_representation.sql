-- Representation: participants (names and companies) and purpose, required by Skatteverket for deduction.
ALTER TABLE bookkeeping_vouchers
  ADD COLUMN rep_participants TEXT NULL,
  ADD COLUMN rep_purpose VARCHAR(500) NULL;
