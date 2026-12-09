-- 067: stats rollups. One row per (domain, day) holding that day's parsed
-- access-log aggregates as JSON, so the Stats page reads history from here
-- instead of re-parsing rotated logs (and "last 30/90 days" stays honest
-- across a log roll). Only PAST days are stored: today is always re-parsed
-- live from the log. Pruned after 400 days.
CREATE TABLE IF NOT EXISTS stats_daily (
  id INT AUTO_INCREMENT PRIMARY KEY,
  domain VARCHAR(190) NOT NULL,
  day DATE NOT NULL,
  payload MEDIUMTEXT NOT NULL,
  updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  UNIQUE KEY domain_day (domain, day)
);
