-- Adds the mains hum figures to a database created before January 2027.
-- Run once, in phpMyAdmin or with: mysql DATABASE < 2026-12-mains.sql
-- Run it BEFORE copying the new lib/ files, which write to these columns.
-- A new database made from schema.sql already has them.

ALTER TABLE minutes
    ADD COLUMN mains_cut FLOAT NULL AFTER excess,
    ADD COLUMN mains_over FLOAT NULL AFTER mains_cut;
