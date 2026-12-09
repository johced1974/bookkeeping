-- Test companies: sandboxes for trying the system. Can be deleted completely by their owner.
ALTER TABLE bookkeeping_tenants
  ADD COLUMN is_test TINYINT(1) NOT NULL DEFAULT 0 AFTER status;
