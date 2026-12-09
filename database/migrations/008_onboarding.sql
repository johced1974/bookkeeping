-- Per-user onboarding state: welcome screen hidden, guided tours seen (JSON).
ALTER TABLE bookkeeping_users
  ADD COLUMN onboarding_json TEXT NULL;
