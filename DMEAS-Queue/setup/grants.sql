-- Run in MySQL Workbench as a local grant administrator only after both migrations have run.
-- This covers the queue worker, not payload browsing, administrative retries or purging failed history.
GRANT SELECT, INSERT, DELETE, UPDATE (reserved_at, attempts)
ON dmeas_db.jobs TO 'dmeas_app'@'localhost';

GRANT INSERT ON dmeas_db.failed_jobs TO 'dmeas_app'@'localhost';
SHOW GRANTS FOR 'dmeas_app'@'localhost';
